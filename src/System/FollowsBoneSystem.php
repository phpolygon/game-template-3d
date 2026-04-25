<?php

declare(strict_types=1);

namespace App\System;

use App\Component\CameraMode;
use App\Component\FirstPersonCamera;
use App\Component\FollowsBone;
use App\Component\PlayerBody;
use App\Component\Skeleton;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Positions entities marked with {@see FollowsBone} onto a bone of the
 * player's skeleton. The system finds the single PlayerBody entity each
 * frame, reads its Skeleton + Transform3D, then for every FollowsBone:
 *
 *   entity.position = bodyTransform.position + boneCurrentWorld.transformPoint(localOffset)
 *   entity.rotation = rotation extracted from boneCurrentWorld
 *
 * Currently runs after {@see PlayerBodySystem} (which writes bone matrices)
 * so the followers see the latest pose. For multiple skeletons (NPCs) we'd
 * extend FollowsBone with an explicit skeleton-owner reference; for the
 * single-player case the system just picks the first PlayerBody.
 */
class FollowsBoneSystem extends AbstractSystem
{
    public function update(World $world, float $dt): void
    {
        // Find the player body — its Skeleton drives the bone transforms.
        $bodySkel = null;
        $bodyTransform = null;
        foreach ($world->query(PlayerBody::class, Skeleton::class, Transform3D::class) as $entity) {
            $bodySkel = $world->getComponent($entity->id, Skeleton::class);
            $bodyTransform = $world->getComponent($entity->id, Transform3D::class);
            break;
        }
        if ($bodySkel === null || $bodyTransform === null) {
            return;
        }

        // First-person mode: find the player camera so we can hide flagged
        // accessories (eyes, hair clips) from the FPS view.
        $cameraMode = CameraMode::Fps;
        foreach ($world->query(FirstPersonCamera::class) as $entity) {
            $cameraMode = $world->getComponent($entity->id, FirstPersonCamera::class)->mode;
            break;
        }

        $tinyScale = new Vec3(0.0001, 0.0001, 0.0001);

        foreach ($world->query(FollowsBone::class, Transform3D::class) as $entity) {
            $follow = $world->getComponent($entity->id, FollowsBone::class);
            $t = $world->getComponent($entity->id, Transform3D::class);

            if ($follow->baseScale === null) {
                $follow->baseScale = new Vec3($t->scale->x, $t->scale->y, $t->scale->z);
            }

            $boneIdx = $bodySkel->indexOf($follow->boneName);
            if ($boneIdx < 0) {
                continue;
            }

            $boneMat = $bodySkel->currentWorld[$boneIdx];
            $localPos = $boneMat->transformPoint($follow->localOffset);
            $t->position = $bodyTransform->position->add($localPos);
            $t->rotation = Quaternion::fromRotationMatrix($boneMat);

            $t->scale = ($follow->hideInFirstPerson && $cameraMode === CameraMode::Fps)
                ? $tinyScale
                : $follow->baseScale;
        }
    }
}
