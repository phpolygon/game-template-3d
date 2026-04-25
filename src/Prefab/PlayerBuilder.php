<?php

declare(strict_types=1);

namespace App\Prefab;

use App\Component\FollowsBone;
use App\Component\PlayerBody;
use App\Component\Skeleton;
use App\Component\SkinnedMeshRenderer;
use App\Geometry\HumanoidSkinnedMesh;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;

/**
 * Builds the player's skinned humanoid body as a single ECS entity.
 *
 * Topology:
 *   - The Player entity (camera, controller) stays as before.
 *   - One PlayerBody entity carries Transform3D, {@see Skeleton},
 *     {@see SkinnedMeshRenderer} and a regular MeshRenderer.
 *     {@see \App\System\PlayerBodySystem} keeps Transform3D.position synced
 *     with the Player and writes bone matrices into the Skeleton each frame.
 *     {@see \App\System\SkinningSystem} reads those matrices, deforms the
 *     bind-pose mesh from {@see \App\Geometry\HumanoidSkinnedMesh} and
 *     re-registers it under $outputMeshId so the standard 3D renderer picks it
 *     up.
 *
 * The entity Transform3D carries identity rotation — the body's facing comes
 * from the root bone in the skeleton, which keeps the camera pitch off the
 * body while the head bone alone follows the camera.
 */
class PlayerBuilder
{
    private float $height = 1.8;

    public static function at(float $height = 1.8): self
    {
        $self = new self();
        $self->height = $height;
        return $self;
    }

    public function build(SceneBuilder $builder): void
    {
        $proportions = PlayerProportions::for($this->height);

        $generated = HumanoidSkinnedMesh::generate($proportions);
        /** @var \App\Geometry\SkinnedMeshAsset $asset */
        $asset = $generated['asset'];
        /** @var array<int, \PHPolygon\Math\Mat4> $bindMatrices */
        $bindMatrices = $generated['bindMatrices'];
        /** @var string[] $boneNames */
        $boneNames = $generated['boneNames'];

        // Seed the renderer with the bind-pose mesh so the body shows even
        // before SkinningSystem has run for the first time.
        $outputMeshId = 'player_body_skinned';
        MeshRegistry::register($outputMeshId, new MeshData(
            vertices: $asset->bindVertices,
            normals:  $asset->bindNormals,
            uvs:      $asset->uvs,
            indices:  $asset->indices,
        ));

        $skeleton = new Skeleton($bindMatrices, $boneNames);

        $builder->entity('PlayerBody')
            ->with(new Transform3D(
                position: Vec3::zero(),  // synced to Player by PlayerBodySystem
            ))
            ->with($skeleton)
            ->with(new SkinnedMeshRenderer(
                asset: $asset,
                outputMeshId: $outputMeshId,
                active: true,
            ))
            ->with(new MeshRenderer(
                meshId: $outputMeshId,
                materialId: 'player_skin',
            ))
            ->with(new PlayerBody(playerEntityName: 'Player'));

        // ---- EYES — separate entities so they can carry their own dark
        // material. They follow the head bone via FollowsBone and disappear
        // in FPS view (otherwise they'd float in front of the camera).
        if (!MeshRegistry::has('player_eye_mesh')) {
            // Small flat-ish box; the eye material is dark so the rectangle
            // reads as a pupil dot at typical TPS distance.
            MeshRegistry::register('player_eye_mesh', BoxMesh::generate(0.024, 0.018, 0.010));
        }
        // localOffset is in the head bone's bind frame. Bind position of the
        // head bone is at (0, neckY, 0); the face plane sits around y=+0.06,
        // z=-0.115 in that frame.
        $eyeY = 0.06;
        $eyeZ = -0.118;
        $eyeOffsetX = 0.045;
        foreach ([['L', -$eyeOffsetX], ['R', +$eyeOffsetX]] as [$side, $dx]) {
            $builder->entity("PlayerEye_{$side}")
                ->with(new Transform3D())
                ->with(new MeshRenderer(meshId: 'player_eye_mesh', materialId: 'player_eye'))
                ->with(new FollowsBone(
                    boneName: HumanoidSkinnedMesh::B_HEAD,
                    localOffset: new Vec3($dx, $eyeY, $eyeZ),
                    hideInFirstPerson: true,
                ));
        }
    }
}
