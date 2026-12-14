<?php
declare(strict_types=1);
/** Equipment, loaded inline in the StudioX shell (sidebar: All Pest > Equipment). Status from the calibration and expiry dates, calibration records with the certificate file, edit and service log, via api/allpest/equipment.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.equipment')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" hidden></span>
<style>
.ap-scope .eq-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .eq-msg:empty{visibility:hidden}
.ap-scope .eq-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}
.ap-scope .eq-top h2{margin:0}
.ap-scope .eq-hbadge{display:inline-block;vertical-align:middle;min-width:24px;padding:2px 9px;border-radius:99px;background:#dc2626;color:#fff;font-size:14px;font-weight:700;text-align:center}
.ap-scope .eq-alert{margin:0 0 14px;padding:12px 14px;border:1px solid #f59e0b;border-left-width:6px;border-radius:10px;background:#fffbeb;color:#7a4a00}
.ap-scope .eq-alert.bad{border-color:#dc2626;background:#fef2f2;color:#7a1b1b}
.ap-scope .eq-alert ul{margin:6px 0 0;padding-left:20px}
.ap-scope .eq-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ap-scope .eq-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .eq-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .eq-find{display:grid;grid-template-columns:1fr;gap:8px;margin:0 0 12px}
.ap-scope .eq-find input{width:100%;box-sizing:border-box}
.ap-scope .eq-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700;white-space:nowrap}
.ap-scope .eq-acts{white-space:nowrap}.ap-scope .eq-acts .ap-btn{padding:6px 10px;font-size:13px;min-height:0;margin:0 2px 2px 0}
.ap-scope .eq-sub{display:block;font-size:12px;color:#64748b;font-weight:400}
.ap-scope .eq-form .ap-field input,.ap-scope .eq-form .ap-field select,.ap-scope .eq-form .ap-field textarea{width:100%;box-sizing:border-box}
@media(max-width:720px){.ap-scope input,.ap-scope select,.ap-scope textarea{font-size:16px}}
</style>
<div class="ap-scope">
  <h1>Equipment <span id="hbadge" class="eq-hbadge" hidden></span></h1>
  <p id="msg" class="ap-muted eq-msg" role="status" aria-live="polite"></p>
  <div id="alert" class="eq-alert" role="alert" hidden></div>
  <div class="ap-card">
    <div class="eq-top"><h2>Equipment list</h2><button class="ap-btn" id="n_go" type="button">+ Add equipment</button></div>
    <div class="eq-chips" id="eq-chips" role="group" aria-label="Filter by status"></div>
    <div class="eq-find"><input id="q" type="search" placeholder="Search name, serial, make or location" aria-label="Search equipment"></div>
    <div id="eq-list">Loading…</div>
    <p class="ap-muted">Calibration due and Expiry are watched separately. The office is emailed a month before, a week before and once a date has passed. Equipment that is overdue, expired or out of service cannot be picked for a treatment. Upload the calibration certificate when you record a calibration.</p>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/equipment.php', msg = document.getElementById('msg'), box = document.getElementById('eq-list'), chips = document.getElementById('eq-chips'), data = {items: [], counts: {}}, filt = 'all', term = '';
  var LOOK = {expired: ['Expired', '#fde8e8', '#7a1b1b'], overdue: ['Calibration overdue', '#fde8e8', '#7a1b1b'], due_soon: ['Due soon', '#fff4d6', '#7a5200'], ok: ['In date', '#e3f5e8', '#14532d'], no_date: ['No date set', '#eef2ee', '#475569'], out: ['Out of service', '#eef2ee', '#475569']};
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
  function item(id) { return data.items.filter(function (i) { return i.id === id; })[0]; }
  function today() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function dd(s) { return s ? esc(s) : '<span class="ap-muted">none</span>'; }
  function words(i) {
    if (i.state === 'out') { return esc(({discarded: 'Discarded', replaced: 'Replaced', in_repair: 'In repair'})[i.status] || i.status); }
    if (i.days == null) { return ''; }
    var d = Number(i.days), what = i.reason === 'expiry' ? 'expiry' : 'calibration';
    return d < 0 ? Math.abs(d) + ' day' + (d === -1 ? '' : 's') + ' past ' + what : (d === 0 ? what + ' today' : d + ' day' + (d === 1 ? '' : 's') + ' to ' + what);
  }
  function pill(i) { var l = LOOK[i.state] || LOOK.ok; return '<span class="eq-pill" style="background:' + l[1] + ';color:' + l[2] + '">' + l[0] + '</span><span class="eq-sub">' + words(i) + '</span>'; }
  function drawChips() {
    var c = data.counts || {}, all = data.items.length, defs = [['all', 'All (' + all + ')'], ['attention', 'Needs attention (' + (data.attention || 0) + ')'], ['ok', 'In date (' + (c.ok || 0) + ')'], ['out', 'Out of service (' + (c.out || 0) + ')']];
    chips.innerHTML = defs.map(function (d) { return '<button type="button" data-f="' + d[0] + '" aria-pressed="' + (filt === d[0]) + '">' + esc(d[1]) + '</button>'; }).join('');
  }
  function shown() {
    var t = term.toLowerCase();
    return data.items.filter(function (i) {
      if (filt === 'attention' && !(i.state === 'due_soon' || i.state === 'overdue' || i.state === 'expired')) { return false; }
      if ((filt === 'ok' || filt === 'out') && i.state !== filt) { return false; }
      return !t || [i.name, i.serial_no, i.make_model, i.location, i.kind].join(' ').toLowerCase().indexOf(t) >= 0;
    });
  }
  function draw() {
    var need = data.items.filter(function (i) { return i.state === 'due_soon' || i.state === 'overdue' || i.state === 'expired'; }), hb = document.getElementById('hbadge'), al = document.getElementById('alert');
    hb.hidden = !need.length; hb.textContent = need.length; hb.title = need.length + ' item' + (need.length === 1 ? '' : 's') + ' need attention';
    al.hidden = !need.length; al.className = 'eq-alert' + (need.some(function (i) { return i.state !== 'due_soon'; }) ? ' bad' : '');
    al.innerHTML = need.length ? '<strong>' + (need.length === 1 ? '1 item needs' : need.length + ' items need') + ' attention.</strong><ul>' + need.map(function (i) { return '<li><strong>' + esc(i.name) + '</strong>: ' + esc((LOOK[i.state] || LOOK.ok)[0].toLowerCase()) + ', ' + words(i) + '</li>'; }).join('') + '</ul>' : '';
    drawChips();
    var rows = shown();
    if (!data.items.length) { box.innerHTML = '<p class="ap-muted">No equipment yet. Press Add equipment.</p>'; return; }
    if (!rows.length) { box.innerHTML = '<p class="ap-muted">Nothing matches.</p>'; return; }
    box.innerHTML = '<table class="ap-table"><tr><th>Equipment</th><th>Status</th><th>Calibration due</th><th>Expiry</th><th>Records</th><th></th></tr>' + rows.map(function (i) {
      return '<tr><td><strong>' + esc(i.name) + '</strong><span class="eq-sub">' + esc(i.kind) + (i.serial_no ? ' · serial ' + esc(i.serial_no) : '') + (i.make_model ? ' · ' + esc(i.make_model) : '') + (i.location ? ' · ' + esc(i.location) : '') + '</span></td><td>' + pill(i) + '</td><td>' + dd(i.next_audit_due) + (i.last_calibrated_on ? '<span class="eq-sub">last done ' + esc(i.last_calibrated_on) + '</span>' : '') + '</td><td>' + dd(i.expiry_date) + '</td><td>' + i.records + '</td>' +
        '<td class="eq-acts"><button type="button" class="ap-btn" data-act="calibrate" data-id="' + esc(i.id) + '">Calibrate</button><button type="button" class="ap-btn alt" data-act="records" data-id="' + esc(i.id) + '">Records</button><button type="button" class="ap-btn alt" data-act="docs" data-id="' + esc(i.id) + '">Documents' + (i.docs ? ' (' + i.docs + ')' : '') + '</button><button type="button" class="ap-btn alt" data-act="edit" data-id="' + esc(i.id) + '">Edit</button><button type="button" class="ap-btn alt" data-act="service" data-id="' + esc(i.id) + '">Service</button></td></tr>';
    }).join('') + '</table>';
    if (window.ApCards) { window.ApCards.scan(); }
  }
  function load() {
    return fetch(api + '?view=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !Array.isArray(d.items)) { throw new Error('bad'); }
      data = d; draw();
    }).catch(function () { say('Could not load the equipment.', true); });
  }
  function fields(i) {
    i = i || {}; var v = function (k) { return esc(i[k] == null ? '' : i[k]); };
    return '<div class="eq-form"><div class="ap-grid"><label class="ap-field"><span>Kind</span><input id="m_kind" list="eq-kinds" maxlength="40" value="' + v('kind') + '" placeholder="e.g. detector"><datalist id="eq-kinds"><option>detector</option><option>fan</option><option>fumigation sheet</option><option>gas monitor</option><option>scale</option><option>respirator</option></datalist></label>' +
      '<label class="ap-field"><span>Name</span><input id="m_name" maxlength="150" value="' + v('name') + '"></label></div>' +
      '<div class="ap-grid"><label class="ap-field"><span>Serial number</span><input id="m_serial" maxlength="100" value="' + v('serial_no') + '"></label><label class="ap-field"><span>Make and model</span><input id="m_make" maxlength="150" value="' + v('make_model') + '"></label><label class="ap-field"><span>Where it is kept</span><input id="m_loc" maxlength="150" value="' + v('location') + '"></label></div>' +
      '<div class="ap-grid"><label class="ap-field"><span>Calibration due</span><input id="m_due" type="date" value="' + v('next_audit_due') + '"></label><label class="ap-field"><span>Calibrate every (months)</span><input id="m_int" inputmode="numeric" value="' + v('calibration_interval_months') + '" placeholder="e.g. 6"></label><label class="ap-field"><span>Expiry date</span><input id="m_exp" type="date" value="' + v('expiry_date') + '"></label></div>' +
      '<label class="ap-field"><span>Notes</span><textarea id="m_notes" rows="2">' + v('notes') + '</textarea></label></div>';
  }
  function read(m) {
    var g = function (id) { return m.el.querySelector(id).value.trim(); };
    return {kind: g('#m_kind'), name: g('#m_name'), serial_no: g('#m_serial'), make_model: g('#m_make'), location: g('#m_loc'), next_audit_due: g('#m_due'), calibration_interval_months: g('#m_int'), expiry_date: g('#m_exp'), notes: g('#m_notes')};
  }
  function addOrEdit(i) {
    modal({title: i ? 'Edit ' + i.name : 'Add equipment', saveLabel: i ? 'Save' : 'Add', body: fields(i), onSave: function (m) {
      var d = read(m); d.action = i ? 'update' : 'create'; if (i) { d.equipment_id = i.id; }
      return post(d).then(function () { say(i ? 'Saved.' : 'Equipment added.'); load(); });
    }}).then(function (m) { if (m) { m.el.querySelector('#m_name').focus(); } });
  }
  function upload(file) {
    var fd = new FormData(); fd.append('file', file); fd.append('purpose', 'equipment');
    return fetch('api/allpest/upload.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.file_id) { throw new Error(j.error || 'The certificate could not be uploaded.'); } return j.file_id; }); });
  }
  function fileUrl(id, dl) { return 'api/allpest/file.php?id=' + encodeURIComponent(id) + (dl ? '&dl=1' : ''); }
  function docs(i) {
    fetch(api + '?documents=1&equipment_id=' + encodeURIComponent(i.id), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      var list = rows.length ? '<table class="ap-table ap-nocards"><tr><th>Document</th><th>Added</th><th></th></tr>' + rows.map(function (r, n) {
        return '<tr><td>' + esc(r.label || r.file_name) + '<span class="eq-sub">' + esc(r.file_name || '') + '</span></td><td>' + esc(String(r.created_at || '').slice(0, 10)) + '</td><td class="eq-acts"><button type="button" class="ap-btn alt" data-view="' + n + '">View</button> <a class="ap-btn alt" href="' + fileUrl(r.file_id, true) + '" download>Download</a></td></tr>';
      }).join('') + '</table>' : '<p class="ap-muted">No documents yet. Upload the calibration certificate below.</p>';
      modal({title: 'Documents: ' + i.name, saveLabel: 'Upload',
        body: '<div class="eq-form"><div style="overflow-x:auto">' + list + '</div><hr><label class="ap-field"><span>Calibration certificate or other document (PDF or photo, compressed when saved)</span><input id="m_file" type="file" accept="application/pdf,image/*"></label><label class="ap-field"><span>Label (optional)</span><input id="m_lbl" maxlength="150" placeholder="e.g. Calibration certificate Dec 2026"></label><p class="ap-muted">To record a calibration with its date and result, use Calibrate instead.</p></div>',
        onSave: function (m) {
          var f = m.el.querySelector('#m_file').files[0]; if (!f) { return Promise.reject(new Error('Choose a file first.')); }
          return upload(f).then(function (fid) { return post({action: 'attach', equipment_id: i.id, file_id: fid, label: m.el.querySelector('#m_lbl').value}); }).then(function () { say('Document saved.'); load(); });
        }}).then(function (m) {
        if (!m) { return; }
        m.el.addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-view]'); if (!b) { return; }
          var items = rows.map(function (r) { return {id: r.file_id, base: 'api/allpest/file.php', title: r.label || r.file_name}; });
          if (window.NuViewer) { NuViewer.openList(items, +b.dataset.view); } else { window.open(fileUrl(rows[+b.dataset.view].file_id), '_blank', 'noopener'); }
        });
      });
    }).catch(function () { say('Could not load the documents.', true); });
  }
  function calibrate(i) {
    modal({title: 'Record a calibration: ' + i.name, saveLabel: 'Save calibration',
      body: '<div class="eq-form"><div class="ap-grid"><label class="ap-field"><span>Date calibrated</span><input id="m_done" type="date" value="' + today() + '" max="' + today() + '"></label><label class="ap-field"><span>Result</span><select id="m_res"><option value="pass">Pass</option><option value="adjusted">Adjusted, now passes</option><option value="fail">Fail (take out of service)</option></select></label><label class="ap-field"><span>Next due (optional)</span><input id="m_next" type="date"></label></div>' +
        '<p class="ap-muted">' + (i.calibration_interval_months ? 'Left empty, the next date is ' + esc(i.calibration_interval_months) + ' months after the calibration.' : 'Left empty, the due date stays as it is. Set a calibration interval with Edit to have it worked out for you.') + '</p>' +
        '<div class="ap-grid"><label class="ap-field"><span>Calibration provider</span><input id="m_prov" maxlength="150"></label><label class="ap-field"><span>Certificate no.</span><input id="m_cert" maxlength="80"></label></div>' +
        '<label class="ap-field"><span>Calibration certificate (PDF or photo)</span><input id="m_file" type="file" accept="application/pdf,image/*"></label><label class="ap-field"><span>Note</span><input id="m_note" maxlength="500"></label></div>',
      onSave: function (m) {
        var g = function (id) { return m.el.querySelector(id).value.trim(); }, f = m.el.querySelector('#m_file').files[0];
        return (f ? upload(f) : Promise.resolve('')).then(function (fid) {
          return post({action: 'calibration', equipment_id: i.id, done_on: g('#m_done'), result: g('#m_res'), next_due: g('#m_next'), provider: g('#m_prov'), certificate_no: g('#m_cert'), note: g('#m_note'), file_id: fid});
        }).then(function () { say('Calibration recorded for ' + i.name + '.'); load(); });
      }}).then(function (m) { if (m) { m.el.querySelector('#m_done').focus(); } });
  }
  function records(i) {
    fetch(api + '?records=1&equipment_id=' + encodeURIComponent(i.id), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      var RES = {pass: 'Pass', adjusted: 'Adjusted', fail: 'Fail'};
      var body = rows.length ? '<div style="overflow-x:auto"><table class="ap-table ap-nocards"><tr><th>Date</th><th>Result</th><th>Next due</th><th>Provider</th><th>Certificate</th><th>Note</th></tr>' + rows.map(function (r) {
        return '<tr><td>' + esc(r.done_on) + '</td><td>' + esc(RES[r.result] || r.result) + '</td><td>' + esc(r.next_due || '') + '</td><td>' + esc(r.provider || '') + '</td><td>' + (r.file_id ? esc(r.certificate_no || r.file_name || 'Certificate') + ' <a href="' + fileUrl(r.file_id, true) + '" download>Download</a>' : esc(r.certificate_no || '')) + '</td><td>' + esc(r.note || '') + '</td></tr>';
      }).join('') + '</table></div>' : '<p class="ap-muted">No calibration has been recorded yet.</p>';
      modal({title: 'Calibration records: ' + i.name, body: body, readOnly: true});
    }).catch(function () { say('Could not load the records.', true); });
  }
  function service(i) {
    modal({title: 'Service log: ' + i.name, saveLabel: 'Save',
      body: '<div class="eq-form"><label class="ap-field"><span>What happened</span><select id="m_k"><option value="repair">Sent for repair (out of service)</option><option value="replace">Replaced (out of service)</option><option value="discard">Discarded (out of service)</option><option value="audit">Checked and back in service</option></select></label><label class="ap-field"><span>Note</span><input id="m_n" maxlength="500"></label></div>',
      onSave: function (m) { return post({action: 'log', equipment_id: i.id, kind: m.el.querySelector('#m_k').value, note: m.el.querySelector('#m_n').value}).then(function () { say('Logged.'); load(); }); }});
  }
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]'); if (!b) { return; }
    var i = item(b.dataset.id); if (!i) { return; }
    ({calibrate: calibrate, records: records, docs: docs, edit: addOrEdit, service: service})[b.dataset.act](i);
  });
  chips.addEventListener('click', function (ev) { var b = ev.target.closest('[data-f]'); if (b) { filt = b.dataset.f; draw(); } });
  document.getElementById('q').addEventListener('input', function (ev) { term = ev.target.value; draw(); });
  document.getElementById('n_go').addEventListener('click', function () { addOrEdit(null); });
  load();
})();
</script>
