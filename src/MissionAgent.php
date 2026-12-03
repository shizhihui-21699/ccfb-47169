<?php
declare(strict_types=1);

namespace Wam;

/**
 * 作业助手 Agent：把“飞手口语 → 本地仿真模型 → 工具调用 → 规划结果 → 自然语言回复”
 * 串成可观测的一轮对话。trace 会原样返回给前端，展示模型的思考与工具调用，
 * 便于演示“模型调用航线规划工具”的完整链路。
 *
 * 未来接入真实本地模型时，只需把 LocalSimulatedModel 换成实现相同
 * understand/decideToolCall/composeReply 契约的模型网关（见 README）。
 */
final class MissionAgent
{
    public function __construct(
        private LocalSimulatedModel $model = new LocalSimulatedModel(),
        private Planner $planner = new Planner(),
    ) {
    }

    public function chat(string $message): array
    {
        $trace = [];
        $trace[] = ['kind' => 'user', 'text' => $message];

        $understanding = $this->model->understand($message);
        foreach ($understanding['thoughts'] as $i => $thought) {
            $trace[] = ['kind' => 'model_thought', 'step' => $i + 1, 'text' => $thought];
        }

        if (!$understanding['plot']) {
            $plots = array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name']], PlotData::all());
            $reply = "我还没听懂你说的是哪块地。台账里现在有这几块地：\n"
                . implode("\n", array_map(fn($p) => '· ' . $p['name'] . '（' . $p['id'] . '）', $plots))
                . "\n你可以直接点下面的示例，或者说地块名字（比如“河西三号田”）。";
            $trace[] = ['kind' => 'model_reply', 'text' => $reply];
            return ['reply' => $reply, 'trace' => $trace, 'plan' => null, 'understanding' => $this->publicUnderstanding($understanding)];
        }

        $plot = $understanding['plot'];
        $trace[] = [
            'kind' => 'tool_call',
            'tool' => 'plots.find',
            'args' => ['keyword' => $understanding['keyword'], 'text' => $message],
        ];
        $areaMu = round(Geometry::area($plot['vertices']) / 666.6667, 1);
        $trace[] = [
            'kind' => 'tool_result',
            'tool' => 'plots.find',
            'ok' => true,
            'summary' => sprintf(
                '命中 %s：%d 个边界点，面积约 %s 亩；含 %d 个障碍点、%d 条下风向缓冲边配置、地形=%s。',
                $plot['name'],
                count($plot['vertices']),
                rtrim(rtrim(number_format($areaMu, 1), '0'), '.'),
                count($plot['obstacles']),
                count($plot['sensitiveZones']),
                !empty($plot['terrain']) ? '坡地DEM' : '平地'
            ),
        ];

        $decision = $this->model->decideToolCall($understanding);
        $trace[] = [
            'kind' => 'model_thought',
            'step' => count($understanding['thoughts']) + 1,
            'text' => '模型决策：' . $decision['reason'] . '，调用工具 `' . $decision['tool'] . '`。',
        ];
        $trace[] = ['kind' => 'tool_call', 'tool' => 'plan_mission', 'args' => $decision['args']];

        $plan = $this->planner->plan($decision['args']);

        $trace[] = [
            'kind' => 'tool_result',
            'tool' => 'plan_mission',
            'ok' => true,
            'summary' => sprintf(
                '优选航向罗盘 %s°、行距 %.2f m；%d 航线 / %d 转弯；漏喷 %.0f ㎡(%.2f%%)、重喷 %.0f ㎡(%.2f%%)；%d 架次、中途加药 %d 次、转场 %d m；耗时 %d ms。',
                $plan['heading']['compass'],
                $plan['heading']['spacing'],
                $plan['metrics']['rows'],
                $plan['metrics']['turns'],
                $plan['metrics']['missAreaM2'],
                $plan['metrics']['missRate'] * 100,
                $plan['metrics']['overlapAreaM2'],
                $plan['metrics']['overlapRate'] * 100,
                $plan['metrics']['loadCount'],
                $plan['metrics']['refillCount'],
                $plan['metrics']['ferryM'],
                $plan['timingMs']
            ),
        ];

        $reply = $this->model->composeReply($understanding, $plan);
        $trace[] = ['kind' => 'model_reply', 'text' => $reply];

        return [
            'reply' => $reply,
            'trace' => $trace,
            'plan' => $plan,
            'understanding' => $this->publicUnderstanding($understanding),
        ];
    }

    private function publicUnderstanding(array $u): array
    {
        return [
            'plotId' => $u['plot']['id'] ?? null,
            'plotName' => $u['plot']['name'] ?? null,
            'keyword' => $u['keyword'],
            'overrides' => $u['overrides'],
            'notes' => $u['notes'],
        ];
    }
}
