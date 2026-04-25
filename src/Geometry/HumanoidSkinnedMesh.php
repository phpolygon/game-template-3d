<?php

declare(strict_types=1);

namespace App\Geometry;

use App\Prefab\PlayerProportions;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

/**
 * Builds a single, continuously-skinned low-poly humanoid mesh from
 * {@see PlayerProportions}, plus the matching skeleton bind pose.
 *
 * Topology: each limb is a sequence of vertex rings along the bone axis. At
 * each joint (elbow, knee, wrist, ankle), the ring is shared between the two
 * adjacent bones and weighted 50/50 so the limb folds smoothly without gaps.
 * Hands, feet, head and torso get a single bone each.
 *
 * The result of {@see generate()} is a tuple of:
 *   - {@see SkinnedMeshAsset}: bind-pose vertices/normals/uvs/indices and
 *     the per-vertex (bone index, weight) bindings.
 *   - bind-pose world matrices per bone (for the {@see \App\Component\Skeleton}).
 *
 * @phpstan-type BindResult array{asset: SkinnedMeshAsset, bindMatrices: array<int, Mat4>, boneNames: string[]}
 */
final class HumanoidSkinnedMesh
{
    // Bone names — also used as keys by PlayerBodySystem to drive bones.
    public const B_ROOT       = 'root';
    public const B_HEAD       = 'head';
    public const B_SHOULDER_L = 'shoulder_L';
    public const B_FOREARM_L  = 'forearm_L';
    public const B_HAND_L     = 'hand_L';
    public const B_SHOULDER_R = 'shoulder_R';
    public const B_FOREARM_R  = 'forearm_R';
    public const B_HAND_R     = 'hand_R';
    public const B_THIGH_L    = 'thigh_L';
    public const B_SHIN_L     = 'shin_L';
    public const B_FOOT_L     = 'foot_L';
    public const B_THIGH_R    = 'thigh_R';
    public const B_SHIN_R     = 'shin_R';
    public const B_FOOT_R     = 'foot_R';

