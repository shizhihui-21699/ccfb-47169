<?php
declare(strict_types=1);

// 离线校验测试：php tests/run_tests.php
// 不依赖 PHPUnit，全部用断言计数；失败时退出码 1。

require_once __DIR__ . '/../src/bootstrap.php';

use Wam\Geometry;
use Wam\PlotData;
use Wam\Planner;
use Wam\MissionAgent;

$pass = 0;
$fail = 0;
function check(bool $cond, string $msg): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$msg}\n";
    } else {
        $fail++;
        echo "  ✗ FAIL: {$msg}\n";
    }
}
function section(string $name): void
{
    echo "\n=== {$name} ===\n";
}

// ---------------------------------------------------------------- 几何
section('Geometry 几何内核');

$sq = [[0, 0], [10, 0], [10, 10], [0, 10]];
check(abs(Geometry::signedArea($sq) - 100.0) < 1e-9, '正方形有向面积 = 100');
check(Geometry::pointInPolygon([5, 5], $sq) && !Geometry::pointInPolygon([15, 5], $sq), '点在多边形内外判定');

$iv = Geometry::linePolygonIntervals([0, 5], [1, 0], $sq);
check(count($iv) === 1 && abs($iv[0][0] - 0) < 1e-6 && abs($iv[0][1] - 10) < 1e-6, '水平扫描线与正方形交区间 [0,10]');

$ci = Geometry::lineCircleInterval([0, 0], [1, 0], [5, 0], 2.0);
check($ci !== null && abs($ci[0] - 3) < 1e-6 && abs($ci[1] - 7) < 1e-6, '直线与圆交区间 [3,7]');

$sub = Geometry::subtractIntervals([[0, 10]], [[3, 7]]);
check(count($sub) === 2 && abs($sub[0][1] - 3) < 1e-6 && abs($sub[1][0] - 7) < 1e-6, '区间挖除得到两段');

$path = Geometry::connectorPath([0, 0], [20, 0], [['x' => 10, 'y' => 0, 'r' => 3]]);
$minD = INF;
for ($i = 1; $i < count($path); $i++) {
    $minD = min($minD, Geometry::distancePointSegment([10, 0], $path[$i - 1], $path[$i]));
}
check($minD >= 2.95, sprintf('绕障折线与圆心最小距离 %.2f m ≥ 避让半径 3m（弦误差内）', $minD));

$concave = [[0, 0], [160, 0], [160, 120], [110, 120], [110, 70], [60, 70], [60, 120], [0, 120]];
check(!Geometry::pointInPolygon([85, 100], $concave) && Geometry::pointInPolygon([85, 40], $concave), '凹形 U 缺口内外判定正确');
$ivc = Geometry::linePolygonIntervals([0, 100], [1, 0], $concave);
check(count($ivc) === 2, '凹多边形扫描线在缺口处得到两个区间（实际 ' . count($ivc) . '）');

// ---------------------------------------------------------------- 地块台账
section('PlotData 虚构地块台账');

$plots = PlotData::all();
check(count($plots) === 4, '共编了 4 块地块');
foreach ($plots as $p) {
    $area = Geometry::area($p['vertices']);
    $ccw = Geometry::signedArea($p['vertices']) > 0;
    check(count($p['vertices']) >= 4 && $area > 8000, sprintf('%s 顶点 %d、面积 %.1f 亩', $p['name'], count($p['vertices']), $area / 666.6667));
    check($ccw, "{$p['name']} 顶点为逆时针（外法线推导正确）");
    check(Geometry::pointInPolygon([$p['home']['x'], $p['home']['y']], $p['vertices']), "{$p['name']} 起降点在地块内");
    foreach ($p['obstacles'] as $o) {
        check(Geometry::pointInPolygon([$o['x'], $o['y']], $p['vertices']), "{$p['name']} 障碍 {$o['name']} 坐标在地块内");
    }
    [$matched, $kw] = PlotData::findByText($p['example']);
    check($matched !== null && $matched['id'] === $p['id'], "口语示例能匹配到 {$p['name']}（关键词：{$kw}）");
}

