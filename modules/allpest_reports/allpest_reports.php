<?php
declare(strict_types=1);
/** Reports hub (sidebar: All Pest > Reports): every All Pest report as a tab, with a period, field filters, and PDF and Excel downloads. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.pages')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<style>
.ap-scope .rh-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .rh-msg:empty{visibility:hidden}
.ap-scope .rh-tabs{display:flex;gap:4px;overflow-x:auto;border-bottom:2px solid #e2e8f0;margin:0 0 14px;padding:0 0 0}
.ap-scope .rh-tabs button{flex:0 0 auto;padding:9px 14px;border:0;border-bottom:3px solid transparent;margin-bottom:-2px;background:none;font:inherit;font-size:14px;font-weight:600;color:#475569;cursor:pointer;white-space:nowrap}
.ap-scope .rh-tabs button[aria-selected="true"]{color:#14532d;border-bottom-color:#1f6f43}
.ap-scope .rh-tabs button:focus-visible{outline:2px solid #1f6f43;outline-offset:-2px;border-radius:6px}
.ap-scope .rh-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ap-scope .rh-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .rh-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .rh-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:0 0 12px}
.ap-scope .rh-bar .ap-field{margin:0;min-width:140px}
.ap-scope .rh-bar input{box-sizing:border-box;width:100%}
.ap-scope .rh-out{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}
.ap-scope .rh-sum{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 12px}
.ap-scope .rh-tile{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:10px 14px;min-width:120px}
.ap-scope .rh-tile b{display:block;font-size:20px;line-height:1.2}.ap-scope .rh-tile span{font-size:12px;color:#475569}
.ap-scope .rh-wrap{overflow:auto;max-height:62vh;border:1px solid #e2e8f0;border-radius:10px}
.ap-scope .rh-wrap table{margin:0;border-collapse:separate;border-spacing:0;width:100%}
.ap-scope .rh-wrap th{position:sticky;top:0;background:#f1f7f3;z-index:1;white-space:nowrap}
.ap-scope .rh-wrap td{max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ap-scope .rh-num{text-align:right;font-variant-numeric:tabular-nums}
.ap-scope .rh-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700;background:#eef2ee;color:#475569}
.ap-scope .rh-pill.ok{background:#e3f5e8;color:#14532d}.ap-scope .rh-pill.bad{background:#fde2e2;color:#7f1d1d}.ap-scope .rh-pill.warn{background:#fff4d6;color:#7a4b00}
.ap-scope .rh-foot{margin:8px 0 0;font-size:13px;color:#64748b}
.ap-scope .rh-fields{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
.ap-scope .rh-ftoggle,.ap-scope .rh-cards{display:none}
.ap-scope .rh-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;margin:0 0 10px}
.ap-scope .rh-card-top{display:flex;justify-content:space-between;gap:10px;align-items:flex-start;margin:0 0 8px}
.ap-scope .rh-card-top strong{font-size:16px;overflow-wrap:anywhere}
.ap-scope .rh-card dl{display:grid;grid-template-columns:1fr 1fr;gap:8px 12px;margin:0}
.ap-scope .rh-card dt{font-size:12px;color:#64748b;margin:0}
.ap-scope .rh-card dd{margin:0;font-size:14px;overflow-wrap:anywhere}
@media(max-width:720px){
  .ap-scope h1{font-size:22px}
  .ap-scope .rh-tabs{margin:0 -4px 12px;scroll-snap-type:x proximity}
  .ap-scope .rh-tabs button{min-height:44px;padding:10px 14px;scroll-snap-align:start}
  .ap-scope .rh-chips{flex-wrap:nowrap;overflow-x:auto;padding-bottom:4px;margin:0 -4px 10px}
  .ap-scope .rh-chips button{flex:0 0 auto;min-height:44px;padding:8px 14px}
  .ap-scope .rh-bar{flex-direction:column;align-items:stretch;gap:8px}
  .ap-scope .rh-ftoggle{display:flex;align-items:center;justify-content:space-between;min-height:44px;width:100%;padding:0 14px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;font:inherit;font-size:15px;font-weight:600;cursor:pointer}
  .ap-scope .rh-fields{display:none}
  .ap-scope .rh-bar.open .rh-fields{display:grid;grid-template-columns:1fr 1fr;gap:10px}
  .ap-scope .rh-fields .ap-field{min-width:0}
  .ap-scope .rh-fields input{min-height:44px;font-size:16px}
  .ap-scope #rh-go{display:none}
  .ap-scope .rh-out{margin-left:0;display:grid;grid-template-columns:1fr 1fr;gap:8px}
  .ap-scope .rh-out .ap-btn{min-height:44px;width:100%}
  .ap-scope .rh-sum{flex-wrap:nowrap;overflow-x:auto;margin:0 -4px 10px;padding-bottom:4px}
  .ap-scope .rh-tile{flex:0 0 auto;min-width:104px}
  .ap-scope .rh-wrap{display:none}
  .ap-scope .rh-cards{display:block}
}
</style>
<div class="ap-scope">
  <h1>Reports</h1>
  <p id="msg" class="ap-muted rh-msg" role="status" aria-live="polite"></p>
  <div class="rh-tabs" id="rh-tabs" role="tablist" aria-label="Reports"></div>
  <div class="rh-chips" id="rh-chips" role="group" aria-label="Period" hidden>
    <button type="button" data-range="all">All time</button><button type="button" data-range="month">This month</button><button type="button" data-range="last-month">Last month</button><button type="button" data-range="30">Last 30 days</button>
    <button type="button" data-range="quarter">This quarter</button><button type="button" data-range="year">This year</button><button type="button" data-range="custom">Custom</button>
  </div>
  <div class="rh-bar" id="rh-filters"></div>
  <div class="rh-sum" id="rh-sum"></div>
  <div id="rh-table" role="tabpanel">Loading…</div>
</div>
<script>
(function () {
  var api = 'api/allpest/report_hub.php', msg = document.getElementById('msg'), tabsEl = document.getElementById('rh-tabs'), chips = document.getElementById('rh-chips'), bar = document.getElementById('rh-filters'),
    sum = document.getElementById('rh-sum'), box = document.getElementById('rh-table'), tabs = [], cur = null, state = {}, seq = 0, timer = null;
  function say(m, bad) { msg.textContent = m; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function range(k) {
    var n = new Date(), y = n.getFullYear(), m = n.getMonth();
    if (k === 'all') { return ['', '']; }
    if (k === 'month') { return [iso(new Date(y, m, 1)), iso(n)]; }
    if (k === 'last-month') { return [iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))]; }
    if (k === '30') { return [iso(new Date(y, m, n.getDate() - 29)), iso(n)]; }
    if (k === 'quarter') { return [iso(new Date(y, m - (m % 3), 1)), iso(n)]; }
    if (k === 'year') { return [iso(new Date(y, 0, 1)), iso(n)]; }
    return null;
  }
  function st() { return state[cur.code]; }
  function query(extra) {
    var s = st(), p = ['report=' + encodeURIComponent(cur.code)];
    Object.keys(s.vals).forEach(function (k) { if (s.vals[k]) { p.push(encodeURIComponent(k) + '=' + encodeURIComponent(s.vals[k])); } });
    return api + '?' + p.join('&') + (extra || '');
  }
  function fmt(c, v) {
    if (v == null || v === '') { return ''; }
    if (c.type === 'bool') { return String(v) === '1' ? 'Yes' : 'No'; }
    if (c.type === 'money') { return Number(v).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
    if (c.type === 'num') { return String(Math.round(Number(v) * 100) / 100); }
    if (c.type === 'int') { return String(parseInt(v, 10)); }
    if (c.type === 'date') { var d = new Date(String(v).slice(0, 10) + 'T00:00:00'); return isNaN(d) ? String(v) : d.toLocaleDateString(undefined, {day: 'numeric', month: 'short', year: 'numeric'}); }
    return String(v);
  }
  function pill(v) {
    var s = String(v || ''), k = s.toLowerCase(), c = /^(pass|posted|active|receive|verified|ok)$/.test(k) ? 'ok' : /^(fail|failed|inactive|expired)$/.test(k) ? 'bad' : /^(draft|pending|consume|adjust)$/.test(k) ? 'warn' : '';
    return s ? '<span class="rh-pill ' + c + '">' + esc(s) + '</span>' : '';
  }
  function drawTabs() {
    tabsEl.innerHTML = tabs.map(function (t) { return '<button type="button" role="tab" id="tab-' + t.code + '" data-code="' + t.code + '" aria-selected="' + (cur && cur.code === t.code) + '" tabindex="' + (cur && cur.code === t.code ? 0 : -1) + '">' + esc(t.tab) + '</button>'; }).join('');
  }
  function drawFilters() {
    var s = st(), has = cur.has_period;
    chips.hidden = !has;
    [].forEach.call(chips.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', String(b.dataset.range === s.range)); });
    var h = '';
    cur.filters.forEach(function (f) {
      var key = f.param, label = esc(f.label);
      h += '<label class="ap-field"><span>' + label + '</span><input data-p="' + esc(key) + '" ' + (f.type === 'date' ? 'type="date"' : 'type="search" placeholder="' + label + '"') + ' value="' + esc(s.vals[key] || '') + '"></label>';
    });
    var on = Object.keys(s.vals).filter(function (k) { return s.vals[k]; }).length;
    bar.innerHTML = '<button type="button" class="rh-ftoggle" id="rh-ftoggle" aria-expanded="' + bar.classList.contains('open') + '" aria-controls="rh-fields"><span>Filters' + (on ? ' (' + on + ')' : '') + '</span><span aria-hidden="true">' + (bar.classList.contains('open') ? '&#9650;' : '&#9660;') + '</span></button>' +
      '<div class="rh-fields" id="rh-fields">' + h + '<button class="ap-btn" id="rh-go" type="button">Show</button></div>' +
      '<div class="rh-out"><button class="ap-btn alt" id="rh-pdf" type="button">Download PDF</button><button class="ap-btn alt" id="rh-xl" type="button">Download Excel</button></div>';
  }
  function load() {
    var my = ++seq; say(''); box.innerHTML = 'Loading…';
    fetch(query(), {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Could not load'); } return j; }); }).then(function (d) {
      if (my !== seq) { return; }
      var cols = d.columns, rows = d.rows;
      sum.innerHTML = '<div class="rh-tile"><b>' + d.total + '</b><span>Records</span></div>' + cols.filter(function (c) { return c.total && d.totals[c.field] != null; }).slice(0, 4).map(function (c) { return '<div class="rh-tile"><b>' + esc(fmt(c, d.totals[c.field])) + '</b><span>' + esc(c.label) + ' total</span></div>'; }).join('');
      if (!rows.length) { box.innerHTML = '<p class="ap-muted">Nothing matches these filters.</p>'; return; }
      var badge = cols.filter(function (c) { return c.type === 'badge'; })[0];
      var cards = '<div class="rh-cards">' + rows.map(function (r) {
        var rest = cols.slice(1).filter(function (c) { return c !== badge && fmt(c, r[c.field]) !== ''; });
        return '<div class="rh-card"><div class="rh-card-top"><strong>' + esc(fmt(cols[0], r[cols[0].field]) || '-') + '</strong>' + (badge ? pill(r[badge.field]) : '') + '</div><dl>' +
          rest.map(function (c) { return '<div><dt>' + esc(c.label) + '</dt><dd>' + esc(fmt(c, r[c.field])) + '</dd></div>'; }).join('') + '</dl></div>';
      }).join('') + '</div>';
      box.innerHTML = '<div class="rh-wrap"><table class="ap-table"><tr>' + cols.map(function (c) { return '<th' + (/^(num|int|money)$/.test(c.type) ? ' class="rh-num"' : '') + '>' + esc(c.label) + '</th>'; }).join('') + '</tr>' +
        rows.map(function (r) { return '<tr>' + cols.map(function (c) { var v = r[c.field]; return c.type === 'badge' ? '<td>' + pill(v) + '</td>' : '<td' + (/^(num|int|money)$/.test(c.type) ? ' class="rh-num"' : '') + ' title="' + esc(fmt(c, v)) + '">' + esc(fmt(c, v)) + '</td>'; }).join('') + '</tr>'; }).join('') + '</table></div>' + cards +
        (d.total > d.shown ? '<p class="rh-foot">Showing the first ' + d.shown + ' of ' + d.total + '. The PDF and Excel downloads have every row.</p>' : '');
    }).catch(function (e) { if (my === seq) { box.innerHTML = ''; say(e.message || 'Could not load the report.', true); } });
  }
  function pick(code) {
    cur = tabs.filter(function (t) { return t.code === code; })[0];
    if (!state[code]) { var r = range('month'); state[code] = {range: cur.has_period ? 'all' : '', vals: {}}; }
    drawTabs(); drawFilters(); load();
  }
  function save(url, what, magic) {
    say('Preparing your ' + what + '...');
    fetch(url, {credentials: 'same-origin'}).then(function (r) {
      if (!r.ok) { return r.json().catch(function () { return {}; }).then(function (j) { throw new Error(j.error || 'Could not prepare the ' + what + '.'); }); }
      var cd = r.headers.get('Content-Disposition') || '', m = /filename="([^"]+)"/.exec(cd);
      return r.blob().then(function (blob) {
        return blob.slice(0, 4).text().then(function (h) {
          if (h.indexOf(magic) !== 0) { throw new Error('The server did not send a valid ' + what + '. Please try again, or tell support.'); }
          var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = m ? m[1] : 'report'; document.body.appendChild(a); a.click(); a.remove();
          setTimeout(function () { URL.revokeObjectURL(a.href); }, 4000); say('Your ' + what + ' is ready.');
        });
      });
    }).catch(function (e) { say(e.message || 'Could not download.', true); });
  }
  function ready() { var s = st(); if (s.vals.from && s.vals.to && s.vals.from > s.vals.to) { say('The From date must not be after the To date.', true); return false; } return true; }
  tabsEl.addEventListener('click', function (ev) { var b = ev.target.closest('[data-code]'); if (b) { pick(b.dataset.code); } });
  tabsEl.addEventListener('keydown', function (ev) {
    if (ev.key !== 'ArrowRight' && ev.key !== 'ArrowLeft') { return; }
    var i = tabs.indexOf(cur), n = tabs[(i + (ev.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length]; pick(n.code); document.getElementById('tab-' + n.code).focus();
  });
  chips.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-range]'); if (!b) { return; }
    var s = st(), r = range(b.dataset.range); s.range = b.dataset.range;
    if (r) { s.vals.from = r[0]; s.vals.to = r[1]; drawFilters(); load(); } else { drawFilters(); var f = bar.querySelector('[data-p=from]'); if (f) { f.focus(); } }
  });
  bar.addEventListener('input', function (ev) {
    var i = ev.target.closest('[data-p]'); if (!i) { return; }
    var s = st(); s.vals[i.dataset.p] = i.value.trim();
    if (i.type === 'date') { s.range = 'custom'; [].forEach.call(chips.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', String(b.dataset.range === 'custom')); }); return; }
    clearTimeout(timer); timer = setTimeout(function () { if (ready()) { load(); } }, 400);
  });
  bar.addEventListener('change', function (ev) { var i = ev.target.closest('[data-p]'); if (i && i.type === 'date' && ready()) { load(); } });
  bar.addEventListener('click', function (ev) {
    var b = ev.target.closest('button'); if (!b) { return; }
    if (b.id === 'rh-ftoggle') { bar.classList.toggle('open'); drawFilters(); return; }
    if (!ready()) { return; }
    if (b.id === 'rh-go') { load(); }
    if (b.id === 'rh-pdf' || b.id === 'rh-xl') { save(query(b.id === 'rh-pdf' ? '&pdf=1' : '&xlsx=1'), b.id === 'rh-pdf' ? 'PDF' : 'Excel file', b.id === 'rh-pdf' ? '%PDF' : 'PK'); }
  });
  fetch(api + '?tabs=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (t) { if (!Array.isArray(t) || !t.length) { throw new Error('none'); } tabs = t; pick(t[0].code); }).catch(function () { box.innerHTML = ''; say('Could not load the reports.', true); });
})();
</script>
