<?php
declare(strict_types=1);

namespace Wam;

/**
 * 本地仿真模型接口的规则实现。
 *
 * 服务队内网不通外网，真实部署时这里会换成内网部署的本地大模型
 * （Ollama / vLLM / 兼容 OpenAI tools 的网关，见 README）。
 * 当前用确定性的中文槽位抽取模拟“模型听懂飞手口语 → 决定调用规划工具”
 * 的完整行为：输出思考过程、工具名与结构化参数，Agent 据此执行真实规划器。
 */
final class LocalSimulatedModel
{
    /**
     * 解析口语指令。
     * 返回 ['plot'=>?array, 'keyword'=>?string, 'overrides'=>array, 'notes'=>string[], 'thoughts'=>string[]]
     */
    public function understand(string $text): array
    {
        $thoughts = [];
        [$plot, $keyword] = PlotData::findByText($text);

        if ($plot) {
            $areaMu = round(Geometry::area($plot['vertices']) / 666.6667, 1);
            $thoughts[] = sprintf(
                '识别地块：命中台账「%s」（%s，%s，边界 %d 个点，约 %s 亩）。',
                $plot['name'], $plot['village'], $plot['crop'], count($plot['vertices']), rtrim(rtrim(number_format($areaMu, 1), '0'), '.')
            );
        } else {
            $thoughts[] = '未在地块台账中匹配到具体地块，需要让飞手从地块列表中选择。';
        }

        $overrides = [];
        $notes = [];

        // 喷幅
        if (preg_match('/喷幅(?:约|大概)?\s*(\d+(?:\.\d+)?)\s*米/u', $text, $m)
            || preg_match('/(\d+(?:\.\d+)?)\s*米(?:的)?喷幅/u', $text, $m)
            || preg_match('/喷幅\s*(\d+(?:\.\d+)?)\s*[mＭ]/u', $text, $m)) {
            $overrides['swathWidth'] = (float)$m[1];
            $notes[] = "喷幅 {$m[1]} m";
            $thoughts[] = "抽取作业参数：喷幅 {$m[1]} m（决定扫描线间距上限）。";
        }

        // 药箱容量
        if (preg_match('/药箱(?:容量)?(?:大概|约)?[^\d]{0,6}(\d+(?:\.\d+)?)\s*升/u', $text, $m)
            || preg_match('/(\d+(?:\.\d+)?)\s*升(?:的)?药箱/u', $text, $m)
            || preg_match('/药桶[^\d]{0,6}(\d+(?:\.\d+)?)\s*升/u', $text, $m)) {
            $overrides['tankL'] = (float)$m[1];
            $notes[] = "药箱 {$m[1]} L";
            $thoughts[] = "抽取装备参数：药箱 {$m[1]} L（用于推算中途加药架次与返航位置）。";
        }

        // 重叠率（百分数）
        if (preg_match('/重叠(?:率)?[^\d%]{0,6}(\d+(?:\.\d+)?)\s*(?:%|％|个百分点)?/u', $text, $m)) {
            $v = (float)$m[1];
            $overrides['overlapRate'] = $v > 1 ? $v / 100.0 : $v;
            $notes[] = "重叠率 {$m[1]}%";
            $thoughts[] = sprintf('抽取重叠要求：%s%% → 名义行距 %.2f m。', rtrim(rtrim($m[1], '0'), '.'),
                ($overrides['swathWidth'] ?? ($plot['swathWidth'] ?? 6.0)) * (1 - $overrides['overlapRate']));
        }

        // 亩用药量
        if (preg_match('/每亩(?:用药量|用药|喷药|打药)?[^\d]{0,4}(\d+(?:\.\d+)?)\s*升/u', $text, $m)
            || preg_match('/(\d+(?:\.\d+)?)\s*升?\s*每?亩/u', $text, $m)) {
            $overrides['doseLPerMu'] = (float)$m[1];
            $notes[] = "用药 {$m[1]} L/亩";
            $thoughts[] = "抽取农艺参数：亩用药量 {$m[1]} L/亩（换算每架次可作业面积）。";
        }

        // 风速
        $speed = null;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:m\/s|米\/秒|米每秒|m秒)/u', $text, $m)) {
            $speed = (float)$m[1];
            $overrides['wind'] = ['fromAzimuth' => null, 'speed' => $speed];
            $notes[] = "风速 {$speed} m/s";
        }

        // 风向（来向）
        $dirMap = [
            '北风' => 0, '东北风' => 45, '东风' => 90, '东南风' => 135,
            '南风' => 180, '西南风' => 225, '西风' => 270, '西北风' => 315,
        ];
        $fromAz = null;
        foreach ($dirMap as $word => $az) {
            if (mb_strpos($text, $word) !== false) {
                $fromAz = $az;
                break;
            }
        }
        if ($fromAz !== null) {
            $wind = $overrides['wind'] ?? ['speed' => $plot['wind']['speed'] ?? 2.0];
            $wind['fromAzimuth'] = $fromAz;
            $overrides['wind'] = $wind;
            $compassName = array_search($fromAz, $dirMap, true);
            $notes[] = "{$compassName}（来向 {$fromAz}°）";
            $thoughts[] = "解析风场：{$compassName}，漂移方向为罗盘 " . fmod($fromAz + 180, 360) . "°，据此识别下风向地块边界并生成漂移缓冲带。";
        } elseif (isset($overrides['wind'])) {
            $overrides['wind']['fromAzimuth'] = $plot['wind']['fromAzimuth'] ?? 270;
        }

        // 漂移缓冲宽度
        if (preg_match('/(?:漂移)?缓冲带?(?:宽度|留)?[^\d]{0,6}(\d+(?:\.\d+)?)\s*米/u', $text, $m)
            || preg_match('/留\s*(\d+(?:\.\d+)?)\s*米(?:的)?(?:漂移)?缓冲/u', $text, $m)
            || preg_match('/(\d+(?:\.\d+)?)\s*米(?:的)?(?:漂移)?缓冲/u', $text, $m)) {
            $overrides['driftBufferM'] = (float)$m[1];
            $notes[] = "漂移缓冲 {$m[1]} m";
            $thoughts[] = "提取漂移缓冲要求：下风向保留 {$m[1]} m 不喷带。";
        }

        // 地形意图
        if (preg_match('/坡地|山坡|起伏|丘陵|仿地/u', $text)) {
            if ($plot && !empty($plot['terrain'])) {
                $overrides['terrain'] = $plot['terrain'];
                $notes[] = '仿地飞行';
                $thoughts[] = '识别到坡地/仿地要求：启用本地 DEM 地形跟随，逐航段输出相对高度与坡度。';
            } else {
                $notes[] = '提及坡地但台账无高程模型';
                $thoughts[] = '飞手提到坡地，但该地块台账暂无地形模型，按平地规划并在回复中提示。';
            }
        } elseif (preg_match('/平地|不用仿地|没有坡/u', $text)) {
            $overrides['terrain'] = false;
        }

        // 障碍意图（台账已有坐标，这里仅记录模型“听到了”）
        if (preg_match('/电线杆|电杆|高压线|塔/u', $text)) {
            $thoughts[] = '口语提到电力设施：使用台账中的杆/塔坐标与安全距离生成圆形禁飞避让区。';
        }
        if (preg_match('/树|树林|树丛/u', $text)) {
            $thoughts[] = '口语提到树木：使用台账中的树冠半径 + 安全余量做绕避。';
        }
        if (preg_match('/大棚|草莓|蔬菜|梨园|果园|敏感/u', $text)) {
            $thoughts[] = '识别到下风向敏感作物：结合风场与邻地多边形校核缓冲带位置。';
        }
        if (preg_match('/加药|返航|药箱/u', $text)) {
            $thoughts[] = '关注中途加药：将按药箱容量做架次分组，并把加药点优化到离起降点近的航线端头。';
        }

        if (!$notes) {
            $thoughts[] = '未抽取到额外数值参数，将使用地块台账中的默认作业参数。';
        }

        return ['plot' => $plot, 'keyword' => $keyword, 'overrides' => $overrides, 'notes' => $notes, 'thoughts' => $thoughts];
    }

    /**
     * 仿真“模型决策”：根据理解结果决定调用的工具与参数。
     * 真实模型这里会输出 OpenAI 风格 tool_calls；离线仿真直接给出等价结构。
     */
    public function decideToolCall(array $understanding): array
    {
        $plot = $understanding['plot'];
        if (!$plot) {
            return ['tool' => 'reply', 'args' => [], 'reason' => 'no_plot'];
        }
        $args = array_merge(['plotId' => $plot['id']], $understanding['overrides']);
        return [
            'tool' => 'plan_mission',
            'args' => $args,
            'reason' => '参数齐备，调用航线规划工具生成喷洒方案',
        ];
    }

    /** 用规划结果组织飞手能看懂的口语化回复。 */
    public function composeReply(array $understanding, array $plan): string
    {
        $m = $plan['metrics'];
        $h = $plan['heading'];
        $lines = [];
        $lines[] = sprintf(
            '已按你说的「%s」生成%s作业方案：推荐航向罗盘 %s°（数学角 %.0f°），行距 %.2f m（喷幅 %.1f m、设计重叠 %.2f m），共 %d 条扫描航线、%d 次转弯（其中地头转弯 %d 次、绕障 %d 次）。',
            $understanding['keyword'] ?? $plan['plot']['name'],
            $plan['plot']['name'],
            rtrim(rtrim(number_format($h['compass'], 1), '0'), '.'),
            $h['alpha'],
            $h['spacing'],
            $h['swath'],
            $h['overlapWidth'],
            $m['rows'],
            $m['turns'],
            $m['headlandTurns'],
            $m['detours']
        );
        $lines[] = sprintf(
            '栅格实算：地块约 %s 亩，漏喷 %.0f ㎡（%.2f%%），重喷 %.0f ㎡（%.2f%%），地外喷洒 %.0f ㎡；总喷洒航线 %.1f km，预计用药 %.1f L。',
            rtrim(rtrim(number_format($m['plotAreaMu'], 1), '0'), '.'),
            $m['missAreaM2'], $m['missRate'] * 100,
            $m['overlapAreaM2'], $m['overlapRate'] * 100,
            $m['oversprayAreaM2'],
            $m['sprayLengthM'] / 1000,
            $m['chemicalL']
        );
        $lines[] = sprintf(
            '药箱 %s L、可用系数 %.0f%%：分成 %d 个架次，中途加药 %d 次；加药点都选在航线端头，返航到起降点合计转场约 %d m。',
            $plan['request']['tankL'],
            Planner::TANK_USABLE * 100,
            $m['loadCount'],
            $m['refillCount'],
            $m['ferryM']
        );
        if (!empty($plan['drift']['widthM'])) {
            $lines[] = sprintf(
                '风从罗盘 %s° 来、风速 %.1f m/s，漂移朝向 %s°；已在下风向边界内预留 %.0f m 漂移缓冲带（图中橙色斜线区），缓冲带内不布喷洒线。',
                $plan['drift']['fromAzimuth'],
                $plan['request']['windSpeed'],
                $plan['drift']['toAzimuth'],
                $plan['drift']['widthM']
            );
        }
        if (!empty($plan['terrain'])) {
            $lines[] = sprintf(
                '坡地已启用仿地飞行，保持 %.1f m 相对高度，沿线最大坡度 %.1f°，高度剖面见地形图层。',
                $plan['terrain']['agl'],
                $m['maxSlopeDeg']
            );
        }
        $clear = [];
        foreach ($plan['obstacles'] as $o) {
            $clear[] = sprintf('%s 中心线最近 %.1f m（要求避让半径 %.1f m）', $o['name'], $o['minLineDistanceM'] ?? -1, $o['clearanceR']);
        }
        $lines[] = '障碍净空校核：' . implode('；', $clear) . '。';
        if ($plan['warnings']) {
            $lines[] = '提醒：' . implode(' ', $plan['warnings']);
        }
        $lines[] = '右侧地图可查看航线、加药点和缓冲带；下方航向对比表点击任意一行可按该航向重算。';
        return implode("\n", $lines);
    }
}
