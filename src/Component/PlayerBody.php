<?php

declare(strict_types=1);

namespace App\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Marker on the entity that owns the player's skinned body — its
 * {@see Skeleton} and {@see SkinnedMeshRenderer}. The
 * {@see \App\System\PlayerBodySystem} uses this marker to find the body and
 * writes bone transforms into the Skeleton each frame.
 *
 * The matching Player entity (with FirstPersonCamera + CharacterController3D)
 * is referenced by name so the body can sit on a separate Transform3D — the
 * Player's Transform3D carries camera pitch/yaw which we don't want applied
 * to the body mesh, since the body is rotated via its root bone instead.
 */
#[Serializable]
class PlayerBody extends AbstractComponent
{
    /** Name of the Player entity this body should follow. */
    #[Property]
    public string $playerEntityName = 'Player';

    public function __construct(string $playerEntityName = 'Player')
    {
        $this->playerEntityName = $playerEntityName;
    }
}
