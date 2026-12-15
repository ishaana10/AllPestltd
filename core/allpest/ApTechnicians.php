<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApUploads.php';

/** Fumigation technicians (with registrations) and the supervising Biosecurity officers (no login). */
final class ApTechnicians
{
    public const KINDS = ['licence' => 'Licence', 'certificate' => 'Certificate', 'registration' => 'Registration', 'other' => 'Other'];
    public const WINDOW_DAYS = 30;
    public const WEEK_DAYS = 7;
    private const STAGE_RANK = ['none' => 0, 'soon' => 1, 'week' => 2, 'overdue' => 3];
    private static $mailer = null;

    /** Test hook: replaces the email sender, called as ($to, $subject, $htmlBody). */
    public static function setMailer(?callable $m): void { self::$mailer = $m; }

    /** @param array<string,mixed> $data full_name, registration_no, registration_expiry (Y-m-d), accreditation_no, user_id, status */
    public static function create(array $data): string
    {
        $id = ApId::uuid();
        $allowed = ['user_id', 'full_name', 'registration_no', 'registration_expiry', 'accreditation_no', 'signature_file_id', 'status'];
        $row = array_intersect_key($data, array_flip($allowed));
        $row['id'] = $id;
        $row['created_at'] = gmdate('Y-m-d H:i:s');
        ApDb::get()->insert('ap_technicians', $row);
        return $id;
    }

    /** Keep a signature image on the technician's profile. The earlier file stays: records already signed point at it. @return string the new file id */
    public static function setSignature(string $technicianId, string $pngBytes, string $userOrIp, string $device): string
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_technicians WHERE id = ?', [$technicianId])) { throw new InvalidArgumentException('Technician not found.'); }
        try {
            $r = ApUploads::storePng($pngBytes, 'signature', $userOrIp, $device);
        } catch (ApUploadRejected $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
        $db->update('ap_technicians', ['signature_file_id' => $r['file_id'], 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$technicianId]);
        return $r['file_id'];
    }

    /** Stop using the stored signature (the file itself is kept for the records that were signed with it). */
    public static function clearSignature(string $technicianId): void
    {
        ApDb::get()->update('ap_technicians', ['signature_file_id' => null, 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$technicianId]);
    }

