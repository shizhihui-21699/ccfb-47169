<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// PHP 内置服务器：静态资源存在时直接交给服务器返回
if (PHP_SAPI === 'cli-server' && $path !== '/') {
    $staticFile = __DIR__ . $path;
    if (is_file($staticFile)) {
        return false;
    }
}

if (str_starts_with($path, '/api/')) {
    \Wam\ApiRouter::handle($path, $method);
}

$plots = \Wam\PlotData::all();
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>植保无人机作业助手 · 离线航线规划</title>
<meta name="claude:viewport-fit-sides" content="cover">
<link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<header class="topbar">
  <div class="brand">
    <span class="brand-mark" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 3v6"/><circle cx="12" cy="11" r="2.2"/>
        <path d="M12 13.2V21"/><path d="M7 7l3 3.5M17 7l-3 3.5"/>
        <path d="M4 9h4M16 9h4"/><path d="M9 21h6"/>
      </svg>
    </span>
    <div>
      <h1>植保无人机作业助手</h1>
      <p>口语描述地块 → 本地仿真模型调用航线规划工具 → 喷洒方案</p>
    </div>
  </div>
  <div class="topbadges">
    <span class="badge badge-offline"><i class="dot"></i>内网离线运行</span>
    <span class="badge badge-model">本地仿真模型</span>
    <span class="badge badge-php">PHP <?= htmlspecialchars(PHP_VERSION, ENT_QUOTES) ?></span>
  </div>
</header>

