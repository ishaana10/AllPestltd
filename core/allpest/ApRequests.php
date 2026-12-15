<?php
declare(strict_types=1);

require_once __DIR__ . '/ApPhotoPdf.php';

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApPortalLink.php';
require_once __DIR__ . '/ApUploads.php';
require_once __DIR__ . '/ApTechnicians.php';
require_once __DIR__ . '/ApFijiTowns.php';
require_once __DIR__ . '/ApAudit.php';
require_once __DIR__ . '/ApErpxCatalog.php';
require_once __DIR__ . '/ApLookups.php';
require_once __DIR__ . '/ApTreatments.php';

class ApIntakeRejected extends RuntimeException
{
}

/** An illegal request status jump, or an action that the request's current status does not allow. */
class ApRequestStateError extends RuntimeException
{
}

/** Customer fumigation requests. submitPublic() is the only write path for the no-login form; it never reads data back to the visitor. */
final class ApRequests
{
    public const MAX_CONSIGNMENTS = 50;
    public const MAX_FILES = 10;
    public const MAX_PHOTOS = 10;
    /** Defaults; Settings can change them (intake_limit_ip, intake_limit_email). Many customers can share one address, so the address limit is generous. */
    public const MAX_PER_IP_PER_HOUR = 30;
    public const MAX_PER_EMAIL_PER_HOUR = 5;

    /** @var callable|null fn(string $to, string $subject, string $htmlBody): void */
    private static $mailer = null;

    public static function setMailer(?callable $mailer): void
    {
        self::$mailer = $mailer;
    }

