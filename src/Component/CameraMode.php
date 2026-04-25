<?php

declare(strict_types=1);

namespace App\Component;

enum CameraMode: string
{
    case Fps = 'fps';
    case Tps = 'tps';
}
