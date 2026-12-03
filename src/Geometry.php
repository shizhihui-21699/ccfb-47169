<?php
declare(strict_types=1);

namespace Wam;

/**
 * 二维几何工具：坐标单位均为米（局部切平面，x=东，y=北）。
 * 所有方法都是纯函数，便于测试与规划器复用。
 */
final class Geometry
{
    public static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1]];
    }

    public static function sub(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1]];
    }

    public static function scale(array $a, float $s): array
    {
        return [$a[0] * $s, $a[1] * $s];
    }

    public static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1];
    }

    /** 二维叉积（z 分量），正值表示 b 在 a 的逆时针侧。 */
    public static function cross(array $a, array $b): float
    {
        return $a[0] * $b[1] - $a[1] * $b[0];
    }

    public static function len(array $v): float
    {
        return hypot($v[0], $v[1]);
    }

    public static function dist(array $a, array $b): float
    {
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    }

    public static function norm(array $v): array
    {
        $l = self::len($v);
        if ($l < 1e-12) {
            return [0.0, 0.0];
        }
        return [$v[0] / $l, $v[1] / $l];
    }

    public static function lerp(array $a, array $b, float $t): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t];
    }

    /** 鞋带公式有向面积；顶点按逆时针为正。 */
    public static function signedArea(array $poly): float
    {
        $n = count($poly);
        $s = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $a = $poly[$i];
            $b = $poly[($i + 1) % $n];
            $s += $a[0] * $b[1] - $a[1] * $b[0];
        }
        return $s / 2.0;
    }

    public static function area(array $poly): float
    {
        return abs(self::signedArea($poly));
    }

    public static function centroid(array $poly): array
    {
        $n = count($poly);
        $cx = $cy = 0.0;
        foreach ($poly as $p) {
            $cx += $p[0];
            $cy += $p[1];
        }
        return [$cx / $n, $cy / $n];
    }

    /** 射线法判断点是否在多边形内（边界算内）。 */
    public static function pointInPolygon(array $p, array $poly): bool
    {
        $x = $p[0];
        $y = $p[1];
        $inside = false;
        $n = count($poly);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = $poly[$i][0];
            $yi = $poly[$i][1];
            $xj = $poly[$j][0];
            $yj = $poly[$j][1];
            $crosses = (($yi > $y) !== ($yj > $y))
                && ($x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi);
            if ($crosses) {
                $inside = !$inside;
            }
        }
        return $inside;
    }

    /**
     * 无限直线 O + t*D 与多边形的交区间（t 参数，D 不必单位化）。
     * 用 crossings + 中点 inside 判定，天然支持凹多边形。
     * 返回 [[t0,t1], ...]（已排序、互不重叠）。
     */
    public static function linePolygonIntervals(array $o, array $d, array $poly): array
    {
        $ts = [];
        $n = count($poly);
        for ($i = 0; $i < $n; $i++) {
            $a = $poly[$i];
            $b = $poly[($i + 1) % $n];
            $e = self::sub($b, $a);
            $den = self::cross($d, $e);
            if (abs($den) < 1e-10) {
                continue; // 平行
            }
            $ao = self::sub($a, $o);
            $t = self::cross($ao, $e) / $den;
            $u = self::cross($ao, $d) / $den;
            if ($u >= -1e-9 && $u <= 1.0 + 1e-9) {
                $ts[] = $t;
            }
        }
        sort($ts);
        // 去重（顶点恰好落在直线上会产生重复交点）
        $uniq = [];
        foreach ($ts as $t) {
            if (!$uniq || abs($t - end($uniq)) > 1e-6) {
                $uniq[] = $t;
            }
        }
        $intervals = [];
        for ($k = 0; $k + 1 < count($uniq); $k++) {
            $t0 = $uniq[$k];
            $t1 = $uniq[$k + 1];
            if ($t1 - $t0 < 1e-7) {
                continue;
            }
            $mid = self::add($o, self::scale($d, ($t0 + $t1) / 2.0));
            if (self::pointInPolygon($mid, $poly)) {
                $intervals[] = [$t0, $t1];
            }
        }
        return self::mergeIntervals($intervals);
    }

    /**
     * 直线 O + t*D（D 任意）与圆 (C,r) 的交区间；无交点返回 null。
     */
    public static function lineCircleInterval(array $o, array $d, array $c, float $r): ?array
    {
        $oc = self::sub($o, $c);
        $a = self::dot($d, $d);
        if ($a < 1e-12) {
            return null;
        }
        $b = 2.0 * self::dot($oc, $d);
        $cc = self::dot($oc, $oc) - $r * $r;
        $disc = $b * $b - 4.0 * $a * $cc;
        if ($disc < -1e-9) {
            return null;
        }
        $sq = sqrt(max(0.0, $disc));
        $t0 = (-$b - $sq) / (2.0 * $a);
        $t1 = (-$b + $sq) / (2.0 * $a);
        return [$t0, $t1];
    }

    /** 合并一组区间。 */
    public static function mergeIntervals(array $intervals): array
    {
        if (!$intervals) {
            return [];
        }
        usort($intervals, fn($x, $y) => $x[0] <=> $y[0]);
        $out = [];
        foreach ($intervals as $iv) {
            if (!$out || $iv[0] > end($out)[1] + 1e-7) {
                $out[] = [$iv[0], $iv[1]];
            } else {
                $out[count($out) - 1][1] = max(end($out)[1], $iv[1]);
            }
        }
        return $out;
    }

    /** 从 base 区间中挖掉 cuts 区间，返回剩余片段。 */
    public static function subtractIntervals(array $base, array $cuts): array
    {
        $cuts = self::mergeIntervals($cuts);
        $out = [];
        foreach ($base as [$l, $r]) {
            $pieces = [[$l, $r]];
            foreach ($cuts as [$cl, $cr]) {
                $next = [];
                foreach ($pieces as [$pl, $pr]) {
                    if ($cr <= $pl + 1e-9 || $cl >= $pr - 1e-9) {
                        $next[] = [$pl, $pr];
                        continue;
                    }
                    if ($cl > $pl + 1e-9) {
                        $next[] = [$pl, min($cl, $pr)];
                    }
                    if ($cr < $pr - 1e-9) {
                        $next[] = [max($cr, $pl), $pr];
                    }
                }
                $pieces = $next;
            }
            foreach ($pieces as [$pl, $pr]) {
                if ($pr - $pl > 1e-6) {
                    $out[] = [$pl, $pr];
                }
            }
        }
        return $out;
    }

    /** 点到线段的最短距离。 */
    public static function distancePointSegment(array $p, array $a, array $b): float
    {
        $ab = self::sub($b, $a);
        $l2 = self::dot($ab, $ab);
        if ($l2 < 1e-12) {
            return self::dist($p, $a);
        }
        $t = max(0.0, min(1.0, self::dot(self::sub($p, $a), $ab) / $l2));
        $proj = self::add($a, self::scale($ab, $t));
        return self::dist($p, $proj);
    }

    public static function polylineLength(array $pts): float
    {
        $s = 0.0;
        for ($i = 1, $n = count($pts); $i < $n; $i++) {
            $s += self::dist($pts[$i - 1], $pts[$i]);
        }
        return $s;
    }

    /**
     * 圆上从 p1 到 p2 的短弧内插点（不含端点，端点由调用方追加）。
     */
    public static function arcInteriorPoints(array $center, float $r, array $p1, array $p2, int $steps = 10): array
    {
        $a1 = atan2($p1[1] - $center[1], $p1[0] - $center[0]);
        $a2 = atan2($p2[1] - $center[1], $p2[0] - $center[0]);
        $delta = atan2(sin($a2 - $a1), cos($a2 - $a1)); // 归一到 [-π, π]，取短弧
        $pts = [];
        for ($k = 1; $k < $steps; $k++) {
            $ang = $a1 + $delta * ($k / $steps);
            $pts[] = [$center[0] + $r * cos($ang), $center[1] + $r * sin($ang)];
        }
        return $pts;
    }

    /**
     * 生成从 a 到 b 的避让折线：直连段若进入任一圆形禁飞区（圆半径已是
     * 含安全距离的避让半径），则在交点处沿圆周边短弧绕飞。
     * circles 元素：['x'=>float,'y'=>float,'r'=>float] 或 [x,y,r]。
     */
    public static function connectorPath(array $a, array $b, array $circles): array
    {
        $norm = [];
        foreach ($circles as $c) {
            if (is_array($c) && isset($c['x'])) {
                $norm[] = ['c' => [$c['x'], $c['y']], 'r' => (float)$c['r']];
            } else {
                $norm[] = ['c' => [$c[0], $c[1]], 'r' => (float)$c[2]];
            }
        }

        $path = [$a];
        $cur = $a;
        for ($iter = 0; $iter < 16; $iter++) {
            if (self::dist($cur, $b) < 1e-6) {
                break;
            }
            $d = self::sub($b, $cur);
            $hit = null;
            foreach ($norm as $ci) {
                $iv = self::lineCircleInterval($cur, $d, $ci['c'], $ci['r']);
                if ($iv === null) {
                    continue;
                }
                [$t1, $t2] = $iv;
                $lo = max(0.0, $t1);
                $hi = min(1.0, $t2);
                if ($lo < $hi - 1e-8 && ($hit === null || $t1 < $hit['t1'])) {
                    $hit = ['t1' => $t1, 't2' => $t2, 'c' => $ci['c'], 'r' => $ci['r']];
                }
            }
            if ($hit === null) {
                $path[] = $b;
                break;
            }
            $pEnter = self::add($cur, self::scale($d, $hit['t1']));
            $pExit = self::add($cur, self::scale($d, $hit['t2']));
            $path[] = $pEnter;
            foreach (self::arcInteriorPoints($hit['c'], $hit['r'], $pEnter, $pExit, 10) as $ap) {
                $path[] = $ap;
            }
            $path[] = $pExit;
            $cur = $pExit;
        }
        if (self::dist(end($path), $b) > 1e-6) {
            $path[] = $b;
        }
        // 去掉连续重合点
        $clean = [];
        foreach ($path as $p) {
            if (!$clean || self::dist(end($clean), $p) > 1e-6) {
                $clean[] = $p;
            }
        }
        return $clean;
    }

    /** 把一个多边形整体平移。 */
    public static function translatePolygon(array $poly, array $delta): array
    {
        return array_map(fn($p) => self::add($p, $delta), $poly);
    }

    /** 角度（度，数学坐标：0=东，逆时针）转罗盘方位角（0=北，顺时针）。 */
    public static function mathToCompass(float $alphaDeg): float
    {
        return fmod(fmod(90.0 - $alphaDeg, 360.0) + 360.0, 360.0);
    }

    /** 罗盘方位角（0=北顺时针）转数学角（0=东逆时针）。 */
    public static function compassToMath(float $azDeg): float
    {
        return fmod(fmod(90.0 - $azDeg, 360.0) + 360.0, 360.0);
    }
}
