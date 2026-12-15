<?php
declare(strict_types=1);
/**
 * Record of fumigation, laid out as the methodology v3.0 template (sections A to E), loaded inline in the StudioX shell
 * (sidebar: All Pest > Record of Fumigation). Sections B and C take the facts the template asks for, perishable records get the
 * section D temperature table. Gas readings, dosing, top-up, TLV and signing stay in the Treatment Workspace. Printable.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
$uid = (string)($_SESSION['nu_user_id'] ?? '');
$perPageNow = 10;
try { foreach (['ApId', 'ApDb', 'ApSettings', 'ApUploads', 'ApPhotoPdf'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; } $perPageNow = ApPhotoPdf::configured(); } catch (Throwable $e) { $perPageNow = 10; }
if (!ApAccess::can($uid, 'admin.pages') && !ApAccess::can($uid, 'treatment.record')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
// An admin's page load adds any sidebar entries or reports that a newer version brought (the menu shows them after a reload).
if (ApAccess::can($uid, 'admin.settings')) {
    try {
        foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApDashboard', 'ApForms'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }
        $db = NuDatabase::getInstance();
        ApSchema::ensure($db);
        ApDb::set($db);
        if (ApForms::needsProvision($db, (int)ProjectContext::getId())) { ApForms::provision($db, (int)ProjectContext::getId(), null); }
    } catch (Throwable $e) { error_log('[allpest auto provision] ' . $e->getMessage()); }
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<style>
.ap-scope .rof table{width:100%;border-collapse:collapse;margin:0 0 12px}.ap-scope .rof td,.ap-scope .rof th{border:1px solid #94a3b8;padding:5px 7px;vertical-align:top;font-size:13px}
.ap-scope .rof th.sec{background:#e2e8f0;text-align:left}.ap-scope .rof .lbl{color:#475569;font-size:11px;display:block}.ap-scope .rof input,.ap-scope .rof select,.ap-scope .rof textarea{width:100%;box-sizing:border-box}
.ap-scope .rof input[type=checkbox],.ap-scope .rof input[type=radio]{width:auto}.ap-scope .rof .ro{background:#f8fafc}
.ap-scope .rl-top{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 8px}
.ap-scope .rl-filters{display:grid;grid-template-columns:repeat(5,1fr);gap:0 12px}.ap-scope .rl-q{grid-column:span 2}
.ap-scope .rl-chips{display:flex;gap:6px;overflow-x:auto;padding:4px 0 8px;margin:4px 0}
.ap-scope .rl-chip{flex:0 0 auto;padding:5px 12px;border-radius:999px;border:1px solid #9fb0a5;background:#fff;cursor:pointer;font:inherit;white-space:nowrap}
.ap-scope .rl-chip.on{background:#1f6f43;color:#fff;border-color:#1f6f43}.ap-scope .rl-chip b{margin-left:5px}
.ap-scope table.rl{width:100%;border-collapse:collapse}.ap-scope table.rl th{text-align:left;padding:6px 8px;border-bottom:2px solid #cbd5e1;font-size:13px;white-space:nowrap}
.ap-scope table.rl th[data-s]{cursor:pointer}.ap-scope table.rl td{padding:7px 8px;border-bottom:1px solid #e2e8f0;vertical-align:top}
.ap-scope table.rl .acts{white-space:nowrap;text-align:right}.ap-scope table.rl .acts .ap-btn{padding:4px 10px;font-size:13px}
.ap-scope .ap-badge.st-planned{background:#e2e8f0}.ap-scope .ap-badge.st-prechecked{background:#e0e7ff}.ap-scope .ap-badge.st-dosed{background:#fde1c8}.ap-scope .ap-badge.st-exposure{background:#fff1c9}
.ap-scope .ap-badge.st-ventilating{background:#cffafe}.ap-scope .ap-badge.st-failed{background:#fee2e2;color:#991b1b}.ap-scope .ap-badge.st-closed{background:#dcfce7;color:#166534}
.ap-scope .ap-badge.ty-perishable{background:#fce7f3;color:#9d174d}.ap-scope .ap-badge.ty-general{background:#f1f5f9;color:#475569}
.ap-scope .rl-pager{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:10px}.ap-scope .rl-nums{display:inline-flex;gap:4px;flex-wrap:wrap}
.ap-scope .rl-nums button{min-width:34px;padding:5px 8px;border:1px solid #9fb0a5;border-radius:6px;background:#fff;cursor:pointer;font:inherit}.ap-scope .rl-nums button.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
@media(max-width:720px){
 .ap-scope .rl-filters{grid-template-columns:1fr 1fr}.ap-scope .rl-q{grid-column:1/-1}
 .ap-scope .rl-filters input,.ap-scope .rl-filters select{font-size:16px}
 .ap-scope table.rl,.ap-scope table.rl tbody,.ap-scope table.rl tr,.ap-scope table.rl td{display:block;width:100%;box-sizing:border-box}
 .ap-scope table.rl tr.h{display:none}
 .ap-scope table.rl tr.r{border:1px solid #cbd5e1;border-radius:10px;margin:0 0 10px;padding:8px 10px;background:#fff}
 .ap-scope table.rl td{border:0;padding:2px 0;display:flex;justify-content:space-between;gap:12px;text-align:right}
 .ap-scope table.rl td::before{content:attr(data-l);color:#64748b;font-size:12px;text-align:left;flex:0 0 38%}
 .ap-scope table.rl td.ttl{font-size:1.05rem;text-align:left}.ap-scope table.rl td.ttl::before{content:none}
 .ap-scope table.rl .acts{justify-content:flex-start;gap:8px;padding-top:6px}.ap-scope table.rl .acts::before{content:none}
 .ap-scope table.rl .acts .ap-btn{flex:1;text-align:center;padding:9px 10px;font-size:15px}
 .ap-scope .rl-nums{display:none}.ap-scope .rl-pager .ap-btn{flex:1}.ap-scope .rl-pager .ap-muted{flex:1 0 100%;text-align:center}
}
@media print{.ap-scope .noprint{display:none!important}.ap-scope table.ap-folded tr:not(:first-child){display:table-row!important}}
</style>
<div class="ap-scope">
  <h1>Record of fumigation</h1>
  <div class="ap-card noprint" id="pick">
    <div class="rl-top"><button class="ap-btn" id="newbtn" type="button">+ New fumigation</button><span id="rltotal" class="ap-muted"></span></div>
    <div class="rl-filters">
      <label class="ap-field rl-q"><span>Search</span><input id="q" type="search" placeholder="Reference, client, site, container or commodity"></label>
      <label class="ap-field"><span>Type</span><select id="tyf"><option value="">All types</option><option value="general">Non-perishable</option><option value="perishable">Perishable</option></select></label>
      <label class="ap-field"><span>Country of origin</span><select id="cof"><option value="">Any origin</option></select></label>
      <label class="ap-field"><span>Destination country</span><select id="cdf"><option value="">Any destination</option></select></label>
      <label class="ap-field"><span>From</span><input id="df" type="date"></label>
      <label class="ap-field"><span>To</span><input id="dt" type="date"></label>
      <label class="ap-field"><span>Sort by</span><select id="srt"><option value="">Newest first</option><option value="start_asc">Oldest first</option><option value="client_asc">Client A–Z</option><option value="client_desc">Client Z–A</option><option value="ref_desc">Reference (high to low)</option><option value="ref_asc">Reference (low to high)</option></select></label>
      <label class="ap-field"><span>Per page</span><select id="pgsz"><option>10</option><option selected>15</option><option>25</option><option>50</option></select></label>
    </div>
    <input type="hidden" id="stf" value="">
    <div class="rl-chips" id="chips" role="group" aria-label="Filter by status"></div>
    <div id="mine">Loading…</div>
    <div class="rl-pager"><button class="ap-btn alt" id="pgprev" type="button">&larr; Previous</button><span id="pgnums" class="rl-nums"></span><button class="ap-btn alt" id="pgnext" type="button">Next &rarr;</button><span id="pginfo" class="ap-muted"></span></div>
  </div>
  <div id="newwrap" hidden>
    <div id="newform" hidden>
      <p class="ap-muted" id="needs"></p>
      <label class="ap-field"><span>Client name</span><input id="n_name"></label>
      <label class="ap-field"><span>Client email (optional)</span><input id="n_email" type="email"></label>
      <label class="ap-field"><span>Client address</span><input id="n_addr"></label>
      <label class="ap-field"><span>Town / city (used for the automatic forecast)</span><select id="n_town"><option value="">Choose</option><option>Ba</option><option>Korovou</option><option>Labasa</option><option>Lami</option><option>Lautoka</option><option>Levuka</option><option>Nadi</option><option>Nausori</option><option>Navua</option><option>Pacific Harbour</option><option>Rakiraki</option><option>Savusavu</option><option>Seaqaqa</option><option>Sigatoka</option><option>Suva</option><option>Taveuni</option><option>Tavua</option><option>Vatukoula</option></select></label>
      <label class="ap-field"><span>Place of fumigation (site address)</span><input id="n_site"></label>
      <label class="ap-field"><span>Container numbers (one per line)</span><textarea id="n_cont" rows="3"></textarea></label>
      <label class="ap-field"><span>Record type</span><select id="n_type"><option value="general">Non-perishable</option><option value="perishable">Perishable</option></select></label>
      <label class="ap-field"><span>Treatment schedule</span><select id="n_sched"></select></label>
      <label class="ap-field"><span>Fumigator in charge</span><select id="n_tech"></select></label>
      <label class="ap-field"><span>Supervising officer</span><select id="n_off"></select></label>
      <label class="ap-field"><span>Planned start</span><input id="n_start" type="datetime-local"></label>
      <label class="ap-field"><span>Enclosure</span><select id="n_enc"><option value="container">Un-sheeted container(s)</option><option value="container_stack">Stack of containers under sheet</option><option value="sheeted">Sheeted enclosure</option><option value="chamber">Fumigation chamber</option><option value="other">Other</option></select></label>
      <label class="ap-field"><span>Temperature</span><select id="n_fum"><option value="ambient">Ambient</option><option value="controlled">Controlled</option></select></label>
      <button class="ap-btn" id="n_go">Create record</button>
    </div>
  </div>
  <p id="msg" class="ap-muted noprint"></p>
  <p class="noprint" id="bar" hidden><button class="ap-btn alt" id="b_back" type="button">&larr; All records / start a new record</button></p>
  <div id="doc" class="rof" hidden></div>
</div>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" data-per="<?php echo (int)$perPageNow; ?>" hidden></span>
<script>
window.AP_PERPAGE = +((document.getElementById('apv') || {getAttribute: function () { return 10; }}).getAttribute('data-per')) || 10;
window.apLoadReadingLibs = function () {
  window.AP_API = 'api/allpest/';
  var v = document.getElementById('apv'), ver = v ? v.getAttribute('data-v') : '';
  function one(f) { return new Promise(function (res, rej) { var s = document.createElement('script'); s.async = false; s.src = 'assets/js/allpest/' + f + '?v=' + ver; s.onload = res; s.onerror = rej; document.head.appendChild(s); }); }
  return (window.ApCompress ? Promise.resolve() : one('compress.js')).then(function () { return window.ApQueue ? null : one('queue.js'); }).then(function () { return window.ApUpload ? null : one('upload.js'); });
};
window.apLoadSignPad = function () {
  var v = document.getElementById('apv'), ver = v ? v.getAttribute('data-v') : '';
  return window.ApSignPad ? Promise.resolve() : new Promise(function (res, rej) { var s = document.createElement('script'); s.src = 'assets/js/allpest/signpad.js?v=' + ver; s.onload = res; s.onerror = rej; document.head.appendChild(s); });
};
window.apLoadModal = function () {
  return window.ApModal ? Promise.resolve() : new Promise(function (res, rej) {
    var s = document.createElement('script'); var v = document.getElementById('apv'); s.src = 'assets/js/allpest/modal.js?v=' + (v ? v.getAttribute('data-v') : ''); s.onload = res; s.onerror = rej; document.head.appendChild(s);
  });
};
</script>
<script>
(function () {
  var TAPI = 'api/allpest/treatments.php', API = 'api/allpest/rof.php', doc = null, tid = null, canNew = false;
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function say(t, bad) { var m = $('msg'); m.textContent = t; m.style.color = bad ? '#b91c1c' : ''; }
  var STAGE = {start_point: 'Start Point', exposure: 'Midpoint', end_exposure: 'End Point'};
  function stageName(x) { return STAGE[x] || v(x); }
  function resBadge(r) { var c = r === 'pass' ? 'eq-ok' : (r === 'fail' ? 'eq-bad' : (r === 'partial' ? '' : '')); return '<span class="ap-badge ' + c + '"' + (r === 'partial' ? ' style="background:#f59e0b;color:#fff"' : '') + '>' + (r ? esc(r) : 'pending') + '</span>'; }
  function whenD(d) { return d.toLocaleString(); }
  function when(s) { return s ? new Date(String(s).replace(' ', 'T') + 'Z').toLocaleString() : ''; }
  function v(x) { return x == null ? '' : esc(x); }
  // Equilibrium: green at or below 15 %, red above it.
  function eqBadge(pct) { if (pct == null || pct === '' || !isFinite(Number(pct))) { return ''; } var n = Number(pct); return '<span class="ap-badge ' + (n <= 15 ? 'eq-ok' : 'eq-bad') + '">' + n.toFixed(1) + '%' + (n <= 15 ? ' met' : ' not met') + '</span>'; }
  function lbl(l, inner) { return '<td><span class="lbl">' + l + '</span>' + inner + '</td>'; }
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
    function post(data) {
    return fetch(API, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  function load(id) {
    tid = id;
    return fetch(API + '?id=' + encodeURIComponent(id), {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not found'); } return j; }); })
      .then(function (d) { doc = d; render(); }).catch(function (e) { say(e.message, true); });
  }
  var FOLDED = {};   // which sections are minimised, kept while the record is open
  var EDIT_ATTR = {B: 'data-edit="B"', C: 'data-edit="C"', D: 'data-edit="D"', R: 'data-edit="R"', T: 'data-edit="T"', V: 'data-edit="V"', S: 'data-edit="S"', O: 'data-edit="O"', X: 'data-edit="X"', P: 'data-edit="P"', K: 'data-edit="K"'};
  var LISTS = {countries: [], movement: [], purpose: []};
  function loadLists() {
    return fetch('api/allpest/lookups_public.php').then(function (r) { return r.json(); }).then(function (j) { LISTS = {countries: j.countries || [], movement: j.movement || [], purpose: j.purpose || []}; }).catch(function () {});
  }
  // A dropdown fed from the lists. A value already on the record that is not in the list stays selectable so nothing is lost.
  function listSelect(id, items, val) {
    var seen = false, o = '<option value="">Select…</option>' + items.map(function (it) {
      var code = typeof it === 'string' ? it : it.code, label = typeof it === 'string' ? it : it.label; if (code === val) { seen = true; }
      return '<option value="' + esc(code) + '"' + (code === val ? ' selected' : '') + '>' + esc(label) + '</option>';
    }).join('');
    if (val && !seen) { o += '<option value="' + esc(val) + '" selected>' + esc(val) + '</option>'; }
    return '<select id="' + id + '">' + o + '</select>';
  }
  function countrySelect(id, val) { return listSelect(id, LISTS.countries, val || ''); }
  function box(on, t) { return (on ? '☒ ' : '☐ ') + esc(t); }
  function radio(n) { var el = document.querySelector('input[name="' + n + '"]:checked'); return el ? el.value : ''; }
  function yn(name, val) {
    return '<label class="ap-choice"><input type="radio" name="' + name + '" value="1"' + (val === 1 ? ' checked' : '') + '> Yes</label> <label class="ap-choice"><input type="radio" name="' + name + '" value="0"' + (val === 0 ? ' checked' : '') + '> No</label>';
  }
  function fld(label, inner) { return '<label class="ap-field"><span>' + label + '</span>' + inner + '</label>'; }
  function val(id) { var el = $(id); return el ? el.value : ''; }

  var encs = {sheeted: 'Sheeted enclosure', chamber: 'Fumigation chamber', container: 'Un-sheeted container(s)', container_stack: 'Stack of containers under sheet', other: 'Other'};
  function render() {
    var d = doc, A = d.A, B = d.B, C = d.C, D = d.D, E = d.E, dis = d.locked, per = d.variant === 'perishable', h = '';
    var edit = function (sec, label) { return dis ? '' : ' <button type="button" class="ap-btn alt noprint" ' + EDIT_ATTR[sec] + '>' + (label || 'Edit') + '</button>'; };
    var targets = {commodity: 'Commodity', container: 'Container', packaging: 'Packaging', other: 'Other'};
    h += '<h2>' + esc(d.title) + '</h2>' + (dis ? '<p class="ap-alert">This record is signed and read-only.</p>' : '<p class="ap-muted noprint">Use the Edit buttons to change a section. Everything stays editable until the record is signed.</p>');
    var stages = ['Pre-check', 'Gas applied', 'Exposure', 'Ventilation', 'Closed', 'Signed'], at = {planned: 1, prechecked: 2, dosed: 3, exposure: 3, ventilating: 4, closed: 6}, sn = d.locked ? 7 : at[d.status];
    if (sn) {
      h += '<ol class="ap-steps noprint" aria-label="Treatment progress">' + stages.map(function (t, i) { var k = i + 1, st = sn > k ? 'done' : (sn === k ? 'now' : 'todo'); return '<li class="' + st + '"' + (st === 'now' ? ' aria-current="step"' : '') + '><span class="dot">' + (st === 'done' ? '&#10003;' : k) + '</span><span class="stl">' + t + '</span></li>'; }).join('') + '</ol>';
    }
    h += '<table><tr><th class="sec" colspan="2"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section A: Fumigator in charge</th></tr><tr>' + lbl('Full name', v(A.full_name)) + lbl('Accreditation number', v(A.accreditation_no)) + '</tr></table>';
    h += '<table><tr><th class="sec" colspan="2"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section B: Job details' + edit('B') + '</th></tr><tr>' + lbl('Treatment provider ID', v(B.provider_id)) + lbl('Client name / details', '<span style="white-space:pre-line">' + v(B.client) + '</span>') + '</tr>' +
      '<tr>' + lbl('Job identification number (this record)', v(B.job_no)) + lbl('Description of consignment', '<span style="white-space:pre-line">' + v(B.description) + '</span>') + '</tr>' +
      '<tr>' + lbl('Street address', v(B.street)) + lbl('Target of fumigation', Object.keys(targets).map(function (k) { return box(B.targets.indexOf(k) >= 0, targets[k] + (k === 'other' && B.target_other ? ': ' + B.target_other : '')); }).join('  ')) + '</tr>' +
      '<tr>' + lbl('Suburb / town / city', v(B.suburb)) + lbl('Country / postcode', v(B.country) + ' ' + v(B.postcode)) + '</tr>' +
      '<tr>' + lbl('Port of loading', v(B.port_of_loading)) + lbl('Order reference', v(B.order_no)) + '</tr>' +
      '<tr><td colspan="2"><span class="lbl">Consignment identification / container numbers</span><table>' + B.containers.map(function (c) {
        return '<tr><td>' + v(c.container_no) + (c.seal_no ? ' (seal ' + v(c.seal_no) + ')' : '') + '</td><td>' + v(c.commodity) + ' ' + v(c.quantity) + '</td><td>' + v(c.origin) + ' → ' + v(c.destination) + '</td><td>' + v(c.movement) + ' ' + v(c.purpose) + '</td></tr>';
      }).join('') + '</table></td></tr></table>';
    h += '<table><tr><th class="sec" colspan="4"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section C: Fumigation details' + edit('C') + (!dis ? ' <button type="button" class="ap-btn noprint" ' + EDIT_ATTR.P + '>Gas applied</button>' : '') + '</th></tr>' +
      '<tr>' + lbl('Specified treatment schedule', v(C.schedule.name)) + lbl('Dose rate (g/m3)', v(C.schedule.dose_rate)) + lbl('Exposure period (hrs)', v(C.schedule.exposure_hours)) + lbl('Temperature (°C)', v(C.schedule.min_temp_c)) + '</tr>' +
      '<tr>' + lbl('Enclosure type', esc(encs[C.enclosure_type] || '') + (C.enclosure_other ? ': ' + v(C.enclosure_other) : '')) + lbl('Length / height / width (m)', v(C.length_m) + ' / ' + v(C.height_m) + ' / ' + v(C.width_m)) + lbl('Total volume (m3)', v(C.volume_m3)) + '<td></td></tr>' +
      '<tr>' + lbl('Was the consignment suitable for fumigation?', C.suitable === 1 ? 'Yes' : (C.suitable === 0 ? 'No' : '')) + lbl('If no, what action?', v(C.remedial_action)) + lbl('Dose rate used (g/m3)', v(C.dose_rate_used)) + lbl('Calculated dose (g)', v(C.calculated_dose_g)) + '</tr>' +
      '<tr>' + lbl('Fumigation type', C.fumigation_type === 'controlled' ? 'Controlled temperature' : 'Ambient temperature') + lbl('Forecast min temp (°C)', v(C.forecast_min_c)) + lbl('Min enclosure temp (°C) if controlled', v(C.min_enclosure_temp_c)) + lbl('Heaters used?', C.heaters_used === 1 ? 'Yes' : (C.heaters_used === 0 ? 'No' : '')) + '</tr>' +
      '<tr>' + lbl('Chloropicrin', C.chloropicrin ? 'Yes, ' + v(C.chloropicrin_pct) + '%' : 'No') + lbl('Amount CH3Br applied (g)', v(C.applied_g)) + lbl('Time applied', when(D.injected_at)) +
        (per ? lbl('Retention rate (%)', v(C.retention_pct)) + lbl('or CT product', v(C.ct_product)) : '<td colspan="2"></td>') + '</tr>' +
      (per ? '<tr>' + lbl('Temperature probe location', C.probe_location === 'pulp' ? 'Inserted into pulp' : (C.probe_location === 'inside_packaging' ? 'Inside packaging' : '')) + lbl('Load factor maximum (%)', v(C.load_factor_max)) + lbl('Load factor estimated (%)', v(C.load_factor_est)) + '<td></td></tr>' : '') + '</table>';
    var multi = B.containers.length > 1, cn = {}; B.containers.forEach(function (c) { cn[c.id] = c.container_no; });
    var canRead = !dis && (d.status === 'dosed' || d.status === 'exposure'), canTlv = !dis && d.status === 'ventilating', showTlv = d.status === 'ventilating' || d.status === 'closed' || D.tlv.some(function (t) { return t.ppm != null; });
    var addBtns = (canRead ? ' <button type="button" class="ap-btn noprint" ' + EDIT_ATTR.R + '>Add concentration reading</button>' : '') + (canTlv ? ' <button type="button" class="ap-btn noprint" ' + EDIT_ATTR.T + '>Add TLV reading</button>' : '');
    h += '<table><tr><th class="sec" colspan="6"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section D: Concentration' + (per ? ' and temperature' : '') + ' readings' + addBtns + '</th></tr><tr><td colspan="6"><span class="lbl">Serial number(s) of monitoring device(s)</span>' + D.serials.map(v).join(', ') + '</td></tr>' +
      '<tr><td colspan="6"><span class="lbl">Fumigant injection finished</span>' + when(D.injected_at) + '</td></tr>' +
      '<tr><th>Stage</th><th>Locations (as taken)</th><th>Equilibrium %</th><th>Standard (g/m3)</th><th>Date and time</th><th>Initials</th></tr>';
    D.reading_sets.forEach(function (s, si) {
      var by = {}; s.values.forEach(function (x) { (by[x.container_id] = by[x.container_id] || []).push(x.location + ': ' + x.value); });
      var locs = Object.keys(by).map(function (id) { return (multi ? esc(cn[id] || '') + ' ' : '') + by[id].map(esc).join('; '); }).join('<br>');
      h += '<tr><td>' + stageName(s.stage) + ' <button type="button" class="ap-btn alt noprint" data-view="' + si + '">View</button></td><td>' + locs + '</td><td>' + (s.stage === 'start_point' ? eqBadge(s.equilibrium_pct) : '') + '</td><td>' + v(s.standard) + '</td><td>' + when(s.taken_at) + '</td><td>' + v(s.initials) + '</td></tr>';
    });
    if (!D.reading_sets.length) { h += '<tr><td colspan="6" class="ap-muted">No readings recorded yet.</td></tr>'; }
    h += '<tr><td colspan="6"><span class="lbl">Top-up</span>' + (D.topup_at ? v(D.topup_g) + ' g at ' + when(D.topup_at) : 'None') + '</td></tr>' +
      '<tr><td colspan="6"><span class="lbl">Enclosure ventilation start</span>' + when(D.ventilation_at) + '</td></tr>' +
      (showTlv ? '<tr><td colspan="6"><span class="lbl">Final TLV readings (ppm)</span>' + D.tlv.map(function (t) { return (multi ? v(t.container_no) + ': ' : '') + (t.ppm == null ? '-' : v(t.ppm)) + (t.at ? ' at ' + when(t.at) : ''); }).join('; ') + '</td></tr>' : '') + '</table>';
    if (per) {
      h += '<table><tr><th class="sec" colspan="10"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Temperature readings (°C), probes 1 to 7' + edit('D', 'Add temperature row') + '</th></tr><tr><th>Date and time</th><th>1</th><th>2</th><th>3</th><th>4</th><th>5</th><th>6</th><th>7</th><th>Initials</th></tr>';
      D.temperatures.forEach(function (t) { h += '<tr><td>' + when(t.taken_at) + '</td>' + [1, 2, 3, 4, 5, 6, 7].map(function (n) { return '<td>' + v(t.values[n]) + '</td>'; }).join('') + '<td>' + v(t.initials) + '</td></tr>'; });
      if (!D.temperatures.length) { h += '<tr><td colspan="9" class="ap-muted">No temperature readings yet.</td></tr>'; }
      h += '</table>';
    }
    h += '<table><tr><th class="sec" colspan="3"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section E: Fumigator declaration</th></tr><tr><td colspan="3">I, the fumigator-in-charge declare that the fumigation was conducted in accordance with the treatment schedule and all the requirements in the Methyl Bromide Fumigation Methodology, and the information I have provided is true and correct.</td></tr>' +
      [['fumigator', 'Fumigator-in-charge'], ['officer', 'Supervising officer']].map(function (role) {
        var sg = E.signatures.filter(function (x) { return x.role === role[0]; })[0];
        return '<tr><td>' + role[1] + '</td><td>' + (sg ? v(sg.signer_name) + (sg.signer_designation ? ', ' + v(sg.signer_designation) : '') : '<span class="ap-muted">Awaiting signature</span>') + '</td><td>' + (sg ? '<strong>Signed ' + when(sg.signed_at) + '</strong> <span class="ap-muted">(recorded automatically)</span>' : '') + '</td></tr>';
      }).join('') +

      '<tr><td>Fumigation result</td><td colspan="2">' + E.results.map(function (r) { return v(r.container_no) + ': ' + resBadge(r.result); }).join('&nbsp; ') + '</td></tr>' +
      '<tr><td>Government officer if supervised</td><td colspan="2">' + v(E.officer.full_name || '') + (E.officer.designation ? ', ' + v(E.officer.designation) : '') + '</td></tr></table>';
    var F = (d.F && d.F.attachments) || [];
    h += '<table><tr><th class="sec" colspan="3"><button type="button" class="ap-fold noprint" data-fold aria-label="Minimise or expand this section">&#9662;</button> Section F: Attachments (photos and documents)</th></tr>' +
      F.map(function (a, i) { return '<tr><td>' + v(a.name) + '</td><td>' + (a.source === 'reading' ? 'taken with a reading' : 'attached') + (a.at ? ' &middot; ' + when(a.at) : '') + '</td><td><button type="button" class="ap-btn alt noprint" data-att="' + i + '">View</button>' + (a.source === 'record' && d.F && d.F.can_delete ? ' <button type="button" class="ap-btn warn noprint" data-attdel="' + i + '">Delete</button>' : '') + '</td></tr>'; }).join('') +
      (F.length ? '' : '<tr><td colspan="3" class="ap-muted">Nothing attached yet.</td></tr>') +
      (dis && d.status !== 'closed' ? '' : !(d.F && d.F.can_upload) ? '' : '<tr class="noprint"><td colspan="3"><label class="ap-field"><span>Upload photos for this record (audit and verification). Pictures only.</span><input id="attfile" type="file" multiple accept="image/*"></label><label class="ap-muted"><input type="checkbox" id="attpdf" checked> Combine several photos into one PDF</label> <label class="ap-muted">Photos to a page <select id="attper">' + [4, 6, 8, 10].map(function (n) { return '<option value="' + n + '"' + (n === (window.AP_PERPAGE || 10) ? ' selected' : '') + '>' + n + (n === (window.AP_PERPAGE || 10) ? ' (default)' : '') + '</option>'; }).join('') + '</select></label> <button type="button" class="ap-btn" id="attgo">Upload</button><div id="attprog"></div></td></tr>') + '</table>';
    var nextStep = {planned: 'Do the pre-treatment check.', prechecked: 'Apply the gas and record the dose.', dosed: 'Take the start-point readings.', exposure: 'Take exposure readings, then top-up if needed and start ventilation.', ventilating: 'Record the TLV readings, then close the treatment.', closed: 'Sign the record and issue certificates.'}[d.status] || '';
    h += '<p class="noprint">Status: <strong>' + esc(d.status) + '</strong>' + (nextStep && !dis ? '. Next: ' + esc(nextStep) : '') + ' &middot; Signed by: ' + (E.signatures.length ? E.signatures.map(function (x) { return esc(x.signer_name) + ' (' + esc(x.role === 'officer' ? 'officer' : 'fumigator') + ')'; }).join(', ') : '<span class="ap-muted">nobody yet</span>') + ' &middot; Certificates: <strong id="certst">' + (d.status === 'closed' ? '...' : 'not yet') + '</strong></p>';
    if (d.request_id && (d.status === 'closed' || d.locked)) { h += '<div id="rof-inv" class="noprint"></div>'; }
    var acts = dis ? '' : ((d.status === 'planned' || d.status === 'prechecked' ? '<button type="button" class="ap-btn" id="goWork">Do the pre-treatment check</button> ' : '') +
      (d.status === 'prechecked' || d.status === 'dosed' ? '<button type="button" class="ap-btn" ' + EDIT_ATTR.P + '>Gas applied</button> ' : '') +
      (canRead ? '<button type="button" class="ap-btn" ' + EDIT_ATTR.R + '>Add concentration reading</button> ' : '') +
      (d.status === 'exposure' ? '<button type="button" class="ap-btn alt" ' + EDIT_ATTR.V + '>Start ventilation</button> ' : '') +
      (canTlv ? '<button type="button" class="ap-btn" ' + EDIT_ATTR.T + '>Add TLV reading</button> <button type="button" class="ap-btn alt" ' + EDIT_ATTR.X + '>Close treatment</button> ' : ''));
    var signed = {}; E.signatures.forEach(function (x) { signed[x.role] = true; });
    if (d.status === 'closed') {
      acts += (signed.fumigator ? '' : '<button type="button" class="ap-btn" ' + EDIT_ATTR.S + '>Sign as fumigator</button> ') + (signed.officer ? '' : '<button type="button" class="ap-btn" ' + EDIT_ATTR.O + '>Officer signs (sign pad)</button> ');
    }
    if (d.status === 'closed' && signed.fumigator) { acts += '<button type="button" class="ap-btn" ' + EDIT_ATTR.K + '>Certificates</button> '; }
    h += '<p class="noprint ap-actions">' + acts + '<button class="ap-btn" onclick="window.print()">Print</button> <a class="ap-btn" href="api/allpest/rof.php?id=' + encodeURIComponent(tid) + '&pdf=1">Download PDF</a> <button class="ap-btn" id="backList">All records</button></p>';
    $('doc').innerHTML = h; $('doc').hidden = false;
    if ($('rof-inv')) { invoiceLine($('rof-inv'), d.request_id); }
    if (d.status === 'closed') {
      fetch('api/allpest/sign.php?treatment_id=' + encodeURIComponent(tid) + '&certs=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
        var el = $('certst'); if (!el || !Array.isArray(rows)) { return; }
        var st = rows.filter(function (c) { return c.status === 'stamped'; }).length;
        el.textContent = !rows.length ? 'not issued' : (st === rows.length ? 'issued, all stamped by the officer (' + st + ')' : 'issued (' + rows.length + '), ' + st + ' of ' + rows.length + ' stamped by the officer');
      }).catch(function () { var el = $('certst'); if (el) { el.textContent = 'unknown'; } });
    }
 $('pick').hidden = true; $('bar').hidden = false;
    var gw = $('goWork'); if (gw) { gw.onclick = function () { window.AP_NEXT = tid; NuApp.loadModule('allpest_work'); }; }
    var bl = $('backList'); if (bl) { bl.onclick = function () { NuApp.loadModule('allpest_rof'); }; }
    [].forEach.call(document.querySelectorAll('th.sec'), function (th, i) {
      var tb = th.closest('table'), b = th.querySelector('[data-fold]'); if (!tb || !b) { return; }
      if (FOLDED[i]) { tb.classList.add('ap-folded'); b.innerHTML = '&#9656;'; }
      b.onclick = function () { var on = tb.classList.toggle('ap-folded'); FOLDED[i] = on; b.innerHTML = on ? '&#9656;' : '&#9662;'; };
    });
    [].forEach.call(document.querySelectorAll('[data-att]'), function (b) { b.onclick = function () { NuViewer.openList(F.map(function (a) { return {id: a.file_id, base: 'api/allpest/file.php', title: a.name}; }), +b.getAttribute('data-att')); }; });
    [].forEach.call(document.querySelectorAll('[data-attdel]'), function (b) { b.onclick = function () {
      var a = F[+b.getAttribute('data-attdel')]; if (!a || !window.confirm('Delete ' + a.name + '? You can upload it again afterwards.')) { return; }
      b.disabled = true;
      post({action: 'detach', treatment_id: tid, file_id: a.file_id}).then(function () { say('Deleted.'); load(tid); }, function (e) { b.disabled = false; say(e.message, true); });
    }; });
    var ag = $('attgo'); if (ag) { ag.onclick = function () { uploadFiles($('attfile').files); }; }
    [].forEach.call(document.querySelectorAll('[data-view]'), function (b) { b.onclick = function () { viewReading(+b.getAttribute('data-view')); }; });
    [].forEach.call(document.querySelectorAll('[data-edit]'), function (b) { b.onclick = function () { openEditor(b.getAttribute('data-edit')); }; });
  }

  // A saved reading set is shown in a view-only modal; it cannot be changed from here or anywhere else.
  function viewReading(i) {
    var x = doc.D.reading_sets[i], names = {}, by = {};
    doc.B.containers.forEach(function (c) { names[c.id] = c.container_no; });
    x.values.forEach(function (r) { (by[r.container_id] = by[r.container_id] || []).push(esc(r.location) + ': ' + esc(r.value)); });
    var body = '<p><strong>' + esc(x.stage) + '</strong> &middot; ' + when(x.taken_at) + '<br>Standard ' + esc(x.standard == null ? 'n/a' : x.standard) + ' g/m3' + (x.stage === 'start_point' ? ' &middot; equilibrium ' + eqBadge(x.equilibrium_pct) : '') + ' &middot; initials ' + esc(x.initials || '') + '</p>' +
      Object.keys(by).map(function (cid) { return '<p><strong>' + esc(names[cid] || cid.slice(0, 8)) + '</strong><br>' + by[cid].join('<br>') + '</p>'; }).join('') + '<p class="ap-muted">Saved readings cannot be edited.</p>';
    window.apLoadModal().then(function () { window.ApModal.open({title: 'Concentration reading (view only)', body: body, readOnly: true}); }, function () { say('Could not open the reading.', true); });
  }

  // One upload for the whole record: each file is uploaded, then attached to this record.
  function uploadFiles(files) {
    if (!files || !files.length) { say('Choose a file first.', true); return; }
    say('Uploading...');
    var notPicture = [].slice.call(files).filter(function (f) { return !/^image\//.test(f.type); });
    if (notPicture.length) { say('Only pictures can be added to a record (not ' + notPicture[0].name + ').', true); return; }
    var p = window.apLoadReadingLibs(), list = [].slice.call(files), combine = !!(document.getElementById('attpdf') && document.getElementById('attpdf').checked);
    var photoIds = [], photoCount = list.filter(function (f) { return /^image\//.test(f.type); }).length, merge = combine && photoCount > 1;
    var perEl = document.getElementById('attper'), per = perEl ? perEl.value : '', go = document.getElementById('attgo'), bar = null, n = list.length;
    if (go) { go.disabled = true; }
    var finish = function () { if (bar) { bar.done(); } if (go) { go.disabled = false; } };
    p = p.then(function () { bar = window.ApUpload.bar(document.getElementById('attprog')); });
    list.forEach(function (f, i) {
      var isImg = /^image\//.test(f.type);
      p = p.then(function () { return isImg ? window.ApCompress.image(f) : f; }).then(function (blob) {
        var fd = new FormData(); fd.append('purpose', isImg && merge ? 'rof_photo' : 'other'); fd.append('file', blob, f.name);
        return window.ApUpload.send('api/allpest/upload.php', fd, function (q) { bar.set(window.ApUpload.overall(i, n, q), 'Uploading file ' + (i + 1) + ' of ' + n); });
      }).then(function (j) {
        if (isImg && merge) { photoIds.push(j.file_id); return null; }
        return post({action: 'attach', treatment_id: tid, file_id: j.file_id});
      });
    });
    if (merge) { p = p.then(function () { bar.working('Building the PDF…'); return post({action: 'photos_pdf', treatment_id: tid, per_page: per, file_ids: JSON.stringify(photoIds)}); }); }
    p = p.then(function (r) { finish(); return r; }, function (e) { finish(); throw e; });
    p.then(function () { say(merge ? 'Uploaded. The photos are combined into one PDF.' : 'Uploaded.'); load(tid); }, function (e) { say(e.message, true); });
  }

  function openEditor(sec) {
    Promise.all([window.apLoadModal(), loadLists(), window.apLoadReadingLibs()]).then(function () {
      if (sec === 'B') { return editB(); }
      if (sec === 'C') { return editC(); }
      if (sec === 'R') { return addReading(); }
      if (sec === 'P') { return addDose(); }
      if (sec === 'T') { return addTlv(); }
      if (sec === 'V') { return startVent(); }
      if (sec === 'S') { return signFumigator(); }
      if (sec === 'O') { return signOfficer(); }
      if (sec === 'K') { return certificates(); }
      if (sec === 'X') { return closeTreatment(); }
      return editD();
    }).catch(function () { say('Could not open the editor.', true); });
  }
  function saved() { say('Saved.'); load(tid); }

  function editB() {
    var B = doc.B, tg = function (k, t) { return '<label><input type="checkbox" class="m_tg" value="' + k + '"' + (B.targets.indexOf(k) >= 0 ? ' checked' : '') + '> ' + t + '</label> '; };
    var lines = B.containers.map(function (c, i) {
      return '<fieldset class="m_line" data-cid="' + esc(c.consignment_id) + '"><legend>' + v(c.container_no || ('Container ' + (i + 1))) + '</legend>' +
        '<div class="ap-grid">' + fld('Container no.', '<input data-k="container_no" value="' + v(c.container_no) + '" maxlength="30">') + fld('Seal no.', '<input data-k="seal_no" value="' + v(c.seal_no) + '" maxlength="40">') +
        fld('Commodity', '<input data-k="commodity" value="' + v(c.commodity) + '" maxlength="200">') + fld('Quantity', '<input data-k="quantity" value="' + v(c.quantity) + '" maxlength="80">') +
        fld('Country of origin', countrySelect('m_or' + i, c.origin).replace('<select ', '<select data-k="origin" ')) + fld('Destination country', countrySelect('m_de' + i, c.destination).replace('<select ', '<select data-k="destination" ')) +
        fld('Import or export', listSelect('m_mv' + i, LISTS.movement, c.movement || '').replace('<select ', '<select data-k="movement" ')) + fld('Commercial or personal', listSelect('m_pu' + i, LISTS.purpose, c.purpose || '').replace('<select ', '<select data-k="purpose" ')) +
        fld('Container size', '<select data-k="container_size"><option value="">-</option>' + [['20', "20'"], ['40', "40'"], ['LCL', 'LCL']].map(function (o) { return '<option value="' + o[0] + '"' + (c.container_size === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>') + fld('Port of loading', '<input data-k="port_of_loading" value="' + v(c.port_of_loading) + '" maxlength="100">') + '</div></fieldset>';
    }).join('');
    window.ApModal.open({title: 'Section B: Job details', saveLabel: 'Save section B', body:
      fld('Description of consignment', '<textarea id="m_desc" rows="2">' + v(B.description) + '</textarea>') +
      fld('Street address', '<input id="m_street" value="' + v(B.street) + '">') + fld('Suburb / town / city', '<input id="m_suburb" value="' + v(B.suburb) + '">') +
      '<div class="ap-grid">' + fld('Country', countrySelect('m_country', B.country)) + fld('Postcode', '<input id="m_post" value="' + v(B.postcode) + '">') + '</div>' +
      '<p><strong>Target of fumigation</strong><br>' + tg('commodity', 'Commodity') + tg('container', 'Container') + tg('packaging', 'Packaging') + tg('other', 'Other') + '</p>' + fld('If other, describe', '<input id="m_tother" value="' + v(B.target_other) + '">') +
      '<h3>Container lines</h3>' + lines,
      onSave: function () {
        var f = {consignment_description: val('m_desc'), loc_street: val('m_street'), loc_suburb: val('m_suburb'), loc_country: val('m_country'), loc_postcode: val('m_post'), target_other: val('m_tother'),
          target_of_fumigation: [].map.call(document.querySelectorAll('.m_tg:checked'), function (c) { return c.value; })};
        var p = post({action: 'details', treatment_id: tid, fields: JSON.stringify(f)});
        [].forEach.call(document.querySelectorAll('.m_line'), function (fs) {
          var line = {}; [].forEach.call(fs.querySelectorAll('[data-k]'), function (el) { line[el.getAttribute('data-k')] = el.value; });
          p = p.then(function () { return post({action: 'container', treatment_id: tid, consignment_id: fs.getAttribute('data-cid'), fields: JSON.stringify(line)}); });
        });
        return p.then(saved);
      }});
  }

  // Section C is the one place for the fumigation inputs and their calculation: enclosure or stated volume, dose settings, equipment, forecast, suitability, temperature control.
  // Saving runs the pre-treatment check on the server (the calculation and the gate stay there), so the record shows the calculated volume, dose rate and dose straight away.
  function editC() {
    return Promise.all([fetch(TAPI + '?id=' + encodeURIComponent(tid), {credentials: 'same-origin'}).then(function (r) { return r.json(); }), fetch('api/allpest/equipment.php', {credentials: 'same-origin'}).then(function (r) { return r.json(); })]).then(function (a) {
      var T = a[0], EQL = a[1] || [], C = doc.C, per = doc.variant === 'perishable', gate = T.status === 'planned' || T.status === 'prechecked', stated = C.enclosure_type === 'container';
      var chosen = []; try { chosen = JSON.parse(T.equipment_ids || '[]') || []; } catch (e) { chosen = []; }
      var dim = function (id, label, val) { return fld(label, '<input id="' + id + '" type="number" step="any" inputmode="decimal" value="' + v(val) + '"' + (gate ? '' : ' disabled') + '>'); };
      var enclosure = stated
        ? doc.B.containers.map(function (c) { return fld('Volume stated on ' + v(c.container_no) + ' (m3)', '<input class="m_sv" data-id="' + esc(c.id) + '" type="number" step="any" inputmode="decimal" value="' + v(c.stated_volume_m3) + '"' + (gate ? '' : ' disabled') + '>'); }).join('')
        : '<div class="ap-grid">' + dim('m_h', 'Height (m)', C.height_m) + dim('m_d', 'Width / depth (m)', C.width_m) + dim('m_l', 'Length (m)', C.length_m) + '</div>';
      function eqCard(e) {
        var bits = [];
        if (e.make_model) { bits.push(esc(e.make_model)); }
        bits.push('S/N ' + (e.serial_no ? esc(e.serial_no) : 'not recorded'));
        if (e.location) { bits.push(esc(e.location)); }
        var cal = [];
        if (e.last_calibrated_on) { cal.push('Calibrated ' + esc(String(e.last_calibrated_on).slice(0, 10))); }
        if (e.next_audit_due) { cal.push('due ' + esc(String(e.next_audit_due).slice(0, 10))); }
        return '<label class="ap-eq"><input type="checkbox" class="m_eq" value="' + esc(e.id) + '"' + (chosen.indexOf(e.id) >= 0 ? ' checked' : '') + (gate ? '' : ' disabled') + '><span><strong>' + esc(e.name) + '</strong> <em>' + esc(e.kind) + '</em><small>' + bits.join(' &middot; ') + '</small>' + (cal.length ? '<small>' + cal.join(', ') + '</small>' : '') + '</span></label>';
      }
      var eq = EQL.length ? EQL.map(eqCard).join('') : '<p class="ap-muted">No equipment is in service. Add it under Equipment.</p>';
      var result = C.volume_m3 != null ? '<p class="ap-muted">Last calculation: volume ' + v(C.volume_m3) + ' m3 &middot; dose rate used ' + v(C.dose_rate_used) + ' g/m3 &middot; calculated dose ' + v(C.calculated_dose_g) + ' g &middot; forecast low ' + v(C.forecast_min_c) + ' &deg;C</p>' : '';
      var encOpts = Object.keys(encs).map(function (k) { return '<option value="' + k + '"' + (k === C.enclosure_type ? ' selected' : '') + '>' + esc(encs[k]) + '</option>'; }).join('');
      var change = !gate ? '' : '<h3>Where the gas is applied</h3><p class="ap-muted">Found something different on site, for example a container that has to be sheeted? Change it here before gassing starts. The pre-treatment check is then done again.</p>' +
        fld('Enclosure', '<select id="m_enc">' + encOpts + '</select>') + '<p class="ap-muted" id="m_enchint" hidden>Press Change enclosure, then enter the length, width and height below.</p>' + '<p><button type="button" class="ap-btn alt" id="m_encbtn">Change enclosure</button></p>' +
        (doc.B.containers.length > 1 ? '<p><strong>Give one container its own record</strong><br><span class="ap-muted">It leaves this record and gets its own, using the enclosure chosen above.</span></p>' +
          doc.B.containers.map(function (c) { return '<p style="margin:4px 0">' + v(c.container_no) + ' <button type="button" class="ap-btn alt m_split" data-id="' + esc(c.consignment_id) + '">Move to its own record</button></p>'; }).join('') : '');
      var body = change + '<h3>Enclosure and volume</h3><p class="ap-muted">' + esc(C.enclosure_label || '') + (stated ? ': the volume stated on each container is used as it is.' : '.') + '</p>' + fld('Other enclosure (describe, only if the type is Other)', '<input id="m_eother" value="' + v(C.enclosure_other) + '">') + enclosure +
        '<h3>Dose</h3>' + (gate ? '<div class="ap-grid">' + fld('Increment (g)', '<input id="m_inc" type="number" step="any" value="' + v(T.increment_g == null ? 1 : T.increment_g) + '">') + '</div>' +
          '<label><input type="checkbox" id="m_chl"' + (C.chloropicrin ? ' checked' : '') + ' style="width:auto;min-height:0"> Chloropicrin added</label><br><label><input type="checkbox" id="m_wg"' + (Number(T.whole_gram) === 1 ? ' checked' : '') + ' style="width:auto;min-height:0"> Round to whole grams</label>' : '') + result +
        (gate ? '<h3>Equipment used</h3>' + eq + '<h3>Forecast minimum temperature</h3><label class="ap-choice"><input type="radio" name="m_fc" value="auto" checked> Fetch the forecast automatically</label><label class="ap-choice"><input type="radio" name="m_fc" value="manual"> Enter it myself</label><p><button type="button" class="ap-btn alt" id="m_fcb">Check the automatic forecast now</button></p><p id="m_fcr" class="ap-muted"></p>' +
          '<div id="m_man" hidden>' + fld('Lowest forecast temperature (&deg;C)', '<input id="m_mt" type="number" step="any">') + fld('Where it came from', '<input id="m_mn">') + '</div>' : '') +
        '<h3>Suitability and temperature control</h3><p><strong>Was the consignment suitable for fumigation?</strong><br>' + yn('m_suitable', C.suitable) + '</p>' + fld('If no, what action was taken?', '<textarea id="m_remedial" rows="2">' + v(C.remedial_action) + '</textarea>') +
        fld('Min enclosure temp (&deg;C), controlled temperature only', '<input id="m_mintemp" type="number" step="any" value="' + v(C.min_enclosure_temp_c) + '">') + '<p><strong>Heaters used?</strong><br>' + yn('m_heaters', C.heaters_used) + '</p>' +
        (per ? '<h3>Perishable details</h3><div class="ap-grid">' + fld('Retention rate (%)', '<input id="m_ret" type="number" step="any" value="' + v(C.retention_pct) + '">') + fld('or CT product', '<input id="m_ct" type="number" step="any" value="' + v(C.ct_product) + '">') +
          fld('Temperature probe location', '<select id="m_probe"><option value="">Choose</option><option value="inside_packaging"' + (C.probe_location === 'inside_packaging' ? ' selected' : '') + '>Inside packaging</option><option value="pulp"' + (C.probe_location === 'pulp' ? ' selected' : '') + '>Inserted into pulp</option></select>') +
          fld('Load factor maximum (%)', '<input id="m_lmax" type="number" step="any" value="' + v(C.load_factor_max) + '">') + fld('Load factor estimated (%)', '<input id="m_lest" type="number" step="any" value="' + v(C.load_factor_est) + '">') + '</div>' : '');
      var mApi = window.ApModal.open({title: 'Section C: Fumigation details', saveLabel: gate ? 'Save and calculate' : 'Save section C', body: body, onSave: function () {
        var f = {enclosure_other: val('m_eother'), remedial_action: val('m_remedial'), suitable: radio('m_suitable'), heaters_used: radio('m_heaters'), min_enclosure_temp_c: val('m_mintemp')};
        if (per) { f.retention_pct = val('m_ret'); f.ct_product = val('m_ct'); f.probe_location = val('m_probe'); f.load_factor_max = val('m_lmax'); f.load_factor_est = val('m_lest'); }
        var p = post({action: 'details', treatment_id: tid, fields: JSON.stringify(f)});
        if (gate) {
          p = p.then(function () {
            var sv = {}; [].forEach.call(document.querySelectorAll('.m_sv'), function (x) { sv[x.dataset.id] = x.value; });
            var manual = document.querySelector('input[name=m_fc]:checked').value === 'manual';
            var input = {height_m: stated ? '' : val('m_h'), depth_m: stated ? '' : val('m_d'), length_m: stated ? '' : val('m_l'), stated_volumes: sv, increment: val('m_inc'), chloropicrin: $('m_chl').checked, whole_gram: $('m_wg').checked,
              equipment_ids: [].map.call(document.querySelectorAll('.m_eq:checked'), function (x) { return x.value; }), forecast: manual ? {manual_min_c: parseFloat(val('m_mt')), source_note: val('m_mn')} : 'auto'};
            return tpost({action: 'precheck', input: JSON.stringify(input)}).then(function (r) {
              if (r.blocked && r.blocked.length) { throw new Error('Saved, but the check is not passed: ' + r.blocked.join(' ')); }
            });
          });
        }
        return p.then(saved);
      }});
      var changed = function (msg, reopen) { say(msg); mApi.close(); var p = load(tid); if (reopen) { p.then(function () { editC(); }); } };
      if ($('m_enc')) { $('m_enc').onchange = function () { $('m_enchint').hidden = $('m_enc').value === C.enclosure_type; }; }
      if ($('m_encbtn')) { $('m_encbtn').onclick = function () {
        post({action: 'enclosure', treatment_id: tid, enclosure_type: $('m_enc').value, enclosure_other: val('m_eother')}).then(function () { changed('Enclosure changed. Enter its size and save to run the check again.', true); }).catch(function (e) { mApi.setError(e.message); });
      }; }
      [].forEach.call(document.querySelectorAll('.m_split'), function (b) { b.onclick = function () {
        post({action: 'split', treatment_id: tid, consignment_id: b.getAttribute('data-id'), enclosure_type: $('m_enc').value, enclosure_other: val('m_eother')}).then(function () { changed('The container now has its own record. Find it in the list to do its pre-treatment check.'); }).catch(function (e) { mApi.setError(e.message); });
      }; });
      // Phones do not always fire change on a radio inside a label, so listen for taps and changes on the whole modal and read the checked radio.
      var syncFc = function () { var m = $('m_man'), r = document.querySelector('input[name=m_fc]:checked'); if (m) { m.hidden = !(r && r.value === 'manual'); m.style.display = m.hidden ? 'none' : 'block'; } };
      ['change', 'click', 'input', 'touchend'].forEach(function (ev) { document.addEventListener(ev, function (e) { if (e.target && e.target.name === 'm_fc' || (e.target && e.target.closest && e.target.closest('label.ap-choice'))) { setTimeout(syncFc, 0); } }); });
      syncFc();
      if ($('m_fcb')) { $('m_fcb').onclick = function () {
        $('m_fcr').textContent = 'Checking...';
        fetch(TAPI + '?id=' + encodeURIComponent(tid) + '&forecast_check=1', {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { return {ok: r.ok, j: j}; }); }).then(function (x) {
          if (!x.ok) { $('m_fcr').textContent = x.j.error || 'The forecast could not be fetched. Use the manual option.'; return; }
          $('m_fcr').innerHTML = 'Lowest forecast over the exposure window: <strong>' + esc(x.j.min_c) + ' &deg;C</strong> (' + (x.j.ambient_allowed ? 'ambient allowed' : '<strong>ambient not allowed, 10 &deg;C or below</strong>') + '). Location: ' + esc(x.j.location) + ' (' + esc(x.j.lat) + ', ' + esc(x.j.lng) + ').';
        }).catch(function () { $('m_fcr').textContent = 'Could not reach the forecast service. Use the manual option.'; });
      }; }
    });
  }

  function tpost(data) {
    data.treatment_id = tid;
    return fetch(TAPI, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  function nowLocal() { var d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); }

  // Record the applied dosage: grams and the time the gas went in. The time starts the clock for the standard.
  function addDose() {
    return Promise.all([fetch(TAPI + '?id=' + encodeURIComponent(tid), {credentials: 'same-origin'}).then(function (r) { return r.json(); }), fetch(TAPI + '?lots=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); })]).then(function (a) {
      var T = a[0], LOTS = a[1] || [], per = doc.variant === 'perishable';
      if (['planned', 'prechecked', 'dosed'].indexOf(T.status) < 0) {
        window.ApModal.open({title: 'Gas applied', readOnly: true, body: '<p><strong>' + v(T.applied_g) + ' g</strong> applied at ' + when(T.injected_at) + '.</p><p class="ap-muted">It cannot be changed once the exposure has started, because every reading standard is measured from the time the gas went in.</p>'});
        return;
      }
      var had = T.applied_g != null, localAt = T.injected_at ? (function () { var d = new Date(String(T.injected_at).replace(' ', 'T') + 'Z'); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); })() : nowLocal();
      var core = per ? '<h3>Core temperatures (&deg;C)</h3>' + T.containers.map(function (c) { return fld('Core temperature, ' + v((doc.B.containers.filter(function (x) { return x.id === c.id; })[0] || {}).container_no), '<input class="m_core" data-id="' + esc(c.id) + '" type="number" step="any" value="' + v(c.core_temp_c) + '">'); }).join('') : '';
      var body = '<p class="ap-muted">Calculated dose ' + v(T.dose_g) + ' g (dose rate used ' + v(T.dose_rate_used) + ' g/m3 on ' + v(T.volume_m3) + ' m3).</p>' + core +
        fld('Gas lot', '<select id="m_lot">' + LOTS.map(function (l) { return '<option value="' + esc(l.id) + '"' + (l.id === T.lot_id ? ' selected' : '') + '>' + esc(l.lot_ref) + ' (' + esc(l.balance) + ' g)</option>'; }).join('') + '</select>') +
        fld('Grams applied', '<input id="m_g" type="number" step="any" inputmode="decimal" value="' + v(had ? T.applied_g : T.dose_g) + '">') +
        fld('Time the gas went in (injection finished)', '<input id="m_dat" type="datetime-local" value="' + localAt + '">') + '<p class="ap-muted">This records the actual gas applied; it does not need the Section C check to have passed. Changing it later returns the earlier amount to stock.</p>';
      window.ApModal.open({title: 'Gas applied', saveLabel: had ? 'Update amount and time' : 'Save amount and time', body: body, onSave: function () {
        var at = val('m_dat'); if (!at) { return Promise.reject(new Error('Enter the time the gas went in.')); }
        var p = Promise.resolve(); [].forEach.call(document.querySelectorAll('.m_core'), function (i) { if (i.value !== '') { p = p.then(function () { return tpost({action: 'core_temp', container_id: i.dataset.id, temp_c: i.value}); }); } });
        return p.then(function () { return tpost({action: 'applied', injected_at: new Date(at).toISOString(), grams: val('m_g'), lot_id: val('m_lot')}); }).then(saved);
      }});
    });
  }

  // Add a concentration reading. The standard is calculated from the time since the dosage (ready reckoner, Table 6) and can be changed by the technician until the reading is saved.
  function addReading() {
    var liveAt = function (iso) { return fetch(TAPI + '?id=' + encodeURIComponent(tid) + '&live=1' + (iso ? '&at=' + encodeURIComponent(iso) : ''), {credentials: 'same-origin'}).then(function (r) { return r.json(); }); };
    return Promise.all([liveAt(''), fetch(TAPI + '?lots=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); })]).then(function (pair) {
      var T = pair[0], LOTS = pair[1] || [];
      var L = T.live || {}, n = L.required_locations || 3, cs = doc.B.containers, multi = cs.length > 1, calc = L.standard, dirty = false;
      var stages = L.stage === 'start_point' ? [['start_point', 'Start Point']] : [['exposure', 'Midpoint'], ['end_exposure', 'End Point']];
      var rows = cs.map(function (c) {
        var cid = (T.containers.filter(function (x) { return x.consignment_id === c.consignment_id; })[0] || {}).id, f = '';
        for (var i = 1; i <= n; i++) { f += fld('Reading ' + i, '<input class="m_rd" data-c="' + esc(cid) + '" data-l="L' + i + '" inputmode="decimal" autocomplete="off">'); }
        return multi ? '<fieldset><legend>' + v(c.container_no) + '</legend>' + f + '</fieldset>' : f;
      }).join('');
      var body = '<p class="ap-muted">Gas applied: ' + v(T.applied_g) + ' g at ' + when(T.injected_at) + ' &middot; dose rate ' + v(T.dose_rate_used) + ' g/m3</p>' +
        fld('Type of reading', '<select id="m_stage">' + stages.map(function (x) { return '<option value="' + x[0] + '">' + x[1] + '</option>'; }).join('') + '</select>') +
        fld('Time of reading', '<input id="m_at" type="datetime-local" value="' + nowLocal() + '">') +
        '<div class="ap-card" id="m_calc"></div><div id="m_rule" class="ap-muted"></div>' +
        fld('Standard (g/m3), calculated from the dosage time; change it if the ready reckoner says otherwise', '<input id="m_std" type="number" step="any" inputmode="decimal">') + '<p><button type="button" class="ap-btn alt" id="m_reset">Use the calculated standard</button></p>' +
        '<details id="m_rr" class="ap-card"><summary>Ready reckoner (Table 6)</summary><div id="m_rrb" class="ap-muted">Loading...</div></details>' + rows +
        '<div id="m_sum" class="ap-card"></div>' +
        '<div id="m_tu" class="ap-card" hidden><label><input type="checkbox" id="m_tudo" checked> Record the top-up now (extends the exposure period by 4 hours)</label>' +
          fld('Gas lot', '<select id="m_tulot">' + LOTS.map(function (l) { return '<option value="' + esc(l.id) + '">' + esc(l.lot_ref) + ' (' + esc(l.balance) + ' g)</option>'; }).join('') + '</select>') +
          fld('Top-up amount (kg), calculated; change it if the amount actually applied differs', '<input id="m_tukg" type="number" step="any" inputmode="decimal">') +
          fld('Time the top-up was applied', '<input id="m_tuat" type="datetime-local">') + '</div>' +
        '<div id="m_eqw">' + fld('Equilibrium (%), start point only', '<input id="m_eq" readonly placeholder="calculated from the readings">') + '</div>' +
        fld('Your initials', '<input id="m_ini" maxlength="10">');
      window.ApModal.open({title: 'Add concentration reading', saveLabel: 'Save reading', body: body, onSave: function () {
        var values = {}, empty = false;
        [].forEach.call(document.querySelectorAll('.m_rd'), function (i) { if (i.value.trim() === '') { empty = true; } (values[i.dataset.c] = values[i.dataset.c] || {})[i.dataset.l] = i.value.trim(); });
        if (empty) { return Promise.reject(new Error('Fill in every reading.')); }
        if (!val('m_ini').trim()) { return Promise.reject(new Error('Enter your initials.')); }
        if (!val('m_at')) { return Promise.reject(new Error('Enter the time of the reading.')); }
        var std = val('m_std'); if (std === '' ) { return Promise.reject(new Error('Enter the standard.')); }
        var endAt = endAllowed(); if (val('m_stage') === 'end_exposure' && endAt && new Date(val('m_at')) < endAt) { return Promise.reject(new Error('The end point reading cannot be taken before ' + whenD(endAt) + ': the exposure period runs from the start point, when equilibrium was reached.')); }
        return Promise.resolve().then(function () {
          var item = {client_uuid: window.ApQueue.uuid(), treatment_id: tid, stage: val('m_stage'), at: new Date(val('m_at')).toISOString(), values: values, initials: val('m_ini').trim(), photos: [], file_ids: []};
          if (dirty) { item.standard = std; }   // only a standard the technician changed is sent; otherwise the server calculates it
          window.ApQueue.enqueue(item);
          return new Promise(function (res, rej) {
            window.ApQueue.flush(function (it, r, err) { if (err) { rej(err); } else { res(r); } }).then(function () { if (window.ApQueue.size()) { res(null); } });
          });
        }).then(function (r) {
          if (r && r.topUp && r.topUp.allowed && val('m_stage') === 'end_exposure' && $('m_tudo') && $('m_tudo').checked) {
            var kg = parseFloat(val('m_tukg'));
            if (!isFinite(kg) || kg <= 0) { throw new Error('The readings are saved. Enter the top-up amount in kg to record the top-up.'); }
            return tpost({action: 'topup', at: new Date(val('m_tuat') || val('m_at')).toISOString(), grams: String(Math.round(kg * 1000)), lot_id: val('m_tulot')}).then(function () { r.toppedUp = kg; return r; });
          }
          return r;
        }).then(function (r) {
          saved();
          if (r && r.toppedUp) { say('Saved. Top-up of ' + r.toppedUp.toFixed(1) + ' kg recorded; the exposure period is extended by 4 hours.'); return; }
          if (r && r.failed) { say('Saved. FAILED fumigation: ' + r.failReason + ' The status is now Failed.', true); load(tid); return; }
          if (r && r.topUp && r.topUp.kg > 0) { say('Saved. ' + (val('m_stage') === 'exposure' ? 'Midpoint' : 'End Point') + ' top-up calculation: ' + Number(r.topUp.kg).toFixed(1) + ' kg of methyl bromide would bring the lowest location up' + (r.topUp.allowed ? '.' : '. A top-up is recorded at the end point.')); }
        });
      }});
      function endAllowed() { return L.exposure_end_at ? new Date(String(L.exposure_end_at).replace(' ', 'T') + 'Z') : null; }
      function ruleNote() {
        var e = endAllowed(), end = val('m_stage') === 'end_exposure', box = $('m_rule'), at = val('m_at'), early = !!(end && e && at && new Date(at) < e);
        if (!end) { box.innerHTML = ''; } else if (!e) { box.innerHTML = '<div style="background:#fdecea;color:#b71c1c;border:1px solid #b71c1c;border-radius:6px;padding:8px;font-weight:bold">End point readings are not permitted yet: the exposure period has not started (equilibrium at the start point has not been reached).</div>'; }
        else if (early) { box.innerHTML = '<div style="background:#fdecea;color:#b71c1c;border:1px solid #b71c1c;border-radius:6px;padding:8px;font-weight:bold">End point readings are not permitted at this hour. The exposure period began at ' + when(L.start_point_at) + ' (equilibrium reached) and the end point can be taken from exactly ' + whenD(e) + '.</div>'; }
        else { box.innerHTML = 'Exposure began at ' + when(L.start_point_at) + '. End point readings are permitted from ' + whenD(e) + '.'; }
        var t = $('m_at'); if (t) { t.min = end && e ? (function () { var d = new Date(e); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16); })() : ''; }
      }
      function topKg(lowest) { var mx = L.topup_max, vol = L.volume_m3; return mx != null && vol && mx > lowest ? (Math.ceil(vol * (mx - lowest) / 1000 * 10 - 1e-7) / 10).toFixed(1) : 'n/a'; }
      function topUpNote(lowest, std) {
        var st = val('m_stage'); if (st === 'start_point' || lowest == null || !isFinite(std) || lowest >= std) { return ''; }
        var box = function (ok, txt) { return '<div style="margin-top:6px;border-radius:6px;padding:8px;font-weight:bold;border:1px solid ' + (ok ? '#b26a00;background:#fff4e0;color:#8a5200' : '#b71c1c;background:#fdecea;color:#b71c1c') + '">' + txt + '</div>'; };
        var min = L.topup_min;
        if (st === 'end_exposure' && L.topup_done) { return box(false, 'FAILED fumigation: after the extended exposure period the lowest reading ' + lowest + ' g/m3 is still below the initial end point standard (' + Number(std).toFixed(2) + ' g/m3). No further top-up is permitted.'); }
        if (!L.topups_allowed || min == null) { return box(false, 'Below the standard and this schedule does not allow a top-up: FAILED fumigation.'); }
        if (lowest < min) { return box(false, 'Lowest reading ' + lowest + ' g/m3 is below the minimum (' + Number(min).toFixed(2) + ' g/m3): FAILED fumigation, a top-up is not permitted.'); }
        var ext = L.start_point_at ? new Date(new Date(String(L.start_point_at).replace(' ', 'T') + 'Z').getTime() + ((L.exposure_hours || 0) + 4) * 3600000) : null;
        return box(true, 'Lowest reading ' + lowest + ' g/m3 is below the standard but not below the minimum (' + Number(min).toFixed(2) + ' g/m3): a TOP-UP IS PERMITTED. Top-up amount: ' + topKg(lowest) + ' kg.' + (st === 'exposure' ? ' Record it at the end point.' : ' Record the top-up; the exposure period is extended by 4 hours' + (ext ? ' to ' + whenD(ext) : '') + '. If the reading after the extension is still below ' + Number(std).toFixed(2) + ' g/m3 the fumigation has failed.'));
      }
      function showCalc(l) {
        calc = val('m_stage') === 'end_exposure' && l.end_standard != null ? l.end_standard : l.standard; var mins = l.elapsed_minutes;
        $('m_calc').innerHTML = '<strong>Calculation</strong>' + (val('m_stage') === 'end_exposure' ? '<br><em>The end point is judged against the initial end-of-exposure standard, also after a top-up extension.</em>' : '') + '<br>Time since the gas went in: ' + (mins == null ? 'n/a' : Math.floor(mins / 60) + ' h ' + Math.round(mins % 60) + ' min') + '<br>Calculated standard: <strong>' + (calc == null ? 'not available yet (start-point readings start 15 minutes after injection)' : Number(calc).toFixed(2) + ' g/m3') + '</strong>';
        if (!dirty && calc != null) { $('m_std').value = String(Number(Number(calc).toFixed(4))); }
        check();
      }
      function refresh() { var t = val('m_at'); if (!t) { return; } liveAt(new Date(t).toISOString()).then(function (j) { if (j.live) { showCalc(j.live); } }); }
      function check() {
        var std = parseFloat(val('m_std')), vals = [].map.call(document.querySelectorAll('.m_rd'), function (i) { return parseFloat(String(i.value).replace(',', '.')); }), good = vals.filter(isFinite), low = 0;
        [].forEach.call(document.querySelectorAll('.m_rd'), function (i) { var x = parseFloat(String(i.value).replace(',', '.')); i.classList.remove('low', 'ok'); if (isFinite(x) && isFinite(std)) { if (x < std) { i.classList.add('low'); low++; } else { i.classList.add('ok'); } } });
        var lowest = good.length ? Math.min.apply(null, good) : null, eq = good.length > 1 ? ((Math.max.apply(null, good) - Math.min.apply(null, good)) / Math.min.apply(null, good)) * 100 : null;
        if ($('m_eq')) { $('m_eq').value = eq == null || !isFinite(eq) ? '' : eq.toFixed(1); }
        var tuOk = val('m_stage') === 'end_exposure' && lowest != null && isFinite(std) && lowest < std && L.topups_allowed && !L.topup_done && L.topup_min != null && lowest >= L.topup_min;
        $('m_tu').hidden = !tuOk;
        if (tuOk && !$('m_tukg').dataset.touched) { $('m_tukg').value = topKg(lowest); }
        if (tuOk && !$('m_tuat').value) { $('m_tuat').value = val('m_at'); }
        $('m_sum').innerHTML = good.length ? 'Lowest reading <strong>' + lowest + '</strong> g/m3 against the standard ' + (isFinite(std) ? std.toFixed(2) : 'n/a') + ' &middot; ' + (low ? '<strong>' + low + ' reading(s) below the standard</strong>' : 'all readings meet the standard') + (val('m_stage') === 'start_point' && eq != null && isFinite(eq) ? ' &middot; equilibrium ' + eqBadge(eq) + ' (must be 15% or less)' : '') + topUpNote(lowest, std) : '<span class="ap-muted">Enter the readings to see the checks.</span>';
      }
      $('m_tukg').oninput = function () { this.dataset.touched = '1'; };
      $('m_std').oninput = function () { dirty = true; check(); };
      $('m_reset').onclick = function () { dirty = false; if (calc != null) { $('m_std').value = String(Number(Number(calc).toFixed(4))); } check(); };
      $('m_at').onchange = function () { refresh(); ruleNote(); };
      $('m_at').oninput = ruleNote;
      $('m_stage').onchange = function () { $('m_eqw').hidden = val('m_stage') !== 'start_point'; ruleNote(); showCalc(L); refresh(); };
      $('m_eqw').hidden = val('m_stage') !== 'start_point';
      [].forEach.call(document.querySelectorAll('.m_rd'), function (i) { i.oninput = check; });
      $('m_rr').addEventListener('toggle', function () {
        if (!$('m_rr').open || $('m_rr').dataset.loaded) { return; }
        fetch('api/allpest/reckoner.php?dose=' + encodeURIComponent(T.dose_rate_used), {credentials: 'same-origin'}).then(function (r) { return r.json(); })
          .then(function (j) { $('m_rrb').className = ''; $('m_rrb').innerHTML = j.html || 'Not available.'; $('m_rr').dataset.loaded = '1'; }, function () { $('m_rrb').textContent = 'Could not load the ready reckoner.'; });
      });
      showCalc(L); ruleNote();
    });
  }

  // TLV is recorded at the end only, after ventilation, one value per container.
  function spost(data) {
    data.treatment_id = tid;
    return fetch('api/allpest/sign.php', {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not signed'); } return j; }); });
  }
  // The fumigator signs with the signature saved on their profile; only a click and a password check are needed.
  function signFumigator() {
    var has = doc.E.fumigator_has_signature;
    window.ApModal.open({title: 'Sign as fumigator-in-charge', saveLabel: 'Sign the ROF', body: '<p>' + (has ? 'Your saved signature will be applied to this record.' : 'You have no saved signature image on your profile, so the signature is recorded by name. Ask the office to add yours.') + '</p><p class="ap-muted">Signing locks the record. The supervising officer then signs on the sign pad.</p>' +
        fld('Your password', '<input id="m_pw" type="password" autocomplete="current-password">') + fld('Authenticator code (only if your account uses an authenticator app)', '<input id="m_mfa" inputmode="numeric" autocomplete="one-time-code">'),
      onSave: function () { return spost({action: 'fumigator_sign', password: val('m_pw'), mfa_code: val('m_mfa')}).then(function (r) { saved(); say(r && r.recorded === false ? 'Your signature is already on this record.' : 'Signed. The record is now locked; the supervising officer signs next.'); }); }});
  }
  // The supervising officer draws on the technician's device.
  function signOfficer() {
    window.apLoadSignPad().then(function () {
      var pad = null;
      window.ApModal.open({title: 'Supervising officer signature', saveLabel: 'Record signature', body: fld('Officer name', '<input id="m_on">') + fld('Designation', '<input id="m_od" value="Biosecurity Officer">') +
        '<p class="ap-muted">Sign in the box below.</p><canvas id="m_pad" style="width:100%;height:180px;border:1px solid #888;border-radius:6px;background:#fff"></canvas><p><button type="button" class="ap-btn alt" id="m_padclr">Clear</button></p>',
        onSave: function () {
          var png = pad && pad.toPng(); if (!png) { return Promise.reject(new Error('The officer has not signed yet: draw the signature first.')); }
          return spost({action: 'officer_sign', name: val('m_on'), designation: val('m_od'), png: png}).then(function (r) { saved(); say(r && r.recorded === false ? 'An officer signature is already recorded.' : 'Officer signature recorded.'); });
        }});
      pad = window.ApSignPad($('m_pad')); $('m_padclr').onclick = function () { pad.clear(); };
    }, function () { say('Could not open the sign pad.', true); });
  }
  // Certificates: the fumigator issues them once the ROF is signed, then sends the supervising officer a private link to stamp them.
  function certificates() {
    var url = 'api/allpest/sign.php?treatment_id=' + encodeURIComponent(tid) + '&certs=1';
    fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      if (!Array.isArray(rows)) { throw new Error('bad'); }
      var list = (rows || []).map(function (c) { return '<tr><td><a href="api/allpest/sign.php?treatment_id=' + encodeURIComponent(tid) + '&certpdf=' + encodeURIComponent(c.number) + '" target="_blank" rel="noopener">' + esc(c.number) + ' (open PDF)</a></td><td>' + esc(c.container_no) + '</td><td>' + esc(c.status) + (c.emailed ? ' &middot; customer emailed' : '') + '</td></tr>'; }).join('');
      window.ApModal.open({title: 'Certificates', saveLabel: rows && rows.length ? 'Send to officer' : 'Issue certificates', body:
        (list ? '<table>' + list + '</table>' : '<p>No certificates issued yet. Issuing creates one for each container that passed.</p>') +
        (rows && rows.length ? fld('Officer email (filled in from the officer record when we have it; leave blank to get a link to copy)', '<input id="m_oem" type="email" autocomplete="off" value="' + esc((doc.E.officer && doc.E.officer.email) || '') + '"><div id="m_olink"></div>') + '<p class="ap-muted">The officer stamps each certificate in Acrobat and uploads it back. The customer is emailed once all are stamped.</p>' : ''),
        onSave: function () {
          if (!rows || !rows.length) { return spost({action: 'issue_certs'}).then(function () { saved(); say('Certificates issued.'); }); }
          return spost({action: 'officer_link', email: val('m_oem')}).then(function (r) {
            say(r.emailed ? 'Link emailed to the officer.' : 'Copy this link and send it to the officer: ' + r.url);
            $('m_olink').textContent = r.url; throw new Error(r.emailed ? 'Link emailed. You can close this window.' : 'Link created, copy it above.');
          });
        }});
    }).catch(function () { say('Could not load certificates.', true); });
  }
  function startVent() {
    window.ApModal.open({title: 'Start ventilation', saveLabel: 'Start ventilation', body: fld('Date and time ventilation started', '<input id="m_vat" type="datetime-local" value="' + nowLocal() + '">') + '<p class="ap-muted">Ventilation can start once the full exposure period (including any top-up extension) has run.</p>',
      onSave: function () { var at = val('m_vat'); if (!at) { return Promise.reject(new Error('Enter the date and time.')); } return tpost({action: 'ventilation', at: new Date(at).toISOString()}).then(saved); }});
  }
  function closeTreatment() {
    window.ApModal.open({title: 'Close treatment', saveLabel: 'Close treatment', body: '<p>Closing works out the result for every container from the end point readings and the TLV readings. It cannot be undone.</p>',
      onSave: function () { return tpost({action: 'close'}).then(function (r) { saved(); say('Closed: ' + (r && r.overall ? r.overall : 'done')); }); }});
  }
  function addTlv() {
    return fetch(TAPI + '?id=' + encodeURIComponent(tid) + '&live=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (T) {
      var multi = T.containers.length > 1, nm = {}; doc.B.containers.forEach(function (c) { nm[c.consignment_id] = c.container_no; });
      var body = fld('Date and time of the TLV reading', '<input id="m_tlvat" type="datetime-local" value="' + nowLocal() + '">') + '<p class="ap-muted">Must be 5 ppm or less.</p>' +
        T.containers.map(function (c) { return fld('TLV reading (ppm)' + (multi ? ' for ' + esc(nm[c.consignment_id] || '') : ''), '<input class="m_tlv" data-id="' + esc(c.id) + '" type="number" step="any"' + (c.tlv_ppm != null ? ' value="' + esc(c.tlv_ppm) + '"' : '') + '>'); }).join('');
      window.ApModal.open({title: 'Add TLV reading', saveLabel: 'Save TLV', body: body, onSave: function () {
        var at = val('m_tlvat'); if (!at) { return Promise.reject(new Error('Enter the date and time.')); }
        var p = Promise.resolve(); [].forEach.call(document.querySelectorAll('.m_tlv'), function (i) { if (i.value !== '') { p = p.then(function () { return tpost({action: 'tlv', container_id: i.dataset.id, ppm: i.value, at: new Date(at).toISOString()}); }); } });
        return p.then(saved);
      }});
    });
  }

  function editD() {
    window.ApModal.open({title: 'Add a temperature reading (°C)', saveLabel: 'Add row', body:
      fld('Date and time of the reading', '<input id="m_tat" type="datetime-local">') + '<div class="ap-grid">' + [1, 2, 3, 4, 5, 6, 7].map(function (n) { return fld('Probe ' + n, '<input class="m_tv" data-n="' + n + '" inputmode="decimal">'); }).join('') + '</div>' + fld('Initials of the fumigator who took the reading', '<input id="m_tini" maxlength="10">'),
      onSave: function () {
        var vals = {}; [].forEach.call(document.querySelectorAll('.m_tv'), function (i) { if (i.value.trim() !== '') { vals[i.dataset.n] = i.value; } });
        var at = val('m_tat'); if (!at) { return Promise.reject(new Error('Enter the date and time of the reading.')); }
        return post({action: 'temps', treatment_id: tid, values: JSON.stringify(vals), at: new Date(at).toISOString(), initials: val('m_tini')}).then(saved);
      }});
  }
  var opts = null;
  function fillSel(id, rows, label, filter) { $(id).innerHTML = rows.filter(filter || function () { return true; }).map(function (r) { return '<option value="' + esc(r.id) + '">' + esc(r[label]) + '</option>'; }).join(''); }
  function fillSched() { fillSel('n_sched', opts.schedules, 'name', function (s) { return s.treatment_type === $('n_type').value; }); }
  fetch(API + '?options=1', {credentials: 'same-origin'}).then(function (r) { return r.ok ? r.json() : null; }).then(function (o) {
    if (!o) { return; }
    opts = o;
    fillSel('n_tech', o.technicians, 'full_name'); fillSel('n_off', o.officers, 'full_name'); fillSched(); $('n_type').onchange = fillSched;
    var miss = []; if (!o.technicians.length) { miss.push('a technician'); } if (!o.officers.length) { miss.push('an officer'); } if (!o.schedules.length) { miss.push('a treatment schedule'); }
    if (miss.length) { $('needs').textContent = 'Before you can start a record, add ' + miss.join(', ') + ' from the All Pest menu (Technicians, Officers, Schedules).'; $('newform').querySelectorAll('label,button').forEach(function (e) { e.hidden = true; }); }
    $('n_go').onclick = function () {
      post({action: 'create', customer_name: $('n_name').value, customer_email: $('n_email').value, customer_address: $('n_addr').value, site_address: $('n_site').value, site_town: $('n_town').value, containers: $('n_cont').value,
        rof_type: $('n_type').value, schedule_id: $('n_sched').value, technician_id: $('n_tech').value, officer_id: $('n_off').value, enclosure_type: $('n_enc').value, fumigation_type: $('n_fum').value,
        scheduled_start: $('n_start').value ? new Date($('n_start').value).toISOString() : ''}).then(function (j) { say('Created ' + j.reference + ((j.treatment_ids || []).length > 1 ? ' with ' + j.treatment_ids.length + ' records, one per container' : '') + '.'); var c = document.querySelector('.ap-modal-cancel'); if (c) { c.click(); } load(j.treatment_id); }).catch(function (e) { say(e.message, true); });
    };
  }).catch(function () {});
  $('b_back').onclick = function () { $('doc').hidden = true; $('bar').hidden = true; $('pick').hidden = false; say(''); loadList(); };
  var pre = window.AP_ROF_NEXT || null; window.AP_ROF_NEXT = null;
  if (pre) { load(pre); }
  // The list: searched, filtered, sorted and paged on the server, so it stays quick with hundreds of fumigations.
  var page = 1, PER = 15, timer = null, SORTS = {ref: ['ref_asc', 'ref_desc'], client: ['client_asc', 'client_desc'], start: ['', 'start_asc']}, ARROW = {ref: [' ▲', ' ▼'], client: [' ▲', ' ▼'], start: [' ▼', ' ▲']};
  var STATUS = [['', 'All'], ['planned', 'Planned'], ['prechecked', 'Checked'], ['dosed', 'Dosed'], ['exposure', 'Exposure'], ['ventilating', 'Ventilating'], ['failed', 'Failed'], ['closed', 'Closed']];
  var TYPE = {general: 'Non-perishable', perishable: 'Perishable'};
  function drawChips(counts) {
    var all = 0; Object.keys(counts || {}).forEach(function (k) { all += counts[k]; });
    $('chips').innerHTML = STATUS.map(function (c) { var n = c[0] === '' ? all : (counts[c[0]] || 0); return '<button type="button" class="rl-chip' + ($('stf').value === c[0] ? ' on' : '') + '" data-st="' + c[0] + '">' + c[1] + '<b>' + n + '</b></button>'; }).join('');
  }
  function numbers(pages) {
    var out = [], set = {1: 1}; set[pages] = 1; for (var i = page - 2; i <= page + 2; i++) { if (i > 1 && i < pages) { set[i] = 1; } }
    var prev = 0; Object.keys(set).map(Number).sort(function (x, y) { return x - y; }).forEach(function (n) { if (n - prev > 1) { out.push('<span class="ap-muted">…</span>'); } out.push('<button type="button" data-pg="' + n + '"' + (n === page ? ' class="on" aria-current="page"' : '') + '>' + n + '</button>'); prev = n; });
    return out.join('');
  }
  // a picked day runs from local midnight; the server stores UTC, so send the day's edges as UTC times
  function dayStart(d, plus) {
    var m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(d || ''); if (!m) { return ''; }
    return new Date(+m[1], +m[2] - 1, +m[3] + plus, 0, 0, 0).toISOString().slice(0, 19).replace('T', ' ');
  }
  function loadList() {
    var url = TAPI + '?list=1&page=' + page + '&per=' + PER + '&q=' + encodeURIComponent($('q').value) + '&status=' + encodeURIComponent($('stf').value) + '&type=' + encodeURIComponent($('tyf').value) + '&origin=' + encodeURIComponent($('cof').value) + '&destination=' + encodeURIComponent($('cdf').value) + '&from=' + encodeURIComponent(dayStart($('df').value, 0)) + '&to=' + encodeURIComponent(dayStart($('dt').value, 1)) + '&sort=' + encodeURIComponent($('srt').value);
    fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      var rows = j.rows || [], total = j.total || 0, pages = Math.max(1, Math.ceil(total / PER));
      if (page > pages && total) { page = pages; return loadList(); }
      drawChips(j.counts || {});
      var cur = $('srt').value;
      function th(label, key) { var i = SORTS[key].indexOf(cur); return '<th data-s="' + key + '">' + label + (i < 0 ? '' : ARROW[key][i]) + '</th>'; }
      $('mine').innerHTML = rows.length ? '<table class="rl"><tbody><tr class="h">' + th('Reference', 'ref') + th('Client', 'client') + '<th>Site</th><th>Container no.</th><th>Commodity</th><th>Type</th><th>Status</th>' + th('Planned start', 'start') + '<th></th></tr>' +
        rows.map(function (t) {
          return '<tr class="r"><td class="ttl" data-l="Reference"><a href="#" data-id="' + esc(t.id) + '"><strong>' + esc(t.rof_no || t.reference) + '</strong></a></td><td data-l="Client">' + esc(t.customer_name) + '</td><td data-l="Site">' + esc(t.site_address) + '</td><td data-l="Containers">' + esc(t.container_nos || '') +
            '</td><td data-l="Commodity">' + esc(t.commodity || '') + '</td><td data-l="Type"><span class="ap-badge ty-' + esc(t.rof_type) + '">' + esc(TYPE[t.rof_type] || t.rof_type) + '</span></td><td data-l="Status"><span class="ap-badge st-' + esc(t.status) + '">' + esc(t.status) + '</span></td><td data-l="Planned start">' + esc(when(t.scheduled_start)) +
            '</td><td class="acts"><a class="ap-btn" href="#" data-id="' + esc(t.id) + '">Open</a> <a class="ap-btn alt" target="_blank" rel="noopener" href="' + API + '?id=' + encodeURIComponent(t.id) + '&pdf=1&view=1">PDF</a></td></tr>';
        }).join('') + '</tbody></table>' : '<p class="ap-muted">No records match. Try another status or clear the search.</p>';
      $('rltotal').textContent = total + ' record' + (total === 1 ? '' : 's');
      $('pgnums').innerHTML = total ? numbers(pages) : '';
      $('pginfo').textContent = total ? 'Showing ' + ((page - 1) * PER + 1) + '–' + Math.min(page * PER, total) + ' of ' + total : '';
      $('pgprev').disabled = page <= 1; $('pgnext').disabled = page >= pages;
    }).catch(function () { say('Could not load the records.', true); });
  }
  $('mine').onclick = function (ev) {
    var a = ev.target.closest('a[data-id]'); if (a && !a.target) { ev.preventDefault(); load(a.dataset.id); return; }
    var h = ev.target.closest('th[data-s]'); if (h) { var k = SORTS[h.dataset.s]; $('srt').value = $('srt').value === k[0] ? k[1] : k[0]; page = 1; loadList(); }
  };
  $('chips').onclick = function (ev) { var b = ev.target.closest('[data-st]'); if (b) { $('stf').value = b.dataset.st; page = 1; loadList(); } };
  $('pgnums').onclick = function (ev) { var b = ev.target.closest('[data-pg]'); if (b) { page = +b.dataset.pg; loadList(); } };
  $('q').oninput = function () { clearTimeout(timer); timer = setTimeout(function () { page = 1; loadList(); }, 300); };
  ['tyf', 'cof', 'cdf', 'df', 'dt', 'srt'].forEach(function (id) { $(id).onchange = function () { page = 1; loadList(); }; });
  $('pgsz').onchange = function () { PER = +this.value || 15; page = 1; loadList(); };
  $('pgprev').onclick = function () { if (page > 1) { page--; loadList(); } };
  $('pgnext').onclick = function () { page++; loadList(); };
  // A new fumigation is started from a button, in a modal; the form is moved into it and put back when it closes.
  $('newbtn').onclick = function () {
    window.apLoadModal().then(function () {
      $('newform').hidden = false;
      window.ApModal.open({title: 'Start a new fumigation', body: $('newform'), onClose: function () { $('newform').hidden = true; }});
    });
  };
  // the country list is the same one the request form uses; a record matches when any container has that origin or destination
  fetch('api/allpest/lookups_public.php', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
    var opts = (d.countries || []).map(function (n) { return '<option>' + esc(n) + '</option>'; }).join('');
    $('cof').innerHTML = '<option value="">Any origin</option>' + opts;
    $('cdf').innerHTML = '<option value="">Any destination</option>' + opts;
  }).catch(function () {});
  loadList();
})();
</script>
