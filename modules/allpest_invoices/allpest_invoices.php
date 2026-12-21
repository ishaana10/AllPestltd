<?php
declare(strict_types=1);
/**
 * Invoices, loaded inline in the StudioX shell (sidebar: All Pest > Invoices). Finance edits the draft raised when a request's last ROF
 * closes, verifies the charges, then clicks Post to send it to NuvisERPX. Everything goes through api/allpest/invoices.php.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApDb', 'ApSchema'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$uid = (string)($_SESSION['nu_user_id'] ?? '');
$isAdmin = ApAccess::can($uid, 'admin.invoices');   // finance: edit, verify, post. A technician sees, downloads and emails the invoices of their own jobs.
$canEdit = $isAdmin || ApAccess::can($uid, 'invoice.edit');   // the technician of the job also checks, corrects and approves the draft
if (!$isAdmin && !ApAccess::can($uid, 'invoice.view')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<style>
.ap-scope .iv-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}
.ap-scope .iv-bar .grow{flex:1 1 220px;min-width:180px}.ap-scope .iv-bar select,.ap-scope .iv-bar input:not(.grow){width:auto}.ap-scope .iv-bar label{display:inline-flex;align-items:center;gap:6px;margin:0}
@media (max-width:720px){.ap-scope .iv-filters{display:grid;grid-template-columns:1fr 1fr;gap:8px}.ap-scope .iv-filters .grow,.ap-scope .iv-filters select,.ap-scope .iv-filters button{grid-column:1/-1;width:100%;flex:none}.ap-scope .iv-filters label{display:flex;flex-direction:column;align-items:stretch;gap:2px}.ap-scope .iv-filters label input{width:100%}.ap-scope .iv-bar:not(.iv-filters){gap:6px}.ap-scope .iv-bar .iv-chip{padding:4px 10px;font-size:13px}}
.ap-scope .iv-chip{padding:5px 12px;border-radius:999px;border:1px solid #9fb0a5;background:#fff;cursor:pointer;font:inherit}
.ap-scope .iv-chip.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.ap-scope .iv-chip b{font-weight:600;margin-left:4px}
.ap-scope .ap-badge.draft{background:#fff1c9}.ap-scope .ap-badge.verified{background:#dbeafe}.ap-scope .ap-badge.posting,.ap-scope .ap-badge.sending{background:#fde1c8}.ap-scope .ap-badge.in_erpx{background:#e0e7ff}.ap-scope .ap-badge.posted{background:#dcfce7}
.ap-scope .ap-badge.svc{background:#ede9fe}.ap-scope .ap-badge.svc.fumigation{background:#dcfce7}.ap-scope .ap-badge.svc.fogging{background:#e0f2fe}.ap-scope .ap-badge.svc.spraying{background:#fef9c3}.ap-scope .ap-badge.svc.misting{background:#ffe4e6}.ap-scope .ap-badge.err{background:#fee2e2}.ap-scope .ap-badge.mail{background:#e0f2fe}.ap-scope .ap-badge.none{background:#eef2ee;color:#667}
.ap-scope .iv-steps{list-style:none;display:flex;gap:0;margin:0 26px 16px;padding:0}.ap-scope .iv-steps li{flex:1;display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#94a3b8;position:relative}
.ap-scope .iv-steps li::after{content:"";flex:1;height:2px;background:#e2e8f0;margin:0 10px}.ap-scope .iv-steps li:last-child::after{display:none}
.ap-scope .iv-steps .dot{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;background:#e2e8f0;color:#64748b;font-size:12px;flex:none}
.ap-scope .iv-steps li.now{color:#0f766e}.ap-scope .iv-steps li.now .dot{background:#0f766e;color:#fff;box-shadow:0 0 0 4px rgba(15,118,110,.18)}
.ap-scope .iv-steps li.done{color:#15803d}.ap-scope .iv-steps li.done .dot{background:#16a34a;color:#fff}.ap-scope .iv-steps li.done::after{background:#16a34a}
.ap-scope .iv-next{display:flex;gap:16px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin:0 26px 16px;padding:16px 18px;border-radius:14px;background:#ecfdf5;border:1px solid #a7f3d0}
.ap-scope .iv-next p{margin:4px 0 0;color:#475569}.ap-scope .iv-next strong{font-size:16px}.ap-scope .iv-act .ap-btn{margin:0}
.ap-scope .iv-next.iv-wait{background:#eff6ff;border-color:#bfdbfe}.ap-scope .iv-next.iv-fix{background:#fffbeb;border-color:#fcd34d}.ap-scope .iv-next.iv-done{background:#f0fdf4;border-color:#bbf7d0}
.ap-scope .iv-err{margin:0 26px 16px;padding:12px 14px;border-radius:12px;background:#fef2f2;border:1px solid #fecaca;color:#7f1d1d}
.ap-scope .iv-cols{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin:0 26px 8px}.ap-scope .iv-box{padding:14px 16px;border:1px solid #e2e8f0;border-radius:14px;background:#f8fafc}
.ap-scope .iv-box h3,.ap-scope .iv-h{margin:0 0 8px;font-size:12px;letter-spacing:.07em;text-transform:uppercase;color:#0f766e}.ap-scope .iv-h{margin-top:14px}
.ap-scope .iv-who{margin:0 0 6px}.ap-scope .iv-dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:0}.ap-scope .iv-dl dt{color:#64748b;font-size:13px}.ap-scope .iv-dl dd{margin:0}
.ap-scope .iv-chip-ok,.ap-scope .iv-chip-warn{display:inline-block;padding:3px 10px;border-radius:99px;font-size:12.5px;font-weight:600}.ap-scope .iv-chip-ok{background:#dcfce7;color:#166534}.ap-scope .iv-chip-warn{background:#fef3c7;color:#92400e}
.ap-scope .iv-tot{display:flex;flex-wrap:wrap;gap:6px 22px;justify-content:flex-end;align-items:center;margin:10px 26px 14px;color:#475569}.ap-scope .iv-tot .iv-total{font-size:17px;color:#0f172a}
.ap-scope .iv-more{margin:0 26px 12px}.ap-scope .iv-more summary{cursor:pointer;font-weight:600;color:#0f766e;padding:6px 0}
.ap-scope .iv-foot{justify-content:flex-end}
@media(max-width:720px){.ap-scope .iv-cols{grid-template-columns:1fr;margin:0 16px 8px}.ap-scope .iv-steps,.ap-scope .iv-next,.ap-scope .iv-err,.ap-scope .iv-more,.ap-scope .iv-tot{margin-left:16px;margin-right:16px}.ap-scope .iv-steps li{font-size:11.5px}.ap-scope .iv-steps li::after{margin:0 4px}}
</style>
<div class="ap-scope">
  <h1>Invoices</h1>
  <p id="msg" class="ap-muted"></p>
  <div class="iv-bar" id="chips"></div>
  <div class="iv-bar iv-filters"><input id="q" class="grow" type="search" placeholder="Search invoice, request, customer or ERPX number" aria-label="Search invoices">
    <select id="svc" aria-label="Type of service"><option value="">All services</option><option value="fumigation">Fumigation</option><option value="fogging">Fogging</option><option value="spraying">Spraying</option><option value="misting">Misting</option></select>
    <label class="ap-muted">From <input id="d-from" type="date" aria-label="Invoices from date"></label> <label class="ap-muted">To <input id="d-to" type="date" aria-label="Invoices to date"></label> <button type="button" class="ap-btn alt" id="d-clear">Clear dates</button></div>
  <div class="ap-card" id="list">Loading…</div>
  <div class="iv-bar" id="pager"></div>
  <dialog id="inv"></dialog>
</div>
<script>
(function () {
  var ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>, EDIT = <?php echo $canEdit ? 'true' : 'false'; ?>;
  var api = 'api/allpest/invoices.php', msg = document.getElementById('msg'), list = document.getElementById('list'), box = document.getElementById('inv'), cur = null;
  function say(t, bad) { msg.textContent = t || ''; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function money(v) { return (Number(v) || 0).toFixed(2); }
  function call(data) {
    return fetch(api, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(data), credentials: 'same-origin'})
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  var LABEL = {check: 'To check', post: 'Ready to send', wait: 'Sending to ERPX', fix: 'ERPX needs attention', email: 'Posted - email it', erpx: 'With finance in ERPX', done: 'Done'};
  var STAGE = {check: 'draft', post: 'verified', wait: 'posting', fix: 'posting', email: 'posted', erpx: 'in_erpx', done: 'posted'};
  var CHIPS = [['all', 'All'], ['check', 'To check'], ['sending', 'Sending to ERPX'], ['erpx', 'With finance in ERPX'], ['email', 'To email'], ['done', 'Done']];
  var SERVICE = {fumigation: 'Fumigation', fogging: 'Fogging', spraying: 'Spraying', misting: 'Misting'}, svcSel = document.getElementById('svc');
  function svcName(r) { var k = r.job_type || 'fumigation'; return SERVICE[k] || (k.charAt(0).toUpperCase() + k.slice(1)); }
  var dFrom = document.getElementById('d-from'), dTo = document.getElementById('d-to');
  var all = [], filter = 'all', page = 1, size = 10, chips = document.getElementById('chips'), pager = document.getElementById('pager'), search = document.getElementById('q');
  function badge(r) { var k = (r.next && r.next.key) || 'check'; return '<span class="ap-badge ' + esc(STAGE[k] || 'draft') + '">' + esc(LABEL[k] || k) + '</span>'; }
  function match(r, f) {
    var k = (r.next && r.next.key) || 'check';
    if (f === 'all') { return true; }
    if (f === 'sending') { return k === 'post' || k === 'wait' || k === 'fix'; }
    return k === f;
  }
  function filtered() {
    var q = search.value.trim().toLowerCase();
    return all.filter(function (r) { return match(r, filter) && (!dFrom.value || String(r.invoice_date || '') >= dFrom.value) && (!dTo.value || String(r.invoice_date || '') <= dTo.value) && (!svcSel.value || (r.job_type || 'fumigation') === svcSel.value) && (!q || [r.invoice_no, r.reference, r.customer_name, r.erpx_invoice_no, svcName(r)].join(' ').toLowerCase().indexOf(q) >= 0); });
  }
  function draw() {
    chips.innerHTML = CHIPS.map(function (c) { return '<button type="button" class="iv-chip' + (filter === c[0] ? ' on' : '') + '" data-f="' + c[0] + '">' + c[1] + '<b>' + all.filter(function (r) { return match(r, c[0]); }).length + '</b></button>'; }).join('');
    var rows = filtered(), pages = Math.max(1, Math.ceil(rows.length / size));
    if (page > pages) { page = pages; }
    if (!all.length) { list.innerHTML = '<p class="ap-muted">No invoices yet. One is raised when every ROF of a request is closed, or when a spraying, misting or fogging job is completed.</p>'; pager.innerHTML = ''; return; }
    if (!rows.length) { list.innerHTML = '<p class="ap-muted">No invoices match.</p>'; pager.innerHTML = ''; return; }
    var from = (page - 1) * size, part = rows.slice(from, from + size);
    list.innerHTML = '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Invoice</th><th>Date</th><th>Request</th><th>Service</th><th>Customer</th><th>Total</th><th>Stage</th><th>ERPX</th><th></th></tr>' + part.map(function (r) {
      var mail = r.sent_at ? '<span class="ap-badge mail">Emailed ' + esc(r.sent_at.slice(0, 10)) + '</span>' : '<span class="ap-badge none">Not emailed</span>';
      var erpx = r.erpx_invoice_no ? '<span class="ap-badge posted">' + esc(r.erpx_invoice_no) + '</span>' : (r.last_error ? '<span class="ap-badge err" title="' + esc(r.last_error) + '">Failed, retrying</span>' : '');
      var edit = EDIT && r.status === 'draft';
      return '<tr><td><strong>' + esc(r.invoice_no) + '</strong></td><td>' + esc(r.invoice_date || '') + '</td><td>' + esc(r.reference) + '</td><td><span class="ap-badge svc ' + esc(r.job_type || 'fumigation') + '">' + esc(svcName(r)) + '</span></td><td>' + esc(r.customer_name) + '</td><td>' + money(r.total) + '</td><td>' + badge(r) + '</td><td>' + erpx +
        '</td><td><button type="button" class="ap-btn' + (edit ? '' : ' alt') + '" data-open="' + esc(r.id) + '">' + (edit ? 'Review' : 'Open') + '</button></td></tr>';
    }).join('') + '</table></div>';
    var btn = function (label, p, dis) { return '<button type="button" class="iv-chip" data-p="' + p + '"' + (dis ? ' disabled' : '') + '>' + label + '</button>'; };
    pager.innerHTML = '<span class="ap-muted">' + (from + 1) + '–' + (from + part.length) + ' of ' + rows.length + '</span>' + btn('&laquo; Prev', page - 1, page <= 1) + '<span>Page ' + page + ' of ' + pages + '</span>' + btn('Next &raquo;', page + 1, page >= pages) +
      '<label class="ap-muted" style="margin-left:auto">Per page <select id="psize">' + [10, 25, 50, 100].map(function (n) { return '<option' + (n === size ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select></label>';
  }
  function loadList() {
    fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) { all = rows; draw(); }).catch(function () { say('Could not load invoices.', true); });
  }
  chips.addEventListener('click', function (ev) { var f = ev.target.closest && ev.target.closest('[data-f]'); if (f) { filter = f.getAttribute('data-f'); page = 1; draw(); } });
  pager.addEventListener('click', function (ev) { var b = ev.target.closest && ev.target.closest('[data-p]'); if (b && !b.disabled) { page = +b.getAttribute('data-p'); draw(); } });
  pager.addEventListener('change', function (ev) { if (ev.target.id === 'psize') { size = +ev.target.value; page = 1; draw(); } });
  search.addEventListener('input', function () { page = 1; draw(); });
  svcSel.addEventListener('change', function () { page = 1; draw(); });
  [dFrom, dTo].forEach(function (el) { el.addEventListener('change', function () { page = 1; draw(); }); });
  document.getElementById('d-clear').addEventListener('click', function () { dFrom.value = ''; dTo.value = ''; page = 1; draw(); });
  function realEmail(e) { return e && !/@invalid\.example$/.test(e) ? e : ''; }
  function stepper(n) {
    var names = ['Check', 'Send to ERPX', 'Email customer'];
    return '<ol class="iv-steps" aria-label="Invoice progress">' + names.map(function (t, i) {
      var k = i + 1, st = n > k ? 'done' : (n === k ? 'now' : 'todo');
      return '<li class="' + st + '"' + (st === 'now' ? ' aria-current="step"' : '') + '><span class="dot">' + (st === 'done' ? '&#10003;' : k) + '</span>' + t + '</li>';
    }).join('') + '</ol>';
  }
  function show(inv) {
    cur = inv; picked = 0;
    var edit = EDIT && inv.status === 'draft', nx = inv.next || {key: 'check', step: 1, title: '', text: ''};
    var rows = inv.lines.map(function (l) {
      return '<tr data-line="' + esc(l.id) + '"><td>' + (edit ? '<input class="d" style="width:100%" value="' + esc(l.description) + '">' : esc(l.description)) + '</td><td>' +
        (edit ? '<input class="q" style="width:4em" inputmode="decimal" value="' + esc(l.qty) + '">' : esc(l.qty)) + '</td><td>' +
        (edit ? '<input class="u" style="width:7em" inputmode="decimal" value="' + esc(money(l.unit_price)) + '">' : money(l.unit_price)) + '</td><td>' + money(l.tax_amount) + '</td><td>' + money(l.amount) + '</td>' + (edit ? '<td><button class="ap-btn alt" data-rm="' + esc(l.id) + '" title="Remove a charge that does not apply">Remove</button></td>' : '') + '</tr>';
    }).join('');
    var matched = inv.erpx_party_id ? '<span class="iv-chip-ok">&#10003; Matched in ERPX (customer ' + esc(inv.erpx_party_id) + ')</span>' : '<span class="iv-chip-warn">Not matched to an ERPX customer yet</span>';
    var email = realEmail(inv.customer_email || '');
    var err = inv.last_error ? '<div class="iv-err"><strong>ERPX said:</strong> ' + esc(inv.last_error) + ' <span class="ap-muted">(attempt ' + esc(inv.attempts) + ', retried automatically)</span></div>' : '';
    var posted = inv.status === 'posted' || inv.status === 'in_erpx';
    var action = '';
    if (EDIT && nx.key === 'check') { action = '<button class="ap-btn" id="approve" type="button">Approve and send to ERPX</button>'; }
    else if (ADMIN && nx.key === 'post') { action = '<button class="ap-btn" id="post" type="button">Send to ERPX</button>'; }
    else if (nx.key === 'email') { action = '<button class="ap-btn" id="send" type="button">Email to ' + esc(email || 'customer') + '</button>'; }
    else if (nx.key === 'fix' && ADMIN) { action = '<button class="ap-btn" id="post" type="button">Try again now</button>'; }
    if (!box.open) { box.showModal(); }
    box.innerHTML = '<h2>' + esc(inv.invoice_no) + ' <span class="ap-badge">' + esc(nx.key === 'done' ? 'Done' : (nx.key === 'erpx' ? 'In ERPX' : 'Step ' + nx.step + ' of 3')) + '</span><a href="#" id="back" class="ap-dx" aria-label="Close">&times;</a></h2>' +
      (nx.key === 'erpx' ? '' : stepper(nx.step)) +
      '<div class="iv-next iv-' + esc(nx.key) + '"><div><strong>' + esc(nx.title) + '</strong><p>' + esc(nx.text) + '</p></div><div class="iv-act">' + action + '</div></div>' + err +
      '<div class="iv-cols"><div class="iv-box"><h3>Bill to</h3><p class="iv-who"><strong>' + esc(inv.customer_name) + '</strong><br><span class="ap-muted">' + esc(email || 'No email yet') + (inv.customer_tin ? ' &middot; TIN ' + esc(inv.customer_tin) : '') + '</span></p><p>' + matched + '</p>' +
      (edit ? '<label class="ap-field"><span>Find in the ERPX customer list</span><input id="csearch" type="search" autocomplete="off" placeholder="Name, email or TIN"></label><div id="cres"></div>' +
        '<div class="ap-grid"><label class="ap-field"><span>Customer email</span><input id="cemail" type="email" value="' + esc(email) + '"></label>' +
        '<label class="ap-field"><span>Customer TIN</span><input id="ctin" value="' + esc(inv.customer_tin || '') + '"></label></div>' : '') + '</div>' +
      '<div class="iv-box"><h3>Invoice</h3><dl class="iv-dl"><dt>Request</dt><dd>' + esc(inv.reference) + '</dd><dt>Invoice date</dt><dd>' + esc(inv.invoice_date) + '</dd><dt>Due</dt><dd>' + (edit ? '<input id="due" type="date" value="' + esc(inv.due_date) + '">' : esc(inv.due_date)) + '</dd>' +
      (posted ? '<dt>ERPX invoice</dt><dd><strong>' + esc(inv.erpx_invoice_no) + '</strong>' + (inv.status === 'in_erpx' ? ' <span class="ap-muted">(draft in ERPX)</span>' : '') + '</dd>' + (inv.status === 'posted' ? '<dt>Posted</dt><dd>' + esc(inv.posted_at) + '</dd>' : '') : '') +
      (inv.adjusted_from ? '<dt>Adjusted</dt><dd>Accounts changed it in ERPX. It was ' + money(inv.adjusted_from) + ' when raised.</dd>' : '') +
      (inv.sent_at ? '<dt>Emailed</dt><dd>' + esc(inv.sent_to) + ' &middot; ' + esc(inv.sent_at) + ' UTC</dd>' : '') + '</dl></div></div>' +
      '<h3 class="iv-h">Charges</h3><table class="ap-table"><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Tax (' + esc(money(inv.tax_rate)) + '%)</th><th>Amount</th>' + (edit ? '<th></th>' : '') + '</tr>' + rows + '</table>' +
      '<div class="iv-tot"><span>Subtotal <b>' + money(inv.subtotal) + '</b></span><span>Discount ' + (edit ? '<input id="disc" style="width:6em" inputmode="decimal" value="' + esc(money(inv.discount)) + '">' : '<b>' + money(inv.discount) + '</b>') + '</span><span>Tax <b>' + money(inv.tax_amount) + '</b></span><span class="iv-total">Total <b>' + money(inv.total) + '</b></span></div>' +
      '<label class="ap-field"><span>Notes</span>' + (edit ? '<input id="notes" value="' + esc(inv.notes) + '">' : '<span>' + esc(inv.notes) + '</span>') + '</label>' +
      '<details class="iv-more"' + (nx.key === 'email' ? ' open' : '') + '><summary>Email or download the PDF</summary><div class="ap-card">' +
      '<label class="ap-field"><span>Send to</span><input id="to" type="email" value="' + esc(email) + '"></label>' +
      '<a class="ap-btn alt" target="_blank" rel="noopener" href="api/allpest/invoices.php?pdf=' + encodeURIComponent(inv.id) + '&download=1">Download PDF</a>' +
      (nx.key === 'email' ? '' : '<button class="ap-btn alt" id="send" type="button">' + (inv.sent_at ? 'Email again' : 'Email to customer') + '</button>') +
      '<p class="ap-muted">The PDF is made when you download or send it and is not kept on the server.</p></div></details>' +
      '<p id="inline" class="ap-muted" role="status"></p>' +
      '<p class="iv-foot">' + (edit ? '<button class="ap-btn alt" id="save" type="button">Save draft</button>' : '') + (ADMIN && inv.status === 'verified' ? '<button class="ap-btn alt" id="reopen" type="button">Reopen for changes</button>' : '') + '<button class="ap-btn alt" id="close2" type="button">Close</button></p>';
  }
  function note(t, bad) { var n = document.getElementById('inline'); if (n) { n.textContent = t; n.style.color = bad ? '#b91c1c' : ''; } say(t, bad); }
  var picked = 0, ctm = null;
  box.addEventListener('input', function (ev) {
    if (ev.target.id !== 'csearch') { return; }
    clearTimeout(ctm);
    var q = ev.target.value;
    ctm = setTimeout(function () {
      fetch('api/allpest/erpx_catalog.php?customers=' + encodeURIComponent(q), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
        var res = document.getElementById('cres'); if (!res) { return; }
        res.innerHTML = (j.data || []).length ? (j.data).map(function (c, i) { return '<button type="button" class="ap-btn alt" style="margin:3px 6px 3px 0" data-pick="' + i + '">' + esc(c.name) + (c.email ? ' &middot; ' + esc(c.email) : '') + (c.tin ? ' &middot; TIN ' + esc(c.tin) : '') + '</button>'; }).join('') : '<p class="ap-muted">No match in the saved ERPX list. Sync it from Settings, or type the details below.</p>';
        res.picks = j.data || [];
      }).catch(function () {});
    }, 250);
  });
  box.addEventListener('click', function (ev) {
    var i = ev.target.getAttribute && ev.target.getAttribute('data-pick');
    if (i === null || i === undefined) { return; }
    var c = document.getElementById('cres').picks[+i];
    picked = c.erpx_id;
    document.getElementById('cemail').value = c.email || '';
    document.getElementById('ctin').value = c.tin || '';
    document.getElementById('cres').innerHTML = '<p>Billing <strong>' + esc(c.name) + '</strong> (ERPX ' + esc(c.party_code || c.erpx_id) + '). Save the invoice to apply.</p>';
  });
  function collect() {
    var lines = [].map.call(box.querySelectorAll('tr[data-line]'), function (tr) {
      return {id: tr.dataset.line, description: tr.querySelector('.d').value, qty: tr.querySelector('.q').value, unit_price: tr.querySelector('.u').value};
    });
    return {id: cur.id, lines: lines, discount: document.getElementById('disc').value || '0', notes: document.getElementById('notes').value, due_date: document.getElementById('due').value, customer_email: document.getElementById('cemail').value, customer_tin: document.getElementById('ctin').value, erpx_party_id: picked || ''};
  }
  function act(data, ok) { call(data).then(function (inv) { show(inv); note(ok); loadList(); }).catch(function (e) { note(e.message, true); }); }
  box.addEventListener('click', function (ev) {
    var id = ev.target.id;
    var rm = ev.target.getAttribute && ev.target.getAttribute('data-rm');
    if (rm) {
      call(Object.assign({action: 'update'}, collect())).then(function () { return call({action: 'remove_line', id: cur.id, line_id: rm}); })
        .then(function (inv) { show(inv); note('Line removed. It will not be charged.'); loadList(); }).catch(function (e) { note(e.message, true); });
      return;
    }
    if (id === 'back' || id === 'close2') { ev.preventDefault(); box.close(); say(''); loadList(); }
    else if (id === 'approve') {
      note('Checking and sending to ERPX...'); ev.target.disabled = true;
      call(Object.assign({action: 'approve'}, collect())).then(function (inv) { show(inv); note(inv.status === 'posted' ? 'Sent to ERPX as ' + inv.erpx_invoice_no + '.' : 'Queued for ERPX. It retries automatically if ERPX is busy.'); loadList(); }).catch(function (e) { ev.target.disabled = false; note(e.message, true); });
    }
    else if (id === 'send') {
      var to = (document.getElementById('to').value || '').trim();
      note('Sending...');
      call({action: 'send', id: cur.id, to: to}).then(function (inv) { show(inv); note('Emailed to ' + inv.sent_to + '.'); loadList(); }).catch(function (e) { note(e.message, true); });
    }
    else if (id === 'save') { act(Object.assign({action: 'update'}, collect()), 'Saved.'); }
    else if (id === 'verify') { call(Object.assign({action: 'update'}, collect())).then(function () { return call({action: 'verify', id: cur.id}); }).then(function (inv) { show(inv); note('Charges verified. Click Post to ERPX when ready.'); loadList(); }).catch(function (e) { note(e.message, true); }); }
    else if (id === 'post') { act({action: 'post', id: cur.id}, 'Sent. If ERPX is unreachable it is retried automatically.'); }
    else if (id === 'reopen') { act({action: 'reopen', id: cur.id}, 'Reopened for changes.'); }
  });
  list.addEventListener('click', function (ev) {
    var b = ev.target.closest && ev.target.closest('[data-open]'); if (!b) { return; }
    fetch(api + '?id=' + encodeURIComponent(b.getAttribute('data-open')), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(show).catch(function () { say('Could not open the invoice.', true); });
  });
  box.addEventListener('close', loadList);
  loadList();
})();
</script>
