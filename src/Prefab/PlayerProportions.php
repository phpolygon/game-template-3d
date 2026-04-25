<?php

declare(strict_types=1);

namespace App\Prefab;

/**
 * Skeleton proportions for a {@see PlayerBuilder}-built humanoid, derived from
 * the capsule height. Shared between PlayerBuilder (mesh placement) and
 * PlayerBodySystem (chain animation) so both stay in sync when the player
 * height changes.
 *
 * Y values are in the player's local frame, capsule centred at y=0:
 *   foot plane = -halfH, hipY ≈ 0, shoulderY ≈ +0.5, neckY ≈ shoulderY + 0.18.
 */
final class PlayerProportions
{
    public float $halfHeight;
    public float $hipY;
    public float $shoulderY;
    public float $neckY;

    public float $shoulderHalfWidth;
    public float $hipHalfWidth;

    public float $upperArmLen;
    public float $forearmLen;
    public float $handForwardOffset;
    public float $handHeight;

    public float $upperLegLen;
    public float $shinLen;
    public float $footForwardOffset;
    public float $footHeight;

    public static function for(float $height): self
    {
        $p = new self();
        $p->halfHeight = $height * 0.5;

        // Anchors — keep in lockstep with the values used by the original
        // single-segment build so the body sits on the feet plane.
        $p->hipY      = -$p->halfHeight + 0.88;
        $p->shoulderY = $p->hipY + 0.50;
        $p->neckY     = $p->shoulderY + 0.18;

        $p->shoulderHalfWidth = 0.23;
        $p->hipHalfWidth      = 0.085;

        // Total arm length 0.65 split into upper (0.32) + forearm (0.30) +
        // ~0.03 wrist gap. Hand box: 0.10 tall, 0.14 long.
        $p->upperArmLen       = 0.32;
        $p->forearmLen        = 0.30;
        $p->handHeight        = 0.05; // half of mesh scale.y * 2
        $p->handForwardOffset = 0.0;

        // Total leg length pivot→ankle = $p->hipY - (-halfH + 0.08).
        $totalLegLen = $p->hipY - (-$p->halfHeight + 0.08);
        $p->upperLegLen = $totalLegLen * 0.52;
        $p->shinLen     = $totalLegLen * 0.48;

        // Foot mesh is 0.08 tall, 0.24 long; toe extends past ankle.
        $p->footHeight        = 0.04;
        $p->footForwardOffset = 0.06;

        return $p;
    }
}
