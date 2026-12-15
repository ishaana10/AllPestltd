<?php
declare(strict_types=1);
/** Operations report (sidebar: All Pest > Operations Report): headline figures, monthly trend and breakdowns for any period, as a PDF or an Excel file. */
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
.ap-scope .rp-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .rp-msg:empty{visibility:hidden}
.ap-scope .rp-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;justify-content:space-between;margin:0 0 12px}
.ap-scope .rp-chips,.ap-scope .rp-dates,.ap-scope .rp-out{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}
.ap-scope .rp-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .rp-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .rp-tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 14px}
.ap-scope .rp-tile{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
.ap-scope .rp-tile b{display:block;font-size:24px;line-height:1.2}.ap-scope .rp-tile span{font-size:13px;color:#475569}
.ap-scope .rp-trend{display:grid;grid-template-columns:70px 1fr 90px;gap:6px 10px;align-items:center;font-size:14px}
.ap-scope .rp-track{background:#eef2ee;border-radius:6px;height:16px;overflow:hidden}.ap-scope .rp-fill{background:#1f6f43;height:100%;border-radius:6px;min-width:0}
.ap-scope .rp-num{text-align:right;font-variant-numeric:tabular-nums}
.ap-scope .rp-cols{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
@media(max-width:900px){.ap-scope .rp-cols{grid-template-columns:1fr}}
@media(max-width:720px){.ap-scope .rp-tiles{grid-template-columns:1fr 1fr}.ap-scope .rp-tile b{font-size:20px}.ap-scope input{font-size:16px;min-height:44px}
  .ap-scope .rp-bar{flex-direction:column;align-items:stretch}.ap-scope .rp-bar>div{width:100%;min-width:0}.ap-scope .rp-bar .ap-field{min-width:0;margin:0}.ap-scope .rp-bar input{box-sizing:border-box;width:100%;min-width:0}
  .ap-scope .rp-chips{flex-wrap:nowrap;overflow-x:auto;padding-bottom:4px}.ap-scope .rp-chips button{flex:0 0 auto;min-height:44px}
  .ap-scope .rp-dates{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr)}.ap-scope .rp-dates #rp-go{grid-column:1/-1;min-height:44px}
  .ap-scope .rp-out{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr)}.ap-scope .rp-out .ap-btn{min-height:44px;width:100%}
  .ap-scope .rp-trend{grid-template-columns:62px 1fr 70px;font-size:13px}}
</style>
<div class="ap-scope">
  <h1>Operations report</h1>
  <p id="msg" class="ap-muted rp-msg" role="status" aria-live="polite"></p>
  <div class="rp-bar">
    <div>
      <div class="rp-chips" id="rp-chips" role="group" aria-label="Period">
        <button type="button" data-range="month">This month</button><button type="button" data-range="last-month">Last month</button><button type="button" data-range="30">Last 30 days</button>
        <button type="button" data-range="quarter">This quarter</button><button type="button" data-range="year">This year</button><button type="button" data-range="custom">Custom</button>
      </div>
    </div>
    <div class="rp-dates">
      <label class="ap-field"><span>From</span><input id="rp-from" type="date"></label>
      <label class="ap-field"><span>To</span><input id="rp-to" type="date"></label>
      <button class="ap-btn" id="rp-go" type="button">Show</button>
    </div>
    <div class="rp-out"><button class="ap-btn alt" id="rp-pdf" type="button">Download PDF</button><button class="ap-btn alt" id="rp-xl" type="button">Download Excel</button></div>
  </div>
  <div class="rp-tiles" id="rp-tiles"></div>
  <div class="ap-card"><h2>Gas used by month (kg)</h2><div id="rp-trend">Loading…</div></div>
  <div class="rp-cols">
    <div class="ap-card"><h2>By client</h2><div id="rp-clients"></div></div>
    <div class="ap-card"><h2>By technician</h2><div id="rp-techs"></div></div>
    <div class="ap-card"><h2>By schedule</h2><div id="rp-scheds"></div></div>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/ops_report.php', f = document.getElementById('rp-from'), t = document.getElementById('rp-to'), msg = document.getElementById('msg'), chips = document.getElementById('rp-chips');
  function say(m, bad) { msg.textContent = m; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function range(k) {
    var n = new Date(), y = n.getFullYear(), m = n.getMonth();
    if (k === 'month') { return [new Date(y, m, 1), n]; }
    if (k === 'last-month') { return [new Date(y, m - 1, 1), new Date(y, m, 0)]; }
    if (k === '30') { return [new Date(y, m, n.getDate() - 29), n]; }
    if (k === 'quarter') { return [new Date(y, m - (m % 3), 1), n]; }
    if (k === 'year') { return [new Date(y, 0, 1), n]; }
    return null;
  }
  function mark(k) { [].forEach.call(chips.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', String(b.dataset.range === k)); }); }
  function q() { return 'from=' + encodeURIComponent(f.value) + '&to=' + encodeURIComponent(t.value); }
  function table(rows, key) {
    if (!rows.length) { return '<p class="ap-muted">Nothing in this period.</p>'; }
    return '<table class="ap-table"><tr><th></th><th class="rp-num">Jobs</th><th class="rp-num">kg</th></tr>' + rows.slice(0, 10).map(function (r) { return '<tr><td>' + esc(r[key]) + '</td><td class="rp-num">' + r.treatments + '</td><td class="rp-num">' + r.gas_kg.toFixed(1) + '</td></tr>'; }).join('') + '</table>' + (rows.length > 10 ? '<p class="ap-muted">and ' + (rows.length - 10) + ' more in the Excel file</p>' : '');
  }
  function show() {
    if (!f.value || !t.value || f.value > t.value) { say('Choose a valid date range.', true); return; }
    say('');
    fetch(api + '?' + q(), {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Could not load'); } return j; }); }).then(function (d) {
      var k = d.kpis;
      document.getElementById('rp-tiles').innerHTML = [[k.treatments, 'Treatments'], [k.containers, 'Containers treated'], [k.gas_kg.toFixed(1), 'Gas used (kg)'], [k.certificates, 'Certificates issued'], [k.requests, 'Requests received'], [k.invoices, 'Invoices (not draft)'], [k.invoiced.toFixed(2), 'Invoiced total']]
        .map(function (x) { return '<div class="rp-tile"><b>' + esc(x[0]) + '</b><span>' + x[1] + '</span></div>'; }).join('');
      var max = Math.max.apply(null, d.months.map(function (m) { return m.gas_kg; }).concat([0.1]));
      document.getElementById('rp-trend').innerHTML = '<div class="rp-trend">' + d.months.map(function (m) { return '<span>' + esc(m.label) + '</span><div class="rp-track"><div class="rp-fill" style="width:' + Math.round(100 * m.gas_kg / max) + '%"></div></div><span class="rp-num">' + m.gas_kg.toFixed(1) + ' kg</span>'; }).join('') + '</div>' + (k.treatments ? '' : '<p class="ap-muted">No gas was applied in this period.</p>');
      document.getElementById('rp-clients').innerHTML = table(d.clients, 'name'); document.getElementById('rp-techs').innerHTML = table(d.technicians, 'name'); document.getElementById('rp-scheds').innerHTML = table(d.schedules, 'name');
    }).catch(function (e) { say(e.message || 'Could not load the report.', true); });
  }
  chips.addEventListener('click', function (ev) {
    var b = ev.target.closest('button'); if (!b) { return; }
    mark(b.dataset.range);
    var r = range(b.dataset.range); if (r) { f.value = iso(r[0]); t.value = iso(r[1]); show(); } else { f.focus(); }
  });
  [f, t].forEach(function (e) { e.addEventListener('change', function () { mark('custom'); }); });
  document.getElementById('rp-go').addEventListener('click', show);
  function out(kind) {
    if (!f.value || !t.value || f.value > t.value) { say('Choose a valid date range.', true); return; }
    var what = kind === 'pdf' ? 'PDF' : 'Excel file', magic = kind === 'pdf' ? '%PDF' : 'PK';
    say('Preparing your ' + what + '...');
    fetch(api + '?' + q() + '&' + kind + '=1', {credentials: 'same-origin'}).then(function (r) {
      if (!r.ok) { return r.json().catch(function () { return {}; }).then(function (j) { throw new Error(j.error || 'Could not prepare the ' + what + '.'); }); }
      var m = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
      return r.blob().then(function (blob) { return blob.slice(0, 4).text().then(function (h) {
        if (h.indexOf(magic) !== 0) { throw new Error('The server did not send a valid ' + what + '. Please try again, or tell support.'); }
        var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = m ? m[1] : 'report'; document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 4000); say('Your ' + what + ' is ready.');
      }); });
    }).catch(function (e) { say(e.message || 'Could not download.', true); });
  }
  document.getElementById('rp-pdf').addEventListener('click', function () { out('pdf'); });
  document.getElementById('rp-xl').addEventListener('click', function () { out('xlsx'); });
  var r0 = range('month'); f.value = iso(r0[0]); t.value = iso(r0[1]); mark('month'); show();
})();
</script>
