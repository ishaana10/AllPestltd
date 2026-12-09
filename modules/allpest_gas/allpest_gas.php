<?php
declare(strict_types=1);
/** Gas usage report (sidebar: All Pest > Gas Usage Report): one row per container for the period, downloadable as Excel in the environment's layout. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.pages')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<div class="ap-scope">
  <h1>Gas usage report</h1>
  <div class="ap-grid">
    <label class="ap-field"><span>From</span><input id="gf" type="date" value="<?php echo date('Y-m-01'); ?>"></label>
    <label class="ap-field"><span>To</span><input id="gt" type="date" value="<?php echo date('Y-m-d'); ?>"></label>
  </div>
  <p><button class="ap-btn" id="gshow" type="button">Show</button> <button class="ap-btn alt" id="gxl" type="button">Download Excel</button></p>
  <div class="ap-card" id="gl">Loading…</div>
</div>
<script>
(function () {
  var f = document.getElementById('gf'), t = document.getElementById('gt'), box = document.getElementById('gl');
  var H = ['DATE', 'STOCK IN / CLIENT NAME', 'CONTAINER NUMBER', 'DOSAGE', 'IMPORT', 'EXPORT', 'SIZE', 'QTY', 'GAS USAGE', 'TOTAL', 'LOCATION', 'FUMIGATOR', 'BAF OFFICER'];
  var K = ['date', 'client', 'container_no', 'dosage', 'import', 'export', 'size', 'qty', 'gas_usage', 'total', 'location', 'fumigator', 'officer'];
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function q() { return 'from=' + encodeURIComponent(f.value) + '&to=' + encodeURIComponent(t.value); }
  function show() {
    fetch('api/allpest/gas_report.php?' + q(), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      if (!Array.isArray(rows)) { box.textContent = (rows && rows.error) || 'Could not load the report.'; return; }
      if (!rows.length) { box.textContent = 'No gas applied in this period.'; return; }
      var tot = 0; rows.forEach(function (r) { tot += +r.total || 0; });
      box.innerHTML = '<div style="overflow-x:auto"><table class="ap-table"><tr>' + H.map(function (h) { return '<th>' + h + '</th>'; }).join('') + '</tr>' +
        rows.map(function (r) { return '<tr>' + K.map(function (k) { return '<td>' + esc(r[k]) + '</td>'; }).join('') + '</tr>'; }).join('') +
        '<tr><th colspan="7">TOTAL</th><th>' + rows.length + '</th><th></th><th>' + (Math.round(tot * 10) / 10) + '</th><th colspan="3"></th></tr></table></div>';
    }).catch(function () { box.textContent = 'Could not load the report.'; });
  }
  document.getElementById('gshow').onclick = show;
  document.getElementById('gxl').onclick = function () { location.href = 'api/allpest/gas_report.php?' + q() + '&xlsx=1'; };
  show();
})();
</script>
