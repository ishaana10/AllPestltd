<?php
declare(strict_types=1);

/**
 * The records behind the dashboard numbers. Each view uses the same rules as the tile that links to it, so the number on the tile
 * and the number of rows on the page always agree. Container views have one row per container; "open" has one row per ROF;
 * "cert_email" has one row per certificate.
 */
final class ApRecords
{
    public const VIEWS = ['all', 'failed', 'passed', 'open', 'cert_email'];

    private const CONTAINER_FROM = 'FROM ap_treatment_containers tc JOIN ap_treatments t ON t.id = tc.treatment_id JOIN ap_consignments c ON c.id = tc.consignment_id
        JOIN ap_requests r ON r.id = t.request_id LEFT JOIN ap_technicians tech ON tech.id = t.technician_id';

    /** @return array<int,array<string,mixed>> newest first. $from / $to are YYYY-MM-DD and apply to the day the ROF closed (certificate views: issued; open ROFs: created). */
    public static function list(string $view, string $q = '', ?string $from = null, ?string $to = null, int $limit = 500): array
    {
        if (!in_array($view, self::VIEWS, true)) { throw new InvalidArgumentException('Unknown view.'); }
        $db = ApDb::get();
        $limit = max(1, min(2000, $limit));
        $like = '%' . trim($q) . '%';
        if ($view === 'open') { return self::openRofs($db, $like, $from, $to, $limit); }
        if ($view === 'cert_email') { return self::certificates($db, $like, $from, $to, $limit); }
        $where = match ($view) {
            'failed' => "t.status IN ('closed', 'failed') AND tc.result = 'fail'",
            'passed' => "t.status = 'closed' AND tc.result = 'pass'",
            default => "t.status IN ('closed', 'failed') AND tc.result IN ('pass', 'fail')",
        };
        $args = [];
        $where .= self::range('t.closed_at', $from, $to, $args);
        if (trim($q) !== '') { $where .= ' AND (r.customer_name LIKE ? OR r.reference LIKE ? OR c.container_no LIKE ? OR t.rof_no LIKE ?)'; array_push($args, $like, $like, $like, $like); }
        $rows = $db->fetchAll("SELECT t.id AS treatment_id, t.rof_no, t.rof_type, t.status AS treatment_status, t.closed_at, r.reference, r.customer_name, c.container_no, tc.result, tc.tlv_ppm, tech.full_name AS technician
            " . self::CONTAINER_FROM . " WHERE $where ORDER BY t.closed_at DESC, t.rof_no, c.container_no LIMIT $limit", $args);
        return array_map(static fn (array $x): array => [
            'treatment_id' => $x['treatment_id'], 'rof_no' => (string)$x['rof_no'], 'rof_type' => (string)$x['rof_type'], 'reference' => $x['reference'], 'customer' => $x['customer_name'],
            'container_no' => $x['container_no'], 'containers' => $x['container_no'], 'container_count' => 1, 'result' => $x['result'], 'status' => $x['result'] === 'fail' ? 'failed' : 'passed',
            'tlv_ppm' => $x['tlv_ppm'] === null ? null : (float)$x['tlv_ppm'], 'technician' => (string)($x['technician'] ?? ''), 'date' => substr((string)$x['closed_at'], 0, 10), 'certificate_no' => null,
        ], $rows);
    }

    /** @return array{all:int,failed:int,passed:int,open:int,cert_email:int} the same numbers the dashboard tiles show; container views cover the last $days days (0 = no limit). */
    public static function counts(int $days = 90): array
    {
        $from = $days > 0 ? date('Y-m-d', strtotime("-{$days} days")) : null;
        $out = [];
        foreach (self::VIEWS as $v) { $out[$v] = count(self::list($v, '', in_array($v, ['open', 'cert_email'], true) ? null : $from, null, 2000)); }
        return $out;
    }

    /** @param array<int,mixed> $args */
    private static function range(string $col, ?string $from, ?string $to, array &$args): string
    {
        $sql = '';
        if ($from !== null && $from !== '') { $sql .= " AND $col >= ?"; $args[] = $from . ' 00:00:00'; }
        if ($to !== null && $to !== '') { $sql .= " AND $col <= ?"; $args[] = $to . ' 23:59:59'; }
        return $sql;
    }

    private static function openRofs(object $db, string $like, ?string $from, ?string $to, int $limit): array
    {
        $args = [];
        $where = "t.status NOT IN ('closed', 'failed')" . self::range('t.created_at', $from, $to, $args);
        if ($like !== '%%') { $where .= ' AND (r.customer_name LIKE ? OR r.reference LIKE ? OR t.rof_no LIKE ? OR EXISTS (SELECT 1 FROM ap_treatment_containers x JOIN ap_consignments xc ON xc.id = x.consignment_id WHERE x.treatment_id = t.id AND xc.container_no LIKE ?))'; array_push($args, $like, $like, $like, $like); }
        $rofs = $db->fetchAll("SELECT t.id AS treatment_id, t.rof_no, t.rof_type, t.status, t.created_at, r.reference, r.customer_name, tech.full_name AS technician
            FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id LEFT JOIN ap_technicians tech ON tech.id = t.technician_id WHERE $where ORDER BY t.created_at DESC, t.rof_no LIMIT $limit", $args);
        $out = [];
        foreach ($rofs as $x) {
            $nos = array_column($db->fetchAll('SELECT c.container_no FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$x['treatment_id']]), 'container_no');
            $out[] = ['treatment_id' => $x['treatment_id'], 'rof_no' => (string)$x['rof_no'], 'rof_type' => (string)$x['rof_type'], 'reference' => $x['reference'], 'customer' => $x['customer_name'],
                'container_no' => $nos[0] ?? '', 'containers' => implode(', ', $nos), 'container_count' => count($nos), 'result' => null, 'status' => (string)$x['status'], 'tlv_ppm' => null,
                'technician' => (string)($x['technician'] ?? ''), 'date' => substr((string)$x['created_at'], 0, 10), 'certificate_no' => null];
        }
        return $out;
    }

    private static function certificates(object $db, string $like, ?string $from, ?string $to, int $limit): array
    {
        $args = [];
        $where = 'ce.email_pending = 1' . self::range('ce.issued_at', $from, $to, $args);
        if ($like !== '%%') { $where .= ' AND (r.customer_name LIKE ? OR r.reference LIKE ? OR c.container_no LIKE ? OR ce.number LIKE ?)'; array_push($args, $like, $like, $like, $like); }
        $rows = $db->fetchAll("SELECT ce.number, ce.issued_at, t.id AS treatment_id, t.rof_no, t.rof_type, r.reference, r.customer_name, c.container_no, tech.full_name AS technician
            FROM ap_certificates ce JOIN ap_treatments t ON t.id = ce.treatment_id JOIN ap_requests r ON r.id = t.request_id JOIN ap_treatment_containers tc ON tc.id = ce.container_id
            JOIN ap_consignments c ON c.id = tc.consignment_id LEFT JOIN ap_technicians tech ON tech.id = t.technician_id WHERE $where ORDER BY ce.issued_at DESC, ce.number LIMIT $limit", $args);
        return array_map(static fn (array $x): array => [
            'treatment_id' => $x['treatment_id'], 'rof_no' => (string)$x['rof_no'], 'rof_type' => (string)$x['rof_type'], 'reference' => $x['reference'], 'customer' => $x['customer_name'],
            'container_no' => $x['container_no'], 'containers' => $x['container_no'], 'container_count' => 1, 'result' => 'pass', 'status' => 'email pending', 'tlv_ppm' => null,
            'technician' => (string)($x['technician'] ?? ''), 'date' => substr((string)$x['issued_at'], 0, 10), 'certificate_no' => $x['number'],
        ], $rows);
    }
}