    /**
     * @return BindResult
     */
    public static function generate(PlayerProportions $p): array
    {
        $boneNames = [
            self::B_ROOT,
            self::B_HEAD,
            self::B_SHOULDER_L, self::B_FOREARM_L, self::B_HAND_L,
            self::B_SHOULDER_R, self::B_FOREARM_R, self::B_HAND_R,
            self::B_THIGH_L,    self::B_SHIN_L,    self::B_FOOT_L,
            self::B_THIGH_R,    self::B_SHIN_R,    self::B_FOOT_R,
        ];
        $boneIndex = array_flip($boneNames);

        // Bind world transforms for the T-pose. All bones identity-rotated;
        // their positions place the joint axis where it should sit at rest.
        $bindMatrices = [];
        $bindMatrices[$boneIndex[self::B_ROOT]]       = Mat4::translation(0.0, 0.0, 0.0);
        $bindMatrices[$boneIndex[self::B_HEAD]]       = Mat4::translation(0.0, $p->neckY, 0.0);

        $bindMatrices[$boneIndex[self::B_SHOULDER_L]] = Mat4::translation(-$p->shoulderHalfWidth, $p->shoulderY, 0.0);
        $bindMatrices[$boneIndex[self::B_FOREARM_L]]  = Mat4::translation(-$p->shoulderHalfWidth, $p->shoulderY - $p->upperArmLen, 0.0);
        $bindMatrices[$boneIndex[self::B_HAND_L]]     = Mat4::translation(-$p->shoulderHalfWidth, $p->shoulderY - $p->upperArmLen - $p->forearmLen, 0.0);

        $bindMatrices[$boneIndex[self::B_SHOULDER_R]] = Mat4::translation(+$p->shoulderHalfWidth, $p->shoulderY, 0.0);
        $bindMatrices[$boneIndex[self::B_FOREARM_R]]  = Mat4::translation(+$p->shoulderHalfWidth, $p->shoulderY - $p->upperArmLen, 0.0);
        $bindMatrices[$boneIndex[self::B_HAND_R]]     = Mat4::translation(+$p->shoulderHalfWidth, $p->shoulderY - $p->upperArmLen - $p->forearmLen, 0.0);

        $bindMatrices[$boneIndex[self::B_THIGH_L]]    = Mat4::translation(-$p->hipHalfWidth, $p->hipY, 0.0);
        $bindMatrices[$boneIndex[self::B_SHIN_L]]     = Mat4::translation(-$p->hipHalfWidth, $p->hipY - $p->upperLegLen, 0.0);
        $bindMatrices[$boneIndex[self::B_FOOT_L]]     = Mat4::translation(-$p->hipHalfWidth, $p->hipY - $p->upperLegLen - $p->shinLen, 0.0);

        $bindMatrices[$boneIndex[self::B_THIGH_R]]    = Mat4::translation(+$p->hipHalfWidth, $p->hipY, 0.0);
        $bindMatrices[$boneIndex[self::B_SHIN_R]]     = Mat4::translation(+$p->hipHalfWidth, $p->hipY - $p->upperLegLen, 0.0);
        $bindMatrices[$boneIndex[self::B_FOOT_R]]     = Mat4::translation(+$p->hipHalfWidth, $p->hipY - $p->upperLegLen - $p->shinLen, 0.0);

        // Mesh accumulators
        $build = new MeshBuilder();

        // ---- TORSO + HIP (single block, root bone). Returns the top-ring
        // start index so buildHeadAndHair can attach the neck onto it.
        $torsoTopRing = self::buildTorso($build, $p, $boneIndex);

        // ---- HEAD + NECK + HAIR + EYES — neck stitches onto the torso top ring.
        self::buildHeadAndHair($build, $p, $boneIndex, $torsoTopRing);

        // ---- ARMS ----
        self::buildArm(
            $build, $p,
            shoulderX: -$p->shoulderHalfWidth,
            sideSign: -1,
            shoulderBone: $boneIndex[self::B_SHOULDER_L],
            forearmBone:  $boneIndex[self::B_FOREARM_L],
            handBone:     $boneIndex[self::B_HAND_L],
        );
        self::buildArm(
            $build, $p,
            shoulderX: +$p->shoulderHalfWidth,
            sideSign: +1,
            shoulderBone: $boneIndex[self::B_SHOULDER_R],
            forearmBone:  $boneIndex[self::B_FOREARM_R],
            handBone:     $boneIndex[self::B_HAND_R],
        );

        // ---- LEGS ----
        self::buildLeg(
            $build, $p,
            hipX: -$p->hipHalfWidth,
            sideSign: -1,
            thighBone: $boneIndex[self::B_THIGH_L],
            shinBone:  $boneIndex[self::B_SHIN_L],
            footBone:  $boneIndex[self::B_FOOT_L],
        );
        self::buildLeg(
            $build, $p,
            hipX: +$p->hipHalfWidth,
            sideSign: +1,
            thighBone: $boneIndex[self::B_THIGH_R],
            shinBone:  $boneIndex[self::B_SHIN_R],
            footBone:  $boneIndex[self::B_FOOT_R],
        );

        // Smooth normals from the assembled mesh.
        $normals = self::computeNormals($build->vertices, $build->indices);

        $asset = new SkinnedMeshAsset(
            bindVertices: $build->vertices,
            bindNormals:  $normals,
            uvs:          $build->uvs,
            indices:      $build->indices,
            boneIndices:  $build->boneIndices,
            boneWeights:  $build->boneWeights,
            boneNames:    $boneNames,
        );

        return [
            'asset' => $asset,
            'bindMatrices' => $bindMatrices,
            'boneNames' => $boneNames,
        ];
    }

    // -------------------------------------------------------------------------
    // Section builders
    // -------------------------------------------------------------------------

