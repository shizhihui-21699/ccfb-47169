<?php
declare(strict_types=1);

namespace Wam;

/**
 * 植保航线规划引擎（离线、无外部依赖）。
 *
 * 规划流程：
 *  1. 归一化任务参数（喷幅/重叠/药箱/亩用药量/风/缓冲带/障碍物安全半径/地形）。
 *  2. 在“航向角 × 行距”网格上枚举候选方案；航向角同时纳入多边形边的平行方向。
 *  3. 每个候选：旋转坐标系做平行扫描线，用多边形求交得到地块内线段，
 *     再挖掉漂移缓冲带四边形与障碍物安全圆（线段级保证净空），
 *     障碍缺口用圆弧避让折线连接；蛇形排序后用动态规划按药箱容量分组，
 *     把中途加药点尽量安排在靠近起降点的航线端头。
 *  4. 用 1m 栅格对喷幅胶囊做覆盖计数，实算漏喷/重喷/地外喷洒/缓冲带侵入。
 *  5. 综合代价（转弯 + 漏喷率 + 重喷率 + 转场距离 + 加药次数）选最优；
 *     坡地逐航段采样地形高程，输出仿地高度剖面与坡度告警。
 */
final class Planner
{
    /** 药箱可用系数（留少量余量）。 */
    public const TANK_USABLE = 0.92;
    /** 每次中途加药在代价中的距离当量（分钟级操作折算，米）。 */
    private const REFILL_PENALTY_M = 120.0;
    /** 非航线端头（障碍缺口/段中）加药的额外惩罚。 */
    private const MIDBREAK_PENALTY_M = 600.0;

    public function plan(array $req): array
    {
        $t0 = microtime(true);
        $ctx = $this->normalize($req);
        $masks = $this->buildMasks($ctx);
        $search = $this->search($ctx, $masks);

        if ($ctx['forceAlpha'] !== null) {
            $forcedSpacing = $ctx['forceSpacing'] ?? $ctx['spacingNominal'];
            $selected = $this->evaluate($ctx['forceAlpha'], $forcedSpacing, $ctx, $masks);
            $forcedSummary = $this->summary($selected, true);
            // 若强制方案不在搜索榜里，插到候选最前并标记
            $found = false;
            foreach ($search['candidates'] as &$c) {
                if (abs($c['alpha'] - $forcedSummary['alpha']) < 0.6
                    && abs($c['spacing'] - $forcedSummary['spacing']) < 0.06) {
                    $c['forced'] = true;
                    $found = true;
                }
            }
            unset($c);
            if (!$found) {
                array_unshift($search['candidates'], $forcedSummary);
            }
            $selectedIsForced = true;
        } else {
            $selected = $search['best'];
            $selectedIsForced = false;
        }

        $response = $this->assemble($ctx, $selected, $search['candidates'], $selectedIsForced, $search['allCount']);
        $response['timingMs'] = (int)round((microtime(true) - $t0) * 1000);
        return $response;
    }

    // ------------------------------------------------------------------
    // 参数归一化
    // ------------------------------------------------------------------