    /**
     * @param array<string,mixed> $input customer_*, site_address, requested_date, client_token, website (honeypot), consignments[]
     * @param array<int|string,array<string,mixed>> $files BOL uploads keyed by consignment index ($_FILES entries)
     * @param array<int,array<string,mixed>> $photos optional site photos ($_FILES entries); kept as one compressed PDF on the request (at most 10)
     * @return array{request_id:string,reference:string}
     */
    public static function submitPublic(array $input, array $files, string $ip, array $photos = []): array
    {
        $db = ApDb::get();
        if (trim((string)($input['website'] ?? '')) !== '') {
            throw new ApIntakeRejected('Submission rejected.');
        }
        $portal = self::resolvePortal($input);
        $token = trim((string)($input['client_token'] ?? ''));
        if ($token !== '') {
            $dup = $db->fetchOne('SELECT id, reference FROM ap_requests WHERE client_token = ?', [$token]);
            if ($dup) { return ['request_id' => (string)$dup['id'], 'reference' => (string)$dup['reference']]; }
        }

        $name = trim((string)($input['customer_name'] ?? ''));
        $email = trim((string)($input['customer_email'] ?? ''));
        $site = trim((string)($input['site_address'] ?? ''));
        if ($name === '') { throw new ApIntakeRejected('Please enter your name or company.'); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new ApIntakeRejected('Please enter a valid email address.'); }
        if ($site === '') { throw new ApIntakeRejected('Please enter the site where the fumigation is to take place.'); }
        $cons = array_values(is_array($input['consignments'] ?? null) ? $input['consignments'] : []);
        if (count($cons) < 1) { throw new ApIntakeRejected('Add at least one container.'); }
        if (count($cons) > self::MAX_CONSIGNMENTS) { throw new ApIntakeRejected('At most ' . self::MAX_CONSIGNMENTS . ' containers per request.'); }
        $photos = array_values(array_filter($photos, fn ($f): bool => is_array($f) && (int)($f['error'] ?? 4) !== UPLOAD_ERR_NO_FILE));
        if (count($photos) > self::MAX_PHOTOS) { throw new ApIntakeRejected('At most ' . self::MAX_PHOTOS . ' photos per request.'); }
        if (count($files) > self::MAX_FILES) { throw new ApIntakeRejected('At most ' . self::MAX_FILES . ' files per request.'); }

        if ($portal !== null) { self::throttlePortal($portal['tid'], $portal['pid']); }
        elseif (strncmp($ip, 'staff:', 6) !== 0) { self::throttle($ip, $email); }   // the hourly limit is for the public form; staff are signed in

        $stored = [];
        $db->beginTransaction();
        try {
            $requestId = ApId::uuid();
            $reference = self::nextReference();
            $db->insert('ap_requests', [
                'id' => $requestId, 'reference' => $reference, 'job_type' => 'fumigation', 'status' => 'new',
                'customer_name' => mb_substr($name, 0, 200), 'customer_email' => $email,
                'customer_phone' => mb_substr(trim((string)($input['customer_phone'] ?? '')), 0, 50),
                'customer_tin' => mb_substr(trim((string)($input['customer_tin'] ?? '')), 0, 50),
                'customer_address' => trim((string)($input['customer_address'] ?? '')), 'site_address' => $site, 'site_town' => ApFijiTowns::clean((string)($input['site_town'] ?? '')), 'erpx_party_id' => $portal['pid'] ?? null, 'erpx_tenant_id' => $portal['tid'] ?? null,
                'requested_date' => self::date($input['requested_date'] ?? null), 'client_token' => $token !== '' ? mb_substr($token, 0, 64) : null,
                'ip' => mb_substr($ip, 0, 45), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            foreach ($cons as $i => $c) {
                $bol = null;
                if (isset($files[$i]) && is_array($files[$i]) && (int)($files[$i]['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
                    try {
                        $f = ApUploads::store($files[$i], 'bol', $ip, 'public-form');
                    } catch (ApUploadRejected $e) {
                        throw new ApIntakeRejected('Bill of lading for container ' . ($i + 1) . ': ' . $e->getMessage());
                    }
                    $stored[] = $f['file_id'];
                    $bol = $f['file_id'];
                }
                try { $lists = self::lineLists($c); } catch (InvalidArgumentException $e) { throw new ApIntakeRejected('Container ' . ($i + 1) . ': ' . $e->getMessage()); }
                $db->insert('ap_consignments', [
                    'id' => ApId::uuid(), 'request_id' => $requestId,
                    'container_no' => self::clip($c['container_no'] ?? '', 30), 'seal_no' => self::clip($c['seal_no'] ?? '', 40),
                    'commodity' => self::clip($c['commodity'] ?? '', 200), 'origin' => $lists['origin'],
                    'destination' => $lists['destination'], 'quantity' => self::clip($c['quantity'] ?? '', 80),
                    'movement' => $lists['movement'], 'purpose' => $lists['purpose'], 'stated_volume_m3' => $lists['stated_volume_m3'],
                    'bol_file_id' => $bol, 'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            if ($photos) {
                $all = self::storeIntakePhotos($photos, $reference, $ip, $stored);
                $db->update('ap_requests', ['photos_pdf_file_id' => $all[0], 'extra_pdf_ids' => count($all) > 1 ? json_encode(array_slice($all, 1)) : null], 'id = ?', [$requestId]);
            }
            $db->commit();
        } catch (Throwable $e) {
            foreach ($stored as $fileId) { self::discardFile($fileId); } // before rollback: the path lookup needs the ap_files row
            $db->rollback();
            throw $e;
        }

        ApAudit::request('request.received', $requestId, ['reference' => $reference, 'containers' => count($cons)]);
        self::notify($reference, $name, $email, count($cons), $site);
        return ['request_id' => $requestId, 'reference' => $reference];
    }

    /**
     * A customer arriving from the NuvisERPX portal is vouched for by a signed link: their details replace what the form sent.
     * @param array<string,mixed> $input changed in place
     * @return array<string,mixed>|null the verified portal customer, or null when there is no link
     */
    public static function resolvePortal(array &$input): ?array
    {
        $portal = null;
        $erpxToken = trim((string)($input['erpx'] ?? ''));
        if ($erpxToken !== '') {
            $portal = ApPortalLink::verify($erpxToken, (string)ApSettings::get('erpx.portal_secret', ''), time());
            if ($portal === null) { throw new ApIntakeRejected('Your sign-in link has expired. Please open the request form again from your customer portal.'); }
            $input['customer_name'] = $portal['name']; $input['customer_email'] = $portal['email'];
            foreach (['phone', 'tin', 'address'] as $k) { $input['customer_' . $k] = $portal[$k]; }
        }
        return $portal;
    }

    /**
     * Customer uploads from the public forms: pictures are combined into one small PDF, a PDF is kept as it is (made smaller where possible).
     * @param array<int,array<string,mixed>> $photos $_FILES-style entries
     * @param string[] $stored every file written, so the caller can remove them if the request fails
     * @return string[] file ids: the photo PDF first (when there were pictures), then the customer's own PDFs
     */
    public static function storeIntakePhotos(array $photos, string $reference, string $ip, array &$stored): array
    {
        $photoIds = []; $pdfIds = [];
        foreach ($photos as $n => $ph) {
            $isPdf = self::looksLikePdf((string)($ph['tmp_name'] ?? ''));
            try { $f = ApUploads::store($ph, 'request_photo', $ip, 'public-form'); } catch (ApUploadRejected $e) { throw new ApIntakeRejected(($isPdf ? 'File ' : 'Photo ') . ($n + 1) . ': ' . $e->getMessage()); }
            $stored[] = $f['file_id'];
            if ($isPdf) { $pdfIds[] = $f['file_id']; } else { $photoIds[] = $f['file_id']; }
        }
        $all = [];
        if ($photoIds) {
            try { $pdf = ApPhotoPdf::storePdf($photoIds, 'Photos ' . $reference . '.pdf', 'photo_pdf', $ip, 'public-form'); }
            catch (InvalidArgumentException $e) { throw new ApIntakeRejected('Photos: ' . $e->getMessage()); }
            $stored[] = $pdf['file_id'];
            $all[] = $pdf['file_id'];
            foreach ($photoIds as $pid) { ApUploads::remove($pid); }   // the PDF holds them; keep only that on disk
            $stored = array_values(array_diff($stored, $photoIds));
        }
        return array_merge($all, $pdfIds);
    }

    /** Remove files written for a request that did not go through. @param string[] $fileIds */
    public static function discardStored(array $fileIds): void
    {
        foreach ($fileIds as $fileId) { self::discardFile((string)$fileId); }
    }

    /** Best-effort email through the test hook or EmailService; a failure is logged, never thrown (the request is already saved). */
    public static function sendMail(string $to, string $subject, string $body): void
    {
        try {
            if (self::$mailer !== null) {
                (self::$mailer)($to, $subject, $body);
            } elseif (class_exists('EmailService')) {
                $r = (new EmailService())->send($to, $subject, $body, ['source' => 'allpest']);
                if (empty($r['success'])) { EmailService::logSkipped($to, $subject, (string)($r['message'] ?? 'send failed'), 'allpest'); }
            }
        } catch (Throwable $e) {
            error_log('[allpest intake mail] ' . $e->getMessage());
        }
    }

    private const NEXT = ['new' => 'confirmed', 'confirmed' => 'scheduled', 'scheduled' => 'in_progress', 'in_progress' => 'completed'];

    /**
     * Admin review: new -> confirmed. $plan may carry site_lat / site_lng, which are saved on the request.
     * @param array<string,mixed> $plan
     */
    public static function confirm(string $requestId, array $plan, string $adminId): void
    {
        self::importContainerLists($requestId);
        $set = [];
        foreach (['site_lat', 'site_lng'] as $k) {
            if (isset($plan[$k]) && is_numeric($plan[$k])) { $set[$k] = (float)$plan[$k]; }
        }
        self::advance($requestId, 'confirmed', $set + ['notes' => trim((string)($plan['notes'] ?? '')) ?: null]);
    }

    /**
     * Requests that arrive through the studio's public form carry their containers as text (one per line:
     * container no, seal no, commodity, origin, destination, quantity). Turn that into consignment rows, once.
     * @return int requests imported
     */
    public static function importContainerLists(?string $onlyRequestId = null): int
    {
        $db = ApDb::get();
        $sql = "SELECT id, container_list FROM ap_requests WHERE container_list IS NOT NULL AND TRIM(container_list) <> '' AND NOT EXISTS (SELECT 1 FROM ap_consignments c WHERE c.request_id = ap_requests.id)";
        $params = [];
        if ($onlyRequestId !== null) { $sql .= ' AND id = ?'; $params[] = $onlyRequestId; }
        $n = 0;
        foreach ($db->fetchAll($sql, $params) as $r) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$r['container_list'])), fn ($l) => $l !== ''));
            $lines = array_slice($lines, 0, self::MAX_CONSIGNMENTS);
            $db->beginTransaction();
            try {
                foreach ($lines as $line) {
                    $p = array_map('trim', preg_split('/[,\t;]/', $line));
                    $db->insert('ap_consignments', [
                        'id' => ApId::uuid(), 'request_id' => $r['id'], 'container_no' => self::clip($p[0] ?? '', 30), 'seal_no' => self::clip($p[1] ?? '', 40),
                        'commodity' => self::clip($p[2] ?? '', 200), 'origin' => self::clip($p[3] ?? '', 100), 'destination' => self::clip($p[4] ?? '', 100),
                        'quantity' => self::clip($p[5] ?? '', 80), 'created_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                }
                $db->commit();
                $n++;
            } catch (Throwable $e) {
                $db->rollback();
                error_log('[allpest container import] ' . $e->getMessage());
            }
        }
        return $n;
    }

    /** Move one step along new -> confirmed -> scheduled -> in_progress -> completed; anything else throws. */
    public static function advance(string $requestId, string $to, array $extra = []): void
    {
        $db = ApDb::get();
        $req = $db->fetchOne('SELECT status FROM ap_requests WHERE id = ?', [$requestId]);
        if (!$req) { throw new InvalidArgumentException('Unknown request'); }
        $from = (string)$req['status'];
        if ((self::NEXT[$from] ?? null) !== $to) {
            throw new ApRequestStateError("A request cannot go from '$from' to '$to'.");
        }
        $extra = array_filter($extra, fn ($v) => $v !== null);
        $db->update('ap_requests', $extra + ['status' => $to, 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$requestId]);
        ApAudit::request('request.' . $to, $requestId, ['from' => $from, 'to' => $to]);
    }

    /**
     * Create the record(s) of fumigation for these containers: one per container when they are fumigated un-sheeted
     * (enclosure_type 'container'), otherwise one record holding them all.
     * @param string[] $containerIds
     * @param array<string,mixed> $plan as for createTreatment
     * @return string[] treatment ids
     */
    public static function createTreatments(string $requestId, array $containerIds, array $plan): array
    {
        $ids = array_values(array_unique(array_map('strval', $containerIds)));
        if ((string)($plan['enclosure_type'] ?? '') !== 'container') {
            return [self::createTreatment($requestId, $ids, $plan)];
        }
        if (!$ids) { throw new InvalidArgumentException('Choose at least one container.'); }
        $out = [];
        foreach ($ids as $cid) { $out[] = self::createTreatment($requestId, [$cid], $plan); }
        return $out;
    }

    /**
     * Group consignments of a confirmed request into one treatment (one ROF). A request may have several treatments;
     * each container belongs to exactly one. $plan: scheduled_start (UTC), site_lat, site_lng, technician_id, officer_id,
     * schedule_id, rof_type (general|perishable), enclosure_type, fumigation_type (ambient|controlled).
     * @param string[] $containerIds consignment ids
     * @param array<string,mixed> $plan
     * @return string treatment id
     */
    public static function createTreatment(string $requestId, array $containerIds, array $plan): string
    {
        $db = ApDb::get();
        $req = $db->fetchOne('SELECT status, job_type FROM ap_requests WHERE id = ?', [$requestId]);
        if (!$req) { throw new InvalidArgumentException('Unknown request'); }
        if (!in_array($req['status'], ['confirmed', 'scheduled'], true)) {
            throw new ApRequestStateError("A request must be confirmed before it is scheduled (it is '{$req['status']}').");
        }
        if ($req['job_type'] !== 'fumigation') { throw new InvalidArgumentException('Treatment screens exist for fumigation requests only.'); }

        $ids = array_values(array_unique(array_map('strval', $containerIds)));
        if (!$ids) { throw new InvalidArgumentException('Choose at least one container.'); }
        if ((string)($plan['enclosure_type'] ?? '') === 'container' && count($ids) > 1) {
            throw new InvalidArgumentException('An un-sheeted container fumigation has one record of fumigation per container.');
        }
        $rof = (string)($plan['rof_type'] ?? '');
        if (!in_array($rof, ['general', 'perishable'], true)) { throw new InvalidArgumentException('ROF type must be general or perishable.'); }
        $fum = (string)($plan['fumigation_type'] ?? '');
        if (!in_array($fum, ['ambient', 'controlled'], true)) { throw new InvalidArgumentException('Fumigation type must be ambient or controlled.'); }
        try {
            $start = new DateTimeImmutable((string)($plan['scheduled_start'] ?? ''), new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw new InvalidArgumentException('A scheduled start time is required.');
        }
        $techId = (string)($plan['technician_id'] ?? '');
        if (!ApTechnicians::canSign($techId, $start->setTimezone(new DateTimeZone('Pacific/Fiji')))) {
            throw new InvalidArgumentException('The technician is not active or their registration will have expired by the treatment date.');
        }
        $officerId = (string)($plan['officer_id'] ?? '');
        if ($officerId === '' || !$db->fetchOne("SELECT id FROM ap_officers WHERE id = ? AND status = 'active'", [$officerId])) {
            throw new InvalidArgumentException('Choose a supervising Biosecurity officer.');
        }
        $sched = $db->fetchOne('SELECT treatment_type, active FROM ap_schedules WHERE id = ?', [(string)($plan['schedule_id'] ?? '')]);
        if (!$sched || (int)$sched['active'] !== 1) { throw new InvalidArgumentException('Choose an active treatment schedule.'); }
        if ($sched['treatment_type'] !== $rof) { throw new InvalidArgumentException('The schedule is for ' . $sched['treatment_type'] . ' treatments, not ' . $rof . '.'); }

        $db->beginTransaction();
        try {
            foreach ($ids as $cid) {
                $c = $db->fetchOne('SELECT request_id FROM ap_consignments WHERE id = ?', [$cid]);
                if (!$c || $c['request_id'] !== $requestId) { throw new InvalidArgumentException('A container does not belong to this request.'); }
                if ($db->fetchOne('SELECT id FROM ap_treatment_containers WHERE consignment_id = ?', [$cid])) {
                    throw new InvalidArgumentException('A container is already in another treatment.');
                }
            }
            $tid = ApId::uuid();
            $seq = (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_treatments WHERE request_id = ?', [$requestId])['n'] + 1;
            $db->insert('ap_treatments', [
                'id' => $tid, 'request_id' => $requestId, 'rof_no' => (string)($db->fetchOne('SELECT reference FROM ap_requests WHERE id = ?', [$requestId])['reference'] ?? '') . '-' . $seq, 'rof_type' => $rof, 'status' => 'planned', 'schedule_id' => (string)$plan['schedule_id'],
                'technician_id' => $techId, 'officer_id' => $officerId, 'scheduled_start' => $start->format('Y-m-d H:i:s'),
                'site_lat' => isset($plan['site_lat']) && is_numeric($plan['site_lat']) ? (float)$plan['site_lat'] : null,
                'site_lng' => isset($plan['site_lng']) && is_numeric($plan['site_lng']) ? (float)$plan['site_lng'] : null,
                'fumigation_type' => $fum, 'enclosure_type' => ($plan['enclosure_type'] ?? '') !== '' ? (string)$plan['enclosure_type'] : null,
                'version' => 1, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            foreach ($ids as $cid) {
                $db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $cid]);
            }
            if ($req['status'] === 'confirmed') { self::advance($requestId, 'scheduled'); }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
        ApAudit::event('treatment.created', $tid, ['request_id' => $requestId, 'containers' => count($ids)]);
        return $tid;
    }

    /** A signed-in portal customer is limited as a customer (default 20 an hour), whatever network address they share with others. */
    public static function throttlePortal(int $tenantId, int $partyId): void
    {
        $db = ApDb::get();
        $key = 'p:' . $tenantId . ':' . $partyId;
        $n = (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_intake_throttle WHERE ip = ? AND created_at >= ?', [$key, gmdate('Y-m-d H:i:s', time() - 3600)])['n'];
        if ($n >= self::limit('intake_limit_portal', 20)) { throw new ApIntakeRejected('Too many requests from your account in the last hour. Please try again later or contact us.'); }
        $db->insert('ap_intake_throttle', ['id' => ApId::uuid(), 'ip' => mb_substr($key, 0, 45), 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    private static function limit(string $key, int $default): int
    {
        $v = ApSettings::get($key);
        return ($v !== null && ctype_digit(trim($v)) && (int)$v > 0) ? (int)$v : $default;
    }

    /** Two hourly limits: per network address (generous, a shared network is normal) and per customer email (stops one person repeating). */
    public static function throttle(string $ip, string $email): void
    {
        $db = ApDb::get();
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        $emailKey = 'e:' . substr(sha1(mb_strtolower(trim($email))), 0, 40);
        $count = static fn (string $key): int => (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_intake_throttle WHERE ip = ? AND created_at >= ?', [$key, $since])['n'];
        if ($count(mb_substr($ip, 0, 45)) >= self::limit('intake_limit_ip', self::MAX_PER_IP_PER_HOUR)) {
            throw new ApIntakeRejected('Too many requests from your network. Please try again later.');
        }
        if ($count($emailKey) >= self::limit('intake_limit_email', self::MAX_PER_EMAIL_PER_HOUR)) {
            throw new ApIntakeRejected('Too many requests for this email address in the last hour. Please try again later or contact us.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $db->insert('ap_intake_throttle', ['id' => ApId::uuid(), 'ip' => mb_substr($ip, 0, 45), 'created_at' => $now]);
        $db->insert('ap_intake_throttle', ['id' => ApId::uuid(), 'ip' => $emailKey, 'created_at' => $now]);
        $db->delete('ap_intake_throttle', 'created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    }

    /** AP-YYYYMM-NNNN, numbered within the month (UTC). */
    public static function nextReference(): string
    {
        $prefix = 'AP-' . gmdate('Ym') . '-';
        $last = ApDb::get()->fetchOne('SELECT reference FROM ap_requests WHERE reference LIKE ? ORDER BY reference DESC', [$prefix . '%']);
        $n = $last ? (int)substr((string)$last['reference'], -4) + 1 : 1;
        return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
    }

    private static function discardFile(string $fileId): void
    {
        try {
            $p = ApUploads::path($fileId);
            if ($p !== null && is_file($p)) { @unlink($p); }
        } catch (Throwable $e) {
        }
    }

    private static function notify(string $reference, string $name, string $email, int $containers, string $site): void
    {
        $h = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $staff = ApSettings::get('staff_email');
        $mails = [];
        if ($staff) {
            $mails[] = [$staff, "New fumigation request $reference",
                '<p>New request <b>' . $h($reference) . '</b> from ' . $h($name) . ' (' . $h($email) . ').</p><p>' . $containers . ' container(s) at ' . $h($site) . '.</p>'];
        }
        $mails[] = [$email, "We received your fumigation request $reference",
            '<p>Thank you, ' . $h($name) . '. We received your request <b>' . $h($reference) . '</b> for ' . $containers . ' container(s). Our team will confirm the schedule shortly.</p>'];
        foreach ($mails as [$to, $subject, $body]) { self::sendMail($to, $subject, $body); }
    }

    /** A country given as its name or two-letter code becomes the listed name; blank stays blank. @throws InvalidArgumentException */
    private static function country(string $v, string $which): ?string
    {
        $v = trim($v);
        if ($v === '') { return null; }
        $db = ApDb::get();
        $row = $db->fetchOne('SELECT name FROM ap_countries WHERE active = 1 AND (name = ? OR iso2 = ?)', [$v, strtoupper($v)]);
        if (!$row) { throw new InvalidArgumentException('The ' . $which . ' country "' . mb_substr($v, 0, 60) . '" is not in the country list. Pick it from the list.'); }
        return (string)$row['name'];
    }

    /** Validated origin, destination, movement, purpose and stated volume of one container line (only the keys present when $partial). @return array<string,mixed> */
    private static function lineLists(array $c, bool $partial = false): array
    {
        $out = [];
        foreach (['origin', 'destination'] as $k) { if (!$partial || array_key_exists($k, $c)) { $out[$k] = self::country((string)($c[$k] ?? ''), $k); } }
        if (!$partial || array_key_exists('movement', $c)) {
            $m = trim((string)($c['movement'] ?? ''));
            if ($m !== '' && !ApLookups::isOption('movement', $m)) { throw new InvalidArgumentException('Pick import or export.'); }
            $out['movement'] = $m === '' ? null : $m;
        }
        if (!$partial || array_key_exists('purpose', $c)) {
            $p = trim((string)($c['purpose'] ?? ''));
            if ($p !== '' && !ApLookups::isOption('purpose', $p)) { throw new InvalidArgumentException('Pick commercial or personal.'); }
            $out['purpose'] = $p === '' ? null : $p;
        }
        if (!$partial || array_key_exists('container_size', $c)) {
            $z = strtoupper(trim((string)($c['container_size'] ?? '')));
            if ($z !== '' && !in_array($z, ['20', '40', 'LCL'], true)) { throw new InvalidArgumentException("Pick 20', 40' or LCL."); }
            $out['container_size'] = $z === '' ? null : $z;
        }
        if (!$partial || array_key_exists('stated_volume_m3', $c)) {
            $v = trim((string)($c['stated_volume_m3'] ?? ''));
            if ($v !== '' && (!is_numeric($v) || !is_finite((float)$v) || (float)$v < 1 || (float)$v > 200)) { throw new InvalidArgumentException('The volume stated on the container must be a number between 1 and 200 m3.'); }
            $out['stated_volume_m3'] = $v === '' ? null : (float)$v;
        }
        return $out;
    }

    /** Staff edit of one container line. Refused once its record of fumigation is signed (locked). @param array<string,mixed> $in only the keys present are changed */
    public static function updateConsignment(string $consignmentId, array $in, string $userId): void
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_consignments WHERE id = ?', [$consignmentId])) { throw new InvalidArgumentException('Unknown container.'); }
        if ($db->fetchOne('SELECT t.id FROM ap_treatment_containers tc JOIN ap_treatments t ON t.id = tc.treatment_id WHERE tc.consignment_id = ? AND t.locked_at IS NOT NULL', [$consignmentId])) {
            throw new ApLockedException('This container belongs to a signed record. Corrections are made as a new version of the record.');
        }
        $set = self::lineLists($in, true);
        foreach (['container_no' => 30, 'seal_no' => 40, 'commodity' => 200, 'quantity' => 80, 'port_of_loading' => 100] as $k => $n) {
            if (array_key_exists($k, $in)) { $set[$k] = self::clip($in[$k], $n) ?: null; }
        }
        if (!$set) { return; }
        $db->update('ap_consignments', $set, 'id = ?', [$consignmentId]);
        ApAudit::request('request.container_edited', (string)$db->fetchOne('SELECT request_id FROM ap_consignments WHERE id = ?', [$consignmentId])['request_id'], ['consignment' => $consignmentId, 'fields' => array_keys($set), 'by' => $userId]);
    }

    /** Match a request to a customer in the saved ERPX copy: their name, email, TIN, phone and address are copied over (blank ERPX fields keep what the request already has) and the ERPX id is remembered so the invoice bills that customer. */
    public static function linkCustomer(string $requestId, int $erpxId, string $userId): void
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_requests WHERE id = ?', [$requestId])) { throw new InvalidArgumentException('Unknown request.'); }
        $c = ApErpxCatalog::customer($erpxId);
        if (!$c) { throw new InvalidArgumentException('That customer is not in the saved ERPX list. Sync from ERPX and try again.'); }
        $set = ['customer_name' => self::clip($c['name'], 200), 'erpx_party_id' => $erpxId];
        foreach (['email' => ['customer_email', 200], 'tin' => ['customer_tin', 50], 'phone' => ['customer_phone', 50], 'address' => ['customer_address', 2000]] as $from => [$to, $n]) {
            $v = self::clip($c[$from] ?? '', $n);
            if ($v !== '') { $set[$to] = $v; }
        }
        $db->update('ap_requests', $set, 'id = ?', [$requestId]);
        ApAudit::request('request.customer_linked', $requestId, ['erpx_party_id' => $erpxId, 'by' => $userId]);
    }

    /** Forget the ERPX match only; the customer details on the request stay as they are. */
    public static function unlinkCustomer(string $requestId, string $userId): void
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_requests WHERE id = ?', [$requestId])) { throw new InvalidArgumentException('Unknown request.'); }
        $db->update('ap_requests', ['erpx_party_id' => null, 'erpx_tenant_id' => null], 'id = ?', [$requestId]);
        ApAudit::request('request.customer_unlinked', $requestId, ['by' => $userId]);
    }

    private static function looksLikePdf(string $tmp): bool
    {
        if ($tmp === '' || !is_file($tmp)) { return false; }
        $h = @file_get_contents($tmp, false, null, 0, 5);
        return $h !== false && $h === '%PDF-';
    }

    private static function clip($v, int $n): string
    {
        return mb_substr(trim((string)$v), 0, $n);
    }

    private static function date($v): ?string
    {
        $v = trim((string)$v);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
