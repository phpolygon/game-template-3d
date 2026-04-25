<?php

declare(strict_types=1);

namespace App\System;

use App\Component\CameraMode;
use App\Component\FirstPersonCamera;
use App\Component\PlayerBody;
use App\Component\Skeleton;
use App\Geometry\HumanoidSkinnedMesh;
use App\Prefab\PlayerProportions;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Drives the player's skeletal animation.
 *
 * Each frame this system:
 *   1. Reads the active player state (yaw, pitch, body yaw, walk speed,
 *      grounded flag) from the Player entity.
 *   2. Updates the PlayerBody entity's Transform3D so the skinned mesh tracks
 *      the player.
 *   3. Computes per-bone world matrices in the body's local frame and writes
 *      them into the {@see Skeleton} on the PlayerBody entity.
 *
 * Animations driven from chain math:
 *   - Walk cycle: contralateral arm/leg swing, with elbow/knee secondary
 *     bend so limbs fold rather than swinging as rigid pendulums.
 *   - Air pose: arms forward, legs tucked.
 *   - Idle breathing: micro-bob at the root + tiny limb sway.
 *   - Head pitch follows the camera regardless of body facing.
 *
 * The {@see SkinningSystem} reads the resulting matrices and deforms the
 * humanoid mesh — there are no per-segment entities anymore.
 */
class PlayerBodySystem extends AbstractSystem
{
    // Walk + idle.
    private float $walkPhase = 0.0;
    private float $idlePhase = 0.0;
    private ?Vec3 $prevPos = null;

    // Jump animation phases. Tracked separately from airFactor so we can
    // sequence crouch → liftoff → mid-air → land-absorb.
    private float $airTime = 0.0;       // raw time off the ground
    private float $liftoffTime = 0.0;   // increments while airborne, used for the
                                        // 0–150 ms extension visualisation that
                                        // reads as "push-off after crouch"
    private float $landingTime = 1.0;   // 0 just after touchdown, advances to >1
                                        // so landingPhase stays at 0 until next jump
    private bool $prevGrounded = true;

