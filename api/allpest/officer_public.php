<?php
declare(strict_types=1);
/**
 * Public (no sign-in) endpoint behind the officer's private link (public_allpest_officer.php). The long random token t is the authority.
 * GET t -> the ROF reference and its certificates ; GET t&pdf=<certificate id> -> the PDF to stamp ;
 * POST action=sign_rof (t, name, designation, png) | upload (t, certificate_id, name, designation, file = the stamped PDF).
 * The officer's stamp is applied in Acrobat on their own device and is never stored in this application.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/core/Database.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTreatments', 'ApCertificates', 'ApSigning', 'ApOfficerLinks'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }
if (is_file(dirname(__DIR__, 2) . '/core/EmailService.php')) { require_once dirname(__DIR__, 2) . '/core/EmailService.php'; }

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$fail = function (int $code, string $msg): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error' => $msg]); exit; };

try {
    $db = NuDatabase::getInstance();
    ApSchema::ensure($db);
    ApDb::set($db);
    ApUploads::configure($db, null);
    if ($method === 'GET' && !empty($_GET['pdf'])) {
        $r = ApOfficerLinks::certificatePdf($token, (string)$_GET['pdf'], $ip);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="Certificate-' . preg_replace('/[^A-Za-z0-9_-]/', '', $r['number']) . '.pdf"');
        echo $r['data'];
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($method === 'GET') { echo json_encode(ApOfficerLinks::page($token, $ip)); exit; }
    if ($method !== 'POST') { $fail(405, 'Not allowed'); }
    switch ((string)($_POST['action'] ?? '')) {
        case 'sign_rof':
            echo json_encode(['recorded' => ApOfficerLinks::signRof($token, (string)($_POST['name'] ?? ''), (string)($_POST['designation'] ?? ''), (string)($_POST['png'] ?? ''), $ip)]);
            break;
        case 'upload':
            if (empty($_FILES['file'])) { $fail(422, 'Choose the stamped PDF first.'); }
            ApOfficerLinks::upload($token, (string)($_POST['certificate_id'] ?? ''), $_FILES['file'], (string)($_POST['name'] ?? ''), (string)($_POST['designation'] ?? ''), $ip);
            echo json_encode(['ok' => true]);
            break;
        default: $fail(400, 'Unknown action');
    }
} catch (ApOfficerLinkInvalid $e) {
    $fail(403, $e->getMessage());
} catch (ApSigningRefused | InvalidArgumentException | ApUploadRejected $e) {
    $fail(422, $e->getMessage());
} catch (Throwable $e) {
    error_log('[allpest officer_public] ' . $e->getMessage());
    $fail(500, 'Sorry, something went wrong. Please try again.');
}
