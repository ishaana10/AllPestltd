<?php
declare(strict_types=1);
/** Public, read-only: the dropdown lists for the request form (country names, import/export, commercial/personal). Reference data only; no customer data, no writes, no sign-in. */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/core/Database.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApCountryList', 'ApLookups'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); echo json_encode(['success' => false, 'message' => 'GET only']); exit; }
try {
    $db = NuDatabase::getInstance();
    ApSchema::ensure($db);
    ApDb::set($db);
    echo json_encode(['countries' => array_column(ApLookups::countries(), 'name'), 'movement' => ApLookups::options('movement'), 'purpose' => ApLookups::options('purpose')]);
} catch (Throwable $e) {
    error_log('[allpest lookups_public] ' . $e->getMessage());
    http_response_code(500); echo json_encode(['success' => false, 'message' => 'Lists are not available right now.']);
}
