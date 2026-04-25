<?php

declare(strict_types=1);

namespace App\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

#[Serializable]
class FirstPersonCamera extends AbstractComponent
{
    #[Property]
    public float $sensitivity = 0.002;

    #[Property]
    public float $moveSpeed = 5.0;

    /** Camera yaw — drives the view direction. In FPS this also equals the body facing. */
    #[Property]
    public float $yaw = 0.0;

    #[Property]
    public float $pitch = 0.0;

    /**
     * Body facing yaw, separate from the camera yaw so the third-person camera
     * can orbit freely while the body turns toward the walk direction. In FPS
     * mode this is kept in sync with $yaw.
     */
    #[Property]
    public float $bodyYaw = 0.0;

    /** How fast the body yaw chases its target (rad/s) in TPS. */
    #[Property]
    public float $bodyTurnRate = 10.0;

    /** Active view mode — toggled with V at runtime. */
    #[Property]
    public CameraMode $mode = CameraMode::Fps;

    /** Distance from the player when in {@see CameraMode::Tps}. Adjusted by scroll wheel. */
    #[Property]
    public float $tpsDistance = 3.5;

    /** Vertical look-at offset above the player root. Matches FPS eye height so the camera tracks the head. */
    #[Property]
    public float $tpsHeight = 0.78;

    /** Inclusive bounds for tpsDistance. */
    #[Property]
    public float $tpsMinDistance = 1.6;

    #[Property]
    public float $tpsMaxDistance = 8.0;

    /**
     * Global multiplier applied to every body-animation contribution in
     * {@see \App\System\PlayerBodySystem}: walk swing, idle breathing, the
     * jump phases and the body Y bob/dip all scale by this. 1.0 = authored
     * pose, 0.0 = mannequin, 1.5+ = caricatured. Adjust live to find the
     * right energy for the camera distance, or expose as a slider.
     */
    #[Property]
    public float $animationIntensity = 1.0;
}
