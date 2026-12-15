<?php
declare(strict_types=1);
/** Customers, loaded inline in the StudioX shell (sidebar: All Pest > Customers). The saved copy of the ERPX customers: search, last-sync line, and a button to refresh from ERPX. Via api/allpest/erpx_catalog.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
$u = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($u, 'admin.invoices') && !ApAccess::can($u, 'admin.settings')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$canSync = ApAccess::can($u, 'admin.settings');
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<style>
.ap-scope .cu-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}.ap-scope .cu-top h1{margin:0}
.ap-scope .cu-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:0 0 12px;padding:10px 14px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
.ap-scope .cu-bar .grow{flex:1 1 240px}.ap-scope .cu-find{width:100%;box-sizing:border-box}
.ap-scope .cu-err{color:#b91c1c}.ap-scope .cu-sub{display:block;font-size:12px;color:#64748b}
@media(max-width:720px){.ap-scope table.cu-t thead{display:none}.ap-scope table.cu-t,.ap-scope table.cu-t tbody,.ap-scope table.cu-t tr,.ap-scope table.cu-t td{display:block;width:100%;box-sizing:border-box}.ap-scope table.cu-t tr{padding:10px 12px;border-bottom:1px solid #e2e8f0}.ap-scope table.cu-t td{border:0;padding:2px 0}.ap-scope input{font-size:16px}}
</style>
<div class="ap-scope">
  <div class="cu-top"><h1>Customers</h1></div>
  <p class="ap-muted">A saved copy of your ERPX customers. Invoices and requests are matched against it, and it keeps working when ERPX is down.</p>
  <div class="cu-bar">
    <div class="grow" id="cu-sync" role="status" aria-live="polite">Loading…</div>
    <?php if ($canSync) : ?><button type="button" class="ap-btn" id="cu-btn">Sync from ERPX now</button><?php endif; ?>
  </div>
  <label class="ap-field"><span>Search</span><input id="cu-q" class="cu-find" type="search" placeholder="Name, email, TIN or customer code" autocomplete="off"></label>
  <p class="ap-muted" id="cu-count" aria-live="polite"></p>
  <div id="cu-list"></div>
</div>
<script>
(function () {
  var API = 'api/allpest/erpx_catalog.php', q = document.getElementById('cu-q'), list = document.getElementById('cu-list'), t = null, busy = false;
  function esc(v) { var d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; }
  function show(j) {
    var s = document.getElementById('cu-sync'), bits = [];
    bits.push(j.last_sync ? 'Last synced ' + esc(String(j.last_sync).slice(0, 16)) + ' UTC · ' + j.customers + ' customers, ' + j.products + ' products' : 'Not synced yet.');
    if (j.last_error) { bits.push('<span class="cu-err">Last attempt failed: ' + esc(j.last_error) + '. The saved copy is still in use.</span>'); }
    s.innerHTML = bits.join('<br>');
  }
  function load() {
    fetch(API + '?all=' + encodeURIComponent(q.value.trim()), {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); }).then(function (j) {
      show(j); var rows = j.data || [];
      document.getElementById('cu-count').textContent = rows.length ? rows.length + (rows.length >= 500 ? '+' : '') + ' shown' : '';
      list.innerHTML = rows.length ? '<table class="ap-table cu-t"><thead><tr><th>Customer</th><th>Email</th><th>TIN</th><th>Phone</th><th>Address</th></tr></thead><tbody>' + rows.map(function (x) {
        return '<tr><td><strong>' + esc(x.name) + '</strong><span class="cu-sub">' + esc(x.party_code) + '</span></td><td>' + esc(x.email) + '</td><td>' + esc(x.tin) + '</td><td>' + esc(x.phone) + '</td><td>' + esc(x.address) + '</td></tr>'; }).join('') + '</tbody></table>'
        : '<p class="ap-muted">' + (q.value.trim() ? 'No customer matches that search.' : 'No customers saved yet. Press "Sync from ERPX now".') + '</p>';
    }).catch(function (e) { list.innerHTML = '<p class="cu-err">' + esc(e.message) + '</p>'; });
  }
  q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(load, 250); });
  var b = document.getElementById('cu-btn');
  if (b) { b.onclick = function () {
    if (busy) { return; } busy = true; b.disabled = true; b.textContent = 'Syncing…';
    fetch(API, {method: 'POST', credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { busy = false; b.disabled = false; b.textContent = 'Sync from ERPX now'; load(); }).catch(function () { busy = false; b.disabled = false; b.textContent = 'Sync from ERPX now'; document.getElementById('cu-sync').innerHTML = '<span class="cu-err">Could not reach the server.</span>'; });
  }; }
  load();
})();
</script>