    /** Attach an uploaded file (registration, certificate) to a technician. */
    public static function attachFile(string $technicianId, string $fileId, string $label): void
    {
        ApDb::get()->insert('ap_technician_files', [
            'id' => ApId::uuid(), 'technician_id' => $technicianId, 'file_id' => $fileId,
            'label' => $label, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Active and holding a registration that has not expired (valid through its expiry day, Fiji or UTC alike). */
    public static function canSign(string $technicianId, DateTimeImmutable $now): bool
    {
        $t = ApDb::get()->fetchOne('SELECT status, registration_expiry FROM ap_technicians WHERE id = ?', [$technicianId]);
        if (!$t || $t['status'] !== 'active' || empty($t['registration_expiry'])) {
            return false;
        }
        return (string)$t['registration_expiry'] >= $now->format('Y-m-d');
    }

    /** Active technicians whose registration expires from today through today + $days (inclusive). @return array<int,array<string,mixed>> */
    public static function expiringWithin(int $days, DateTimeImmutable $now): array
    {
        $from = $now->format('Y-m-d');
        $to = $now->modify('+' . $days . ' days')->format('Y-m-d');
        return ApDb::get()->fetchAll(
            "SELECT * FROM ap_technicians WHERE status = 'active' AND registration_expiry IS NOT NULL AND registration_expiry >= ? AND registration_expiry <= ? ORDER BY registration_expiry",
            [$from, $to]
        );
    }

    public static function addOfficer(string $name, string $designation): string
    {
        $id = ApId::uuid();
        ApDb::get()->insert('ap_officers', ['id' => $id, 'full_name' => $name, 'designation' => $designation, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    /** @return array<int,array<string,mixed>> active officers */
    public static function officers(): array
    {
        return ApDb::get()->fetchAll("SELECT * FROM ap_officers WHERE status = 'active' ORDER BY full_name");
    }

    private static function date(mixed $v, string $label): ?string
    {
        $v = trim((string)$v);
        if ($v === '') { return null; }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) { throw new InvalidArgumentException("$label must be a date (year-month-day)."); }
        return $v;
    }

    /** Create ($id null) or update a profile. On update, a field that is not sent is kept. @return string the technician id */
    public static function save(array $in, ?string $id): string
    {
        $db = ApDb::get();
        if ($id !== null && !$db->fetchOne('SELECT id FROM ap_technicians WHERE id = ?', [$id])) { throw new InvalidArgumentException('Unknown technician'); }
        $has = static fn (string $k): bool => $id === null || array_key_exists($k, $in);
        $row = [];
        if ($has('full_name')) { $row['full_name'] = mb_substr(trim((string)($in['full_name'] ?? '')), 0, 150); if ($row['full_name'] === '') { throw new InvalidArgumentException('Enter the technician\'s name.'); } }
        foreach (['registration_no' => 80, 'accreditation_no' => 80, 'phone' => 40] as $k => $len) { if ($has($k)) { $row[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $len); } }
        if ($has('email')) {
            $e = trim((string)($in['email'] ?? ''));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) === false) { throw new InvalidArgumentException('That email address is not valid.'); }
            $row['email'] = $e;
        }
        if ($has('registration_expiry')) { $row['registration_expiry'] = self::date($in['registration_expiry'] ?? '', 'The registration expiry'); }
        if ($has('status') && ($id !== null || isset($in['status']))) {
            $st = (string)($in['status'] ?? 'active');
            if (!in_array($st, ['active', 'inactive'], true)) { throw new InvalidArgumentException('Status must be active or inactive.'); }
            $row['status'] = $st;
        }
        if (array_key_exists('user_id', $in)) { $row['user_id'] = trim((string)$in['user_id']) ?: null; }
        $now = gmdate('Y-m-d H:i:s');
        if ($id === null) {
            $id = ApId::uuid();
            $db->insert('ap_technicians', $row + ['id' => $id, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $db->update('ap_technicians', $row + ['updated_at' => $now], 'id = ?', [$id]);
        }
        return $id;
    }

    /** Keep a licence or certificate (uploaded and compressed by ApUploads first) with the profile, with its number and expiry date. */
    public static function addDocument(string $technicianId, string $fileId, string $kind, string $label, string $docNo, string $expiresOn, string $userId): string
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_technicians WHERE id = ?', [$technicianId])) { throw new InvalidArgumentException('Unknown technician'); }
        if (!isset(self::KINDS[$kind])) { throw new InvalidArgumentException('Choose licence, certificate, registration or other.'); }
        $exp = self::date($expiresOn, 'The expiry date');
        if (!$db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$fileId])) { throw new InvalidArgumentException('The file was not uploaded correctly. Upload it again.'); }
        $id = ApId::uuid();
        $db->insert('ap_technician_files', ['id' => $id, 'technician_id' => $technicianId, 'file_id' => $fileId, 'label' => mb_substr(trim($label), 0, 100) ?: null, 'kind' => $kind,
            'doc_no' => mb_substr(trim($docNo), 0, 80) ?: null, 'expires_on' => $exp, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    /** A date as stored, or null for empty and for the zero date ("0000-00-00") that older forms saved for a blank. */
    private static function real(mixed $v): ?string
    {
        $v = trim((string)$v);
        return $v === '' || str_starts_with($v, '0000') ? null : $v;
    }

    private static function stateOf(?string $date, DateTimeImmutable $now): array
    {
        if ($date === null || $date === '') { return ['state' => 'ok', 'days' => null]; }
        $t = new DateTimeImmutable($now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), new DateTimeZone('UTC'));
        $d = (int)$t->diff(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('%r%a');
        return ['state' => $d < 0 ? 'expired' : ($d <= self::WINDOW_DAYS ? 'due_soon' : 'ok'), 'days' => $d];
    }

    /** Documents of a profile, newest first, each with its own expiry state. @return array<int,array<string,mixed>> */
    public static function documents(string $technicianId, DateTimeImmutable $now): array
    {
        $rows = ApDb::get()->fetchAll("SELECT t.id, t.file_id, t.label, t.kind, t.doc_no, t.expires_on, t.created_at, f.original_name AS file_name, f.mime, f.bytes FROM ap_technician_files t LEFT JOIN ap_files f ON f.id = t.file_id WHERE t.technician_id = ? ORDER BY t.created_at DESC, t.id", [$technicianId]);
        foreach ($rows as &$r) {
            $r['kind'] = isset(self::KINDS[(string)$r['kind']]) ? (string)$r['kind'] : 'other';
            $r['expires_on'] = self::real($r['expires_on'] ?? null);
            $st = self::stateOf($r['expires_on'], $now);
            $r['state'] = $r['expires_on'] ? $st['state'] : 'none';
            $r['days'] = $st['days'];
        }
        unset($r);
        return $rows;
    }

    /** @return array<string,int> number of documents per technician id */
    public static function fileCounts(): array
    {
        $out = [];
        foreach (ApDb::get()->fetchAll('SELECT technician_id AS i, COUNT(*) AS n FROM ap_technician_files GROUP BY technician_id') as $r) { $out[(string)$r['i']] = (int)$r['n']; }
        return $out;
    }

    /**
     * The dates that matter for one technician: the registration expiry, and for each kind of document the latest expiry (a renewed licence replaces the old one).
     * @return array<int,array{kind:string,what:string,date:string}>
     */
    private static function watched(array $t): array
    {
        $out = [];
        if (self::real($t['registration_expiry'] ?? null) !== null) { $out[] = ['kind' => 'registration', 'what' => 'Registration', 'date' => (string)self::real($t['registration_expiry'])]; }
        $latest = [];
        foreach (ApDb::get()->fetchAll("SELECT kind, expires_on FROM ap_technician_files WHERE technician_id = ? AND expires_on IS NOT NULL AND expires_on <> ''", [$t['id']]) as $r) {
            $k = isset(self::KINDS[(string)$r['kind']]) ? (string)$r['kind'] : 'other';
            if (self::real($r['expires_on']) === null) { continue; }
            if (!isset($latest[$k]) || (string)$r['expires_on'] > $latest[$k]) { $latest[$k] = (string)$r['expires_on']; }
        }
        foreach ($latest as $k => $d) { $out[] = ['kind' => $k, 'what' => self::KINDS[$k], 'date' => $d]; }
        return $out;
    }

    /** Every profile with a status badge, most urgent first, with counts for the filter chips. @return array{items:array<int,array<string,mixed>>,counts:array<string,int>,attention:int} */
    public static function view(DateTimeImmutable $now): array
    {
        $counts = ['ok' => 0, 'due_soon' => 0, 'expired' => 0, 'no_date' => 0, 'out' => 0];
        $items = ApDb::get()->fetchAll('SELECT * FROM ap_technicians ORDER BY full_name');
        $docs = self::fileCounts();
        foreach ($items as &$t) {
            $t['registration_expiry'] = self::real($t['registration_expiry'] ?? null);
            $state = 'ok'; $days = null; $reason = null; $date = null;
            if ((string)$t['status'] !== 'active') { $state = 'out'; }
            elseif (empty($t['registration_expiry'])) { $state = 'no_date'; $reason = 'registration'; }
            else {
                $rank = ['ok' => 0, 'due_soon' => 1, 'expired' => 2];
                $best = -1;
                foreach (self::watched($t) as $w) {
                    $x = self::stateOf($w['date'], $now);
                    $better = $rank[$x['state']] > $best || ($rank[$x['state']] === $best && $x['days'] < $days);
                    if ($better) { $best = $rank[$x['state']]; $state = $x['state']; $days = $x['days']; $reason = $w['kind']; $date = $w['date']; }
                }
            }
            $t['state'] = $state; $t['days'] = $days; $t['reason'] = $reason; $t['due_date'] = $date;
            $t['docs'] = $docs[(string)$t['id']] ?? 0;
            $counts[$state]++;
        }
        unset($t);
        $order = ['expired' => 0, 'no_date' => 1, 'due_soon' => 2, 'ok' => 3, 'out' => 4];
        usort($items, static fn ($a, $b) => [$order[$a['state']], $a['days'] ?? 99999, (string)$a['full_name']] <=> [$order[$b['state']], $b['days'] ?? 99999, (string)$b['full_name']]);
        return ['items' => $items, 'counts' => $counts, 'attention' => $counts['due_soon'] + $counts['expired'] + $counts['no_date']];
    }

    /**
     * Warn the office by email a month before, a week before and once a registration, licence or certificate has expired. Each step is sent once per date;
     * it is saved only after the email has gone, so a missing address or a mail failure is retried by the next check. @return int items newly warned about
     */
    public static function checkAlerts(?DateTimeImmutable $now = null): int
    {
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $today = new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC'));
        $new = []; $mark = [];
        foreach (ApDb::get()->fetchAll("SELECT * FROM ap_technicians WHERE status = 'active' ORDER BY full_name") as $t) {
            foreach (self::watched($t) as $w) {
                $days = (int)$today->diff(new DateTimeImmutable($w['date'], new DateTimeZone('UTC')))->format('%r%a');
                $stage = $days < 0 ? 'overdue' : ($days <= self::WEEK_DAYS ? 'week' : ($days <= self::WINDOW_DAYS ? 'soon' : 'none'));
                if ($stage === 'none') { continue; }
                $key = 'tech.alert.' . $t['id'] . '.' . $w['kind'];
                $prev = explode('|', (string)ApSettings::get($key, ''), 2);
                $prevRank = ($prev[0] ?? '') === $w['date'] ? (self::STAGE_RANK[$prev[1] ?? 'none'] ?? 0) : 0;
                if (self::STAGE_RANK[$stage] > $prevRank) { $new[] = ['t' => $t, 'what' => $w['what'], 'date' => $w['date'], 'days' => $days]; $mark[$key] = $w['date'] . '|' . $stage; }
            }
        }
        if (!$new) { return 0; }
        $to = ApSettings::officeEmail();
        if ($to === '') { return 0; }
        $rows = '';
        foreach ($new as $n) {
            $when = $n['days'] < 0 ? 'expired ' . abs($n['days']) . ' day' . (abs($n['days']) === 1 ? '' : 's') . ' ago' : ($n['days'] === 0 ? 'expires today' : 'expires in ' . $n['days'] . ' day' . ($n['days'] === 1 ? '' : 's'));
            $rows .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0"><strong>' . htmlspecialchars((string)$n['t']['full_name']) . '</strong></td><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . htmlspecialchars($n['what']) . '</td>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . htmlspecialchars($n['date']) . '</td><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0"><strong>' . $when . '</strong></td></tr>';
        }
        $body = '<p>Technician registrations, licences or certificates need attention.</p><table style="border-collapse:collapse"><tr><th style="text-align:left;padding:6px 10px">Technician</th><th style="text-align:left;padding:6px 10px">What</th><th style="text-align:left;padding:6px 10px">Date</th><th style="text-align:left;padding:6px 10px">When</th></tr>' . $rows . '</table>'
            . '<p>Upload the renewed document on the Technicians page. A technician whose registration has expired cannot sign certificates.</p>';
        $subject = 'All Pest: technician registration or licence alert (' . count($new) . ' item' . (count($new) === 1 ? '' : 's') . ')';
        try {
            if (self::$mailer !== null) {
                (self::$mailer)($to, $subject, $body);
            } elseif (class_exists('EmailService')) {
                $r = (new EmailService())->send($to, $subject, $body, ['source' => 'allpest']);
                if (empty($r['success'])) { return 0; }
            } else {
                return 0;
            }
        } catch (Throwable $e) {
            error_log('[allpest technician alert] ' . $e->getMessage());
            return 0;
        }
        foreach ($mark as $k => $v) { ApSettings::set($k, $v); }
        return count($new);
    }
}
