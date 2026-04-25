<?php

declare(strict_types=1);

namespace App\Geometry;

use PHPolygon\Geometry\MeshData;

class HemisphereMesh
{
    public static function generate(float $radius, int $stacks, int $slices, float $extendDeg = 105.0): MeshData
    {
        $vertices = [];
        $normals  = [];
        $uvs      = [];
        $indices  = [];

        $maxPhi = deg2rad($extendDeg); // slightly past equator to hide edge

        for ($i = 0; $i <= $stacks; $i++) {
            $phi = $maxPhi * $i / $stacks;
            $sinPhi = sin($phi);
            $cosPhi = cos($phi);

            for ($j = 0; $j <= $slices; $j++) {
                $theta = 2.0 * M_PI * $j / $slices;
                $sinTheta = sin($theta);
                $cosTheta = cos($theta);

                $x = $cosTheta * $sinPhi;
                $y = $cosPhi;
                $z = $sinTheta * $sinPhi;

                $vertices[] = $radius * $x;
                $vertices[] = $radius * $y;
                $vertices[] = $radius * $z;
                $normals[]  = $x;
                $normals[]  = $y;
                $normals[]  = $z;
                $uvs[]      = (float)$j / $slices;
                $uvs[]      = (float)$i / $stacks;
            }
        }

        for ($i = 0; $i < $stacks; $i++) {
            for ($j = 0; $j < $slices; $j++) {
                $a = $i * ($slices + 1) + $j;
                $b = $a + ($slices + 1);

                $indices[] = $a;
                $indices[] = $b;
                $indices[] = $a + 1;
                $indices[] = $b;
                $indices[] = $b + 1;
                $indices[] = $a + 1;
            }
        }

        return new MeshData($vertices, $normals, $uvs, $indices);
    }
}