<main class="layout">
  <!-- 左列：对话 + 参数表单 -->
  <section class="leftcol">
    <div class="card chat-card">
      <div class="card-head">
        <h2>飞手口语指令</h2>
        <span class="sub">支持地块别名、喷幅、药箱、重叠、风向风速、缓冲带、坡地</span>
      </div>
      <div id="chatLog" class="chat-log" aria-live="polite">
        <div class="msg msg-assistant">
          <div class="avatar">助</div>
          <div class="bubble">
            你好，我是服务队的作业规划助手。可以直接用大白话告诉我地块和作业要求，例如点下面的示例。
            我会调用航线规划工具，综合不规则地块、喷幅行距、转弯/重喷漏喷、电线杆树木避让、药箱加药点、坡地仿地和下风漂移缓冲，给出完整方案。
          </div>
        </div>
      </div>
      <div id="chips" class="chips"></div>
      <form id="chatForm" class="chat-form">
        <textarea id="chatInput" rows="2" placeholder="例如：河西三号田，西风3米每秒，东边草莓大棚留15米缓冲，药箱16升，喷幅6米……"></textarea>
        <button type="submit" id="chatSend" class="btn btn-primary">发送</button>
      </form>
    </div>

    <details class="card param-card" open>
      <summary class="card-head summary-head">
        <h2>参数直算（不走对话）</h2>
        <span class="sub">选择地块并调整参数，直接调用 /api/plan</span>
      </summary>
      <form id="planForm" class="param-form">
        <label>地块
          <select id="fPlot"></select>
        </label>
        <div class="grid2">
          <label>喷幅 (m)<input id="fSwath" type="number" step="0.1" min="1" value="6"></label>
          <label>重叠率 (%)<input id="fOverlap" type="number" step="1" min="0" max="60" value="15"></label>
          <label>药箱容量 (L)<input id="fTank" type="number" step="1" min="1" value="16"></label>
          <label>亩用药量 (L/亩)<input id="fDose" type="number" step="0.1" min="0.1" value="1.5"></label>
          <label>风向（来向）
            <select id="fWindFrom">
              <option value="0">北风（向南吹）</option>
              <option value="45">东北风（向西南）</option>
              <option value="90">东风（向西吹）</option>
              <option value="135">东南风（向西北）</option>
              <option value="180">南风（向北吹）</option>
              <option value="225">西南风（向东北）</option>
              <option value="270" selected>西风（向东吹）</option>
              <option value="315">西北风（向东南）</option>
            </select>
          </label>
          <label>风速 (m/s)<input id="fWindSpeed" type="number" step="0.5" min="0" value="3"></label>
          <label>漂移缓冲 (m)<input id="fBuffer" type="number" step="1" min="0" value="15"></label>
          <label>仿地高度 AGL (m)<input id="fAgl" type="number" step="0.1" min="0.5" value="2.5"></label>
        </div>
        <label class="checkline"><input type="checkbox" id="fTerrain"> 启用坡地仿地（仅台账有地形模型的地块有效）</label>
        <button type="submit" class="btn btn-primary btn-block" id="planRun">生成航线方案</button>
        <p class="hint">提示：右侧“航向对比”表格点击任意一行，可按该航向/行距强制重算并在图上查看。</p>
      </form>
    </details>
  </section>

  <!-- 右列：地图 + 指标 + 表格 -->
  <section class="rightcol">
    <div class="card map-card">
      <div class="card-head map-head">
        <h2>航线方案图</h2>
        <div class="layer-toggles" id="layerToggles">
          <label><input type="checkbox" data-layer="routes" checked> 喷洒航线</label>
          <label><input type="checkbox" data-layer="connectors" checked> 转弯/绕障</label>
          <label><input type="checkbox" data-layer="ferries" checked> 加药转场</label>
          <label><input type="checkbox" data-layer="obstacles" checked> 障碍净空</label>
          <label><input type="checkbox" data-layer="buffer" checked> 漂移缓冲</label>
          <label><input type="checkbox" data-layer="terrain" checked> 地形</label>
          <label><input type="checkbox" data-layer="labels" checked> 标注</label>
        </div>
      </div>
      <div class="map-wrap">
        <svg id="mapSvg" viewBox="0 0 1000 660" role="img" aria-label="航线规划地图"></svg>
        <div id="mapEmpty" class="map-empty">
          <div class="map-empty-icon">🗺️</div>
          <p>发送一句口语指令，或在左侧调整参数后点击“生成航线方案”</p>
          <p class="sub">地图将绘制不规则地块、蛇形航线、障碍避让圈、漂移缓冲带、加药点与仿地地形</p>
        </div>
      </div>
      <div id="legend" class="legend"></div>
    </div>

    <div id="metricsRow" class="metrics-row" hidden></div>

    <div class="card">
      <div class="card-head"><h2>航向 × 行距 候选对比</h2><span class="sub" id="candCount"></span></div>
      <div class="table-scroll">
        <table class="data-table" id="candTable">
          <thead>
            <tr>
              <th>#</th><th>航向罗盘°</th><th>行距m</th><th>航线</th><th>转弯</th>
              <th>漏喷㎡</th><th>漏喷率</th><th>重喷㎡</th><th>转场m</th><th>加药</th><th>得分</th>
            </tr>
          </thead>
          <tbody></tbody>
        </table>
      </div>
    </div>

    <div class="two-col-cards">
      <div class="card">
        <div class="card-head"><h2>加药架次与返航点</h2></div>
        <div class="table-scroll">
          <table class="data-table" id="refillTable">
            <thead><tr><th>架次</th><th>药量L</th><th>药箱占用</th><th>作业面积亩</th><th>加药点坐标</th><th>返航m</th><th>再出发m</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <div class="card-head"><h2>告警与校核</h2></div>
        <ul id="warningList" class="warning-list"><li class="muted">尚未生成方案。</li></ul>
        <div id="terrainProfile" class="profile-box" hidden>
          <h3>最大坡度航段地形剖面</h3>
          <svg id="profileSvg" viewBox="0 0 420 140"></svg>
          <p class="hint" id="profileCaption"></p>
        </div>
      </div>
    </div>
  </section>
</main>

<footer class="footer">
  <span>WAM 植保无人机作业助手 · 纯 PHP 实现，无 Composer 依赖 · 规划与仿真模型均在本机/内网运行</span>
  <span id="apiStatus" class="muted">检查服务中…</span>
</footer>

<script src="/assets/app.js" defer></script>
</body>
</html>
