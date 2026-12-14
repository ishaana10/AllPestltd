<?php
declare(strict_types=1);
/** Admin API: supervising officers. GET lists with counts; POST saves (admin only). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApOfficers'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.officers');

if ($_SERVER['REQUEST_METHOD'] === 'GET') { echo json_encode(ApOfficers::view()); exit; }
try {
    echo json_encode(['id' => ApOfficers::save($_POST)]);
} catch (InvalidArgumentException $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
