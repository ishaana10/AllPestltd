<?php
declare(strict_types=1);
/** Fumigation records: the list behind each dashboard number (failed, passed, open ROFs, certificate emails pending). Opened from a dashboard tile or the sidebar. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.records')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<div class="ap-scope">
  <h1>Fumigation records</h1>
  <p id="rtabs" role="tablist" style="display:flex;flex-wrap:wrap;gap:8px"></p>
  <div class="ap-grid">
    <label class="ap-field"><span>Search</span><input id="rq" type="search" placeholder="Client, request, ROF or container no."></label>
    <label class="ap-field"><span>From</span><input id="rf" type="date"></label>
    <label class="ap-field"><span>To</span><input id="rt" type="date"></label>
  </div>
  <p id="rinfo" class="ap-muted"></p>
  <div class="ap-card" id="rl">Loading…</div>
</div>
<script>
(function () {
  var TABS = [['failed', 'Failed'], ['open', 'Open ROFs'], ['cert_email', 'Certificate emails pending'], ['passed', 'Passed'], ['all', 'All']];
  var TITLE = {failed: 'Failed containers', open: 'ROFs still open', cert_email: 'Certificates waiting to be emailed', passed: 'Passed containers', all: 'All treated containers'};
  var want = (window.NuDrillParams && window.NuDrillParams.view) || 'failed'; window.NuDrillParams = null;
  var view = TABS.some(function (t) { return t[0] === want; }) ? want : 'failed', counts = {}, tm = null;
  var DATED = {failed: 1, passed: 1, all: 1};   // open ROFs and pending certificate emails are not date-bound
  var tabs = document.getElementById('rtabs'), q = document.getElementById('rq'), df = document.getElementById('rf'), dt = document.getElementById('rt'), rl = document.getElementById('rl'), info = document.getElementById('rinfo');
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function pill(text, kind) {
    var col = {red: ['#fde8e8', '#7a1b1b'], amber: ['#fff4d6', '#7a5200'], green: ['#e3f5e8', '#14532d'], grey: ['#eef2ee', '#475569']}[kind];
    return '<span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:' + col[0] + ';color:' + col[1] + '">' + esc(text) + '</span>';
  }
  function kind(r) { return r.status === 'failed' ? 'red' : (r.status === 'passed' ? 'green' : 'amber'); }
  function syncDates() { [df, dt].forEach(function (e) { e.disabled = !DATED[view]; }); }
  function drawTabs() {
    syncDates();
    tabs.innerHTML = TABS.map(function (t) {
      var on = t[0] === view, n = counts[t[0]];
      return '<button type="button" role="tab" aria-selected="' + on + '" data-v="' + t[0] + '" style="padding:8px 14px;border-radius:999px;border:1px solid ' + (on ? '#0f172a' : '#cbd5e1') + ';background:' + (on ? '#0f172a' : '#fff') + ';color:' + (on ? '#fff' : '#334155') + ';font-weight:600;cursor:pointer">' + t[1] + (n == null ? '' : ' <span style="opacity:.75">' + n + '</span>') + '</button>';
    }).join('');
    [].forEach.call(tabs.querySelectorAll('[data-v]'), function (b) { b.onclick = function () { view = b.getAttribute('data-v'); drawTabs(); load(); }; });
  }
  function draw(rows) {
    info.textContent = TITLE[view] + ': ' + rows.length + (rows.length >= 500 ? '+' : '') + ' record' + (rows.length === 1 ? '' : 's') + (view === 'failed' || view === 'passed' || view === 'all' ? ' (dates filter on the day the ROF closed)' : '');
    if (!rows.length) { rl.textContent = view === 'failed' ? 'No failed containers match. Good news.' : 'No records match these filters.'; return; }
    var sm = 'padding:6px 10px;font-size:13px;min-height:0;white-space:nowrap';
    rl.innerHTML = '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Date</th><th>ROF</th><th>Request / Client</th><th>' + (view === 'open' ? 'Containers' : 'Container') + '</th><th>Status</th><th>' + (view === 'cert_email' ? 'Certificate' : 'TLV ppm') + '</th><th>Technician</th><th></th></tr>' + rows.map(function (r, i) {
      return '<tr><td>' + esc(r.date) + '</td><td><strong>' + esc(r.rof_no) + '</strong><br><span class="ap-muted">' + esc(r.rof_type) + '</span></td><td>' + esc(r.reference) + '<br>' + esc(r.customer) + '</td><td>' + esc(r.containers) + '</td><td>' + pill(r.status, kind(r)) + '</td><td>' + esc(view === 'cert_email' ? r.certificate_no : (r.tlv_ppm == null ? '' : r.tlv_ppm)) + '</td><td>' + esc(r.technician) + '</td>' +
        '<td><button type="button" class="ap-btn alt" style="' + sm + '" data-i="' + i + '">Open ROF</button></td></tr>';
    }).join('') + '</table></div>';
    [].forEach.call(rl.querySelectorAll('[data-i]'), function (b) { b.onclick = function () { window.open('api/allpest/rof.php?id=' + encodeURIComponent(rows[+b.getAttribute('data-i')].treatment_id) + '&pdf=1&view=1', '_blank', 'noopener'); }; });
  }
  function load() {
    var u = 'api/allpest/records.php?view=' + encodeURIComponent(view) + '&q=' + encodeURIComponent(q.value) + '&from=' + encodeURIComponent(DATED[view] ? df.value : '') + '&to=' + encodeURIComponent(DATED[view] ? dt.value : '');
    rl.textContent = 'Loading…';
    fetch(u, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !Array.isArray(d.rows)) { rl.textContent = (d && d.error) || 'Could not load records.'; return; }
      counts = d.counts || counts; drawTabs(); draw(d.rows);
    }).catch(function () { rl.textContent = 'Could not load records.'; });
  }
  [df, dt].forEach(function (e) { e.addEventListener('change', load); });
  q.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(load, 300); });
  // the dashboard tiles count the last 90 days, so open on the same window and the list matches the number clicked
  df.value = new Date(Date.now() - 90 * 864e5).toISOString().slice(0, 10);
  drawTabs(); load();
})();
</script>
