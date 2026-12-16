<?php
declare(strict_types=1);
/** Admin API: install settings. GET returns them (the ERPX key is masked) plus due reminders; POST {key, value} sets one whitelisted key; POST action=install creates roles and the menu. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApForms.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApBranding', 'ApStock', 'ApReminders'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.settings');

const AP_SETTING_KEYS = ['company_name', 'company_address', 'company_phone', 'company_email', 'company_website', 'treatment_provider_id', 'staff_email', 'default_site_lat', 'default_site_lng', 'country_code', 'intake_limit_ip', 'intake_limit_email', 'intake_limit_portal', 'erpx.portal_secret', 'invoice.mode', 'invoice.auto_email', 'erpx.base_url', 'erpx.api_key', 'erpx.product.general', 'erpx.product.perishable', 'erpx.product.spraying', 'erpx.product.misting', 'erpx.product.fogging', 'erpx.product.spraying_20ft', 'erpx.product.spraying_40ft', 'erpx.product.misting_20ft', 'erpx.product.misting_40ft', 'erpx.product.fogging_20ft', 'erpx.product.fogging_40ft',
    'erpx.tax_rate', 'invoice.company_tin', 'invoice.vat_no', 'invoice.bank_details', 'invoice.footer_notes', 'invoice.label_color', 'invoice.currency', 'certificate_admin_verify', 'certificate_target', 'certificate_additional_declarations', 'stock.low_threshold_g', 'photos.per_page', 'jobcert.prefix', 'jobcert.next', 'redis.enabled', 'redis.host', 'redis.port', 'redis.password', 'redis.db'];

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['logo'])) {
    $b = ApBranding::load();
    if (!$b['logo_path']) { http_response_code(404); header('Content-Type: application/json'); echo json_encode(['error' => 'No logo set']); exit; }
    header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-cache');
    readfile($b['logo_path']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $out = [];
    foreach (AP_SETTING_KEYS as $k) { $out[$k] = (string)ApSettings::get($k, ''); }
    foreach (['erpx.api_key', 'erpx.portal_secret', 'redis.password'] as $secretKey) { if (($out[$secretKey] ?? '') !== '') { $out[$secretKey] = str_repeat('*', 8); } }
    $out['has_logo'] = ApBranding::load()['logo_path'] ? '1' : '';
    echo json_encode(['settings' => $out, 'reminders' => ApReminders::due(new DateTimeImmutable('now', new DateTimeZone('UTC')))]);
    exit;
}
if (($_POST['action'] ?? '') === 'logo') {
    try {
        if (!isset($_FILES['file'])) { throw new ApUploadRejected('Choose a logo image first.'); }
        ApUploads::configure($db, null);
        $r = ApUploads::store($_FILES['file'], 'other', (string)($_SESSION['nu_user_id'] ?? 'unknown'), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255));
        ApBranding::setLogo($r['file_id']);
        echo json_encode(['ok' => true]);
    } catch (ApUploadRejected | InvalidArgumentException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]); }
    exit;
}
if (($_POST['action'] ?? '') === 'logo_clear') { ApBranding::clearLogo(); echo json_encode(['ok' => true]); exit; }
if (($_POST['action'] ?? '') === 'install') {
    ApAccess::install($db, (int)ProjectContext::getId());
    $made = ApForms::provision($db, (int)ProjectContext::getId(), (int)($_SESSION['nu_user_id'] ?? 0));
    $token = ApForms::provisionPublicShare($db, (int)ProjectContext::getId(), (string)($_SESSION['nu_user_id'] ?? ''), (string)ApSettings::get('staff_email', ''));
    echo json_encode(['ok' => true, 'forms_created' => $made, 'public_form' => $token ? 'public_form.php?t=' . $token : null]);
    exit;
}
$k = (string)($_POST['key'] ?? '');
if (!in_array($k, AP_SETTING_KEYS, true)) { http_response_code(422); echo json_encode(['error' => 'Unknown setting']); exit; }
$v = trim((string)($_POST['value'] ?? ''));
if (in_array($k, ['erpx.api_key', 'erpx.portal_secret', 'redis.password'], true) && $v === str_repeat('*', 8)) { echo json_encode(['ok' => true]); exit; }
if ($k === 'invoice.mode' && !in_array($v, ['auto', 'reviewed'], true)) { http_response_code(422); echo json_encode(['error' => 'Mode must be auto or reviewed']); exit; }
if (in_array($k, ['staff_email', 'company_email'], true) && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) { http_response_code(422); echo json_encode(['error' => 'Not a valid email address']); exit; }
if ($k === 'invoice.label_color' && $v !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) { http_response_code(422); echo json_encode(['error' => 'Colour is like #1e3a8a']); exit; }
if ($k === 'erpx.tax_rate' && !preg_match('/^\d{1,3}(\.\d{1,2})?$/', $v)) { http_response_code(422); echo json_encode(['error' => 'Tax rate is a percentage like 15 or 12.5']); exit; }
if ($k === 'redis.enabled' && !in_array($v, ['', '0', '1'], true)) { http_response_code(422); echo json_encode(['error' => 'Redis is 1 (on) or 0 (off)']); exit; }
if ($k === 'redis.host' && $v !== '' && !preg_match('#^[A-Za-z0-9._:/-]{1,200}$#', $v)) { http_response_code(422); echo json_encode(['error' => 'The Redis address is a name or number like 127.0.0.1']); exit; }
if ($k === 'redis.port' && $v !== '' && !(ctype_digit($v) && (int)$v >= 1 && (int)$v <= 65535)) { http_response_code(422); echo json_encode(['error' => 'Port is a number from 1 to 65535']); exit; }
if ($k === 'redis.db' && $v !== '' && !(ctype_digit($v) && (int)$v <= 63)) { http_response_code(422); echo json_encode(['error' => 'Database is a number from 0 to 63']); exit; }
if ($k === 'photos.per_page' && !in_array($v, ['4', '6', '8', '10'], true)) { http_response_code(422); echo json_encode(['error' => 'Choose 4, 6, 8 or 10 photos to a page']); exit; }
if ($k === 'jobcert.next' && !preg_match('/^[1-9]\d{0,5}$/', $v)) { http_response_code(422); echo json_encode(['error' => 'The next certificate number is a whole number such as 71']); exit; }
if ($k === 'jobcert.prefix' && !preg_match('/^[A-Za-z0-9:\/\- ]{0,10}$/', $v)) { http_response_code(422); echo json_encode(['error' => 'The prefix is up to 10 letters, digits or : / -']); exit; }
if ($k === 'invoice.auto_email' && !in_array($v, ['0', '1', 'generated', 'posted'], true)) { http_response_code(422); echo json_encode(['error' => 'Choose when to email']); exit; }
ApSettings::set($k, $v);
echo json_encode(['ok' => true]);
