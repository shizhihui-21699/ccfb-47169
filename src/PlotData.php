<?php
declare(strict_types=1);

namespace Wam;

/**
 * 地块台账（本地数据，离线可用）。
 *
 * 坐标为服务队自己的局部米制坐标系（x=东，y=北），由演示数据人工编绘，
 * 覆盖任务里的全部难点形态：
 *  - hexi-3   不规则八边形大田：电线杆 + 树丛 + 西风 + 东邻草莓大棚漂移缓冲
 *  - dongpo-7 南北狭长田：高压线塔 + 树 + 北风 + 南邻蔬菜基地 20m 缓冲
 *  - beiling-2 丘陵坡地：仿地飞行地形 + 东风 + 西邻梨园缓冲
 *  - guanjie-1 凹形（U 形缺口）小块田：三根电线杆 + 两片树 + 小药箱多次加药
 */
final class PlotData
{
    public static function all(): array
    {
        return [
            [
                'id' => 'hexi-3',
                'name' => '河西村三号田',
                'aliases' => ['河西三号', '河西3号', '河西三号田', '三号田', '河西村三号'],
                'village' => '河西村',
                'crop' => '水稻',
                'vertices' => [
                    [0, 20], [40, 0], [150, 5], [220, 40],
                    [205, 120], [140, 150], [30, 140], [-10, 80],
                ],
                'home' => ['x' => 45, 'y' => 12],
                'homeNote' => '南边地头村路边',
                'swathWidth' => 6.0,
                'overlapRate' => 0.15,
                'tankL' => 16,
                'doseLPerMu' => 1.5,
                'wind' => ['fromAzimuth' => 270, 'speed' => 3.0], // 西风，吹向东
                'driftBufferM' => 15,
                'terrain' => null,
                'obstacles' => [
                    ['id' => 'hx-p1', 'type' => 'pole', 'name' => '1号电线杆', 'x' => 95, 'y' => 70, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'hx-p2', 'type' => 'pole', 'name' => '2号电线杆', 'x' => 172, 'y' => 96, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'hx-t1', 'type' => 'tree', 'name' => '西北角老杨树', 'x' => 62, 'y' => 112, 'radius' => 3.0, 'safety' => 3.0],
                    ['id' => 'hx-t2', 'type' => 'tree', 'name' => '北头树丛', 'x' => 78, 'y' => 120, 'radius' => 4.0, 'safety' => 3.0],
                    ['id' => 'hx-t3', 'type' => 'tree', 'name' => '田中间独立树', 'x' => 150, 'y' => 58, 'radius' => 2.5, 'safety' => 3.0],
                ],
                'sensitiveZones' => [
                    [
                        'name' => '东邻草莓大棚（敏感作物）',
                        'polygon' => [[228, 28], [286, 34], [290, 128], [214, 134], [205, 120], [220, 40]],
                    ],
                ],
                'example' => '河西三号田明天早上打水稻，西风大概3米每秒，东边隔壁就是草莓大棚，下风向要留15米漂移缓冲；起降点在南边地头；药箱16升，喷幅6米，重叠按15%；地里有两根电线杆、北边几棵树和中间一棵独立树，都要绕开留安全距离，这块是平地不用仿地。',
            ],
            [
                'id' => 'dongpo-7',
                'name' => '东坡村七队长条田',
                'aliases' => ['东坡七队', '东坡7队', '东坡长条田', '七队长条田', '长条田'],
                'village' => '东坡村',
                'crop' => '小麦',
                'vertices' => [
                    [30, 0], [110, 8], [120, 60], [108, 140],
                    [125, 220], [95, 260], [20, 250], [5, 180], [15, 100], [0, 40],
                ],
                'home' => ['x' => 60, 'y' => 12],
                'homeNote' => '南边地头机库旁',
                'swathWidth' => 7.0,
                'overlapRate' => 0.10,
                'tankL' => 20,
                'doseLPerMu' => 1.4,
                'wind' => ['fromAzimuth' => 0, 'speed' => 2.5], // 北风，吹向南
                'driftBufferM' => 20,
                'terrain' => null,
                'obstacles' => [
                    ['id' => 'dp-tower', 'type' => 'tower', 'name' => '田间高压线塔', 'x' => 65, 'y' => 130, 'radius' => 1.5, 'safety' => 8.0],
                    ['id' => 'dp-p1', 'type' => 'pole', 'name' => '西侧电线杆', 'x' => 90, 'y' => 70, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'dp-t1', 'type' => 'tree', 'name' => '北头大树', 'x' => 40, 'y' => 190, 'radius' => 4.0, 'safety' => 3.0],
                    ['id' => 'dp-t2', 'type' => 'tree', 'name' => '北头树丛', 'x' => 55, 'y' => 200, 'radius' => 3.0, 'safety' => 3.0],
                ],
                'sensitiveZones' => [
                    [
                        'name' => '南边蔬菜基地（敏感作物）',
                        'polygon' => [[-12, -62], [142, -58], [138, -2], [110, 8], [30, 0], [-6, -4]],
                    ],
                ],
                'example' => '东坡七队那块南北长条田今天打小麦，刮北风，下风南边是蔬菜基地，缓冲带留20米；起降点在南边地头机库；药箱20升，喷幅7米，重叠10%；地里有一座高压线塔要绕远8米，还有一根电线杆和北头一片树。',
            ],
            [
                'id' => 'beiling-2',
                'name' => '北岭村二队坡地',
                'aliases' => ['北岭二队', '北岭2队', '北岭坡地', '北岭那块坡地', '二队坡地'],
                'village' => '北岭村',
                'crop' => '油菜',
                'vertices' => [
                    [20, 10], [120, 0], [190, 35], [175, 110],
                    [110, 150], [30, 140], [-15, 80],
                ],
                'home' => ['x' => 60, 'y' => 18],
                'homeNote' => '南坡低地起降场',
                'swathWidth' => 5.5,
                'overlapRate' => 0.20,
                'tankL' => 15,
                'doseLPerMu' => 1.6,
                'wind' => ['fromAzimuth' => 90, 'speed' => 2.0], // 东风，吹向西
                'driftBufferM' => 12,
                'terrain' => [
                    'kind' => 'slope_hill',
                    'base' => 0.0,
                    'grade' => 0.07,          // 向北抬升 7%
                    'azimuth' => 0,          // 上坡方向：正北
                    'mounds' => [
                        ['x' => 120, 'y' => 110, 'r' => 32, 'h' => 7.0], // 东北侧小山包
                    ],
                ],
                'obstacles' => [
                    ['id' => 'bl-p1', 'type' => 'pole', 'name' => '坡中电线杆', 'x' => 70, 'y' => 50, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'bl-t1', 'type' => 'tree', 'name' => '坡腰树', 'x' => 95, 'y' => 80, 'radius' => 3.0, 'safety' => 3.0],
                    ['id' => 'bl-t2', 'type' => 'tree', 'name' => '山包旁树', 'x' => 120, 'y' => 105, 'radius' => 2.5, 'safety' => 3.0],
                ],
                'sensitiveZones' => [
                    [
                        'name' => '西邻梨园（敏感作物）',
                        'polygon' => [[-72, 18], [-16, 10], [-15, 80], [30, 140], [-42, 152], [-82, 102]],
                    ],
                ],
                'example' => '北岭二队的坡地要打油菜，地势南边低北边高还有个山包，必须仿地飞行，保持2.5米相对高度；今天刮东风，下风西边是梨园，留12米漂移缓冲；起降点在南边低地；药箱15升，喷幅5.5米，重叠20%；坡上有一根电线杆和两棵树，注意绕开。',
            ],
            [
                'id' => 'guanjie-1',
                'name' => '关街村一号凹田',
                'aliases' => ['关街一号', '关街1号', '关街凹田', '湾湾?', '凹字形田', '关街村'],
                'village' => '关街村',
                'crop' => '蔬菜',
                'vertices' => [
                    [0, 0], [160, 0], [160, 120], [110, 120],
                    [110, 70], [60, 70], [60, 120], [0, 120],
                ],
                'home' => ['x' => 18, 'y' => 8],
                'homeNote' => '西南角村道边',
                'swathWidth' => 5.0,
                'overlapRate' => 0.20,
                'tankL' => 12,
                'doseLPerMu' => 1.5,
                'wind' => ['fromAzimuth' => 270, 'speed' => 2.0], // 西风，吹向东
                'driftBufferM' => 10,
                'terrain' => null,
                'obstacles' => [
                    ['id' => 'gj-p1', 'type' => 'pole', 'name' => '南排1号电线杆', 'x' => 40, 'y' => 40, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'gj-p2', 'type' => 'pole', 'name' => '南排2号电线杆', 'x' => 85, 'y' => 30, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'gj-p3', 'type' => 'pole', 'name' => '东南电线杆', 'x' => 130, 'y' => 45, 'radius' => 0.25, 'safety' => 5.0],
                    ['id' => 'gj-t1', 'type' => 'tree', 'name' => '北左臂树', 'x' => 25, 'y' => 95, 'radius' => 3.0, 'safety' => 3.0],
                    ['id' => 'gj-t2', 'type' => 'tree', 'name' => '北右臂树', 'x' => 140, 'y' => 95, 'radius' => 3.0, 'safety' => 3.0],
                ],
                'sensitiveZones' => [
                    [
                        'name' => '东邻村边菜地（敏感作物）',
                        'polygon' => [[168, -12], [224, -6], [228, 128], [168, 126]],
                    ],
                ],
                'example' => '关街村一号田形状是个凹字，北边中间缺一块，不好走；里面三根电线杆、左右北头各有一棵树都要绕；今天西风，东边是村边菜地，留10米缓冲；起降点在西南角；药箱只有12升，喷幅5米，重叠20%，中途要多回去加几次药，返航点尽量靠起降点那头。',
            ],
        ];
    }

    public static function get(string $id): ?array
    {
        foreach (self::all() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    /** 按口语里的地块别名/名称匹配，返回 [plot, matchedKeyword]。 */
    public static function findByText(string $text): array
    {
        $best = null;
        $bestLen = 0;
        $keyword = null;
        foreach (self::all() as $p) {
            $names = array_merge([$p['name'], $p['village']], $p['aliases']);
            foreach ($names as $name) {
                if ($name !== '' && mb_strpos($text, $name) !== false && mb_strlen($name) > $bestLen) {
                    $best = $p;
                    $bestLen = mb_strlen($name);
                    $keyword = $name;
                }
            }
        }
        return [$best, $keyword];
    }
}
