<?php
declare(strict_types=1);
/** Methyl bromide stock, loaded inline in the StudioX shell (sidebar: All Pest > Stock). Summary tiles, lots with balance and status, receive / adjust / history / new lot in popups, via api/allpest/stock.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.stock')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<span id="apv" data-v="<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/modal.js'); ?>" hidden></span>
<style>
.ap-scope .st-msg{position:sticky;top:0;z-index:5;margin:0 0 10px;padding:8px 12px;border-radius:8px;background:#f1f5f9;min-height:20px;font-size:14px}
.ap-scope .st-msg:empty{visibility:hidden}
.ap-scope .st-tiles{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 14px}
.ap-scope .st-tile{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
.ap-scope .st-tile b{display:block;font-size:24px;line-height:1.2}.ap-scope .st-tile span{font-size:13px;color:#475569}
.ap-scope .st-tile.warn{border-color:#f59e0b;background:#fffbeb}
.ap-scope .st-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 10px}
.ap-scope .st-top h2{margin:0}
.ap-scope .st-tabs{display:flex;gap:6px;border-bottom:1px solid #cbd5e1;margin:0 0 14px;overflow-x:auto}
.ap-scope .st-tabs button{flex:none;padding:10px 16px;border:0;border-bottom:3px solid transparent;background:none;font:inherit;font-weight:600;color:#475569;cursor:pointer;margin-bottom:-1px}
.ap-scope .st-tabs button[aria-selected="true"]{color:#0f172a;border-bottom-color:#1f6f43}
.ap-scope .st-hbadge{display:inline-block;vertical-align:middle;min-width:24px;padding:2px 9px;border-radius:99px;background:#dc2626;color:#fff;font-size:14px;font-weight:700;text-align:center}
.ap-scope .st-alert{margin:0 0 14px;padding:12px 14px;border:1px solid #f59e0b;border-left-width:6px;border-radius:10px;background:#fffbeb;color:#7a4a00}
.ap-scope .st-alert.bad{border-color:#dc2626;background:#fef2f2;color:#7a1b1b}
.ap-scope .st-alert ul{margin:6px 0 0;padding-left:20px}
.ap-scope .st-help{margin:0 0 12px;padding:10px 14px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
.ap-scope .st-help summary{cursor:pointer;font-weight:600}
.ap-scope .st-help ul{margin:8px 0 0;padding-left:20px}
.ap-scope .st-pill{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:700}
.ap-scope .st-acts{white-space:nowrap}.ap-scope .st-acts .ap-btn{padding:6px 10px;font-size:13px;min-height:0;margin:0 2px 2px 0}
.ap-scope .st-num{text-align:right;font-variant-numeric:tabular-nums}
.ap-scope .st-sub{display:block;font-size:12px;color:#64748b;font-weight:400}
.ap-scope .st-form .ap-field input,.ap-scope .st-form .ap-field select{width:100%;box-sizing:border-box}
.ap-scope .st-prev{margin:6px 0 0;font-size:14px}
@media(max-width:720px){.ap-scope .st-tiles{grid-template-columns:1fr 1fr}.ap-scope .st-tile b{font-size:20px}.ap-scope input,.ap-scope select{font-size:16px}}
</style>
<div class="ap-scope">
  <h1>Stock <span id="hbadge" class="st-hbadge" hidden></span></h1>
  <details class="st-help"><summary>What is a lot?</summary>
    <p>A lot is one batch of a product you bought, such as a delivery of methyl bromide cylinders or a drum of spraying chemical. Its reference is normally the supplier's batch or delivery number. Stock is received into a lot and used from it, so you can always see which batch was used where.</p>
    <ul>
      <li><strong>Receive</strong> when a delivery arrives. Add the delivery note or invoice number in the note.</li>
      <li><strong>Used</strong> goes up by itself: methyl bromide when a technician records the dose on a fumigation, chemicals when a technician completes a spraying, misting or fogging job and enters what was used.</li>
      <li><strong>Adjust</strong> after a stocktake, a leak or a count difference. A reason is always needed.</li>
      <li><strong>Alert level</strong> is when the office is warned by email. Chemicals have their own level in their own unit (ml or g).</li>
    </ul></details>
  <p id="msg" class="ap-muted st-msg" role="status" aria-live="polite"></p>
  <div class="st-tabs" role="tablist" aria-label="What is in stock">
    <button type="button" role="tab" aria-selected="true" data-kind="methyl_bromide">Methyl bromide</button>
    <button type="button" role="tab" aria-selected="false" data-kind="chemical">Chemicals</button>
  </div>
  <div id="alert" class="st-alert" role="alert" hidden></div>
  <div class="st-tiles" id="tiles"></div>
  <div class="ap-card">
    <div class="st-top"><h2>Lots</h2><button class="ap-btn" id="n_go" type="button">+ New lot</button></div>
    <div id="lots">Loading…</div>
    <p id="lowinfo" class="ap-muted"></p>
  </div>
</div>
<script>
(function () {
  var api = 'api/allpest/stock.php', msg = document.getElementById('msg'), box = document.getElementById('lots'), tiles = document.getElementById('tiles'), lots = [], low = 7000, kind = 'methyl_bromide';
  var LOOK = {ok: ['In stock', '#e3f5e8', '#14532d'], low: ['Low', '#fff4d6', '#7a5200'], empty: ['Empty', '#eef2ee', '#475569'], negative: ['Overdrawn', '#fde8e8', '#7a1b1b']};
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function n0(x) { return Number(x || 0).toLocaleString(undefined, {maximumFractionDigits: 1}); }
  function big(unit) { return unit === 'ml' ? 'L' : 'kg'; }
  function q(x, unit) { return n0(x) + ' ' + (unit || 'g'); }
  function qb(x, unit) { return n0(Number(x || 0) / 1000) + ' ' + big(unit || 'g'); }
  function when(s) { return s ? new Date(String(s).replace(' ', 'T') + 'Z').toLocaleString() : ''; }
  function post(data) {
    return fetch(api, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); });
  }
  window.apLoadModal = window.apLoadModal || function () {
    return window.ApModal ? Promise.resolve() : new Promise(function (res, rej) {
      var s = document.createElement('script'), v = document.getElementById('apv'); s.src = 'assets/js/allpest/modal.js?v=' + (v ? v.getAttribute('data-v') : ''); s.onload = res; s.onerror = rej; document.head.appendChild(s);
    });
  };
  function modal(opts) {
    return window.apLoadModal().then(function () { return window.ApModal.open(opts); }, function () { say('Could not open the window. Reload the page.', true); });
  }
  function lotOf(id) { return lots.filter(function (l) { return l.id === id; })[0]; }
  function pill(st) { var l = LOOK[st] || LOOK.ok; return '<span class="st-pill" style="background:' + l[1] + ';color:' + l[2] + '">' + l[0] + '</span>'; }
  function draw(d) {
    lots = d.lots || []; var t = d.totals || {}; low = d.low_threshold_g || low;
    var chem = kind === 'chemical';
    tiles.innerHTML = (chem ? [['Chemical lots', n0(t.lots), 'batches on the books', ''], ['Need attention', n0(t.attention), 'low, empty or overdrawn', t.attention ? ' warn' : '']]
      : [['Gas in stock', qb(t.balance_g, 'g'), q(t.balance_g, 'g'), ''], ['Lots', n0(t.lots), 'batches on the books', ''], ['Need attention', n0(t.attention), 'low, empty or overdrawn', t.attention ? ' warn' : ''], ['Used this month', qb(t.used_g, 'g'), q(t.used_g, 'g'), '']]).map(function (x) {
      return '<div class="st-tile' + x[3] + '"><span>' + x[0] + '</span><b>' + esc(x[1]) + '</b><span>' + esc(x[2]) + '</span></div>';
    }).join('');
    var need = lots.filter(function (l) { return l.status !== 'ok'; }), hb = document.getElementById('hbadge'), al = document.getElementById('alert');
    hb.hidden = !need.length; hb.textContent = need.length; hb.title = need.length + ' lot' + (need.length === 1 ? '' : 's') + ' need attention';
    al.hidden = !need.length; al.className = 'st-alert' + (need.some(function (l) { return l.status === 'negative'; }) ? ' bad' : '');
    al.innerHTML = need.length ? '<strong>' + (need.length === 1 ? '1 lot needs' : need.length + ' lots need') + ' attention.</strong> The office is warned by email when a lot goes below its alert level.<ul>' + need.map(function (l) {
      return '<li><strong>' + esc(l.lot_ref) + '</strong>' + (chem && l.product ? ' (' + esc(l.product) + ')' : '') + ': ' + esc((LOOK[l.status] || LOOK.ok)[0].toLowerCase()) + ', ' + q(l.balance_g, l.unit) + ' (' + qb(l.balance_g, l.unit) + ')</li>';
    }).join('') + '</ul>' : '';
    document.getElementById('lowinfo').textContent = (chem ? 'Set an alert level on each chemical so the office is warned before it runs out. Without a level it warns only when empty or overdrawn. ' : 'Gas lots follow the install-wide level of ' + q(low, 'g') + ' (Settings, Certificates) unless a lot has its own. ') + 'Overdrawn means more was recorded as used than was received: check the delivery was entered, or correct it with Adjust.';
    if (!lots.length) { box.innerHTML = '<p class="ap-muted">' + (chem ? 'No chemicals yet. Press New lot to add the first one, then Receive its stock.' : 'No lots yet. Press New lot when a delivery arrives.') + '</p>'; return; }
    box.innerHTML = '<table class="ap-table"><tr><th>' + (chem ? 'Chemical' : 'Lot') + '</th><th class="st-num">Balance</th><th>Status</th><th class="st-num">Alert level</th><th class="st-num">Received</th><th class="st-num">Used</th><th class="st-num">Adjusted</th><th>Last movement</th><th></th></tr>' + lots.map(function (l) {
      var u = l.unit || 'g';
      return '<tr><td><strong>' + esc(chem ? l.product : l.lot_ref) + '</strong><span class="st-sub">' + (chem ? 'Lot ' + esc(l.lot_ref) + (l.description ? ' · ' + esc(l.description) : '') : esc(l.description) + (Number(l.mb_fraction) !== 1 ? ' · ' + (Number(l.mb_fraction) * 100).toFixed(1).replace(/\.0$/, '') + '% MB' : '')) + '</span></td>' +
        '<td class="st-num"><strong>' + q(l.balance_g, u) + '</strong><span class="st-sub">' + qb(l.balance_g, u) + '</span></td><td>' + pill(l.status) + (l.discrepancies ? '<span class="st-sub">' + l.discrepancies + ' overdraw' + (l.discrepancies === 1 ? '' : 's') + '</span>' : '') + '</td>' +
        '<td class="st-num">' + (l.low_level == null ? '<span class="ap-muted">none</span>' : q(l.low_level, u)) + '</td>' +
        '<td class="st-num">' + q(l.received_g, u) + '</td><td class="st-num">' + q(l.consumed_g, u) + '</td><td class="st-num">' + q(l.adjusted_g, u) + '</td><td>' + esc(when(l.last_movement_at) || 'None yet') + '</td>' +
        '<td class="st-acts"><button type="button" class="ap-btn" data-act="receive" data-id="' + esc(l.id) + '">Receive</button><button type="button" class="ap-btn alt" data-act="adjust" data-id="' + esc(l.id) + '">Adjust</button><button type="button" class="ap-btn alt" data-act="level" data-id="' + esc(l.id) + '">Level</button><button type="button" class="ap-btn alt" data-act="history" data-id="' + esc(l.id) + '">History</button><button type="button" class="ap-btn alt" data-act="docs" data-id="' + esc(l.id) + '">Documents' + (l.docs ? ' (' + l.docs + ')' : '') + '</button></td></tr>';
    }).join('') + '</table>';
    if (window.ApCards) { window.ApCards.scan(); }
  }
  function load() {
    return fetch(api + '?summary=1&kind=' + encodeURIComponent(kind), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !Array.isArray(d.lots)) { throw new Error('bad'); }
      draw(d);
    }).catch(function () { say('Could not load stock.', true); });
  }
  function name(l) { return l.product_kind === 'chemical' && l.product ? l.product + ' (' + l.lot_ref + ')' : l.lot_ref; }
  function upload(file) {
    var fd = new FormData(); fd.append('file', file); fd.append('purpose', 'stock_doc');
    return fetch('api/allpest/upload.php', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.file_id) { throw new Error(j.error || 'The file could not be uploaded.'); } return j.file_id; }); });
  }
  function fileUrl(id, dl) { return 'api/allpest/file.php?id=' + encodeURIComponent(id) + (dl ? '&dl=1' : ''); }
  function docs(l) {
    fetch(api + '?files=1&lot_id=' + encodeURIComponent(l.id), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      var list = rows.length ? '<table class="ap-table ap-nocards"><tr><th>Document</th><th>Added</th><th></th></tr>' + rows.map(function (r, n) {
        return '<tr><td>' + esc(r.label || r.file_name) + '<span class="st-sub">' + esc(r.file_name || '') + '</span></td><td>' + esc(when(r.created_at)) + '</td><td class="st-acts"><button type="button" class="ap-btn alt" data-view="' + n + '">View</button> <a class="ap-btn alt" href="' + fileUrl(r.file_id, true) + '" download>Download</a></td></tr>';
      }).join('') + '</table>' : '<p class="ap-muted">No documents yet. Upload the supplier invoice or delivery note below.</p>';
      modal({title: 'Documents for ' + name(l), saveLabel: 'Upload',
        body: '<div class="st-form"><div style="overflow-x:auto">' + list + '</div><hr><label class="ap-field"><span>Invoice or delivery note (PDF or photo, it is compressed when saved)</span><input id="m_file" type="file" accept="application/pdf,image/*"></label><label class="ap-field"><span>Label (optional)</span><input id="m_lbl" maxlength="150" placeholder="e.g. Invoice 4471"></label></div>',
        onSave: function (m) {
          var f = m.el.querySelector('#m_file').files[0]; if (!f) { return Promise.reject(new Error('Choose a file first.')); }
          return upload(f).then(function (fid) { return post({action: 'attach', lot_id: l.id, file_id: fid, label: m.el.querySelector('#m_lbl').value}); }).then(function () { say('Document saved.'); load(); });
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
  function receive(l) {
    var u = l.unit || 'g';
    modal({title: 'Receive into ' + name(l), saveLabel: 'Receive',
      body: '<div class="st-form"><p class="ap-muted">Balance now: <strong>' + q(l.balance_g, u) + '</strong></p><label class="ap-field"><span>Quantity received (' + u + ')</span><input id="m_g" inputmode="decimal" placeholder="e.g. ' + (u === 'ml' ? '5000' : '13600') + '"></label><label class="ap-field"><span>Delivery note or invoice no. (optional)</span><input id="m_note" maxlength="500"></label><label class="ap-field"><span>Purchase document (optional, PDF or photo, compressed when saved)</span><input id="m_file" type="file" accept="application/pdf,image/*"></label><p class="st-prev" id="m_prev"></p></div>',
      onSave: function (m) {
        var f = m.el.querySelector('#m_file').files[0];
        return (f ? upload(f) : Promise.resolve('')).then(function (fid) {
          return post({action: 'receive', lot_id: l.id, grams: m.el.querySelector('#m_g').value.trim(), note: m.el.querySelector('#m_note').value, file_id: fid});
        }).then(function () { say('Received into ' + name(l) + '.'); load(); });
      }}).then(function (m) {
      if (!m) { return; }
      var gi = m.el.querySelector('#m_g'), pv = m.el.querySelector('#m_prev');
      gi.addEventListener('input', function () { var v = parseFloat(gi.value); pv.textContent = isFinite(v) && v > 0 ? 'New balance: ' + q(Number(l.balance_g) + v, u) : ''; }); gi.focus();
    });
  }
  function adjust(l) {
    var u = l.unit || 'g';
    modal({title: 'Adjust ' + name(l), saveLabel: 'Save adjustment',
      body: '<div class="st-form"><p class="ap-muted">Balance now: <strong>' + q(l.balance_g, u) + '</strong>. Use this for a stocktake, a spill or leak, or a count difference.</p><label class="ap-field"><span>What happened</span><select id="m_dir"><option value="-">Lost or written off (take away)</option><option value="+">Found (add)</option></select></label><label class="ap-field"><span>Quantity (' + u + ')</span><input id="m_g" inputmode="decimal"></label><label class="ap-field"><span>Reason (required)</span><input id="m_why" maxlength="500" placeholder="e.g. stocktake 14 Dec, container leaked"></label><p class="st-prev" id="m_prev"></p></div>',
      onSave: function (m) {
        var v = m.el.querySelector('#m_g').value.trim().replace(/^[-+]\s*/, '');
        return post({action: 'adjust', lot_id: l.id, grams: m.el.querySelector('#m_dir').value + v, reason: m.el.querySelector('#m_why').value}).then(function () { say('Adjusted ' + name(l) + '.'); load(); });
      }}).then(function (m) {
      if (!m) { return; }
      var gi = m.el.querySelector('#m_g'), di = m.el.querySelector('#m_dir'), pv = m.el.querySelector('#m_prev');
      function prev() { var v = parseFloat(gi.value.replace(/^[-+]\s*/, '')); pv.textContent = isFinite(v) && v > 0 ? 'New balance: ' + q(Number(l.balance_g) + (di.value === '-' ? -v : v), u) : ''; }
      gi.addEventListener('input', prev); di.addEventListener('change', prev); gi.focus();
    });
  }
  function level(l) {
    var u = l.unit || 'g';
    modal({title: 'Alert level for ' + name(l), saveLabel: 'Save level',
      body: '<div class="st-form"><p class="ap-muted">The office is emailed when the balance drops below this level. Leave it empty for ' + (l.product_kind === 'chemical' ? 'no low warning (empty and overdrawn still warn)' : 'the install-wide level') + '.</p><label class="ap-field"><span>Alert level (' + u + ')</span><input id="m_lvl" inputmode="decimal" value="' + (l.low_level == null || l.product_kind !== 'chemical' && l.low_level === low ? '' : esc(l.low_level)) + '"></label></div>',
      onSave: function (m) { return post({action: 'set_level', lot_id: l.id, low_level: m.el.querySelector('#m_lvl').value.trim()}).then(function () { say('Alert level saved.'); load(); }); }}).then(function (m) { if (m) { m.el.querySelector('#m_lvl').focus(); } });
  }
  function history(l) {
    var u = l.unit || 'g';
    fetch(api + '?history=1&lot_id=' + encodeURIComponent(l.id) + '&limit=100', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (rows) {
      var KIND = {receive: 'Received', consume: 'Used', adjust: 'Adjusted'};
      var body = rows.length ? '<div style="overflow-x:auto"><table class="ap-table ap-nocards"><tr><th>When</th><th>What</th><th class="st-num">' + u + '</th><th class="st-num">Balance after</th><th>Note or record</th></tr>' + rows.map(function (r) {
        var gm = Number(r.grams), note = r.kind === 'consume' ? (r.rof_no ? 'Record ' + r.rof_no : (r.job_no ? 'Job ' + r.job_no : '')) : (r.reason || '');
        return '<tr><td>' + esc(when(r.created_at)) + '</td><td>' + esc(KIND[r.kind] || r.kind) + (r.discrepancy ? ' <span class="st-pill" style="background:#fde8e8;color:#7a1b1b">overdrawn</span>' : '') + '</td><td class="st-num">' + (gm > 0 ? '+' : '') + n0(gm) + '</td><td class="st-num">' + n0(r.balance_after) + '</td><td>' + esc(note) + '</td></tr>';
      }).join('') + '</table></div>' : '<p class="ap-muted">Nothing has been recorded for this lot yet.</p>';
      modal({title: 'History of ' + name(l) + ' (newest first)', body: body, readOnly: true});
    }).catch(function () { say('Could not load the history.', true); });
  }
  function newLot() {
    var chem = kind === 'chemical';
    modal({title: chem ? 'New chemical lot' : 'New lot', saveLabel: 'Create lot',
      body: chem
        ? '<div class="st-form"><label class="ap-field"><span>Chemical or product name</span><input id="m_prod" maxlength="150" placeholder="e.g. Cypermethrin 10% EC"></label><label class="ap-field"><span>Lot reference (supplier batch or delivery no.)</span><input id="m_ref" maxlength="80"></label><div class="ap-grid"><label class="ap-field"><span>Measured in</span><select id="m_unit"><option value="ml">Millilitres (ml)</option><option value="g">Grams (g)</option></select></label><label class="ap-field"><span>Alert level (optional)</span><input id="m_lvl" inputmode="decimal" placeholder="e.g. 5000"></label></div><label class="ap-field"><span>Description (optional)</span><input id="m_desc" maxlength="200" placeholder="e.g. 5 L drums, supplier name"></label><p class="ap-muted">After creating the lot, press Receive on it to add the stock.</p></div>'
        : '<div class="st-form"><label class="ap-field"><span>Lot reference (supplier batch or delivery no.)</span><input id="m_ref" maxlength="80"></label><label class="ap-field"><span>Description (optional)</span><input id="m_desc" maxlength="200" placeholder="e.g. 13.6 kg cylinders, Supplier name"></label><label class="ap-field"><span>Methyl bromide fraction (0 to 1, normally 1)</span><input id="m_frac" value="1" inputmode="decimal"></label><p class="ap-muted">After creating the lot, press Receive on it to add the gas.</p></div>',
      onSave: function (m) {
        var v = function (id) { var e = m.el.querySelector(id); return e ? e.value : ''; };
        var d = chem ? {action: 'create_lot', kind: 'chemical', product: v('#m_prod'), lot_ref: v('#m_ref'), unit: v('#m_unit'), low_level: v('#m_lvl').trim(), description: v('#m_desc')}
          : {action: 'create_lot', lot_ref: v('#m_ref'), description: v('#m_desc'), mb_fraction: v('#m_frac')};
        return post(d).then(function () { say('Lot created. Press Receive to add the stock.'); load(); });
      }}).then(function (m) { if (m) { m.el.querySelector(chem ? '#m_prod' : '#m_ref').focus(); } });
  }
  box.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-act]'); if (!b) { return; }
    var l = lotOf(b.dataset.id); if (!l) { return; }
    ({receive: receive, adjust: adjust, level: level, history: history, docs: docs})[b.dataset.act](l);
  });
  var tabs = [].slice.call(document.querySelectorAll('.st-tabs [role="tab"]'));
  tabs.forEach(function (b) {
    b.addEventListener('click', function () {
      kind = b.dataset.kind; tabs.forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
      try { sessionStorage.setItem('ap_stock_kind', kind); } catch (e) {}
      box.textContent = 'Loading…'; load();
    });
  });
  document.getElementById('n_go').addEventListener('click', newLot);
  var started = false;
  try { var sv = sessionStorage.getItem('ap_stock_kind'); if (sv === 'chemical') { tabs.filter(function (b) { return b.dataset.kind === sv; })[0].click(); started = true; } } catch (e) {}
  if (!started) { load(); }
})();
</script>
