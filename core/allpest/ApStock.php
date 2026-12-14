<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';

/**
 * Methyl bromide stock ledger. Movements are append-only signed grams (receive +, consume -, adjust +/-);
 * the balance is their sum. Gas used is never refused: an overdraw is recorded and flagged for follow-up.
 */
final class ApStock
{
    private const RANK = ['ok' => 0, 'low' => 1, 'empty' => 2, 'negative' => 3];
    private const LABEL = ['low' => 'Low', 'empty' => 'Empty', 'negative' => 'Overdrawn'];

    private static $mailer = null;

    /** Test hook: replaces the email sender, called as ($to, $subject, $htmlBody). */
    public static function setMailer(?callable $m): void { self::$mailer = $m; }

    public const UNITS = ['g', 'ml'];

    public static function createLot(string $lotRef, string $description, float $mbFraction): string
    {
        if (trim($lotRef) === '') { throw new InvalidArgumentException('Lot reference is required'); }
        if ($mbFraction <= 0 || $mbFraction > 1) { throw new InvalidArgumentException('Methyl bromide fraction must be in (0, 1]'); }
        return self::insertLot(trim($lotRef), $description, $mbFraction, 'methyl_bromide', null, 'g', null);
    }

    /**
     * A pest-control chemical (spraying, misting, fogging) kept in the same book. Quantities are in the unit chosen here (g or ml);
     * the optional low level is this chemical's own warning level in that unit (without one it only warns when empty or overdrawn).
     */
    public static function createChemicalLot(string $lotRef, string $product, string $unit, ?float $lowLevel, string $description): string
    {
        if (trim($lotRef) === '') { throw new InvalidArgumentException('Lot reference is required'); }
        if (trim($product) === '') { throw new InvalidArgumentException('Enter the chemical or product name'); }
        if (!in_array($unit, self::UNITS, true)) { throw new InvalidArgumentException('Choose grams (g) or millilitres (ml)'); }
        if ($lowLevel !== null && $lowLevel < 0) { throw new InvalidArgumentException('The alert level cannot be negative'); }
        return self::insertLot(trim($lotRef), $description, 1.0, 'chemical', mb_substr(trim($product), 0, 150), $unit, $lowLevel);
    }

