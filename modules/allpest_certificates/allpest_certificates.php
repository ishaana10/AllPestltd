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
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<div class="ap-scope">
  <h1>Certificates</h1>
  <div class="ap-grid">
    <label class="ap-field"><span>Search</span><input id="cq" type="search" placeholder="Certificate no., ROF reference, client or container no."></label>
    <label class="ap-field"><span>Show</span><select id="cs"><option value="">All certificates</option><option value="attention">Needs attention</option><option value="awaiting">Awaiting officer</option><option value="complete">Complete</option><option value="withdrawn">Withdrawn</option></select></label>
    <label class="ap-field"><span>Issued from</span><input id="cf" type="date"></label>
    <label class="ap-field"><span>Issued to</span><input id="ct" type="date"></label>
  </div>
  <p id="cchips"></p>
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
  var ALL = [], sel = document.getElementById('cs'), df = document.getElementById('cf'), dt = document.getElementById('ct'), chips = document.getElementById('cchips');
  var OVERDUE_H = 48;   // an officer stamp outstanding this long needs chasing
  function badge(t, kind) {
    var col = {red: ['#fde8e8', '#7a1b1b'], amber: ['#fff4d6', '#7a5200'], green: ['#e3f5e8', '#14532d'], grey: ['#eef2ee', '#475569']}[kind];
    return '<span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:' + col[0] + ';color:' + col[1] + ';margin:1px 2px 1px 0">' + t + '</span>';
  }
  function hoursOld(c) { var d = new Date(String(c.issued_at).replace(' ', 'T') + 'Z'); return isNaN(d) ? 0 : (Date.now() - d.getTime()) / 36e5; }
  // Flags for one certificate: what needs someone to act.
  function flags(c) {
    var f = [];
    if (c.revoked) { return f; }
    if (!c.stamped) { f.push(hoursOld(c) > OVERDUE_H ? {t: 'Officer overdue', k: 'red'} : {t: 'Awaiting officer', k: 'amber'}); }
    else if (!c.emailed) { f.push({t: 'Customer not emailed', k: 'amber'}); }
    return f;
  }
  function group(c) { return c.revoked ? 'withdrawn' : (c.stamped ? 'complete' : 'awaiting'); }
  function render() {
    var from = df.value, to = dt.value, w = sel.value;
    var rows = ALL.filter(function (c) {
      var day = String(c.issued_at).slice(0, 10);
      if (from && day < from) { return false; } if (to && day > to) { return false; }
      if (w === 'attention') { return flags(c).length > 0; }
      return !w || group(c) === w;
    });
    var n = {attention: 0, awaiting: 0, complete: 0, withdrawn: 0}; ALL.forEach(function (c) { n[group(c)]++; if (flags(c).length) { n.attention++; } });
    chips.innerHTML = badge(n.attention + ' need attention', n.attention ? 'red' : 'grey') + badge(n.awaiting + ' awaiting officer', 'amber') + badge(n.complete + ' complete', 'green') + badge(n.withdrawn + ' withdrawn', 'grey');
    if (!ALL.length) { cl.textContent = 'No certificates yet. Issue them from a completed Record of Fumigation.'; return; }
    if (!rows.length) { cl.textContent = 'No certificates match these filters.'; return; }
    var sm = 'padding:6px 10px;font-size:13px;min-height:0;white-space:nowrap';
    cl.innerHTML = '<table class="ap-table" style="width:100%"><tr><th>Certificate</th><th>ROF / Client</th><th>Issued</th><th>Signed by</th><th>Status</th><th>View</th></tr>' + rows.map(function (c, i) {
      var st = c.revoked ? badge('Withdrawn', 'grey') : (c.stamped ? badge('Complete', 'green') : '') + flags(c).map(function (x) { return badge(x.t, x.k); }).join('');
      return '<tr><td><strong>' + esc(c.number) + '</strong><br>' + esc(c.container_no) + '</td><td>' + esc(c.reference) + '<br>' + esc(c.customer) + '</td><td>' + esc(c.issued_at) + '</td>' +
        '<td>Fumigator: signed<br>Officer: ' + (c.stamped ? esc(c.officer) + '<br>' + esc(c.officer_signed_at) : '<span class="ap-muted">not stamped</span>') + '</td><td>' + st + (c.emailed ? '<br><span class="ap-muted">customer emailed</span>' : '') + '</td>' +
        '<td><button type="button" class="ap-btn" style="' + sm + '" data-cert="' + i + '">Certificate</button> <button type="button" class="ap-btn alt" style="' + sm + '" data-rof="' + i + '">ROF</button><br><a href="' + esc(c.verify_url) + '" target="_blank" rel="noopener">Public check</a></td></tr>';
    }).join('') + '</table>';
    [].forEach.call(cl.querySelectorAll('[data-cert]'), function (b) { b.onclick = function () { var c = rows[+b.getAttribute('data-cert')]; view('Certificate ' + c.number, 'api/allpest/sign.php?treatment_id=' + encodeURIComponent(c.treatment_id) + '&certpdf=' + encodeURIComponent(c.number)); }; });
    [].forEach.call(cl.querySelectorAll('[data-rof]'), function (b) { b.onclick = function () { var c = rows[+b.getAttribute('data-rof')]; view('Record of fumigation ' + c.reference, 'api/allpest/rof.php?id=' + encodeURIComponent(c.treatment_id) + '&pdf=1&view=1'); }; });
  }
  function load() {
    fetch('api/allpest/cert_list.php?q=' + encodeURIComponent(q.value), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      if (!Array.isArray(rows)) { cl.textContent = 'Could not load certificates.'; return; }
      ALL = rows; render();
    }).catch(function () { cl.textContent = 'Could not load certificates.'; });
  }
  [sel, df, dt].forEach(function (e) { e.addEventListener('change', render); });
  q.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(load, 300); });
  load();
})();
</script>
