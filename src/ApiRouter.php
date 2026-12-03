<?php
declare(strict_types=1);

namespace Wam;

/**
 * HTTP API 路由（由 public/index.php 调用）。
 *  - GET  /api/health  健康检查
 *  - GET  /api/plots   地块台账（含坐标与默认参数、示例口语）
 *  - POST /api/plan    直接规划（参数即任务请求，支持 headingAngle/spacing 强制候选）
 *  - POST /api/chat    口语对话（本地仿真模型 → 工具调用 → 方案）
 */
final class ApiRouter
{
    public static function handle(string $path, string $method): void
    {
        try {
            if ($path === '/api/health' && $method === 'GET') {
                wam_json(['ok' => true, 'service' => 'wam-drone-planner', 'time' => date('c')]);
            }

            if ($path === '/api/plots' && $method === 'GET') {
                $plots = array_map(function (array $p) {
                    return [
                        'id' => $p['id'],
                        'name' => $p['name'],
                        'aliases' => $p['aliases'],
                        'village' => $p['village'],
                        'crop' => $p['crop'],
                        'vertices' => $p['vertices'],
                        'home' => $p['home'],
                        'homeNote' => $p['homeNote'],
                        'swathWidth' => $p['swathWidth'],
                        'overlapRate' => $p['overlapRate'],
                        'tankL' => $p['tankL'],
                        'doseLPerMu' => $p['doseLPerMu'],
                        'wind' => $p['wind'],
                        'driftBufferM' => $p['driftBufferM'],
                        'terrain' => $p['terrain'],
                        'obstacles' => $p['obstacles'],
                        'sensitiveZones' => $p['sensitiveZones'],
                        'example' => $p['example'],
                        'areaMu' => round(Geometry::area($p['vertices']) / 666.6667, 1),
                    ];
                }, PlotData::all());
                wam_json(['ok' => true, 'plots' => $plots]);
            }

            if ($path === '/api/plan' && $method === 'POST') {
                $req = wam_read_json();
                $plan = (new Planner())->plan($req);
                wam_json($plan);
            }

            if ($path === '/api/chat' && $method === 'POST') {
                $body = wam_read_json();
                $message = trim((string)($body['message'] ?? ''));
                if ($message === '') {
                    wam_json(['ok' => false, 'error' => '消息不能为空'], 400);
                }
                $result = (new MissionAgent())->chat($message);
                wam_json($result);
            }

            wam_json(['ok' => false, 'error' => '未知接口: ' . $path], 404);
        } catch (\InvalidArgumentException $e) {
            wam_json(['ok' => false, 'error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            wam_json([
                'ok' => false,
                'error' => '规划服务内部错误: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        }
    }
}