    /**
     * Torso + hip as a single tapered tube along Y, root-weighted. Top stays
     * open so the neck (in {@see buildHeadAndHair}) can stitch onto its
     * topmost ring without a visible seam.
     *
     * @param array<string, int> $boneIndex
     * @return int The vertex-index where the topmost ring starts.
     */
    private static function buildTorso(MeshBuilder $b, PlayerProportions $p, array $boneIndex): int
    {
        $rootBone = $boneIndex[self::B_ROOT];
        $sides = 12;

        // (yWorld, halfWidthX, halfDepthZ) — top last so we can return its index.
        $rings = [
            [$p->hipY - 0.05,                   0.16, 0.12],   // crotch
            [$p->hipY,                          0.18, 0.13],   // hip widest
            [$p->hipY + 0.10,                   0.16, 0.12],   // upper hip
            [$p->shoulderY - 0.30,              0.17, 0.12],   // mid torso
            [$p->shoulderY - 0.10,              0.20, 0.13],
            [$p->shoulderY,                     0.21, 0.13],   // shoulder ring (TOP)
        ];

        $ringStarts = [];
        foreach ($rings as $r) {
            $ringStarts[] = self::addRing($b, $r[0], $r[1], $r[2], $sides, [$rootBone], [1.0]);
        }
        for ($i = 0; $i < count($ringStarts) - 1; $i++) {
            self::stitchRings($b, $ringStarts[$i], $ringStarts[$i + 1], $sides);
        }

        // Cap bottom (crotch) only — top remains open for the neck.
        self::capRingFan($b, $ringStarts[0], $sides, $p->hipY - 0.10, faceUp: false, bones: [$rootBone], weights: [1.0]);

        return $ringStarts[count($ringStarts) - 1];  // top ring (shoulders)
    }

    /**
     * Builds the neck (rooted on $torsoTopRing) → head → hair → eye sockets
     * as one continuous mesh. Vertex weights along the neck blend smoothly
     * from root (at the shoulder line) to head (at the chin) so head pitch
     * pulls the upper neck along but the lower neck stays with the body.
     *
     * @param array<string, int> $boneIndex
     */
    private static function buildHeadAndHair(MeshBuilder $b, PlayerProportions $p, array $boneIndex, int $torsoTopRing): void
    {
        $headBone = $boneIndex[self::B_HEAD];
        $rootBone = $boneIndex[self::B_ROOT];
        $sides = 12;

        // ---- NECK ----
        // Rings between the torso top (root-weighted) and the head jaw
        // (head-weighted). Each entry: [yWorld, halfX, halfZ, [headW, rootW]].
        // The first ring is the torso's existing top ring (shared vertices),
        // so we don't generate it here — we just stitch up from it.
        $neckBaseY = $p->shoulderY;          // matches torso top
        $neckTopY  = $p->neckY - 0.13;        // sits where the chin will overlap
        $neckRings = [
            // Lower neck — almost entirely root.
            [$neckBaseY + 0.04, 0.075, 0.075, [0.2, 0.8]],
            // Mid neck — half/half.
            [$neckBaseY + 0.08, 0.055, 0.055, [0.5, 0.5]],
            // Upper neck — mostly head.
            [$neckTopY,         0.05,  0.05,  [0.85, 0.15]],
        ];

        $ringStarts = [$torsoTopRing];
        foreach ($neckRings as [$y, $hx, $hz, $wts]) {
            $ringStarts[] = self::addRing(
                $b, $y, $hx, $hz, $sides,
                [$headBone, $rootBone], $wts,
            );
        }

        // ---- HEAD ----
        // Profile rings from chin up to crown. dy is relative to neckY.
        // Bottom ring's radius matches the upper-neck radius so the chin
        // blends into the neck without a discontinuity.
        $headProfile = [
            [-0.13, 0.05],   // chin underside — joins upper neck
            [-0.10, 0.07],   // jaw
            [-0.06, 0.09],   // mouth
            [-0.01, 0.105],  // upper lip / cheek
            [+0.05, 0.115],  // eye line (widest cheek)
            [+0.12, 0.12],   // forehead — widest
            [+0.20, 0.115],  // top of skull
            [+0.26, 0.085],
            [+0.29, 0.045],
            [+0.31, 0.00],   // crown apex
        ];
        foreach ($headProfile as [$dy, $r]) {
            // Subtle face plane: rings around eye/mouth height push forward.
            $frontPush = ($dy < 0.10 && $dy > -0.10) ? -0.012 : 0.0;
            $ringStarts[] = self::addRing(
                $b, $p->neckY + $dy, $r, $r, $sides,
                [$headBone], [1.0],
                frontPushZ: $frontPush,
            );
        }

        // Stitch every neighbouring pair of rings (torso → neck → head).
        for ($i = 0; $i < count($ringStarts) - 1; $i++) {
            self::stitchRings($b, $ringStarts[$i], $ringStarts[$i + 1], $sides);
        }

        // Close the crown apex (top of head).
        $crownDy = end($headProfile)[0];
        self::capRingFan(
            $b, end($ringStarts), $sides,
            $p->neckY + $crownDy + 0.005, faceUp: true,
            bones: [$headBone], weights: [1.0],
        );

        // (Eyes are added later as separate "PlayerEye_*" entities with their
        // own dark material — they need a different colour from the skin,
        // and the engine renders one material per mesh. A FollowsBone-style
        // sync component will track them onto the head bone each frame.)

        // Hair cap — slightly larger than the upper head profile, sits on top.
        $hairProfile = [
            [0.32, 0.00],
            [0.28, 0.08],
            [0.23, 0.12],
            [0.17, 0.135],
            [0.10, 0.14],
            [0.04, 0.135],   // forehead fringe
        ];
        $hairStarts = [];
        foreach ($hairProfile as [$dy, $r]) {
            $hairStarts[] = self::addRing($b, $p->neckY + $dy, $r, $r, $sides, [$headBone], [1.0], frontPushZ: -0.01);
        }
        for ($i = 0; $i < count($hairStarts) - 1; $i++) {
            self::stitchRings($b, $hairStarts[$i], $hairStarts[$i + 1], $sides);
        }
        self::capRingFan($b, $hairStarts[0], $sides, $p->neckY + $hairProfile[0][0] + 0.005, faceUp: true, bones: [$headBone], weights: [1.0]);

        // Mark hair vertices for material grouping. We embed material info via
        // negative bone index trick? No — simpler: tag with a different
        // surface flag in UVs (we'll use uv.x stripe ranges; for now both
        // share a material via a single mesh, and the renderer can use vertex
        // colour or a future second material slot. For MVP we'll have hair
        // and skin share a material and tint via vertex normals — TODO).
    }

