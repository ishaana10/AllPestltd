<?php
declare(strict_types=1);
/** Admin API: the Reports hub. GET tabs=1 -> the tabs and their filters ; GET report=<code>&from&to&<filters> -> rows ; &pdf=1 / &xlsx=1 -> the full report as a file. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApDashboard', 'ApDownload', 'ApReportHub', 'ApCache'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.pages');
if (!empty($_GET['tabs'])) { header('Content-Type: application/json'); echo json_encode(ApReportHub::tabs()); exit; }
try {
    $params = array_map('strval', array_filter($_GET, 'is_scalar'));
    $export = !empty($_GET['pdf']) || !empty($_GET['xlsx']);
    $code = (string)($_GET['report'] ?? '');
    $r = $export ? ApReportHub::run($code, $params, 0) : ApCache::view('hub', array_diff_key($params, ['fresh' => 1]), static fn () => ApReportHub::run($code, $params, ApReportHub::SCREEN_ROWS), !empty($params['fresh']));
} catch (InvalidArgumentException $e) {
    http_response_code(422); header('Content-Type: application/json'); echo json_encode(['error' => $e->getMessage()]); exit;
}
$name = preg_replace('/[^A-Za-z0-9]+/', '-', $r['tab']) . '-' . date('Y-m-d');
if (!empty($_GET['pdf'])) { ApDownload::sendBuilt(static fn () => ApReportHub::pdf($r), 'application/pdf', $name . '.pdf'); }
if (!empty($_GET['xlsx'])) { ApDownload::sendBuilt(static fn () => ApReportHub::xlsx($r), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '.xlsx'); }
header('Content-Type: application/json');
echo json_encode($r);
