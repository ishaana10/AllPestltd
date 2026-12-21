/* The technician's record of fumigation. One screen, sections open as the treatment progresses. */
(function () {
  'use strict';
  var U = ApUi, id = U.qs('id'), T = null, EQ = [], LOTS = [], $ = function (x) { return document.getElementById(x); };
  var tcName = function (c) { return c.container_no || c.id.slice(0, 8); };

  if (!id) {
    $('pick').hidden = false;
    U.get('treatments.php', { mine: 1 }).then(function (r) { U.table($('mine'), r, [{ label: 'Reference', render: function (x) { return '<a href="?id=' + U.esc(x.id) + '" data-open="' + U.esc(x.id) + '">' + U.esc(x.reference) + '</a>'; } }, { label: 'Customer', key: 'customer_name' }, { label: 'Status', key: 'status' }]); $('mine').addEventListener('click', function (e) { var a = e.target.closest('a[data-open]'); if (a) { e.preventDefault(); U.open(a.getAttribute('data-open')); } }); }, U.fail);
    return;
  }
  $('rof').hidden = false;
  ApQueue.onChange(function (n, r) { $('queue').textContent = ApQueue.statusText(n, r); });

  function reload() {
    return Promise.all([U.get('treatments.php', { id: id, live: 1 }), U.get('equipment.php'), U.get('treatments.php', { lots: 1 })]).then(function (a) { T = a[0]; EQ = a[1]; LOTS = a[2]; render(); }, U.fail);
  }
  function post(obj) { obj.treatment_id = id; return U.post('treatments.php', obj); }
  /** The technician who started the fumigation gives it to a colleague to finish: the colleague records, closes and signs from then on. Everything already recorded stays. */
  function handOver() {
    U.get('treatments.php', { handover_list: 1 }).then(function (list) {
      var others = list.filter(function (x) { return x.id !== T.technician_id; });
      if (!others.length) { U.toast('There is no other registered technician to hand over to.', true); return; }
      var body = document.createElement('div');
      body.innerHTML = '<p class="ap-muted">The technician you choose records the rest of this fumigation, closes it and signs. What has been recorded so far stays as it is. You will no longer be able to change it.</p>' +
        '<label class="ap-field"><span>Hand over to</span><select id="hoTo">' + others.map(function (x) { return '<option value="' + U.esc(x.id) + '">' + U.esc(x.full_name) + '</option>'; }).join('') + '</select></label>' +
        '<label class="ap-field"><span>Note for them (optional)</span><input id="hoNote" maxlength="200"></label><button type="button" class="ap-btn" id="hoGo">Hand over</button>';
      var modal = ApModal.open({ title: 'Hand over this fumigation', body: body });
      body.querySelector('#hoGo').onclick = function () {
        post({ action: 'handover', to_technician_id: body.querySelector('#hoTo').value, note: body.querySelector('#hoNote').value }).then(function () {
          U.toast('Handed over. It is now on their list.'); modal.close(); var back = $('backToList'); if (back) { back.click(); }
        }, U.fail);
      };
    }, U.fail);
  }
  function show(sec, on) { $(sec).hidden = !on; }

  function render() {
    var st = T.status;
    $('head').innerHTML = '<strong>' + U.esc(T.rof_type) + '</strong> fumigation &middot; <span class="ap-badge">' + U.esc(st) + '</span> &middot; version ' + U.esc(T.version) +
      '<br>' + T.containers.map(function (c) { return U.esc(tcName(c)); }).join(', ') + (st === 'closed' && !$('s_sign') ? '<br><a href="signing.php?id=' + U.esc(id) + '">Go to signing and certificates</a>' : '');
    var tb = T.technician_name ? '<br>Technician in charge: <strong>' + U.esc(T.technician_name) + '</strong>' : '';
    if (st !== 'closed' && !T.locked_at) { tb += ' <button type="button" class="ap-btn alt" id="handover">Hand over to another technician</button>'; }
    $('head').innerHTML += tb;
    if ($('handover')) { $('handover').onclick = handOver; }
    if (st === 'closed' && $('s_sign')) { show('s_sign', true); if (window.ApSigning && !ApSigning.started) { ApSigning.start(id); } }
    var locked = !!T.locked_at;
    var ib = $('invbox'), ik = st + (locked ? '!' : '');
    if (ib) { show('s_inv', true); }
    if (ib && ib.dataset.k !== ik) {
      ib.dataset.k = ik;
      if ((st === 'closed' || locked) && window.apInvoiceLine && T.request_id) { apInvoiceLine(ib, T.request_id); }
      else { ib.innerHTML = '<p class="ap-muted">Last step. The invoice comes after every record of this request is closed. It is made automatically as a draft when the last record closes. You check it here, then approve it to send it to ERPX.</p>'; }
    }
    $('locked').hidden = !locked; if (locked) { $('locked').textContent = 'This record is signed and locked. Use the correction form on the signing page.'; }
    show('s_pre', !locked && (st === 'planned' || st === 'prechecked'));
    show('s_dose', !locked && st === 'prechecked');
    var canRead = !locked && (st === 'dosed' || st === 'exposure');
    show('s_read', canRead || locked || st === 'ventilating' || st === 'closed');
    show('s_end', !locked && (st === 'exposure' || st === 'ventilating'));
    [].forEach.call(document.querySelectorAll('.ap-modal-cancel'), function (b) { b.click(); }); // a refresh closes any open step so its form is rebuilt in place
    if (!$('s_pre').hidden) { renderPre(); stepModal('s_pre', 'pre', 'Pre-treatment check', 'Open the pre-treatment check'); }
    if (!$('s_dose').hidden) { renderDose(); stepModal('s_dose', 'dose', 'Apply the gas', 'Record the dosing'); }
    if (!$('s_read').hidden) { renderReadLauncher(canRead); }
    if (!$('s_end').hidden) { renderEnd(); stepModal('s_end', 'end', st === 'exposure' ? 'Top-up and ventilation' : 'TLV and closing', st === 'exposure' ? 'Open top-up and ventilation' : 'Open TLV and close'); }
  }

  // Each step opens in a modal. The step's form is moved into the modal and put back when it closes.
  function stepModal(secId, bodyId, title, label) {
    var sec = $(secId), body = $(bodyId), btn = sec.querySelector('.ap-stepbtn');
    if (!btn) { btn = document.createElement('button'); btn.type = 'button'; btn.className = 'ap-btn ap-stepbtn'; sec.insertBefore(btn, body); }
    btn.textContent = label; body.hidden = true;
    btn.onclick = function () { body.hidden = false; ApModal.open({ title: title, body: body, onClose: function () { body.hidden = true; } }); };
  }

  // The inputs of the pre-treatment check are entered in Section C of the record of fumigation. Here the result is shown and the record is opened there.
  function renderPre() {
    var done = T.status === 'prechecked', w = T.dose_g != null;
    $('pre').innerHTML = (w ? '<p>Volume <strong>' + U.esc(T.volume_m3) + ' m3</strong> &middot; dose rate ' + U.esc(T.dose_rate_used) + ' g/m3 &middot; <strong>dose ' + U.esc(T.dose_g) + ' g</strong> &middot; forecast low ' + U.esc(T.forecast_min_c) + ' C</p>' : '<p class="ap-muted">Not calculated yet.</p>') +
      (done ? '<p>The check is passed. Ready to dose.</p>' : '<div class="ap-alert">Enter the enclosure or stated volume, dose settings, equipment and forecast in Section C of the record of fumigation. Saving it runs the check.</div>') +
      '<button class="ap-btn" id="goC">Open Section C of the record</button>';
    $('goC').onclick = function () { window.AP_ROF_NEXT = id; NuApp.loadModule('allpest_rof'); };
  }

  function renderDose() {
    var perish = T.rof_type === 'perishable';
    var core = perish ? '<h2>Core temperatures (C)</h2>' + T.containers.map(function (c) { return '<label class="ap-field"><span>' + U.esc(tcName(c)) + '</span><input class="core" data-id="' + U.esc(c.id) + '" type="number" step="any" value="' + U.esc(c.core_temp_c == null ? '' : c.core_temp_c) + '"></label>'; }).join('') + '<button class="ap-btn alt" id="coresave">Save core temperatures</button>' : '';
    $('dose').innerHTML = core + '<label class="ap-field"><span>Gas lot</span><select id="lot">' + LOTS.map(function (l) { return '<option value="' + U.esc(l.id) + '">' + U.esc(l.lot_ref) + ' (' + U.esc(l.balance) + ' g)</option>'; }).join('') + '</select></label>' +
      '<label class="ap-field"><span>Grams applied</span><input id="g" type="number" step="any" inputmode="decimal" value="' + U.esc(T.dose_g || '') + '"></label><button class="ap-btn" id="inject">Gas applied now</button>';
    if ($('coresave')) { $('coresave').onclick = function () { var p = Promise.resolve(); document.querySelectorAll('.core').forEach(function (i) { if (i.value !== '') { p = p.then(function () { return post({ action: 'core_temp', container_id: i.dataset.id, temp_c: i.value }); }); } }); p.then(function () { U.toast('Saved'); }, U.fail); }; }
    $('inject').onclick = function () { post({ action: 'dose', injected_at: U.nowIso(), grams: $('g').value, lot_id: $('lot').value }).then(function () { U.toast('Dosing recorded'); reload(); }, U.fail); };
  }

  // Saved reading sets are shown read-only in a modal; there is no way to change one. A new set is entered in a modal too.
  function renderReadLauncher(canRead) {
    var ob = $('readopen'); ob.hidden = !canRead;
    ob.onclick = function () {
      renderRead();
      Promise.resolve().then(function () {
        ApModal.open({ title: 'Record concentration readings', body: $('read'), saveLabel: 'Close' });
      }, U.fail);
    };
    U.get('rof.php', { id: id }).then(function (d) {
      var sets = (d.D && d.D.reading_sets) || [], names = {};
      ((d.B && d.B.containers) || []).forEach(function (c) { names[c.id] = c.container_no; });
      $('readsaved').innerHTML = sets.length ? '<p class="ap-muted">Saved readings cannot be edited. Tap one to view it.</p>' + sets.map(function (x, i) {
        return '<button type="button" class="ap-btn alt" data-set="' + i + '">' + U.esc(x.stage) + ' &middot; ' + U.esc(String(x.taken_at || '')) + '</button> ';
      }).join('') : '<p class="ap-muted">No readings saved yet.</p>';
      [].forEach.call($('readsaved').querySelectorAll('[data-set]'), function (b) {
        b.onclick = function () {
          var x = sets[+b.getAttribute('data-set')], by = {};
          x.values.forEach(function (r) { (by[r.container_id] = by[r.container_id] || []).push(U.esc(r.location) + ': ' + U.esc(r.value)); });
          var h = '<p><strong>' + U.esc(x.stage) + '</strong> &middot; standard ' + U.esc(x.standard == null ? 'n/a' : x.standard) + ' g/m3 &middot; equilibrium ' + U.esc(x.equilibrium_pct == null ? 'n/a' : x.equilibrium_pct) + '% &middot; initials ' + U.esc(x.initials || '') + '</p>' +
            Object.keys(by).map(function (cid) { return '<p><strong>' + U.esc(names[cid] || cid.slice(0, 8)) + '</strong><br>' + by[cid].join('<br>') + '</p>'; }).join('');
          Promise.resolve().then(function () { ApModal.open({ title: 'Saved readings (view only)', body: h, readOnly: true }); }, U.fail);
        };
      });
    }, function () { $('readsaved').textContent = ''; });
  }

  function renderRead() {
    var L = T.live, n = L.required_locations, rows = '';
    T.containers.forEach(function (c) {
      rows += '<h2>' + U.esc(tcName(c)) + '</h2><div class="ap-grid">';
      for (var i = 1; i <= n; i++) { rows += '<label class="ap-field"><span>Location ' + i + '</span><input class="ap-reading rd" data-c="' + U.esc(c.id) + '" data-l="L' + i + '" inputmode="decimal" autocomplete="off"></label>'; }
      rows += '</div>';
    });
    var stages = L.stage === 'start_point' ? [['start_point', 'Start Point']] : [['exposure', 'Midpoint'], ['end_exposure', 'End Point']];
    $('read').innerHTML = '<p>Standard now: <strong id="std">' + (L.standard == null ? 'n/a' : U.esc(L.standard.toFixed(1))) + ' g/m3</strong> <span class="ap-muted">(minimum ' + n + ' locations per container)</span></p>' +
      '<label class="ap-field"><span>Reading round</span><select id="stage">' + stages.map(function (s) { return '<option value="' + s[0] + '">' + s[1] + '</option>'; }).join('') + '</select></label>' + rows +
      '<details id="rr" class="ap-card"><summary>Ready reckoner (Table 6)</summary><div id="rrbody" class="ap-muted">Loading...</div></details>' +
      '<div id="alert"></div>' +
      '<label class="ap-field"><span>Your initials</span><input id="ini" maxlength="10"></label><button class="ap-btn" id="saveset">Save readings</button><div id="verdict"></div>';
    $('rr').addEventListener('toggle', function () {
      if (!$('rr').open || $('rr').dataset.loaded) { return; }
      fetch('api/allpest/reckoner.php?dose=' + encodeURIComponent(T.dose_rate_used), {credentials: 'same-origin'}).then(function (r) { return r.json(); })
        .then(function (j) { $('rrbody').className = ''; $('rrbody').innerHTML = j.html || 'Not available.'; $('rr').dataset.loaded = '1'; })
        .catch(function () { $('rrbody').textContent = 'Could not load the ready reckoner.'; });
    });
    function check() {
      var low = 0; document.querySelectorAll('.rd').forEach(function (i) {
        var v = parseFloat(String(i.value).replace(',', '.')); i.classList.remove('low', 'ok');
        if (isFinite(v) && L.standard != null) { if (v < L.standard) { i.classList.add('low'); low++; } else { i.classList.add('ok'); } }
      });
      var tu = (low && L.topups_allowed && L.topup_min != null) ? ' A top-up is possible only if readings are at least ' + L.topup_min + ' g/m3; the exact amount is shown after saving.' : (low && !L.topups_allowed ? ' Top-ups are not allowed for this schedule.' : '');
      $('alert').innerHTML = low ? '<div class="ap-alert">' + low + ' reading(s) below the standard of ' + L.standard.toFixed(1) + ' g/m3.' + U.esc(tu) + '</div>' : '';
    }
    document.querySelectorAll('.rd').forEach(function (i) { i.oninput = check; });
    $('saveset').onclick = function () {
      var values = {}, empty = false;
      document.querySelectorAll('.rd').forEach(function (i) { if (i.value.trim() === '') { empty = true; } (values[i.dataset.c] = values[i.dataset.c] || {})[i.dataset.l] = i.value.trim(); });
      if (empty) { U.toast('Fill in every reading', true); return; }
      if (!$('ini').value.trim()) { U.toast('Enter your initials', true); return; }
      var btn = $('saveset'); btn.disabled = true;
      Promise.resolve().then(function () {
        var item = { client_uuid: ApQueue.uuid(), treatment_id: id, stage: $('stage').value, at: U.nowIso(), values: values, initials: $('ini').value.trim(), photos: [], file_ids: [] };
        ApQueue.enqueue(item);
        return ApQueue.flush(function (it, res, err) {
          if (err) { U.toast(err.message, true); return; }
          var v = res; $('verdict').innerHTML = '<div class="ap-card"><p>Standard ' + U.esc(v.standard) + ' g/m3 &middot; ' + (v.allMeet ? 'all locations meet it' : '<strong>some locations are below it</strong>') + '</p>' +
            (v.topUp && v.topUp.possible ? '<div class="ap-alert">Top-up of ' + U.esc(Number(v.topUp.kg).toFixed(1)) + ' kg can rescue this.</div>' : '') +
            (v.failed ? '<div class="ap-alert" style="color:#b71c1c"><strong>FAILED fumigation:</strong> ' + U.esc(v.failReason) + ' The readings are saved and the status is Failed.</div>' : '') + (v.startPointReached ? '<p>Start point reached. Exposure has begun.</p>' : '') + (v.additionalDoseG ? '<p>Add ' + U.esc(v.additionalDoseG) + ' g to reach the start-point standard.</p>' : '') + '</div>';
          var m = document.querySelector('.ap-modal-cancel'); if (m) { m.click(); }
          reload();
        });
      }).then(function () { btn.disabled = false; if (ApQueue.size()) { U.toast('Saved on this device. It will send when you are online.'); } }, function (e) { btn.disabled = false; U.fail(e); });
    };
  }

  function renderEnd() {
    var st = T.status, h = '';
    if (st === 'exposure') {
      h += '<h2>Top-up (only if a reading round said it is possible)</h2><label class="ap-field"><span>Lot</span><select id="tlot">' + LOTS.map(function (l) { return '<option value="' + U.esc(l.id) + '">' + U.esc(l.lot_ref) + '</option>'; }).join('') + '</select></label><label class="ap-field"><span>Grams added</span><input id="tg" type="number" step="any"></label><button class="ap-btn alt" id="topup">Record top-up</button>' +
        '<h2>Ventilation</h2><button class="ap-btn" id="vent">Ventilation started now</button>';
    } else {
      h += '<h2>TLV reading after ventilation (ppm, must be 5 or less)</h2>' + T.containers.map(function (c) { return '<label class="ap-field"><span>' + U.esc(tcName(c)) + (c.tlv_ppm != null ? ' (saved: ' + U.esc(c.tlv_ppm) + ')' : '') + '</span><input class="tlv" data-id="' + U.esc(c.id) + '" type="number" step="any"></label>'; }).join('') + '<button class="ap-btn alt" id="tlvsave">Save TLV readings</button><button class="ap-btn" id="close">Close treatment</button>';
    }
    $('end').innerHTML = h;
    if ($('topup')) { $('topup').onclick = function () { post({ action: 'topup', at: U.nowIso(), grams: $('tg').value, lot_id: $('tlot').value }).then(function () { U.toast('Top-up recorded'); reload(); }, U.fail); }; }
    if ($('vent')) { $('vent').onclick = function () { post({ action: 'ventilation', at: U.nowIso() }).then(function () { reload(); }, U.fail); }; }
    if ($('tlvsave')) { $('tlvsave').onclick = function () { var p = Promise.resolve(); document.querySelectorAll('.tlv').forEach(function (i) { if (i.value !== '') { p = p.then(function () { return post({ action: 'tlv', container_id: i.dataset.id, ppm: i.value, at: U.nowIso() }); }); } }); p.then(function () { U.toast('Saved'); reload(); }, U.fail); }; }
    if ($('close')) { $('close').onclick = function () { post({ action: 'close' }).then(function (r) { U.toast('Closed: ' + r.overall); reload(); }, U.fail); }; }
  }
  reload();
})();