    /** @param array<string, int>|int[] $boneIndex_unused (kept to ease future refactor) */
    private static function buildArm(
        MeshBuilder $b,
        PlayerProportions $p,
        float $shoulderX,
        int $sideSign,
        int $shoulderBone,
        int $forearmBone,
        int $handBone,
    ): void {
        $sides = 8;

        $shoulderY  = $p->shoulderY;
        $elbowY     = $p->shoulderY - $p->upperArmLen;
        $wristY     = $p->shoulderY - $p->upperArmLen - $p->forearmLen;

        // Profile: rings along the arm. Joint rings are weighted 50/50.
        $rUpperTop  = 0.060;
        $rUpperMid  = 0.055;
        $rElbow     = 0.050;
        $rForeMid   = 0.046;
        $rWrist     = 0.042;

        $rs = [];
        $rs[] = self::addRing($b, $shoulderY,                 $rUpperTop, $rUpperTop, $sides, [$shoulderBone], [1.0], $shoulderX);
        $rs[] = self::addRing($b, $shoulderY - $p->upperArmLen * 0.5, $rUpperMid, $rUpperMid, $sides, [$shoulderBone], [1.0], $shoulderX);
        // Elbow ring blended between upper arm and forearm bones.
        $rs[] = self::addRing($b, $elbowY, $rElbow, $rElbow, $sides, [$shoulderBone, $forearmBone], [0.5, 0.5], $shoulderX);
        $rs[] = self::addRing($b, $elbowY - $p->forearmLen * 0.5, $rForeMid, $rForeMid, $sides, [$forearmBone], [1.0], $shoulderX);
        $rs[] = self::addRing($b, $wristY, $rWrist, $rWrist, $sides, [$forearmBone, $handBone], [0.6, 0.4], $shoulderX);

        for ($i = 0; $i < count($rs) - 1; $i++) {
            self::stitchRings($b, $rs[$i], $rs[$i + 1], $sides);
        }

        // Cap the shoulder end so the joint isn't a hole when the arm rotates
        // out (the deltoid).
        self::capRingFan($b, $rs[0], $sides, $shoulderY + 0.04, faceUp: true,
            bones: [$shoulderBone], weights: [1.0], offsetX: $shoulderX);

        // Hand: stitched onto the wrist ring with a mitten silhouette —
        // wider through the knuckles, slight oval suggesting palm/back of
        // hand, tapering to fingertips. Bone weight is fully on the hand bone.
        $handMidY     = $wristY - 0.05;
        $handTipY     = $wristY - 0.13;

        $hr = [];
        // Top of the palm — same Y/radii as the forearm wrist ring so the
        // stitch from forearm to hand is seamless.
        $hr[] = self::addRing($b, $wristY,           $rWrist * 1.10, $rWrist * 1.10, $sides, [$handBone], [1.0], $shoulderX);
        // Knuckle ring — widest, oval (longer in Z = palm depth).
        $hr[] = self::addRing($b, $handMidY,         0.055,          0.038,          $sides, [$handBone], [1.0], $shoulderX);
        // Fingertips — narrow rounded end.
        $hr[] = self::addRing($b, $handTipY,         0.030,          0.022,          $sides, [$handBone], [1.0], $shoulderX);

        // Stitch wrist (forearm) → hand top → knuckle → tip.
        self::stitchRings($b, $rs[count($rs) - 1], $hr[0], $sides);
        for ($i = 0; $i < count($hr) - 1; $i++) {
            self::stitchRings($b, $hr[$i], $hr[$i + 1], $sides);
        }
        self::capRingFan($b, $hr[count($hr) - 1], $sides, $handTipY - 0.012, faceUp: false,
            bones: [$handBone], weights: [1.0], offsetX: $shoulderX);
    }

