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
  function loadModal() {
    return window.ApModal ? Promise.resolve() : new Promise(function (res, rej) { var s = document.createElement('script'); s.src = 'assets/js/allpest/modal.js'; s.onload = res; s.onerror = rej; document.head.appendChild(s); });
  }
  // The PDF opens in a viewer on this page; phones that cannot show a PDF inline use the open-in-new-tab link.
  function view(title, url) {
    loadModal().then(function () {
      var m = window.ApModal.open({title: title, readOnly: true, body: '<p class="ap-muted"><a href="' + esc(url) + '" target="_blank" rel="noopener">Open in a new tab</a></p><iframe src="' + esc(url) + '" title="' + esc(title) + '" style="width:100%;height:68vh;border:1px solid #cbd5e1;border-radius:6px;background:#fff"></iframe>'});
      var box = m && m.el && (m.el.querySelector('.ap-modal') || m.el); if (box && box.style) { box.style.width = 'min(1000px,100%)'; }
    }, function () { window.open(url, '_blank', 'noopener'); });
  }
  function load() {
    fetch('api/allpest/cert_list.php?q=' + encodeURIComponent(q.value), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      if (!Array.isArray(rows)) { cl.textContent = 'Could not load certificates.'; return; }
      if (!rows.length) { cl.textContent = 'No certificates yet. Issue them from a completed Record of Fumigation.'; return; }
      var sm = 'padding:6px 10px;font-size:13px;min-height:0;white-space:nowrap';
      cl.innerHTML = '<table class="ap-table" style="width:100%"><tr><th>Certificate</th><th>ROF / Client</th><th>Issued</th><th>Signed by</th><th>Status</th><th>View</th></tr>' + rows.map(function (c, i) {
        var st = c.revoked ? 'Withdrawn' : (c.stamped ? 'Complete' : 'Awaiting officer');
        return '<tr><td><strong>' + esc(c.number) + '</strong><br>' + esc(c.container_no) + '</td><td>' + esc(c.reference) + '<br>' + esc(c.customer) + '</td><td>' + esc(c.issued_at) + '</td>' +
          '<td>Fumigator: signed<br>Officer: ' + (c.stamped ? esc(c.officer) + '<br>' + esc(c.officer_signed_at) : '<span class="ap-muted">not stamped</span>') + '</td><td><strong>' + st + '</strong>' + (c.emailed ? '<br>customer emailed' : '') + '</td>' +
          '<td><button type="button" class="ap-btn" style="' + sm + '" data-cert="' + i + '">Certificate</button> <button type="button" class="ap-btn alt" style="' + sm + '" data-rof="' + i + '">ROF</button><br><a href="' + esc(c.verify_url) + '" target="_blank" rel="noopener">Public check</a></td></tr>';
      }).join('') + '</table>';
      [].forEach.call(cl.querySelectorAll('[data-cert]'), function (b) { b.onclick = function () { var c = rows[+b.getAttribute('data-cert')]; view('Certificate ' + c.number, 'api/allpest/sign.php?treatment_id=' + encodeURIComponent(c.treatment_id) + '&certpdf=' + encodeURIComponent(c.number)); }; });
      [].forEach.call(cl.querySelectorAll('[data-rof]'), function (b) { b.onclick = function () { var c = rows[+b.getAttribute('data-rof')]; view('Record of fumigation ' + c.reference, 'api/allpest/rof.php?id=' + encodeURIComponent(c.treatment_id) + '&pdf=1&view=1'); }; });
    }).catch(function () { cl.textContent = 'Could not load certificates.'; });
  }
  q.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(load, 300); });
  load();
})();
</script>
