<?php
declare(strict_types=1);
/** All Pest home dashboard (sidebar: Dashboard): live headline figures with trends, what needs attention, a six-month chart, the open pipeline, top clients and recent activity. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.pages')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$who = trim(explode(' ', trim((string)($_SESSION['nu_name'] ?? $_SESSION['nu_username'] ?? '')))[0] ?? '');
?>
<style>
.apd{--g1:#16a34a;--g2:#0f766e;--g3:#0e7490;--ink:#0f2a1c;--mut:#5b6f63;--line:#e3ebe6;--card:#fff;--bad:#dc2626;--warn:#d97706;--info:#0e7490;--ok:#16a34a;color:var(--ink);width:100%;max-width:none;margin:0}
.apd *{box-sizing:border-box}
.apd h2{font-size:15px;font-weight:700;margin:0;letter-spacing:.01em}
.apd .hero{position:relative;overflow:hidden;border-radius:20px;padding:26px 28px;color:#fff;background:linear-gradient(120deg,#0b3d2a 0%,#0f766e 55%,#0e7490 100%);box-shadow:0 18px 40px rgba(15,118,110,.28)}
.apd .hero::before{content:"";position:absolute;right:-60px;top:-80px;width:340px;height:340px;border-radius:50%;background:radial-gradient(circle,rgba(163,230,53,.35),transparent 65%);animation:apd-float 14s ease-in-out infinite alternate}
.apd .hero::after{content:"";position:absolute;left:30%;bottom:-120px;width:380px;height:260px;border-radius:50%;background:radial-gradient(circle,rgba(255,255,255,.16),transparent 65%);animation:apd-float 18s ease-in-out infinite alternate-reverse}
@keyframes apd-float{to{transform:translate(-40px,30px) scale(1.15)}}
.apd .hero>*{position:relative;z-index:1}
.apd .hero-top{display:flex;flex-wrap:wrap;gap:12px 20px;align-items:flex-start;justify-content:space-between}
.apd .hero h1{font-size:26px;line-height:1.2;margin:0;font-weight:800;letter-spacing:-.01em;color:#fff}
.apd .hero .sub{margin:6px 0 0;font-size:14px;color:rgba(255,255,255,.82)}
.apd .live{display:inline-flex;align-items:center;gap:8px;padding:6px 12px;border-radius:99px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.22);font-size:12.5px;backdrop-filter:blur(6px)}
.apd .live i{width:8px;height:8px;border-radius:50%;background:#86efac;box-shadow:0 0 0 0 rgba(134,239,172,.8);animation:apd-pulse 2s infinite}
.apd .live.bad i{background:#fca5a5;animation:none}
@keyframes apd-pulse{70%{box-shadow:0 0 0 9px rgba(134,239,172,0)}100%{box-shadow:0 0 0 0 rgba(134,239,172,0)}}
.apd .live button{all:unset;cursor:pointer;margin-left:4px;padding:2px 8px;border-radius:99px;background:rgba(255,255,255,.2);font-weight:600}
.apd .live button:hover{background:rgba(255,255,255,.34)}
.apd .actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px}
.apd .actions button{all:unset;cursor:pointer;display:inline-flex;align-items:center;gap:8px;padding:10px 16px;border-radius:12px;font-size:14px;font-weight:700;color:#0b3d2a;background:#fff;box-shadow:0 6px 16px rgba(0,0,0,.18);transition:transform .15s,box-shadow .15s}
.apd .actions button:hover{transform:translateY(-2px);box-shadow:0 10px 22px rgba(0,0,0,.24)}
.apd .actions button.ghost{color:#fff;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.3);box-shadow:none}
.apd .actions button:focus-visible{outline:3px solid #fde68a;outline-offset:2px}
.apd svg{display:block}
.apd .tiles{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:16px 0}
.apd .tile{position:relative;overflow:hidden;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px 16px 12px;box-shadow:0 1px 2px rgba(15,42,28,.04),0 8px 22px rgba(15,42,28,.05);transition:transform .18s,box-shadow .18s;animation:apd-in .5s cubic-bezier(.2,.8,.2,1) both}
.apd .tile:hover{transform:translateY(-3px);box-shadow:0 14px 30px rgba(15,42,28,.12)}
.apd .tile::before{content:"";position:absolute;left:0;top:0;bottom:0;width:4px;background:var(--c1)}
.apd .tile .row{display:flex;align-items:center;gap:10px}
.apd .ico{flex:0 0 auto;width:38px;height:38px;border-radius:11px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,var(--c1),var(--c2))}
.apd .tile .lab{font-size:13px;font-weight:600;color:var(--mut)}
.apd .tile .val{font-size:30px;line-height:1.1;font-weight:800;margin:10px 0 2px;font-variant-numeric:tabular-nums;letter-spacing:-.01em}
.apd .tile .val small{font-size:14px;font-weight:700;color:var(--mut);margin-left:4px}
.apd .delta{display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:700;padding:2px 8px;border-radius:99px}
.apd .delta.up{color:#166534;background:#dcfce7}.apd .delta.down{color:#991b1b;background:#fee2e2}.apd .delta.flat{color:#475569;background:#eef2ee}
.apd .tile .foot{display:flex;align-items:flex-end;justify-content:space-between;gap:8px;margin-top:6px;min-height:42px}
.apd .tile .vs{font-size:11.5px;color:var(--mut)}
.apd .spark{width:46%;max-width:150px;height:42px}
@keyframes apd-in{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
.apd .grid2{display:grid;grid-template-columns:minmax(0,1.7fr) minmax(0,1fr);gap:14px;margin:0 0 14px}
.apd .grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.apd .card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px 18px;box-shadow:0 1px 2px rgba(15,42,28,.04),0 8px 22px rgba(15,42,28,.05);animation:apd-in .55s cubic-bezier(.2,.8,.2,1) .1s both;min-width:0}
.apd .card-h{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 0 12px;flex-wrap:wrap}
.apd .seg{display:inline-flex;background:#eef4f0;border-radius:99px;padding:3px}
.apd .seg button{all:unset;cursor:pointer;padding:5px 12px;border-radius:99px;font-size:12.5px;font-weight:700;color:var(--mut)}
.apd .seg button[aria-pressed="true"]{background:#fff;color:var(--g2);box-shadow:0 1px 4px rgba(15,42,28,.15)}
.apd .seg button:focus-visible{outline:2px solid var(--g2)}
.apd .chart{position:relative;height:230px;flex:1 1 auto;min-height:230px;overflow:hidden}
.apd .card.chartcard{display:flex;flex-direction:column}
@media(min-width:1500px){.apd .tiles{grid-template-columns:repeat(6,minmax(0,1fr))}.apd .tile .val{font-size:27px}.apd .grid2{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}}
.apd .bar{transform-origin:bottom;animation:apd-grow .7s cubic-bezier(.2,.8,.2,1) both}
@keyframes apd-grow{from{transform:scaleY(0)}to{transform:scaleY(1)}}
.apd .tip{position:absolute;pointer-events:none;z-index:3;padding:6px 10px;border-radius:8px;font-size:12px;font-weight:600;color:#fff;background:#0f2a1c;white-space:nowrap;opacity:0;transform:translate(-50%,-110%);transition:opacity .12s}
.apd .att{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.apd .att button{all:unset;cursor:pointer;display:flex;align-items:center;gap:12px;width:100%;box-sizing:border-box;padding:10px 12px;border-radius:12px;border:1px solid var(--line);background:#fbfdfc;transition:background .15s,transform .15s}
.apd .att button:hover{background:#f1f8f4;transform:translateX(3px)}
.apd .att button:focus-visible{outline:2px solid var(--g2)}
.apd .att .dot{flex:0 0 auto;min-width:34px;height:34px;padding:0 8px;border-radius:10px;display:grid;place-items:center;font-weight:800;font-size:15px;color:#fff}
.apd .att .t{font-weight:700;font-size:14px;line-height:1.25}.apd .att .d{font-size:12px;color:var(--mut);margin-top:2px}
.apd .tone-bad .dot{background:linear-gradient(135deg,#ef4444,#b91c1c)}.apd .tone-warn .dot{background:linear-gradient(135deg,#f59e0b,#d97706)}.apd .tone-info .dot{background:linear-gradient(135deg,#14b8a6,#0e7490)}
.apd .clear{display:flex;flex-direction:column;align-items:center;gap:8px;padding:26px 8px;color:var(--mut);text-align:center;font-size:14px}
.apd .clear b{color:var(--ink)}
.apd .pipe{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
.apd .pipe button{all:unset;cursor:pointer;box-sizing:border-box;text-align:center;padding:12px 6px;border-radius:12px;background:linear-gradient(180deg,#f3faf6,#e9f5ee);border:1px solid var(--line);transition:transform .15s}
.apd .pipe button:hover{transform:translateY(-2px)}.apd .pipe button:focus-visible{outline:2px solid var(--g2)}
.apd .pipe b{display:block;font-size:24px;font-weight:800;font-variant-numeric:tabular-nums;color:var(--g2)}.apd .pipe span{font-size:12px;color:var(--mut);font-weight:600}
.apd .clients{display:grid;gap:12px}
.apd .cl .top{display:flex;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:600}
.apd .cl .top span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.apd .cl .tr{height:8px;border-radius:8px;background:#eef4f0;margin-top:6px;overflow:hidden}
.apd .cl .fl{height:100%;border-radius:8px;background:linear-gradient(90deg,var(--g1),var(--g3));transition:width .9s cubic-bezier(.2,.8,.2,1)}
.apd .feed{list-style:none;margin:0;padding:0;display:grid;gap:2px;max-height:330px;overflow:auto}
.apd .feed li{display:flex;gap:12px;align-items:center;padding:9px 4px;border-bottom:1px solid #f0f4f1}
.apd .feed li:last-child{border:0}
.apd .feed .fi{flex:0 0 auto;width:32px;height:32px;border-radius:10px;display:grid;place-items:center;color:#fff}
.apd .feed .ft{font-size:13.5px;font-weight:600;line-height:1.3}.apd .feed .fd{font-size:12px;color:var(--mut)}
.apd .feed time{margin-left:auto;font-size:12px;color:var(--mut);white-space:nowrap}
.apd .muted{color:var(--mut);font-size:13px}
.apd .skel{background:linear-gradient(90deg,#eef4f0 25%,#f8fbf9 50%,#eef4f0 75%);background-size:200% 100%;animation:apd-sk 1.3s infinite;border-radius:10px}
@keyframes apd-sk{to{background-position:-200% 0}}
.apd .err{margin:12px 0;padding:10px 14px;border-radius:12px;background:#fee2e2;color:#991b1b;font-size:14px}
@media(max-width:1000px){.apd .grid2{grid-template-columns:1fr}.apd .grid3{grid-template-columns:1fr 1fr}.apd .tiles{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:720px){.apd .hero{padding:20px 18px;border-radius:16px}.apd .hero h1{font-size:21px}.apd .actions{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.apd .actions button{box-sizing:border-box;justify-content:center;min-height:44px;padding:10px 8px;font-size:13px;text-align:center}.apd .actions button:first-child{grid-column:1/-1}.apd .actions button{font-size:12.5px}
  .apd .tiles{gap:10px}.apd .tile{padding:12px 12px 10px}.apd .tile .val{font-size:23px}.apd .tile .ico{width:32px;height:32px}.apd .spark{width:42%}
  .apd .grid3{grid-template-columns:1fr}.apd .chart{height:200px}.apd .pipe b{font-size:20px}.apd .att button{min-height:48px}}
@media(prefers-reduced-motion:reduce){.apd *,.apd *::before,.apd *::after{animation:none!important;transition:none!important}}
</style>
<div class="apd" id="apd">
  <section class="hero">
    <div class="hero-top">
      <div>
        <h1 id="apd-hello">Welcome<?= $who !== '' ? ', ' . htmlspecialchars($who, ENT_QUOTES) : '' ?></h1>
        <p class="sub" id="apd-date"></p>
      </div>
      <div class="live" id="apd-live" role="status" aria-live="polite"><i></i><span id="apd-live-t">Loading…</span><button type="button" id="apd-refresh" aria-label="Refresh now">Refresh</button></div>
    </div>
    <div class="actions">
      <button type="button" data-go="allpest_rof"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>New fumigation record</button>
      <button type="button" class="ghost" data-go="allpest_jobs">Pest control job</button>
      <button type="button" class="ghost" data-go="allpest_board">Request board</button>
      <button type="button" class="ghost" data-go="allpest_reports">Reports</button>
    </div>
  </section>
  <div id="apd-err"></div>
  <div class="tiles" id="apd-tiles"></div>
  <div class="grid2">
    <div class="card chartcard">
      <div class="card-h"><h2>Last six months</h2>
        <div class="seg" id="apd-seg" role="group" aria-label="Chart measure"><button type="button" data-m="containers" aria-pressed="true">Containers</button><button type="button" data-m="treatments" aria-pressed="false">Treatments</button><button type="button" data-m="revenue" aria-pressed="false">Revenue</button></div>
      </div>
      <div class="chart" id="apd-chart"><div class="skel" style="height:100%"></div></div>
    </div>
    <div class="card"><div class="card-h"><h2>Needs your attention</h2></div><div id="apd-att"><div class="skel" style="height:200px"></div></div></div>
  </div>
  <div class="grid3">
    <div class="card"><div class="card-h"><h2>Open requests</h2></div><div class="pipe" id="apd-pipe"></div><p class="muted" style="margin:12px 0 0">Requests that are not yet completed, by stage.</p></div>
    <div class="card"><div class="card-h"><h2>Top clients · 90 days</h2></div><div class="clients" id="apd-clients"></div></div>
    <div class="card"><div class="card-h"><h2>Recent activity</h2></div><ul class="feed" id="apd-feed"></ul></div>
  </div>
</div>
<script>
(function () {
  var root = document.getElementById('apd'); if (!root) { return; }
  var api = 'api/allpest/home.php', data = null, measure = 'containers', timer = null, last = 0, firstDraw = true;
  var $ = function (id) { return document.getElementById(id); };
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function nf(n, dp) { return Number(n).toLocaleString(undefined, {minimumFractionDigits: dp || 0, maximumFractionDigits: dp || 0}); }
  function money(n) { return 'FJD ' + nf(n, 0); }
  function go(mod, params) { window.NuDrillParams = params || null; if (window.NuApp && NuApp.loadModule) { NuApp.loadModule(mod); } }
  var ICON = {
    treatments: '<path d="M12 2v6M5 9l2 2M19 9l-2 2M4 16h16M7 20h10"/><circle cx="12" cy="13" r="3"/>',
    containers: '<path d="M3 7l9-4 9 4v10l-9 4-9-4z"/><path d="M3 7l9 4 9-4M12 11v10"/>',
    gas_kg: '<path d="M12 3c3 4 6 6.5 6 10a6 6 0 0 1-12 0c0-3.5 3-6 6-10z"/>',
    revenue: '<path d="M3 17l5-5 4 4 8-9"/><path d="M15 7h5v5"/>',
    certificates: '<path d="M7 3h8l4 4v14H7z"/><path d="M15 3v4h4M10 13h6M10 17h6"/>',
    jobs: '<path d="M14 6l4 4-9 9H5v-4z"/><path d="M13 7l4 4"/>',
    request: '<path d="M4 5h16v12H8l-4 4z"/>', treatment: '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>', certificate: '<path d="M7 3h8l4 4v14H7z"/>', invoice: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>'
  };
  function svg(name, size) { return '<svg width="' + (size || 20) + '" height="' + (size || 20) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + (ICON[name] || '') + '</svg>'; }
  var TILES = [
    ['treatments', 'Treatments', '#16a34a', '#0f766e', 0, ''], ['containers', 'Containers treated', '#0e7490', '#0369a1', 0, ''], ['gas_kg', 'Gas used', '#d97706', '#b45309', 1, 'kg'],
    ['revenue', 'Invoiced', '#7c3aed', '#5b21b6', 0, ''], ['certificates', 'Certificates issued', '#0d9488', '#0f766e', 0, ''], ['jobs', 'Pest control jobs done', '#e11d48', '#be123c', 0, '']
  ];
  function spark(vals, color, id) {
    var w = 120, h = 42, max = Math.max.apply(null, vals.concat([1])), n = vals.length, pts = vals.map(function (v, i) { return [4 + i * ((w - 8) / (n - 1)), h - 5 - (v / max) * (h - 12)]; });
    var line = pts.map(function (p, i) { return (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1); }).join(' ');
    var last = pts[n - 1];
    return '<svg class="spark" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="sg' + id + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' + color + '" stop-opacity=".35"/><stop offset="1" stop-color="' + color + '" stop-opacity="0"/></linearGradient></defs>' +
      '<path d="' + line + ' L' + w + ' ' + h + ' L0 ' + h + ' Z" fill="url(#sg' + id + ')"/><path d="' + line + '" fill="none" stroke="' + color + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/><circle cx="' + last[0].toFixed(1) + '" cy="' + last[1].toFixed(1) + '" r="3" fill="' + color + '" vector-effect="non-scaling-stroke"/></svg>';
  }
  function countUp(el, to, dp, prefix) {
    var fmt = function (v) { return (prefix || '') + nf(v, dp); };
    if (reduce || !firstDraw) { el.textContent = fmt(to); return; }
    var t0 = performance.now(), dur = 900;
    (function step(t) { var p = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - p, 3); el.textContent = fmt(to * e); if (p < 1) { requestAnimationFrame(step); } })(t0);
  }
  function drawTiles() {
    var h = '';
    TILES.forEach(function (t, i) {
      var k = data.kpis[t[0]], d = k.delta_pct, cls = d === null ? 'flat' : (d > 0 ? 'up' : (d < 0 ? 'down' : 'flat')), arrow = d === null ? '' : (d > 0 ? '▲ ' : (d < 0 ? '▼ ' : '')), txt = d === null ? 'no earlier data' : arrow + Math.abs(d) + '%';
      h += '<div class="tile" style="--c1:' + t[2] + ';--c2:' + t[3] + ';animation-delay:' + (i * 60) + 'ms"><div class="row"><span class="ico">' + svg(t[0]) + '</span><span class="lab">' + esc(t[1]) + '</span></div>' +
        '<div class="val"><span class="n" data-to="' + k.value + '" data-dp="' + t[4] + '" data-pre="' + (t[0] === 'revenue' ? 'FJD ' : '') + '">0</span>' + (t[5] ? '<small>' + t[5] + '</small>' : '') + '</div>' +
        '<div class="foot"><div><span class="delta ' + cls + '">' + txt + '</span><div class="vs">vs prev. ' + data.window_days + ' days</div></div>' + spark(k.spark, t[2], i) + '</div></div>';
    });
    $('apd-tiles').innerHTML = h;
    [].forEach.call($('apd-tiles').querySelectorAll('.n'), function (el) {
      countUp(el, parseFloat(el.getAttribute('data-to')), parseInt(el.getAttribute('data-dp'), 10), el.getAttribute('data-pre'));
    });
  }
  function drawChart() {
    var box0 = $('apd-chart'), rows = data.months, W = Math.max(280, box0.clientWidth || 640), H = Math.max(180, Math.min(box0.clientHeight || 230, 520)), padL = 44, padB = 28, padT = 14, vals = rows.map(function (r) { return r[measure]; }), max = Math.max.apply(null, vals.concat([measure === 'revenue' ? 100 : 4]));
    var step = Math.pow(10, Math.floor(Math.log10(max))) / 2, nice = Math.ceil(max / (step * 4)) * step * 4; max = nice;   // four equal gridline steps
    var bw = (W - padL - 10) / rows.length, g = '', fillId = 'bg' + measure;
    for (var i = 0; i <= 4; i++) { var y = padT + (H - padT - padB) * (1 - i / 4), v = max * i / 4; g += '<line x1="' + padL + '" x2="' + W + '" y1="' + y + '" y2="' + y + '" stroke="#e8efea" stroke-width="1"/><text x="' + (padL - 8) + '" y="' + (y + 4) + '" text-anchor="end" font-size="11" fill="#6b7f73">' + (measure === 'revenue' ? nf(v / 1000, v >= 1000 ? 0 : 1) + (v ? 'k' : '') : nf(v, 0)) + '</text>'; }
    var bars = rows.map(function (r, i) {
      var v = r[measure], bh = (H - padT - padB) * (v / max), x = padL + i * bw + bw * 0.2, w = bw * 0.6, y = H - padB - bh;
      return '<g class="hit" data-i="' + i + '"><rect x="' + (padL + i * bw) + '" y="' + padT + '" width="' + bw + '" height="' + (H - padT - padB) + '" fill="transparent"/>' +
        '<rect class="bar" style="animation-delay:' + (i * 70) + 'ms" x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + w.toFixed(1) + '" height="' + Math.max(bh, v > 0 ? 3 : 0).toFixed(1) + '" rx="6" fill="url(#' + fillId + ')"' + (i === rows.length - 1 ? '' : ' opacity=".82"') + '/>' +
        '<text x="' + (x + w / 2).toFixed(1) + '" y="' + (H - 9) + '" text-anchor="middle" font-size="11.5" fill="#5b6f63" font-weight="600">' + esc(r.label.split(' ')[0]) + '</text></g>';
    }).join('');
    $('apd-chart').innerHTML = '<svg viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '" role="img" aria-label="' + esc(measure) + ' per month, last six months"><defs><linearGradient id="' + fillId + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#22c55e"/><stop offset="1" stop-color="#0e7490"/></linearGradient></defs>' + g + bars + '</svg><div class="tip" id="apd-tip"></div>';
    var tip = $('apd-tip'), box = $('apd-chart');
    [].forEach.call(box.querySelectorAll('.hit'), function (el) {
      function show(e) { var r = rows[+el.getAttribute('data-i')], b = el.getBoundingClientRect(), p = box.getBoundingClientRect(); tip.textContent = r.label + ': ' + (measure === 'revenue' ? money(r[measure]) : nf(r[measure]) + ' ' + measure); tip.style.left = (b.left - p.left + b.width / 2) + 'px'; tip.style.top = (e.clientY - p.top) + 'px'; tip.style.opacity = 1; }
      el.addEventListener('mousemove', show); el.addEventListener('mouseleave', function () { tip.style.opacity = 0; }); el.addEventListener('click', show);
    });
  }
  function drawAttention() {
    var a = data.attention;
    if (!a.length) { $('apd-att').innerHTML = '<div class="clear"><svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12.5l3 3 5-6"/></svg><b>All clear</b><span>Nothing needs action right now.</span></div>'; return; }
    $('apd-att').innerHTML = '<ul class="att">' + a.map(function (x, i) { return '<li class="tone-' + esc(x.tone) + '"><button type="button" data-i="' + i + '"><span class="dot">' + esc(x.count) + '</span><span><div class="t">' + esc(x.title) + '</div><div class="d">' + esc(x.detail) + '</div></span></button></li>'; }).join('') + '</ul>';
    [].forEach.call($('apd-att').querySelectorAll('button'), function (b) { b.onclick = function () { var x = a[+b.getAttribute('data-i')], p = null; if (x.params) { p = {}; x.params.split('&').forEach(function (kv) { var s = kv.split('='); p[s[0]] = s[1]; }); } go(x.go, p); }; });
  }
  function drawPipe() {
    var L = {'new': 'New', confirmed: 'Confirmed', scheduled: 'Scheduled', in_progress: 'In progress'};
    $('apd-pipe').innerHTML = Object.keys(L).map(function (k) { return '<button type="button" data-go="allpest_board"><b>' + nf(data.pipeline[k] || 0) + '</b><span>' + L[k] + '</span></button>'; }).join('');
  }
  function drawClients() {
    var c = data.top_clients, max = Math.max.apply(null, c.map(function (x) { return x.revenue; }).concat([1]));
    $('apd-clients').innerHTML = c.length ? c.map(function (x) { return '<div class="cl"><div class="top"><span title="' + esc(x.name) + '">' + esc(x.name) + '</span><span>' + money(x.revenue) + '</span></div><div class="tr"><div class="fl" style="width:0" data-w="' + (x.revenue / max * 100).toFixed(1) + '%"></div></div></div>'; }).join('') : '<p class="muted">No invoices in the last 90 days yet.</p>';
    setTimeout(function () { [].forEach.call($('apd-clients').querySelectorAll('.fl'), function (e) { e.style.width = e.getAttribute('data-w'); }); }, 30);
  }
  function ago(s) {
    var t = new Date(s.replace(' ', 'T') + 'Z'), m = Math.round((Date.now() - t.getTime()) / 60000);
    if (isNaN(m)) { return ''; } if (m < 1) { return 'just now'; } if (m < 60) { return m + ' min ago'; } if (m < 1440) { return Math.round(m / 60) + ' h ago'; } if (m < 10080) { return Math.round(m / 1440) + ' d ago'; } return t.toLocaleDateString();
  }
  function drawFeed() {
    var col = {request: '#0e7490', treatment: '#16a34a', certificate: '#0d9488', invoice: '#7c3aed'};
    $('apd-feed').innerHTML = data.recent.length ? data.recent.map(function (r) { return '<li><span class="fi" style="background:' + (col[r.kind] || '#64748b') + '">' + svg(r.kind, 17) + '</span><div><div class="ft">' + esc(r.title) + '</div><div class="fd">' + esc(r.detail) + '</div></div><time>' + esc(ago(r.at)) + '</time></li>'; }).join('') : '<li class="muted">Activity will appear here as work is recorded.</li>';
  }
  function head() {
    var n = new Date(), h = n.getHours(), w = h < 12 ? 'Good morning' : (h < 17 ? 'Good afternoon' : 'Good evening'), name = <?= json_encode($who) ?>;
    $('apd-hello').textContent = w + (name ? ', ' + name : '');
    $('apd-date').textContent = n.toLocaleDateString(undefined, {weekday: 'long', day: 'numeric', month: 'long', year: 'numeric'}) + ' · last ' + (data ? data.window_days : 30) + ' days compared with the 30 before';
  }
  function stamp(bad) {
    var l = $('apd-live'); l.className = 'live' + (bad ? ' bad' : '');
    $('apd-live-t').textContent = bad ? 'Offline · showing last update' : 'Live · updated ' + new Date(last).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
  }
  var rz = null; window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { if (data && document.getElementById('apd')) { drawChart(); } }, 150); });
  function drawAll() { head(); drawTiles(); drawChart(); drawAttention(); drawPipe(); drawClients(); drawFeed(); firstDraw = false; }
  function load() {
    return fetch(api, {credentials: 'same-origin', cache: 'no-store'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Could not load the dashboard'); } return j; }); }).then(function (d) {
      data = d; last = Date.now(); $('apd-err').innerHTML = ''; drawAll(); stamp(false);
    }).catch(function (e) { if (!data) { $('apd-err').innerHTML = '<div class="err" role="alert">' + esc(e.message) + '</div>'; } stamp(true); });
  }
  root.addEventListener('click', function (e) { var b = e.target.closest('[data-go]'); if (b) { go(b.getAttribute('data-go')); } });
  $('apd-refresh').onclick = function () { load(); };
  $('apd-seg').addEventListener('click', function (e) { var b = e.target.closest('button[data-m]'); if (!b || !data) { return; } measure = b.getAttribute('data-m'); [].forEach.call($('apd-seg').children, function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); }); drawChart(); });
  function tick() { if (!document.getElementById('apd')) { clearInterval(timer); return; } if (!document.hidden) { load(); } }
  head(); load(); timer = setInterval(tick, 60000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden && document.getElementById('apd') && Date.now() - last > 30000) { load(); } });
})();
</script>
