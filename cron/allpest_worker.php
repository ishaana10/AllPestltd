<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI execution only\n"); }
/** Retries ERPX invoices that could not be sent. Run every few minutes: php cron/allpest_worker.php */
require_once dirname(__DIR__) . '/core/Database.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApErpxClient', 'ApInvoices', 'ApStock', 'ApEquipment', 'ApTechnicians', 'ApReminders'] as $c) { require_once dirname(__DIR__) . "/core/allpest/$c.php"; }
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest requests: ' . ApRequests::importContainerLists() . " public request(s) had their containers imported\n";
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest worker: ' . ApInvoices::retryPending() . " invoice(s) sent\n";
$synced = ApErpxCatalog::syncIfStale(3600);   // keeps the saved copy of the ERPX products and customers fresh; never throws
if ($synced !== null) { echo '[' . gmdate('Y-m-d H:i:s') . '] allpest erpx copy: ' . ($synced['error'] ? 'not refreshed (' . $synced['error'] . ')' : $synced['products'] . ' product(s), ' . $synced['customers'] . " customer(s)\n"); }
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest invoices: ' . ApInvoices::syncFromErpx() . " invoice(s) now posted in ERPX\n";
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest reminders: ' . (ApReminders::sendDaily(new DateTimeImmutable('now', new DateTimeZone('UTC'))) ? 'emailed' : 'none sent') . "\n";
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest stock alerts: ' . ApStock::checkAlerts() . " lot(s) newly warned about\n";
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest equipment alerts: ' . ApEquipment::checkAlerts() . " item(s) newly warned about\n";
echo '[' . gmdate('Y-m-d H:i:s') . '] allpest technician alerts: ' . ApTechnicians::checkAlerts() . " item(s) newly warned about\n";
ApSettings::set('worker.last_run', gmdate('Y-m-d H:i:s'));