    private static function insertLot(string $lotRef, string $description, float $mbFraction, string $kind, ?string $product, string $unit, ?float $lowLevel): string
    {
        foreach (ApDb::get()->fetchAll('SELECT lot_ref FROM ap_stock_lots') as $l) {
            if (strcasecmp(trim((string)$l['lot_ref']), $lotRef) === 0) { throw new InvalidArgumentException('A lot with this reference already exists'); }
        }
        $id = ApId::uuid();
        ApDb::get()->insert('ap_stock_lots', ['id' => $id, 'lot_ref' => $lotRef, 'description' => $description, 'mb_fraction' => $mbFraction, 'product_kind' => $kind, 'product' => $product, 'unit' => $unit, 'low_level' => $lowLevel, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    /** Gas received into a lot; the optional note (delivery note, supplier invoice) is kept with the movement. */
    public static function receive(string $lotId, float $grams, string $userId, string $note = '', string $fileId = ''): void
    {
        self::requirePositive($grams);
        self::requireLot($lotId);
        $note = trim($note);
        if ($fileId !== '') { self::requireFile($fileId); }
        self::record($lotId, 'receive', $grams, null, $note !== '' ? mb_substr($note, 0, 500) : null, false, $userId);
        self::guarded(static function () use ($lotId): void { self::settleAlertState($lotId); });
        if ($fileId !== '') { self::attachFile($lotId, $fileId, $note !== '' ? 'Delivery ' . $note : 'Delivery', $userId); }
    }

    private static function requireFile(string $fileId): void
    {
        if (!ApDb::get()->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$fileId])) { throw new InvalidArgumentException('The file was not uploaded correctly. Upload it again.'); }
    }

    /** Keep a purchase document (invoice, delivery note) with the lot. The file itself is uploaded and compressed by ApUploads first. */
    public static function attachFile(string $lotId, string $fileId, string $label, string $userId): void
    {
        self::requireLot($lotId);
        self::requireFile($fileId);
        ApDb::get()->insert('ap_stock_files', ['id' => ApId::uuid(), 'lot_id' => $lotId, 'file_id' => $fileId, 'label' => mb_substr(trim($label), 0, 150) ?: null, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** @return array<int,array<string,mixed>> documents of a lot, newest first */
    public static function files(string $lotId): array
    {
        return ApDb::get()->fetchAll('SELECT s.id, s.file_id, s.label, s.created_at, f.original_name AS file_name, f.mime, f.bytes FROM ap_stock_files s LEFT JOIN ap_files f ON f.id = s.file_id WHERE s.lot_id = ? ORDER BY s.created_at DESC, s.id', [$lotId]);
    }

    /** @return array<string,int> number of documents per lot id */
    public static function fileCounts(): array
    {
        $out = [];
        foreach (ApDb::get()->fetchAll('SELECT lot_id, COUNT(*) AS n FROM ap_stock_files GROUP BY lot_id') as $r) { $out[(string)$r['lot_id']] = (int)$r['n']; }
        return $out;
    }

    public static function consume(string $lotId, string $treatmentId, float $grams, string $userId): void
    {
        self::requirePositive($grams);
        $discrepancy = self::balance($lotId) < $grams;
        self::record($lotId, 'consume', -$grams, $treatmentId, null, $discrepancy, $userId);
        self::guarded(static function (): void { self::checkAlerts(); });
    }

    /** Chemical used on a pest-control job. Like gas, an overdraw is recorded and flagged, never refused. */
    public static function consumeForJob(string $lotId, string $jobId, float $qty, string $userId): void
    {
        self::requirePositive($qty);
        $lot = ApDb::get()->fetchOne('SELECT id, product_kind FROM ap_stock_lots WHERE id = ?', [$lotId]);
        if (!$lot) { throw new InvalidArgumentException('Unknown lot'); }
        if ((string)$lot['product_kind'] !== 'chemical') { throw new InvalidArgumentException('Methyl bromide is used on a fumigation record, not on a job'); }
        $discrepancy = self::balance($lotId) < $qty;
        self::record($lotId, 'consume', -$qty, null, null, $discrepancy, $userId, $jobId);
        self::guarded(static function (): void { self::checkAlerts(); });
    }

    /** Change a lot's own alert level (null clears it: gas then follows the install-wide level, a chemical only warns when empty). */
    public static function setLowLevel(string $lotId, ?float $level): void
    {
        if ($level !== null && $level < 0) { throw new InvalidArgumentException('The alert level cannot be negative'); }
        self::requireLot($lotId);
        ApDb::get()->update('ap_stock_lots', ['low_level' => $level], 'id = ?', [$lotId]);
    }

    /** Chemicals taken from stock on one job. @return array<int,array<string,mixed>> */
    public static function jobUse(string $jobId): array
    {
        return ApDb::get()->fetchAll("SELECT m.lot_id, l.lot_ref, l.product, l.unit, -m.grams AS qty, m.discrepancy, m.created_at FROM ap_stock_movements m JOIN ap_stock_lots l ON l.id = m.lot_id WHERE m.job_id = ? AND m.kind = 'consume' ORDER BY m.created_at, m.id", [$jobId]);
    }

    /** Signed correction (leak, count difference); the reason is mandatory. */
    public static function adjust(string $lotId, float $grams, string $reason, string $userId): void
    {
        if (trim($reason) === '') { throw new InvalidArgumentException('A reason is required for a stock adjustment'); }
        if ($grams == 0.0) { throw new InvalidArgumentException('Adjustment must not be zero'); }
        self::requireLot($lotId);
        self::record($lotId, 'adjust', $grams, null, $reason, false, $userId);
        self::guarded(static function (): void { self::checkAlerts(); });
    }

    public static function balance(string $lotId): float
    {
        $r = ApDb::get()->fetchOne('SELECT COALESCE(SUM(grams), 0) AS b FROM ap_stock_movements WHERE lot_id = ?', [$lotId]);
        return (float)($r['b'] ?? 0);
    }

    /** Lots whose balance is below the threshold. @return array<int,array{lot_id:string,lot_ref:string,balance:float}> */
    public static function lowStock(float $thresholdGrams): array
    {
        $out = [];
        foreach (ApDb::get()->fetchAll("SELECT id, lot_ref FROM ap_stock_lots WHERE product_kind = 'methyl_bromide' ORDER BY lot_ref") as $lot) {
            $b = self::balance((string)$lot['id']);
            if ($b < $thresholdGrams) {
                $out[] = ['lot_id' => $lot['id'], 'lot_ref' => $lot['lot_ref'], 'balance' => $b];
            }
        }
        return $out;
    }

    /** Gas consumed from $from to $to inclusive (UTC). @return array{total_g:float,lots:array<int,array<string,mixed>>} */
    public static function usageReport(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $rows = ApDb::get()->fetchAll(
            "SELECT m.lot_id, l.lot_ref, -SUM(m.grams) AS grams FROM ap_stock_movements m LEFT JOIN ap_stock_lots l ON l.id = m.lot_id
             WHERE m.kind = 'consume' AND l.product_kind = 'methyl_bromide' AND m.created_at >= ? AND m.created_at <= ? GROUP BY m.lot_id, l.lot_ref ORDER BY l.lot_ref",
            [$from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]
        );
        $total = 0.0;
        foreach ($rows as &$r) { $r['grams'] = (float)$r['grams']; $total += $r['grams']; }
        return ['total_g' => $total, 'lots' => $rows];
    }

    /**
     * One row per lot for the stock screen, with what came in, went out and was corrected, and a status:
     * ok, low (below the threshold), empty, or negative (more gas used than received). Totals sit beside the rows.
     * @return array{lots:array<int,array<string,mixed>>,totals:array<string,mixed>}
     */
    public static function summary(float $lowThresholdG, ?DateTimeImmutable $usedSince = null, string $kind = ''): array
    {
        $db = ApDb::get();
        $since = ($usedSince ?? new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $kindSql = in_array($kind, ['methyl_bromide', 'chemical'], true) ? " WHERE l.product_kind = '" . $kind . "'" : '';
        $lots = $db->fetchAll("SELECT l.id, l.lot_ref, l.description, l.mb_fraction, l.product_kind, l.product, l.unit, l.low_level,
                COALESCE(SUM(CASE WHEN m.kind = 'receive' THEN m.grams ELSE 0 END), 0) AS received_g,
                COALESCE(SUM(CASE WHEN m.kind = 'consume' THEN -m.grams ELSE 0 END), 0) AS consumed_g,
                COALESCE(SUM(CASE WHEN m.kind = 'adjust' THEN m.grams ELSE 0 END), 0) AS adjusted_g,
                COALESCE(SUM(m.grams), 0) AS balance_g,
                COALESCE(SUM(CASE WHEN m.discrepancy = 1 THEN 1 ELSE 0 END), 0) AS discrepancies,
                MAX(m.created_at) AS last_movement_at
            FROM ap_stock_lots l LEFT JOIN ap_stock_movements m ON m.lot_id = l.id" . $kindSql . " GROUP BY l.id, l.lot_ref, l.description, l.mb_fraction, l.product_kind, l.product, l.unit, l.low_level ORDER BY l.lot_ref");
        $tot = ['lots' => count($lots), 'balance_g' => 0.0, 'attention' => 0, 'used_g' => 0.0];
        $docs = self::fileCounts();
        foreach ($lots as &$l) {
            foreach (['received_g', 'consumed_g', 'adjusted_g', 'balance_g'] as $k) { $l[$k] = (float)$l[$k]; }
            $l['discrepancies'] = (int)$l['discrepancies'];
            $b = $l['balance_g'];
            // gas lots without their own level use the install-wide one; a chemical without a level only warns when empty or overdrawn
            $level = $l['low_level'] !== null ? (float)$l['low_level'] : ($l['product_kind'] === 'methyl_bromide' ? $lowThresholdG : null);
            $l['low_level'] = $level;
            $l['docs'] = $docs[(string)$l['id']] ?? 0;
            $l['status'] = $b < 0 ? 'negative' : ($b == 0.0 ? 'empty' : ($level !== null && $b < $level ? 'low' : 'ok'));
            $tot['balance_g'] += $b;
            if ($l['status'] !== 'ok') { $tot['attention']++; }
        }
        unset($l);
        $u = $db->fetchOne("SELECT COALESCE(-SUM(m.grams), 0) AS g FROM ap_stock_movements m JOIN ap_stock_lots l ON l.id = m.lot_id WHERE m.kind = 'consume' AND m.created_at >= ?" . ($kindSql !== '' ? ' AND l.product_kind = \'' . $kind . '\'' : ''), [$since]);
        $tot['used_g'] = (float)($u['g'] ?? 0);
        return ['lots' => $lots, 'totals' => $tot];
    }

    /**
     * The newest movements of one lot, each with the balance the lot held after it and, for gas used, the record it went on.
     * @return array<int,array<string,mixed>>
     */
    public static function history(string $lotId, int $limit = 50): array
    {
        $rows = ApDb::get()->fetchAll('SELECT m.id, m.kind, m.grams, m.reason, m.discrepancy, m.created_at, t.rof_no, j.job_no FROM ap_stock_movements m LEFT JOIN ap_treatments t ON t.id = m.treatment_id LEFT JOIN ap_jobs j ON j.id = m.job_id WHERE m.lot_id = ? ORDER BY m.created_at ASC, CASE m.kind WHEN \'receive\' THEN 0 WHEN \'adjust\' THEN 1 ELSE 2 END, m.id', [$lotId]);
        $run = 0.0;
        foreach ($rows as &$r) { $run += (float)$r['grams']; $r['balance_after'] = $run; $r['discrepancy'] = (int)$r['discrepancy']; }
        unset($r);
        return array_slice(array_reverse($rows), 0, max(1, min(500, $limit)));
    }

    /** The address that is warned: the company office email, or the staff email when that is not set. */
    public static function alertRecipient(): string { return ApSettings::officeEmail(); }

    /**
     * Warn the office by email about lots that have just become low, empty or overdrawn (or got worse). A lot is warned about once per step down:
     * it is warned again only after it was topped up to a healthy level, or when it falls to a worse status. The state is saved only once the email has gone,
     * so a missing address or a mail failure is retried by the next check (the daily job). @return int lots newly warned about
     */
    public static function checkAlerts(?DateTimeImmutable $now = null): int
    {
        $low = (float)ApSettings::get('stock.low_threshold_g', '7000');
        $lots = self::summary($low)['lots'];
        $new = []; $attention = [];
        foreach ($lots as $l) {
            $key = 'stock.alert.' . $l['id'];
            $prev = (string)ApSettings::get($key, 'ok');
            $st = (string)$l['status'];
            if ($st === 'ok') { if ($prev !== 'ok') { ApSettings::set($key, 'ok'); } continue; }
            $attention[] = $l;
            if ((self::RANK[$st] ?? 0) > (self::RANK[$prev] ?? 0)) { $new[] = $l; }
            elseif ($prev !== $st) { ApSettings::set($key, $st); }   // got better but still not healthy: note it, say nothing
        }
        if (!$new) { return 0; }
        $to = self::alertRecipient();
        if ($to === '') { return 0; }
        $qty = static function (array $l, float $v): string {
            $unit = (string)$l['unit'];
            return number_format($v, 0) . ' ' . $unit . '<br>' . number_format($v / 1000, 1) . ' ' . ($unit === 'ml' ? 'L' : 'kg');
        };
        $row = static fn (array $l, bool $isNew): string => '<tr><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0"><strong>' . htmlspecialchars((string)$l['lot_ref']) . '</strong>'
            . ($l['product_kind'] === 'chemical' && (string)$l['product'] !== '' ? '<br>' . htmlspecialchars((string)$l['product']) : ((string)$l['description'] !== '' ? '<br>' . htmlspecialchars((string)$l['description']) : '')) . '</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right">' . $qty($l, (float)$l['balance_g']) . '</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right">' . ($l['low_level'] !== null ? number_format((float)$l['low_level'], 0) . ' ' . $l['unit'] : 'none set') . '</td>'
            . '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' . self::LABEL[$l['status']] . ($isNew ? ' (new)' : '') . '</td></tr>';
        $newIds = array_column($new, 'id');
        $rows = '';
        foreach ($attention as $l) { $rows .= $row($l, in_array($l['id'], $newIds, true)); }
        $body = '<p>Stock needs attention.</p>'
            . '<table style="border-collapse:collapse"><tr><th style="text-align:left;padding:6px 10px">Lot</th><th style="text-align:right;padding:6px 10px">Balance</th><th style="text-align:right;padding:6px 10px">Alert level</th><th style="text-align:left;padding:6px 10px">Status</th></tr>' . $rows . '</table>'
            . '<p>Receive a new delivery on the Stock page, or correct the balance with Adjust if a count shows it is wrong.</p>';
        $subject = 'All Pest: low stock (' . count($attention) . ' lot' . (count($attention) === 1 ? '' : 's') . ' need attention)';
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
            error_log('[allpest stock alert] ' . $e->getMessage());
            return 0;
        }
        foreach ($new as $l) { ApSettings::set('stock.alert.' . $l['id'], (string)$l['status']); }
        return count($new);
    }

    /** After gas is received into a healthy lot, forget an old warning so the next drop is reported. */
    private static function settleAlertState(string $lotId): void
    {
        if (self::balance($lotId) >= (float)ApSettings::get('stock.low_threshold_g', '7000') && ApSettings::get('stock.alert.' . $lotId, 'ok') !== 'ok') { ApSettings::set('stock.alert.' . $lotId, 'ok'); }
    }

    /** A warning email must never stop the movement it follows. */
    private static function guarded(callable $f): void
    {
        try { $f(); } catch (Throwable $e) { error_log('[allpest stock alert] ' . $e->getMessage()); }
    }

    private static function requireLot(string $lotId): void
    {
        if (!ApDb::get()->fetchOne('SELECT id FROM ap_stock_lots WHERE id = ?', [$lotId])) { throw new InvalidArgumentException('Unknown lot'); }
    }

    private static function requirePositive(float $grams): void
    {
        if ($grams <= 0) { throw new InvalidArgumentException('Grams must be greater than 0'); }
    }

    private static function record(string $lotId, string $kind, float $signedGrams, ?string $treatmentId, ?string $reason, bool $discrepancy, string $userId, ?string $jobId = null): void
    {
        ApDb::get()->insert('ap_stock_movements', [
            'id' => ApId::uuid(), 'lot_id' => $lotId, 'kind' => $kind, 'grams' => $signedGrams, 'treatment_id' => $treatmentId, 'job_id' => $jobId,
            'reason' => $reason, 'discrepancy' => $discrepancy ? 1 : 0, 'user_id' => $userId, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
