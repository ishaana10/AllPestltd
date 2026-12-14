<?php
declare(strict_types=1);
/** Admin API: equipment inventory. GET ?list=all|selectable|?view=1 (items with status) |?records=1&equipment_id= ; POST action=create|update|calibration|log (kind audit|discard|replace|repair). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApEquipment'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$isAdmin = ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.equipment');
if (!$isAdmin) { ApAccess::guard('treatment.record'); }

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if (isset($_GET['view']) && $isAdmin) { echo json_encode(ApEquipment::view($now)); exit; }
    if (isset($_GET['documents']) && $isAdmin) { echo json_encode(ApEquipment::documents((string)($_GET['equipment_id'] ?? ''))); exit; }
    if (isset($_GET['records']) && $isAdmin) { echo json_encode(ApEquipment::records((string)($_GET['equipment_id'] ?? ''))); exit; }
    echo json_encode(($_GET['list'] ?? 'selectable') === 'all' && $isAdmin ? $db->fetchAll('SELECT * FROM ap_equipment ORDER BY kind, name') : ApEquipment::selectable($now));
    exit;
}
if (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'Access denied']); exit; }
$in = $_POST;
try {
    switch ((string)($in['action'] ?? '')) {
        case 'create':
            echo json_encode(['id' => ApEquipment::save($in, null)]);
            break;
        case 'update':
            echo json_encode(['id' => ApEquipment::save($in, (string)($in['equipment_id'] ?? ''))]);
            break;
        case 'calibration':
            echo json_encode(['id' => ApEquipment::recordCalibration((string)($in['equipment_id'] ?? ''), $in, (string)($_SESSION['nu_user_id'] ?? ''))]);
            break;
        case 'attach':
            ApEquipment::attachFile((string)($in['equipment_id'] ?? ''), (string)($in['file_id'] ?? ''), (string)($in['label'] ?? ''), (string)($_SESSION['nu_user_id'] ?? ''));
            echo json_encode(['ok' => true]);
            break;
        case 'log':
            ApEquipment::logEvent((string)($in['equipment_id'] ?? ''), (string)($in['kind'] ?? ''), (string)($in['note'] ?? ''), (string)($_SESSION['nu_user_id'] ?? ''), ($in['next_audit_due'] ?? '') ?: null);
            echo json_encode(['ok' => true]);
            break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
