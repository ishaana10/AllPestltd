<?php
declare(strict_types=1);
/**
 * E-signature endpoint. POST action = fumigator_sign (password, mfa_code) | officer_sign (name, designation, png) | correct (changes JSON, reason) ; GET ?treatment_id= signature state.
 * The signing user is always the signed-in session user, never a value from the request.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTreatments', 'ApSigning', 'ApCertificates', 'ApCertificateRenderer', 'ApOfficerLinks'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('treatment.sign');
$userId = (string)($_SESSION['nu_user_id'] ?? '');
if ($userId === '' || $userId === 'guest_tester') { http_response_code(403); echo json_encode(['error' => 'Access denied']); exit; }

$verify = function (string $uid, string $password, ?string $mfa) use ($db, $auth, $userId): bool {
    if ($uid !== $userId) { return false; }
    $u = $db->fetchOne('SELECT * FROM nu_users WHERE usr_id = :i', [':i' => $uid]);
    if (!$u || !password_verify($password, (string)$u['usr_password'])) { return false; }
    // a fresh install has no usr_2fa_enabled column until MFA is first set up, so a missing column means MFA is off
    if (!empty($u['usr_2fa_enabled']) && !empty($u['usr_2fa_secret'])) {
        $secret = (string)$u['usr_2fa_secret'];
        if (class_exists('NuEncryption') && NuEncryption::isEncrypted($secret)) { $secret = NuEncryption::decryptField('nu_users', 'usr_2fa_secret', $secret); }
        return $mfa !== null && $mfa !== '' && $auth->verifyTOTP($secret, $mfa);
    }
    return true;
};
$signing = new ApSigning($verify);
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$tid = (string)($_POST['treatment_id'] ?? $_GET['treatment_id'] ?? '');
ApAccess::guard(($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? 'treatment.view' : 'treatment.sign', $tid);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['certpdf'])) {   // view or download a certificate of this ROF: the officer-stamped copy once it exists
        $c = $db->fetchOne('SELECT * FROM ap_certificates WHERE number = ? AND treatment_id = ?', [(string)$_GET['certpdf'], $tid]);
        if (!$c) { http_response_code(404); echo json_encode(['error' => 'Certificate not found']); exit; }
        $pdf = '';
        if (!empty($c['officer_file_id'])) { $fp = ApUploads::path((string)$c['officer_file_id']); if ($fp && is_file($fp)) { $pdf = (string)file_get_contents($fp); } }
        if ($pdf === '') { $pdf = ApCertificateRenderer::render(ApCertificates::data((string)$c['container_id'])); }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="Certificate-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$c['number']) . '.pdf"');
        echo $pdf; exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($_GET['certs'])) {
        echo json_encode(['locked' => $signing->isLocked($tid), 'fully_signed' => $signing->isFullySigned($tid), 'signatures' => array_map(fn ($s) => ['role' => $s['role'], 'name' => $s['signer_name'], 'signed_at' => $s['signed_at']], array_values($signing->signatures($tid)))]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {   // this ROF's certificates, for the record page
        $rows = $db->fetchAll('SELECT ce.number, ce.officer_file_id, ce.officer_name, ce.revoked_at, ce.emailed_at, c.container_no FROM ap_certificates ce JOIN ap_treatment_containers tc ON tc.id = ce.container_id JOIN ap_consignments c ON c.id = tc.consignment_id WHERE ce.treatment_id = ? ORDER BY ce.number', [$tid]);
        echo json_encode(array_map(fn ($r) => ['number' => $r['number'], 'container_no' => $r['container_no'], 'status' => !empty($r['revoked_at']) ? 'withdrawn' : (!empty($r['officer_file_id']) ? 'stamped' : 'awaiting officer'), 'officer' => (string)($r['officer_name'] ?? ''), 'emailed' => !empty($r['emailed_at'])], $rows));
        exit;
    }
    switch ((string)($_POST['action'] ?? '')) {
        case 'issue_certs':   // the fumigator issues a certificate for every passing container once they have signed the ROF
            echo json_encode(ApCertificates::issueEligible($tid, $now));
            break;
        case 'officer_link':   // a private, expiring link for the supervising officer; emailed when an address is given
            $email = trim((string)($_POST['email'] ?? ''));
            $l = ApOfficerLinks::create($tid, $userId, $email, ApOfficerLinks::DEFAULT_HOURS, $now);
            $url = ApCertificates::publicBase() . '/public_allpest_officer.php?t=' . $l['token'];
            $emailed = false;
            if ($email !== '') {
                try {
                    ApCertificates::notify($email, 'Fumigation certificates to sign', '<p>Please sign the record of fumigation and stamp the certificates here:</p><p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($url, ENT_QUOTES) . '</a></p><p>The link is private to you and expires on ' . htmlspecialchars($l['expires_at'], ENT_QUOTES) . ' (UTC).</p>');
                    $emailed = true;
                } catch (Throwable $e) { error_log('[allpest officer link email] ' . $e->getMessage()); }
            }
            echo json_encode(['url' => $url, 'expires_at' => $l['expires_at'], 'emailed' => $emailed]);
            break;
        case 'fumigator_sign':
            echo json_encode(['recorded' => $signing->fumigatorSign($tid, $userId, (string)($_POST['password'] ?? ''), ($_POST['mfa_code'] ?? '') !== '' ? (string)$_POST['mfa_code'] : null, $now)]);
            break;
        case 'officer_sign':
            echo json_encode(['recorded' => $signing->officerSign($tid, (string)($_POST['name'] ?? ''), (string)($_POST['designation'] ?? ''), (string)($_POST['png'] ?? ''), $userId, $now)]);
            break;
        case 'correct':
            ApAccess::guard('admin.correct');   // a technician must not rewrite their own signed record
            $changes = json_decode((string)($_POST['changes'] ?? ''), true);
            echo json_encode(['version' => $signing->correct($tid, is_array($changes) ? $changes : [], (string)($_POST['reason'] ?? ''), $userId)]);
            break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (ApSigningRefused $e) {
    http_response_code(403); echo json_encode(['error' => $e->getMessage()]);
} catch (InvalidArgumentException | ApTreatmentError $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
