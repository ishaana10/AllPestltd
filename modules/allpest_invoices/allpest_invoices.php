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
.ap-scope dialog#inv{width:min(980px,96vw);max-height:92vh;overflow:auto;border:1px solid #9fb0a5;border-radius:10px;padding:16px}
.ap-scope dialog#inv::backdrop{background:rgba(0,0,0,.4)}
.ap-scope .ap-badge.draft{background:#fff1c9}.ap-scope .ap-badge.verified{background:#dbeafe}.ap-scope .ap-badge.posting,.ap-scope .ap-badge.sending{background:#fde1c8}.ap-scope .ap-badge.posted{background:#dcfce7}
.ap-scope .ap-badge.svc{background:#ede9fe}.ap-scope .ap-badge.svc.fumigation{background:#dcfce7}.ap-scope .ap-badge.svc.fogging{background:#e0f2fe}.ap-scope .ap-badge.svc.spraying{background:#fef9c3}.ap-scope .ap-badge.svc.misting{background:#ffe4e6}.ap-scope .ap-badge.err{background:#fee2e2}.ap-scope .ap-badge.mail{background:#e0f2fe}.ap-scope .ap-badge.none{background:#eef2ee;color:#667}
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
  var ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
  var api = 'api/allpest/invoices.php', msg = document.getElementById('msg'), list = document.getElementById('list'), box = document.getElementById('inv'), cur = null;
  function say(t, bad) { msg.textContent = t || ''; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function money(v) { return (Number(v) || 0).toFixed(2); }
  function call(data) {
    return fetch(api, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(data), credentials: 'same-origin'})
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  var LABEL = {draft: 'Draft (finance to check)', verified: 'Verified - ready to post', posting: 'Posting to ERPX (will retry)', sending: 'Posting to ERPX', posted: 'Posted to ERPX'};
  var SHORT = {draft: 'Draft', verified: 'Verified', posting: 'Posting', sending: 'Posting', posted: 'Posted'};
  var CHIPS = [['all', 'All'], ['draft', 'Draft'], ['verified', 'Verified'], ['posting', 'Posting'], ['posted', 'Posted'], ['emailed', 'Emailed'], ['notemailed', 'Not emailed']];
  var SERVICE = {fumigation: 'Fumigation', fogging: 'Fogging', spraying: 'Spraying', misting: 'Misting'}, svcSel = document.getElementById('svc');
  function svcName(r) { var k = r.job_type || 'fumigation'; return SERVICE[k] || (k.charAt(0).toUpperCase() + k.slice(1)); }
  var dFrom = document.getElementById('d-from'), dTo = document.getElementById('d-to');
  var all = [], filter = 'all', page = 1, size = 10, chips = document.getElementById('chips'), pager = document.getElementById('pager'), search = document.getElementById('q');
  function badge(st) { return '<span class="ap-badge ' + esc(st) + '">' + esc(LABEL[st] || st) + '</span>'; }
  function match(r, f) {
    if (f === 'all') { return true; }
    if (f === 'emailed') { return !!r.sent_at; }
    if (f === 'notemailed') { return !r.sent_at; }
    if (f === 'posting') { return r.status === 'posting' || r.status === 'sending'; }
    return r.status === f;
  }
  function filtered() {
    var q = search.value.trim().toLowerCase();
    return all.filter(function (r) { return match(r, filter) && (!dFrom.value || String(r.invoice_date || '') >= dFrom.value) && (!dTo.value || String(r.invoice_date || '') <= dTo.value) && (!svcSel.value || (r.job_type || 'fumigation') === svcSel.value) && (!q || [r.invoice_no, r.reference, r.customer_name, r.erpx_invoice_no, svcName(r)].join(' ').toLowerCase().indexOf(q) >= 0); });
  }
  function draw() {
    chips.innerHTML = CHIPS.map(function (c) { return '<button type="button" class="iv-chip' + (filter === c[0] ? ' on' : '') + '" data-f="' + c[0] + '">' + c[1] + '<b>' + all.filter(function (r) { return match(r, c[0]); }).length + '</b></button>'; }).join('');
    var rows = filtered(), pages = Math.max(1, Math.ceil(rows.length / size));
    if (page > pages) { page = pages; }
    if (!all.length) { list.innerHTML = '<p class="ap-muted">No invoices yet. One is raised when every ROF of a request is closed.</p>'; pager.innerHTML = ''; return; }
    if (!rows.length) { list.innerHTML = '<p class="ap-muted">No invoices match.</p>'; pager.innerHTML = ''; return; }
    var from = (page - 1) * size, part = rows.slice(from, from + size);
    list.innerHTML = '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Invoice</th><th>Date</th><th>Request</th><th>Service</th><th>Customer</th><th>Total</th><th>Status</th><th>Emailed</th><th>ERPX</th><th></th></tr>' + part.map(function (r) {
      var mail = r.sent_at ? '<span class="ap-badge mail">Emailed ' + esc(r.sent_at.slice(0, 10)) + '</span>' : '<span class="ap-badge none">Not emailed</span>';
      var erpx = r.erpx_invoice_no ? '<span class="ap-badge posted">' + esc(r.erpx_invoice_no) + '</span>' : (r.last_error ? '<span class="ap-badge err" title="' + esc(r.last_error) + '">Failed, retrying</span>' : '');
      var edit = ADMIN && r.status === 'draft';
      return '<tr><td><strong>' + esc(r.invoice_no) + '</strong></td><td>' + esc(r.invoice_date || '') + '</td><td>' + esc(r.reference) + '</td><td><span class="ap-badge svc ' + esc(r.job_type || 'fumigation') + '">' + esc(svcName(r)) + '</span></td><td>' + esc(r.customer_name) + '</td><td>' + money(r.total) + '</td><td>' + badge(r.status) + '</td><td>' + mail + '</td><td>' + erpx +
        '</td><td><button type="button" class="ap-btn' + (edit ? '' : ' alt') + '" data-open="' + esc(r.id) + '">' + (edit ? 'Edit' : 'View') + '</button></td></tr>';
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
  function show(inv) {
    cur = inv; picked = 0;
    var edit = ADMIN && inv.status === 'draft';
    var rows = inv.lines.map(function (l) {
      return '<tr data-line="' + esc(l.id) + '"><td>' + (edit ? '<input class="d" style="width:100%" value="' + esc(l.description) + '">' : esc(l.description)) + '</td><td>' +
        (edit ? '<input class="q" style="width:4em" inputmode="decimal" value="' + esc(l.qty) + '">' : esc(l.qty)) + '</td><td>' +
        (edit ? '<input class="u" style="width:7em" inputmode="decimal" value="' + esc(money(l.unit_price)) + '">' : money(l.unit_price)) + '</td><td>' + money(l.tax_amount) + '</td><td>' + money(l.amount) + '</td>' + (edit ? '<td><button class="ap-btn alt" data-rm="' + esc(l.id) + '" title="Remove a charge that does not apply">Remove</button></td>' : '') + '</tr>';
    }).join('');
    var err = inv.last_error ? '<p style="color:#b91c1c">ERPX said: ' + esc(inv.last_error) + ' (attempt ' + esc(inv.attempts) + '; it is retried automatically)</p>' : '';
    if (!box.open) { box.showModal(); }
    box.innerHTML = '<p><a href="#" id="back">&times; Close</a></p><h2>' + esc(inv.invoice_no) + ' <span class="ap-badge">' + esc(LABEL[inv.status] || inv.status) + '</span></h2>' +
      '<p>' + esc(inv.customer_name) + (inv.customer_tin ? ' &middot; TIN ' + esc(inv.customer_tin) : '') + '<br>Request ' + esc(inv.reference) + ' &middot; Invoice date ' + esc(inv.invoice_date) + ' &middot; Due ' +
      (edit ? '<input id="due" type="date" value="' + esc(inv.due_date) + '">' : esc(inv.due_date)) + '</p>' +
      (edit ? '<div class="ap-card"><p class="ap-muted">Pick the customer from your ERPX list, or fix the email / TIN below. ERPX uses them to tell customers apart.</p>' +
        '<label class="ap-field"><span>Find an ERPX customer</span><input id="csearch" type="search" autocomplete="off" placeholder="Name, email or TIN"></label><div id="cres"></div>' +
        '<label class="ap-field"><span>Customer email</span><input id="cemail" type="email" value="' + esc(/@invalid\.example$/.test(inv.customer_email || '') ? '' : (inv.customer_email || '')) + '"></label>' +
        '<label class="ap-field"><span>Customer TIN</span><input id="ctin" value="' + esc(inv.customer_tin || '') + '"></label></div>' : '') + err +
      '<table class="ap-table"><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Tax (' + esc(money(inv.tax_rate)) + '%)</th><th>Amount</th>' + (edit ? '<th></th>' : '') + '</tr>' + rows + '</table>' +
      '<p>Subtotal <strong>' + money(inv.subtotal) + '</strong> &middot; Discount ' + (edit ? '<input id="disc" style="width:6em" inputmode="decimal" value="' + esc(money(inv.discount)) + '">' : money(inv.discount)) +
      ' &middot; Tax <strong>' + money(inv.tax_amount) + '</strong> &middot; Total <strong>' + money(inv.total) + '</strong></p>' +
      '<label class="ap-field"><span>Notes</span>' + (edit ? '<input id="notes" value="' + esc(inv.notes) + '">' : '<span>' + esc(inv.notes) + '</span>') + '</label>' +
      (inv.status === 'verified' ? '<p class="ap-muted">Verified by finance on ' + esc(inv.verified_at) + '.</p>' : '') +
      (inv.status === 'posted' ? '<p>ERPX invoice <strong>' + esc(inv.erpx_invoice_no) + '</strong> &middot; posted ' + esc(inv.posted_at) + '</p>' : '') +
      '<div class="ap-card"><h3>Send to the customer</h3><p class="ap-muted">The PDF is made when you download or send it and is not kept on the server. Posting to ERPX is separate and can be done later by finance.</p>' +
      '<label class="ap-field"><span>Customer email</span><input id="to" type="email" value="' + esc(/@invalid\.example$/.test(inv.customer_email || '') ? '' : (inv.customer_email || '')) + '"></label>' +
      '<a class="ap-btn alt" style="display:inline-block;text-decoration:none" target="_blank" rel="noopener" href="api/allpest/invoices.php?pdf=' + encodeURIComponent(inv.id) + '&download=1">Download PDF</a> ' +
      '<button class="ap-btn" id="send">Email to customer</button>' +
      (inv.sent_at ? '<p class="ap-muted">Last emailed to ' + esc(inv.sent_to) + ' on ' + esc(inv.sent_at) + ' (UTC).</p>' : '') + '</div>' +
      '<p id="inline" class="ap-muted"></p>' +
      (edit ? '<button class="ap-btn alt" id="save">Save changes</button> <button class="ap-btn" id="verify">Verify charges</button>' : '') +
      (ADMIN && inv.status === 'verified' ? '<button class="ap-btn" id="post">Post to ERPX</button> <button class="ap-btn alt" id="reopen">Reopen for changes</button>' : '') +
      (inv.status === 'posting' ? '<p class="ap-muted">Waiting for ERPX. It is retried automatically; nothing more to do.</p>' : '');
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
    if (id === 'back') { ev.preventDefault(); box.close(); say(''); loadList(); }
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
