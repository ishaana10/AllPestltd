<?php
declare(strict_types=1);
/** Admin API: the records behind a dashboard number. GET ?view=failed|passed|open|cert_email|all &q= &from= &to= . Returns {counts, rows}. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApRecords'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.records');
$date = static fn (string $k): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET[$k] ?? '')) ? (string)$_GET[$k] : null;
try {
    $rows = ApRecords::list((string)($_GET['view'] ?? 'failed'), (string)($_GET['q'] ?? ''), $date('from'), $date('to'));
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}
// tab counts follow the same search and dates as the list; open ROFs and pending certificate emails are not date-bound
$counts = [];
foreach (ApRecords::VIEWS as $v) {
    $dated = !in_array($v, ['open', 'cert_email'], true);
    $counts[$v] = count(ApRecords::list($v, (string)($_GET['q'] ?? ''), $dated ? $date('from') : null, $dated ? $date('to') : null, 2000));
}
echo json_encode(['counts' => $counts, 'rows' => $rows]);
