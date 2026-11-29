<?php
declare(strict_types=1);
/** Ready reckoner (Table 6). GET ?dose=48 -> {table, html} with that dose's column highlighted. Read-only; for staff who record treatments and admins. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApStandards', 'ApReckoner'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$uid = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($uid, 'admin.pages') && !ApAccess::can($uid, 'treatment.record')) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}
$dose = isset($_GET['dose']) && is_numeric($_GET['dose']) ? (float)$_GET['dose'] : null;
echo json_encode(['table' => ApReckoner::table(), 'html' => ApReckoner::html($dose)]);
