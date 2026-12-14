<?php
declare(strict_types=1);
/** Supervising officers, loaded inline in the StudioX shell (sidebar: All Pest > Supervising Officers). Summary tiles, filters, and add / edit / switch on and off in popups, via api/allpest/officers.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.officers')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" hidden></span>
<style>
.ap-scope .of-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .of-msg:empty{visibility:hidden}
.ap-scope .of-tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 14px}
.ap-scope .of-tile{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
.ap-scope .of-tile b{display:block;font-size:24px;line-height:1.2}.ap-scope .of-tile span{font-size:13px;color:#475569}
.ap-scope .of-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}
.ap-scope .of-top h2{margin:0}
.ap-scope .of-help{margin:0 0 12px;padding:10px 14px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
.ap-scope .of-help summary{cursor:pointer;font-weight:600}
.ap-scope .of-help ul{margin:8px 0 0;padding-left:20px}
.ap-scope .of-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ap-scope .of-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .of-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .of-find{margin:0 0 12px}.ap-scope .of-find input{width:100%;box-sizing:border-box}
.ap-scope .of-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700;white-space:nowrap}
.ap-scope .of-acts{white-space:nowrap}.ap-scope .of-acts .ap-btn{padding:6px 10px;font-size:13px;min-height:0;margin:0 2px 2px 0}
.ap-scope .of-num{text-align:right;font-variant-numeric:tabular-nums}
.ap-scope .of-sub{display:block;font-size:12px;color:#64748b;font-weight:400}
.ap-scope .of-form .ap-field input,.ap-scope .of-form .ap-field select,.ap-scope .of-form .ap-field textarea{width:100%;box-sizing:border-box}
@media(max-width:720px){.ap-scope .of-tiles{grid-template-columns:1fr 1fr}.ap-scope .of-tile b{font-size:20px}.ap-scope input,.ap-scope select,.ap-scope textarea{font-size:16px}}
</style>
<div class="ap-scope">
  <h1>Supervising officers</h1>
  <details class="of-help"><summary>What is a supervising officer?</summary>
    <p>A supervising officer is the biosecurity officer who signs off a treatment. They sign on the tablet or from a private link, and need no StudioX account.</p>
    <ul>
      <li><strong>Email</strong> is where the signing link is sent. Without one, the technician types it in each time.</li>
      <li><strong>Switch off</strong> an officer who has left or moved. Past treatments keep their name, and they stop being offered for new ones.</li>
    </ul></details>
  <p id="msg" class="ap-muted of-msg" role="status" aria-live="polite"></p>
  <div class="of-tiles" id="tiles"></div>
  <div class="ap-card">
    <div class="of-top"><h2>Officers</h2><button class="ap-btn" id="n_go" type="button">+ New officer</button></div>
    <div class="of-chips" id="of-chips" role="group" aria-label="Filter officers"></div>
    <div class="of-find"><input id="q" type="search" placeholder="Search officers" aria-label="Search officers"></div>
    <div id="of-list">Loading…</div>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/officers.php', msg = document.getElementById('msg'), box = document.getElementById('of-list'), chips = document.getElementById('of-chips'), rows = [], filt = 'all', term = '';
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function post(data) {
    return fetch(api, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  window.apLoadModal = window.apLoadModal || function () {
    return window.ApModal ? Promise.resolve() : new Promise(function (res, rej) {
      var s = document.createElement('script'), v = document.getElementById('apv'); s.src = 'assets/js/allpest/modal.js?v=' + (v ? v.getAttribute('data-v') : ''); s.onload = res; s.onerror = rej; document.head.appendChild(s);
    });
  };
  function modal(opts) { return window.apLoadModal().then(function () { return window.ApModal.open(opts); }, function () { say('Could not open the window. Reload the page.', true); }); }
  function item(id) { return rows.filter(function (r) { return r.id === id; })[0]; }
  function on(r) { return r.status === 'active'; }
  function noMail(r) { return !String(r.email || '').trim(); }
  function drawTiles(c) {
    document.getElementById('tiles').innerHTML = [[c.total, 'Officers'], [c.active, 'Active'], [c.inactive, 'Switched off'], [c.no_email, 'Active, no email']].map(function (t) { return '<div class="of-tile"><b>' + t[0] + '</b><span>' + t[1] + '</span></div>'; }).join('');
    var d = [['all', 'All (' + c.total + ')'], ['active', 'Active'], ['noemail', 'No email (' + c.no_email + ')'], ['off', 'Switched off (' + c.inactive + ')']];
    chips.innerHTML = d.map(function (x) { return '<button type="button" data-f="' + x[0] + '" aria-pressed="' + (filt === x[0]) + '">' + esc(x[1]) + '</button>'; }).join('');
  }
  var counts = {total: 0, active: 0, inactive: 0, no_email: 0};
  function draw() {
    drawTiles(counts);
    var t = term.toLowerCase(), list = rows.filter(function (r) {
      if (filt === 'off' && on(r)) { return false; }
      if (filt === 'active' && !on(r)) { return false; }
      if (filt === 'noemail' && !(on(r) && noMail(r))) { return false; }
      return !t || ((r.full_name || '') + ' ' + (r.designation || '') + ' ' + (r.email || '')).toLowerCase().indexOf(t) >= 0;
    });
    if (!rows.length) { box.innerHTML = '<p class="ap-muted">No officers yet. Press New officer.</p>'; return; }
    if (!list.length) { box.innerHTML = '<p class="ap-muted">Nothing matches.</p>'; return; }
    box.innerHTML = '<table class="ap-table"><tr><th>Officer</th><th>Email</th><th class="of-num">Treatments</th><th>Status</th><th></th></tr>' + list.map(function (r) {
      return '<tr><td><strong>' + esc(r.full_name) + '</strong>' + (r.designation ? '<span class="of-sub">' + esc(r.designation) + '</span>' : '') + '</td>' +
        '<td>' + (noMail(r) ? '<span class="of-pill" style="background:#fff4d6;color:#7a4b00">No email</span>' : esc(r.email)) + '</td><td class="of-num">' + esc(r.treatments) + '</td>' +
        '<td><span class="of-pill" style="background:' + (on(r) ? '#e3f5e8;color:#14532d' : '#eef2ee;color:#475569') + '">' + (on(r) ? 'Active' : 'Switched off') + '</span></td>' +
        '<td class="of-acts"><button type="button" class="ap-btn" data-act="edit" data-id="' + esc(r.id) + '">Edit</button><button type="button" class="ap-btn alt" data-act="toggle" data-id="' + esc(r.id) + '">' + (on(r) ? 'Switch off' : 'Switch on') + '</button></td></tr>';
    }).join('') + '</table>';
  }
  function load() {
    return fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) { if (!d || !Array.isArray(d.items)) { throw new Error('bad'); } rows = d.items; counts = d.counts; draw(); }).catch(function () { say('Could not load the officers.', true); });
  }
  function payload(r) { return {id: r.id || '', full_name: r.full_name, designation: r.designation || '', email: r.email || '', status: r.status}; }
  function edit(r) {
    var x = r || {status: 'active'};
    modal({title: r ? 'Edit ' + r.full_name : 'New officer', saveLabel: r ? 'Save' : 'Add',
      body: '<div class="of-form"><label class="ap-field"><span>Full name</span><input id="m_name" maxlength="150" value="' + esc(x.full_name || '') + '"></label>' +
        '<div class="ap-grid"><label class="ap-field"><span>Designation</span><input id="m_des" maxlength="150" value="' + esc(x.designation || '') + '" placeholder="e.g. Senior Biosecurity Officer"></label>' +
        '<label class="ap-field"><span>Email (for signing links)</span><input id="m_mail" type="email" maxlength="200" value="' + esc(x.email || '') + '"></label>' +
        '<label class="ap-field"><span>Status</span><select id="m_status"><option value="active"' + (on(x) ? ' selected' : '') + '>Active</option><option value="inactive"' + (on(x) ? '' : ' selected') + '>Switched off</option></select></label></div></div>',
      onSave: function (m) {
        var g = function (id) { return m.el.querySelector(id).value.trim(); };
        return post({id: r ? r.id : '', full_name: g('#m_name'), designation: g('#m_des'), email: g('#m_mail'), status: g('#m_status')}).then(function () { say(r ? 'Saved.' : 'Officer added.'); load(); });
      }}).then(function (m) { if (m) { m.el.querySelector('#m_name').focus(); } });
  }
  function toggle(r) {
    var p = payload(r); p.status = on(r) ? 'inactive' : 'active';
    post(p).then(function () { say(r.full_name + (on(r) ? ' switched off. They are no longer offered for new treatments.' : ' switched on.')); load(); }).catch(function (e) { say(e.message, true); });
  }
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]'); if (!b) { return; }
    var r = item(b.dataset.id); if (!r) { return; }
    ({edit: edit, toggle: toggle})[b.dataset.act](r);
  });
  chips.addEventListener('click', function (ev) { var b = ev.target.closest('[data-f]'); if (b) { filt = b.dataset.f; draw(); } });
  document.getElementById('q').addEventListener('input', function (ev) { term = ev.target.value; draw(); });
  document.getElementById('n_go').addEventListener('click', function () { edit(null); });
  load();
})();
</script>
