<?php
declare(strict_types=1);

require_once __DIR__ . '/ApPhotoPdf.php';

require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApAudit.php';
require_once __DIR__ . '/ApAccess.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApErpxCatalog.php';
require_once __DIR__ . '/ApRequests.php';
require_once __DIR__ . '/ApInvoices.php';

/**
 * Spraying, misting and fogging. A technician makes the job themselves (no portal request needed), does the work and completes it;
 * completing raises the invoice straight away. A job is an ap_jobs row on top of an ap_requests row (job_type = the service), so the
 * customer, the invoice, the emailing and the ERPX posting are exactly the fumigation ones.
 */
final class ApJobs
{
    public const SERVICES = ['spraying', 'misting', 'fogging'];
    public const UNITS = ['m2', 'visit', '20ft', '40ft'];
    private const CHEM_UNITS = ['', 'ml', 'l', 'g', 'kg'];

    /** @return array{job_id:string,request_id:string,reference:string} */
    public static function create(array $in, string $userId): array
    {
        $db = ApDb::get();
        $f = self::clean($in, true);
        $tech = self::technicianFor($userId, $in);
        $cust = self::customer($in);
        $requestId = ApId::uuid();
        $jobId = ApId::uuid();
        $now = gmdate('Y-m-d H:i:s');
        $reference = ApRequests::nextReference();
        $db->beginTransaction();
        try {
            $db->insert('ap_requests', ['id' => $requestId, 'reference' => $reference, 'job_type' => $f['service'], 'status' => 'in_progress'] + $cust
                + ['site_address' => $f['site_address'], 'requested_date' => $f['job_date'], 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('ap_jobs', ['id' => $jobId, 'request_id' => $requestId, 'job_no' => $reference, 'status' => 'open', 'technician_id' => $tech, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now]
                + array_diff_key($f, ['site_address' => 1]));
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        ApAudit::request('job.created', $requestId, ['service' => $f['service'], 'by' => $userId]);
        return ['job_id' => $jobId, 'request_id' => $requestId, 'reference' => $reference];
    }

    /** Correct an open job. */
    public static function update(string $jobId, array $in, string $userId): void
    {
        $db = ApDb::get();
        $job = self::mine($jobId, $userId);
        if ($job['status'] !== 'open') { throw new InvalidArgumentException('A completed job can no longer be changed.'); }
        $f = self::clean($in + self::existing($job), false);
        $site = $f['site_address'];
        unset($f['site_address']);
        $db->update('ap_jobs', $f + ['updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$jobId]);
        $db->update('ap_requests', ['site_address' => $site, 'job_type' => $f['service'], 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$job['request_id']]);
        ApAudit::request('job.updated', (string)$job['request_id'], ['by' => $userId]);
    }

    /** Finish the work and raise the invoice at once. @return array{invoice_id:?string} */
    public static function complete(string $jobId, string $userId): array
    {
        $db = ApDb::get();
        $job = self::mine($jobId, $userId);
        $now = gmdate('Y-m-d H:i:s');
        if ($db->update('ap_jobs', ['status' => 'completed', 'completed_at' => $now, 'updated_at' => $now], "id = ? AND status = 'open'", [$jobId]) !== 1) {
            throw new InvalidArgumentException('This job is already completed.');
        }
        $db->update('ap_requests', ['status' => 'completed', 'updated_at' => $now], 'id = ?', [$job['request_id']]);
        ApAudit::request('job.completed', (string)$job['request_id'], ['by' => $userId]);
        return ['invoice_id' => ApInvoices::raiseForJob((string)$job['request_id'])];
    }

    /** @return array<int,array<string,mixed>> newest first; a technician gets their own jobs, an admin all of them. */
    public static function list(string $userId, bool $isAdmin, string $status = ''): array
    {
        $db = ApDb::get();
        $w = '1=1'; $args = [];
        if (!$isAdmin) {
            $t = $db->fetchOne("SELECT id FROM ap_technicians WHERE user_id = ? AND status = 'active'", [$userId]);
            if (!$t) { return []; }
            $w .= ' AND j.technician_id = ?'; $args[] = $t['id'];
        }
        if (in_array($status, ['open', 'completed'], true)) { $w .= ' AND j.status = ?'; $args[] = $status; }
        return $db->fetchAll("SELECT j.*, r.customer_name, r.customer_email, r.site_address, r.erpx_party_id, t.full_name AS technician,
            (SELECT i.id FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_id, (SELECT i.status FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_status,
            (SELECT i.invoice_no FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_no
            FROM ap_jobs j JOIN ap_requests r ON r.id = j.request_id LEFT JOIN ap_technicians t ON t.id = j.technician_id WHERE $w ORDER BY j.created_at DESC LIMIT 500", $args);
    }

    /** @return array<string,mixed> */
    /**
     * Add site photos to a job. All the job's photos are kept as one compressed PDF (rebuilt when more are added; the old PDF is removed).
     * @param string[] $fileIds ap_files ids returned by the upload endpoint
     * @return array{file_id:string,pages:int}
     */
    public static function addPhotos(string $jobId, array $fileIds, string $userId, ?int $perPage = null): array
    {
        $job = self::mine($jobId, $userId);
        $db = ApDb::get();
        $have = json_decode((string)($job['photo_ids'] ?? ''), true);
        $all = array_values(array_unique(array_merge(is_array($have) ? $have : [], array_map('strval', $fileIds))));
        $pdf = ApPhotoPdf::storePdf($all, 'Job photos ' . $job['job_no'] . '.pdf', 'photo_pdf', $userId, 'job', null, $perPage);
        $old = (string)($job['photos_pdf_file_id'] ?? '');
        $db->update('ap_jobs', ['photo_ids' => json_encode($all), 'photos_pdf_file_id' => $pdf['file_id'], 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$jobId]);
        if ($old !== '') { ApUploads::remove($old); }
        return ['file_id' => $pdf['file_id'], 'pages' => $pdf['pages'], 'photos' => $pdf['photos']];
    }

    /** Delete a job's photos (the PDF and the photos in it) so a corrected set can be uploaded. */
    public static function removePhotos(string $jobId, string $userId): void
    {
        $job = self::mine($jobId, $userId);
        $have = json_decode((string)($job['photo_ids'] ?? ''), true);
        ApDb::get()->update('ap_jobs', ['photo_ids' => null, 'photos_pdf_file_id' => null, 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$jobId]);
        foreach (array_merge([(string)($job['photos_pdf_file_id'] ?? '')], is_array($have) ? $have : []) as $fid) {
            if ($fid !== '') { ApUploads::remove($fid); }
        }
    }

    private static function mine(string $jobId, string $userId): array
    {
        $db = ApDb::get();
        $job = $db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$jobId]);
        if (!$job) { throw new InvalidArgumentException('Unknown job.'); }
        $t = $db->fetchOne("SELECT id FROM ap_technicians WHERE user_id = ? AND status = 'active'", [$userId]);
        if (!($t && $t['id'] === $job['technician_id']) && !ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('That is not your job.'); }
        return $job;
    }

    private static function existing(array $job): array
    {
        $r = ApDb::get()->fetchOne('SELECT site_address FROM ap_requests WHERE id = ?', [$job['request_id']]);
        return ['service' => $job['service'], 'site_address' => (string)$r['site_address'], 'job_date' => $job['job_date'], 'qty' => $job['qty'], 'unit' => $job['unit'], 'target_pests' => $job['target_pests'],
            'chemical' => $job['chemical'], 'chemical_qty' => $job['chemical_qty'], 'chemical_unit' => $job['chemical_unit'], 'dilution' => $job['dilution'], 'notes' => $job['notes']];
    }

    /** @return array<string,mixed> validated job fields */
    private static function clean(array $in, bool $new): array
    {
        $service = (string)($in['service'] ?? '');
        if (!in_array($service, self::SERVICES, true)) { throw new InvalidArgumentException('Choose spraying, misting or fogging.'); }
        $site = mb_substr(trim((string)($in['site_address'] ?? '')), 0, 500);
        if ($site === '') { throw new InvalidArgumentException('Enter the site address.'); }
        $qtyRaw = trim((string)($in['qty'] ?? ''));
        if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0 || (float)$qtyRaw > 1000000) { throw new InvalidArgumentException('Enter the area or number of visits (more than 0).'); }
        $unit = (string)($in['unit'] ?? 'm2');
        if (!in_array($unit, self::UNITS, true)) { throw new InvalidArgumentException('The quantity is in m2, visits, 20ft containers or 40ft containers.'); }
        if (in_array($unit, ['20ft', '40ft'], true) && (float)$qtyRaw != floor((float)$qtyRaw)) { throw new InvalidArgumentException('Enter a whole number of containers.'); }
        $cu = (string)($in['chemical_unit'] ?? '');
        if (!in_array($cu, self::CHEM_UNITS, true)) { throw new InvalidArgumentException('Chemical unit is ml, l, g or kg.'); }
        $cq = trim((string)($in['chemical_qty'] ?? ''));
        if ($cq !== '' && (!is_numeric($cq) || (float)$cq < 0)) { throw new InvalidArgumentException('Chemical quantity must be a number.'); }
        $date = (string)($in['job_date'] ?? '');
        if ($date === '') { $date = gmdate('Y-m-d'); }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { throw new InvalidArgumentException('Enter the job date.'); }
        $t = static fn (string $k, int $n): ?string => ($v = mb_substr(trim((string)($in[$k] ?? '')), 0, $n)) === '' ? null : $v;
        return ['service' => $service, 'site_address' => $site, 'job_date' => $date, 'qty' => number_format((float)$qtyRaw, 2, '.', ''), 'unit' => $unit,
            'target_pests' => $t('target_pests', 300), 'chemical' => $t('chemical', 150), 'chemical_qty' => $cq === '' ? null : number_format((float)$cq, 3, '.', ''),
            'chemical_unit' => $cq === '' && $cu === '' ? null : ($cu === '' ? null : $cu), 'dilution' => $t('dilution', 60), 'notes' => $t('notes', 2000)];
    }

    /** Customer columns for the request: from the saved ERPX customer list, or typed (walk-in). */
    private static function customer(array $in): array
    {
        $db = ApDb::get();
        $pid = (int)($in['erpx_party_id'] ?? 0);
        if ($pid > 0) {
            $hit = $db->fetchOne('SELECT * FROM ap_erpx_parties WHERE conn_key = ? AND erpx_id = ?', [ApErpxCatalog::connKey(), $pid]);
            if (!$hit) { throw new InvalidArgumentException('That customer is not in the ERPX customer list. Sync from ERPX first.'); }
            return ['customer_name' => (string)$hit['name'], 'customer_email' => strtolower((string)($hit['email'] ?? '')) ?: 'none@invalid.example', 'customer_phone' => $hit['phone'], 'customer_tin' => $hit['tin'],
                'customer_address' => $hit['address'], 'erpx_party_id' => $pid];
        }
        $name = mb_substr(trim((string)($in['customer_name'] ?? '')), 0, 200);
        if ($name === '') { throw new InvalidArgumentException('Enter the customer name, or pick one from ERPX.'); }
        $email = strtolower(trim((string)($in['customer_email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('That email address is not valid.'); }
        $n = static fn (string $k, int $l): ?string => ($v = mb_substr(trim((string)($in[$k] ?? '')), 0, $l)) === '' ? null : $v;
        return ['customer_name' => $name, 'customer_email' => $email !== '' ? $email : 'none@invalid.example', 'customer_phone' => $n('customer_phone', 50), 'customer_tin' => $n('customer_tin', 50),
            'customer_address' => $n('customer_address', 500)];
    }

    /** The technician a new job belongs to: the signed-in technician, or (admin) one they choose. */
    private static function technicianFor(string $userId, array $in): ?string
    {
        $db = ApDb::get();
        $t = $db->fetchOne("SELECT id FROM ap_technicians WHERE user_id = ? AND status = 'active'", [$userId]);
        if ($t) { return (string)$t['id']; }
        if (!ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('Only an active technician or an administrator can create jobs.'); }
        $tid = (string)($in['technician_id'] ?? '');
        if ($tid !== '' && !$db->fetchOne("SELECT id FROM ap_technicians WHERE id = ? AND status = 'active'", [$tid])) { throw new InvalidArgumentException('Unknown technician.'); }
        return $tid !== '' ? $tid : null;
    }
}
