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
require_once __DIR__ . '/ApFijiTowns.php';
require_once __DIR__ . '/ApStock.php';
require_once __DIR__ . '/ApNum.php';

/**
 * Spraying, misting and fogging. A technician makes the job themselves (no portal request needed), does the work and completes it;
 * completing raises the invoice straight away. A job is an ap_jobs row on top of an ap_requests row (job_type = the service), so the
 * customer, the invoice, the emailing and the ERPX posting are exactly the fumigation ones.
 */
final class ApJobs
{
    public const SERVICES = ['spraying', 'misting', 'fogging'];
    public const UNITS = ['m2', 'visit', '20ft', '40ft', 'mixed'];   // 'mixed' = some 20ft and some 40ft containers in one treatment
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

    /** Raise (or find) the invoice of a completed job, for when it was not made at completion. @return array{invoice_id:?string} */
    public static function raiseInvoice(string $jobId, string $userId): array
    {
        $job = self::mine($jobId, $userId);
        if ($job['status'] !== 'completed') { throw new InvalidArgumentException('Complete the job first. The invoice is raised when the job is completed.'); }
        $have = ApDb::get()->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$job['request_id']]);
        if ($have) { return ['invoice_id' => (string)$have['id']]; }
        $id = ApInvoices::raiseForJob((string)$job['request_id']);
        if ($id === null) { throw new InvalidArgumentException('The invoice could not be raised. Check the ERPX product codes and prices in Settings.'); }
        return ['invoice_id' => $id];
    }

    /** Correct a job. Once it is completed (and invoiced) only the details can change, not the service, quantity or site that were billed. */
    public static function update(string $jobId, array $in, string $userId): void
    {
        $db = ApDb::get();
        $job = self::mine($jobId, $userId);
        if (!in_array($job['status'], ['open', 'completed'], true)) { throw new InvalidArgumentException('This job can no longer be changed.'); }
        $have = self::existing($job);
        if ($job['status'] === 'completed') { $in = array_diff_key($in, array_flip(['service', 'site_address', 'qty', 'unit', 'qty_20ft', 'qty_40ft'])); }
        $f = self::clean($in + $have, false);
        $site = $f['site_address'];
        unset($f['site_address']);
        $db->update('ap_jobs', $f + ['updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$jobId]);
        $db->update('ap_requests', ['site_address' => $site, 'job_type' => $f['service'], 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$job['request_id']]);
        try { require_once __DIR__ . '/ApJobCert.php'; ApJobCert::followJob($jobId); } catch (Throwable $e) { error_log('[allpest jobcert] ' . $e->getMessage()); }
        ApAudit::request('job.updated', (string)$job['request_id'], ['by' => $userId]);
    }

    /** Finish the work and raise the invoice at once. @return array{invoice_id:?string} */
    public static function complete(string $jobId, string $userId, array $chemicals = []): array
    {
        $db = ApDb::get();
        $job = self::mine($jobId, $userId);
        $used = self::cleanChemicals($chemicals);   // checked first, so a bad line stops the completion and nothing is half done
        $now = gmdate('Y-m-d H:i:s');
        if ($db->update('ap_jobs', ['status' => 'completed', 'completed_at' => $now, 'updated_at' => $now], "id = ? AND status = 'open'", [$jobId]) !== 1) {
            throw new InvalidArgumentException('This job is already completed.');
        }
        $db->update('ap_requests', ['status' => 'completed', 'updated_at' => $now], 'id = ?', [$job['request_id']]);
        ApAudit::request('job.completed', (string)$job['request_id'], ['by' => $userId]);
        self::takeChemicals($job, $used, $userId);
        // the certificate of treatment (spraying, misting or fogging) is made with the job, ready for the officer to sign
        try { require_once __DIR__ . '/ApJobCert.php'; ApJobCert::ensure($jobId, $userId); } catch (Throwable $e) { error_log('[allpest jobcert] ' . $e->getMessage()); }
        return ['invoice_id' => ApInvoices::raiseForJob((string)$job['request_id'])];
    }

    /** Chemical lots the technician can pick from when a job is done, with what is left. @return array<int,array<string,mixed>> */
    public static function chemicalLots(): array
    {
        $rows = ApDb::get()->fetchAll("SELECT id, lot_ref, product, unit FROM ap_stock_lots WHERE product_kind = 'chemical' ORDER BY product, lot_ref");
        foreach ($rows as &$r) { $r['balance_g'] = ApStock::balance((string)$r['id']); }
        return $rows;
    }

    /**
     * Chemicals used on a job, taken off stock (more can be added after completion). Only the job's technician or an admin may record them.
     * @param array<int,array<string,mixed>> $items lines of lot_id and qty
     * @return array{recorded:int}
     */
    public static function recordChemicals(string $jobId, array $items, string $userId): array
    {
        $job = self::mine($jobId, $userId);
        if (!in_array((string)$job['status'], ['open', 'completed'], true)) { throw new InvalidArgumentException('Chemicals can be recorded on an open or completed job.'); }
        $used = self::cleanChemicals($items);
        if (!$used) { throw new InvalidArgumentException('Choose a chemical and enter how much was used.'); }
        self::takeChemicals($job, $used, $userId);
        return ['recorded' => count($used)];
    }

    /** @return array<int,array{lot_id:string,qty:float}> the real lines of the form; blank rows are dropped, anything half-filled or wrong is an error */
    private static function cleanChemicals(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $lot = trim((string)($it['lot_id'] ?? '')); $q = trim((string)($it['qty'] ?? ''));
            if ($lot === '' && $q === '') { continue; }
            if ($lot === '') { throw new InvalidArgumentException('Choose the chemical on each line.'); }
            if ($q === '') { throw new InvalidArgumentException('Enter the quantity used for each chemical.'); }
            $qty = ApNum::strict($q, 'Quantity used');
            if ($qty <= 0) { throw new InvalidArgumentException('The quantity used must be more than zero.'); }
            if (!ApDb::get()->fetchOne("SELECT id FROM ap_stock_lots WHERE id = ? AND product_kind = 'chemical'", [$lot])) { throw new InvalidArgumentException('Choose a chemical from the list.'); }
            $out[] = ['lot_id' => $lot, 'qty' => $qty];
        }
        if (count($out) > 20) { throw new InvalidArgumentException('At most 20 chemical lines on a job.'); }
        return $out;
    }

    /** @param array<int,array{lot_id:string,qty:float}> $used */
    private static function takeChemicals(array $job, array $used, string $userId): void
    {
        foreach ($used as $u) { ApStock::consumeForJob($u['lot_id'], (string)$job['id'], $u['qty'], $userId); }
        if ($used) { ApAudit::request('job.chemicals', (string)$job['request_id'], ['by' => $userId, 'lines' => count($used)]); }
    }

    /**
     * A customer asks for spraying, misting or fogging on the public form. It lands as a 'requested' job with no technician (and no invoice) for the office to review:
     * accept() turns it into an open job, decline() closes it. Photos and PDFs are kept as on the fumigation form.
     * @param array<string,mixed> $input service, customer_*, site_address, site_town, requested_date, qty (optional estimate), unit, target_pests, notes, client_token, website (honeypot), erpx (portal link)
     * @param array<int,array<string,mixed>> $photos $_FILES-style entries (pictures or PDFs), at most 10
     * @return array{request_id:string,job_id:string,reference:string}
     */
    public static function submitPublic(array $input, array $photos, string $ip): array
    {
        $db = ApDb::get();
        if (trim((string)($input['website'] ?? '')) !== '') { throw new ApIntakeRejected('Submission rejected.'); }
        $portal = ApRequests::resolvePortal($input);
        $token = trim((string)($input['client_token'] ?? ''));
        if ($token !== '') {
            $dup = $db->fetchOne('SELECT r.id, r.reference, j.id AS job_id FROM ap_requests r JOIN ap_jobs j ON j.request_id = r.id WHERE r.client_token = ?', [$token]);
            if ($dup) { return ['request_id' => (string)$dup['id'], 'job_id' => (string)$dup['job_id'], 'reference' => (string)$dup['reference']]; }
        }
        $service = (string)($input['service'] ?? '');
        if (!in_array($service, self::SERVICES, true)) { throw new ApIntakeRejected('Choose spraying, misting or fogging. For fumigation use the fumigation request form.'); }
        $name = mb_substr(trim((string)($input['customer_name'] ?? '')), 0, 200);
        $email = trim((string)($input['customer_email'] ?? ''));
        $site = mb_substr(trim((string)($input['site_address'] ?? '')), 0, 500);
        if ($name === '') { throw new ApIntakeRejected('Please enter your name or company.'); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new ApIntakeRejected('Please enter a valid email address.'); }
        if ($site === '') { throw new ApIntakeRejected('Please enter the site where the work is to be done.'); }
        $unit = (string)($input['unit'] ?? 'm2');
        if ($unit === '') { $unit = 'm2'; }
        if (!in_array($unit, self::UNITS, true) || $unit === 'mixed') { throw new ApIntakeRejected('The size is in m2, visits, 20ft containers or 40ft containers.'); }
        $qtyRaw = trim((string)($input['qty'] ?? ''));
        if ($qtyRaw !== '') {
            if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0 || (float)$qtyRaw > 1000000) { throw new ApIntakeRejected('The size must be a number above 0, or leave it blank if you are not sure.'); }
            if (in_array($unit, ['20ft', '40ft'], true) && (float)$qtyRaw != floor((float)$qtyRaw)) { throw new ApIntakeRejected('Enter a whole number of containers.'); }
        }
        $dateRaw = trim((string)($input['requested_date'] ?? ''));
        if ($dateRaw !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw) || !checkdate((int)substr($dateRaw, 5, 2), (int)substr($dateRaw, 8, 2), (int)substr($dateRaw, 0, 4)))) { throw new ApIntakeRejected('Enter the preferred date, or leave it blank.'); }
        $photos = array_values(array_filter($photos, fn ($f): bool => is_array($f) && (int)($f['error'] ?? 4) !== UPLOAD_ERR_NO_FILE));
        if (count($photos) > ApRequests::MAX_PHOTOS) { throw new ApIntakeRejected('At most ' . ApRequests::MAX_PHOTOS . ' photos or PDFs per request.'); }

        if ($portal !== null) { ApRequests::throttlePortal($portal['tid'], $portal['pid']); } else { ApRequests::throttle($ip, $email); }

        $t = static fn (string $k, int $n): ?string => ($v = mb_substr(trim((string)($input[$k] ?? '')), 0, $n)) === '' ? null : $v;
        try { $containers = self::containers((string)($input['container_nos'] ?? '')); } catch (InvalidArgumentException $e) { throw new ApIntakeRejected($e->getMessage()); }
        $now = gmdate('Y-m-d H:i:s');
        $requestId = ApId::uuid(); $jobId = ApId::uuid();
        $reference = ApRequests::nextReference();
        $stored = [];
        $db->beginTransaction();
        try {
            $db->insert('ap_requests', ['id' => $requestId, 'reference' => $reference, 'job_type' => $service, 'status' => 'new', 'customer_name' => $name, 'customer_email' => $email,
                'customer_phone' => $t('customer_phone', 50), 'customer_tin' => $t('customer_tin', 50), 'customer_address' => $t('customer_address', 500), 'site_address' => $site,
                'site_town' => ApFijiTowns::clean((string)($input['site_town'] ?? '')), 'erpx_party_id' => $portal['pid'] ?? null, 'erpx_tenant_id' => $portal['tid'] ?? null,
                'requested_date' => $dateRaw !== '' ? $dateRaw : null, 'client_token' => $token !== '' ? mb_substr($token, 0, 64) : null, 'ip' => mb_substr($ip, 0, 45), 'created_at' => $now, 'updated_at' => $now]);
            $db->insert('ap_jobs', ['id' => $jobId, 'request_id' => $requestId, 'job_no' => $reference, 'service' => $service, 'status' => 'requested', 'technician_id' => null, 'job_date' => $dateRaw !== '' ? $dateRaw : gmdate('Y-m-d'),
                'qty' => $qtyRaw !== '' ? number_format((float)$qtyRaw, 2, '.', '') : '1.00', 'unit' => $unit, 'customer_qty' => $qtyRaw !== '' ? $qtyRaw . ' ' . $unit : '',
                'target_pests' => $t('target_pests', 300), 'notes' => $t('notes', 2000), 'vessel' => $t('vessel', 200), 'container_nos' => $containers, 'created_by' => 'public', 'created_at' => $now, 'updated_at' => $now]);
            if ($photos) {
                $all = ApRequests::storeIntakePhotos($photos, $reference, $ip, $stored);
                $db->update('ap_requests', ['photos_pdf_file_id' => $all[0], 'extra_pdf_ids' => count($all) > 1 ? json_encode(array_slice($all, 1)) : null], 'id = ?', [$requestId]);
            }
            $db->commit();
        } catch (Throwable $e) {
            ApRequests::discardStored($stored);
            $db->rollBack();
            throw $e;
        }
        ApAudit::request('request.received', $requestId, ['reference' => $reference, 'service' => $service]);
        $h = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $staff = ApSettings::get('staff_email');
        if ($staff) {
            ApRequests::sendMail($staff, "New $service request $reference", '<p>New request <b>' . $h($reference) . '</b> for ' . $h($service) . ' from ' . $h($name) . ' (' . $h($email) . ').</p><p>Site: ' . $h($site) . '.</p><p>Open it under Pest control jobs to accept or decline.</p>');
        }
        ApRequests::sendMail($email, "We received your $service request $reference", '<p>Thank you, ' . $h($name) . '. We received your request <b>' . $h($reference) . '</b> for ' . $h($service) . '. Our team will contact you to confirm the date and the price.</p>');
        return ['request_id' => $requestId, 'job_id' => $jobId, 'reference' => $reference];
    }

    /**
     * The office accepts a customer's request: the details are confirmed (the quantity is required), a technician is chosen and it becomes an open job.
     * @param array<string,mixed> $in the job fields (as for update) and technician_id
     */
    public static function accept(string $jobId, array $in, string $userId): void
    {
        $db = ApDb::get();
        if (!ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('Only an administrator can accept a customer request.'); }
        $job = $db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$jobId]);
        if (!$job) { throw new InvalidArgumentException('Unknown job.'); }
        if ($job['status'] !== 'requested') { throw new InvalidArgumentException('This job is not waiting for review.'); }
        $f = self::clean($in + self::existing($job), false);
        $tid = (string)($in['technician_id'] ?? '');
        if ($tid === '' || !$db->fetchOne("SELECT id FROM ap_technicians WHERE id = ? AND status = 'active'", [$tid])) { throw new InvalidArgumentException('Choose the technician for this job.'); }
        $now = gmdate('Y-m-d H:i:s');
        $site = $f['site_address'];
        if ($db->update('ap_jobs', array_diff_key($f, ['site_address' => 1]) + ['status' => 'open', 'technician_id' => $tid, 'updated_at' => $now], "id = ? AND status = 'requested'", [$jobId]) !== 1) {
            throw new InvalidArgumentException('This job is not waiting for review.');
        }
        $db->update('ap_requests', ['site_address' => $site, 'job_type' => $f['service'], 'status' => 'in_progress', 'updated_at' => $now], 'id = ?', [$job['request_id']]);
        ApAudit::request('job.accepted', (string)$job['request_id'], ['by' => $userId, 'technician' => $tid]);
    }

    /** The office turns a customer's request down. */
    public static function decline(string $jobId, string $userId): void
    {
        $db = ApDb::get();
        if (!ApAccess::can($userId, 'admin.jobs')) { throw new InvalidArgumentException('Only an administrator can decline a customer request.'); }
        $job = $db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$jobId]);
        if (!$job) { throw new InvalidArgumentException('Unknown job.'); }
        $now = gmdate('Y-m-d H:i:s');
        if ($db->update('ap_jobs', ['status' => 'cancelled', 'updated_at' => $now], "id = ? AND status = 'requested'", [$jobId]) !== 1) { throw new InvalidArgumentException('This job is not waiting for review.'); }
        $db->update('ap_requests', ['status' => 'cancelled', 'updated_at' => $now], 'id = ?', [$job['request_id']]);
        ApAudit::request('job.declined', (string)$job['request_id'], ['by' => $userId]);
    }

    /** Technicians the user may give a job to: an administrator any active one, a technician only themselves. @return array<int,array{id:string,full_name:string}> */
    public static function technicians(string $userId): array
    {
        $db = ApDb::get();
        if (ApAccess::can($userId, 'admin.jobs')) { return $db->fetchAll("SELECT id, full_name FROM ap_technicians WHERE status = 'active' ORDER BY full_name"); }
        return $db->fetchAll("SELECT id, full_name FROM ap_technicians WHERE user_id = ? AND status = 'active'", [$userId]);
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
        if (in_array($status, ['requested', 'open', 'completed', 'cancelled'], true)) { $w .= ' AND j.status = ?'; $args[] = $status; }
        $rows = $db->fetchAll("SELECT j.*, r.customer_name, r.customer_email, r.customer_phone, r.customer_tin, r.customer_address, r.site_address, r.site_town, r.erpx_party_id, r.photos_pdf_file_id AS request_photos_file_id, r.extra_pdf_ids, t.full_name AS technician,
            (SELECT i.id FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_id, (SELECT i.status FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_status,
            (SELECT i.invoice_no FROM ap_invoices i WHERE i.request_id = j.request_id) AS invoice_no,
            (SELECT c.status FROM ap_job_certs c WHERE c.job_id = j.id) AS cert_status, (SELECT c.cert_no FROM ap_job_certs c WHERE c.job_id = j.id) AS cert_no
            FROM ap_jobs j JOIN ap_requests r ON r.id = j.request_id LEFT JOIN ap_technicians t ON t.id = j.technician_id WHERE $w ORDER BY j.created_at DESC LIMIT 500", $args);
        // what was taken from stock on each job, as one line of text
        $by = [];
        if ($rows) {
            $ids = array_column($rows, 'id');
            foreach ($db->fetchAll("SELECT m.job_id, l.product, l.unit, -SUM(m.grams) AS qty FROM ap_stock_movements m JOIN ap_stock_lots l ON l.id = m.lot_id WHERE m.kind = 'consume' AND m.job_id IN ('" . implode("','", array_map(static fn ($i) => str_replace("'", "''", (string)$i), $ids)) . "') GROUP BY m.job_id, l.product, l.unit ORDER BY l.product") as $c) {
                $by[(string)$c['job_id']][] = trim((string)$c['product']) . ' ' . rtrim(rtrim(number_format((float)$c['qty'], 2, '.', ''), '0'), '.') . ' ' . $c['unit'];
            }
        }
        foreach ($rows as &$row) { $row['chemicals_used'] = implode(', ', $by[(string)$row['id']] ?? []); }
        unset($row);
        return $rows;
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

    /** The job, if this user is its technician or an administrator. */
    public static function mine(string $jobId, string $userId): array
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
            'chemical' => $job['chemical'], 'chemical_qty' => $job['chemical_qty'], 'chemical_unit' => $job['chemical_unit'], 'dilution' => $job['dilution'], 'notes' => $job['notes'], 'vessel' => $job['vessel'], 'container_nos' => $job['container_nos'], 'qty_20ft' => $job['qty_20ft'], 'qty_40ft' => $job['qty_40ft']];
    }

    /** @return array<string,mixed> validated job fields */
    private static function clean(array $in, bool $new): array
    {
        $service = (string)($in['service'] ?? '');
        if (!in_array($service, self::SERVICES, true)) { throw new InvalidArgumentException('Choose spraying, misting or fogging.'); }
        $site = mb_substr(trim((string)($in['site_address'] ?? '')), 0, 500);
        if ($site === '') { throw new InvalidArgumentException('Enter the site address.'); }
        $qtyRaw = trim((string)($in['qty'] ?? ''));
        $unit = (string)($in['unit'] ?? 'm2');
        if (!in_array($unit, self::UNITS, true)) { throw new InvalidArgumentException('The quantity is in m2, visits, 20ft containers, 40ft containers or both.'); }
        $q20 = null; $q40 = null;
        if ($unit === 'mixed') {
            $whole = static function (mixed $v, string $what): int {
                $v = trim((string)$v);
                if ($v === '') { return 0; }
                if (!ctype_digit($v) || (int)$v > 100000) { throw new InvalidArgumentException('Enter a whole number of ' . $what . ' containers (or leave it blank).'); }
                return (int)$v;
            };
            $q20 = $whole($in['qty_20ft'] ?? '', '20ft'); $q40 = $whole($in['qty_40ft'] ?? '', '40ft');
            if ($q20 + $q40 < 1) { throw new InvalidArgumentException('Enter how many 20ft and 40ft containers.'); }
            $qtyRaw = (string)($q20 + $q40);
        }
        if (!is_numeric($qtyRaw) || (float)$qtyRaw <= 0 || (float)$qtyRaw > 1000000) { throw new InvalidArgumentException('Enter the area or number of visits (more than 0).'); }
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
            'chemical_unit' => $cq === '' && $cu === '' ? null : ($cu === '' ? null : $cu), 'dilution' => $t('dilution', 60), 'notes' => $t('notes', 2000),
            'vessel' => $t('vessel', 200), 'container_nos' => self::containers((string)($in['container_nos'] ?? '')), 'qty_20ft' => $q20, 'qty_40ft' => $q40];
    }

    /** Container numbers typed one per line or separated by commas or semicolons: upper case, no repeats, at most 100. @return ?string one per line */
    public static function containers(string $raw): ?string
    {
        $out = [];
        foreach (preg_split('/[\r\n,;]+/', $raw) ?: [] as $n) {
            $n = mb_strtoupper(mb_substr(trim($n), 0, 30));
            if ($n !== '') { $out[$n] = true; }
        }
        if (count($out) > 100) { throw new InvalidArgumentException('At most 100 container numbers on one job.'); }
        return $out ? implode("\n", array_keys($out)) : null;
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