    private static function buildLeg(
        MeshBuilder $b,
        PlayerProportions $p,
        float $hipX,
        int $sideSign,
        int $thighBone,
        int $shinBone,
        int $footBone,
    ): void {
        $sides = 8;

        $hipY   = $p->hipY;
        $kneeY  = $hipY - $p->upperLegLen;
        $ankleY = $kneeY - $p->shinLen;

        $rThighTop = 0.085;
        $rThighMid = 0.075;
        $rKnee     = 0.065;
        $rShinMid  = 0.058;
        $rAnkle    = 0.050;

        $rs = [];
        $rs[] = self::addRing($b, $hipY,                          $rThighTop, $rThighTop, $sides, [$thighBone], [1.0], $hipX);
        $rs[] = self::addRing($b, $hipY - $p->upperLegLen * 0.5,  $rThighMid, $rThighMid, $sides, [$thighBone], [1.0], $hipX);
        $rs[] = self::addRing($b, $kneeY,                         $rKnee,     $rKnee,     $sides, [$thighBone, $shinBone], [0.5, 0.5], $hipX);
        $rs[] = self::addRing($b, $kneeY - $p->shinLen * 0.5,     $rShinMid,  $rShinMid,  $sides, [$shinBone], [1.0], $hipX);
        $rs[] = self::addRing($b, $ankleY,                        $rAnkle,    $rAnkle,    $sides, [$shinBone, $footBone], [0.6, 0.4], $hipX);

        for ($i = 0; $i < count($rs) - 1; $i++) {
            self::stitchRings($b, $rs[$i], $rs[$i + 1], $sides);
        }

        self::capRingFan($b, $rs[0], $sides, $hipY + 0.02, faceUp: true,
            bones: [$thighBone], weights: [1.0], offsetX: $hipX);
        // Cap the ankle ring so the leg has a closed bottom — the foot sits
        // just below it as its own shape.
        self::capRingFan($b, $rs[count($rs) - 1], $sides, $ankleY - 0.005, faceUp: false,
            bones: [$shinBone, $footBone], weights: [0.6, 0.4], offsetX: $hipX);

        // Foot — generated as a low-poly shoe rotated to lie horizontally.
        // Profile along Z (length): heel at +Z, toe at -Z. Sits just below the
        // ankle ring so leg→foot reads as one connected unit despite the open
        // 2-cm gap (no bridging triangles needed for the stylised look).
        $footY = $ankleY - 0.06;
        $footHalfL = 0.13;
        $footHalfH = 0.04;

        $footRingsZ = [
            [+$footHalfL,            0.045, 0.030],   // heel
            [+$footHalfL * 0.5,      0.060, 0.045],
            [-$footHalfL * 0.1,      0.062, 0.048],
            [-$footHalfL * 0.6,      0.058, 0.043],
            [-$footHalfL,            0.040, 0.025],   // toe
        ];

        $fr = [];
        foreach ($footRingsZ as [$z, $hx, $hy]) {
            // Build a ring around X axis (oriented along Z) — emulate by
            // creating a flat ellipse at (x, footY+hy*sin, footY+ z) … simplify
            // by generating an axial ring perpendicular to Z.
            $fr[] = self::addAxialRing($b, $hipX, $footY, $z, $hx, $hy, $sides, [$footBone], [1.0]);
        }

        for ($i = 0; $i < count($fr) - 1; $i++) {
            self::stitchRings($b, $fr[$i], $fr[$i + 1], $sides);
        }
        // Heel cap: apex pokes out at +Z (faceUp=true → +Z outward normal).
        // Toe cap : apex pokes out at -Z (faceUp=false → -Z outward normal).
        self::capRingFan($b, $fr[0], $sides, $footY, faceUp: true,
            bones: [$footBone], weights: [1.0], offsetX: $hipX, offsetZ: +$footHalfL + 0.005);
        self::capRingFan($b, $fr[count($fr) - 1], $sides, $footY, faceUp: false,
            bones: [$footBone], weights: [1.0], offsetX: $hipX, offsetZ: -$footHalfL - 0.005);
    }

