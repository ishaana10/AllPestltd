<?php
declare(strict_types=1);
/** Admin API: operations report. GET from, to (YYYY-MM-DD) -> JSON ; &pdf=1 -> PDF ; &xlsx=1 -> Excel. Nothing is stored; each file is built on request. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApDownload', 'ApOperationsReport', 'ApCache'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.pages');
$from = (string)($_GET['from'] ?? date('Y-m-01'));
$to = (string)($_GET['to'] ?? date('Y-m-d'));
if (!ApOperationsReport::validRange($from, $to)) { http_response_code(422); header('Content-Type: application/json'); echo json_encode(['error' => 'Choose a valid date range.']); exit; }
$download = !empty($_GET['pdf']) || !empty($_GET['xlsx']);   // downloads are always built fresh; only the on-screen view is kept for a moment
$d = $download ? ApOperationsReport::data($from, $to) : ApCache::view('ops', ['from' => $from, 'to' => $to], static fn () => ApOperationsReport::data($from, $to), !empty($_GET['fresh']));
$name = 'Operations-report-' . $from . '-to-' . $to;
if (!empty($_GET['pdf'])) { ApDownload::sendBuilt(static fn () => ApOperationsReport::pdf($d), 'application/pdf', $name . '.pdf'); }
if (!empty($_GET['xlsx'])) { ApDownload::sendBuilt(static fn () => ApOperationsReport::xlsx($d), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '.xlsx'); }
header('Content-Type: application/json');
echo json_encode($d);