    private function normalize(array $req): array
    {
        $plot = $req['plot'] ?? null;
        if (!is_array($plot)) {
            $plotId = (string)($req['plotId'] ?? '');
            $plot = $plotId !== '' ? PlotData::get($plotId) : null;
        }
        if (!is_array($plot) || empty($plot['vertices'])) {
            throw new \InvalidArgumentException('未知地块：请提供 plotId 或完整 plot 坐标');
        }

        $swath = (float)($req['swathWidth'] ?? $plot['swathWidth'] ?? 6.0);
        if ($swath <= 0) {
            throw new \InvalidArgumentException('喷幅必须大于 0');
        }

        $overlap = (float)($req['overlapRate'] ?? $plot['overlapRate'] ?? 0.15);
        if ($overlap > 1.0) {
            $overlap /= 100.0; // 容忍传 15 表示 15%
        }
        $overlap = max(0.0, min(0.6, $overlap));

        $spacingNominal = round($swath * (1.0 - $overlap), 3);
        $forceSpacing = isset($req['spacing']) ? (float)$req['spacing'] : null;

        $tankL = (float)($req['tankL'] ?? $plot['tankL'] ?? 16.0);
        $doseMu = (float)($req['doseLPerMu'] ?? $plot['doseLPerMu'] ?? 1.5);
        $dose = $doseMu / 666.6667; // 升/平方米

        $wind = $req['wind'] ?? $plot['wind'] ?? ['fromAzimuth' => 270, 'speed' => 2.0];
        $windFrom = (float)($wind['fromAzimuth'] ?? 270);
        $windSpeed = (float)($wind['speed'] ?? 0.0);
        $windTo = fmod($windFrom + 180.0, 360.0);
        $driftDir = [sin(deg2rad($windTo)), cos(deg2rad($windTo))];

        $bufferW = (float)($req['driftBufferM'] ?? $plot['driftBufferM'] ?? 0.0);

        $home = $req['home'] ?? ($plot['home'] ?? ['x' => 0.0, 'y' => 0.0]);
        // Geometry 内核统一使用 [x, y] 列表；对外响应时再转成 {x,y}
        $home = [(float)$home['x'], (float)$home['y']];

        $obstacles = $req['obstacles'] ?? $plot['obstacles'] ?? [];
        $circles = [];
        foreach ($obstacles as $o) {
            $r = (float)($o['exclusionR'] ?? ((float)($o['radius'] ?? 1.0) + (float)($o['safety'] ?? 3.0)));
            $circles[] = [
                'id' => (string)($o['id'] ?? 'obs'),
                'name' => (string)($o['name'] ?? '障碍物'),
                'type' => (string)($o['type'] ?? 'tree'),
                'x' => (float)$o['x'],
                'y' => (float)$o['y'],
                'radius' => (float)($o['radius'] ?? 1.0),
                'safety' => (float)($o['safety'] ?? 3.0),
                'r' => $r,
            ];
        }

        // 漂移缓冲带：沿所有“朝外法线与漂移方向同向”的地块边，向内生成宽度 B 的条带四边形
        $driftQuads = [];
        if ($bufferW > 0.0) {
            $P = $plot['vertices'];
            $n = count($P);
            for ($i = 0; $i < $n; $i++) {
                $a = $P[$i];
                $b = $P[(($i + 1) % $n)];
                $e = Geometry::sub($b, $a);
                if (Geometry::len($e) < 1e-9) {
                    continue;
                }
                // 地块顶点按逆时针给出时，边的外法线为 (ey, -ex)
                $out = Geometry::norm([$e[1], -$e[0]]);
                if (Geometry::dot($out, $driftDir) < 0.2) {
                    continue;
                }
                $inward = [-$out[0], -$out[1]];
                $ap = Geometry::add($a, Geometry::scale($inward, $bufferW));
                $bp = Geometry::add($b, Geometry::scale($inward, $bufferW));
                $driftQuads[] = [$a, $b, $bp, $ap];
            }
        }

        $terrain = array_key_exists('terrain', $req) ? $req['terrain'] : ($plot['terrain'] ?? null);
        if (is_bool($terrain) && $terrain === false) {
            $terrain = null;
        }
        $terrainEnabled = Terrain::enabled(is_array($terrain) ? $terrain : null);

        // 栅格覆盖统计网格（固定世界坐标，所有候选共用，保证可比）
        $px = array_column($plot['vertices'], 0);
        $py = array_column($plot['vertices'], 1);
        $cell = max(0.5, (float)($req['rasterCell'] ?? 1.0));
        $pad = $swath;
        $minX = min($px) - $pad;
        $maxX = max($px) + $pad;
        $minY = min($py) - $pad;
        $maxY = max($py) + $pad;
        $cols = max(2, (int)ceil(($maxX - $minX) / $cell));
        $rows = max(2, (int)ceil(($maxY - $minY) / $cell));

        return [
            'req' => $req,
            'plot' => $plot,
            'plotId' => $plot['id'] ?? null,
            'swath' => $swath,
            'overlap' => $overlap,
            'spacingNominal' => $spacingNominal,
            'forceSpacing' => $forceSpacing,
            'tankL' => $tankL,
            'doseMu' => $doseMu,
            'dose' => $dose,
            'capVolume' => $tankL * self::TANK_USABLE,
            'windFrom' => $windFrom,
            'windTo' => $windTo,
            'windSpeed' => $windSpeed,
            'driftDir' => $driftDir,
            'bufferW' => $bufferW,
            'home' => $home,
            'obstacles' => $circles,
            'circles' => $circles,
            'driftQuads' => $driftQuads,
            'terrain' => $terrainEnabled ? $terrain : null,
            'agl' => (float)($req['agl'] ?? 2.5),
            'maxSlopeWarn' => (float)($req['maxSlopeDeg'] ?? 12.0),
            'edgeExtend' => (float)($req['edgeExtendM'] ?? 1.0),
            'angleStep' => max(1.0, (float)($req['angleStep'] ?? 4.0)),
            'forceAlpha' => isset($req['headingAngle']) ? (float)$req['headingAngle'] : null,
            'grid' => [
                'minX' => $minX, 'minY' => $minY, 'maxX' => $maxX, 'maxY' => $maxY,
                'cell' => $cell, 'cols' => $cols, 'rows' => $rows,
            ],
            'muPerM2' => 1.0 / 666.6667,
        ];
    }

    /** 一次性构建地块/缓冲带掩膜。 */
    private function buildMasks(array $ctx): array
    {
        $g = $ctx['grid'];
        $n = $g['cols'] * $g['rows'];
        $plotMask = array_fill(0, $n, 0);
        $bufferMask = array_fill(0, $n, 0);
        $P = $ctx['plot']['vertices'];
        for ($j = 0; $j < $g['rows']; $j++) {
            $y = $g['minY'] + ($j + 0.5) * $g['cell'];
            for ($i = 0; $i < $g['cols']; $i++) {
                $x = $g['minX'] + ($i + 0.5) * $g['cell'];
                $idx = $j * $g['cols'] + $i;
                if (!Geometry::pointInPolygon([$x, $y], $P)) {
                    continue;
                }
                $plotMask[$idx] = 1;
                foreach ($ctx['driftQuads'] as $q) {
                    if (Geometry::pointInPolygon([$x, $y], $q)) {
                        $bufferMask[$idx] = 1;
                        break;
                    }
                }
            }
        }
        return ['plot' => $plotMask, 'buffer' => $bufferMask];
    }

    // ------------------------------------------------------------------
    // 候选搜索
    // ------------------------------------------------------------------

