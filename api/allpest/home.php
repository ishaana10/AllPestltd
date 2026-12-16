<?php
declare(strict_types=1);
/** Admin API: the data behind the All Pest home dashboard. GET -> JSON. Read-only; nothing is stored. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApHome', 'ApCache'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.pages');
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(ApCache::view('home', [], static fn () => ApHome::data()));