    // -------------------------------------------------------------------------
    // Mesh primitives
    // -------------------------------------------------------------------------

    /**
     * Adds a horizontal ring of ($sides+1) vertices around the Y axis at world
     * height $y, ellipse radii $halfX × $halfZ. Returns the starting vertex
     * index of the ring.
     *
     * @param int[]   $bones
     * @param float[] $weights
     */
    private static function addRing(
        MeshBuilder $b,
        float $y,
        float $halfX,
        float $halfZ,
        int $sides,
        array $bones,
        array $weights,
        float $centerX = 0.0,
        float $centerZ = 0.0,
        float $frontPushZ = 0.0,
    ): int {
        $start = (int)(count($b->vertices) / 3);
        for ($s = 0; $s <= $sides; $s++) {
            $theta = 2.0 * M_PI * $s / $sides;
            $cx = cos($theta);
            $cz = sin($theta);
            $x = $centerX + $cx * $halfX;
            $z = $centerZ + $cz * $halfZ;
            if ($frontPushZ !== 0.0 && $cz < 0.0) {
                $z += $frontPushZ * (-$cz);
            }
            $b->vertices[] = $x;
            $b->vertices[] = $y;
            $b->vertices[] = $z;
            $b->uvs[] = (float)$s / $sides;
            $b->uvs[] = 0.0;
            self::pushBoneBindings($b, $bones, $weights);
        }
        return $start;
    }

    /**
     * Adds a ring perpendicular to the Z axis (used by the foot, which is
     * length-aligned to Z). Vertices distribute around Z at the given X/Y center.
     *
     * @param int[]   $bones
     * @param float[] $weights
     */
    private static function addAxialRing(
        MeshBuilder $b,
        float $cx,
        float $cy,
        float $cz,
        float $halfX,
        float $halfY,
        int $sides,
        array $bones,
        array $weights,
    ): int {
        $start = (int)(count($b->vertices) / 3);
        // Wind CCW when viewed from -Z so stitchRings produces outward
        // normals when consecutive rings step from +Z toward -Z (heel→toe).
        for ($s = 0; $s <= $sides; $s++) {
            $theta = 2.0 * M_PI * $s / $sides;
            $tx = cos($theta);
            $ty = -sin($theta);
            $x = $cx + $tx * $halfX;
            $y = $cy + $ty * $halfY;
            $b->vertices[] = $x;
            $b->vertices[] = $y;
            $b->vertices[] = $cz;
            $b->uvs[] = (float)$s / $sides;
            $b->uvs[] = 0.0;
            self::pushBoneBindings($b, $bones, $weights);
        }
        return $start;
    }

    /**
     * Stitches two rings (each with $sides+1 vertices) into 2*$sides triangles.
     * Winding: outward-facing for rings whose vertices run CCW when viewed
     * from +Y (the convention used by addRing) — first ring is the upper one.
     */
    private static function stitchRings(MeshBuilder $b, int $a, int $b2, int $sides): void
    {
        for ($s = 0; $s < $sides; $s++) {
            $a0 = $a + $s;
            $a1 = $a + $s + 1;
            $b0 = $b2 + $s;
            $b1 = $b2 + $s + 1;
            $b->indices[] = $a0;
            $b->indices[] = $a1;
            $b->indices[] = $b0;
            $b->indices[] = $a1;
            $b->indices[] = $b1;
            $b->indices[] = $b0;
        }
    }

