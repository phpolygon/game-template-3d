<?php

declare(strict_types=1);

namespace App\Geometry;

/**
 * Static skinning data shared across all entities driven by the same skeleton
 * template — bind-pose vertices, normals, UVs, triangle indices, and per-vertex
 * bone bindings. One SkinnedMeshAsset can drive many entities (player + NPCs of
 * the same body shape) since the deformation is computed per-entity from a
 * per-entity {@see \App\Component\Skeleton}.
 *
 * Up to four bones may influence a vertex; weights sum to ≤ 1.0. Unused slots
 * carry boneIndex = -1 and weight = 0.0.
 */
final readonly class SkinnedMeshAsset
{
    /**
     * @param float[] $bindVertices  Flat (x,y,z) per vertex, T-pose world coords.
     * @param float[] $bindNormals   Flat (nx,ny,nz) per vertex.
     * @param float[] $uvs           Flat (u,v) per vertex.
     * @param int[]   $indices       Triangle list, 3 ints per triangle.
     * @param int[]   $boneIndices   4 ints per vertex (-1 = unused).
     * @param float[] $boneWeights   4 floats per vertex.
     * @param string[] $boneNames    Bone name per index.
     */
    public function __construct(
        public array $bindVertices,
        public array $bindNormals,
        public array $uvs,
        public array $indices,
        public array $boneIndices,
        public array $boneWeights,
        public array $boneNames,
    ) {}

    public function vertexCount(): int
    {
        return (int)(count($this->bindVertices) / 3);
    }

    public function boneCount(): int
    {
        return count($this->boneNames);
    }
}
