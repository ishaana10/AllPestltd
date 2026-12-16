<?php
declare(strict_types=1);
/** Admin API: gas usage report. GET from, to (YYYY-MM-DD) -> JSON rows ; &xlsx=1 -> Excel download in the environment's layout. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApGasReport', 'ApCache'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.pages');
$ok = fn (string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01'));
$to = (string)($_GET['to'] ?? date('Y-m-d'));
if (!$ok($from) || !$ok($to) || $from > $to) { http_response_code(422); header('Content-Type: application/json'); echo json_encode(['error' => 'Choose a valid date range.']); exit; }
if (!empty($_GET['xlsx'])) {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Gas-usage-' . $from . '-to-' . $to . '.xlsx"');
    echo ApGasReport::xlsx($from, $to);
    exit;
}
header('Content-Type: application/json');
echo json_encode(ApCache::view('gas', ['from' => $from, 'to' => $to], static fn () => ApGasReport::rows($from, $to), !empty($_GET['fresh'])));