    /**
     * Closes a ring to a single apex vertex with a triangle fan.
     *
     * @param int[]   $bones
     * @param float[] $weights
     */
    private static function capRingFan(
        MeshBuilder $b,
        int $ringStart,
        int $sides,
        float $apexY,
        bool $faceUp,
        array $bones,
        array $weights,
        float $offsetX = 0.0,
        float $offsetZ = 0.0,
    ): void {
        $apex = (int)(count($b->vertices) / 3);
        $b->vertices[] = $offsetX;
        $b->vertices[] = $apexY;
        $b->vertices[] = $offsetZ;
        $b->uvs[] = 0.5;
        $b->uvs[] = $faceUp ? 1.0 : 0.0;
        self::pushBoneBindings($b, $bones, $weights);

        for ($s = 0; $s < $sides; $s++) {
            $a = $ringStart + $s;
            $c = $ringStart + $s + 1;
            if ($faceUp) {
                $b->indices[] = $apex;
                $b->indices[] = $c;
                $b->indices[] = $a;
            } else {
                $b->indices[] = $apex;
                $b->indices[] = $a;
                $b->indices[] = $c;
            }
        }
    }

    /**
     * Push 4 (boneIndex, weight) pairs for the most recently added vertex.
     * Pads with -1 / 0.0 if fewer than 4 bones supplied.
     *
     * @param int[]   $bones
     * @param float[] $weights
     */
    private static function pushBoneBindings(MeshBuilder $b, array $bones, array $weights): void
    {
        // Normalize so weights sum to 1.0.
        $sum = array_sum($weights);
        if ($sum > 1e-6) {
            $weights = array_map(static fn ($w) => $w / $sum, $weights);
        }
        for ($i = 0; $i < 4; $i++) {
            $b->boneIndices[] = $bones[$i] ?? -1;
            $b->boneWeights[] = $weights[$i] ?? 0.0;
        }
    }

    /**
     * Smooth per-vertex normals from accumulated face normals.
     *
     * @param float[] $vertices
     * @param int[]   $indices
     * @return float[]
     */
    private static function computeNormals(array $vertices, array $indices): array
    {
        $vertexCount = (int)(count($vertices) / 3);
        $normals = array_fill(0, $vertexCount * 3, 0.0);

        $triCount = (int)(count($indices) / 3);
        for ($t = 0; $t < $triCount; $t++) {
            $i0 = $indices[$t * 3];
            $i1 = $indices[$t * 3 + 1];
            $i2 = $indices[$t * 3 + 2];

            $ax = $vertices[$i1 * 3]     - $vertices[$i0 * 3];
            $ay = $vertices[$i1 * 3 + 1] - $vertices[$i0 * 3 + 1];
            $az = $vertices[$i1 * 3 + 2] - $vertices[$i0 * 3 + 2];

            $bx = $vertices[$i2 * 3]     - $vertices[$i0 * 3];
            $by = $vertices[$i2 * 3 + 1] - $vertices[$i0 * 3 + 1];
            $bz = $vertices[$i2 * 3 + 2] - $vertices[$i0 * 3 + 2];

            $nx = $ay * $bz - $az * $by;
            $ny = $az * $bx - $ax * $bz;
            $nz = $ax * $by - $ay * $bx;

            foreach ([$i0, $i1, $i2] as $vi) {
                $normals[$vi * 3]     += $nx;
                $normals[$vi * 3 + 1] += $ny;
                $normals[$vi * 3 + 2] += $nz;
            }
        }

        for ($i = 0; $i < $vertexCount; $i++) {
            $nx = $normals[$i * 3];
            $ny = $normals[$i * 3 + 1];
            $nz = $normals[$i * 3 + 2];
            $len = sqrt($nx * $nx + $ny * $ny + $nz * $nz);
            if ($len > 1e-6) {
                $normals[$i * 3]     = $nx / $len;
                $normals[$i * 3 + 1] = $ny / $len;
                $normals[$i * 3 + 2] = $nz / $len;
            }
        }
        return $normals;
    }
}

/**
 * @internal Mutable accumulator for {@see HumanoidSkinnedMesh}.
 */
final class MeshBuilder
{
    /** @var float[] */ public array $vertices = [];
    /** @var float[] */ public array $uvs = [];
    /** @var int[]   */ public array $indices = [];
    /** @var int[]   */ public array $boneIndices = [];
    /** @var float[] */ public array $boneWeights = [];
}
