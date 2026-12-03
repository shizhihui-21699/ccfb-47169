/* 植保无人机作业助手前端：对话、参数直算、SVG 方案地图、候选对比。
   纯原生 JS，无外部 CDN，适配内网离线环境。 */
(() => {
  'use strict';

  const SVGNS = 'http://www.w3.org/2000/svg';
  const W = 1000, H = 660, PAD = 14;
  const LOAD_COLORS = ['#2563eb', '#dc2626', '#16a34a', '#9333ea', '#ea580c', '#0891b2', '#be185d', '#65a30d'];
  const LAYER_KEYS = ['routes', 'connectors', 'ferries', 'obstacles', 'buffer', 'terrain', 'labels'];

  const state = { plots: [], plan: null, layers: Object.fromEntries(LAYER_KEYS.map(k => [k, true])) };
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }
  function fmt(n, digits = 0) {
    if (n === null || n === undefined || Number.isNaN(n)) return '—';
    return Number(n).toLocaleString('zh-CN', { maximumFractionDigits: digits, minimumFractionDigits: digits });
  }
  function svgEl(name, attrs = {}, parent) {
    const e = document.createElementNS(SVGNS, name);
    for (const [k, v] of Object.entries(attrs)) {
      if (k === 'text') e.textContent = v;
      else e.setAttribute(k, v);
    }
    if (parent) parent.appendChild(e);
    return e;
  }
  async function api(path, body) {
    const res = await fetch(path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body || {}),
    });
    let data = null;
    try { data = await res.json(); } catch { /* ignore */ }
    if (!res.ok || (data && data.ok === false)) {
      throw new Error(data?.error || `请求失败（HTTP ${res.status}）`);
    }
    return data;
  }

  // ---------------------------------------------------------------- 初始化
  async function init() {
    bindUI();
    try {
      const health = await fetch('/api/health').then(r => r.json());
      $('#apiStatus').textContent = `API 正常 · ${health.service}`;
    } catch {
      $('#apiStatus').textContent = 'API 不可用（请用 php -S 启动）';
    }
    try {
      const data = await fetch('/api/plots').then(r => r.json());
      state.plots = data.plots || [];
      populatePlotSelect();
      renderChips();
      syncFormFromPlot(state.plots[0]);
      await runPlan(); // 首屏直接出一份方案
    } catch (e) {
      addAssistantBubble('地块台账加载失败：' + e.message);
    }
  }

  function populatePlotSelect() {
    const sel = $('#fPlot');
    sel.innerHTML = state.plots.map(p =>
      `<option value="${esc(p.id)}">${esc(p.name)}（${fmt(p.areaMu, 1)} 亩 · ${p.obstacles.length} 障碍）</option>`).join('');
    sel.addEventListener('change', () => {
      const p = state.plots.find(x => x.id === sel.value);
      if (p) { syncFormFromPlot(p); runPlan(); }
    });
  }

  function renderChips() {
    $('#chips').innerHTML = state.plots.map(p =>
      `<button type="button" class="chip" data-id="${esc(p.id)}"><b>${esc(p.name)}</b> · ${esc(p.crop)} ${fmt(p.areaMu, 1)}亩</button>`).join('');
    $$('.chip').forEach(btn => btn.addEventListener('click', () => {
      const p = state.plots.find(x => x.id === btn.dataset.id);
      if (p) {
        $('#chatInput').value = p.example;
        sendChat(p.example);
        $('#chatInput').value = '';
      }
    }));
  }

  function syncFormFromPlot(p) {
    $('#fPlot').value = p.id;
    $('#fSwath').value = p.swathWidth;
    $('#fOverlap').value = Math.round(p.overlapRate * 100);
    $('#fTank').value = p.tankL;
    $('#fDose').value = p.doseLPerMu;
    $('#fWindFrom').value = String(p.wind.fromAzimuth ?? 270);
    $('#fWindSpeed').value = p.wind.speed ?? 2;
    $('#fBuffer').value = p.driftBufferM ?? 0;
    $('#fAgl').value = 2.5;
    $('#fTerrain').checked = !!p.terrain;
  }

  function collectFormRequest(extra = {}) {
    const plotId = $('#fPlot').value;
    const p = state.plots.find(x => x.id === plotId);
    return {
      plotId,
      swathWidth: parseFloat($('#fSwath').value) || p?.swathWidth || 6,
      overlapRate: (parseFloat($('#fOverlap').value) || 0) / 100,
      tankL: parseFloat($('#fTank').value) || 16,
      doseLPerMu: parseFloat($('#fDose').value) || 1.5,
      wind: { fromAzimuth: parseFloat($('#fWindFrom').value) || 0, speed: parseFloat($('#fWindSpeed').value) || 0 },
      driftBufferM: parseFloat($('#fBuffer').value) || 0,
      agl: parseFloat($('#fAgl').value) || 2.5,
      terrain: $('#fTerrain').checked ? (p?.terrain ?? true) : false,
      ...extra,
    };
  }

  function syncFormFromPlan(plan) {
    const r = plan.request;
    $('#fPlot').value = plan.plot.id || $('#fPlot').value;
    $('#fSwath').value = r.swathWidth;
    $('#fOverlap').value = Math.round(r.overlapRate * 100);
    $('#fTank').value = r.tankL;
    $('#fDose').value = r.doseLPerMu;
    $('#fWindFrom').value = String(r.windFromAzimuth);
    $('#fWindSpeed').value = r.windSpeed;
    $('#fBuffer').value = r.driftBufferM;
    $('#fAgl').value = r.agl;
    $('#fTerrain').checked = !!plan.terrain;
  }

  function bindUI() {
    $('#chatForm').addEventListener('submit', e => {
      e.preventDefault();
      const msg = $('#chatInput').value.trim();
      if (msg) { $('#chatInput').value = ''; sendChat(msg); }
    });
    $('#planForm').addEventListener('submit', e => { e.preventDefault(); runPlan(); });
    $$('#layerToggles input').forEach(cb => cb.addEventListener('change', () => {
      state.layers[cb.dataset.layer] = cb.checked;
      applyLayerVisibility();
    }));
  }

  // ---------------------------------------------------------------- 对话
  async function sendChat(text) {
    appendUserBubble(text);
    const typing = appendTyping();
    setChatBusy(true);
    try {
      const res = await api('/api/chat', { message: text });
      typing.remove();
      appendAssistantMessage(res);
      if (res.plan) { syncFormFromPlan(res.plan); renderPlan(res.plan); }
    } catch (e) {
      typing.remove();
      addAssistantBubble('规划失败：' + e.message);
    } finally {
      setChatBusy(false);
      scrollChat();
    }
  }

  async function runPlan(extra) {
    const btn = $('#planRun');
    btn.disabled = true;
    btn.textContent = '规划计算中…';
    try {
      const plan = await api('/api/plan', collectFormRequest(extra));
      state.plan = plan;
      renderPlan(plan);
    } catch (e) {
      addAssistantBubble('规划失败：' + e.message);
    } finally {
      btn.disabled = false;
      btn.textContent = '生成航线方案';
    }
  }

  function setChatBusy(busy) { $('#chatSend').disabled = busy; }
  function scrollChat() { const log = $('#chatLog'); log.scrollTop = log.scrollHeight; }

  function appendUserBubble(text) {
    const log = $('#chatLog');
    const msg = document.createElement('div');
    msg.className = 'msg msg-user';
    msg.innerHTML = `<div class="avatar">飞手</div><div class="bubble">${esc(text)}</div>`;
    log.appendChild(msg);
    scrollChat();
  }

  function addAssistantBubble(text) {
    const log = $('#chatLog');
    const msg = document.createElement('div');
    msg.className = 'msg msg-assistant';
    msg.innerHTML = `<div class="avatar">助</div><div class="bubble"></div>`;
    $('.bubble', msg).textContent = text;
    log.appendChild(msg);
    scrollChat();
    return msg;
  }

  function appendTyping() {
    const log = $('#chatLog');
    const msg = document.createElement('div');
    msg.className = 'msg msg-assistant';
    msg.innerHTML = `<div class="avatar">助</div><div class="bubble"><div class="typing"><span></span><span></span><span></span>本地仿真模型思考与工具调用中</div></div>`;
    log.appendChild(msg);
    scrollChat();
    return msg;
  }

  function appendAssistantMessage(res) {
    const log = $('#chatLog');
    const msg = document.createElement('div');
    msg.className = 'msg msg-assistant';
    const bubble = document.createElement('div');
    bubble.className = 'bubble';

    const reply = document.createElement('div');
    reply.className = 'reply-text';
    reply.textContent = res.reply || '';
    bubble.appendChild(reply);

    if (Array.isArray(res.trace) && res.trace.length) {
      const det = document.createElement('details');
      det.className = 'trace';
      det.open = false;
      const calls = res.trace.filter(t => t.kind === 'tool_call').length;
      det.innerHTML = `<summary>🔧 本地仿真模型工具调用链路（${calls} 次工具调用 / ${res.trace.length} 步）</summary>`;
      const body = document.createElement('div');
      for (const t of res.trace) {
        if (t.kind === 'model_thought') {
          const d = document.createElement('div');
          d.className = 'trace-step';
          d.textContent = '💭 ' + t.text;
          body.appendChild(d);
        } else if (t.kind === 'tool_call') {
          const call = document.createElement('div');
          call.className = 'trace-call';
          call.innerHTML = `<div class="tc-head">⚙️ ${esc(t.tool)}</div>`;
          const bd = document.createElement('div');
          bd.className = 'tc-body';
          const pre = document.createElement('pre');
          pre.textContent = JSON.stringify(t.args, null, 2);
          bd.appendChild(pre);
          call.appendChild(bd);
          body.appendChild(call);
        } else if (t.kind === 'tool_result') {
          const r = document.createElement('div');
          r.className = 'trace-result';
          r.textContent = (t.ok ? '✓ ' : '✗ ') + t.tool + '：' + t.summary;
          body.appendChild(r);
        }
      }
      det.appendChild(body);
      bubble.appendChild(det);
    }
    msg.appendChild(document.createElement('div')).className = 'avatar';
    msg.querySelector('.avatar').textContent = '助';
    msg.appendChild(bubble);
    log.appendChild(msg);
    scrollChat();
  }

  // ---------------------------------------------------------------- 方案渲染
  function renderPlan(plan) {
    state.plan = plan;
    $('#mapEmpty').hidden = true;
    renderMetrics(plan);
    renderCandidates(plan);
    renderRefills(plan);
    renderWarnings(plan);
    renderProfile(plan);
    renderLegend(plan);
    renderMap(plan);
    applyLayerVisibility();
  }

  function metricCard(k, v, u, cls = '', title = '') {
    return `<div class="metric ${cls}" title="${esc(title)}"><div class="k">${esc(k)}</div><div class="v">${v}<span class="u">${esc(u)}</span></div></div>`;
  }

  function renderMetrics(p) {
    const m = p.metrics, h = p.heading;
    const missCls = m.missRate < 0.02 ? 'good' : m.missRate < 0.05 ? 'warn' : 'bad';
    const slopeCls = !p.terrain ? '' : (m.maxSlopeDeg >= 12 ? 'warn' : 'good');
    const html = [
      metricCard('推荐航向（罗盘）', fmt(h.compass, 1), '°', 'good', `数学角 ${h.alpha}°，平行于最优地块边方向`),
      metricCard('转弯次数', m.turns, '次', m.turns <= 30 ? 'good' : 'warn', `地头转弯 ${m.headlandTurns}，绕障缺口 ${m.detours}`),
      metricCard('漏喷面积', fmt(m.missAreaM2), '㎡', missCls, `漏喷率 ${(m.missRate * 100).toFixed(2)}%（栅格 1m 实算，不含漂移缓冲带）`),
      metricCard('重喷面积', fmt(m.overlapAreaM2), '㎡', m.overlapRate < 0.18 ? 'good' : 'warn', `重喷率 ${(m.overlapRate * 100).toFixed(2)}%（含按重叠率设计的相邻幅搭接）`),
      metricCard('地块面积', fmt(m.plotAreaMu, 1), '亩', '', `${fmt(m.plotAreaM2)} ㎡；计划喷洒 ${fmt(m.plannedAreaM2)} ㎡`),
      metricCard('预计用药', fmt(m.chemicalL, 1), 'L', '', `按 ${p.request.doseLPerMu} L/亩 估算`),
      metricCard('中途加药', m.refillCount, '次', m.refillCount <= 2 ? 'good' : 'warn', `${m.loadCount} 个架次，药箱 ${p.request.tankL}L（可用 92%）`),
      metricCard('喷洒航线总长', fmt(m.sprayLengthM / 1000, 2), 'km', '', `${m.rows} 条扫描线 / ${m.sprayPasses} 个航段`),
      metricCard('起降转场合计', fmt(m.ferryM), 'm', m.ferryM < 2500 ? 'good' : 'warn', '含出库、加药往返与作业结束归巢'),
      metricCard('最大坡度', p.terrain ? fmt(m.maxSlopeDeg, 1) : '0', '°', p.terrain ? slopeCls : '', p.terrain ? `仿地 AGL ${p.terrain.agl}m` : '平地地块'),
    ].join('');
    const row = $('#metricsRow');
    row.hidden = false;
    row.innerHTML = html;
  }

  function renderCandidates(p) {
    const tb = $('#candTable tbody');
    $('#candCount').textContent = `共评估 ${p.candidateTotal} 个航向×行距组合，下表为最优 15 个（点击行强制按该方案重算）`;
    const maxScore = Math.max(...p.candidates.map(c => c.score), 1);
    tb.innerHTML = p.candidates.map(c => {
      const selected = Math.abs(c.alpha - p.heading.alpha) < 0.6 && Math.abs(c.spacing - p.heading.spacing) < 0.06;
      const missCls = c.missRate < 0.02 ? 'good' : c.missRate < 0.05 ? 'warn' : 'bad';
      return `<tr data-alpha="${c.alpha}" data-spacing="${c.spacing}" class="${selected ? 'selected' : ''}" title="点击按此航向/行距重新规划">
        <td>${c.rank}${c.forced ? ' ★' : ''}</td>
        <td>${fmt(c.compass, 0)}° <span class="muted">/ ${fmt(c.alpha, 0)}°</span></td>
        <td>${fmt(c.spacing, 2)}</td>
        <td>${c.rows}</td>
        <td>${c.turns} <span class="muted">(${c.headlandTurns}+${c.detours})</span></td>
        <td class="${missCls === 'good' ? '' : missCls}">${fmt(c.missAreaM2)}</td>
        <td class="${missCls === 'good' ? 'good' : missCls}">${(c.missRate * 100).toFixed(2)}%</td>
        <td>${fmt(c.overlapAreaM2)}</td>
        <td>${fmt(c.ferryM)}</td>
        <td>${c.refillCount}</td>
        <td class="score-cell"><span class="bar-cell"><span class="bar"><i style="width:${Math.round(c.score / maxScore * 100)}%"></i></span>${fmt(c.score, 3)}</span></td>
      </tr>`;
    }).join('');
    $$('tr', tb).forEach(tr => tr.addEventListener('click', () => {
      const extra = { headingAngle: parseFloat(tr.dataset.alpha), spacing: parseFloat(tr.dataset.spacing) };
      runPlan(extra).then(() => {
        document.querySelector('.map-card').scrollIntoView({ behavior: 'smooth', block: 'start' });
      });
    }));
  }

  function renderRefills(p) {
    const tb = $('#refillTable tbody');
    const finalFerry = p.ferries.find(f => f.type === 'final');
    tb.innerHTML = p.loads.map(load => {
      const r = p.refills.find(x => x.afterLoad === load.index);
      const areaMu = load.areaM2 / 666.6667;
      const capCls = load.capacityPct > 92 ? 'warn' : 'good';
      let coord, ret, out;
      if (r) {
        coord = `(${fmt(r.x, 0)}, ${fmt(r.y, 0)})${r.atRowEnd ? '' : ' ⚠段中'}`;
        ret = fmt(r.returnDistM);
        out = fmt(r.outDistM);
      } else {
        coord = '作业结束';
        ret = finalFerry ? fmt(finalFerry.lengthM) : '—';
        out = '—';
      }
      return `<tr>
        <td><b>第 ${load.index} 架次</b></td>
        <td>${fmt(load.volumeL, 1)} / ${load.tankL}L</td>
        <td class="${capCls}"><span class="bar" style="width:56px"><i style="width:${Math.min(100, load.capacityPct)}%"></i></span>${load.capacityPct}%</td>
        <td>${fmt(areaMu, 1)}</td>
        <td style="text-align:left;font-family:var(--mono);font-size:11.5px">${coord}</td>
        <td>${ret}</td>
        <td>${out}</td>
      </tr>`;
    }).join('');
  }

  function renderWarnings(p) {
    const ul = $('#warningList');
    const items = (p.warnings || []).map(w => `<li class="warn-item">⚠️ ${esc(w)}</li>`);
    const clearanceOk = p.metrics.minClearanceMarginM >= -0.05;
    items.push(`<li class="ok-item">✓ 障碍净空校核${clearanceOk ? '通过' : '异常'}：` +
      p.obstacles.map(o => `${esc(o.name)} 中心线最近 ${fmt(o.minLineDistanceM, 1)}m / 避让半径 ${fmt(o.clearanceR, 1)}m`).join('；') + `。</li>`);
    items.push(`<li class="ok-item">✓ 漂移缓冲带 ${fmt(p.drift.widthM, 0)}m，栅格核算缓冲带内被喷洒 ${fmt(p.metrics.bufferSprayedAreaM2)} ㎡。</li>`);
    if (!p.terrain) items.push(`<li class="muted">本地块为平地，未启用地形跟随。</li>`);
    ul.innerHTML = items.join('');
  }

  function renderProfile(p) {
    const box = $('#terrainProfile');
    const wp = p.terrain?.worstProfile?.profile;
    if (!wp || wp.length < 2) { box.hidden = true; return; }
    box.hidden = false;
    const svg = $('#profileSvg');
    svg.innerHTML = '';
    const PW = 420, PH = 140, ML = 34, MR = 10, MT = 14, MB = 22;
    const zs = wp.map(q => q.z), alts = wp.map(q => q.alt);
    let lo = Math.min(...zs) - 1.5, hi = Math.max(...alts) + 1.5;
    const X = d => ML + (d / wp[wp.length - 1].d) * (PW - ML - MR);
    const Y = z => MT + (1 - (z - lo) / (hi - lo)) * (PH - MT - MB);
    const pathFor = key => wp.map((q, i) => `${i ? 'L' : 'M'}${X(q.d).toFixed(1)},${Y(q[key]).toFixed(1)}`).join(' ');
    svgEl('path', { d: pathFor('z'), fill: 'none', stroke: '#2f7d32', 'stroke-width': 2 }, svg);
    svgEl('path', { d: pathFor('alt'), fill: 'none', stroke: '#2563eb', 'stroke-width': 2, 'stroke-dasharray': '5 3' }, svg);
    svgEl('line', { x1: ML, y1: PH - MB, x2: PW - MR, y2: PH - MB, class: 'profile-axis' }, svg);
    svgEl('text', { x: ML, y: PH - 6, 'font-size': 10, class: 'profile-txt', text: '起点' }, svg);
    svgEl('text', { x: PW - MR - 24, y: PH - 6, 'font-size': 10, class: 'profile-txt', text: `${fmt(wp[wp.length - 1].d, 0)}m` }, svg);
    svgEl('text', { x: 4, y: MT + 4, 'font-size': 10, fill: '#2563eb', text: '飞行海拔' }, svg);
    svgEl('text', { x: 4, y: MT + 17, 'font-size': 10, fill: '#2f7d32', text: '地面高程' }, svg);
    $('#profileCaption').textContent =
      `最陡航段 #${p.terrain.worstProfile.legId}，沿线最大坡度 ${fmt(p.metrics.maxSlopeDeg, 1)}°；蓝虚线为仿地飞行海拔（地面 + AGL ${p.terrain.agl}m）。`;
  }

  function renderLegend(p) {
    const items = [
      `<span class="legend-item"><span class="legend-swatch" style="background:rgba(47,125,50,.25);border:1.5px solid #2f7d32"></span>地块边界</span>`,
      `<span class="legend-item"><span class="legend-line" style="border-color:#2563eb"></span>喷洒航线（颜色按架次）</span>`,
      `<span class="legend-item"><span class="legend-dash" style="border-color:#647469"></span>地头转弯/绕障连接</span>`,
      `<span class="legend-item"><span class="legend-dash" style="border-color:#9333ea"></span>加药/归巢转场</span>`,
      `<span class="legend-item"><span class="legend-swatch" style="background:rgba(220,38,38,.08);border:1.5px dashed #dc2626"></span>障碍安全避让圈</span>`,
      `<span class="legend-item"><span class="legend-swatch" style="background:repeating-linear-gradient(45deg,rgba(217,119,6,.28) 0 4px,rgba(217,119,6,.08) 4px 8px);border:1.5px dashed #d97706"></span>漂移缓冲带</span>`,
      `<span class="legend-item"><span class="legend-swatch" style="background:rgba(219,39,119,.12);border:1.5px dashed #db2777"></span>敏感作物区</span>`,
      `<span class="legend-item"><span class="legend-swatch" style="background:#1d4ed8;border-radius:50%"></span>起降点/加药基地</span>`,
      `<span class="legend-item"><span class="legend-swatch" style="background:#fff;border:2.5px solid #b91c1c;border-radius:50%"></span>中途加药端头</span>`,
    ];
    $('#legend').innerHTML = items.join('');
  }

  // ---------------------------------------------------------------- SVG 地图
  function renderMap(p) {
    const svg = $('#mapSvg');
    svg.innerHTML = '';
    const b = p.viewBounds;
    const bw = b.maxX - b.minX, bh = b.maxY - b.minY;
    const s = Math.min((W - 2 * PAD) / bw, (H - 2 * PAD) / bh);
    const mx = x => PAD + (x - b.minX) * s;
    const my = y => H - PAD - (y - b.minY) * s;
    const pts = poly => poly.map(q => `${mx(q[0]).toFixed(1)},${my(q[1]).toFixed(1)}`).join(' ');

    // defs
    const defs = svgEl('defs', {}, svg);
    const pat = svgEl('pattern', { id: 'hatchAmber', patternUnits: 'userSpaceOnUse', width: 9, height: 9, patternTransform: 'rotate(45)' }, defs);
    svgEl('line', { x1: 0, y1: 0, x2: 0, y2: 9, stroke: '#d97706', 'stroke-width': 2.2, opacity: 0.55 }, pat);
    const marker = svgEl('marker', { id: 'arrowCyan', viewBox: '0 0 10 10', refX: 8, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto-start-reverse' }, defs);
    svgEl('path', { d: 'M0,0 L10,5 L0,10 z', fill: '#0e7490' }, marker);
    const clip = svgEl('clipPath', { id: 'plotClip' }, defs);
    svgEl('polygon', { points: pts(p.plot.vertices) }, clip);

    const gTerrain = svgEl('g', { id: 'layer-terrain' }, svg);
    const gBuffer = svgEl('g', { id: 'layer-buffer' }, svg);
    const gSensitive = svgEl('g', {}, svg);
    const gPlot = svgEl('g', {}, svg);
    const gObstacles = svgEl('g', { id: 'layer-obstacles' }, svg);
    const gFerries = svgEl('g', { id: 'layer-ferries' }, svg);
    const gConnectors = svgEl('g', { id: 'layer-connectors' }, svg);
    const gRoutes = svgEl('g', { id: 'layer-routes' }, svg);
    const gRefills = svgEl('g', {}, svg);
    const gHome = svgEl('g', {}, svg);
    const gLabels = svgEl('g', { id: 'layer-labels' }, svg);
    const gWind = svgEl('g', {}, svg);
    const gNorth = svgEl('g', {}, svg);

    // 地形栅格（裁剪到地块内）
    if (p.terrain?.values) {
      const t = p.terrain;
      const tg = svgEl('g', { 'clip-path': 'url(#plotClip)' }, gTerrain);
      const stops = [[205, 233, 196], [166, 217, 106], [217, 179, 109], [140, 81, 18]];
      const zLo = t.min, zHi = t.max;
      const colorFor = z => {
        const f = zHi > zLo ? (z - zLo) / (zHi - zLo) : 0;
        const seg = f * (stops.length - 1);
        const i = Math.min(stops.length - 2, Math.floor(seg));
        const u = seg - i;
        const a = stops[i], c = stops[i + 1];
        return `rgb(${Math.round(a[0] + (c[0] - a[0]) * u)},${Math.round(a[1] + (c[1] - a[1]) * u)},${Math.round(a[2] + (c[2] - a[2]) * u)})`;
      };
      for (let j = 0; j < t.rows; j++) {
        for (let i = 0; i < t.cols; i++) {
          const z = t.values[j][i];
          svgEl('rect', {
            x: mx(t.x0 + i * t.dx).toFixed(1),
            y: my(t.y0 + (j + 1) * t.dy).toFixed(1),
            width: Math.max(1, t.dx * s).toFixed(1),
            height: Math.max(1, t.dy * s).toFixed(1),
            fill: colorFor(z), opacity: 0.55,
          }, tg);
        }
      }
    }

    // 敏感作物区
    for (const sz of p.sensitiveZones || []) {
      svgEl('polygon', { points: pts(sz.polygon), fill: 'rgba(219,39,119,0.10)', stroke: '#db2777', 'stroke-width': 1.6, 'stroke-dasharray': '7 4' }, gSensitive);
      const c = centroid(sz.polygon);
      svgEl('text', { x: mx(c[0]), y: my(c[1]), 'text-anchor': 'middle', class: 'svg-label-sm', fill: '#be185d', text: sz.name });
    }

    // 漂移缓冲带
    for (const q of p.drift?.quads || []) {
      svgEl('polygon', { points: pts(q), fill: 'rgba(245,158,11,0.16)', stroke: '#d97706', 'stroke-width': 1.6, 'stroke-dasharray': '6 4' }, gBuffer);
      svgEl('polygon', { points: pts(q), fill: 'url(#hatchAmber)', opacity: 0.9 }, gBuffer);
    }

    // 地块
    svgEl('polygon', {
      points: pts(p.plot.vertices), fill: 'rgba(47,125,50,0.14)', stroke: '#2f7d32',
      'stroke-width': 2.6, 'stroke-linejoin': 'round', class: 'plot-boundary',
    }, gPlot);
    const pc = centroid(p.plot.vertices);
    svgEl('text', { x: mx(pc[0]), y: my(pc[1]) - 6, 'text-anchor': 'middle', class: 'svg-label', 'font-size': 16, text: `${p.plot.name} · ${fmt(p.plot.areaMu, 1)}亩` }, gLabels);

    // 障碍安全圈 + 图标
    for (const o of p.obstacles || []) {
      const cx = mx(o.x), cy = my(o.y), rr = Math.max(6, o.clearanceR * s);
      svgEl('circle', { cx, cy, r: rr.toFixed(1), fill: 'rgba(220,38,38,0.07)', stroke: '#dc2626', 'stroke-width': 1.3, 'stroke-dasharray': '5 4' }, gObstacles);
      const icon = o.type === 'tree' ? '🌳' : o.type === 'tower' ? '🗼' : '⚡';
      svgEl('text', { x: cx, y: cy + 5, 'text-anchor': 'middle', 'font-size': 15, text: icon }, gObstacles);
      svgEl('text', { x: cx, y: cy - rr - 5, 'text-anchor': 'middle', class: 'svg-label-sm', text: `${o.name} R${fmt(o.clearanceR, 0)}m` }, gLabels);
    }

    // 转场/加药折线（紫色虚线）
    for (const f of p.ferries || []) {
      svgEl('polyline', {
        points: pts(f.points), fill: 'none', stroke: '#9333ea', 'stroke-width': 1.6,
        'stroke-dasharray': '7 5', opacity: 0.75, 'stroke-linejoin': 'round',
      }, gFerries);
    }

    // 转弯/绕障连接
    for (const c of p.connectors || []) {
      svgEl('polyline', {
        points: pts(c.points), fill: 'none',
        stroke: c.type === 'detour' ? '#b45309' : '#647469',
        'stroke-width': c.type === 'detour' ? 1.8 : 1.4,
        'stroke-dasharray': c.type === 'detour' ? '3 3' : '5 4',
        opacity: 0.9, 'stroke-linejoin': 'round',
      }, gConnectors);
    }

    // 喷洒航线：喷幅色带 + 中心线 + 方向箭头
    for (const leg of p.legs || []) {
      const color = LOAD_COLORS[(leg.load - 1) % LOAD_COLORS.length];
      const ax = mx(leg.a[0]), ay = my(leg.a[1]), bx = mx(leg.b[0]), by = my(leg.b[1]);
      svgEl('line', { x1: ax, y1: ay, x2: bx, y2: by, stroke: color, 'stroke-width': Math.max(3, p.heading.swath * s * 0.92).toFixed(1), 'stroke-linecap': 'round', opacity: 0.16 }, gRoutes);
      svgEl('line', { x1: ax, y1: ay, x2: bx, y2: by, stroke: color, 'stroke-width': 1.7, 'stroke-linecap': 'round', opacity: 0.95 }, gRoutes);
      // 方向箭头（屏幕坐标中 y 已翻转）
      const dx = bx - ax, dy = by - ay, L = Math.hypot(dx, dy) || 1;
      const ux = dx / L, uy = dy / L;
      const mxp = (ax + bx) / 2, myp = (ay + by) / 2;
      const tip = [mxp + ux * 8, myp + uy * 8];
      const base = [mxp - ux * 5, myp - uy * 5];
      const perp = [-uy * 4.2, ux * 4.2];
      svgEl('polygon', {
        points: `${tip[0].toFixed(1)},${tip[1].toFixed(1)} ${(base[0] + perp[0]).toFixed(1)},${(base[1] + perp[1]).toFixed(1)} ${(base[0] - perp[0]).toFixed(1)},${(base[1] - perp[1]).toFixed(1)}`,
        fill: color, stroke: '#fff', 'stroke-width': 0.8,
      }, gRoutes);
    }

    // 加药端头标记
    for (const r of p.refills || []) {
      const cx = mx(r.x), cy = my(r.y);
      svgEl('circle', { cx, cy, r: 8.5, fill: '#ffffff', stroke: '#b91c1c', 'stroke-width': 2.6 }, gRefills);
      svgEl('text', { x: cx, y: cy + 3.6, 'text-anchor': 'middle', 'font-size': 11, 'font-weight': 800, fill: '#b91c1c', text: String(r.index) }, gRefills);
      svgEl('text', { x: cx + 12, y: cy - 9, class: 'svg-label-sm', fill: '#b91c1c', text: `加药${r.index}·返航${r.returnDistM}m` }, gLabels);
    }

    // 起降点
    const hx = mx(p.home.x), hy = my(p.home.y);
    svgEl('circle', { cx: hx, cy: hy, r: 10, fill: '#1d4ed8', stroke: '#fff', 'stroke-width': 2.5 }, gHome);
    svgEl('text', { x: hx, y: hy + 4, 'text-anchor': 'middle', 'font-size': 11.5, 'font-weight': 800, fill: '#fff', text: '起' }, gHome);
    svgEl('text', { x: hx + 13, y: hy + 4, class: 'svg-label', fill: '#1d4ed8', text: `起降点${p.homeNote ? '·' + p.homeNote : ''}` }, gLabels);

    // 风场指示器（固定画布左上的屏幕坐标；世界 y 向北，屏幕 y 向下故方向 y 取反）
    const wd = p.drift?.direction || [1, 0];
    const wdx = wd[0];
    const wdy = -wd[1];
    const wx0 = 52, wy0 = 70, wlen = 48;
    svgEl('line', {
      x1: wx0, y1: wy0, x2: (wx0 + wdx * wlen).toFixed(1), y2: (wy0 + wdy * wlen).toFixed(1),
      stroke: '#0e7490', 'stroke-width': 2.6, 'marker-end': 'url(#arrowCyan)',
    }, gWind);
    const windName = windLabel(p.drift?.fromAzimuth);
    svgEl('text', { x: 40, y: 42, class: 'svg-wind', text: `${windName} ${p.request.windSpeed}m/s · 漂移朝向 ${p.drift?.toAzimuth ?? ''}°` }, gWind);

    // 指北针
    svgEl('circle', { cx: W - 46, cy: 52, r: 20, class: 'north-disc', 'stroke-width': 1.5, opacity: 0.95 }, gNorth);
    svgEl('polygon', { points: `${W - 46},38 ${W - 52},58 ${W - 46},53 ${W - 40},58`, class: 'north-needle' }, gNorth);
    svgEl('text', { x: W - 46, y: 32, 'text-anchor': 'middle', 'font-size': 12, 'font-weight': 800, class: 'north-n', text: 'N' }, gNorth);
  }

  function applyLayerVisibility() {
    for (const key of LAYER_KEYS) {
      const g = document.getElementById('layer-' + key);
      if (g) g.style.display = state.layers[key] ? '' : 'none';
    }
  }

  function centroid(poly) {
    let x = 0, y = 0;
    for (const p of poly) { x += p[0]; y += p[1]; }
    return [x / poly.length, y / poly.length];
  }

  function windLabel(az) {
    const map = { 0: '北风', 45: '东北风', 90: '东风', 135: '东南风', 180: '南风', 225: '西南风', 270: '西风', 315: '西北风' };
    if (az === null || az === undefined) return '风';
    return map[Math.round(az / 45) * 45] || `${az}°风`;
  }

  document.addEventListener('DOMContentLoaded', init);
})();
