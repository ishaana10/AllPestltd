<?php
declare(strict_types=1);
/** Admin API: the Reports hub. GET tabs=1 -> the tabs and their filters ; GET report=<code>&from&to&<filters> -> rows ; &pdf=1 / &xlsx=1 -> the full report as a file. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApDashboard', 'ApReportHub'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.pages');
if (!empty($_GET['tabs'])) { header('Content-Type: application/json'); echo json_encode(ApReportHub::tabs()); exit; }
try {
    $params = array_map('strval', array_filter($_GET, 'is_scalar'));
    $export = !empty($_GET['pdf']) || !empty($_GET['xlsx']);
    $r = ApReportHub::run((string)($_GET['report'] ?? ''), $params, $export ? 0 : ApReportHub::SCREEN_ROWS);
} catch (InvalidArgumentException $e) {
    http_response_code(422); header('Content-Type: application/json'); echo json_encode(['error' => $e->getMessage()]); exit;
}
$name = preg_replace('/[^A-Za-z0-9]+/', '-', $r['tab']) . '-' . date('Y-m-d');
if (!empty($_GET['pdf'])) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $name . '.pdf"');
    echo ApReportHub::pdf($r);
    exit;
}
if (!empty($_GET['xlsx'])) {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
    echo ApReportHub::xlsx($r);
    exit;
}
header('Content-Type: application/json');
echo json_encode($r);
