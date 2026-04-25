<?php

declare(strict_types=1);

namespace App\System;

use App\Component\Skeleton;
use App\Component\SkinnedMeshRenderer;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;

/**
 * CPU skinning. For every entity that pairs a {@see Skeleton} with a
 * {@see SkinnedMeshRenderer}, this system:
 *
 *   1. Computes a skinning matrix per bone: M_skin[i] = currentWorld[i] * invBindWorld[i]
 *   2. For each vertex, blends the skinning matrices weighted by the vertex's
 *      bone weights and applies them to the bind-pose vertex/normal.
 *   3. Re-registers the resulting deformed {@see MeshData} under the renderer's
 *      output mesh id. {@see \PHPolygon\Geometry\MeshRegistry} bumps its
 *      version counter, the engine renderer notices and re-uploads the GPU
 *      buffer.
 *
 * Performance notes for NPC scaling:
 *   - $renderer->active is the kill-switch. A future visibility/LOD system can
 *     toggle it per entity each frame so off-screen NPCs cost nothing here.
 *   - Each entity owns a unique outputMeshId. Two entities can share the same
 *     {@see \App\Geometry\SkinnedMeshAsset} (same body shape) without sharing
 *     the deformed mesh — they animate independently.
 *   - This is CPU skinning. For thousands of simultaneous animated NPCs we'll
 *     need GPU skinning (vertex-shader bone palette). The architecture here
 *     intentionally maps 1-to-1 onto that future path: bind matrices, weights
 *     and indices already live in the asset; only the deformation step moves
 *     to the GPU.
 */
class SkinningSystem extends AbstractSystem
{
    public function update(World $world, float $dt): void
    {
        foreach ($world->query(Skeleton::class, SkinnedMeshRenderer::class) as $entity) {
            $skel     = $world->getComponent($entity->id, Skeleton::class);
            $renderer = $world->getComponent($entity->id, SkinnedMeshRenderer::class);

            if (!$renderer->active) {
                continue;
            }

            $boneCount = count($skel->boneNames);
            if ($boneCount === 0) {
                continue;
            }

            // Pre-compute skinning matrices once per bone for this entity.
            // Stored as flat 16-float arrays for cache-friendly per-vertex use.
            $skinMats = [];
            for ($i = 0; $i < $boneCount; $i++) {
                $current = $skel->currentWorld[$i] ?? null;
                $invBind = $skel->invBindWorld[$i] ?? null;
                if ($current === null || $invBind === null) {
                    $skinMats[$i] = self::identityFlat();
                    continue;
                }
                $skinMats[$i] = $current->multiply($invBind)->toArray();
            }

            $asset = $renderer->asset;
            $bindV = $asset->bindVertices;
            $bindN = $asset->bindNormals;
            $bIdx  = $asset->boneIndices;
            $bWt   = $asset->boneWeights;

            $vertCount = (int)(count($bindV) / 3);
            $deformedV = array_fill(0, $vertCount * 3, 0.0);
            $deformedN = array_fill(0, $vertCount * 3, 0.0);

            for ($v = 0; $v < $vertCount; $v++) {
                $px = $bindV[$v * 3];
                $py = $bindV[$v * 3 + 1];
                $pz = $bindV[$v * 3 + 2];

                $nx = $bindN[$v * 3];
                $ny = $bindN[$v * 3 + 1];
                $nz = $bindN[$v * 3 + 2];

                $ox = 0.0; $oy = 0.0; $oz = 0.0;
                $onx = 0.0; $ony = 0.0; $onz = 0.0;

                $bo = $v * 4;
                for ($k = 0; $k < 4; $k++) {
                    $boneIdx = $bIdx[$bo + $k];
                    if ($boneIdx < 0) {
                        continue;
                    }
                    $w = $bWt[$bo + $k];
                    if ($w <= 0.0) {
                        continue;
                    }
                    $m = $skinMats[$boneIdx];

                    // Mat4 toArray() is column-major: m[col*4 + row].
                    // Position transform (point, with translation):
                    $tx = $m[0] * $px + $m[4] * $py + $m[8]  * $pz + $m[12];
                    $ty = $m[1] * $px + $m[5] * $py + $m[9]  * $pz + $m[13];
                    $tz = $m[2] * $px + $m[6] * $py + $m[10] * $pz + $m[14];

                    // Normal transform (direction, no translation; assumes
                    // approximately rigid bones — no non-uniform scale).
                    $tnx = $m[0] * $nx + $m[4] * $ny + $m[8]  * $nz;
                    $tny = $m[1] * $nx + $m[5] * $ny + $m[9]  * $nz;
                    $tnz = $m[2] * $nx + $m[6] * $ny + $m[10] * $nz;

                    $ox += $tx * $w;
                    $oy += $ty * $w;
                    $oz += $tz * $w;
                    $onx += $tnx * $w;
                    $ony += $tny * $w;
                    $onz += $tnz * $w;
                }

                $deformedV[$v * 3]     = $ox;
                $deformedV[$v * 3 + 1] = $oy;
                $deformedV[$v * 3 + 2] = $oz;

                // Re-normalise the blended normal.
                $nl = sqrt($onx * $onx + $ony * $ony + $onz * $onz);
                if ($nl > 1e-6) {
                    $deformedN[$v * 3]     = $onx / $nl;
                    $deformedN[$v * 3 + 1] = $ony / $nl;
                    $deformedN[$v * 3 + 2] = $onz / $nl;
                }
            }

            MeshRegistry::register($renderer->outputMeshId, new MeshData(
                vertices: $deformedV,
                normals:  $deformedN,
                uvs:      $asset->uvs,
                indices:  $asset->indices,
            ));
        }
    }

    /** @return float[] */
    private static function identityFlat(): array
    {
        return [
            1.0, 0.0, 0.0, 0.0,
            0.0, 1.0, 0.0, 0.0,
            0.0, 0.0, 1.0, 0.0,
            0.0, 0.0, 0.0, 1.0,
        ];
    }
}
