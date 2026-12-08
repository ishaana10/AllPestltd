<?php
declare(strict_types=1);
/**
 * Certificate of treatment for a fogging job (the job's technician or an administrator).
 * GET ?job_id=          -> {cert, has_tech_signature, officers, is_admin}      (creates the draft, numbered, the first time)
 * GET ?job_id=&pdf=1[&download=1] -> the certificate PDF, built in memory from the saved data and the branding in Settings
 * POST action = save (job_id + details) | sign (job_id, officer_name, officer_designation, signature = PNG data URL, tech_signature = PNG data URL, only when the technician has none stored: it is kept on their profile) | reopen (job_id, administrator only)
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApAudit', 'ApTechnicians', 'ApJobs', 'ApJobCert'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApUploads::configure($db, null);
$user = (string)($_SESSION['nu_user_id'] ?? '');
$isAdmin = ApAccess::can($user, 'admin.jobs');
if (!$isAdmin) { ApAccess::guard('job.manage'); }
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $jobId = (string)($_GET['job_id'] ?? '');
        if (!empty($_GET['pdf'])) {
            $pdf = ApJobCert::pdf($jobId, $user);
            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $pdf['name'] . '"');
            header('Content-Length: ' . strlen($pdf['data']));
            header('Cache-Control: private, no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            echo $pdf['data'];
            exit;
        }
        header('Content-Type: application/json');
        echo json_encode(ap_cert_payload($db, $jobId, $user, $isAdmin));
        exit;
    }
    header('Content-Type: application/json');
    $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
    $jobId = (string)($in['job_id'] ?? '');
    switch ((string)($in['action'] ?? '')) {
        case 'save': ApJobCert::save($jobId, $in, $user); break;
        case 'sign': ApJobCert::sign($jobId, (string)($in['officer_name'] ?? ''), (string)($in['officer_designation'] ?? ''), (string)($in['signature'] ?? ''), $user, isset($in['tech_signature']) ? (string)$in['tech_signature'] : null); break;
        case 'reopen': ApJobCert::reopen($jobId, $user); break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']); exit;
    }
    echo json_encode(ap_cert_payload($db, $jobId, $user, $isAdmin));
} catch (InvalidArgumentException $e) {
    header('Content-Type: application/json');
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    header('Content-Type: application/json');
    error_log('[allpest job_cert] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not save the certificate.']);
}

/** @return array<string,mixed> */
function ap_cert_payload($db, string $jobId, string $user, bool $isAdmin): array
{
    $cert = ApJobCert::ensure($jobId, $user);
    $job = $db->fetchOne('SELECT technician_id FROM ap_jobs WHERE id = ?', [$jobId]);
    $tech = $job && $job['technician_id'] ? $db->fetchOne('SELECT full_name, signature_file_id FROM ap_technicians WHERE id = ?', [$job['technician_id']]) : null;
    return ['cert' => $cert, 'has_tech_signature' => !empty($tech['signature_file_id']), 'technician' => (string)($tech['full_name'] ?? ''), 'officers' => ApTechnicians::officers(), 'is_admin' => $isAdmin];
}
