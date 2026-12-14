<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';

/**
 * Methyl bromide stock ledger. Movements are append-only signed grams (receive +, consume -, adjust +/-);
 * the balance is their sum. Gas used is never refused: an overdraw is recorded and flagged for follow-up.
 */
final class ApStock
{
    public static function createLot(string $lotRef, string $description, float $mbFraction): string
    {
        if (trim($lotRef) === '') { throw new InvalidArgumentException('Lot reference is required'); }
        if ($mbFraction <= 0 || $mbFraction > 1) { throw new InvalidArgumentException('Methyl bromide fraction must be in (0, 1]'); }
        $lotRef = trim($lotRef);
        foreach (ApDb::get()->fetchAll('SELECT lot_ref FROM ap_stock_lots') as $l) {
            if (strcasecmp(trim((string)$l['lot_ref']), $lotRef) === 0) { throw new InvalidArgumentException('A lot with this reference already exists'); }
        }
        $id = ApId::uuid();
        ApDb::get()->insert('ap_stock_lots', ['id' => $id, 'lot_ref' => $lotRef, 'description' => $description, 'mb_fraction' => $mbFraction, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    /** Gas received into a lot; the optional note (delivery note, supplier invoice) is kept with the movement. */
    public static function receive(string $lotId, float $grams, string $userId, string $note = ''): void
    {
        self::requirePositive($grams);
        self::requireLot($lotId);
        $note = trim($note);
        self::record($lotId, 'receive', $grams, null, $note !== '' ? mb_substr($note, 0, 500) : null, false, $userId);
    }

    public static function consume(string $lotId, string $treatmentId, float $grams, string $userId): void
    {
        self::requirePositive($grams);
        $discrepancy = self::balance($lotId) < $grams;
        self::record($lotId, 'consume', -$grams, $treatmentId, null, $discrepancy, $userId);
    }

    /** Signed correction (leak, count difference); the reason is mandatory. */
    public static function adjust(string $lotId, float $grams, string $reason, string $userId): void
    {
        if (trim($reason) === '') { throw new InvalidArgumentException('A reason is required for a stock adjustment'); }
        if ($grams == 0.0) { throw new InvalidArgumentException('Adjustment must not be zero'); }
        self::requireLot($lotId);
        self::record($lotId, 'adjust', $grams, null, $reason, false, $userId);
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
        foreach (ApDb::get()->fetchAll('SELECT id, lot_ref FROM ap_stock_lots ORDER BY lot_ref') as $lot) {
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
             WHERE m.kind = 'consume' AND m.created_at >= ? AND m.created_at <= ? GROUP BY m.lot_id, l.lot_ref ORDER BY l.lot_ref",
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
    public static function summary(float $lowThresholdG, ?DateTimeImmutable $usedSince = null): array
    {
        $db = ApDb::get();
        $since = ($usedSince ?? new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $lots = $db->fetchAll("SELECT l.id, l.lot_ref, l.description, l.mb_fraction,
                COALESCE(SUM(CASE WHEN m.kind = 'receive' THEN m.grams ELSE 0 END), 0) AS received_g,
                COALESCE(SUM(CASE WHEN m.kind = 'consume' THEN -m.grams ELSE 0 END), 0) AS consumed_g,
                COALESCE(SUM(CASE WHEN m.kind = 'adjust' THEN m.grams ELSE 0 END), 0) AS adjusted_g,
                COALESCE(SUM(m.grams), 0) AS balance_g,
                COALESCE(SUM(CASE WHEN m.discrepancy = 1 THEN 1 ELSE 0 END), 0) AS discrepancies,
                MAX(m.created_at) AS last_movement_at
            FROM ap_stock_lots l LEFT JOIN ap_stock_movements m ON m.lot_id = l.id GROUP BY l.id, l.lot_ref, l.description, l.mb_fraction ORDER BY l.lot_ref");
        $tot = ['lots' => count($lots), 'balance_g' => 0.0, 'attention' => 0, 'used_g' => 0.0];
        foreach ($lots as &$l) {
            foreach (['received_g', 'consumed_g', 'adjusted_g', 'balance_g'] as $k) { $l[$k] = (float)$l[$k]; }
            $l['discrepancies'] = (int)$l['discrepancies'];
            $b = $l['balance_g'];
            $l['status'] = $b < 0 ? 'negative' : ($b == 0.0 ? 'empty' : ($b < $lowThresholdG ? 'low' : 'ok'));
            $tot['balance_g'] += $b;
            if ($l['status'] !== 'ok') { $tot['attention']++; }
        }
        unset($l);
        $u = $db->fetchOne("SELECT COALESCE(-SUM(grams), 0) AS g FROM ap_stock_movements WHERE kind = 'consume' AND created_at >= ?", [$since]);
        $tot['used_g'] = (float)($u['g'] ?? 0);
        return ['lots' => $lots, 'totals' => $tot];
    }

    /**
     * The newest movements of one lot, each with the balance the lot held after it and, for gas used, the record it went on.
     * @return array<int,array<string,mixed>>
     */
    public static function history(string $lotId, int $limit = 50): array
    {
        $rows = ApDb::get()->fetchAll('SELECT m.id, m.kind, m.grams, m.reason, m.discrepancy, m.created_at, t.rof_no FROM ap_stock_movements m LEFT JOIN ap_treatments t ON t.id = m.treatment_id WHERE m.lot_id = ? ORDER BY m.created_at ASC, CASE m.kind WHEN \'receive\' THEN 0 WHEN \'adjust\' THEN 1 ELSE 2 END, m.id', [$lotId]);
        $run = 0.0;
        foreach ($rows as &$r) { $run += (float)$r['grams']; $r['balance_after'] = $run; $r['discrepancy'] = (int)$r['discrepancy']; }
        unset($r);
        return array_slice(array_reverse($rows), 0, max(1, min(500, $limit)));
    }

    private static function requireLot(string $lotId): void
    {
        if (!ApDb::get()->fetchOne('SELECT id FROM ap_stock_lots WHERE id = ?', [$lotId])) { throw new InvalidArgumentException('Unknown lot'); }
    }

    private static function requirePositive(float $grams): void
    {
        if ($grams <= 0) { throw new InvalidArgumentException('Grams must be greater than 0'); }
    }

    private static function record(string $lotId, string $kind, float $signedGrams, ?string $treatmentId, ?string $reason, bool $discrepancy, string $userId): void
    {
        ApDb::get()->insert('ap_stock_movements', [
            'id' => ApId::uuid(), 'lot_id' => $lotId, 'kind' => $kind, 'grams' => $signedGrams, 'treatment_id' => $treatmentId,
            'reason' => $reason, 'discrepancy' => $discrepancy ? 1 : 0, 'user_id' => $userId, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