    private function spacingChoices(array $ctx): array
    {
        $W = $ctx['swath'];
        $r = $ctx['overlap'];
        $factors = [
            max(0.72, 1.0 - $r - 0.06),
            1.0 - $r,
            min(0.98, 1.0 - $r + 0.06),
        ];
        $out = [];
        foreach ($factors as $f) {
            $sp = round($W * $f, 2);
            if ($sp > 0.5 && !in_array($sp, $out, true)) {
                $out[] = $sp;
            }
        }
        return $out;
    }

    private function search(array $ctx, array $masks): array
    {
        $angles = [];
        for ($a = 0.0; $a < 180.0 - 1e-9; $a += $ctx['angleStep']) {
            $angles[] = round($a, 2);
        }
        // 显式加入所有地块边的平行方向（最优航向通常贴近最长边）
        $P = $ctx['plot']['vertices'];
        $n = count($P);
        for ($i = 0; $i < $n; $i++) {
            $e = Geometry::sub($P[(($i + 1) % $n)], $P[$i]);
            $ang = rad2deg(atan2($e[1], $e[0]));
            $ang = fmod($ang, 180.0);
            if ($ang < 0) {
                $ang += 180.0;
            }
            $angles[] = round($ang, 2);
        }
        $angles = array_values(array_unique($angles));
        sort($angles);

        $spacings = $this->spacingChoices($ctx);
        $candidates = [];
        $best = null;

        $run = function (float $alpha, float $sp) use ($ctx, $masks, &$candidates, &$best) {
            $ev = $this->evaluate($alpha, $sp, $ctx, $masks);
            $sum = $this->summary($ev, false);
            $candidates[] = $sum;
            if ($best === null || $sum['score'] < $best['score']) {
                $best = $ev;
            }
        };

        foreach ($angles as $a) {
            foreach ($spacings as $sp) {
                $run($a, $sp);
            }
        }

        // 粗搜最优航向附近 1° 精修
        $bestAlpha = $this->summary($best, false)['alpha'];
        foreach (range($bestAlpha - 4.0, $bestAlpha + 4.0, 1.0) as $a) {
            $aa = fmod($a + 180.0, 180.0);
            if ($aa < 0) {
                $aa += 180.0;
            }
            foreach ($spacings as $sp) {
                $run(round($aa, 2), $sp);
            }
        }

        // 去重 + 排序
        $seen = [];
        $uniq = [];
        foreach ($candidates as $c) {
            $key = sprintf('%.1f|%.2f', $c['alpha'], $c['spacing']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $uniq[] = $c;
        }
        usort($uniq, fn($a, $b) => $a['score'] <=> $b['score']);
        foreach ($uniq as $i => &$c) {
            $c['rank'] = $i + 1;
            $c['isBest'] = ($i === 0);
        }
        unset($c);

        return ['candidates' => array_slice($uniq, 0, 15), 'allCount' => count($uniq), 'best' => $best];
    }

    private function summary(array $ev, bool $forced): array
    {
        $m = $ev['metrics'];
        return [
            'alpha' => round($ev['alpha'], 2),
            'compass' => round(Geometry::mathToCompass($ev['alpha']), 1),
            'spacing' => $ev['spacing'],
            'overlapWidth' => round($ev['swath'] - $ev['spacing'], 2),
            'rows' => $m['rows'],
            'sprayPasses' => $m['sprayPasses'],
            'turns' => $m['turns'],
            'headlandTurns' => $m['headlandTurns'],
            'detours' => $m['detours'],
            'missAreaM2' => $m['missAreaM2'],
            'missRate' => round($m['missRate'], 4),
            'overlapAreaM2' => $m['overlapAreaM2'],
            'overlapRate' => round($m['overlapRate'], 4),
            'oversprayAreaM2' => $m['oversprayAreaM2'],
            'ferryM' => $m['ferryM'],
            'refillCount' => $m['refillCount'],
            'loadCount' => $m['loadCount'],
            'score' => round($ev['score'], 4),
            'forced' => $forced,
            'rank' => null,
            'isBest' => false,
        ];
    }

    // ------------------------------------------------------------------
    // 单候选评估
    // ------------------------------------------------------------------

    private function evaluate(float $alpha, float $spacing, array $ctx, array $masks): array
    {
        [$rows, $h, $n] = $this->buildRows($ctx, $alpha, $spacing);
        $raster = $this->rasterMetrics($ctx, $masks, $rows);

        // 四种蛇形起点/方向组合，取加药转场代价最小的一种
        $variants = [];
        $bestVariant = null;
        foreach ([false, true] as $reverse) {
            foreach ([1, -1] as $phase) {
                $v = $this->buildVariant($ctx, $rows, $spacing, $reverse, $phase);
                $variants[] = $v;
                if ($bestVariant === null || $v['dpCost'] < $bestVariant['dpCost']) {
                    $bestVariant = $v;
                }
            }
        }
        $v = $bestVariant;

        // 地形剖面
        $maxSlope = 0.0;
        $worstProfile = null;
        if ($ctx['terrain']) {
            foreach ($v['legs'] as &$leg) {
                $prof = [];
                $lp = max(2, (int)ceil($leg['length'] / 12.0) + 1);
                $legMax = 0.0;
                for ($k = 0; $k < $lp; $k++) {
                    $t = $k / ($lp - 1);
                    $p = Geometry::lerp($leg['a'], $leg['b'], $t);
                    $z = Terrain::elevation($ctx['terrain'], $p[0], $p[1]);
                    $sl = Terrain::slopeDeg($ctx['terrain'], $p[0], $p[1]);
                    $legMax = max($legMax, $sl);
                    $prof[] = [
                        'd' => round($leg['length'] * $t, 1),
                        'z' => round($z, 2),
                        'alt' => round($z + $ctx['agl'], 2),
                        'slope' => round($sl, 1),
                    ];
                }
                $leg['profile'] = $prof;
                $leg['maxSlope'] = round($legMax, 1);
                if ($legMax > $maxSlope) {
                    $maxSlope = $legMax;
                    $worstProfile = ['legId' => $leg['id'], 'profile' => $prof];
                }
            }
            unset($leg);
        } else {
            foreach ($v['legs'] as &$leg) {
                $leg['maxSlope'] = 0.0;
            }
            unset($leg);
        }

        // 障碍物净空校核（喷洒航段中心线到障碍物中心的最小距离）
        $clearance = [];
        $minClear = INF;
        foreach ($ctx['obstacles'] as $o) {
            $md = INF;
            foreach ($v['legs'] as $leg) {
                $md = min($md, Geometry::distancePointSegment(
                    [$o['x'], $o['y']], $leg['a'], $leg['b']
                ));
            }
            $clearance[$o['id']] = round($md, 2);
            $minClear = min($minClear, $md - $o['r']);
        }

        $plotArea = Geometry::area($ctx['plot']['vertices']);
        $requiredArea = max(1.0, $raster['requiredCells'] * $ctx['grid']['cell'] ** 2);
        $metrics = [
            'plotAreaM2' => (int)round($plotArea),
            'plotAreaMu' => round($plotArea * $ctx['muPerM2'], 1),
            'plannedAreaM2' => (int)round(array_sum(array_map(fn($l) => $l['length'], $v['legs'])) * $spacing),
            'sprayLengthM' => (int)round(array_sum(array_map(fn($l) => $l['length'], $v['legs']))),
            'chemicalL' => round(array_sum(array_map(fn($l) => $l['volume'], $v['legs'])), 1),
            'rows' => count($rows),
            'sprayPasses' => count($v['legs']),
            'turns' => count($v['connectors']),
            'headlandTurns' => $v['headlandTurns'],
            'detours' => $v['detours'],
            'missAreaM2' => $raster['missAreaM2'],
            'missRate' => $raster['missAreaM2'] / $requiredArea,
            'overlapAreaM2' => $raster['overlapAreaM2'],
            'overlapRate' => $raster['overlapAreaM2'] / $plotArea,
            'oversprayAreaM2' => $raster['oversprayAreaM2'],
            'bufferSprayedAreaM2' => $raster['bufferSprayedAreaM2'],
            'ferryM' => (int)round($v['ferryM']),
            'refillCount' => $v['refillCount'],
            'loadCount' => $v['loadCount'],
            'maxSlopeDeg' => round($maxSlope, 1),
            'minClearanceMarginM' => round($minClear, 2),
        ];

        $score =
            1.2 * ($metrics['turns'] / 30.0)
            + 2.2 * $metrics['missRate']
            + 1.0 * $metrics['overlapRate']
            + 0.5 * ($metrics['ferryM'] / 4000.0)
            + 0.35 * ($metrics['refillCount'] / 4.0);

        return [
            'alpha' => $alpha,
            'spacing' => $spacing,
            'swath' => $ctx['swath'],
            'h' => $h,
            'n' => $n,
            'rows' => $rows,
            'variant' => $v,
            'metrics' => $metrics,
            'clearance' => $clearance,
            'worstProfile' => $worstProfile,
            'score' => $score,
        ];
    }

    /** 扫描线求交 + 缓冲/障碍挖除 + 边界外扩。 */
    private function buildRows(array $ctx, float $alpha, float $spacing): array
    {
        $h = [cos(deg2rad($alpha)), sin(deg2rad($alpha))];
        $n = [-$h[1], $h[0]];
        $P = $ctx['plot']['vertices'];
        $qProj = array_map(fn($p) => Geometry::dot($p, $n), $P);
        $qmin = min($qProj);
        $qmax = max($qProj);
        $W = $ctx['swath'];

        $rows = [];
        $q = $qmin + $W / 2.0; // 首条线喷幅边缘恰好贴住最小投影边
        $rowId = 0;
        while ($q < $qmax + $W / 2.0 - 1e-9) {
            $o = Geometry::scale($n, $q);
            $base = Geometry::linePolygonIntervals($o, $h, $P);

            $cuts = [];
            foreach ($ctx['driftQuads'] as $qpoly) {
                foreach (Geometry::linePolygonIntervals($o, $h, $qpoly) as $iv) {
                    $cuts[] = $iv;
                }
            }
            foreach ($ctx['circles'] as $c) {
                $iv = Geometry::lineCircleInterval($o, $h, [$c['x'], $c['y']], $c['r']);
                if ($iv !== null) {
                    $cuts[] = $iv;
                }
            }
            $pieces = Geometry::subtractIntervals($base, $cuts);

            $segs = [];
            foreach ($pieces as [$t0, $t1]) {
                [$t0, $t1] = $this->extendAtPlotEnds($ctx, $o, $h, $base, $t0, $t1);
                $len = $t1 - $t0;
                if ($len < 0.5) {
                    continue;
                }
                $segs[] = [
                    't0' => $t0,
                    't1' => $t1,
                    'p0' => Geometry::add($o, Geometry::scale($h, $t0)),
                    'p1' => Geometry::add($o, Geometry::scale($h, $t1)),
                    'length' => $len,
                ];
            }
            if ($segs) {
                $rows[] = ['id' => $rowId++, 'q' => round($q, 2), 'segments' => $segs];
            }
            $q += $spacing;
        }
        return [$rows, $h, $n];
    }

    /**
     * 若片段端点本来就是地块边界交点，则沿航向向外外扩 edgeExtend 米
     * （补偿喷幅边缘/启闭滞后、减少边角漏喷）；外扩点不得进入缓冲带或障碍安全圆。
     */
    private function extendAtPlotEnds(array $ctx, array $o, array $h, array $base, float $t0, float $t1): array
    {
        $e = $ctx['edgeExtend'];
        $safe = function (float $t) use ($ctx, $o, $h): bool {
            $p = Geometry::add($o, Geometry::scale($h, $t));
            foreach ($ctx['driftQuads'] as $q) {
                if (Geometry::pointInPolygon($p, $q)) {
                    return false;
                }
            }
            foreach ($ctx['circles'] as $c) {
                if (Geometry::dist($p, [$c['x'], $c['y']]) < $c['r'] - 0.05) {
                    return false;
                }
            }
            return true;
        };

        $isPlotEnd = function (float $t) use ($base): bool {
            foreach ($base as [$b0, $b1]) {
                if (abs($t - $b0) < 1e-4 || abs($t - $b1) < 1e-4) {
                    return true;
                }
            }
            return false;
        };

        if ($isPlotEnd($t0)) {
            $nt = $t0 - $e;
            $mid = ($nt + $t0) / 2.0;
            if ($safe($nt) && $safe($mid)) {
                $t0 = $nt;
            }
        }
        if ($isPlotEnd($t1)) {
            $nt = $t1 + $e;
            $mid = ($nt + $t1) / 2.0;
            if ($safe($nt) && $safe($mid)) {
                $t1 = $nt;
            }
        }
        return [$t0, $t1];
    }

    /** 栅格喷幅覆盖计数，返回漏/重/地外/缓冲侵入面积。 */
    private function rasterMetrics(array $ctx, array $masks, array $rows): array
    {
        $g = $ctx['grid'];
        $cell = $g['cell'];
        $cols = $g['cols'];
        $rowsN = $g['rows'];
        $minX = $g['minX'];
        $minY = $g['minY'];
        $cov = array_fill(0, $cols * $rowsN, 0);
        $hw = $ctx['swath'] / 2.0 + 0.25 * $cell;
        $hw2 = $hw * $hw;

        foreach ($rows as $row) {
            foreach ($row['segments'] as $s) {
                $ax = $s['p0'][0];
                $ay = $s['p0'][1];
                $bx = $s['p1'][0];
                $by = $s['p1'][1];
                $x0i = max(0, (int)floor((min($ax, $bx) - $hw - $minX) / $cell));
                $x1i = min($cols - 1, (int)ceil((max($ax, $bx) + $hw - $minX) / $cell));
                $y0j = max(0, (int)floor((min($ay, $by) - $hw - $minY) / $cell));
                $y1j = min($rowsN - 1, (int)ceil((max($ay, $by) + $hw - $minY) / $cell));
                $dx = $bx - $ax;
                $dy = $by - $ay;
                $l2 = $dx * $dx + $dy * $dy;
                for ($j = $y0j; $j <= $y1j; $j++) {
                    $cy = $minY + ($j + 0.5) * $cell;
                    for ($i = $x0i; $i <= $x1i; $i++) {
                        $cx = $minX + ($i + 0.5) * $cell;
                        $t = $l2 > 1e-12 ? max(0.0, min(1.0, (($cx - $ax) * $dx + ($cy - $ay) * $dy) / $l2)) : 0.0;
                        $px = $ax + $t * $dx;
                        $py = $ay + $t * $dy;
                        $ddx = $cx - $px;
                        $ddy = $cy - $py;
                        if ($ddx * $ddx + $ddy * $ddy <= $hw2) {
                            $cov[$j * $cols + $i]++;
                        }
                    }
                }
            }
        }

        $cellArea = $cell * $cell;
        $miss = $overlap = $overspray = $bufSprayed = $requiredCells = 0;
        for ($idx = 0; $idx < count($cov); $idx++) {
            if ($masks['plot'][$idx]) {
                if ($masks['buffer'][$idx]) {
                    if ($cov[$idx] > 0) {
                        $bufSprayed++;
                    }
                } else {
                    $requiredCells++;
                    if ($cov[$idx] === 0) {
                        $miss++;
                    }
                    if ($cov[$idx] >= 2) {
                        $overlap++;
                    }
                }
            } elseif ($cov[$idx] > 0) {
                $overspray++;
            }
        }

        return [
            'missAreaM2' => (int)round($miss * $cellArea),
            'overlapAreaM2' => (int)round($overlap * $cellArea),
            'oversprayAreaM2' => (int)round($overspray * $cellArea),
            'bufferSprayedAreaM2' => (int)round($bufSprayed * $cellArea),
            'requiredCells' => $requiredCells,
        ];
    }

    /**
     * 构造一种蛇形遍历方案，并用 DP 把航段分组成若干药箱架次，
     * 最小化“起降点↔端头”转场 + 加药惩罚。
     */
    private function buildVariant(array $ctx, array $rows, float $spacing, bool $reverse, int $phase): array
    {
        $circles = $ctx['circles'];
        $home = $ctx['home'];
        $dose = $ctx['dose'];
        $capVol = $ctx['capVolume'];

        $seq = $reverse ? array_reverse($rows) : $rows;

        // 1) 展开为有序喷洒腿（超长段按药箱容量切分）
        $legs = [];
        $maxLegLen = max(5.0, $capVol / (max(0.1, $spacing) * $dose) * 0.98);
        foreach ($seq as $seqIdx => $row) {
            $dir = ($seqIdx % 2 === 0) ? $phase : -$phase;
            $segs = $row['segments'];
            if ($dir < 0) {
                $segs = array_reverse($segs);
            }
            $rowLegIds = [];
            foreach ($segs as $seg) {
                $s = $dir > 0 ? $seg['p0'] : $seg['p1'];
                $e = $dir > 0 ? $seg['p1'] : $seg['p0'];
                $L = Geometry::dist($s, $e);
                $k = max(1, (int)ceil($L / $maxLegLen));
                for ($c = 0; $c < $k; $c++) {
                    $a = Geometry::lerp($s, $e, $c / $k);
                    $b = Geometry::lerp($s, $e, ($c + 1) / $k);
                    $len = Geometry::dist($a, $b);
                    $legs[] = [
                        'id' => count($legs) + 1,
                        'a' => $a,
                        'b' => $b,
                        'length' => $len,
                        'volume' => $len * $spacing * $dose,
                        'rowId' => $row['id'],
                        'seqRow' => $seqIdx,
                        'isRowEnd' => false,
                        'load' => null,
                    ];
                    $rowLegIds[] = count($legs) - 1;
                }
            }
            if ($rowLegIds) {
                $legs[end($rowLegIds)]['isRowEnd'] = true;
            }
        }

        // 2) 相邻腿之间的连接（地头转弯 / 障碍缺口圆弧绕避；连续切块无连接）
        $connectors = [];
        $headlandTurns = 0;
        $detours = 0;
        for ($j = 0; $j + 1 < count($legs); $j++) {
            $end = $legs[$j]['b'];
            $start = $legs[$j + 1]['a'];
            if (Geometry::dist($end, $start) < 0.5) {
                continue; // 同一段切分的连续块
            }
            $crossRow = $legs[$j]['seqRow'] !== $legs[$j + 1]['seqRow'];
            $points = Geometry::connectorPath($end, $start, $circles);
            $connectors[] = [
                'id' => count($connectors) + 1,
                'type' => $crossRow ? 'turn' : 'detour',
                'points' => $points,
                'lengthM' => (int)round(Geometry::polylineLength($points)),
            ];
            if ($crossRow) {
                $headlandTurns++;
            } else {
                $detours++;
            }
        }

        // 3) 加药分组 DP：以扫描行（航线端头）为不可拆单元，
        //    从结构上保证每个加药点都在航线端头，且分组药量不超过药箱容量。
        $rowCount = count($seq);
        $rowVol = array_fill(0, $rowCount, 0.0);
        $rowStart = [];
        $rowEnd = [];
        foreach ($legs as $leg) {
            $r = $leg['seqRow'];
            $rowVol[$r] += $leg['volume'];
            if (!isset($rowStart[$r])) {
                $rowStart[$r] = $leg['a'];
            }
            $rowEnd[$r] = $leg['b']; // 腿按行内顺序追加，末条腿终点即行端头
        }

        $ferryLen = fn(array $a, array $b): float => Geometry::polylineLength(
            Geometry::connectorPath($a, $b, $circles)
        );
        $cInit = $ferryLen($home, $rowStart[0]);
        $cRet = [];
        $cOut = [];
        for ($r = 0; $r < $rowCount; $r++) {
            $cRet[$r] = $ferryLen($rowEnd[$r], $home);
            $cOut[$r] = $ferryLen($home, $rowStart[$r]);
        }

        $prefRow = [0.0];
        foreach ($rowVol as $v) {
            $prefRow[] = $prefRow[count($prefRow) - 1] + $v;
        }

        $INF = 1e18;
        $dp = array_fill(0, $rowCount, $INF);
        $prev = array_fill(0, $rowCount, -2);
        for ($j = 0; $j < $rowCount; $j++) {
            for ($i = -1; $i < $j; $i++) {
                $vol = $prefRow[$j + 1] - $prefRow[$i + 1]; // 行 i+1..j 的药量
                if ($vol > $capVol + 1e-9) {
                    continue;
                }
                if ($i === -1) {
                    $cost = $cInit + $cRet[$j];
                } else {
                    if ($dp[$i] >= $INF) {
                        continue;
                    }
                    // 每次中途加药的时间当量惩罚，避免不必要的多架次
                    $cost = $dp[$i] + self::REFILL_PENALTY_M + $cOut[$i + 1] + $cRet[$j];
                }
                if ($cost < $dp[$j]) {
                    $dp[$j] = $cost;
                    $prev[$j] = $i;
                }
            }
        }

        // 回溯得到行分组（每个分组 = 一个药箱架次）
        $groups = [];
        $j = $rowCount - 1;
        if ($dp[$rowCount - 1] >= $INF) {
            // 兜底：每行一架次（正常数据不会走到）
            for ($r = 0; $r < $rowCount; $r++) {
                $groups[] = ['startRow' => $r, 'endRow' => $r];
            }
        } else {
            while ($j >= 0) {
                $i = $prev[$j];
                $groups[] = ['startRow' => $i + 1, 'endRow' => $j];
                $j = $i;
            }
            $groups = array_reverse($groups);
        }

        // 4) 生成架次/加药点/转场折线，并给腿染架次号
        $loads = [];
        $refills = [];
        $ferries = [];
        $ferryM = 0.0;
        foreach ($groups as $gi => $g) {
            $rs = $g['startRow'];
            $re = $g['endRow'];
            $vol = 0.0;
            $len = 0.0;
            $legCount = 0;
            $rowIds = [];
            for ($k = 0; $k < count($legs); $k++) {
                if ($legs[$k]['seqRow'] >= $rs && $legs[$k]['seqRow'] <= $re) {
                    $legs[$k]['load'] = $gi + 1;
                    $vol += $legs[$k]['volume'];
                    $len += $legs[$k]['length'];
                    $legCount++;
                    $rowIds[$legs[$k]['rowId']] = true;
                }
            }
            $loads[] = [
                'index' => $gi + 1,
                'volumeL' => round($vol, 2),
                'tankL' => $ctx['tankL'],
                'capacityPct' => round($vol / $ctx['tankL'] * 100, 1),
                'areaM2' => (int)round($len * $spacing),
                'legCount' => $legCount,
                'rowCount' => $re - $rs + 1,
            ];

            $firstStart = $rowStart[$rs];
            $lastEnd = $rowEnd[$re];

            if ($gi === 0) {
                $pts = Geometry::connectorPath($home, $firstStart, $circles);
                $fl = Geometry::polylineLength($pts);
                $ferries[] = ['type' => 'initial', 'refillIndex' => null, 'points' => $pts, 'lengthM' => (int)round($fl)];
                $ferryM += $fl;
            }

            if ($gi < count($groups) - 1) {
                $nextStart = $rowStart[$groups[$gi + 1]['startRow']];
                $retPath = Geometry::connectorPath($lastEnd, $home, $circles);
                $outPath = Geometry::connectorPath($home, $nextStart, $circles);
                $retLen = Geometry::polylineLength($retPath);
                $outLen = Geometry::polylineLength($outPath);
                $refills[] = [
                    'index' => $gi + 1,
                    'x' => round($lastEnd[0], 2),
                    'y' => round($lastEnd[1], 2),
                    'atRowEnd' => true,
                    'rowId' => $seq[$re]['id'],
                    'returnDistM' => (int)round($retLen),
                    'outDistM' => (int)round($outLen),
                    'afterLoad' => $gi + 1,
                ];
                $merged = array_merge($retPath, array_slice($outPath, 1));
                $fl = Geometry::polylineLength($merged);
                $ferries[] = [
                    'type' => 'refill',
                    'refillIndex' => $gi + 1,
                    'points' => $merged,
                    'lengthM' => (int)round($fl),
                ];
                $ferryM += $retLen + $outLen;
            } else {
                $pts = Geometry::connectorPath($lastEnd, $home, $circles);
                $fl = Geometry::polylineLength($pts);
                $ferries[] = ['type' => 'final', 'refillIndex' => null, 'points' => $pts, 'lengthM' => (int)round($fl)];
                $ferryM += $fl;
            }
        }

        return [
            'legs' => $legs,
            'connectors' => $connectors,
            'ferries' => $ferries,
            'refills' => $refills,
            'loads' => $loads,
            'dpCost' => $dp[$rowCount - 1] ?? INF,
            'ferryM' => $ferryM,
            'refillCount' => count($refills),
            'loadCount' => count($groups),
            'turns' => count($connectors),
            'headlandTurns' => $headlandTurns,
            'detours' => $detours,
            'reverse' => $reverse,
            'phase' => $phase,
        ];
    }

    // ------------------------------------------------------------------
    // 响应组装
    // ------------------------------------------------------------------

    private function assemble(array $ctx, array $selected, array $candidates, bool $forced, int $allCount): array
    {
        $v = $selected['variant'];
        $m = $selected['metrics'];
        $plot = $ctx['plot'];

        $warnings = [];
        if ($ctx['terrain'] && $m['maxSlopeDeg'] > $ctx['maxSlopeWarn']) {
            $warnings[] = sprintf(
                '局部最大坡度 %.1f° 超过提示阈值 %.0f°，已按仿地飞行保持 %.1f m 相对高度并逐点修正海拔，建议降低作业速度、确认动力余量。',
                $m['maxSlopeDeg'], $ctx['maxSlopeWarn'], $ctx['agl']
            );
        }
        if ($m['missRate'] > 0.02) {
            $warnings[] = sprintf('栅格核算漏喷率 %.2f%%，建议在候选表中改用更贴边的航向或减小行距。', $m['missRate'] * 100);
        }
        foreach ($v['refills'] as $r) {
            if (!$r['atRowEnd']) {
                $warnings[] = sprintf('第 %d 次加药点位于障碍缺口/航段中部而非航线端头，可调整航向搜索或障碍方案。', $r['index']);
            }
        }
        if ($ctx['windSpeed'] >= 4.0) {
            $warnings[] = sprintf('风速 %.1f m/s 偏大，漂移风险升高，已按 %.0f m 缓冲带规划，必要时停飞或加大缓冲。', $ctx['windSpeed'], $ctx['bufferW']);
        }
        if ($m['minClearanceMarginM'] < 0.0) {
            $warnings[] = '检测到喷洒航段侵入障碍物安全圆，请检查障碍物坐标与安全距离。';
        }

        // 前端画布范围：地块 + 障碍 + 起降/加药点 + 敏感区 + 缓冲带
        $bx = array_column($plot['vertices'], 0);
        $by = array_column($plot['vertices'], 1);
        $minX = min($bx);
        $maxX = max($bx);
        $minY = min($by);
        $maxY = max($by);
        $include = function (array $p) use (&$minX, &$maxX, &$minY, &$maxY) {
            $minX = min($minX, $p[0]);
            $maxX = max($maxX, $p[0]);
            $minY = min($minY, $p[1]);
            $maxY = max($maxY, $p[1]);
        };
        $include($ctx['home']);
        foreach ($ctx['obstacles'] as $o) {
            $include([$o['x'] - $o['r'], $o['y'] - $o['r']]);
            $include([$o['x'] + $o['r'], $o['y'] + $o['r']]);
        }
        foreach ($v['refills'] as $r) {
            $include([$r['x'], $r['y']]);
        }
        foreach ($plot['sensitiveZones'] ?? [] as $sz) {
            foreach ($sz['polygon'] as $p) {
                $include($p);
            }
        }
        foreach ($ctx['driftQuads'] as $q) {
            foreach ($q as $p) {
                $include($p);
            }
        }
        $pad = 25.0;
        $viewBounds = [
            'minX' => round($minX - $pad, 1),
            'minY' => round($minY - $pad, 1),
            'maxX' => round($maxX + $pad, 1),
            'maxY' => round($maxY + $pad, 1),
        ];

        $terrainOut = null;
        if ($ctx['terrain']) {
            $terrainOut = Terrain::grid($ctx['terrain'], [
                'minX' => min($bx), 'maxX' => max($bx), 'minY' => min($by), 'maxY' => max($by),
            ], 20.0);
            $terrainOut['spec'] = $ctx['terrain'];
            $terrainOut['agl'] = $ctx['agl'];
            $terrainOut['worstProfile'] = $selected['worstProfile'];
        }

        $obstaclesOut = array_map(function ($o) use ($selected) {
            return [
                'id' => $o['id'],
                'name' => $o['name'],
                'type' => $o['type'],
                'x' => $o['x'],
                'y' => $o['y'],
                'radius' => $o['radius'],
                'safety' => $o['safety'],
                'clearanceR' => round($o['r'], 2),
                'minLineDistanceM' => $selected['clearance'][$o['id']] ?? null,
            ];
        }, $ctx['obstacles']);

        return [
            'ok' => true,
            'forced' => $forced,
            'request' => [
                'plotId' => $ctx['plotId'],
                'swathWidth' => $ctx['swath'],
                'overlapRate' => $ctx['overlap'],
                'spacing' => $selected['spacing'],
                'spacingNominal' => $ctx['spacingNominal'],
                'tankL' => $ctx['tankL'],
                'doseLPerMu' => $ctx['doseMu'],
                'windFromAzimuth' => $ctx['windFrom'],
                'windToAzimuth' => $ctx['windTo'],
                'windSpeed' => $ctx['windSpeed'],
                'driftBufferM' => $ctx['bufferW'],
                'agl' => $ctx['agl'],
                'rasterCellM' => $ctx['grid']['cell'],
            ],
            'plot' => [
                'id' => $plot['id'] ?? null,
                'name' => $plot['name'] ?? '自定义地块',
                'crop' => $plot['crop'] ?? null,
                'village' => $plot['village'] ?? null,
                'vertices' => $plot['vertices'],
                'areaM2' => $m['plotAreaM2'],
                'areaMu' => $m['plotAreaMu'],
            ],
            'home' => ['x' => $ctx['home'][0], 'y' => $ctx['home'][1]],
            'homeNote' => $plot['homeNote'] ?? null,
            'obstacles' => $obstaclesOut,
            'sensitiveZones' => $plot['sensitiveZones'] ?? [],
            'drift' => [
                'widthM' => $ctx['bufferW'],
                'fromAzimuth' => $ctx['windFrom'],
                'toAzimuth' => $ctx['windTo'],
                'direction' => $ctx['driftDir'],
                'quads' => $ctx['driftQuads'],
            ],
            'terrain' => $terrainOut,
            'heading' => [
                'alpha' => round($selected['alpha'], 2),
                'compass' => round(Geometry::mathToCompass($selected['alpha']), 1),
                'spacing' => $selected['spacing'],
                'overlapWidth' => round($selected['swath'] - $selected['spacing'], 2),
                'swath' => $selected['swath'],
                'traversal' => [
                    'reverseRows' => $v['reverse'],
                    'firstPhase' => $v['phase'],
                ],
            ],
            'metrics' => $m,
            'loads' => $v['loads'],
            'refills' => $v['refills'],
            'legs' => $v['legs'],
            'connectors' => $v['connectors'],
            'ferries' => $v['ferries'],
            'candidates' => $candidates,
            'candidateTotal' => $allCount,
            'candidateShown' => count($candidates),
            'warnings' => $warnings,
            'viewBounds' => $viewBounds,
            'score' => round($selected['score'], 4),
        ];
    }
}
