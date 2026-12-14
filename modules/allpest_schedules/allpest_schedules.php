<?php
declare(strict_types=1);
/** Treatment schedules, loaded inline in the StudioX shell (sidebar: All Pest > Treatment Schedules). Summary tiles, filters, and add / edit / switch on and off in popups, via api/allpest/schedules.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.schedules')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" hidden></span>
<style>
.ap-scope .sc-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .sc-msg:empty{visibility:hidden}
.ap-scope .sc-tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 14px}
.ap-scope .sc-tile{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
.ap-scope .sc-tile b{display:block;font-size:24px;line-height:1.2}.ap-scope .sc-tile span{font-size:13px;color:#475569}
.ap-scope .sc-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}
.ap-scope .sc-top h2{margin:0}
.ap-scope .sc-help{margin:0 0 12px;padding:10px 14px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
.ap-scope .sc-help summary{cursor:pointer;font-weight:600}
.ap-scope .sc-help ul{margin:8px 0 0;padding-left:20px}
.ap-scope .sc-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ap-scope .sc-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .sc-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .sc-find{margin:0 0 12px}.ap-scope .sc-find input{width:100%;box-sizing:border-box}
.ap-scope .sc-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700;white-space:nowrap}
.ap-scope .sc-acts{white-space:nowrap}.ap-scope .sc-acts .ap-btn{padding:6px 10px;font-size:13px;min-height:0;margin:0 2px 2px 0}
.ap-scope .sc-num{text-align:right;font-variant-numeric:tabular-nums}
.ap-scope .sc-sub{display:block;font-size:12px;color:#64748b;font-weight:400}
.ap-scope .sc-form .ap-field input,.ap-scope .sc-form .ap-field select,.ap-scope .sc-form .ap-field textarea{width:100%;box-sizing:border-box}
@media(max-width:720px){.ap-scope .sc-tiles{grid-template-columns:1fr 1fr}.ap-scope .sc-tile b{font-size:20px}.ap-scope input,.ap-scope select,.ap-scope textarea{font-size:16px}}
</style>
<div class="ap-scope">
  <h1>Treatment schedules</h1>
  <details class="sc-help"><summary>What is a schedule?</summary>
    <p>A schedule is a recipe for one kind of fumigation: how much methyl bromide per cubic metre, for how many hours, and the rules that go with it. The technician picks a schedule when a treatment is planned, and the dose, exposure time and rules come from it.</p>
    <ul>
      <li><strong>Dose rate</strong> is grams of gas per cubic metre. <strong>Exposure</strong> is how many hours the load stays gassed.</li>
      <li><strong>Minimum temperature</strong> is the coldest the commodity may be for this schedule.</li>
      <li><strong>Retention class</strong> is the gas retention the schedule must reach: standard 70%, or 80% for Table 5 schedules.</li>
      <li><strong>Switch off</strong> a schedule you no longer use. Past treatments keep it, and it stops being offered for new ones.</li>
    </ul></details>
  <p id="msg" class="ap-muted sc-msg" role="status" aria-live="polite"></p>
  <div class="sc-tiles" id="tiles"></div>
  <div class="ap-card">
    <div class="sc-top"><h2>Schedules</h2><button class="ap-btn" id="n_go" type="button">+ New schedule</button></div>
    <div class="sc-chips" id="sc-chips" role="group" aria-label="Filter schedules"></div>
    <div class="sc-find"><input id="q" type="search" placeholder="Search schedules" aria-label="Search schedules"></div>
    <div id="sc-list">Loading…</div>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/schedules.php', msg = document.getElementById('msg'), box = document.getElementById('sc-list'), chips = document.getElementById('sc-chips'), rows = [], filt = 'all', term = '';
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function n(v) { var x = parseFloat(v); return isNaN(x) ? '' : String(Math.round(x * 100) / 100); }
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
  var TYPE = {general: ['General', '#e0ecff', '#1e3a8a'], perishable: ['Perishable', '#fde8f3', '#831843']};
  function on(r) { return String(r.active) !== '0'; }
  function drawTiles() {
    var a = rows.filter(on).length, g = rows.filter(function (r) { return on(r) && r.treatment_type === 'general'; }).length, p = rows.filter(function (r) { return on(r) && r.treatment_type === 'perishable'; }).length;
    document.getElementById('tiles').innerHTML = [[rows.length, 'Schedules'], [a, 'In use'], [g, 'General, in use'], [p, 'Perishable, in use']].map(function (t) { return '<div class="sc-tile"><b>' + t[0] + '</b><span>' + t[1] + '</span></div>'; }).join('');
    var d = [['all', 'All (' + rows.length + ')'], ['general', 'General'], ['perishable', 'Perishable'], ['off', 'Switched off (' + (rows.length - a) + ')']];
    chips.innerHTML = d.map(function (x) { return '<button type="button" data-f="' + x[0] + '" aria-pressed="' + (filt === x[0]) + '">' + esc(x[1]) + '</button>'; }).join('');
  }
  function draw() {
    drawTiles();
    var t = term.toLowerCase(), list = rows.filter(function (r) {
      if (filt === 'off') { if (on(r)) { return false; } } else if (filt !== 'all' && r.treatment_type !== filt) { return false; }
      return !t || (r.name + ' ' + (r.notes || '')).toLowerCase().indexOf(t) >= 0;
    });
    if (!rows.length) { box.innerHTML = '<p class="ap-muted">No schedules yet. Press New schedule.</p>'; return; }
    if (!list.length) { box.innerHTML = '<p class="ap-muted">Nothing matches.</p>'; return; }
    box.innerHTML = '<table class="ap-table"><tr><th>Schedule</th><th>Type</th><th class="sc-num">Dose g/m3</th><th class="sc-num">Hours</th><th class="sc-num">Min temp</th><th>Rules</th><th>Status</th><th></th></tr>' + list.map(function (r) {
      var ty = TYPE[r.treatment_type] || ['' + r.treatment_type, '#eef2ee', '#475569'], rules = [(r.retention_class === 'eighty' ? '80% retention' : '70% retention'), (String(r.compensation_allowed) === '1' ? 'compensation allowed' : 'no compensation'), (String(r.topups_allowed) === '1' ? 'top-ups allowed' : 'no top-ups')];
      return '<tr><td><strong>' + esc(r.name) + '</strong>' + (r.notes ? '<span class="sc-sub">' + esc(r.notes) + '</span>' : '') + '</td><td><span class="sc-pill" style="background:' + ty[1] + ';color:' + ty[2] + '">' + esc(ty[0]) + '</span></td><td class="sc-num">' + esc(n(r.dose_rate)) + '</td><td class="sc-num">' + esc(n(r.exposure_hours)) + '</td><td class="sc-num">' + esc(n(r.min_temp_c)) + ' °C</td><td><span class="sc-sub">' + esc(rules.join(', ')) + '</span></td>' +
        '<td><span class="sc-pill" style="background:' + (on(r) ? '#e3f5e8;color:#14532d' : '#eef2ee;color:#475569') + '">' + (on(r) ? 'In use' : 'Switched off') + '</span></td>' +
        '<td class="sc-acts"><button type="button" class="ap-btn" data-act="edit" data-id="' + esc(r.id) + '">Edit</button><button type="button" class="ap-btn alt" data-act="toggle" data-id="' + esc(r.id) + '">' + (on(r) ? 'Switch off' : 'Switch on') + '</button></td></tr>';
    }).join('') + '</table>';
    if (window.ApCards) { window.ApCards.scan(); }
  }
  function load() {
    return fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) { if (!Array.isArray(d)) { throw new Error('bad'); } rows = d; draw(); }).catch(function () { say('Could not load the schedules.', true); });
  }
  function payload(r) {
    return {id: r.id || '', name: r.name, treatment_type: r.treatment_type, dose_rate: r.dose_rate, exposure_hours: r.exposure_hours, min_temp_c: r.min_temp_c, retention_class: r.retention_class || 'standard',
      compensation_allowed: String(r.compensation_allowed) === '1' ? '1' : '', topups_allowed: String(r.topups_allowed) === '1' ? '1' : '', active: on(r) ? '1' : '', notes: r.notes || ''};
  }
  function sel(id, label, opts, cur) {
    return '<label class="ap-field"><span>' + label + '</span><select id="' + id + '" name="' + id + '">' + opts.map(function (o) { return '<option value="' + o[0] + '"' + (String(cur) === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select></label>';
  }
  function edit(r) {
    var x = r || {treatment_type: 'general', min_temp_c: 21, retention_class: 'standard', compensation_allowed: 0, topups_allowed: 1, active: 1}, yn = [['1', 'Yes'], ['0', 'No']];
    modal({title: r ? 'Edit ' + r.name : 'New schedule', saveLabel: r ? 'Save' : 'Add',
      body: '<div class="sc-form"><label class="ap-field"><span>Schedule name</span><input id="m_name" maxlength="150" value="' + esc(x.name || '') + '" placeholder="e.g. General 48 g/m3 24h"></label>' +
        '<div class="ap-grid">' + sel('treatment_type', 'Type', [['general', 'General'], ['perishable', 'Perishable']], x.treatment_type) + '<label class="ap-field"><span>Dose rate (g/m3)</span><input id="m_dose" inputmode="decimal" value="' + esc(n(x.dose_rate)) + '"></label><label class="ap-field"><span>Exposure (hours)</span><input id="m_hours" inputmode="decimal" value="' + esc(n(x.exposure_hours)) + '"></label></div>' +
        '<div class="ap-grid"><label class="ap-field"><span>Minimum temperature (C)</span><input id="m_min" inputmode="decimal" value="' + esc(n(x.min_temp_c)) + '"></label>' + sel('retention_class', 'Retention class', [['standard', '70% standard'], ['eighty', '80% (Table 5)']], x.retention_class) + '</div>' +
        '<div class="ap-grid">' + sel('compensation_allowed', 'Dose compensation allowed', [['0', 'No'], ['1', 'Yes']], String(x.compensation_allowed) === '1' ? '1' : '0') + sel('topups_allowed', 'Top-ups allowed', yn, String(x.topups_allowed) === '1' ? '1' : '0') + sel('active', 'In use', yn, on(x) ? '1' : '0') + '</div>' +
        '<label class="ap-field"><span>Notes</span><textarea id="m_notes" rows="2">' + esc(x.notes || '') + '</textarea></label></div>',
      onSave: function (m) {
        var g = function (id) { return m.el.querySelector(id).value.trim(); };
        return post({id: r ? r.id : '', name: g('#m_name'), treatment_type: g('#treatment_type'), dose_rate: g('#m_dose'), exposure_hours: g('#m_hours'), min_temp_c: g('#m_min'), retention_class: g('#retention_class'),
          compensation_allowed: g('#compensation_allowed') === '1' ? '1' : '', topups_allowed: g('#topups_allowed') === '1' ? '1' : '', active: g('#active') === '1' ? '1' : '', notes: g('#m_notes')}).then(function () { say(r ? 'Saved.' : 'Schedule added.'); load(); });
      }}).then(function (m) { if (m) { m.el.querySelector('#m_name').focus(); } });
  }
  function toggle(r) {
    var p = payload(r); p.active = on(r) ? '' : '1';
    post(p).then(function () { say(r.name + (on(r) ? ' switched off. It is no longer offered for new treatments.' : ' switched on.')); load(); }).catch(function (e) { say(e.message, true); });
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
