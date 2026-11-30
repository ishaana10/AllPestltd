<?php
declare(strict_types=1);
/** Admin API for the dropdown lists. GET returns all three lists with inactive entries; POST {kind: country|movement|purpose, code, label, active} adds or changes one entry. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApCountryList', 'ApLookups'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.settings');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['country' => array_map(fn ($r) => ['code' => $r['iso2'], 'label' => $r['name'], 'active' => (int)$r['active']], ApLookups::countries(false)),
            'movement' => ApLookups::options('movement', false), 'purpose' => ApLookups::options('purpose', false)]);
        exit;
    }
    ApLookups::save((string)($_POST['kind'] ?? ''), (string)($_POST['code'] ?? ''), (string)($_POST['label'] ?? ''), (string)($_POST['active'] ?? '1') === '1', (string)($_SESSION['nu_user_id'] ?? ''));
    echo json_encode(['ok' => true]);
} catch (InvalidArgumentException $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
