<?php
declare(strict_types=1);
/**
 * Request status board, loaded inline in the StudioX shell (sidebar: All Pest > Request Board). The Active tab is a board of the open requests, one column per status;
 * Completed, Cancelled and All requests are paged, searchable lists read from the server, so the board stays fast however long the history grows.
 * Fumigation requests only: spraying, misting and fogging requests are reviewed under Pest control jobs.
 * Clicking a card opens a panel with the request's containers and the next step: Confirm (new), then Create treatment
 * (confirmed or scheduled), which goes through the engine so the steps and the audit trail stay in order.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApDb.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSchema.php';

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.requests')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$e = fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<style>
.ap-scope .bd-head{display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px;margin:0 0 14px}
.ap-scope .bd-head h1{margin:0}.ap-scope .bd-head .sub{color:#64748b;font-size:14px;margin:2px 0 0}.ap-scope .bd-head .grow{flex:1;min-width:200px}
.ap-scope .bd-search{min-width:240px;padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;background:#fff}
.ap-scope .bd-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 16px}
.ap-scope .bd-stat{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px}.ap-scope .bd-stat b{display:block;font-size:1.6rem;line-height:1.1}.ap-scope .bd-stat span{color:#64748b;font-size:13px}
.ap-scope .bd-stat.warn b{color:#b45309}
.ap-scope .bd-board{display:grid;grid-template-columns:repeat(6,minmax(210px,1fr));gap:12px;align-items:start;overflow-x:auto;padding-bottom:8px}
.ap-scope .bd-col{background:#f1f5f9;border-radius:12px;padding:10px;min-width:210px;border-top:4px solid var(--c,#94a3b8)}
.ap-scope .bd-col h2{display:flex;align-items:center;justify-content:space-between;font-size:14px;margin:0 0 10px;text-transform:uppercase;letter-spacing:.04em;color:#334155}
.ap-scope .bd-pill{background:#fff;border-radius:999px;padding:1px 9px;font-size:12px;font-weight:600;color:#334155;border:1px solid #e2e8f0}
.ap-scope .bd-card{display:block;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;margin:0 0 8px;text-decoration:none;color:inherit;box-shadow:0 1px 2px rgba(15,23,42,.05);transition:box-shadow .15s,transform .15s}
.ap-scope .bd-card:hover,.ap-scope .bd-card:focus{box-shadow:0 4px 12px rgba(15,23,42,.12);transform:translateY(-1px);outline:none}
.ap-scope .bd-card .ref{font-weight:700;font-size:14px;color:#0f172a}.ap-scope .bd-card .cust{margin:2px 0 6px;color:#334155;font-size:14px}
.ap-scope .bd-meta{display:flex;flex-wrap:wrap;gap:6px}.ap-scope .bd-chip{font-size:12px;background:#f1f5f9;color:#475569;border-radius:6px;padding:2px 7px}
.ap-scope .bd-empty{color:#94a3b8;font-size:13px;text-align:center;padding:14px 0}
.ap-scope .ap-badge.st-closed{background:#dcfce7;color:#166534}.ap-scope .ap-badge.st-failed{background:#fee2e2;color:#991b1b}.ap-scope .ap-badge.st-planned{background:#e2e8f0}.ap-scope .ap-badge.st-exposure,.ap-scope .ap-badge.st-dosed{background:#fff1c9}.ap-scope .ap-badge.bs-new{background:#dbeafe;color:#1e40af}.ap-scope .ap-badge.bs-confirmed{background:#e0e7ff;color:#3730a3}.ap-scope .ap-badge.bs-scheduled{background:#fef3c7;color:#92400e}
.ap-scope .ap-badge.bs-in_progress{background:#ffedd5;color:#9a3412}.ap-scope .ap-badge.bs-completed{background:#dcfce7;color:#166534}.ap-scope .ap-badge.bs-cancelled{background:#e5e7eb;color:#4b5563}
.ap-scope .rq-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 18px;margin:0 0 14px}
.ap-scope .rq-grid dt{font-size:12px;color:#64748b;margin:0}.ap-scope .rq-grid dd{margin:0;font-weight:500;word-break:break-word}
.ap-scope .rq-sec{font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin:16px 0 6px}
.ap-scope table.rq-t{width:100%;border-collapse:collapse}.ap-scope table.rq-t th{text-align:left;font-size:12px;color:#64748b;padding:4px 8px;border-bottom:1px solid #e2e8f0}.ap-scope table.rq-t td{padding:6px 8px;border-bottom:1px solid #f1f5f9}
.ap-scope dialog#reqpanel[open]{width:min(860px,95vw);padding:0;display:flex;flex-direction:column;overflow:hidden}
.ap-scope dialog#reqpanel[open]>*{margin:0}
.ap-scope .rq-h{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 26px;color:#fff;background:linear-gradient(120deg,#0b3d2a 0%,#0f766e 62%,#0e7490 100%);flex:none}
.ap-scope .rq-h h2{margin:0;font-size:19px;font-weight:700;letter-spacing:-.01em;color:#fff}.ap-scope .rq-h .ap-badge{background:rgba(255,255,255,.2);color:#fff;font-weight:600;text-transform:capitalize;padding:3px 12px}
.ap-scope .rq-x{width:36px;height:36px;border:0;border-radius:10px;background:rgba(255,255,255,.16);color:#fff;font-size:22px;line-height:1;cursor:pointer;vertical-align:middle;margin-left:6px}.ap-scope .rq-x:hover{background:rgba(255,255,255,.3)}
.ap-scope .rq-b{padding:22px 26px;overflow:auto;flex:1 1 auto}
.ap-scope .rq-f{padding:14px 26px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:flex-end;flex:none}
.ap-scope .rq-f .ap-btn{margin:0}
.ap-scope .rq-grid{background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px}
.ap-scope .rq-grid dt{font-size:11.5px;font-weight:600;letter-spacing:.05em;text-transform:uppercase;color:#64748b;margin:0 0 2px}
.ap-scope .rq-grid dd{font-size:15px;color:#0f172a}
.ap-scope .rq-sec{font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#0f766e;margin:22px 0 8px;display:flex;align-items:center;gap:10px}
.ap-scope .rq-sec::after{content:"";flex:1;height:1px;background:#e2e8f0}
.ap-scope table.rq-t{border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;border-collapse:separate;border-spacing:0;font-size:14px}
.ap-scope table.rq-t th{background:#f1f5f9;font-size:11.5px;letter-spacing:.05em;text-transform:uppercase;padding:9px 12px}.ap-scope table.rq-t td{padding:10px 12px}.ap-scope table.rq-t tr:last-child td{border-bottom:0}
.ap-scope .rq-b .ap-field>span:first-child{font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#64748b}
.ap-scope #tform{background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px}
.ap-scope .rq-b p.msg:empty{display:none}
@media(max-width:720px){.ap-scope .rq-h{padding:14px 16px}.ap-scope .rq-h h2{font-size:17px}.ap-scope .rq-b{padding:16px}.ap-scope .rq-f{padding:12px 16px}.ap-scope .rq-f .ap-btn{flex:1 1 100%;justify-content:center;display:inline-flex}.ap-scope table.rq-t{display:block;overflow-x:auto}.ap-scope dialog#reqpanel[open]{border-radius:0}}
@media(max-width:720px){.ap-scope .bd-board{grid-template-columns:1fr;overflow:visible}.ap-scope .bd-col{min-width:0}.ap-scope .bd-search{width:100%;font-size:16px}.ap-scope dialog#reqpanel{width:100vw;max-width:100vw;max-height:100vh;border-radius:0}.ap-scope .rq-f .ap-btn{flex:1;text-align:center}}
.ap-scope .bd-tabs{display:flex;gap:4px;border-bottom:2px solid #e2e8f0;margin:0 0 14px;overflow-x:auto}
.ap-scope .bd-tab{all:unset;cursor:pointer;display:inline-flex;align-items:center;gap:8px;padding:10px 16px;font-weight:700;font-size:14px;color:#64748b;border-bottom:3px solid transparent;margin-bottom:-2px;white-space:nowrap;box-sizing:border-box}
.ap-scope .bd-tab:hover{color:#0f172a}.ap-scope .bd-tab:focus-visible{outline:2px solid #1f6f43;border-radius:6px}
.ap-scope .bd-tab[aria-selected="true"]{color:#1f6f43;border-bottom-color:#1f6f43}
.ap-scope .bd-tab .bd-pill{font-size:12px}
.ap-scope .bd-tab[aria-selected="true"] .bd-pill{background:#dcfce7;border-color:#bbf7d0;color:#166534}
.ap-scope .bd-board{grid-template-columns:repeat(4,minmax(220px,1fr))}
.ap-scope .bd-more{all:unset;cursor:pointer;display:block;text-align:center;box-sizing:border-box;width:100%;padding:8px;border-radius:8px;background:#fff;border:1px dashed #94a3b8;font-size:13px;font-weight:700;color:#475569}
.ap-scope .bd-more:hover{background:#f8fafc}.ap-scope .bd-more:focus-visible{outline:2px solid #1f6f43}
.ap-scope .bd-tools{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:0 0 12px}
.ap-scope .bd-tools label{display:grid;gap:2px;font-size:12px;color:#64748b}.ap-scope .bd-tools input{padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;background:#fff}
.ap-scope .bd-tools .bd-clear{all:unset;cursor:pointer;padding:8px 12px;font-size:13px;font-weight:700;color:#1f6f43}
.ap-scope table.bd-t{width:100%;border-collapse:collapse;background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden}
.ap-scope table.bd-t th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#64748b;padding:10px 12px;background:#f8fafc;border-bottom:1px solid #e2e8f0}
.ap-scope table.bd-t td{padding:10px 12px;border-bottom:1px solid #f1f5f9;font-size:14px}
.ap-scope table.bd-t tr.bd-row{cursor:pointer}.ap-scope table.bd-t tr.bd-row:hover td{background:#f8fbf9}.ap-scope table.bd-t tr.bd-row:focus-visible{outline:2px solid #1f6f43}
.ap-scope .bd-pager{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:12px 0 0;font-size:14px;color:#475569}
.ap-scope .bd-pager .btns{display:flex;gap:6px;flex-wrap:wrap}
.ap-scope .bd-pager button{padding:7px 13px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;font:inherit;font-weight:600;cursor:pointer;min-width:40px}
.ap-scope .bd-pager button[disabled]{opacity:.45;cursor:default}.ap-scope .bd-pager button[aria-current="page"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .ap-badge.bs-new{background:#dbeafe;color:#1e40af}.ap-scope .ap-badge.bs-confirmed{background:#e0e7ff;color:#3730a3}.ap-scope .ap-badge.bs-scheduled{background:#fef3c7;color:#92400e}
.ap-scope .bd-skel{height:120px;border-radius:12px;background:linear-gradient(90deg,#eef2f6 25%,#f8fafc 50%,#eef2f6 75%);background-size:200% 100%;animation:bd-sk 1.3s infinite}@keyframes bd-sk{to{background-position:-200% 0}}
@media(max-width:1000px){.ap-scope .bd-board{grid-template-columns:repeat(2,minmax(0,1fr));overflow:visible}}
@media(max-width:720px){.ap-scope table.bd-t thead{display:none}.ap-scope table.bd-t,.ap-scope table.bd-t tbody,.ap-scope table.bd-t tr,.ap-scope table.bd-t td{display:block;width:100%;box-sizing:border-box}
  .ap-scope table.bd-t tr.bd-row{padding:10px 12px;border-bottom:1px solid #e2e8f0}.ap-scope table.bd-t td{border:0;padding:2px 0}.ap-scope .bd-tools label,.ap-scope .bd-tools input{width:100%;box-sizing:border-box}.ap-scope .bd-tools input{font-size:16px;min-height:44px}
  .ap-scope .bd-tab{min-height:44px}.ap-scope .bd-pager button{min-height:44px}.ap-scope .bd-board{grid-template-columns:1fr}}
</style>
<div class="ap-scope">
  <div class="bd-head"><div class="grow"><h1>Request board</h1><p class="sub">Fumigation requests from first contact to completion. Select a card or a row to review it and take the next step.</p></div>
    <input id="bd-q" class="bd-search" type="search" placeholder="Search client, reference, town, email, container" aria-label="Search all requests"></div>
  <div class="bd-stats" id="bd-stats"></div>
  <div class="bd-tabs" role="tablist" aria-label="Request lists" id="bd-tabs">
    <button class="bd-tab" role="tab" data-tab="board" aria-selected="true">Active board <span class="bd-pill" id="n-open">…</span></button>
    <button class="bd-tab" role="tab" data-tab="completed" aria-selected="false">Completed <span class="bd-pill" id="n-completed">…</span></button>
    <button class="bd-tab" role="tab" data-tab="cancelled" aria-selected="false">Cancelled <span class="bd-pill" id="n-cancelled">…</span></button>
    <button class="bd-tab" role="tab" data-tab="all" aria-selected="false">All requests <span class="bd-pill" id="n-all">…</span></button>
  </div>
  <p class="ap-muted" id="bd-msg" role="status" aria-live="polite" style="min-height:20px;margin:0 0 8px"></p>
  <div id="bd-view" role="tabpanel"><div class="bd-skel"></div></div>
  <dialog id="reqpanel"></dialog>
</div>
<script>
(function () {
  var panel = document.getElementById('reqpanel');
  var API = 'api/allpest/requests.php', OPT = 'api/allpest/rof.php?options=1';
  function esc(v) { var d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; }
  function get(url) { return fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); }); }
  function post(data) { return fetch(API, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); }); }
  function msg(t, bad) { var m = panel.querySelector('.msg'); if (m) { m.textContent = t; m.style.color = bad ? '#b91c1c' : '#166534'; } }
  // Fiji has no daylight saving at present: local time is UTC+12.
  function fijiToUtc(v) { var d = new Date(v + ':00Z'); if (isNaN(d)) { return ''; } d = new Date(d.getTime() - 12 * 3600 * 1000); return d.toISOString().slice(0, 19).replace('T', ' '); }
  function invoiceLine(box, rid) {
    var STAGE = {draft: 'It is being checked by finance.', verified: 'It is ready to send to ERPX.', posting: 'It is being sent to ERPX.', sending: 'It is being sent to ERPX.', posted: 'It is in ERPX.'};
    function esc2(v) { var d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; }
    function draw(j) {
      if (j.invoice_id) { box.innerHTML = '<p><span class="ap-badge bs-completed">&#10003; Invoice raised</span> <span class="ap-muted">' + esc2(STAGE[j.status] || '') + '</span></p>'; return; }
      box.innerHTML = '<div class="ap-steps-off" style="background:#fffbeb;color:#92400e">Invoice not raised yet. ' + esc2(j.reason || 'Everything is closed, so it is ready to raise.') + '</div>' +
        (j.can_raise ? '<p><button type="button" class="ap-btn" id="inv-raise">Raise invoice</button> <span class="ap-muted" id="inv-msg" role="status"></span></p>' : '');
      var b = box.querySelector('#inv-raise');
      if (b) { b.onclick = function () {
        b.disabled = true; box.querySelector('#inv-msg').textContent = 'Raising…';
        fetch('api/allpest/invoices.php', {method: 'POST', body: new URLSearchParams({action: 'raise_now', request_id: rid}), credentials: 'same-origin'})
          .then(function (r) { return r.json().then(function (x) { if (!r.ok) { throw new Error(x.error || 'Could not raise the invoice'); } return x; }); })
          .then(draw).catch(function (e) { b.disabled = false; var m = box.querySelector('#inv-msg'); m.textContent = e.message; m.style.color = '#b91c1c'; });
      }; }
    }
    fetch('api/allpest/invoices.php?readiness=' + encodeURIComponent(rid), {credentials: 'same-origin'}).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) { if (j) { draw(j); } }).catch(function () {});
  }
    function open(id) {
    if (!panel.open) { panel.showModal(); } panel.innerHTML = '<div class="rq-b">Loading…</div>';
    Promise.all([get(API + '?id=' + encodeURIComponent(id)), get(OPT)]).then(function (res) { render(res[0], res[1]); }).catch(function (e) { panel.innerHTML = '<div class="rq-b">' + esc(e.message) + '</div><div class="rq-f"><button class="ap-btn alt" type="button" onclick="this.closest(\'dialog\').close()">Close</button></div>'; });
  }
  function render(r, o) {
    var h = '<div class="rq-h"><h2>' + esc(r.reference) + ' · ' + esc(r.customer_name) + '</h2><span><span class="ap-badge bs-' + esc(r.status) + '">' + esc(String(r.status).replace('_', ' ')) + '</span> <button type="button" class="rq-x" id="ap-x" aria-label="Close">&times;</button></span></div><div class="rq-b">';
    function steps(r) {
      if (r.status === 'cancelled') { return '<div class="ap-steps-off">This request was cancelled.</div>'; }
      var names = ['Received', 'Confirmed', 'Scheduled', 'In progress', 'Completed', 'Invoiced'], at = {'new': 1, confirmed: 2, scheduled: 3, in_progress: 4}, n = at[r.status];
      if (r.status === 'completed') { n = r.invoice_status === 'posted' ? 7 : 6; }
      return '<ol class="ap-steps" aria-label="Request progress">' + names.map(function (t, i) { var k = i + 1, st = n > k ? 'done' : (n === k ? 'now' : 'todo'); return '<li class="' + st + '"' + (st === 'now' ? ' aria-current="step"' : '') + '><span class="dot">' + (st === 'done' ? '&#10003;' : k) + '</span><span class="stl">' + t + '</span></li>'; }).join('') + '</ol>';
    }
    h += steps(r);
    function dd(l, v) { return v ? '<div><dt>' + l + '</dt><dd>' + esc(v) + '</dd></div>' : ''; }
    h += '<dl class="rq-grid">' + dd('Client', r.customer_name) + dd('Email', r.customer_email && !/@invalid\.example$/.test(r.customer_email) ? r.customer_email : '') + dd('Phone', r.customer_phone) + dd('TIN', r.customer_tin) + dd('Billing address', r.customer_address) +
      dd('Site address', r.site_address) + dd('Town', r.site_town) + dd('Preferred date', r.requested_date) + dd('Received', r.created_at ? String(r.created_at).slice(0, 16) + ' UTC' : '') + '</dl>';
    h += '<div class="rq-sec">ERPX customer</div>';
    if (r.erpx_party_id) { h += '<p><span class="ap-badge bs-completed">&#10003; Matched in ERPX (customer ' + esc(r.erpx_party_id) + ')</span> <button type="button" class="ap-btn alt" id="ap-unlink">Unlink</button></p>'; }
    else { h += '<p class="ap-muted" style="margin:0 0 6px">Not matched yet. Match it so the invoice bills the right ERPX customer.</p>'; }
    if (r.status !== 'cancelled' && r.status !== 'completed') { h += '<label class="ap-field"><span>Find a customer in ERPX</span><input id="ap-cfind" type="search" autocomplete="off" placeholder="Name, email or TIN"></label><div id="ap-cfound"></div>'; }
    if (r.treatments.length) { h += '<div class="rq-sec">Invoice</div><div id="rq-inv"></div>'; }
    h += '<div class="rq-sec">Containers</div>';
    h += r.consignments.length ? '<table class="rq-t"><tr><th>Container</th><th>Commodity</th><th>Movement</th><th>Record</th></tr>' + r.consignments.map(function (c) { return '<tr><td><strong>' + esc(c.container_no) + '</strong></td><td>' + esc(c.commodity || '') + '</td><td>' + esc(c.movement || '') + '</td><td>' + (c.treatment_id ? '<span class="ap-badge bs-completed">In a treatment</span>' : '<span class="ap-badge">Not yet</span>') + '</td></tr>'; }).join('') + '</table>' : '<p class="ap-muted">None yet (they are imported when you confirm).</p>';
    if (r.photos_pdf_file_id) {
      var extra = []; try { extra = JSON.parse(r.extra_pdf_ids || '[]') || []; } catch (e) { extra = []; }
      h += '<div class="rq-sec">Customer documents</div><p><a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(r.photos_pdf_file_id) + '">Customer photos / PDF</a>' +
        extra.map(function (id, i) { return ' <a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(id) + '">Customer PDF ' + (i + 2) + '</a>'; }).join('') + '</p>';
    }
    if (r.treatments.length) { h += '<div class="rq-sec">Records of fumigation</div><p class="ap-muted" style="margin:0 0 6px">One per container when un-sheeted.</p><table class="rq-t">' + r.treatments.map(function (t) { return '<tr><td><a href="#" class="ap-rof" data-id="' + esc(t.id) + '">' + esc((t.containers || []).join(', ') || t.rof_type) + '</a></td><td><span class="ap-badge st-' + esc(t.status) + '">' + esc(t.status) + '</span></td></tr>'; }).join('') + '</table>'; }
    if (r.status === 'new') {
      h += '<div class="rq-sec">Next step</div><p class="ap-muted">Check the details above, then confirm the request. The containers are imported when you confirm.</p><p><button class="ap-btn" id="ap-confirm" type="button">Confirm request</button></p>';
    } else if (r.status === 'confirmed' || r.status === 'scheduled') {
      var free = r.consignments.filter(function (c) { return !c.treatment_id; });
      if (!free.length) { h += '<p class="ap-muted">Every container is already in a treatment.</p>'; }
      else {
        h += '<div class="rq-sec">Create a treatment (one record of fumigation)</div><div id="tform">';
        h += '<label class="ap-field"><span>Containers</span>' + free.map(function (c) { return '<label style="display:block"><input type="checkbox" class="cid" value="' + esc(c.id) + '" checked> ' + esc(c.container_no) + ' · ' + esc(c.commodity) + '</label>'; }).join('') + '</label>';
        h += '<label class="ap-field"><span>Enclosure</span><select id="t_enc"><option value="container">Un-sheeted container(s) (one ROF per container)</option><option value="container_stack">Stack of containers under sheet</option><option value="sheeted">Sheeted enclosure</option><option value="chamber">Fumigation chamber</option></select></label>';
        h += '<label class="ap-field"><span>Record type</span><select id="t_rof"><option value="general">Non-perishable</option><option value="perishable">Perishable</option></select></label>';
        h += '<label class="ap-field"><span>Fumigation type</span><select id="t_fum"><option value="ambient">Ambient</option><option value="controlled">Controlled</option></select></label>';
        h += '<label class="ap-field"><span>Scheduled start (Fiji time)</span><input id="t_start" type="datetime-local"></label>';
        h += '<label class="ap-field"><span>Technician</span><select id="t_tech">' + o.technicians.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.full_name) + '</option>'; }).join('') + '</select></label>';
        h += '<label class="ap-field"><span>Supervising officer</span><select id="t_off">' + o.officers.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.full_name) + '</option>'; }).join('') + '</select></label>';
        h += '<label class="ap-field"><span>Treatment schedule</span><select id="t_sch"></select></label>';
        h += '<p><button class="ap-btn" id="ap-sched" type="button">Create treatment</button></p></div>';
      }
    }
    h += '<p class="msg"></p></div><div class="rq-f"><a href="#" class="ap-btn alt" id="ap-form" style="text-decoration:none">Open the request form</a><button type="button" class="ap-btn alt" id="ap-close">Close</button></div>';
    panel.innerHTML = h;
    var sch = document.getElementById('t_sch'), rof = document.getElementById('t_rof');
    function fillSchedules() { if (!sch) { return; } sch.innerHTML = o.schedules.filter(function (s) { return s.treatment_type === rof.value; }).map(function (s) { return '<option value="' + esc(s.id) + '">' + esc(s.name) + '</option>'; }).join(''); }
    if (rof) { rof.addEventListener('change', fillSchedules); fillSchedules(); }
    if (document.getElementById('rq-inv')) { invoiceLine(document.getElementById('rq-inv'), r.id); }
    var cf = document.getElementById('ap-cfind'), cbox = document.getElementById('ap-cfound'), ct = null;
    if (cf) {
      cf.addEventListener('input', function () {
        clearTimeout(ct);
        ct = setTimeout(function () {
          if (cf.value.trim().length < 2) { cbox.innerHTML = ''; return; }
          get('api/allpest/erpx_catalog.php?customers=' + encodeURIComponent(cf.value.trim())).then(function (j) {
            var rows = j.data || [];
            cbox.innerHTML = rows.length ? rows.map(function (x) { return '<button type="button" class="ap-btn alt ap-cpick" data-id="' + esc(x.erpx_id) + '" style="display:block;width:100%;text-align:left;margin:0 0 4px">' + esc(x.name) + ' <span class="ap-muted">' + esc([x.email, x.tin].filter(Boolean).join(' · ')) + '</span></button>'; }).join('') : '<p class="ap-muted">No match in the saved ERPX list. Use Settings &gt; Sync now if the customer is new.</p>';
          }).catch(function (e) { cbox.innerHTML = '<p class="ap-muted">' + esc(e.message) + '</p>'; });
        }, 250);
      });
      cbox.addEventListener('click', function (ev) {
        var b = ev.target.closest('.ap-cpick'); if (!b) { return; }
        post({action: 'link_customer', request_id: r.id, erpx_party_id: b.dataset.id}).then(function () { open(r.id); }).catch(function (e) { msg(e.message, true); });
      });
    }
    var ul = document.getElementById('ap-unlink');
    if (ul) { ul.onclick = function () { post({action: 'unlink_customer', request_id: r.id}).then(function () { open(r.id); }).catch(function (e) { msg(e.message, true); }); }; }
    var c = document.getElementById('ap-confirm');
    if (c) { c.onclick = function () { post({action: 'confirm', request_id: r.id}).then(function () { NuApp.loadModule('allpest_board'); }).catch(function (e) { msg(e.message, true); }); }; }
    var b = document.getElementById('ap-sched');
    if (b) {
      b.onclick = function () {
        var ids = Array.prototype.map.call(panel.querySelectorAll('.cid:checked'), function (x) { return x.value; });
        var data = {action: 'schedule', request_id: r.id, rof_type: rof.value, enclosure_type: document.getElementById('t_enc').value, fumigation_type: document.getElementById('t_fum').value, scheduled_start: fijiToUtc(document.getElementById('t_start').value), technician_id: document.getElementById('t_tech').value, officer_id: document.getElementById('t_off').value, schedule_id: sch.value};
        var p = new URLSearchParams(data); ids.forEach(function (i) { p.append('container_ids[]', i); });
        fetch(API, {method: 'POST', body: p, credentials: 'same-origin'}).then(function (x) { return x.json().then(function (j) { if (!x.ok) { throw new Error(j.error || 'Not saved'); } return j; }); })
          .then(function (j) { window.AP_ROF_NEXT = j.treatment_id; NuApp.loadModule('allpest_rof'); }).catch(function (e) { msg(e.message, true); });
      };
    }
    panel.querySelectorAll('.ap-rof').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); window.AP_ROF_NEXT = a.dataset.id; NuApp.loadModule('allpest_rof'); }); });
    document.getElementById('ap-form').onclick = function (ev) { ev.preventDefault(); NuApp.openFrom('allpest_board', 'ap_requests', r.id, 'Request board'); };
    document.getElementById('ap-close').onclick = function (ev) { ev.preventDefault(); panel.close(); };
    document.getElementById('ap-x').onclick = function () { panel.close(); };
  }
  // ---- lists -----------------------------------------------------------------------------------------------------------------------------
  var VIEW = document.getElementById('bd-view'), MSG = document.getElementById('bd-msg'), Q = document.getElementById('bd-q'), TABS = document.getElementById('bd-tabs');
  var LABEL = {'new': 'New', confirmed: 'Confirmed', scheduled: 'Scheduled', in_progress: 'In progress', completed: 'Completed', cancelled: 'Cancelled'};
  var COLOUR = {'new': '#3b82f6', confirmed: '#6366f1', scheduled: '#f59e0b', in_progress: '#f97316'};
  var CAP = 12, state = {tab: 'board', page: 1, from: '', to: '', shown: {}, auto: false}, timer = null, seq = 0;
  function say(t, bad) { MSG.textContent = t || ''; MSG.style.color = bad ? '#b91c1c' : ''; }
  function setCounts(c) {
    document.getElementById('n-open').textContent = c.open; document.getElementById('n-completed').textContent = c.completed; document.getElementById('n-cancelled').textContent = c.cancelled; document.getElementById('n-all').textContent = c.all;
    document.getElementById('bd-stats').innerHTML =
      '<div class="bd-stat' + (c['new'] ? ' warn' : '') + '"><b>' + c['new'] + '</b><span>New, awaiting review</span></div><div class="bd-stat"><b>' + (c.confirmed + c.scheduled) + '</b><span>Confirmed or scheduled</span></div>' +
      '<div class="bd-stat"><b>' + c.in_progress + '</b><span>In progress</span></div><div class="bd-stat"><b>' + c.open + '</b><span>Open requests</span></div><div class="bd-stat"><b>' + c.completed + '</b><span>Completed</span></div>';
  }
  function chips(r) {
    return (r.n_cont ? '<span class="bd-chip">' + r.n_cont + ' container' + (r.n_cont === 1 ? '' : 's') + '</span>' : '') + (r.requested_date ? '<span class="bd-chip">' + esc(r.requested_date) + '</span>' : '') + (r.site_town ? '<span class="bd-chip">' + esc(r.site_town) + '</span>' : '') + (r.photos_pdf_file_id ? '<span class="bd-chip">Photos attached</span>' : '');
  }
  function drawBoard(b) {
    setCounts(b.counts);
    var h = '<div class="bd-board">';
    ['new', 'confirmed', 'scheduled', 'in_progress'].forEach(function (s) {
      var rows = b.columns[s] || [], n = state.shown[s] || CAP;
      h += '<div class="bd-col" style="--c:' + COLOUR[s] + '"><h2>' + LABEL[s] + ' <span class="bd-pill">' + rows.length + '</span></h2>';
      rows.slice(0, n).forEach(function (r) { h += '<a href="#" class="bd-card ap-open" data-id="' + esc(r.id) + '"><div class="ref">' + esc(r.reference) + '</div><div class="cust">' + esc(r.customer_name) + '</div><div class="bd-meta">' + chips(r) + '</div></a>'; });
      if (rows.length > n) { h += '<button type="button" class="bd-more" data-col="' + s + '">Show ' + Math.min(CAP, rows.length - n) + ' more (' + (rows.length - n) + ' hidden)</button>'; }
      if (!rows.length) { h += '<div class="bd-empty">Nothing here</div>'; }
      h += '</div>';
    });
    VIEW.innerHTML = h + '</div>';
    bindOpen();
    [].forEach.call(VIEW.querySelectorAll('.bd-more'), function (b) { b.onclick = function () { var s = b.getAttribute('data-col'); state.shown[s] = (state.shown[s] || CAP) + CAP; drawBoard(b0); }; });
  }
  var b0 = null;
  function bindOpen() { [].forEach.call(VIEW.querySelectorAll('.ap-open'), function (a) { a.onclick = function (ev) { ev.preventDefault(); open(a.getAttribute('data-id')); }; }); }
  function pages(cur, total) {
    var out = [], add = function (n) { if (out.indexOf(n) < 0 && n >= 1 && n <= total) { out.push(n); } };
    add(1); add(cur - 1); add(cur); add(cur + 1); add(total); out.sort(function (a, b) { return a - b; });
    var h = '', prev = 0; out.forEach(function (n) { if (n - prev > 1) { h += '<span aria-hidden="true">…</span>'; } h += '<button type="button" data-p="' + n + '"' + (n === cur ? ' aria-current="page"' : '') + '>' + n + '</button>'; prev = n; });
    return h;
  }
  function drawList(d) {
    var st = state.tab, filtered = Q.value.trim() !== '' || state.from !== '' || state.to !== '';
    var h = '<div class="bd-tools"><label>From<input type="date" id="bd-from" value="' + esc(state.from) + '"></label><label>To<input type="date" id="bd-to" value="' + esc(state.to) + '"></label>' + (filtered ? '<button type="button" class="bd-clear" id="bd-clear">Clear search and dates</button>' : '') + '</div>';
    if (!d.rows.length) {
      h += '<div class="bd-empty" style="padding:28px 0">' + (filtered ? 'No requests match. Try fewer words or a wider date range.' : 'No ' + (st === 'all' ? '' : LABEL[st].toLowerCase() + ' ') + 'requests yet.') + '</div>';
    } else {
      h += '<table class="bd-t"><thead><tr><th>Reference</th><th>Client</th><th>Status</th><th>Received</th><th>Town</th><th>Containers</th></tr></thead><tbody>' + d.rows.map(function (r) {
        return '<tr class="bd-row ap-open" tabindex="0" data-id="' + esc(r.id) + '"><td><strong>' + esc(r.reference) + '</strong></td><td>' + esc(r.customer_name) + '</td><td><span class="ap-badge bs-' + esc(r.status) + '">' + esc(LABEL[r.status] || r.status) + '</span></td><td>' + esc(String(r.created_at || '').slice(0, 10)) + '</td><td>' + esc(r.site_town) + '</td><td>' + (r.n_cont || '') + '</td></tr>';
      }).join('') + '</tbody></table>';
      var from = (d.page - 1) * d.per + 1, to = from + d.rows.length - 1;
      h += '<div class="bd-pager"><span>Showing ' + from + '–' + to + ' of ' + d.total + '</span><span class="btns"><button type="button" data-p="' + (d.page - 1) + '"' + (d.page <= 1 ? ' disabled' : '') + '>Previous</button>' + pages(d.page, d.pages) + '<button type="button" data-p="' + (d.page + 1) + '"' + (d.page >= d.pages ? ' disabled' : '') + '>Next</button></span></div>';
    }
    VIEW.innerHTML = h; bindOpen();
    [].forEach.call(VIEW.querySelectorAll('tr.bd-row'), function (tr) { tr.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); open(tr.getAttribute('data-id')); } }); });
    [].forEach.call(VIEW.querySelectorAll('[data-p]'), function (b) { b.onclick = function () { state.page = +b.getAttribute('data-p'); load(); window.scrollTo && VIEW.scrollIntoView && VIEW.scrollIntoView({block: 'start'}); }; });
    var f = document.getElementById('bd-from'), t = document.getElementById('bd-to'), c = document.getElementById('bd-clear');
    f.onchange = function () { state.from = f.value; state.page = 1; load(); }; t.onchange = function () { state.to = t.value; state.page = 1; load(); };
    if (c) { c.onclick = function () { Q.value = ''; state.from = state.to = ''; state.page = 1; if (state.auto) { state.tab = 'board'; state.auto = false; markTab(); } load(); }; }
  }
  function markTab() { [].forEach.call(TABS.querySelectorAll('.bd-tab'), function (b) { b.setAttribute('aria-selected', b.getAttribute('data-tab') === state.tab ? 'true' : 'false'); }); }
  function load() {
    var my = ++seq; say('');
    var req = state.tab === 'board'
      ? get(API + '?board=1').then(function (b) { if (my === seq) { b0 = b; drawBoard(b); } })
      : get(API + '?list=1&status=' + encodeURIComponent(state.tab) + '&q=' + encodeURIComponent(Q.value.trim()) + '&page=' + state.page + '&per=25&from=' + encodeURIComponent(state.from) + '&to=' + encodeURIComponent(state.to)).then(function (d) { if (my === seq) { state.page = d.page; drawList(d); } });
    // the tab counts always come from the same server, so they stay right whichever tab is open
    if (state.tab !== 'board') { get(API + '?board=1').then(function (b) { if (my === seq) { setCounts(b.counts); } }).catch(function () {}); }
    return req.catch(function (e) { if (my === seq) { say(e.message, true); VIEW.innerHTML = ''; } });
  }
  TABS.addEventListener('click', function (ev) { var b = ev.target.closest('.bd-tab'); if (!b) { return; } state.tab = b.getAttribute('data-tab'); state.page = 1; state.auto = false; markTab(); load(); });
  TABS.addEventListener('keydown', function (ev) {
    if (ev.key !== 'ArrowRight' && ev.key !== 'ArrowLeft') { return; }
    var all = [].slice.call(TABS.querySelectorAll('.bd-tab')), i = all.indexOf(document.activeElement); if (i < 0) { return; }
    var n = all[(i + (ev.key === 'ArrowRight' ? 1 : all.length - 1)) % all.length]; n.focus(); n.click();
  });
  // searching always looks through every request, so a typed search moves to "All requests" and clearing it returns to where the person was
  Q.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(function () {
      var has = Q.value.trim() !== '';
      if (has && state.tab === 'board') { state.tab = 'all'; state.auto = true; markTab(); }
      else if (!has && state.auto) { state.tab = 'board'; state.auto = false; markTab(); }
      state.page = 1; load();
    }, 300);
  });
  load();
})();
</script>