    public function update(World $world, float $dt): void
    {
        // ---- Read player state ----
        $playerPos  = null;
        $bodyYaw    = 0.0;
        $headPitch  = 0.0;
        $horizSpeed = 0.0;
        $grounded   = true;
        $capsuleH   = 1.8;
        $cameraMode = CameraMode::Fps;
        $animIntensity = 1.0;

        foreach ($world->query(Transform3D::class, FirstPersonCamera::class, CharacterController3D::class) as $entity) {
            $t = $world->getComponent($entity->id, Transform3D::class);
            $fpc = $world->getComponent($entity->id, FirstPersonCamera::class);
            $cc = $world->getComponent($entity->id, CharacterController3D::class);
            $playerPos = $t->position;
            $bodyYaw   = $fpc->bodyYaw;
            $headPitch = $fpc->pitch;
            $grounded  = $cc->isGrounded;
            $capsuleH  = $cc->height;
            $cameraMode = $fpc->mode;
            $animIntensity = max(0.0, $fpc->animationIntensity);

            if ($this->prevPos !== null && $dt > 0.0001) {
                $dxz = sqrt(
                    ($playerPos->x - $this->prevPos->x) ** 2
                    + ($playerPos->z - $this->prevPos->z) ** 2,
                );
                $horizSpeed = $dxz / $dt;
            }
            $this->prevPos = new Vec3($playerPos->x, $playerPos->y, $playerPos->z);
            break;
        }

        if ($playerPos === null) {
            return;
        }

        $p = PlayerProportions::for($capsuleH);

        $speedFactor = min(1.0, $horizSpeed / 4.0);
        $isMoving = $horizSpeed > 0.3;

        $this->walkPhase += $dt * ($isMoving && $grounded ? 3.0 + $speedFactor * 5.0 : 1.0);
        $this->idlePhase += $dt;

        // Jump-animation state machine.
        $justLeftGround = $this->prevGrounded && !$grounded;
        $justLanded     = !$this->prevGrounded && $grounded;

        if ($justLeftGround) {
            $this->liftoffTime = 0.0;
        }
        if (!$grounded) {
            $this->airTime    += $dt;
            $this->liftoffTime += $dt;
        } else {
            $this->airTime = max(0.0, $this->airTime - $dt * 4.0);
        }
        if ($justLanded && $this->liftoffTime > 0.10) {
            // Only register as a landing if we were actually airborne for a
            // moment — avoids spurious absorbs when the controller toggles
            // grounded for a single frame on a slope.
            $this->landingTime = 0.0;
        } elseif ($grounded) {
            $this->landingTime += $dt;
        }
        $this->prevGrounded = $grounded;

        $airFactor = min(1.0, $this->airTime * 3.0);

        // liftoffPhase: 1 at t=0 of airborne, decays to 0 at 150 ms — the
        // legs visually go from a deep crouch to extended, reading as "push-
        // off" even though the upward velocity was applied in a single frame.
        $liftoffPhase = $grounded ? 0.0 : max(0.0, 1.0 - $this->liftoffTime / 0.15);

        // landingPhase: bell shape — rises 0→1 over the first 60 ms after
        // touchdown (compression), eases 1→0 over the next 340 ms (recovery).
        if ($this->landingTime < 0.06) {
            $landingPhase = $this->landingTime / 0.06;
        } else {
            $landingPhase = max(0.0, 1.0 - ($this->landingTime - 0.06) / 0.34);
            // Smoothstep for a nicer recovery curve.
            $landingPhase = $landingPhase * $landingPhase * (3.0 - 2.0 * $landingPhase);
        }

        // Mid-air — only kicks in once the liftoff extension has finished.
        $inAirPhase = $airFactor * (1.0 - $liftoffPhase);

        // Combined "crouch" weight — used by both legs and root-Y dip.
        $crouchWeight = max($liftoffPhase, $landingPhase);

        $idleFactor = max(0.0, (1.0 - $speedFactor) * (1.0 - $airFactor) * (1.0 - $landingPhase));
        $breath = sin($this->idlePhase * 1.8) * $idleFactor;

        // ---- Compose chain rotations ----
        $yawQ = Quaternion::fromEuler(0.0, $bodyYaw, 0.0);
        $xAxis = new Vec3(1.0, 0.0, 0.0);
        $sin = sin($this->walkPhase);
        $cos = cos($this->walkPhase);

        // Head pitch — clamped so it doesn't snap past the torso.
        $headPitchClamped = max(-1.0, min(1.0, $headPitch * 0.6));
        $headPitchClamped += $breath * 0.02; // very subtle nod with breath

        // Arms (sign +1 left, -1 right — contralateral with legs)
        $armBones = [];
        foreach ([
            ['L', -$p->shoulderHalfWidth, +1, HumanoidSkinnedMesh::B_SHOULDER_L, HumanoidSkinnedMesh::B_FOREARM_L, HumanoidSkinnedMesh::B_HAND_L],
            ['R',  $p->shoulderHalfWidth, -1, HumanoidSkinnedMesh::B_SHOULDER_R, HumanoidSkinnedMesh::B_FOREARM_R, HumanoidSkinnedMesh::B_HAND_R],
        ] as [$side, $dx, $sign, $shoulderName, $forearmName, $handName]) {
            // Arms swing slightly less than the hips (~91% of hip amplitude)
            // — closer to casual walking where arms are more relaxed than
            // legs. Bumping this past hip amplitude reads as power-marching.
            $shoulderWalk = $sin * 0.50 * $sign * $speedFactor;
            // Forearm trails the upper arm: always slightly bent forward,
            // more so during the upper arm's forward swing. Positive bend =
            // forward in our convention (Rx(+) on the down-pointing arm
            // tips it toward -Z = the player's facing direction).
            $elbowWalk    = (0.18 + 0.18 * max(0.0, $sin * $sign)) * $speedFactor;

            // Liftoff: arms swing slightly back as the body explodes upward
            // (counter-rotation, like a real vertical jump push-off).
            $shoulderLiftoff = -0.25 * $liftoffPhase;
            $elbowLiftoff    = -0.10 * $liftoffPhase;

            // Mid-air: arms forward, elbows bent toward chest — reads as a
            // ready/balance pose, not a streamlined dive.
            $shoulderInAir = +0.5 * $inAirPhase;
            $elbowInAir    = +0.6 * $inAirPhase;

            // Landing absorb: arms drop slightly forward to balance the body
            // sinking into the crouch.
            $shoulderLanding = +0.30 * $landingPhase;
            $elbowLanding    = +0.55 * $landingPhase;

            // Elbow holds a small permanent forward flex at rest — natural relaxed posture.
            $shoulderIdle = $breath * 0.04 * (-$sign);
            $elbowIdle    = +0.12 * $idleFactor + $breath * 0.02;

            $walkWeight = (1.0 - $airFactor) * (1.0 - $landingPhase);
            // animIntensity scales the active animation contributions but
            // leaves the idle relaxed posture alone — at intensity=0 the body
            // still hangs at rest, doesn't go fully stiff like a t-pose.
            $shoulderBend = ($shoulderWalk * $walkWeight
                + $shoulderLiftoff + $shoulderInAir + $shoulderLanding) * $animIntensity
                + $shoulderIdle;
            $elbowBend    = ($elbowWalk * $walkWeight
                + $elbowLiftoff + $elbowInAir + $elbowLanding) * $animIntensity
                + $elbowIdle;

            // Pivot positions in body-local space (yaw-rotated only — body
            // sits at origin in its own Transform3D).
            $shoulderLocal = $yawQ->rotateVec3(new Vec3($dx, $p->shoulderY, 0.0));
            $upperRot      = $yawQ->multiply(Quaternion::fromAxisAngle($xAxis, $shoulderBend));
            $forearmRot    = $upperRot->multiply(Quaternion::fromAxisAngle($xAxis, $elbowBend));

            $elbowLocal = $shoulderLocal->add($upperRot->rotateVec3(new Vec3(0.0, -$p->upperArmLen, 0.0)));
            $wristLocal = $elbowLocal->add($forearmRot->rotateVec3(new Vec3(0.0, -$p->forearmLen, 0.0)));

            $armBones[$shoulderName] = Mat4::trs($shoulderLocal, $upperRot,   Vec3::one());
            $armBones[$forearmName]  = Mat4::trs($elbowLocal,    $forearmRot, Vec3::one());
            $armBones[$handName]     = Mat4::trs($wristLocal,    $forearmRot, Vec3::one());
        }

        // Legs (sign opposite to arms — contralateral)
        $legBones = [];
        foreach ([
            ['L', -$p->hipHalfWidth, -1, HumanoidSkinnedMesh::B_THIGH_L, HumanoidSkinnedMesh::B_SHIN_L, HumanoidSkinnedMesh::B_FOOT_L],
            ['R',  $p->hipHalfWidth, +1, HumanoidSkinnedMesh::B_THIGH_R, HumanoidSkinnedMesh::B_SHIN_R, HumanoidSkinnedMesh::B_FOOT_R],
        ] as [$side, $dx, $sign, $thighName, $shinName, $footName]) {
            // Walk: hip swings ~31° each way — casual walk territory. Knee
            // peak at ~63° during mid-swing keeps the leg folding through.
            $hipWalk     = $sin * 0.55 * $sign * $speedFactor;
            // Knee bends during the swing phase, peaking at mid-swing where
            // the leg passes through vertical going forward. For L (sign=-1)
            // mid-swing is phase=π (cos=-1); for R (sign=+1) mid-swing is
            // phase=0 (cos=+1). cos*sign is +1 at each side's mid-swing.
            $swingThru   = max(0.0, $cos * $sign);
            $kneeWalk    = $swingThru * 1.10 * $speedFactor;
            $ankleWalk   = -($hipWalk * 0.55 + $kneeWalk * 0.4);

            // Liftoff "push-off" pose: hip + knee flex visible for ~150 ms.
            // Player is rising under physics so feet float slightly — fine.
            $hipLiftoff   = +0.65 * $liftoffPhase;
            $kneeLiftoff  = +1.10 * $liftoffPhase;
            $ankleLiftoff = +0.20 * $liftoffPhase;

            // Mid-air: legs hang almost straight with a tiny natural bend.
            $hipInAir   = -0.05 * $inAirPhase;
            $kneeInAir  = +0.20 * $inAirPhase;
            $ankleInAir = +0.05 * $inAirPhase;

            // Landing absorb: hip 0.45 + knee 0.75 shortens the leg ~0.30 m,
            // matched by the −28 cm body dip below so the foot lifts ≈2 cm
            // at peak compression — within real toe-clearance range, reads
            // as a planted absorb rather than a hover.
            $hipLanding   = +0.45 * $landingPhase;
            $kneeLanding  = +0.75 * $landingPhase;
            $ankleLanding = +0.30 * $landingPhase;

            // Tiny forward flex at rest — natural standing posture.
            $kneeIdle = +0.04 * $idleFactor + $breath * 0.01;

            $walkWeight = (1.0 - $airFactor) * (1.0 - $landingPhase);
            $hipBend   = ($hipWalk   * $walkWeight + $hipLiftoff   + $hipInAir   + $hipLanding)   * $animIntensity;
            $kneeBend  = ($kneeWalk  * $walkWeight + $kneeLiftoff  + $kneeInAir  + $kneeLanding)  * $animIntensity + $kneeIdle;
            $ankleBend = ($ankleWalk * $walkWeight + $ankleLiftoff + $ankleInAir + $ankleLanding) * $animIntensity;

            $hipLocal   = $yawQ->rotateVec3(new Vec3($dx, $p->hipY, 0.0));
            $thighRot   = $yawQ->multiply(Quaternion::fromAxisAngle($xAxis, $hipBend));
            $shinRot    = $thighRot->multiply(Quaternion::fromAxisAngle($xAxis, $kneeBend));
            $footRot    = $shinRot->multiply(Quaternion::fromAxisAngle($xAxis, $ankleBend));

            $kneeLocal  = $hipLocal->add($thighRot->rotateVec3(new Vec3(0.0, -$p->upperLegLen, 0.0)));
            $ankleLocal = $kneeLocal->add($shinRot->rotateVec3(new Vec3(0.0, -$p->shinLen, 0.0)));

            $legBones[$thighName] = Mat4::trs($hipLocal,   $thighRot, Vec3::one());
            $legBones[$shinName]  = Mat4::trs($kneeLocal,  $shinRot,  Vec3::one());
            $legBones[$footName]  = Mat4::trs($ankleLocal, $footRot,  Vec3::one());
        }

        // Root bone — yaw + tiny breath bob. The crouch / landing Y dip is
        // applied at the body entity's Transform3D below (lowering the whole
        // mesh) because the flat skeleton doesn't propagate the root bone's
        // translation to the other bones.
        $rootBone = Mat4::trs(
            new Vec3(0.0, $breath * 0.012, 0.0),
            $yawQ,
            Vec3::one(),
        );

        // Head bone — yaw + camera pitch.
        $headRot = $yawQ->multiply(Quaternion::fromAxisAngle($xAxis, $headPitchClamped));
        $headBone = Mat4::trs(
            $yawQ->rotateVec3(new Vec3(0.0, $p->neckY, 0.0)),
            $headRot,
            Vec3::one(),
        );

        $newBones = array_merge(
            [
                HumanoidSkinnedMesh::B_ROOT => $rootBone,
                HumanoidSkinnedMesh::B_HEAD => $headBone,
            ],
            $armBones,
            $legBones,
        );

        // Body Y dip + walk bob.
        //   Walk bob: vertical bounce twice per stride. Body is LOW at each
        //     heel-strike (φ=π/2 for R, 3π/2 for L) and HIGH at mid-stances
        //     (φ=0, π). sin²(φ) — minima at 0 & π, maxima at π/2 & 3π/2 —
        //     hits both heel-strikes per stride.
        //   Liftoff/landing dip: tuned alongside the leg flex so the foot
        //     lifts only briefly during peak compression rather than the
        //     character looking like they're stumbling.
        $sinPhase = sin($this->walkPhase);
        $walkBob = -0.025 * ($sinPhase * $sinPhase) * $speedFactor
                 * (1.0 - $airFactor) * (1.0 - $landingPhase);
        $bodyDipY = ($walkBob + (-0.22 * $liftoffPhase) + (-0.28 * $landingPhase)) * $animIntensity;

        // ---- Write to all matching PlayerBody entities ----
        // (Currently one player. The query is forward-compatible with NPCs
        // sharing the same skeleton template.)
        foreach ($world->query(Transform3D::class, PlayerBody::class, Skeleton::class) as $entity) {
            $t = $world->getComponent($entity->id, Transform3D::class);
            $skel = $world->getComponent($entity->id, Skeleton::class);

            $t->position = new Vec3($playerPos->x, $playerPos->y + $bodyDipY, $playerPos->z);

            foreach ($newBones as $boneName => $matrix) {
                $skel->setCurrent($boneName, $matrix);
            }

            // Hide the body in first-person: collapse the head bone into the
            // neck so the camera doesn't see the inside of the skull. Other
            // bones stay so the player can still look down and see their
            // limbs/torso.
            if ($cameraMode === CameraMode::Fps) {
                $i = $skel->indexOf(HumanoidSkinnedMesh::B_HEAD);
                if ($i >= 0) {
                    $skel->currentWorld[$i] = Mat4::trs(
                        $yawQ->rotateVec3(new Vec3(0.0, $p->neckY, 0.0)),
                        $headRot,
                        new Vec3(0.001, 0.001, 0.001),
                    );
                }
            }
        }
    }
}
