<?php
declare(strict_types=1);
/** Pest control jobs (spraying, misting, fogging): a technician makes a job without a portal request, does it, completes it, and the invoice is raised at once. */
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
<div class="ap-scope">
  <h1>Pest control jobs</h1>
  <p id="jmsg" class="ap-muted">Spraying, misting and fogging. Make the job, do the work, press Complete, and the invoice is raised straight away.</p>
  <label class="ap-field" style="max-width:360px"><span>Photos to a page in the PDF</span><select id="j-perpage"><?php foreach ([4, 6, 8, 10] as $n): ?><option value="<?php echo $n; ?>"<?php echo $n === $perPageNow ? ' selected' : ''; ?>><?php echo $n; ?> photos to a page<?php echo $n === $perPageNow ? ' (default)' : ''; ?></option><?php endforeach; ?></select></label>
  <div id="j-prog"></div>
  <div class="ap-card"><h2>New job</h2>
    <div class="ap-grid">
      <label class="ap-field"><span>Service</span><select id="j-service"><option value="spraying">Spraying</option><option value="misting">Misting</option><option value="fogging">Fogging</option></select></label>
      <label class="ap-field"><span>Date</span><input id="j-date" type="date"></label>
    </div>
    <label class="ap-field"><span>Find a customer in ERPX</span><input id="j-find" type="search" autocomplete="off" placeholder="Name, email or TIN, or type a new customer below"></label>
    <div id="j-found"></div>
    <div class="ap-grid">
      <label class="ap-field"><span>Customer name</span><input id="j-name"></label>
      <label class="ap-field"><span>Customer email</span><input id="j-email" type="email"></label>
      <label class="ap-field"><span>TIN (optional)</span><input id="j-tin"></label>
      <label class="ap-field"><span>Phone (optional)</span><input id="j-phone"></label>
    </div>
    <label class="ap-field"><span>Site address</span><input id="j-site"></label>
    <div class="ap-grid">
      <label class="ap-field"><span>Quantity</span><input id="j-qty" inputmode="decimal" placeholder="e.g. 150"></label>
      <label class="ap-field"><span>Measured in</span><select id="j-unit"><option value="m2">Area (m²)</option><option value="visit">Visits</option><option value="20ft">20ft containers</option><option value="40ft">40ft containers</option></select></label>
    </div>
    <label class="ap-field"><span>Target pests</span><input id="j-pests" placeholder="e.g. cockroaches, ants, mosquitoes"></label>
    <div class="ap-grid">
      <label class="ap-field"><span>Chemical used</span><input id="j-chem"></label>
      <label class="ap-field"><span>Amount used</span><input id="j-cqty" inputmode="decimal"></label>
      <label class="ap-field"><span>Unit</span><select id="j-cunit"><option value="l">litres</option><option value="ml">ml</option><option value="kg">kg</option><option value="g">g</option></select></label>
      <label class="ap-field"><span>Dilution</span><input id="j-dil" placeholder="e.g. 1:50"></label>
    </div>
    <label class="ap-field"><span>Notes</span><input id="j-notes"></label>
    <label class="ap-field"><span>Site photos (optional, choose several)</span><input id="j-photos" type="file" accept="image/*" multiple></label>
    <p class="ap-muted" id="j-photo-note">The photos are saved as one small PDF on the job. More to a page makes a smaller file; fewer to a page makes the photos bigger.</p>
    <p><button class="ap-btn" id="j-save" type="button">Save job</button> <button class="ap-btn alt" id="j-save-done" type="button">Save and complete (raise invoice)</button></p>
  </div>
  <div class="ap-card"><h2>Jobs</h2><div id="j-list">Loading…</div></div>