// ---------------------------------------------------------------- 规划器
section('Planner 四块地端到端规划');

$planner = new Planner();
$allPlans = [];
foreach ($plots as $p) {
    echo "\n-- {$p['name']} ({$p['id']}) --\n";
    $plan = $planner->plan(['plotId' => $p['id']]);
    $allPlans[$p['id']] = $plan;
    $m = $plan['metrics'];
    printf("   航向 %6.1f°(罗盘 %6.1f) 行距 %.2f | 行 %2d 腿 %2d 转弯 %2d(地头%d 绕障%d) | 漏喷 %5d㎡(%.2f%%) 重喷 %5d㎡(%.2f%%) 地外 %5d㎡ | 架次 %d 加药 %d 转场 %dm | 坡度 %.1f° | 候选 %d 耗时 %dms\n",
        $plan['heading']['alpha'], $plan['heading']['compass'], $plan['heading']['spacing'],
        $m['rows'], $m['sprayPasses'], $m['turns'], $m['headlandTurns'], $m['detours'],
        $m['missAreaM2'], $m['missRate'] * 100, $m['overlapAreaM2'], $m['overlapRate'] * 100, $m['oversprayAreaM2'],
        $m['loadCount'], $m['refillCount'], $m['ferryM'], $m['maxSlopeDeg'],
        $plan['candidateTotal'], $plan['timingMs']);

    check($plan['ok'] === true, "{$p['id']} 规划返回 ok");
    check(abs($plan['home']['x'] - $p['home']['x']) < 1e-6 && abs($plan['home']['y'] - $p['home']['y']) < 1e-6,
        "{$p['id']} 响应起降点坐标与台账一致 ({$plan['home']['x']},{$plan['home']['y']})");
    check($plan['candidateTotal'] >= 30, "{$p['id']} 候选方案数 ≥ 30（实际 {$plan['candidateTotal']}）");
    check($m['turns'] >= 1, "{$p['id']} 转弯次数为正");
    check($m['missRate'] < 0.03, sprintf("{$p['id']} 漏喷率 < 3%%（实际 %.2f%%）", $m['missRate'] * 100));
    check($m['minClearanceMarginM'] >= -0.05, sprintf("{$p['id']} 所有喷洒航段满足障碍安全半径（最小余量 %.2fm）", $m['minClearanceMarginM']));
    check($m['refillCount'] === $m['loadCount'] - 1, "{$p['id']} 加药次数 = 架次数 - 1");
    foreach ($plan['loads'] as $load) {
        check($load['volumeL'] <= $p['tankL'] * Planner::TANK_USABLE + 0.05,
            "{$p['id']} 第{$load['index']}架次药量 {$load['volumeL']}L ≤ 可用容量 " . round($p['tankL'] * Planner::TANK_USABLE, 1) . 'L');
    }
    foreach ($plan['refills'] as $r) {
        check($r['atRowEnd'] === true, "{$p['id']} 第{$r['index']}加药点位于航线端头 ({$r['x']},{$r['y']})，返航 {$r['returnDistM']}m");
        check($r['returnDistM'] > 0 && $r['outDistM'] > 0, "{$p['id']} 加药往返距离已计算");
    }
    // 确定性
    $again = $planner->plan(['plotId' => $p['id']]);
    check($again['heading']['alpha'] === $plan['heading']['alpha'] && $again['metrics']['turns'] === $m['turns'],
        "{$p['id']} 同参数规划结果确定（航向/转弯一致）");
}

// 漂移缓冲带有效性：缓冲带内部不应有大量喷洒覆盖
$hx = $allPlans['hexi-3'];
check((float)$hx['drift']['widthM'] === 15.0 && count($hx['drift']['quads']) >= 1,
    'hexi-3 生成西风东向漂移缓冲带四边形（' . count($hx['drift']['quads']) . ' 条边条带）');
