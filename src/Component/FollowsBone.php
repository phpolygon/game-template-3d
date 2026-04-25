<?php

declare(strict_types=1);

namespace App\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * Attaches an entity's transform to a bone of the player's skeleton.
 *
 * Used for accessory geometry (eyes, glasses, hat) that needs its own
 * material — and therefore can't be merged into the skinned mesh — but should
 * still track a particular bone (e.g. the head) every frame.
 *
 * The {@see \App\System\FollowsBoneSystem} reads the {@see Skeleton} on the
 * player body entity, looks up $boneName, and writes both the position and
 * rotation onto this entity's Transform3D, offset by $localOffset (in the
 * bone's local frame).
 */
#[Serializable]
class FollowsBone extends AbstractComponent
{
    #[Property]
    public string $boneName = '';

    /** Position offset in the bone's local frame at bind. */
    #[Property]
    public Vec3 $localOffset;

    /** Collapse to zero scale when the player camera is in first-person view. */
    #[Property]
    public bool $hideInFirstPerson = false;

    /** Captured on first update so hideInFirstPerson can restore the authored size. */
    public ?Vec3 $baseScale = null;

    public function __construct(
        string $boneName = '',
        ?Vec3 $localOffset = null,
        bool $hideInFirstPerson = false,
    ) {
        $this->boneName = $boneName;
        $this->localOffset = $localOffset ?? Vec3::zero();
        $this->hideInFirstPerson = $hideInFirstPerson;
    }
}
