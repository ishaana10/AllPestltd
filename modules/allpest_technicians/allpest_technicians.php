<?php
declare(strict_types=1);
/** Technicians, loaded inline in the StudioX shell (sidebar: All Pest > Technicians). Profiles with status badges, licence and certificate uploads with expiry dates, view and download, via api/allpest/technicians.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.technicians')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" hidden></span>
<style>
.ap-scope .tc-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .tc-msg:empty{visibility:hidden}
.ap-scope .tc-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}
.ap-scope .tc-top h2{margin:0}
.ap-scope .tc-hbadge{display:inline-block;vertical-align:middle;min-width:24px;padding:2px 9px;border-radius:99px;background:#dc2626;color:#fff;font-size:14px;font-weight:700;text-align:center}
.ap-scope .tc-alert{margin:0 0 14px;padding:12px 14px;border:1px solid #f59e0b;border-left-width:6px;border-radius:10px;background:#fffbeb;color:#7a4a00}
.ap-scope .tc-alert.bad{border-color:#dc2626;background:#fef2f2;color:#7a1b1b}
.ap-scope .tc-alert ul{margin:6px 0 0;padding-left:20px}
.ap-scope .tc-chips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ap-scope .tc-chips button{padding:6px 12px;border:1px solid #cbd5e1;border-radius:99px;background:#fff;font:inherit;font-size:14px;cursor:pointer}
.ap-scope .tc-chips button[aria-pressed="true"]{background:#1f6f43;border-color:#1f6f43;color:#fff}
.ap-scope .tc-find{margin:0 0 12px}.ap-scope .tc-find input{width:100%;box-sizing:border-box}
.ap-scope .tc-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700;white-space:nowrap}
.ap-scope .tc-acts{white-space:nowrap}.ap-scope .tc-acts .ap-btn{padding:6px 10px;font-size:13px;min-height:0;margin:0 2px 2px 0}
.ap-scope .tc-sub{display:block;font-size:12px;color:#64748b;font-weight:400}
.ap-scope .tc-form .ap-field input,.ap-scope .tc-form .ap-field select{width:100%;box-sizing:border-box}
.ap-scope .sg-prev{display:flex;align-items:center;justify-content:center;min-height:110px;padding:10px;border:1px dashed #94a3b8;border-radius:12px;background:repeating-conic-gradient(#f1f5f9 0 25%,#fff 0 50%) 0 0/16px 16px}
.ap-scope .sg-prev img{max-width:100%;max-height:150px}
.ap-scope .sg-tabs{display:flex;gap:6px;margin:14px 0 10px}.ap-scope .sg-tabs button{flex:1;padding:9px 12px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;font:inherit;font-weight:600;cursor:pointer}
.ap-scope .sg-tabs button[aria-pressed="true"]{background:#0f766e;border-color:#0f766e;color:#fff}
.ap-scope .sg-pad{width:100%;height:170px;border:2px dashed #94a3b8;border-radius:12px;background:#fff;touch-action:none}
.ap-scope .sg-note{font-size:13px;color:#64748b;margin:8px 0 0}
@media(max-width:720px){.ap-scope input,.ap-scope select{font-size:16px}}
</style>
<div class="ap-scope">
  <h1>Technicians <span id="hbadge" class="tc-hbadge" hidden></span></h1>
  <p id="msg" class="ap-muted tc-msg" role="status" aria-live="polite"></p>
  <div id="alert" class="tc-alert" role="alert" hidden></div>
  <div class="ap-card">
    <div class="tc-top"><h2>Technician profiles</h2><button class="ap-btn" id="n_go" type="button">+ Add technician</button></div>
    <div class="tc-chips" id="tc-chips" role="group" aria-label="Filter by status"></div>
    <div class="tc-find"><input id="q" type="search" placeholder="Search name, registration or phone" aria-label="Search technicians"></div>
    <div id="tc-list">Loading…</div>
    <p class="ap-muted">The badge follows the registration expiry and the latest licence and certificate of each kind. A renewed document replaces the old one. The office is emailed a month before, a week before and once something has expired. A technician whose registration has expired cannot sign certificates.</p>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/technicians.php', msg = document.getElementById('msg'), box = document.getElementById('tc-list'), chips = document.getElementById('tc-chips'), data = {items: [], counts: {}}, filt = 'all', term = '', users = null;
  var LOOK = {expired: ['Expired', '#fde8e8', '#7a1b1b'], no_date: ['No registration expiry', '#fde8e8', '#7a1b1b'], due_soon: ['Due soon', '#fff4d6', '#7a5200'], ok: ['In date', '#e3f5e8', '#14532d'], out: ['Inactive', '#eef2ee', '#475569'], none: ['No expiry', '#eef2ee', '#475569']};
  var KIND = {licence: 'Licence', certificate: 'Certificate', registration: 'Registration', other: 'Other'};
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
  function dd(s) { return s ? esc(s) : '<span class="ap-muted">none</span>'; }
  function words(i) {
    if (i.state === 'out' || i.days == null) { return i.state === 'no_date' ? 'It cannot sign until a registration expiry is set' : ''; }
    var d = Number(i.days), what = (KIND[i.reason] || 'document').toLowerCase();
    return d < 0 ? what + ' expired ' + Math.abs(d) + ' day' + (d === -1 ? '' : 's') + ' ago' : (d === 0 ? what + ' expires today' : what + ' expires in ' + d + ' day' + (d === 1 ? '' : 's'));
  }
  function pill(i) { var l = LOOK[i.state] || LOOK.ok; return '<span class="tc-pill" style="background:' + l[1] + ';color:' + l[2] + '">' + l[0] + '</span><span class="tc-sub">' + esc(words(i)) + '</span>'; }
  function drawChips() {
    var c = data.counts || {}, defs = [['all', 'All (' + data.items.length + ')'], ['attention', 'Needs attention (' + (data.attention || 0) + ')'], ['ok', 'In date (' + (c.ok || 0) + ')'], ['out', 'Inactive (' + (c.out || 0) + ')']];
    chips.innerHTML = defs.map(function (d) { return '<button type="button" data-f="' + d[0] + '" aria-pressed="' + (filt === d[0]) + '">' + esc(d[1]) + '</button>'; }).join('');
  }
  function shown() {
    var t = term.toLowerCase();
    return data.items.filter(function (i) {
      if (filt === 'attention' && !(i.state === 'due_soon' || i.state === 'expired' || i.state === 'no_date')) { return false; }
      if ((filt === 'ok' || filt === 'out') && i.state !== filt) { return false; }
      return !t || [i.full_name, i.registration_no, i.phone, i.email].join(' ').toLowerCase().indexOf(t) >= 0;
    });
  }
  function draw() {
    var need = data.items.filter(function (i) { return i.state === 'due_soon' || i.state === 'expired' || i.state === 'no_date'; }), hb = document.getElementById('hbadge'), al = document.getElementById('alert');
    hb.hidden = !need.length; hb.textContent = need.length; hb.title = need.length + ' technician' + (need.length === 1 ? '' : 's') + ' need attention';
    al.hidden = !need.length; al.className = 'tc-alert' + (need.some(function (i) { return i.state !== 'due_soon'; }) ? ' bad' : '');
    al.innerHTML = need.length ? '<strong>' + (need.length === 1 ? '1 technician needs' : need.length + ' technicians need') + ' attention.</strong><ul>' + need.map(function (i) { return '<li><strong>' + esc(i.full_name) + '</strong>: ' + esc((LOOK[i.state] || LOOK.ok)[0].toLowerCase()) + (words(i) ? ', ' + esc(words(i)) : '') + '</li>'; }).join('') + '</ul>' : '';
    drawChips();
    var rows = shown();
    if (!data.items.length) { box.innerHTML = '<p class="ap-muted">No technicians yet. Press Add technician.</p>'; return; }
    if (!rows.length) { box.innerHTML = '<p class="ap-muted">Nothing matches.</p>'; return; }
    box.innerHTML = '<table class="ap-table"><tr><th>Technician</th><th>Status</th><th>Registration</th><th>Documents</th><th></th></tr>' + rows.map(function (i) {
      return '<tr><td><strong>' + esc(i.full_name) + '</strong><span class="tc-sub">' + esc([i.phone, i.email].filter(Boolean).join(' · ')) + '</span>' + (i.signature_file_id ? '' : '<span class="tc-sub" style="color:#b45309">No signature on file</span>') + '</td><td>' + pill(i) + '</td><td>' + esc(i.registration_no || '') + '<span class="tc-sub">expires ' + (i.registration_expiry ? esc(i.registration_expiry) : 'not set') + '</span></td><td>' + i.docs + '</td>' +
        '<td class="tc-acts"><button type="button" class="ap-btn" data-act="docs" data-id="' + esc(i.id) + '">Documents' + (i.docs ? ' (' + i.docs + ')' : '') + '</button><button type="button" class="ap-btn alt" data-act="sig" data-id="' + esc(i.id) + '">' + (i.signature_file_id ? 'Signature \u2713' : 'Add signature') + '</button><button type="button" class="ap-btn alt" data-act="edit" data-id="' + esc(i.id) + '">Edit</button></td></tr>';
    }).join('') + '</table>';
    if (window.ApCards) { window.ApCards.scan(); }
  }
  function load() {
    return fetch(api + '?view=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !Array.isArray(d.items)) { throw new Error('bad'); }
      data = d; draw();
    }).catch(function () { say('Could not load the technicians.', true); });
  }
  function getUsers() {
    if (users) { return Promise.resolve(users); }
    return fetch(api + '?users=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (u) { users = Array.isArray(u) ? u : []; return users; }).catch(function () { users = []; return users; });
  }
  function addOrEdit(i) {
    getUsers().then(function (us) {
      i = i || {}; var v = function (k) { return esc(i[k] == null ? '' : i[k]); };
      var opts = '<option value="">Not linked</option>' + us.map(function (u) { return '<option value="' + esc(u.id) + '"' + (String(u.id) === String(i.user_id || '') ? ' selected' : '') + '>' + esc(u.name) + '</option>'; }).join('');
      modal({title: i.id ? 'Edit ' + i.full_name : 'Add technician', saveLabel: i.id ? 'Save' : 'Add',
        body: '<div class="tc-form"><label class="ap-field"><span>Full name</span><input id="m_name" maxlength="150" value="' + v('full_name') + '"></label>' +
          '<div class="ap-grid"><label class="ap-field"><span>Phone</span><input id="m_phone" maxlength="40" value="' + v('phone') + '"></label><label class="ap-field"><span>Email</span><input id="m_email" type="email" maxlength="200" value="' + v('email') + '"></label></div>' +
          '<div class="ap-grid"><label class="ap-field"><span>Registration no.</span><input id="m_reg" maxlength="80" value="' + v('registration_no') + '"></label><label class="ap-field"><span>Registration expiry</span><input id="m_exp" type="date" value="' + v('registration_expiry') + '"></label><label class="ap-field"><span>Accreditation no.</span><input id="m_acc" maxlength="80" value="' + v('accreditation_no') + '"></label></div>' +
          '<div class="ap-grid"><label class="ap-field"><span>StudioX login (so they can sign in and sign)</span><select id="m_user">' + opts + '</select></label><label class="ap-field"><span>Status</span><select id="m_status"><option value="active"' + (i.status === 'inactive' ? '' : ' selected') + '>Active</option><option value="inactive"' + (i.status === 'inactive' ? ' selected' : '') + '>Inactive</option></select></label></div></div>',
        onSave: function (m) {
          var g = function (id) { return m.el.querySelector(id).value.trim(); };
          return post({action: 'save', technician_id: i.id || '', full_name: g('#m_name'), phone: g('#m_phone'), email: g('#m_email'), registration_no: g('#m_reg'), registration_expiry: g('#m_exp'), accreditation_no: g('#m_acc'), user_id: g('#m_user'), status: g('#m_status')}).then(function () { say(i.id ? 'Saved.' : 'Technician added.'); load(); });
        }}).then(function (m) { if (m) { m.el.querySelector('#m_name').focus(); } });
    });
  }
  function upload(file) {
    var fd = new FormData(); fd.append('file', file); fd.append('purpose', 'technician_cert');
    return fetch('api/allpest/upload.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.file_id) { throw new Error(j.error || 'The file could not be uploaded.'); } return j.file_id; }); });
  }
  function fileUrl(id, dl) { return 'api/allpest/file.php?id=' + encodeURIComponent(id) + (dl ? '&dl=1' : ''); }
  function docs(t) {
    fetch(api + '?documents=1&technician_id=' + encodeURIComponent(t.id), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      var list = rows.length ? '<table class="ap-table ap-nocards"><tr><th>Document</th><th>Expires</th><th></th></tr>' + rows.map(function (r, n) {
        var l = LOOK[r.state] || LOOK.none;
        return '<tr><td><strong>' + esc(KIND[r.kind] || 'Other') + '</strong>' + (r.label ? ': ' + esc(r.label) : '') + (r.doc_no ? ' <span class="tc-sub">No. ' + esc(r.doc_no) + '</span>' : '') + '<span class="tc-sub">' + esc(r.file_name || '') + '</span></td><td>' + (r.expires_on ? esc(r.expires_on) + ' <span class="tc-pill" style="background:' + l[1] + ';color:' + l[2] + '">' + l[0] + '</span>' : '<span class="ap-muted">no expiry</span>') + '</td><td class="tc-acts"><button type="button" class="ap-btn alt" data-view="' + n + '">View</button> <a class="ap-btn alt" href="' + fileUrl(r.file_id, true) + '" download>Download</a></td></tr>';
      }).join('') + '</table>' : '<p class="ap-muted">No documents yet. Upload the licence and certificates below.</p>';
      modal({title: 'Documents: ' + t.full_name, saveLabel: 'Upload',
        body: '<div class="tc-form"><div style="overflow-x:auto">' + list + '</div><hr><div class="ap-grid"><label class="ap-field"><span>Type</span><select id="m_kind"><option value="licence">Licence</option><option value="certificate">Certificate</option><option value="registration">Registration</option><option value="other">Other</option></select></label><label class="ap-field"><span>Number (optional)</span><input id="m_no" maxlength="80"></label><label class="ap-field"><span>Expiry date</span><input id="m_exp" type="date"></label></div>' +
          '<label class="ap-field"><span>File (PDF or photo, compressed when saved)</span><input id="m_file" type="file" accept="application/pdf,image/*"></label><label class="ap-field"><span>Name (optional)</span><input id="m_lbl" maxlength="100" placeholder="e.g. Methyl bromide fumigator licence"></label><p class="ap-muted">When you renew, upload the new one with its new expiry date. The newest expiry of each type is what counts.</p></div>',
        onSave: function (m) {
          var f = m.el.querySelector('#m_file').files[0]; if (!f) { return Promise.reject(new Error('Choose a file first.')); }
          var g = function (id) { return m.el.querySelector(id).value.trim(); };
          return upload(f).then(function (fid) { return post({action: 'add_document', technician_id: t.id, file_id: fid, kind: g('#m_kind'), doc_no: g('#m_no'), expires_on: g('#m_exp'), label: g('#m_lbl')}); }).then(function () { say('Document saved.'); load(); });
        }}).then(function (m) {
        if (!m) { return; }
        m.el.addEventListener('click', function (ev) {
          var b = ev.target.closest('[data-view]'); if (!b) { return; }
          var items = rows.map(function (r) { return {id: r.file_id, base: 'api/allpest/file.php', title: (KIND[r.kind] || 'Document') + (r.label ? ': ' + r.label : '')}; });
          if (window.NuViewer) { NuViewer.openList(items, +b.dataset.view); } else { window.open(fileUrl(rows[+b.dataset.view].file_id), '_blank', 'noopener'); }
        });
      });
    }).catch(function () { say('Could not load the documents.', true); });
  }

  function loadPad() {
    return window.ApSignPad ? Promise.resolve() : new Promise(function (res, rej) {
      var s = document.createElement('script'); s.src = 'assets/js/allpest/signpad.js?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/signpad.js'); ?>'; s.onload = res; s.onerror = rej; document.head.appendChild(s);
    });
  }
  function sig(t) {
    var mode = 'photo', pad = null, cur = t.signature_file_id;
    var cp = cur ? '<img alt="Current signature" src="' + fileUrl(cur) + '&t=' + Date.now() + '">' : '<span class="ap-muted">No signature on file yet</span>';
    modal({title: 'Signature: ' + t.full_name, saveLabel: 'Save signature',
      body: '<div class="tc-form"><div class="sg-prev" id="sg_prev">' + cp + '</div>' +
        '<div class="sg-tabs" role="group" aria-label="How to add the signature"><button type="button" data-m="photo" aria-pressed="true">Upload a photo</button><button type="button" data-m="draw" aria-pressed="false">Draw it</button></div>' +
        '<div id="sg_photo"><label class="ap-field"><span>Photo or scan of the signature</span><input id="sg_file" type="file" accept="image/*"></label><p class="sg-note">Sign with a dark pen on plain white paper, in good light, and fill the picture with the signature. The paper is removed automatically so only the ink prints.</p></div>' +
        '<div id="sg_draw" hidden><canvas class="sg-pad" id="sg_pad"></canvas><p class="sg-note">Sign in the box with a finger, stylus or mouse. <button type="button" class="ap-btn alt" id="sg_clear" style="min-height:0;padding:4px 12px;font-size:13px">Clear</button></p></div>' +
        (cur ? '<p><button type="button" class="ap-btn warn" id="sg_remove" style="min-height:0;padding:6px 12px;font-size:13px">Remove the stored signature</button></p>' : '') + '</div>',
      onSave: function (m) {
        var done = function () { say('Signature saved for ' + t.full_name + '.'); load(); };
        if (mode === 'photo') {
          var f = m.el.querySelector('#sg_file').files[0]; if (!f) { return Promise.reject(new Error('Choose a photo of the signature first.')); }
          var fd = new FormData(); fd.append('action', 'set_signature'); fd.append('technician_id', t.id); fd.append('file', f);
          return fetch(api, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'The signature could not be saved.'); } done(); }); });
        }
        var png = pad && pad.toPng(); if (!png) { return Promise.reject(new Error('Draw the signature in the box first.')); }
        return post({action: 'set_signature', technician_id: t.id, png: png}).then(done);
      }}).then(function (m) {
      if (!m) { return; }
      var prev = m.el.querySelector('#sg_prev'), pf = m.el.querySelector('#sg_file');
      pf.addEventListener('change', function () {
        var f = pf.files[0]; if (!f) { return; }
        var u = URL.createObjectURL(f); prev.innerHTML = '<img alt="Chosen picture" src="' + u + '">';
      });
      m.el.querySelectorAll('[data-m]').forEach(function (b) {
        b.addEventListener('click', function () {
          mode = b.dataset.m;
          m.el.querySelectorAll('[data-m]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
          m.el.querySelector('#sg_photo').hidden = mode !== 'photo'; m.el.querySelector('#sg_draw').hidden = mode !== 'draw';
          if (mode === 'draw' && !pad) { loadPad().then(function () { pad = window.ApSignPad(m.el.querySelector('#sg_pad')); }, function () { m.setError('The drawing pad could not load. Reload the page.'); }); }
        });
      });
      m.el.querySelector('#sg_clear').addEventListener('click', function () { if (pad) { pad.clear(); } });
      var rm = m.el.querySelector('#sg_remove');
      if (rm) { rm.addEventListener('click', function () { post({action: 'clear_signature', technician_id: t.id}).then(function () { say('Signature removed.'); m.close(); load(); }, function (e) { m.setError(e.message); }); }); }
    });
  }
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]'); if (!b) { return; }
    var i = item(b.dataset.id); if (!i) { return; }
    ({docs: docs, edit: addOrEdit, sig: sig})[b.dataset.act](i);
  });
  chips.addEventListener('click', function (ev) { var b = ev.target.closest('[data-f]'); if (b) { filt = b.dataset.f; draw(); } });
  document.getElementById('q').addEventListener('input', function (ev) { term = ev.target.value; draw(); });
  document.getElementById('n_go').addEventListener('click', function () { addOrEdit(null); });
  load();
})();
</script>
