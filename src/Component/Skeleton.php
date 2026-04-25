<?php

declare(strict_types=1);

namespace App\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\Math\Mat4;

/**
 * Skeleton state for a skinned mesh. Holds, for each bone:
 *   - bindWorld[i]    : world matrix of the bone in the rest pose (constant)
 *   - invBindWorld[i] : precomputed inverse of bindWorld[i] (constant)
 *   - currentWorld[i] : world matrix of the bone in the current pose (per-frame)
 *   - boneNames[i]    : human-readable name (used by animation systems to look
 *                       up the bone they want to drive)
 *
 * The skinning matrix that the {@see \App\System\SkinningSystem} applies to
 * vertices is `currentWorld[i] * invBindWorld[i]`.
 *
 * Bind data is set once at build time. The animation system (e.g.
 * {@see \App\System\PlayerBodySystem}) overwrites $currentWorld each frame.
 */
class Skeleton extends AbstractComponent
{
    /** @var Mat4[] */
    public array $bindWorld = [];

    /** @var Mat4[] */
    public array $invBindWorld = [];

    /** @var Mat4[] */
    public array $currentWorld = [];

    /** @var string[] */
    public array $boneNames = [];

    /** @var array<string, int> */
    public array $boneIndex = [];

    /**
     * @param array<int, Mat4>   $bindWorld
     * @param array<int, string> $boneNames
     */
    public function __construct(array $bindWorld = [], array $boneNames = [])
    {
        $this->bindWorld = $bindWorld;
        $this->boneNames = $boneNames;
        $this->invBindWorld = array_map(static fn (Mat4 $m) => $m->inverse(), $bindWorld);
        // Initialise currentWorld to the bind pose so the mesh renders correctly
        // before the first animation update.
        $this->currentWorld = $bindWorld;
        foreach ($boneNames as $i => $name) {
            $this->boneIndex[$name] = $i;
        }
    }

    public function indexOf(string $boneName): int
    {
        return $this->boneIndex[$boneName] ?? -1;
    }

    public function setCurrent(string $boneName, Mat4 $worldMatrix): void
    {
        $i = $this->boneIndex[$boneName] ?? -1;
        if ($i >= 0) {
            $this->currentWorld[$i] = $worldMatrix;
        }
    }
}
