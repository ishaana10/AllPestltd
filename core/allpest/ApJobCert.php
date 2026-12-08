<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApUploads.php';
require_once __DIR__ . '/ApBranding.php';
require_once __DIR__ . '/ApAccess.php';
require_once __DIR__ . '/ApSigning.php';
require_once __DIR__ . '/ApAudit.php';
require_once __DIR__ . '/ApJobs.php';

/**
 * Certificate of treatment for a fogging job. One per job, prefilled from the job. The technician's signature is the one stored on their
 * profile (inserted automatically when the certificate is issued); the supervising officer draws theirs on a pad. Issuing locks the
 * details; only an administrator can reopen it. The PDF is built on demand from the saved data and the branding in Settings.
 */
final class ApJobCert
{
    private const TEXT = ['agent' => 200, 'origin' => 100, 'destination' => 100, 'vessel' => 200, 'container_nos' => 2000, 'description' => 300, 'areas' => 1500, 'place' => 300, 'duration' => 60, 'method' => 60, 'chemical' => 150, 'dose' => 80, 'technician_names' => 300, 'officer_name' => 150, 'officer_designation' => 150];

    /** The certificate for a spraying, misting or fogging job, created (prefilled, numbered) the first time. @return array<string,mixed> */
    public static function ensure(string $jobId, string $userId): array
    {
        $job = ApJobs::mine($jobId, $userId);
        $db = ApDb::get();
        $row = $db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$jobId]);
        if ($row) {
            // A draft made before the numbering format changed takes the next number in the current format; an issued certificate keeps its number.
            if ($row['status'] === 'draft' && !str_starts_with((string)$row['cert_no'], self::prefix())) {
                $db->beginTransaction();
                try { $db->update('ap_job_certs', ['cert_no' => self::allocate(), 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$row['id']]); $db->commit(); } catch (Throwable $e) { $db->rollback(); throw $e; }
                $row = $db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$jobId]);
            }
            return $row;
        }
        $req = $db->fetchOne('SELECT customer_name, site_address FROM ap_requests WHERE id = ?', [$job['request_id']]);
        $tech = $job['technician_id'] ? $db->fetchOne('SELECT full_name FROM ap_technicians WHERE id = ?', [$job['technician_id']]) : null;
        $now = gmdate('Y-m-d H:i:s');
        $db->beginTransaction();
        try {
            $no = self::allocate();
            $db->insert('ap_job_certs', ['id' => ApId::uuid(), 'job_id' => $jobId, 'cert_no' => $no, 'status' => 'draft', 'agent' => (string)($req['customer_name'] ?? ''), 'place' => (string)($req['site_address'] ?? ''),
                'vessel' => $job['vessel'] ?: null, 'container_nos' => $job['container_nos'] ?: null, 'method' => ucfirst((string)$job['service']), 'chemical' => $job['chemical'] ?: null, 'dose' => $job['dilution'] ?: null, 'technician_names' => (string)($tech['full_name'] ?? ''), 'created_at' => $now, 'updated_at' => $now]);
            $db->commit();
        } catch (Throwable $e) { $db->rollback(); throw $e; }
        return $db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$jobId]);
    }

    /** A correction to the job carries over to its certificate while that is still a draft; an issued certificate is never touched. */
    public static function followJob(string $jobId): void
    {
        $db = ApDb::get();
        $job = $db->fetchOne('SELECT vessel, container_nos FROM ap_jobs WHERE id = ?', [$jobId]);
        if (!$job) { return; }
        $db->update('ap_job_certs', ['vessel' => $job['vessel'] ?: null, 'container_nos' => $job['container_nos'] ?: null, 'updated_at' => gmdate('Y-m-d H:i:s')], "job_id = ? AND status = 'draft'", [$jobId]);
    }

    private static function prefix(): string { return (string)ApSettings::get('jobcert.prefix', 'AP-FO-'); }

    /** The next certificate number (call inside a transaction). Never reuses one: continues after the highest already used, even if the setting was left behind. */
    private static function allocate(): string
    {
        $top = 0;
        foreach (ApDb::get()->fetchAll('SELECT cert_no FROM ap_job_certs') as $x) { if (preg_match('/(\d+)$/', (string)$x['cert_no'], $m)) { $top = max($top, (int)$m[1]); } }
        $n = max(1, (int)ApSettings::get('jobcert.next', '1'), $top + 1);
        ApSettings::set('jobcert.next', (string)($n + 1));
        return self::prefix() . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
    }

    /** @param array<string,mixed> $in @return array<string,mixed> */
    public static function save(string $jobId, array $in, string $userId): array
    {
        $c = self::open($jobId, $userId);
        $f = [];
        foreach (self::TEXT as $k => $max) {
            if (array_key_exists($k, $in)) { $v = mb_substr(trim(str_replace("\r", '', (string)$in[$k])), 0, $max); $f[$k] = $v === '' ? null : $v; }
        }
        foreach (['origin', 'destination'] as $k) {
            if (!empty($f[$k]) && $f[$k] !== (string)($c[$k] ?? '')) {
                require_once __DIR__ . '/ApLookups.php';
                if (!ApLookups::isCountry((string)$f[$k])) { throw new InvalidArgumentException('Choose the country from the list.'); }
            }
        }
        foreach (['treated_at', 'cleared_at'] as $k) {
            if (array_key_exists($k, $in)) { $f[$k] = self::moment((string)$in[$k]); }
        }
        $t = array_key_exists('treated_at', $f) ? $f['treated_at'] : $c['treated_at'];
        $cl = array_key_exists('cleared_at', $f) ? $f['cleared_at'] : $c['cleared_at'];
        if ($t && $cl && strcmp((string)$cl, (string)$t) <= 0) { throw new InvalidArgumentException('The clearance time must be after the treatment time.'); }
        if ($f) { ApDb::get()->update('ap_job_certs', $f + ['updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$c['id']]); }
        return ApDb::get()->fetchOne('SELECT * FROM ap_job_certs WHERE id = ?', [$c['id']]);
    }

    /** The officer's signature, drawn on the pad, issues the certificate. @return array<string,mixed> */
    public static function sign(string $jobId, string $officerName, string $designation, string $pngDataUrl, string $userId, ?string $techPngDataUrl = null): array
    {
        $c = self::open($jobId, $userId);
        $db = ApDb::get();
        $job = $db->fetchOne('SELECT technician_id FROM ap_jobs WHERE id = ?', [$jobId]);
        $tech = $job && $job['technician_id'] ? $db->fetchOne('SELECT id, user_id, signature_file_id FROM ap_technicians WHERE id = ?', [$job['technician_id']]) : null;
        $techSig = $tech ? (string)($tech['signature_file_id'] ?? '') : '';
        $techPng = null;
        if ($techSig === '') {
            // No stored signature yet: the technician draws it once, here, and it is kept on their profile for every later certificate.
            if (!$tech || $techPngDataUrl === null || trim($techPngDataUrl) === '') { throw new InvalidArgumentException('The technician has no signature saved. They can draw it here once and it is kept on their profile.'); }
            $own = (string)$tech['user_id'] !== '' && (string)$tech['user_id'] === $userId;
            if (!$own && !ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('Only the technician (or an administrator) can draw the technician\'s signature.'); }
            try { $techPng = ApSigning::checkedPng($techPngDataUrl); } catch (ApSigningRefused $e) { throw new InvalidArgumentException('Technician signature: ' . $e->getMessage()); }
        }
        $name = mb_substr(trim($officerName), 0, 150);
        $des = mb_substr(trim($designation), 0, 150);
        if ($name === '') { throw new InvalidArgumentException('Enter the officer\'s name.'); }
        if ($des === '') { throw new InvalidArgumentException('Enter the officer\'s designation.'); }
        try { $png = ApSigning::checkedPng($pngDataUrl); } catch (ApSigningRefused $e) { throw new InvalidArgumentException($e->getMessage()); }
        $dev = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255);
        if ($techPng !== null) { $techSig = ApUploads::storePng($techPng, 'signature', $userId, $dev)['file_id']; $db->update('ap_technicians', ['signature_file_id' => $techSig], 'id = ?', [$tech['id']]); }
        $file = ApUploads::storePng($png, 'signature', $userId, $dev);
        $now = gmdate('Y-m-d H:i:s');
        $db->update('ap_job_certs', ['status' => 'issued', 'tech_signature_file_id' => $techSig, 'officer_name' => $name, 'officer_designation' => $des, 'officer_signature_file_id' => $file['file_id'],
            'officer_signed_at' => $now, 'issued_at' => $now, 'content_sha256' => self::fingerprint($c, $techSig, (string)$file['file_id'], $name, $des, $now), 'updated_at' => $now], "id = ? AND status = 'draft'", [$c['id']]);
        ApAudit::request('jobcert.issued', (string)ApJobs::mine($jobId, $userId)['request_id'], ['cert' => $c['cert_no'], 'officer' => $name, 'by' => $userId]);
        return $db->fetchOne('SELECT * FROM ap_job_certs WHERE id = ?', [$c['id']]);
    }

    /** An administrator takes an issued certificate back to draft (the signatures are cleared; the number stays). */
    public static function reopen(string $jobId, string $userId): void
    {
        if (!ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('Only an administrator can reopen an issued certificate.'); }
        $c = self::ensure($jobId, $userId);
        $now = gmdate('Y-m-d H:i:s');
        ApDb::get()->update('ap_job_certs', ['status' => 'draft', 'tech_signature_file_id' => null, 'officer_signature_file_id' => null, 'officer_signed_at' => null, 'issued_at' => null, 'content_sha256' => null, 'updated_at' => $now], 'id = ?', [$c['id']]);
        ApAudit::request('jobcert.reopened', (string)ApJobs::mine($jobId, $userId)['request_id'], ['cert' => $c['cert_no'], 'by' => $userId]);
    }

    /** What the QR page may show: never the customer, site or vessel. @return array<string,mixed> */
    public static function publicStatus(string $number, string $h): array
    {
        $c = preg_match('/^[a-f0-9]{12}$/', $h) ? ApDb::get()->fetchOne("SELECT * FROM ap_job_certs WHERE cert_no = ? AND status = 'issued'", [$number]) : null;
        if (!$c || empty($c['content_sha256']) || !hash_equals(substr((string)$c['content_sha256'], 0, 12), $h)) { return ['found' => false, 'status' => 'not_found']; }
        return ['found' => true, 'status' => 'valid', 'number' => (string)$c['cert_no'], 'treatment' => (string)$c['method'], 'treated' => self::shown($c['treated_at'] ?? null), 'issued' => self::shown($c['issued_at'] ?? null),
            'officer' => (string)$c['officer_name'], 'officer_designation' => (string)$c['officer_designation'], 'provider' => (string)ApSettings::get('company_name', 'All Pest Hygiene Solutions'), 'sha256' => (string)$c['content_sha256']];
    }

    /** The address the QR code points to. @param array<string,mixed> $c */
    public static function verifyUrl(array $c): string
    {
        return self::publicBase() . '/verify_allpest_certificate.php?c=' . rawurlencode((string)$c['cert_no']) . '&h=' . substr((string)$c['content_sha256'], 0, 12) . '&t=job';
    }

    private static function publicBase(): string
    {
        $base = rtrim((string)ApSettings::get('public_base_url', ''), '/');
        if ($base !== '') { return $base; }
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $dir = preg_replace('#/(api/allpest|modules/[^/]+)(/.*)?$#', '', (string)dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        return ($https ? 'https://' : 'http://') . $host . rtrim((string)$dir, '/');
    }

    private static function shown($utcOrLocal): string { return $utcOrLocal ? substr((string)$utcOrLocal, 0, 16) : ''; }

    /** @param array<string,mixed> $c */
    private static function fingerprint(array $c, string $techSig, string $officerSig, string $name, string $des, string $at): string
    {
        $f = [];
        foreach (array_merge(['cert_no', 'job_id'], array_keys(self::TEXT), ['treated_at', 'cleared_at']) as $k) { $f[$k] = (string)($c[$k] ?? ''); }
        return hash('sha256', json_encode([$f, $techSig, $officerSig, $name, $des, $at], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array{name:string,data:string} */
    public static function pdf(string $jobId, string $userId): array
    {
        $c = self::ensure($jobId, $userId);
        return self::render($c);
    }

    /** The issued certificate of a request's fogging job, for the invoice email; null until the officer has signed. @return array{name:string,data:string}|null */
    public static function issuedPdfForRequest(string $requestId): ?array
    {
        $c = ApDb::get()->fetchOne("SELECT c.* FROM ap_job_certs c JOIN ap_jobs j ON j.id = c.job_id WHERE j.request_id = ? AND c.status = 'issued'", [$requestId]);
        return $c ? self::render($c) : null;
    }

    /** @param array<string,mixed> $c @return array{name:string,data:string} */
    private static function render(array $c): array
    {
        require_once __DIR__ . '/ApJobCertRenderer.php';
        $c['_branding'] = ApBranding::load();
        if (($c['status'] ?? '') === 'issued' && !empty($c['content_sha256'])) { $c['_verify_url'] = self::verifyUrl($c); }
        foreach (['tech' => 'tech_signature_file_id', 'officer' => 'officer_signature_file_id'] as $k => $col) {
            $p = !empty($c[$col]) ? ApUploads::path((string)$c[$col]) : null;
            $c['_sig_' . $k] = $p !== null && is_file($p) ? $p : null;
        }
        return ['name' => 'certificate-' . preg_replace('/[^A-Za-z0-9]+/', '-', (string)$c['cert_no']) . '.pdf', 'data' => ApJobCertRenderer::render($c)];
    }

    /** @return array<string,mixed> the certificate, which must still be a draft */
    private static function open(string $jobId, string $userId): array
    {
        $c = self::ensure($jobId, $userId);
        if ($c['status'] === 'issued') { throw new InvalidArgumentException('This certificate is already issued and cannot be changed. An administrator can reopen it.'); }
        return $c;
    }

    private static function moment(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') { return null; }
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::\d{2})?$/', $v, $m) || !checkdate((int)substr($m[1], 5, 2), (int)substr($m[1], 8, 2), (int)substr($m[1], 0, 4)) || (int)$m[2] > 23 || (int)$m[3] > 59) {
            throw new InvalidArgumentException('Enter a valid date and time.');
        }
        return $m[1] . ' ' . $m[2] . ':' . $m[3] . ':00';
    }
}
