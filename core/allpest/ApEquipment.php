<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';

/** Fumigation equipment inventory: what a technician may select, calibration records with their certificates, status from the due and expiry dates, and the audit/discard/replace/repair log. */
final class ApEquipment
{
    private const STATUS_AFTER = ['discard' => 'discarded', 'replace' => 'replaced', 'repair' => 'in_repair'];
    public const WINDOW_DAYS = 30;
    public const WEEK_DAYS = 7;
    private const STAGE_RANK = ['none' => 0, 'soon' => 1, 'week' => 2, 'overdue' => 3];
    private static $mailer = null;

    /** Test hook: replaces the email sender, called as ($to, $subject, $htmlBody). */
    public static function setMailer(?callable $m): void { self::$mailer = $m; }

    /** In-service items whose audit/calibration is not overdue and which have not expired. @return array<int,array<string,mixed>> */
    public static function selectable(DateTimeImmutable $now): array
    {
        $today = $now->format('Y-m-d');
        $out = [];
        foreach (ApDb::get()->fetchAll("SELECT * FROM ap_equipment WHERE status = 'in_service' ORDER BY kind, name") as $e) {
            if (!empty($e['next_audit_due']) && (string)$e['next_audit_due'] < $today) { continue; }
            if (!empty($e['expiry_date']) && (string)$e['expiry_date'] < $today) { continue; }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Log an event and apply its status change. Rows are never deleted. An audit also returns an item from repair to service
     * and, when $nextAuditDue (Y-m-d) is given, moves the due date.
     */
    public static function logEvent(string $equipmentId, string $kind, string $note, string $userId, ?string $nextAuditDue = null): void
    {
        if (!in_array($kind, ['audit', 'discard', 'replace', 'repair'], true)) {
            throw new InvalidArgumentException("Unknown equipment event '$kind'");
        }
        $db = ApDb::get();
        $item = $db->fetchOne('SELECT status FROM ap_equipment WHERE id = ?', [$equipmentId]);
        if (!$item) {
            throw new InvalidArgumentException('Unknown equipment');
        }
        $db->insert('ap_equipment_log', [
            'id' => ApId::uuid(), 'equipment_id' => $equipmentId, 'kind' => $kind, 'note' => $note,
            'user_id' => $userId, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $set = ['updated_at' => gmdate('Y-m-d H:i:s')];
        if (isset(self::STATUS_AFTER[$kind])) {
            $set['status'] = self::STATUS_AFTER[$kind];
        } elseif ($item['status'] === 'in_repair') {
            $set['status'] = 'in_service';
        }
        if ($kind === 'audit' && $nextAuditDue !== null) {
            $set['next_audit_due'] = $nextAuditDue;
        }
        $db->update('ap_equipment', $set, 'id = ?', [$equipmentId]);
    }

    /** Last four characters of the serial number, as printed on the certificate. */
    public static function serialLast4(string $equipmentId): string
    {
        $row = ApDb::get()->fetchOne('SELECT serial_no FROM ap_equipment WHERE id = ?', [$equipmentId]);
        return $row ? substr((string)$row['serial_no'], -4) : '';
    }

    private static function date(mixed $v, string $label): ?string
    {
        $v = trim((string)$v);
        if ($v === '') { return null; }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) { throw new InvalidArgumentException("$label must be a date (year-month-day)."); }
        return $v;
    }

    private static function addMonths(string $ymd, int $months): string
    {
        $d = new DateTimeImmutable($ymd, new DateTimeZone('UTC'));
        $first = $d->modify('first day of this month')->modify('+' . $months . ' months');
        return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), min((int)$d->format('j'), (int)$first->format('t')))->format('Y-m-d');
    }

    /** Create ($id null) or update an item. On update, a field that is not given is left as it is. @return string the item id */
    public static function save(array $in, ?string $id): string
    {
        $db = ApDb::get();
        if ($id !== null && !$db->fetchOne('SELECT id FROM ap_equipment WHERE id = ?', [$id])) { throw new InvalidArgumentException('Unknown equipment'); }
        $has = static fn (string $k): bool => $id === null || array_key_exists($k, $in);
        $row = [];
        if ($has('kind')) { $row['kind'] = mb_substr(trim((string)($in['kind'] ?? '')), 0, 40); if ($row['kind'] === '') { throw new InvalidArgumentException('Choose or type the kind of equipment.'); } }
        if ($has('name')) { $row['name'] = mb_substr(trim((string)($in['name'] ?? '')), 0, 150); if ($row['name'] === '') { throw new InvalidArgumentException('Enter a name for the equipment.'); } }
        foreach (['serial_no' => 100, 'make_model' => 150, 'location' => 150] as $k => $len) { if ($has($k)) { $row[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $len); } }
        if ($has('notes')) { $row['notes'] = trim((string)($in['notes'] ?? '')) ?: null; }
        if ($has('next_audit_due')) { $row['next_audit_due'] = self::date($in['next_audit_due'] ?? '', 'The calibration due date'); }
        if ($has('expiry_date')) { $row['expiry_date'] = self::date($in['expiry_date'] ?? '', 'The expiry date'); }
        if ($has('calibration_interval_months')) {
            $n = trim((string)($in['calibration_interval_months'] ?? ''));
            if ($n !== '' && (!ctype_digit($n) || (int)$n < 1 || (int)$n > 120)) { throw new InvalidArgumentException('The calibration interval must be 1 to 120 months.'); }
            $row['calibration_interval_months'] = $n === '' ? null : (int)$n;
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($id === null) {
            $id = ApId::uuid();
            $db->insert('ap_equipment', $row + ['id' => $id, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $db->update('ap_equipment', $row + ['updated_at' => $now], 'id = ?', [$id]);
        }
        return $id;
    }

    /**
     * Record a calibration (or audit) with its certificate file. A pass or adjustment moves the due date on (the date given, else the item's interval after the
     * calibration date) and brings an item back from repair; a fail takes it out of service and leaves the due date alone. Everything is checked before anything is written.
     * @param array<string,mixed> $in done_on, result (pass|fail|adjusted), next_due, provider, certificate_no, note, file_id
     * @return string the record id
     */
    public static function recordCalibration(string $equipmentId, array $in, string $userId, ?DateTimeImmutable $now = null): string
    {
        $db = ApDb::get();
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $item = $db->fetchOne('SELECT * FROM ap_equipment WHERE id = ?', [$equipmentId]);
        if (!$item) { throw new InvalidArgumentException('Unknown equipment'); }
        $done = self::date($in['done_on'] ?? '', 'The calibration date');
        if ($done === null) { throw new InvalidArgumentException('Enter the date the calibration was done.'); }
        if ($done > $now->format('Y-m-d')) { throw new InvalidArgumentException('The calibration date cannot be in the future.'); }
        $result = (string)($in['result'] ?? 'pass');
        if (!in_array($result, ['pass', 'fail', 'adjusted'], true)) { throw new InvalidArgumentException('Choose pass, adjusted or fail.'); }
        $next = self::date($in['next_due'] ?? '', 'The next due date');
        if ($next !== null && $next <= $done) { throw new InvalidArgumentException('The next due date must be after the calibration date.'); }
        if ($next === null && (int)($item['calibration_interval_months'] ?? 0) > 0) { $next = self::addMonths($done, (int)$item['calibration_interval_months']); }
        $file = trim((string)($in['file_id'] ?? ''));
        if ($file !== '' && !$db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$file])) { throw new InvalidArgumentException('The certificate file was not uploaded correctly. Upload it again.'); }
        $id = ApId::uuid();
        $note = trim((string)($in['note'] ?? ''));
        $db->insert('ap_equipment_records', ['id' => $id, 'equipment_id' => $equipmentId, 'kind' => 'calibration', 'done_on' => $done, 'next_due' => $next, 'provider' => mb_substr(trim((string)($in['provider'] ?? '')), 0, 150) ?: null,
            'certificate_no' => mb_substr(trim((string)($in['certificate_no'] ?? '')), 0, 80) ?: null, 'result' => $result, 'note' => $note ?: null, 'file_id' => $file ?: null, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $label = 'Calibration ' . $done . ': ' . $result . ($note !== '' ? '. ' . $note : '');
        if ($result === 'fail') {
            self::logEvent($equipmentId, 'repair', $label, $userId);
        } else {
            self::logEvent($equipmentId, 'audit', $label, $userId, $next);
            if (empty($item['last_calibrated_on']) || (string)$item['last_calibrated_on'] < $done) { $db->update('ap_equipment', ['last_calibrated_on' => $done], 'id = ?', [$equipmentId]); }
        }
        return $id;
    }

    /** Calibration records of one item, newest first, each with the certificate file if one was uploaded. @return array<int,array<string,mixed>> */
    public static function records(string $equipmentId): array
    {
        return ApDb::get()->fetchAll('SELECT r.id, r.kind, r.done_on, r.next_due, r.provider, r.certificate_no, r.result, r.note, r.file_id, f.original_name AS file_name, r.created_at FROM ap_equipment_records r LEFT JOIN ap_files f ON f.id = r.file_id WHERE r.equipment_id = ? ORDER BY r.done_on DESC, r.created_at DESC', [$equipmentId]);
    }

    private static function daysUntil(string $ymd, DateTimeImmutable $now): int
    {
        $t = new DateTimeImmutable($now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), new DateTimeZone('UTC'));
        return (int)$t->diff(new DateTimeImmutable($ymd, new DateTimeZone('UTC')))->format('%r%a');
    }

    /**
     * Where an item stands: out (not in service), expired, overdue (calibration date passed), due_soon (calibration or expiry within 30 days), no_date (nothing set) or ok.
     * @return array{state:string,days:?int,reason:?string,date:?string}
     */
    public static function statusOf(array $item, DateTimeImmutable $now): array
    {
        if ((string)($item['status'] ?? 'in_service') !== 'in_service') { return ['state' => 'out', 'days' => null, 'reason' => null, 'date' => null]; }
        $cal = !empty($item['next_audit_due']) ? (string)$item['next_audit_due'] : null;
        $exp = !empty($item['expiry_date']) ? (string)$item['expiry_date'] : null;
        $dc = $cal !== null ? self::daysUntil($cal, $now) : null;
        $de = $exp !== null ? self::daysUntil($exp, $now) : null;
        if ($de !== null && $de < 0) { return ['state' => 'expired', 'days' => $de, 'reason' => 'expiry', 'date' => $exp]; }
        if ($dc !== null && $dc < 0) { return ['state' => 'overdue', 'days' => $dc, 'reason' => 'calibration', 'date' => $cal]; }
        if ($dc === null && $de === null) { return ['state' => 'no_date', 'days' => null, 'reason' => null, 'date' => null]; }
        $useExp = $de !== null && ($dc === null || $de < $dc);
        $days = $useExp ? $de : $dc;
        return ['state' => $days <= self::WINDOW_DAYS ? 'due_soon' : 'ok', 'days' => $days, 'reason' => $useExp ? 'expiry' : 'calibration', 'date' => $useExp ? $exp : $cal];
    }

    /** Every item with its status and number of calibration records, most urgent first, with counts for the filter chips. @return array{items:array<int,array<string,mixed>>,counts:array<string,int>,attention:int} */
    public static function view(DateTimeImmutable $now): array
    {
        $counts = ['ok' => 0, 'due_soon' => 0, 'overdue' => 0, 'expired' => 0, 'out' => 0, 'no_date' => 0];
        $items = ApDb::get()->fetchAll('SELECT e.*, (SELECT COUNT(*) FROM ap_equipment_records r WHERE r.equipment_id = e.id) AS records FROM ap_equipment e ORDER BY e.kind, e.name');
        $docs = self::fileCounts();
        foreach ($items as &$i) {
            $st = self::statusOf($i, $now);
            $i = $i + ['state' => $st['state'], 'days' => $st['days'], 'reason' => $st['reason'], 'due_date' => $st['date']];
            $i['records'] = (int)$i['records'];
            $i['docs'] = $docs[(string)$i['id']] ?? 0;
            $counts[$st['state']]++;
        }
        unset($i);
        $rank = ['expired' => 0, 'overdue' => 1, 'due_soon' => 2, 'no_date' => 3, 'ok' => 4, 'out' => 5];
        usort($items, static fn ($a, $b) => [$rank[$a['state']], $a['days'] ?? 99999, (string)$a['name']] <=> [$rank[$b['state']], $b['days'] ?? 99999, (string)$b['name']]);
        return ['items' => $items, 'counts' => $counts, 'attention' => $counts['due_soon'] + $counts['overdue'] + $counts['expired']];
    }

    /**
     * Warn the office by email: a month before a calibration or expiry date, a week before, and once it has passed. Each step is sent once per date
     * (a new date, after a calibration, starts again). The step is saved only after the email has gone, so a missing address or a mail failure is retried
     * by the next check. @return int items newly warned about
     */
    public static function checkAlerts(?DateTimeImmutable $now = null): int
    {
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $new = []; $mark = [];
        foreach (ApDb::get()->fetchAll("SELECT * FROM ap_equipment WHERE status = 'in_service' ORDER BY kind, name") as $e) {
            foreach (['cal' => ['next_audit_due', 'Calibration due'], 'exp' => ['expiry_date', 'Expires']] as $k => [$col, $what]) {
                $date = (string)($e[$col] ?? '');
                if ($date === '') { continue; }
                $days = self::daysUntil($date, $now);
                $stage = $days < 0 ? 'overdue' : ($days <= self::WEEK_DAYS ? 'week' : ($days <= self::WINDOW_DAYS ? 'soon' : 'none'));
                if ($stage === 'none') { continue; }
                $key = 'equip.alert.' . $e['id'] . '.' . $k;
                $prev = explode('|', (string)ApSettings::get($key, ''), 2);
                $prevRank = ($prev[0] ?? '') === $date ? (self::STAGE_RANK[$prev[1] ?? 'none'] ?? 0) : 0;
                if (self::STAGE_RANK[$stage] > $prevRank) { $new[] = ['item' => $e, 'what' => $what, 'date' => $date, 'days' => $days, 'stage' => $stage]; $mark[$key] = $date . '|' . $stage; }
            }
        }
        if (!$new) { return 0; }
        $to = ApSettings::officeEmail();
        if ($to === '') { return 0; }
        $rows = '';
        foreach ($new as $n) {
            $when = $n['days'] < 0 ? abs($n['days']) . ' day' . (abs($n['days']) === 1 ? '' : 's') . ' overdue' : ($n['days'] === 0 ? 'today' : 'in ' . $n['days'] . ' day' . ($n['days'] === 1 ? '' : 's'));
            $rows .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0"><strong>' . htmlspecialchars((string)$n['item']['name']) . '</strong><br>' . htmlspecialchars((string)$n['item']['kind'] . ((string)$n['item']['serial_no'] !== '' ? ', serial ' . $n['item']['serial_no'] : '')) . '</td>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . $n['what'] . '</td><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . htmlspecialchars($n['date']) . '</td>'
                . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0"><strong>' . $when . '</strong></td></tr>';
        }
        $body = '<p>Equipment needs attention.</p><table style="border-collapse:collapse"><tr><th style="text-align:left;padding:6px 10px">Equipment</th><th style="text-align:left;padding:6px 10px">What</th><th style="text-align:left;padding:6px 10px">Date</th><th style="text-align:left;padding:6px 10px">When</th></tr>' . $rows . '</table>'
            . '<p>Calibrate it and upload the certificate on the Equipment page. Equipment past its calibration or expiry date cannot be picked for a treatment.</p>';
        $subject = 'All Pest: equipment calibration or expiry alert (' . count($new) . ' item' . (count($new) === 1 ? '' : 's') . ')';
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
            error_log('[allpest equipment alert] ' . $e->getMessage());
            return 0;
        }
        foreach ($mark as $k => $v) { ApSettings::set($k, $v); }
        return count($new);
    }

    /** Keep a document (calibration certificate, manual) with an item. The file is uploaded and compressed by ApUploads first. */
    public static function attachFile(string $equipmentId, string $fileId, string $label, string $userId): void
    {
        $db = ApDb::get();
        if (!$db->fetchOne('SELECT id FROM ap_equipment WHERE id = ?', [$equipmentId])) { throw new InvalidArgumentException('Unknown equipment'); }
        if (!$db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$fileId])) { throw new InvalidArgumentException('The file was not uploaded correctly. Upload it again.'); }
        $db->insert('ap_equipment_files', ['id' => ApId::uuid(), 'equipment_id' => $equipmentId, 'file_id' => $fileId, 'label' => mb_substr(trim($label), 0, 150) ?: null, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** Every document of an item: files uploaded to it and the certificates saved with calibration records, newest first. @return array<int,array<string,mixed>> */
    public static function documents(string $equipmentId): array
    {
        $db = ApDb::get();
        $out = [];
        foreach ($db->fetchAll('SELECT e.file_id, e.label, e.created_at, f.original_name AS file_name, f.mime, f.bytes FROM ap_equipment_files e LEFT JOIN ap_files f ON f.id = e.file_id WHERE e.equipment_id = ?', [$equipmentId]) as $r) {
            $out[] = ['file_id' => $r['file_id'], 'label' => (string)($r['label'] ?: $r['file_name']), 'source' => 'upload', 'created_at' => $r['created_at'], 'file_name' => $r['file_name'], 'mime' => $r['mime'], 'bytes' => $r['bytes']];
        }
        foreach ($db->fetchAll("SELECT r.file_id, r.done_on, r.certificate_no, r.created_at, f.original_name AS file_name, f.mime, f.bytes FROM ap_equipment_records r LEFT JOIN ap_files f ON f.id = r.file_id WHERE r.equipment_id = ? AND r.file_id IS NOT NULL AND r.file_id <> ''", [$equipmentId]) as $r) {
            $out[] = ['file_id' => $r['file_id'], 'label' => 'Calibration ' . $r['done_on'] . ($r['certificate_no'] ? ', certificate ' . $r['certificate_no'] : ''), 'source' => 'calibration', 'created_at' => $r['created_at'], 'file_name' => $r['file_name'], 'mime' => $r['mime'], 'bytes' => $r['bytes']];
        }
        usort($out, static fn ($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
        return $out;
    }

    /** @return array<string,int> number of documents per item id */
    public static function fileCounts(): array
    {
        $out = [];
        $db = ApDb::get();
        foreach ($db->fetchAll('SELECT equipment_id AS i, COUNT(*) AS n FROM ap_equipment_files GROUP BY equipment_id') as $r) { $out[(string)$r['i']] = (int)$r['n']; }
        foreach ($db->fetchAll("SELECT equipment_id AS i, COUNT(*) AS n FROM ap_equipment_records WHERE file_id IS NOT NULL AND file_id <> '' GROUP BY equipment_id") as $r) { $out[(string)$r['i']] = ($out[(string)$r['i']] ?? 0) + (int)$r['n']; }
        return $out;
    }
}
