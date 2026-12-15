<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApDb.php';

/**
 * What the request board reads. Open requests (new, confirmed, scheduled, in progress) are always all shown, because they are the work in hand and
 * never pile up. Finished requests (completed, cancelled) are paged, searchable and filterable from the server, so the list can grow for years
 * without slowing the screen and without older records dropping off. Fumigation requests only; spraying, misting and fogging go through Pest control jobs.
 */
final class ApRequestList
{
    public const OPEN = ['new', 'confirmed', 'scheduled', 'in_progress'];
    public const FINISHED = ['completed', 'cancelled'];
    public const MIN_PER = 10;
    public const MAX_PER = 100;

    private const COLUMNS = "r.id, r.reference, r.customer_name, r.status, r.requested_date, r.site_town, r.created_at, r.photos_pdf_file_id,
        (SELECT COUNT(*) FROM ap_consignments c WHERE c.request_id = r.id) AS n_cont";

    /** @return array<string,int> one count per status, plus all and open */
    public static function counts(): array
    {
        $out = array_fill_keys(array_merge(self::OPEN, self::FINISHED), 0);
        foreach (ApDb::get()->fetchAll("SELECT status, COUNT(*) AS n FROM ap_requests WHERE job_type = 'fumigation' GROUP BY status") as $r) {
            $s = isset($out[(string)$r['status']]) ? (string)$r['status'] : 'new';   // an unexpected status is treated as new so it is never hidden
            $out[$s] += (int)$r['n'];
        }
        $out['all'] = array_sum($out);
        $out['open'] = array_sum(array_intersect_key($out, array_flip(self::OPEN)));
        return $out;
    }

    /** @return array{counts:array<string,int>,columns:array<string,array<int,array<string,mixed>>>} every open request, one column per open status */
    public static function board(): array
    {
        $cols = array_fill_keys(self::OPEN, []);
        $in = "'" . implode("','", self::OPEN) . "'";
        $rows = ApDb::get()->fetchAll('SELECT ' . self::COLUMNS . " FROM ap_requests r WHERE r.job_type = 'fumigation' AND r.status NOT IN ('completed', 'cancelled') ORDER BY r.created_at ASC, r.id");
        foreach ($rows as $r) {
            $s = in_array((string)$r['status'], self::OPEN, true) ? (string)$r['status'] : 'new';
            $r['n_cont'] = (int)$r['n_cont'];
            $cols[$s][] = $r;
        }
        // waiting longest first for new work; the rest read best with the most recent on top
        foreach (['confirmed', 'scheduled', 'in_progress'] as $s) { $cols[$s] = array_reverse($cols[$s]); }
        return ['counts' => self::counts(), 'columns' => $cols];
    }

    private static function zone(): DateTimeZone
    {
        try { return new DateTimeZone((string)(ApSettings::get('timezone', 'Pacific/Fiji') ?: 'Pacific/Fiji')); } catch (Throwable $e) { return new DateTimeZone('Pacific/Fiji'); }
    }

    private static function validDay(string $d): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
    }

    /**
     * @param string $status completed, cancelled, an open status, or anything else for every request
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int,per:int}
     */
    public static function page(string $status, string $q, int $page, int $per, string $from, string $to): array
    {
        $per = max(self::MIN_PER, min(self::MAX_PER, $per));
        $where = ["r.job_type = 'fumigation'"];
        $args = [];
        if (in_array($status, array_merge(self::OPEN, self::FINISHED), true)) { $where[] = 'r.status = ?'; $args[] = $status; }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . strtr(mb_substr($q, 0, 80), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(r.reference LIKE ? ESCAPE '!' OR r.customer_name LIKE ? ESCAPE '!' OR r.site_town LIKE ? ESCAPE '!' OR r.customer_email LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM ap_consignments c WHERE c.request_id = r.id AND c.container_no LIKE ? ESCAPE '!'))";
            array_push($args, $like, $like, $like, $like, $like);
        }
        $utc = new DateTimeZone('UTC');
        if (self::validDay($from)) { $where[] = 'r.created_at >= ?'; $args[] = (new DateTimeImmutable($from . ' 00:00:00', self::zone()))->setTimezone($utc)->format('Y-m-d H:i:s'); }
        if (self::validDay($to)) { $where[] = 'r.created_at <= ?'; $args[] = (new DateTimeImmutable($to . ' 23:59:59', self::zone()))->setTimezone($utc)->format('Y-m-d H:i:s'); }
        $w = implode(' AND ', $where);
        $db = ApDb::get();
        $total = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM ap_requests r WHERE $w", $args)['n'] ?? 0);
        $pages = max(1, (int)ceil($total / $per));
        $page = max(1, min($pages, $page));
        $rows = $db->fetchAll('SELECT ' . self::COLUMNS . " FROM ap_requests r WHERE $w ORDER BY r.created_at DESC, r.id LIMIT " . $per . ' OFFSET ' . (($page - 1) * $per), $args);
        foreach ($rows as &$r) { $r['n_cont'] = (int)$r['n_cont']; }
        unset($r);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per];
    }
}
