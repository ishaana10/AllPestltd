<?php
declare(strict_types=1);
/** Admin API: go-live checklist. GET returns {items, done, total}. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApReadiness'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.settings');
echo json_encode(ApReadiness::run(new DateTimeImmutable('now', new DateTimeZone('UTC'))));
