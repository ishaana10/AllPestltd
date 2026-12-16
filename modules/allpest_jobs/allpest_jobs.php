<?php
declare(strict_types=1);
/** Pest control jobs (spraying, misting, fogging): a list, with an Add button that opens the job form. Customers can also request a job on the public page; an administrator reviews it here (Accept with a technician, or Decline). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
$u = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($u, 'admin.jobs') && !ApAccess::can($u, 'job.manage')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$perPageNow = 10;
try { foreach (['ApId', 'ApDb', 'ApSettings', 'ApUploads', 'ApPhotoPdf'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; } $perPageNow = ApPhotoPdf::configured(); } catch (Throwable $e) { $perPageNow = 10; }
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<?php require dirname(__DIR__, 2) . '/core/allpest/cards_include.php'; ?>
<style>
.ap-scope .jb-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}
.ap-scope .jb-bar .grow{flex:1 1 220px;min-width:180px}.ap-scope .jb-bar select,.ap-scope .jb-bar input:not(.grow){width:auto}.ap-scope .jb-bar label{display:inline-flex;align-items:center;gap:6px;margin:0}
@media (max-width:720px){.ap-scope .jb-filters{display:grid;grid-template-columns:1fr 1fr;gap:8px}.ap-scope .jb-filters .grow,.ap-scope .jb-filters select,.ap-scope .jb-filters button{grid-column:1/-1;width:100%;flex:none}.ap-scope .jb-filters label{display:flex;flex-direction:column;align-items:stretch;gap:2px}.ap-scope .jb-filters label input{width:100%}.ap-scope .jb-bar:not(.jb-filters){gap:6px}.ap-scope .jb-bar .jb-chip{padding:4px 10px;font-size:13px}}
.ap-scope .jb-chip{padding:5px 12px;border-radius:999px;border:1px solid #9fb0a5;background:#fff;cursor:pointer;font:inherit}
.ap-scope .jb-chip.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.ap-scope .jb-chip b{font-weight:600;margin-left:4px}
.ap-scope .jb-req{background:#fff8e6;border:1px solid #f0d58a;border-radius:12px;padding:12px 14px;margin:0 26px 16px}
.ap-scope .jb-grid{display:grid;grid-template-columns:1fr 1fr;gap:0 12px}.ap-scope .jb-grid .wide{grid-column:1/-1}
@media(max-width:720px){.ap-scope .jb-grid{grid-template-columns:1fr}.ap-scope dialog input,.ap-scope dialog select,.ap-scope dialog textarea{font-size:16px}}
.ap-scope .jb-tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:.8rem;background:#eef2ee}
.ap-scope .jb-tag.requested{background:#fff1c9}.ap-scope .jb-tag.open{background:#dbeafe}.ap-scope .jb-tag.completed{background:#dcfce7}.ap-scope .jb-tag.cancelled{background:#eee;color:#666}
</style>
<div class="ap-scope">
  <div class="jb-bar"><h1 style="margin:0" class="grow">Pest control jobs</h1><button class="ap-btn" id="j-add" type="button">+ Add job</button></div>
  <p id="jmsg" class="ap-muted">Spraying, misting and fogging. Customers can also ask for these on the public request page; their requests wait here for review.</p>
  <div id="j-prog"></div>
  <div class="jb-bar" id="j-chips"></div>
  <div class="jb-bar jb-filters"><input id="j-search" class="grow" type="search" placeholder="Search job, customer, site or service" aria-label="Search jobs">
    <label class="ap-muted">From <input id="d-from" type="date" aria-label="Jobs from date"></label> <label class="ap-muted">To <input id="d-to" type="date" aria-label="Jobs to date"></label> <button type="button" class="ap-btn alt" id="d-clear">Clear dates</button></div>
  <div class="ap-card"><div id="j-list">Loading…</div></div>

  <dialog id="j-dlg">
    <h2 id="j-title">Add job</h2>
    <div id="j-steps"></div>
    <div id="j-req" class="jb-req" hidden></div>
    <div class="ap-grid">
      <label class="ap-field"><span>Service</span><select id="j-service"><option value="spraying">Spraying</option><option value="misting">Misting</option><option value="fogging">Fogging</option></select></label>
      <label class="ap-field"><span>Date</span><input id="j-date" type="date"></label>
      <label class="ap-field" id="j-techwrap"><span>Technician</span><select id="j-tech"></select></label>
    </div>
    <div id="j-custbox">
      <label class="ap-field"><span>Find a customer in ERPX</span><input id="j-find" type="search" autocomplete="off" placeholder="Name, email or TIN, or type a new customer below"></label>
      <div id="j-found"></div>
      <div class="ap-grid">
        <label class="ap-field"><span>Customer name</span><input id="j-name"></label>
        <label class="ap-field"><span>Customer email</span><input id="j-email" type="email"></label>
        <label class="ap-field"><span>TIN (optional)</span><input id="j-tin"></label>
        <label class="ap-field"><span>Phone (optional)</span><input id="j-phone"></label>
      </div>
    </div>
    <label class="ap-field"><span>Site address</span><input id="j-site"></label>
    <div class="ap-grid">
      <label class="ap-field" id="j-qtywrap"><span>Quantity</span><input id="j-qty" inputmode="decimal" placeholder="e.g. 150"></label>
      <label class="ap-field"><span>Measured in</span><select id="j-unit"><option value="m2">Area (m²)</option><option value="visit">Visits</option><option value="20ft">20ft containers</option><option value="40ft">40ft containers</option><option value="mixed">20ft and 40ft containers</option></select></label>
    </div>
    <div class="ap-grid" id="j-mixwrap" hidden>
      <label class="ap-field"><span>20ft containers</span><input id="j-q20" inputmode="numeric" placeholder="0"></label>
      <label class="ap-field"><span>40ft containers</span><input id="j-q40" inputmode="numeric" placeholder="0"></label>
    </div>
    <div class="ap-grid">
      <label class="ap-field"><span>Vessel (optional)</span><input id="j-vessel" maxlength="200" placeholder="e.g. MV Pacific Star"></label>
      <label class="ap-field"><span>Container numbers (optional)</span><textarea id="j-conts" rows="3" placeholder="One per line, or separated by commas"></textarea></label>
    </div>
    <label class="ap-field"><span>Target pests</span><input id="j-pests" placeholder="e.g. cockroaches, ants, mosquitoes"></label>
    <div class="ap-grid">
      <label class="ap-field"><span>Chemical used</span><input id="j-chem"></label>
      <label class="ap-field"><span>Amount used</span><input id="j-cqty" inputmode="decimal"></label>
      <label class="ap-field"><span>Unit</span><select id="j-cunit"><option value="l">litres</option><option value="ml">ml</option><option value="kg">kg</option><option value="g">g</option></select></label>
      <label class="ap-field"><span>Dilution</span><input id="j-dil" placeholder="e.g. 1:50"></label>
    </div>
    <label class="ap-field"><span>Notes</span><input id="j-notes"></label>
    <div id="j-photobox">
      <label class="ap-field"><span>Site photos (optional, choose several)</span><input id="j-photos" type="file" accept="image/*" multiple></label>
      <label class="ap-field" style="max-width:360px"><span>Photos to a page in the PDF</span><select id="j-perpage"><?php foreach ([4, 6, 8, 10] as $n): ?><option value="<?php echo $n; ?>"<?php echo $n === $perPageNow ? ' selected' : ''; ?>><?php echo $n; ?> photos to a page<?php echo $n === $perPageNow ? ' (default)' : ''; ?></option><?php endforeach; ?></select></label>
      <p class="ap-muted">The photos are saved as one small PDF on the job.</p>
    </div>
    <p id="j-dmsg" class="ap-muted" role="status"></p>
    <p id="j-btns"></p>
  </dialog>
  <dialog id="ch-dlg">
    <h2 id="ch-title">Chemicals used</h2>
    <p class="ap-muted" id="ch-lead"></p>
    <div id="ch-rows"></div>
    <p><button type="button" class="ap-btn alt" id="ch-add">+ Add another chemical</button></p>
    <p id="ch-err" class="ap-muted" role="alert"></p>
    <p><button class="ap-btn" type="button" id="ch-ok">Save</button> <button class="ap-btn alt" type="button" id="ch-cancel">Cancel</button></p>
  </dialog>
  <dialog id="i-dlg">
    <h2 id="i-title">Invoice</h2>
    <div id="i-body">Loading…</div>
    <p id="i-btns"></p>
  </dialog>
  <dialog id="c-dlg">
    <h2 id="c-title">Certificate of treatment</h2>
    <div id="c-body">Loading…</div>
    <p id="c-msg" class="ap-muted" role="status"></p>
    <p id="c-btns"></p>
  </dialog>
  <dialog id="s-dlg">
    <h2>Officer signature</h2>
    <p class="ap-muted">The Biosecurity officer signs in the box with a finger or stylus. The technician's stored signature is inserted automatically.</p>
    <p><strong>Biosecurity officer</strong></p>
    <canvas id="s-pad" style="width:100%;height:180px;border:2px dashed #94a3b8;border-radius:8px;background:#fff;touch-action:none"></canvas>
    <div id="s-techbox" hidden><p style="margin-top:12px"><strong>Technician</strong> <span class="ap-muted">(no signature is stored yet; draw it once and it is kept on the technician's profile)</span></p>
      <canvas id="s-pad2" style="width:100%;height:150px;border:2px dashed #94a3b8;border-radius:8px;background:#fff;touch-action:none"></canvas></div>
    <p id="s-msg" class="ap-muted" role="status"></p>
    <p><button class="ap-btn" id="s-ok" type="button">Sign and issue certificate</button> <button class="ap-btn alt" id="s-clear" type="button">Clear</button> <button class="ap-btn alt" id="s-cancel" type="button">Cancel</button></p>
  </dialog>
</div>
<script>
(function () {
  var api = 'api/allpest/jobs.php', msg = document.getElementById('jmsg'), picked = 0, tm = null, rows = [], filter = 'all', editing = null, opts = {technicians: [], is_admin: false, chemical_lots: []};
  var STATUSES = [['all', 'All'], ['requested', 'Requested'], ['open', 'Open'], ['completed', 'Completed'], ['cancelled', 'Cancelled']];
  var UNITS = {m2: 'm²', visit: 'visit(s)', '20ft': '× 20ft', '40ft': '× 40ft'};
  function qtyText(r) { return r.unit === 'mixed' ? (r.qty_20ft || 0) + ' × 20ft + ' + (r.qty_40ft || 0) + ' × 40ft' : esc(r.qty) + ' ' + (UNITS[r.unit] || ''); }
  var INV = {draft: 'Draft - finance has not checked it', verified: 'Verified - ready to post to ERPX', posting: 'Posting to ERPX (will retry)', sending: 'Posting to ERPX', posted: 'Posted to ERPX', in_erpx: 'In ERPX as a draft - finance finishes it there'};
  function money(v) { return (parseFloat(v) || 0).toFixed(2); }
  function $(id) { return document.getElementById(id); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; msg.scrollIntoView({block: 'nearest'}); }
  function dsay(t, bad) { $('j-dmsg').textContent = t; $('j-dmsg').style.color = bad ? '#b91c1c' : ''; }
  function post(data) {
    var b = new URLSearchParams(); Object.keys(data).forEach(function (k) { [].concat(data[k]).forEach(function (v) { b.append(k, v); }); });
    return fetch(api, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: b}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); });
  }
  function ensureUpload() {
    if (window.ApUpload) { return Promise.resolve(); }
    return new Promise(function (res, rej) { var sc = document.createElement('script'); sc.src = 'assets/js/allpest/upload.js?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/upload.js'); ?>'; sc.onload = res; sc.onerror = rej; document.head.appendChild(sc); });
  }
  var bar = null;
  function progressBar() { if (!bar) { bar = window.ApUpload.bar($('j-prog')); } return bar; }
  function uploadPhotos(files) {
    var ids = [], list = [].slice.call(files), n = list.length, chain = ensureUpload();
    list.forEach(function (f, i) {
      chain = chain.then(function () {
        var fd = new FormData(); fd.append('file', f); fd.append('purpose', 'job_photo');
        return window.ApUpload.send('api/allpest/upload.php', fd, function (p) { progressBar().set(window.ApUpload.overall(i, n, p), 'Uploading photo ' + (i + 1) + ' of ' + n); })
          .then(function (j) { ids.push(j.file_id); }, function (e) { throw new Error((f.name || 'Photo') + ': ' + e.message); });
      });
    });
    return chain.then(function () { return ids; });
  }
  function attachPhotos(jobId, files) {
    if (!files || !files.length) { return Promise.resolve(null); }
    say('Uploading ' + files.length + ' photo(s)…');
    return uploadPhotos(files).then(function (ids) { progressBar().working('Building the PDF…'); return post({action: 'photos', id: jobId, per_page: $('j-perpage').value, 'file_ids[]': ids}); })
      .then(function (r) { progressBar().done(); return r; }, function (e) { if (bar) { bar.done(); } throw e; });
  }

  /* ---- list ---- */
  function counts() { var c = {all: rows.length}; rows.forEach(function (r) { c[r.status] = (c[r.status] || 0) + 1; }); return c; }
  function drawChips() {
    var c = counts();
    $('j-chips').innerHTML = STATUSES.map(function (s) { return '<button type="button" class="jb-chip' + (filter === s[0] ? ' on' : '') + '" data-f="' + s[0] + '">' + s[1] + '<b>' + (c[s[0]] || 0) + '</b></button>'; }).join('');
  }
  function extraLinks(r) {
    var out = '', ids = []; try { ids = r.extra_pdf_ids ? JSON.parse(r.extra_pdf_ids) : []; } catch (e) { ids = []; }
    if (r.request_photos_file_id) { out += '<a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(r.request_photos_file_id) + '">Customer photos / PDF</a> '; }
    ids.forEach(function (id, i) { out += '<a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(id) + '">Customer PDF ' + (i + 1) + '</a> '; });
    return out;
  }
  function cont(r) {
    var n = r.container_nos ? String(r.container_nos).split('\n').length : 0, bits = [];
    if (r.vessel) { bits.push('Vessel ' + esc(r.vessel)); }
    if (n) { bits.push(n + (n === 1 ? ' container: ' : ' containers: ') + esc(String(r.container_nos).split('\n').slice(0, 3).join(', ')) + (n > 3 ? '…' : '')); }
    return bits.length ? '<br><span class="ap-muted">' + bits.join(' &middot; ') + '</span>' : '';
  }
  function draw() {
    drawChips();
    var q = $('j-search').value.trim().toLowerCase();
    var list = rows.filter(function (r) {
      if (filter !== 'all' && r.status !== filter) { return false; }
      if (($('d-from').value && String(r.job_date || '') < $('d-from').value) || ($('d-to').value && String(r.job_date || '') > $('d-to').value)) { return false; }
      return !q || [r.job_no, r.customer_name, r.site_address, r.service, r.technician, r.customer_email, r.vessel, r.container_nos].join(' ').toLowerCase().indexOf(q) >= 0;
    });
    if (!list.length) { $('j-list').textContent = rows.length ? 'No jobs match.' : 'No jobs yet. Press + Add job to make one.'; return; }
    $('j-list').innerHTML = '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Job</th><th>Date</th><th>Service</th><th>Customer / site</th><th>Qty</th><th>Technician</th><th>Status</th><th></th></tr>' + list.map(function (r) {
      var qty = r.status === 'requested' && r.customer_qty ? esc(r.customer_qty) + ' <span class="ap-muted">(asked)</span>' : qtyText(r);
      var act = '';
      if (r.status === 'requested') { act += '<button type="button" class="ap-btn" data-edit="' + esc(r.id) + '">Review</button> '; }
      if (r.status === 'open') { act += '<button type="button" class="ap-btn alt" data-edit="' + esc(r.id) + '">Edit</button> <button type="button" class="ap-btn" data-done="' + esc(r.id) + '">Complete</button> '; }
      if ((r.status === 'open' || r.status === 'completed') && (opts.chemical_lots || []).length) { act += '<button type="button" class="ap-btn alt" data-chem="' + esc(r.id) + '">Chemicals</button> '; }
      if (r.status === 'completed') {
        act += '<button type="button" class="ap-btn alt" data-edit="' + esc(r.id) + '">Edit</button> ';
        act += r.invoice_id ? '<button type="button" class="ap-btn" data-inv="' + esc(r.invoice_id) + '">View invoice</button> ' : '<button type="button" class="ap-btn" data-raise="' + esc(r.id) + '">Raise invoice</button> ';
      }
      act += extraLinks(r);
      if (r.status === 'open' || r.status === 'completed') { act += '<button type="button" class="ap-btn' + (r.cert_status === 'issued' ? ' alt' : '') + '" data-cert="' + esc(r.id) + '">' + (r.cert_status === 'issued' ? 'Certificate ' + esc(r.cert_no) : 'Certificate') + '</button> '; }
      if (r.status !== 'requested' && r.status !== 'cancelled') {
        act += (r.photos_pdf_file_id ? '<a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(r.photos_pdf_file_id) + '">Photos PDF</a> <button type="button" class="ap-btn alt" data-rmphotos="' + esc(r.id) + '">Delete photos</button> ' : '') +
          '<label class="ap-btn alt" style="cursor:pointer">' + (r.photos_pdf_file_id ? 'Add photos' : 'Photos') + '<input type="file" accept="image/*" multiple hidden data-photos="' + esc(r.id) + '"></label> ';
      }
      return '<tr><td><strong>' + esc(r.job_no) + '</strong></td><td>' + esc(r.job_date) + '</td><td>' + esc(r.service) + '</td><td>' + esc(r.customer_name) + '<br><span class="ap-muted">' + esc(r.site_address) + '</span>' + cont(r) + (r.chemicals_used ? '<br><span class="ap-muted">Chemicals: ' + esc(r.chemicals_used) + '</span>' : '') + '</td><td>' + qty +
        '</td><td>' + esc(r.technician || '') + '</td><td><span class="jb-tag ' + esc(r.status) + '">' + esc(r.status) + '</span>' + (r.status === 'completed' ? '<br>' + (r.invoice_id ? '<span class="ap-muted">' + esc(r.invoice_no) + ' &middot; ' + esc(INV[r.invoice_status] || r.invoice_status) + '</span>' : '<span style="color:#b45309">No invoice yet</span>') : r.status === 'open' ? '<br><span class="ap-muted">Invoice is raised on Complete</span>' : '') + '</td><td>' + act + '</td></tr>';
    }).join('') + '</table></div>';
  }
  function load() {
    fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { rows = j.data || []; draw(); }).catch(function () { $('j-list').textContent = 'Could not load jobs.'; });
  }
  $('j-chips').addEventListener('click', function (ev) { var f = ev.target.closest && ev.target.closest('[data-f]'); if (f) { filter = f.getAttribute('data-f'); draw(); } });
  $('j-search').addEventListener('input', draw);
  $('d-from').addEventListener('change', draw); $('d-to').addEventListener('change', draw);
  $('d-clear').addEventListener('click', function () { $('d-from').value = ''; $('d-to').value = ''; draw(); });

  /* ---- the add / edit / review form ---- */
  var FIELDS = ['j-q20', 'j-q40', 'j-vessel', 'j-conts', 'j-find', 'j-name', 'j-email', 'j-tin', 'j-phone', 'j-site', 'j-qty', 'j-pests', 'j-chem', 'j-cqty', 'j-dil', 'j-notes'];
  function techSelect(sel) {
    $('j-tech').innerHTML = (opts.is_admin ? '<option value="">Choose a technician</option>' : '') + opts.technicians.map(function (t) { return '<option value="' + esc(t.id) + '">' + esc(t.full_name) + '</option>'; }).join('');
    if (sel) { $('j-tech').value = sel; }
    if (!opts.is_admin && opts.technicians.length === 1) { $('j-tech').value = opts.technicians[0].id; }
  }
  function jobSteps(job) {
    if (!job) { return ''; }
    if (job.status === 'cancelled' || job.status === 'declined') { return '<div class="ap-steps-off">This job was ' + esc(job.status) + '.</div>'; }
    var names = ['Requested', 'Accepted', 'Work done', 'Invoiced'], n = {requested: 1, open: 3}[job.status];
    if (job.status === 'completed') { n = job.invoice_id && (job.invoice_status === 'posted' || job.invoice_status === 'in_erpx') ? 5 : 4; }
    return '<ol class="ap-steps" aria-label="Job progress">' + names.map(function (t, i) { var k = i + 1, st = n > k ? 'done' : (n === k ? 'now' : 'todo'); return '<li class="' + st + '"' + (st === 'now' ? ' aria-current="step"' : '') + '><span class="dot">' + (st === 'done' ? '&#10003;' : k) + '</span><span class="stl">' + t + '</span></li>'; }).join('') + '</ol>';
  }
  function openForm(job) {
    editing = job || null; picked = 0; dsay('');
    FIELDS.forEach(function (id) { $(id).value = ''; }); $('j-found').innerHTML = ''; $('j-photos').value = '';
    $('j-service').value = job ? job.service : 'spraying';
    $('j-date').value = job && job.job_date ? job.job_date : new Date().toISOString().slice(0, 10);
    var review = !!job && job.status === 'requested', edit = !!job && (job.status === 'open' || job.status === 'completed'), done = !!job && job.status === 'completed';
    $('j-title').textContent = review ? 'Review request ' + job.job_no : edit ? (done ? 'Edit completed job ' : 'Edit job ') + job.job_no : 'Add job';
    $('j-steps').innerHTML = jobSteps(job);
    $('j-custbox').hidden = !!job; $('j-photobox').hidden = review;
    $('j-techwrap').hidden = edit; techSelect(job ? job.technician_id : '');
    ['j-service', 'j-site', 'j-qty', 'j-unit', 'j-q20', 'j-q40'].forEach(function (id) { $(id).disabled = done; });
    var rq = $('j-req');
    if (review) {
      rq.hidden = false;
      rq.innerHTML = '<strong>Customer request</strong><br>' + esc(job.customer_name) + ' &middot; ' + esc(job.customer_email) + (job.customer_phone ? ' &middot; ' + esc(job.customer_phone) : '') + (job.customer_tin ? ' &middot; TIN ' + esc(job.customer_tin) : '') +
        (job.customer_address ? '<br>Billing: ' + esc(job.customer_address) : '') + (job.customer_qty ? '<br>Their estimate: ' + esc(job.customer_qty) : '') + '<br>' + extraLinks(job) + '<br><span class="ap-muted">Check the quantity, choose a technician, then Accept. The customer is not told the final quantity until the invoice.</span>';
    } else if (edit) { rq.hidden = false; rq.innerHTML = '<strong>' + esc(job.customer_name) + '</strong> &middot; ' + esc(job.customer_email || '') + (done ? '<br><span class="ap-muted">This job is completed and invoiced, so the service, site and quantity are locked. You can correct the other details.</span>' : ''); } else { rq.hidden = true; }
    if (job) {
      $('j-site').value = job.site_address || ''; $('j-qty').value = job.qty != null ? parseFloat(job.qty) : ''; $('j-unit').value = job.unit || 'm2'; $('j-pests').value = job.target_pests || '';
      $('j-chem').value = job.chemical || ''; $('j-cqty').value = job.chemical_qty != null ? parseFloat(job.chemical_qty) : ''; $('j-cunit').value = job.chemical_unit || 'l'; $('j-dil').value = job.dilution || ''; $('j-notes').value = job.notes || '';
      $('j-vessel').value = job.vessel || ''; $('j-conts').value = job.container_nos || ''; $('j-q20').value = job.qty_20ft != null ? job.qty_20ft : ''; $('j-q40').value = job.qty_40ft != null ? job.qty_40ft : '';
    }
    syncUnit();
    var b = '';
    if (review) { b = '<button class="ap-btn" type="button" data-act="accept">Accept and assign</button> <button class="ap-btn alt" type="button" data-act="decline">Decline</button> '; }
    else if (edit) { b = '<button class="ap-btn" type="button" data-act="update">Save changes</button> '; }
    else { b = '<button class="ap-btn" type="button" data-act="create">Save job</button> <button class="ap-btn alt" type="button" data-act="create_done">Save and complete (raise invoice)</button> '; }
    $('j-btns').innerHTML = b + '<button class="ap-btn alt" type="button" data-act="close">Close</button>';
    $('j-dlg').showModal();
  }
  function syncUnit() { var m = $('j-unit').value === 'mixed'; $('j-mixwrap').hidden = !m; $('j-qtywrap').hidden = m; }
  $('j-unit').addEventListener('change', syncUnit);
  function form() {
    return {service: $('j-service').value, job_date: $('j-date').value, technician_id: $('j-tech').value, site_address: $('j-site').value, qty: $('j-qty').value, qty_20ft: $('j-q20').value, qty_40ft: $('j-q40').value, unit: $('j-unit').value, target_pests: $('j-pests').value,
      vessel: $('j-vessel').value, container_nos: $('j-conts').value, chemical: $('j-chem').value, chemical_qty: $('j-cqty').value, chemical_unit: $('j-cunit').value, dilution: $('j-dil').value, notes: $('j-notes').value};
  }
  function run(act) {
    var f = form(), photos = $('j-photos').files;
    if (act === 'close') { $('j-dlg').close(); return; }
    if (act === 'decline') {
      if (!window.confirm('Decline this request? The customer is not emailed automatically.')) { return; }
      post({action: 'decline', id: editing.id}).then(function () { $('j-dlg').close(); say('Request declined.'); load(); }).catch(function (e) { dsay(e.message, true); });
      return;
    }
    var p;
    if (act === 'accept') { p = post(Object.assign({action: 'accept', id: editing.id}, f)).then(function () { return {job_id: editing.id, reference: editing.job_no}; }); }
    else if (act === 'update') { p = post(Object.assign({action: 'update', id: editing.id}, f)).then(function () { return {job_id: editing.id, reference: editing.job_no}; }); }
    else { p = post(Object.assign({action: 'create', erpx_party_id: picked || '', customer_name: $('j-name').value, customer_email: $('j-email').value, customer_tin: $('j-tin').value, customer_phone: $('j-phone').value}, f)); }
    dsay('Saving…');
    p.then(function (r) { return attachPhotos(r.job_id, photos).then(function () { return r; }); }).then(function (r) {
      if (act === 'create_done') { return completeJob(r.job_id, r.reference).then(function (c) { $('j-dlg').close(); say('Job ' + r.reference + ' completed' + (c.invoice_id ? ' and the invoice was raised. Find it under Invoices.' : '.')); load(); }); }
      $('j-dlg').close(); say(act === 'accept' ? 'Request accepted and assigned. It is now an open job.' : 'Job ' + r.reference + ' saved.'); load();
    }).catch(function (e) { dsay(e.message, true); });
  }
  $('j-btns').addEventListener('click', function (ev) { var a = ev.target.getAttribute && ev.target.getAttribute('data-act'); if (a) { run(a); } });
  $('j-add').onclick = function () { openForm(null); };

  $('j-find').addEventListener('input', function () {
    clearTimeout(tm); var q = this.value;
    tm = setTimeout(function () {
      fetch('api/allpest/erpx_catalog.php?customers=' + encodeURIComponent(q), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
        var box = $('j-found'); box.picks = j.data || [];
        box.innerHTML = box.picks.length ? box.picks.map(function (c, i) { return '<button type="button" class="ap-btn alt" style="margin:3px 6px 3px 0" data-pick="' + i + '">' + esc(c.name) + (c.email ? ' &middot; ' + esc(c.email) : '') + '</button>'; }).join('') : '<p class="ap-muted">No match in the saved ERPX list. Type the customer details below.</p>';
      }).catch(function () {});
    }, 250);
  });
  $('j-found').addEventListener('click', function (ev) {
    var i = ev.target.getAttribute && ev.target.getAttribute('data-pick'); if (i === null || i === undefined) { return; }
    var c = this.picks[+i]; picked = c.erpx_id;
    $('j-name').value = c.name || ''; $('j-email').value = c.email || ''; $('j-tin').value = c.tin || ''; $('j-phone').value = c.phone || '';
    if (!$('j-site').value && c.address) { $('j-site').value = c.address; }
    this.innerHTML = '<p>Billing <strong>' + esc(c.name) + '</strong> (ERPX ' + esc(c.party_code || c.erpx_id) + ').</p>';
  });
  ['j-name', 'j-email', 'j-tin'].forEach(function (id) { $(id).addEventListener('input', function () { picked = 0; }); });


  /* ---- the job's invoice, read-only ---- */
  function openInvoice(id) {
    $('i-title').textContent = 'Invoice'; $('i-body').textContent = 'Loading…'; $('i-btns').innerHTML = '<button class="ap-btn alt" type="button" data-i="close">Close</button>'; $('i-dlg').showModal();
    fetch('api/allpest/invoices.php?id=' + encodeURIComponent(id), {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Could not open the invoice.'); } return j; }); }).then(function (v) {
      $('i-title').innerHTML = 'Invoice ' + esc(v.invoice_no) + ' <span class="jb-tag ' + (v.status === 'posted' || v.status === 'in_erpx' ? 'completed' : 'requested') + '">' + esc(INV[v.status] || v.status) + '</span>';
      var h = '<p>' + esc(v.customer_name) + (v.customer_tin ? ' &middot; TIN ' + esc(v.customer_tin) : '') + '<br><span class="ap-muted">Job ' + esc(v.reference) + ' &middot; dated ' + esc(v.invoice_date) + ' &middot; due ' + esc(v.due_date || '') + '</span></p>' +
        '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Description</th><th>Qty</th><th>Price</th><th>Amount</th></tr>' +
        (v.lines || []).map(function (l) { return '<tr><td>' + esc(l.description) + '</td><td>' + esc(parseFloat(l.qty)) + '</td><td>' + money(l.unit_price) + '</td><td>' + money(l.amount) + '</td></tr>'; }).join('') +
        '</table></div><p style="text-align:right">Subtotal ' + money(v.subtotal) + '<br>Tax (' + esc(parseFloat(v.tax_rate) || 0) + '%) ' + money(v.tax_amount) + '<br><strong>Total ' + money(v.total) + '</strong></p>';
      if (v.status === 'in_erpx') { h += '<p>ERPX invoice <strong>' + esc(v.erpx_invoice_no) + '</strong> is in ERPX as a draft. Finance checks it, posts it and emails the customer there.</p>'; }
      else if (v.status === 'posted') { h += '<p>ERPX invoice <strong>' + esc(v.erpx_invoice_no) + '</strong>, posted ' + esc(v.posted_at || '') + '.</p>'; }
      else { h += '<p class="ap-muted">' + (v.status === 'draft' ? 'Finance checks the prices, then posts it to ERPX from the Invoices page.' : 'It is on its way to ERPX.') + '</p>'; }
      if (v.last_error) { h += '<p style="color:#b91c1c">ERPX said: ' + esc(v.last_error) + '</p>'; }
      h += '<p class="ap-muted">' + (v.sent_at ? 'Emailed to ' + esc(v.sent_to || 'the customer') + ' on ' + esc(String(v.sent_at).slice(0, 16)) + ' UTC.' : 'Not emailed to the customer yet.') + '</p>';
      if (parseFloat(v.total) === 0) { h += '<p style="color:#b45309">The total is 0: no price was found. Check the ERPX product codes and prices in Settings, then finance can correct the draft.</p>'; }
      $('i-body').innerHTML = h;
      $('i-btns').innerHTML = '<a class="ap-btn alt" target="_blank" rel="noopener" style="text-decoration:none" href="api/allpest/invoices.php?pdf=' + encodeURIComponent(id) + '">View PDF</a> <a class="ap-btn alt" style="text-decoration:none" href="api/allpest/invoices.php?pdf=' + encodeURIComponent(id) + '&download=1">Download</a> <button class="ap-btn alt" type="button" data-i="close">Close</button>';
    }).catch(function (e) { $('i-body').textContent = e.message; });
  }
  $('i-btns').addEventListener('click', function (ev) { if (ev.target.getAttribute && ev.target.getAttribute('data-i') === 'close') { $('i-dlg').close(); } });

  /* ---- certificate of treatment (spraying, misting and fogging) ---- */
  var cur = null, cert = null, pad = null, pad2 = null, hasTech = true, countries = [];
  var DURATIONS = [['15 minutes', 15], ['30 minutes', 30], ['45 minutes', 45], ['1 hour', 60], ['1 hour 30 minutes', 90], ['2 hours', 120], ['3 hours', 180], ['4 hours', 240], ['6 hours', 360], ['8 hours', 480], ['12 hours', 720], ['24 hours', 1440]];
  fetch('api/allpest/lookups_public.php', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { countries = j.countries || []; }).catch(function () {});
  function minutesOf(txt) { var hit = DURATIONS.filter(function (d) { return d[0] === txt; })[0]; if (hit) { return hit[1]; } var m = /(\d+(?:\.\d+)?)\s*(h|hr|hour|hours|m|min|mins|minutes)\b/i.exec(txt || ''); return m ? Math.round(parseFloat(m[1]) * (/^h/i.test(m[2]) ? 60 : 1)) : 0; }
  function pick(id, label, v, list, dis) { var has = !v || list.indexOf(v) >= 0; return '<select id="' + id + '"' + dis + '><option value="">Choose…</option>' + (has ? '' : '<option selected>' + esc(v) + '</option>') + list.map(function (x) { return '<option' + (x === v ? ' selected' : '') + '>' + esc(x) + '</option>'; }).join('') + '</select>'; }
  function p2(n) { return (n < 10 ? '0' : '') + n; }
  function autoClear() {
    var t = $('cf-treated_at'), c = $('cf-cleared_at'), m = minutesOf($('cf-duration').value);
    if (!t || !t.value || !m || (c.value && c.getAttribute('data-auto') !== '1')) { return; }
    var d = new Date(t.value); if (isNaN(d.getTime())) { return; } d = new Date(d.getTime() + m * 60000);
    c.value = d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + 'T' + p2(d.getHours()) + ':' + p2(d.getMinutes()); c.setAttribute('data-auto', '1');
  }
  var CF = [['agent', 'Agent', 'wide'], ['origin', 'Country of origin'], ['destination', 'Country of destination'], ['vessel', 'Vessel', 'wide'], ['container_nos', 'Container numbers (one per line)', 'wide', 'area'], ['description', 'Description'], ['place', 'Place of treatment'],
    ['areas', 'Areas covered (one per line)', 'wide', 'area'], ['duration', 'Duration of treatment'], ['method', 'Method of treatment'], ['treated_at', 'Date and time of treatment', '', 'dt'], ['cleared_at', 'Clearance date and time', '', 'dt'],
    ['chemical', 'Chemical application'], ['dose', 'Dose applied'], ['technician_names', 'Technician(s)', 'wide']];
  function loadScript(src) { return new Promise(function (res, rej) { var sc = document.createElement('script'); sc.src = src; sc.onload = res; sc.onerror = rej; document.head.appendChild(sc); }); }
  function cget(url) { return fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); }); }
  function cpost(data) {
    var b = new URLSearchParams(); Object.keys(data).forEach(function (k) { b.append(k, data[k]); });
    return fetch('api/allpest/job_cert.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: b}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); });
  }
  function csay(t, bad) { $('c-msg').textContent = t; $('c-msg').style.color = bad ? '#b91c1c' : ''; }
  function paintCert(j) {
    cert = j.cert; hasTech = !!j.has_tech_signature; var c = cert, issued = c.status === 'issued', dis = issued ? ' disabled' : '';
    $('c-title').innerHTML = 'Certificate of treatment ' + esc(c.cert_no) + ' <span class="jb-tag ' + (issued ? 'completed' : 'requested') + '">' + (issued ? 'Issued' : 'Draft') + '</span>';
    var h = '<div class="jb-grid">' + CF.map(function (f) {
      var v = c[f[0]] || '', id = 'cf-' + f[0], cls = f[2] === 'wide' ? ' wide' : '';
      if (f[3] === 'dt') { v = v ? String(v).replace(' ', 'T').slice(0, 16) : ''; return '<label class="ap-field' + cls + '"><span>' + f[1] + '</span><input id="' + id + '" type="datetime-local" value="' + esc(v) + '"' + dis + '></label>'; }
      if (f[0] === 'origin' || f[0] === 'destination') { return '<label class="ap-field' + cls + '"><span>' + f[1] + '</span>' + pick(id, f[1], c[f[0]] || '', countries, dis) + '</label>'; }
      if (f[0] === 'duration') { return '<label class="ap-field' + cls + '"><span>' + f[1] + '</span>' + pick(id, f[1], c.duration || '', DURATIONS.map(function (d) { return d[0]; }), dis) + '</label>'; }
      if (f[3] === 'area') { return '<label class="ap-field' + cls + '"><span>' + f[1] + '</span><textarea id="' + id + '" rows="3"' + dis + '>' + esc(v) + '</textarea></label>'; }
      return '<label class="ap-field' + cls + '"><span>' + f[1] + '</span><input id="' + id + '" value="' + esc(v) + '"' + dis + '></label>';
    }).join('') + '</div>';
    h += '<div class="jb-req"><strong>Signatures</strong><br>Technician: ' + (j.has_tech_signature ? 'the stored signature of ' + esc(j.technician) + ' is inserted automatically.' : '<span style="color:#b45309">no signature is stored for ' + esc(j.technician || 'the technician') + ' yet. They draw it once when the officer signs, and it is kept for next time.</span>') + '<br>';
    if (issued) { h += 'Biosecurity officer: ' + esc(c.officer_name) + ', ' + esc(c.officer_designation) + ' (signed ' + esc(String(c.officer_signed_at).slice(0, 16)) + ' UTC).'; }
    else {
      h += 'Biosecurity officer:<div class="jb-grid"><label class="ap-field"><span>Choose an officer</span><select id="cf-off"><option value="">Type a name below</option>' + (j.officers || []).map(function (o) { return '<option value="' + esc(o.id) + '" data-n="' + esc(o.full_name) + '" data-d="' + esc(o.designation || 'Biosecurity Officer') + '">' + esc(o.full_name) + '</option>'; }).join('') + '</select></label><span></span>' +
        '<label class="ap-field"><span>Officer name</span><input id="cf-oname" value="' + esc(c.officer_name || '') + '"></label><label class="ap-field"><span>Designation</span><input id="cf-odes" value="' + esc(c.officer_designation || 'Biosecurity Officer') + '"></label></div>';
    }
    $('c-body').innerHTML = h + '</div>';
    var btn = '';
    if (!issued) { btn += '<button class="ap-btn alt" type="button" data-c="save">Save details</button> <button class="ap-btn" type="button" data-c="sign">Officer signs…</button> '; }
    btn += '<a class="ap-btn alt" target="_blank" rel="noopener" href="api/allpest/job_cert.php?job_id=' + encodeURIComponent(cur) + '&pdf=1" style="text-decoration:none">View PDF</a> <a class="ap-btn alt" href="api/allpest/job_cert.php?job_id=' + encodeURIComponent(cur) + '&pdf=1&download=1" style="text-decoration:none">Download</a> ';
    if (issued && j.is_admin) { btn += '<button class="ap-btn alt" type="button" data-c="reopen">Reopen</button> '; }
    $('c-btns').innerHTML = btn + '<button class="ap-btn alt" type="button" data-c="close">Close</button>';
  }
  function certForm() {
    var o = {action: 'save', job_id: cur}; CF.forEach(function (f) { o[f[0]] = $('cf-' + f[0]).value; }); if ($('cf-oname')) { o.officer_name = $('cf-oname').value; o.officer_designation = $('cf-odes').value; } return o;
  }
  function openCert(id) {
    cur = id; if (!countries.length) { fetch('api/allpest/lookups_public.php', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { countries = j.countries || []; }).catch(function () {}); }
     csay(''); $('c-body').textContent = 'Loading…'; $('c-btns').innerHTML = ''; $('c-dlg').showModal();
    cget('api/allpest/job_cert.php?job_id=' + encodeURIComponent(id)).then(paintCert).catch(function (e) { $('c-body').textContent = e.message; $('c-btns').innerHTML = '<button class="ap-btn alt" type="button" data-c="close">Close</button>'; });
  }
  $('c-body').addEventListener('change', function (ev) {
    if (ev.target.id === 'cf-cleared_at') { ev.target.removeAttribute('data-auto'); return; }
    if (ev.target.id === 'cf-treated_at' || ev.target.id === 'cf-duration') { autoClear(); return; }
    if (ev.target.id !== 'cf-off') { return; }
    var o = ev.target.selectedOptions[0]; if (o && o.value) { $('cf-oname').value = o.getAttribute('data-n'); $('cf-odes').value = o.getAttribute('data-d'); }
  });
  $('c-btns').addEventListener('click', function (ev) {
    var a = ev.target.getAttribute && ev.target.getAttribute('data-c'); if (!a) { return; }
    if (a === 'close') { $('c-dlg').close(); load(); return; }
    if (a === 'save') { csay('Saving…'); cpost(certForm()).then(function (j) { paintCert(j); csay('Saved.'); }).catch(function (e) { csay(e.message, true); }); return; }
    if (a === 'reopen') { if (!window.confirm('Reopen this certificate? Both signatures are cleared and it must be signed again.')) { return; } cpost({action: 'reopen', job_id: cur}).then(function (j) { paintCert(j); csay('Reopened as a draft.'); }).catch(function (e) { csay(e.message, true); }); return; }
    if (a === 'sign') {
      if (!$('cf-oname').value.trim()) { csay('Enter the officer\'s name first.', true); return; }
      cpost(certForm()).then(function () { $('s-msg').textContent = ''; $('s-techbox').hidden = hasTech; $('s-dlg').showModal(); return (window.ApSignPad ? Promise.resolve() : loadScript('assets/js/allpest/signpad.js?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/signpad.js'); ?>')); })
        .then(function () { pad = window.ApSignPad($('s-pad')); pad2 = hasTech ? null : window.ApSignPad($('s-pad2')); }).catch(function (e) { $('s-dlg').close(); csay(e.message, true); });
    }
  });
  $('s-clear').onclick = function () { if (pad) { pad.clear(); } if (pad2) { pad2.clear(); } };
  $('s-cancel').onclick = function () { $('s-dlg').close(); };
  $('s-ok').onclick = function () {
    var png = pad ? pad.toPng() : null; if (!png) { $('s-msg').textContent = 'Please sign in the box first.'; $('s-msg').style.color = '#b91c1c'; return; }
    var png2 = pad2 ? pad2.toPng() : null; if (!hasTech && !png2) { $('s-msg').textContent = 'The technician also needs to sign in the second box.'; $('s-msg').style.color = '#b91c1c'; return; }
    $('s-ok').disabled = true;
    var req = {action: 'sign', job_id: cur, officer_name: $('cf-oname').value, officer_designation: $('cf-odes').value, signature: png}; if (png2) { req.tech_signature = png2; }
    cpost(req).then(function (j) { $('s-dlg').close(); paintCert(j); csay('Certificate issued. It will be attached to the invoice email.'); load(); })
      .catch(function (e) { $('s-msg').textContent = e.message; $('s-msg').style.color = '#b91c1c'; }).then(function () { $('s-ok').disabled = false; });
  };
  $('j-list').addEventListener('change', function (ev) {
    var id = ev.target.getAttribute && ev.target.getAttribute('data-photos'); if (!id || !ev.target.files.length) { return; }
    attachPhotos(id, ev.target.files).then(function (r) { say('Photos saved as one PDF (' + r.pages + ' page(s)).'); load(); }).catch(function (e) { say(e.message, true); });
  });
  // Chemicals used on a job: picked from stock, so the stock goes down and the job shows what was used.
  function chemFields(items) {
    var o = {}; items.forEach(function (it, i) { o['chemicals[' + i + '][lot_id]'] = it.lot_id; o['chemicals[' + i + '][qty]'] = it.qty; }); return o;
  }
  function chemRowHtml() {
    var lots = opts.chemical_lots || [];
    return '<div class="ap-grid" style="grid-template-columns:2fr 1fr;align-items:end"><label class="ap-field"><span>Chemical</span><select data-ch="lot"><option value="">Choose a chemical</option>' + lots.map(function (l) {
      return '<option value="' + esc(l.id) + '" data-unit="' + esc(l.unit) + '">' + esc(l.product) + ' (lot ' + esc(l.lot_ref) + ', ' + esc(Number(l.balance_g).toLocaleString()) + ' ' + esc(l.unit) + ' left)</option>';
    }).join('') + '</select></label><label class="ap-field"><span>Quantity used <b data-ch="unit"></b></span><input data-ch="qty" inputmode="decimal" autocomplete="off"></label></div>';
  }
  function chemDialog(title, okLabel, lead, submit, done, cancelled) {
    var d = $('ch-dlg'); $('ch-title').textContent = title; $('ch-lead').textContent = lead; $('ch-err').textContent = ''; $('ch-ok').textContent = okLabel; $('ch-ok').disabled = false;
    $('ch-rows').innerHTML = chemRowHtml();
    function items() {
      return [].map.call($('ch-rows').querySelectorAll('.ap-grid'), function (g) { return {lot_id: g.querySelector('[data-ch="lot"]').value, qty: g.querySelector('[data-ch="qty"]').value.trim()}; });
    }
    $('ch-rows').onchange = function (ev) { var g = ev.target.closest('.ap-grid'); if (g && ev.target.getAttribute('data-ch') === 'lot') { var o = ev.target.selectedOptions[0]; g.querySelector('[data-ch="unit"]').textContent = o && o.dataset.unit ? '(' + o.dataset.unit + ')' : ''; } };
    $('ch-add').onclick = function () { $('ch-rows').insertAdjacentHTML('beforeend', chemRowHtml()); };
    $('ch-cancel').onclick = function () { d.close(); if (cancelled) { cancelled(); } };
    $('ch-ok').onclick = function () {
      $('ch-ok').disabled = true; $('ch-err').textContent = ''; $('ch-err').style.color = '';
      submit(items()).then(function (r) { d.close(); done(r); }, function (e) { $('ch-ok').disabled = false; $('ch-err').textContent = e.message; $('ch-err').style.color = '#b91c1c'; });
    };
    d.showModal();
  }
  // Complete a job. With chemicals in stock the technician is asked what was used first; without, it just completes.
  function completeJob(id, label) {
    return new Promise(function (resolve, reject) {
      if (!(opts.chemical_lots || []).length) { post({action: 'complete', id: id}).then(resolve, reject); return; }
      chemDialog('Complete job ' + label, 'Complete job', 'Choose what was used so it comes off stock. Leave the rows empty if no chemical was used.',
        function (items) { return post(Object.assign({action: 'complete', id: id}, chemFields(items))); }, resolve, function () { reject({cancelled: true}); });
    });
  }
  $('j-list').addEventListener('click', function (ev) {
    var t = ev.target, ed = t.getAttribute && t.getAttribute('data-edit');
    var ce = t.getAttribute && t.getAttribute('data-cert'); if (ce) { openCert(ce); return; }
    var iv = t.getAttribute && t.getAttribute('data-inv'); if (iv) { openInvoice(iv); return; }
    var chj = t.getAttribute && t.getAttribute('data-chem');
    if (chj) { var cj = rows.filter(function (r) { return r.id === chj; })[0]; chemDialog('Chemicals used on ' + (cj ? cj.job_no : 'the job'), 'Record chemicals', 'Choose what was used so it comes off stock. Use Add another chemical for more than one.', function (items) { return post(Object.assign({action: 'chemicals', id: chj}, chemFields(items))); }, function () { say('Chemicals recorded and taken off stock.'); load(); }); return; }
    var rz = t.getAttribute && t.getAttribute('data-raise');
    if (rz) { t.disabled = true; post({action: 'raise_invoice', id: rz}).then(function (r) { say('Invoice raised.'); load(); openInvoice(r.invoice_id); }).catch(function (e) { say(e.message, true); t.disabled = false; }); return; }
    if (ed) { var job = rows.filter(function (r) { return r.id === ed; })[0]; if (job) { openForm(job); } return; }
    var rm = t.getAttribute && t.getAttribute('data-rmphotos');
    if (rm) {
      if (!window.confirm('Delete all the photos on this job? You can upload them again afterwards.')) { return; }
      t.disabled = true;
      post({action: 'remove_photos', id: rm}).then(function () { say('Photos deleted. Add them again with Photos.'); load(); }).catch(function (e) { say(e.message, true); t.disabled = false; });
      return;
    }
    var id = t.getAttribute && t.getAttribute('data-done'); if (!id) { return; }
    t.disabled = true;
    var jn = rows.filter(function (r) { return r.id === id; })[0];
    completeJob(id, jn ? jn.job_no : '').then(function (c) { say(c.invoice_id ? 'Job completed and the invoice was raised.' : 'Job completed.'); load(); }).catch(function (e) { if (!e.cancelled) { say(e.message, true); } t.disabled = false; });
  });
  fetch(api + '?options=1', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { opts = j; }).catch(function () {});
  load();
})();
</script>
