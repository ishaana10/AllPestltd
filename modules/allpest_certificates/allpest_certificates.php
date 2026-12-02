<?php
declare(strict_types=1);
/** All issued fumigation certificates with their signing state (sidebar: All Pest > Certificates). PDFs open from here; the QR link is the public check. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.certificates')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<div class="ap-scope">
  <h1>Certificates</h1>
  <label class="ap-field"><span>Search</span><input id="cq" type="search" placeholder="Certificate no., ROF reference, client or container no."></label>
  <div class="ap-card" id="cl">Loading…</div>
</div>
<script>
(function () {
  var cl = document.getElementById('cl'), q = document.getElementById('cq'), tm = null;
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function load() {
    fetch('api/allpest/cert_list.php?q=' + encodeURIComponent(q.value), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      if (!Array.isArray(rows)) { cl.textContent = 'Could not load certificates.'; return; }
      if (!rows.length) { cl.textContent = 'No certificates yet. Issue them from a completed Record of Fumigation.'; return; }
      cl.innerHTML = '<div style="overflow-x:auto"><table class="ap-table"><tr><th>Certificate</th><th>Container</th><th>ROF</th><th>Client</th><th>Issued</th><th>Fumigator</th><th>Officer</th><th>Status</th><th>Links</th></tr>' + rows.map(function (c) {
        var st = c.revoked ? 'Withdrawn' : (c.stamped ? 'Complete' : 'Awaiting officer');
        return '<tr><td>' + esc(c.number) + '</td><td>' + esc(c.container_no) + '</td><td>' + esc(c.reference) + '</td><td>' + esc(c.customer) + '</td><td>' + esc(c.issued_at) + '</td><td>Signed</td><td>' + (c.stamped ? esc(c.officer) + ' ' + esc(c.officer_signed_at) : '<span class="ap-muted">not stamped</span>') + '</td><td><strong>' + st + '</strong>' + (c.emailed ? '<br>customer emailed' : '') + '</td>' +
          '<td style="white-space:nowrap"><a class="ap-btn" href="api/allpest/sign.php?treatment_id=' + encodeURIComponent(c.treatment_id) + '&certpdf=' + encodeURIComponent(c.number) + '" target="_blank" rel="noopener">View certificate</a> <a class="ap-btn alt" href="api/allpest/rof.php?id=' + encodeURIComponent(c.treatment_id) + '&pdf=1&view=1" target="_blank" rel="noopener">View ROF</a> <a href="' + esc(c.verify_url) + '" target="_blank" rel="noopener">Public check</a></td></tr>';
      }).join('') + '</table></div>';
    }).catch(function () { cl.textContent = 'Could not load certificates.'; });
  }
  q.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(load, 300); });
  load();
})();
</script>
