<?php
declare(strict_types=1);
/** All Pest settings, loaded inline in the StudioX shell (sidebar: All Pest > Settings). Saves each field through api/allpest/settings.php. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.settings')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$fields = [
    'Company' => [['company_name', 'Company name', 'text'], ['company_address', 'Company address', 'text'], ['company_phone', 'Company phone', 'text'], ['company_email', 'Company email (printed on documents)', 'email'], ['company_website', 'Company website', 'text'], ['treatment_provider_id', 'Treatment provider ID', 'text'], ['staff_email', 'Office email (request notifications)', 'email']],
    'Invoicing (NuvisERPX)' => [['erpx.base_url', 'ERPX address', 'text'], ['erpx.api_key', 'ERPX API key', 'password'], ['erpx.portal_secret', 'Shared secret for the ERPX customer portal link', 'password'], ['erpx.product.general', 'ERPX product code: general fumigation', 'text'],
        ['erpx.product.perishable', 'ERPX product code: perishable fumigation', 'text'], ['erpx.product.spraying', 'ERPX product code: spraying', 'text'], ['erpx.product.misting', 'ERPX product code: misting', 'text'], ['erpx.product.fogging', 'ERPX product code: fogging', 'text'], ['erpx.product.spraying_20ft', 'ERPX product code: spraying per 20ft container', 'text'], ['erpx.product.spraying_40ft', 'ERPX product code: spraying per 40ft container', 'text'], ['erpx.product.misting_20ft', 'ERPX product code: misting per 20ft container', 'text'], ['erpx.product.misting_40ft', 'ERPX product code: misting per 40ft container', 'text'], ['erpx.product.fogging_20ft', 'ERPX product code: fogging per 20ft container', 'text'], ['erpx.product.fogging_40ft', 'ERPX product code: fogging per 40ft container', 'text'], ['erpx.tax_rate', 'Tax rate (%)', 'text'], ['invoice.mode', 'Send invoices to ERPX', 'mode'], ['invoice.auto_email', 'Email the invoice PDF to the customer', 'emailwhen']],
    'Invoice PDF (same layout as NuvisERPX)' => [['invoice.company_tin', 'Company TIN', 'text'], ['invoice.vat_no', 'VAT registration no.', 'text'], ['invoice.currency', 'Currency (e.g. FJD)', 'text'], ['invoice.label_color', 'Invoice colour (e.g. #1e3a8a)', 'text'],
        ['invoice.bank_details', 'How to pay (bank details)', 'text'], ['invoice.footer_notes', 'Footer text', 'text']],
    'Fogging certificates' => [['jobcert.prefix', 'Certificate number prefix (default AP-FO-)', 'text'], ['jobcert.next', 'Next certificate number (e.g. 71 gives AP-FO-071). Logo and company details above are printed on every certificate.', 'text']],
    'Photos' => [['photos.per_page', 'Photos to a page in the PDF made from uploaded photos (jobs, records and customer requests). Staff can change it for a single upload.', 'perpage']],
    'Public request form limits' => [['intake_limit_ip', 'Requests per hour from one network address (default 30)', 'text'], ['intake_limit_email', 'Requests per hour for one customer email (default 5)', 'text'], ['intake_limit_portal', 'Requests per hour for one signed-in portal customer (default 20)', 'text']],
    'Automatic forecast' => [['country_code', 'Country for address lookup (two letters, e.g. FJ)', 'text'], ['default_site_lat', 'Default site latitude (used if the address is not found)', 'text'], ['default_site_lng', 'Default site longitude', 'text']],
    'Certificates and stock' => [['certificate_admin_verify', 'Admin verifies certificates (1 = yes)', 'text'], ['certificate_target', 'Certificate target', 'text'], ['certificate_additional_declarations', 'Certificate additional declarations', 'text'], ['stock.low_threshold_g', 'Low stock alert (grams)', 'text']],
];
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<div class="ap-scope">
  <h1>All Pest settings</h1>
  <p id="msg" class="ap-muted"></p>
  <?php foreach ($fields as $title => $list): ?>
  <div class="ap-card"><h2><?php echo htmlspecialchars($title); ?></h2>
    <?php foreach ($list as [$k, $label, $type]): ?>
      <label class="ap-field"><span><?php echo htmlspecialchars($label); ?></span>
      <?php if ($type === 'mode'): ?>
        <select data-k="<?php echo $k; ?>"><option value="reviewed">Reviewed by office first</option><option value="auto">Send automatically</option></select>
      <?php elseif ($type === 'perpage'): ?>
        <select data-k="<?php echo $k; ?>"><option value="4">4 to a page (largest photos)</option><option value="6">6 to a page</option><option value="8">8 to a page</option><option value="10">10 to a page (default, smallest file)</option></select>
      <?php elseif ($type === 'emailwhen'): ?>
        <select data-k="<?php echo $k; ?>"><option value="0">No, finance sends it</option><option value="generated">As soon as the invoice is generated</option><option value="posted">When it is posted to ERPX</option></select>
      <?php else: ?>
        <input data-k="<?php echo $k; ?>" type="<?php echo $type; ?>" autocomplete="off">
      <?php endif; ?></label>
    <?php endforeach; ?>
  </div>
  <?php endforeach; ?>
  <div class="ap-card"><h2>ERPX customers and products</h2>
    <p class="ap-muted">A saved copy of your ERPX customers and product prices. Invoices use it, so billing carries on if ERPX is unreachable. It refreshes when you press the button.</p>
    <p id="sync-info" class="ap-muted"></p>
    <button class="ap-btn" id="sync-now" type="button">Sync from ERPX</button></div>
  <div class="ap-card"><h2>Dropdown lists</h2>
    <p class="ap-muted">The choices customers and technicians pick from. A disabled entry disappears from the dropdowns but stays on records already made.</p>
    <label class="ap-field"><span>List</span><select id="lk-kind"><option value="country">Countries</option><option value="movement">Import / export</option><option value="purpose">Commercial / personal</option></select></label>
    <div id="lk-list" style="max-height:260px;overflow:auto"></div>
    <div class="ap-grid"><label class="ap-field"><span id="lk-code-l">Code</span><input id="lk-code" maxlength="30"></label><label class="ap-field"><span>Name</span><input id="lk-label" maxlength="100"></label></div>
    <button class="ap-btn" id="lk-add" type="button">Add or update</button></div>
  <div class="ap-card"><h2>Company logo</h2>
    <p class="ap-muted">Printed at the top of every record of fumigation and certificate, with the company details above.</p>
    <p><img id="logo-prev" alt="Company logo" style="max-height:80px;display:none"></p>
    <input type="file" id="logo-file" accept="image/png,image/jpeg"> <button class="ap-btn" id="logo-up" type="button">Upload logo</button> <button class="ap-btn" id="logo-clear" type="button">Remove logo</button></div>
  <div class="ap-card"><h2>Set up forms and menu</h2>
    <p class="ap-muted">Creates any missing All Pest forms, menu entries and the customer request link. Safe to run again.</p>
    <button class="ap-btn" id="install">Set up / repair</button> <p id="link"></p></div>
</div>
<script>
(function () {
  var api = 'api/allpest/settings.php', msg = document.getElementById('msg');
  function say(t, bad) { msg.textContent = t; msg.style.color = bad ? '#b91c1c' : ''; }
  fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
    document.querySelectorAll('[data-k]').forEach(function (el) { el.value = (j.settings || {})[el.dataset.k] || (el.dataset.k === 'invoice.mode' ? 'reviewed' : (el.dataset.k === 'invoice.auto_email' ? '0' : (el.dataset.k === 'photos.per_page' ? '10' : ''))); });
  }).catch(function () { say('Could not load settings.', true); });
  var si = document.getElementById('sync-info');
  function syncInfo(j) { si.textContent = j.last_sync ? 'Last synced ' + j.last_sync + ' UTC: ' + j.customers + ' customers, ' + j.products + ' products.' + (j.last_error ? ' Last attempt failed: ' + j.last_error : '') : 'Not synced yet.' + (j.last_error ? ' ' + j.last_error : ''); }
  fetch('api/allpest/erpx_catalog.php', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(syncInfo).catch(function () {});
  document.getElementById('sync-now').onclick = function () {
    si.textContent = 'Syncing…';
    fetch('api/allpest/erpx_catalog.php', {method: 'POST', credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { syncInfo(j); if (j.error) { say('ERPX could not be reached: ' + j.error + '. The saved copy is still in use.', true); } else { say('Synced from ERPX.'); } }).catch(function () { say('Sync failed.', true); });
  };
  document.querySelectorAll('[data-k]').forEach(function (el) {
    el.addEventListener('change', function () {
      var b = new URLSearchParams({key: el.dataset.k, value: el.value});
      fetch(api, {method: 'POST', body: b, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
        .then(function (x) { say(x[0] ? 'Saved.' : (x[1].error || 'Not saved.'), !x[0]); }).catch(function () { say('Not saved: no connection.', true); });
    });
  });
  var prev = document.getElementById('logo-prev');
  var lk = {api: 'api/allpest/lookups.php', data: null};
  function lkEsc(t) { return String(t).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function lkSave(kind, code, label, active) {
    var b = new URLSearchParams({kind: kind, code: code, label: label, active: active ? '1' : '0'});
    return fetch(lk.api, {method: 'POST', body: b, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
      .then(function (x) { say(x[0] ? 'Saved.' : (x[1].error || 'Not saved.'), !x[0]); if (x[0]) { lkLoad(); } });
  }
  function lkDraw() {
    var kind = document.getElementById('lk-kind').value, rows = (lk.data || {})[kind] || [];
    document.getElementById('lk-code-l').textContent = kind === 'country' ? 'Code (2 letters)' : 'Code (lower case)';
    document.getElementById('lk-list').innerHTML = '<table class="ap-table"><tbody>' + rows.map(function (r) {
      return '<tr><td>' + lkEsc(r.label) + '</td><td class="ap-muted">' + lkEsc(r.code) + '</td><td><button type="button" class="ap-btn alt" data-code="' + lkEsc(r.code) + '" data-label="' + lkEsc(r.label) + '" data-on="' + (r.active ? 1 : 0) + '">' + (r.active ? 'Disable' : 'Enable') + '</button></td></tr>';
    }).join('') + '</tbody></table>';
    document.querySelectorAll('#lk-list button').forEach(function (bt) { bt.addEventListener('click', function () { lkSave(kind, bt.dataset.code, bt.dataset.label, bt.dataset.on !== '1'); }); });
  }
  function lkLoad() { fetch(lk.api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { lk.data = j; lkDraw(); }).catch(function () { say('Could not load the lists.', true); }); }
  document.getElementById('lk-kind').addEventListener('change', lkDraw);
  document.getElementById('lk-add').addEventListener('click', function () { lkSave(document.getElementById('lk-kind').value, document.getElementById('lk-code').value, document.getElementById('lk-label').value, true); });
  lkLoad();
  function showLogo(on) { prev.style.display = on ? '' : 'none'; if (on) { prev.src = api + '?logo=1&_=' + Date.now(); } }
  fetch(api, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) { showLogo(!!(j.settings && j.settings.has_logo)); }).catch(function () {});
  document.getElementById('logo-up').addEventListener('click', function () {
    var f = document.getElementById('logo-file').files[0]; if (!f) { say('Choose a logo image first.', true); return; }
    var fd = new FormData(); fd.append('action', 'logo'); fd.append('file', f);
    fetch(api, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
      .then(function (x) { say(x[0] ? 'Logo saved.' : (x[1].error || 'Not saved.'), !x[0]); if (x[0]) { showLogo(true); } }).catch(function () { say('Not saved: no connection.', true); });
  });
  document.getElementById('logo-clear').addEventListener('click', function () {
    fetch(api, {method: 'POST', body: new URLSearchParams({action: 'logo_clear'}), credentials: 'same-origin'}).then(function () { say('Logo removed.'); showLogo(false); });
  });
  document.getElementById('install').addEventListener('click', function () {
    fetch(api, {method: 'POST', body: new URLSearchParams({action: 'install'}), credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
      say('Done. Forms created: ' + ((j.forms_created || []).length || 0) + '. Reload to see new menu entries.');
      if (j.public_form) { var u = new URL(j.public_form, location.href.replace(/[^\/]*$/, '')).href; document.getElementById('link').textContent = 'Customer request link: ' + u; }
    }).catch(function () { say('Setup failed.', true); });
  });
})();
</script>
