<?php
declare(strict_types=1);
/**
 * Public (no sign-in) endpoint behind public_allpest_service.php: a customer asks for spraying, misting or fogging. POST multipart only; INSERT-only; never returns stored data.
 * Fields: service, customer_*, site_address, site_town, requested_date, qty (optional estimate), unit, vessel, container_nos (optional, one per line), target_pests, notes, client_token, website (honeypot), erpx (portal link), photos[] (pictures or PDFs, up to 10).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/core/Database.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApAudit', 'ApPortalLink', 'ApErpxClient', 'ApErpxCatalog', 'ApRequests', 'ApInvoices', 'ApJobs'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }
if (is_file(dirname(__DIR__, 2) . '/core/EmailService.php')) { require_once dirname(__DIR__, 2) . '/core/EmailService.php'; }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => 'POST only']); exit; }

try {
    $db = NuDatabase::getInstance();
    ApSchema::ensure($db);
    ApDb::set($db);
    ApUploads::configure($db, null);
    $photos = [];
    foreach ((array)($_FILES['photos']['tmp_name'] ?? []) as $k => $tmp) {
        if (is_uploaded_file((string)$tmp)) { $photos[] = ['name' => (string)($_FILES['photos']['name'][$k] ?? 'photo'), 'tmp_name' => (string)$tmp, 'error' => (int)($_FILES['photos']['error'][$k] ?? 0)]; }
    }
    $r = ApJobs::submitPublic($_POST, $photos, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    echo json_encode(['success' => true, 'reference' => $r['reference']]);   // reference only: the visitor never reads stored data
} catch (ApIntakeRejected $e) {
    http_response_code(422); echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[allpest service_public] ' . $e->getMessage());
    http_response_code(500); echo json_encode(['success' => false, 'message' => 'Sorry, something went wrong. Please try again or call us.']);
}
