<?php
declare(strict_types=1);
/** Admin API: POST action=test walks through the saved Redis settings step by step and says in plain words what works and what does not. GET returns only whether Redis is on and whether PHP has the extension. The password is never returned. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApRedis'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.settings');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') !== 'test') { http_response_code(400); echo json_encode(['error' => 'Unknown action']); exit; }
    echo json_encode(ApRedis::check());
    exit;
}
echo json_encode(['enabled' => ApRedis::enabled(), 'extension' => ApRedis::extensionLoaded()]);