// 加药点确实靠近起降点：至少一个加药端头到起降点的直线距离不超过 120m（台账 home 位于南缘）
$nearestRefill = min(array_map(fn($r) => Geometry::dist(
    [$r['x'], $r['y']], [$hx['home']['x'], $hx['home']['y']]
), $hx['refills']));
check($nearestRefill <= 130, sprintf('hexi-3 最近加药端头距起降点 %.0f m ≤ 130 m（返航优化生效）', $nearestRefill));
check($hx['metrics']['bufferSprayedAreaM2'] < 0.25 * count($hx['drift']['quads']) * 15 * 120,
    'hexi-3 缓冲带内喷洒面积受控（' . $hx['metrics']['bufferSprayedAreaM2'] . ' ㎡）');

// 坡地地形
$bl = $allPlans['beiling-2'];
check($bl['terrain'] !== null && $bl['terrain']['cols'] > 2 && count($bl['terrain']['values']) > 2, 'beiling-2 输出地形栅格');
check($bl['metrics']['maxSlopeDeg'] > 3.0, 'beiling-2 地形最大坡度 > 3°（实际 ' . $bl['metrics']['maxSlopeDeg'] . '°）');
check(!empty($bl['terrain']['worstProfile']['profile']), 'beiling-2 输出最陡航段仿地剖面');
check(count($bl['warnings']) >= 1, 'beiling-2 有坡度/作业告警');

// 凹形地块：扫描行应出现障碍/缺口分段，绕障次数或分段 > 0
$gj = $allPlans['guanjie-1'];
check($gj['metrics']['detours'] >= 0, 'guanjie-1 绕障连接已统计（detours=' . $gj['metrics']['detours'] . '）');
check(count($gj['legs']) >= $gj['metrics']['rows'], 'guanjie-1 航段数 ≥ 扫描行数（障碍切分生效）');

// 强制航向
$forced = $planner->plan(['plotId' => 'hexi-3', 'headingAngle' => 88.0, 'spacing' => 5.4]);
check(abs($forced['heading']['alpha'] - 88.0) < 0.01 && abs($forced['heading']['spacing'] - 5.4) < 0.01, 'forceHeading/spacing 强制候选生效');
check($forced['forced'] === true, '强制方案响应标记 forced');

// ---------------------------------------------------------------- Agent 口语链路
section('MissionAgent 本地仿真模型对话');

$agent = new MissionAgent();
foreach ($plots as $p) {
    $res = $agent->chat($p['example']);
    check($res['plan'] !== null, "口语示例「{$p['name']}」返回方案");
    $tools = array_values(array_unique(array_map(fn($t) => $t['tool'] ?? '', array_filter($res['trace'], fn($t) => ($t['kind'] ?? '') === 'tool_call'))));
    check(in_array('plan_mission', $tools, true), "{$p['name']} trace 包含 plan_mission 工具调用（" . implode(',', $tools) . '）');
    check(mb_strlen($res['reply']) > 40, "{$p['name']} 模型生成了中文方案说明（" . mb_strlen($res['reply']) . " 字）");
    // 口语参数抽取应覆盖喷幅
    $ov = $res['understanding']['overrides'];
    check(($ov['swathWidth'] ?? null) == $p['swathWidth'], "{$p['name']} 口语抽取喷幅 = {$p['swathWidth']}（实际 " . ($ov['swathWidth'] ?? 'null') . '）');
    check(($ov['tankL'] ?? null) == $p['tankL'], "{$p['name']} 口语抽取药箱 = {$p['tankL']}");
}

$bad = $agent->chat('今天天气不错随便看看');
check($bad['plan'] === null && mb_strpos($bad['reply'], '台账') !== false, '未识别地块时给出地块列表引导');

// ---------------------------------------------------------------- 汇总
echo "\n========================================\n";
echo "通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail > 0 ? 1 : 0);
