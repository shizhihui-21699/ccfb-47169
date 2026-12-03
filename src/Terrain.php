<?php
declare(strict_types=1);

namespace Wam;

/**
 * 仿地飞行地形模型。
 *
 * 服务队内网没有高程服务，这里用确定性的解析地形模拟本地 DEM：
 *   z(x,y) = base + grade * (x*sin(az) + y*cos(az)) + Σ h_i * exp(-(d_i/r_i)^2)
 * 其中 az 为上坡方向的罗盘方位角（0=北，顺时针），mounds 为局部山丘。
 * 真实部署时可把 elevation() 换成读取本地 DEM 瓦片/GeoTIFF 的同一接口。
 */
final class Terrain
{
    public static function enabled(?array $spec): bool
    {
        return is_array($spec) && !empty($spec);
    }

    /** 地面高程（米，相对本地基准面）。 */
    public static function elevation(array $spec, float $x, float $y): float
    {
        $az = deg2rad((float)($spec['azimuth'] ?? 0.0));
        $upX = sin($az);
        $upY = cos($az);
        $z = (float)($spec['base'] ?? 0.0)
            + (float)($spec['grade'] ?? 0.0) * ($x * $upX + $y * $upY);

        foreach ($spec['mounds'] ?? [] as $m) {
            $dx = $x - (float)$m['x'];
            $dy = $y - (float)$m['y'];
            $r = max(1.0, (float)$m['r']);
            $h = (float)$m['h'];
            $z += $h * exp(-(($dx * $dx + $dy * $dy) / ($r * $r)));
        }
        return $z;
    }

    /** 该点地表坡度（度），用 1m 中心差分求梯度。 */
    public static function slopeDeg(array $spec, float $x, float $y, float $eps = 1.0): float
    {
        $zx1 = self::elevation($spec, $x + $eps, $y);
        $zx0 = self::elevation($spec, $x - $eps, $y);
        $zy1 = self::elevation($spec, $x, $y + $eps);
        $zy0 = self::elevation($spec, $x, $y - $eps);
        $gx = ($zx1 - $zx0) / (2.0 * $eps);
        $gy = ($zy1 - $zy0) / (2.0 * $eps);
        return rad2deg(atan(hypot($gx, $gy)));
    }

    /**
     * 生成粗分辨率高程栅格供前端渲染地形底色。
     * 返回 ['cols','rows','x0','y0','dx','dy','values'=>[[z...](j 行对应 y0+j*dy)]]
     */
    public static function grid(array $spec, array $bounds, float $cell = 20.0): array
    {
        $minX = $bounds['minX'];
        $minY = $bounds['minY'];
        $maxX = $bounds['maxX'];
        $maxY = $bounds['maxY'];
        $cols = max(2, (int)ceil(($maxX - $minX) / $cell));
        $rows = max(2, (int)ceil(($maxY - $minY) / $cell));
        $dx = ($maxX - $minX) / $cols;
        $dy = ($maxY - $minY) / $rows;
        $values = [];
        $minZ = INF;
        $maxZ = -INF;
        for ($j = 0; $j < $rows; $j++) {
            $row = [];
            $y = $minY + ($j + 0.5) * $dy;
            for ($i = 0; $i < $cols; $i++) {
                $x = $minX + ($i + 0.5) * $dx;
                $z = self::elevation($spec, $x, $y);
                $row[] = round($z, 2);
                $minZ = min($minZ, $z);
                $maxZ = max($maxZ, $z);
            }
            $values[] = $row;
        }
        return [
            'cols' => $cols,
            'rows' => $rows,
            'x0' => $minX,
            'y0' => $minY,
            'dx' => round($dx, 3),
            'dy' => round($dy, 3),
            'values' => $values,
            'min' => round($minZ, 2),
            'max' => round($maxZ, 2),
            'cell' => $cell,
        ];
    }
}
