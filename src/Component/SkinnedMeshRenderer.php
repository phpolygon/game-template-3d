<?php

declare(strict_types=1);

namespace App\Component;

use App\Geometry\SkinnedMeshAsset;
use PHPolygon\ECS\AbstractComponent;

/**
 * Component for entities driven by skeletal animation. The
 * {@see \App\System\SkinningSystem} pulls the bind-pose data from
 * {@see SkinnedMeshAsset}, applies the per-entity {@see Skeleton} transforms,
 * and re-registers the resulting deformed mesh under {@see $outputMeshId} so a
 * regular {@see \PHPolygon\Component\MeshRenderer} on the same entity can pick
 * it up and draw it.
 *
 * For NPC scaling: many entities can share the same {@see SkinnedMeshAsset};
 * each one needs a unique $outputMeshId because they deform independently.
 *
 * $active is a flip-bit so a culling/LOD system can disable expensive CPU
 * skinning for off-screen NPCs without removing the components.
 */
class SkinnedMeshRenderer extends AbstractComponent
{
    public function __construct(
        public SkinnedMeshAsset $asset,
        public string $outputMeshId,
        public bool $active = true,
    ) {}
}
