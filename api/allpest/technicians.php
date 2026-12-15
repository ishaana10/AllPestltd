<?php
declare(strict_types=1);
/** Admin API: technicians and officers. GET ?view=1 (profiles with status) | ?documents=1&technician_id= | ?list=technicians|officers|expiring ; POST action=save|add_document|create_technician|add_officer|attach_file|set_signature (file = photo/scan, or png = drawn data URL)|clear_signature. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApUploads', 'ApSignatureImage', 'ApSigning', 'ApTechnicians'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.technicians');
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['view'])) { echo json_encode(ApTechnicians::view($now)); exit; }
    if (isset($_GET['users'])) { echo json_encode($db->fetchAll('SELECT usr_id AS id, usr_username AS name FROM nu_users ORDER BY usr_username')); exit; }
    if (isset($_GET['documents'])) { echo json_encode(ApTechnicians::documents((string)($_GET['technician_id'] ?? ''), $now)); exit; }
    switch ((string)($_GET['list'] ?? 'technicians')) {
        case 'officers': echo json_encode(ApTechnicians::officers()); break;
        case 'expiring': echo json_encode(ApTechnicians::expiringWithin(min(365, max(1, (int)($_GET['days'] ?? 30))), $now)); break;
        default: echo json_encode($db->fetchAll('SELECT id, full_name, registration_no, registration_expiry, status FROM ap_technicians ORDER BY full_name'));
    }
    exit;
}
$in = $_POST;
try {
switch ((string)($in['action'] ?? '')) {
    case 'save':
        echo json_encode(['id' => ApTechnicians::save($in, ($in['technician_id'] ?? '') !== '' ? (string)$in['technician_id'] : null)]);
        break;
    case 'add_document':
        echo json_encode(['id' => ApTechnicians::addDocument((string)($in['technician_id'] ?? ''), (string)($in['file_id'] ?? ''), (string)($in['kind'] ?? 'other'), (string)($in['label'] ?? ''), (string)($in['doc_no'] ?? ''), (string)($in['expires_on'] ?? ''), (string)($_SESSION['nu_user_id'] ?? ''))]);
        break;
    case 'create_technician':
        if (trim((string)($in['full_name'] ?? '')) === '') { http_response_code(422); echo json_encode(['error' => 'Name required']); break; }
        echo json_encode(['id' => ApTechnicians::create($in)]);
        break;
    case 'add_officer':
        if (trim((string)($in['full_name'] ?? '')) === '') { http_response_code(422); echo json_encode(['error' => 'Name required']); break; }
        echo json_encode(['id' => ApTechnicians::addOfficer((string)$in['full_name'], (string)($in['designation'] ?? ''))]);
        break;
    case 'attach_file':
        ApTechnicians::attachFile((string)($in['technician_id'] ?? ''), (string)($in['file_id'] ?? ''), (string)($in['label'] ?? ''));
        echo json_encode(['ok' => true]);
        break;
    case 'set_signature':
        $tid = (string)($in['technician_id'] ?? '');
        if (isset($_FILES['file']) && is_uploaded_file((string)($_FILES['file']['tmp_name'] ?? ''))) {
            if ((int)$_FILES['file']['error'] !== UPLOAD_ERR_OK) { throw new InvalidArgumentException('The upload failed. Try a smaller picture.'); }
            $png = ApSignatureImage::fromPhoto((string)file_get_contents($_FILES['file']['tmp_name']));
        } elseif (($in['png'] ?? '') !== '') {
            try { $png = ApSigning::checkedPng((string)$in['png']); } catch (ApSigningRefused $e) { throw new InvalidArgumentException($e->getMessage()); }
        } else {
            throw new InvalidArgumentException('Choose a picture or draw the signature first.');
        }
        ApUploads::configure($db, null);
        $fid = ApTechnicians::setSignature($tid, $png, (string)($_SESSION['nu_user_id'] ?? 'unknown'), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255));
        echo json_encode(['file_id' => $fid]);
        break;
    case 'clear_signature':
        ApTechnicians::clearSignature((string)($in['technician_id'] ?? ''));
        echo json_encode(['ok' => true]);
        break;
    default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
}
} catch (InvalidArgumentException $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
