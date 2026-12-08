<?php
declare(strict_types=1);
/**
 * Public (no sign-in) certificate check behind the QR code. GET c = certificate number, h = the 12-character code printed in the QR, t=job for a spraying / misting / fogging certificate.
 * Returns only what the public page may show (no customer details), and the same "not found" for a wrong number or code.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/core/Database.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTreatments', 'ApCertificates', 'ApAudit', 'ApJobCert'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); echo json_encode(['status' => 'error']); exit; }
$number = (string)($_GET['c'] ?? '');
$h = (string)($_GET['h'] ?? '');
$isJob = (string)($_GET['t'] ?? '') === 'job';   // spraying, misting and fogging certificates
if (!preg_match($isJob ? '/^[A-Za-z0-9:\/\- ]{1,20}$/' : '/^AP-\d{4}-\d{5}$/', $number) || !preg_match('/^[a-f0-9]{12}$/', $h)) { echo json_encode(['found' => false, 'status' => 'not_found']); exit; }
try {
    $db = NuDatabase::getInstance();
    ApSchema::ensure($db);
    ApDb::set($db);
    echo json_encode($isJob ? ApJobCert::publicStatus($number, $h) : ApCertificates::publicStatus($number, $h));
} catch (Throwable $e) {
    error_log('[allpest verify_public] ' . $e->getMessage());
    http_response_code(500); echo json_encode(['status' => 'error']);
}