</div>
<script>
(function () {
  var api = 'api/allpest/jobs.php', msg = document.getElementById('jmsg'), picked = 0, tm = null;
  function $(id) { return document.getElementById(id); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; msg.scrollIntoView({block: 'nearest'}); }
  function post(data) {
    var b = new URLSearchParams(); Object.keys(data).forEach(function (k) { [].concat(data[k]).forEach(function (v) { b.append(k, v); }); });
    return fetch(api, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: b}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); });
  }
  function ensureUpload() {
    if (window.ApUpload) { return Promise.resolve(); }
    return new Promise(function (res, rej) { var sc = document.createElement('script'); sc.src = 'assets/js/allpest/upload.js?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/upload.js'); ?>'; sc.onload = res; sc.onerror = rej; document.head.appendChild(sc); });
  }
  var bar = null;
  function progressBar() { if (!bar) { var host = $('j-prog'); bar = window.ApUpload.bar(host); } return bar; }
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
  $('j-date').value = new Date().toISOString().slice(0, 10);
  $('j-find').addEventListener('input', function () {
    clearTimeout(tm); var q = this.value;
    tm = setTimeout(function () {
      fetch('api/allpest/erpx_catalog.php?customers=' + encodeURIComponent(q), {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
        var box = $('j-found'); box.picks = j.data || [];
        box.innerHTML = box.picks.length ? box.picks.map(function (c, i) { return '<button type="button" class="ap-btn alt" style="margin:3px 6px 3px 0" data-pick="' + i + '">' + esc(c.name) + (c.email ? ' &middot; ' + esc(c.email) : '') + '</button>'; }).join('') : '<p class="ap-muted">No match in the saved ERPX list. Type the customer below; they are added to ERPX when the invoice posts.</p>';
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
  function form() {
    return {action: 'create', service: $('j-service').value, job_date: $('j-date').value, erpx_party_id: picked || '', customer_name: $('j-name').value, customer_email: $('j-email').value, customer_tin: $('j-tin').value, customer_phone: $('j-phone').value,
      site_address: $('j-site').value, qty: $('j-qty').value, unit: $('j-unit').value, target_pests: $('j-pests').value, chemical: $('j-chem').value, chemical_qty: $('j-cqty').value, chemical_unit: $('j-cunit').value, dilution: $('j-dil').value, notes: $('j-notes').value};
  }
  function reset() { ['j-find', 'j-name', 'j-email', 'j-tin', 'j-phone', 'j-site', 'j-qty', 'j-pests', 'j-chem', 'j-cqty', 'j-dil', 'j-notes'].forEach(function (id) { $(id).value = ''; }); $('j-found').innerHTML = ''; $('j-photos').value = ''; picked = 0; }
  function save(done) {
    var photos = $('j-photos').files;
    post(form()).then(function (r) {
      return attachPhotos(r.job_id, photos).then(function () { return r; });
    }).then(function (r) {
      reset();
      if (!done) { say('Job ' + r.reference + ' saved. Press Complete when the work is done.'); load(); return; }
      return post({action: 'complete', id: r.job_id}).then(function (c) { say('Job ' + r.reference + ' completed' + (c.invoice_id ? ' and the invoice was raised. Find it under Invoices.' : '.')); load(); });
    }).catch(function (e) { say(e.message, true); });
  }
  $('j-save').onclick = function () { save(false); };
  $('j-save-done').onclick = function () { save(true); };
  function load() {
    fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      var rows = j.data || [];
      if (!rows.length) { $('j-list').textContent = 'No jobs yet.'; return; }
      $('j-list').innerHTML = '<div style="overflow-x:auto"><table class="ap-table" style="width:100%"><tr><th>Job</th><th>Date</th><th>Service</th><th>Customer / site</th><th>Qty</th><th>Status</th><th>Invoice</th><th></th></tr>' + rows.map(function (r) {
        return '<tr><td><strong>' + esc(r.job_no) + '</strong></td><td>' + esc(r.job_date) + '</td><td>' + esc(r.service) + '</td><td>' + esc(r.customer_name) + '<br><span class="ap-muted">' + esc(r.site_address) + '</span></td><td>' + esc(r.qty) + ' ' + ({m2: 'm²', '20ft': '× 20ft', '40ft': '× 40ft'}[r.unit] || 'visit(s)') + '</td><td>' + esc(r.status) + '</td><td>' + (r.invoice_no ? esc(r.invoice_no) + ' <span class="ap-muted">(' + esc(r.invoice_status) + ')</span>' : '') + '</td><td>' +
          (r.photos_pdf_file_id ? '<a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(r.photos_pdf_file_id) + '">Photos PDF</a> ' : '') +
          (r.photos_pdf_file_id ? '<button type="button" class="ap-btn alt" data-rmphotos="' + esc(r.id) + '">Delete photos</button> ' : '') + '<label class="ap-btn alt" style="cursor:pointer">' + (r.photos_pdf_file_id ? 'Add photos' : 'Photos') + '<input type="file" accept="image/*" multiple hidden data-photos="' + esc(r.id) + '"></label> ' +
          (r.status === 'open' ? '<button type="button" class="ap-btn" data-done="' + esc(r.id) + '">Complete</button>' : '') + '</td></tr>';
      }).join('') + '</table></div>';
    }).catch(function () { $('j-list').textContent = 'Could not load jobs.'; });
  }
  $('j-list').addEventListener('change', function (ev) {
    var id = ev.target.getAttribute && ev.target.getAttribute('data-photos'); if (!id || !ev.target.files.length) { return; }
    attachPhotos(id, ev.target.files).then(function (r) { say('Photos saved as one PDF (' + r.pages + ' page(s)).'); load(); }).catch(function (e) { say(e.message, true); });
  });
  $('j-list').addEventListener('click', function (ev) {
    var rm = ev.target.getAttribute && ev.target.getAttribute('data-rmphotos');
    if (rm) {
      if (!window.confirm('Delete all the photos on this job? You can upload them again afterwards.')) { return; }
      ev.target.disabled = true;
      post({action: 'remove_photos', id: rm}).then(function () { say('Photos deleted. Add them again with Photos.'); load(); }).catch(function (e) { say(e.message, true); ev.target.disabled = false; });
      return;
    }
    var id = ev.target.getAttribute && ev.target.getAttribute('data-done'); if (!id) { return; }
    ev.target.disabled = true;
    post({action: 'complete', id: id}).then(function (c) { say(c.invoice_id ? 'Job completed and the invoice was raised.' : 'Job completed.'); load(); }).catch(function (e) { say(e.message, true); ev.target.disabled = false; });
  });
  load();
})();
</script>
