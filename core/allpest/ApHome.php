<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApEquipment.php';
require_once __DIR__ . '/ApStock.php';

/**
 * Everything the All Pest home dashboard shows, in one call: headline figures (last 30 days against the 30 before, with a 14-day trend line),
 * things that need action, a six-month chart, the open pipeline, top clients and recent activity. Days are the company's local days.
 * Each part is built on its own, so one that fails (a table not yet created, say) leaves the rest of the dashboard standing.
 */
final class ApHome
{
    public const WINDOW = 30;
    public const SPARK_DAYS = 14;

    private static function zone(): DateTimeZone
    {
        try { return new DateTimeZone((string)(ApSettings::get('timezone', 'Pacific/Fiji') ?: 'Pacific/Fiji')); } catch (Throwable $e) { return new DateTimeZone('Pacific/Fiji'); }
    }

    /** The local calendar day of a UTC date-time string, or '' when there is none. */
    private static function localDay(?string $utc, DateTimeZone $tz): string
    {
        if ($utc === null || $utc === '' || str_starts_with($utc, '0000')) { return ''; }
        try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d'); } catch (Throwable $e) { return ''; }
    }

    /** @param array<string,float> $perDay local day => amount @return array{value:float,prev:float,delta_pct:?int,spark:array<int,float>} */
    private static function series(array $perDay, string $today): array
    {
        $sum = static function (int $fromBack, int $toBack) use ($perDay, $today): float {
            $t = 0.0;
            for ($i = $fromBack; $i <= $toBack; $i++) { $t += $perDay[date('Y-m-d', strtotime($today . " -$i day"))] ?? 0.0; }
            return $t;
        };
        $value = $sum(0, self::WINDOW - 1);
        $prev = $sum(self::WINDOW, 2 * self::WINDOW - 1);
        $spark = [];
        for ($i = self::SPARK_DAYS - 1; $i >= 0; $i--) { $spark[] = round($perDay[date('Y-m-d', strtotime($today . " -$i day"))] ?? 0.0, 2); }
        return ['value' => round($value, 2), 'prev' => round($prev, 2), 'delta_pct' => $prev > 0 ? (int)round(($value - $prev) / $prev * 100) : null, 'spark' => $spark];
    }

    /** @return array<string,mixed> */
    public static function data(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $tz = self::zone();
        $today = $now->setTimezone($tz)->format('Y-m-d');
        $db = ApDb::get();
        $part = static function (callable $f, mixed $fallback) { try { return $f(); } catch (Throwable $e) { error_log('[ApHome] ' . $e->getMessage()); return $fallback; } };

        // six calendar months, oldest first, and the far edge of everything we need to read
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = (new DateTimeImmutable($today))->modify('first day of this month')->modify("-$i month");
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'label' => $m->format('M Y'), 'treatments' => 0, 'containers' => 0, 'revenue' => 0.0];
        }
        $startDay = min(array_key_first($months) . '-01', date('Y-m-d', strtotime($today . ' -' . (2 * self::WINDOW) . ' day')));
        $startUtc = (new DateTimeImmutable($startDay . ' 00:00:00', $tz))->setTimezone(new DateTimeZone('UTC'))->modify('-1 day')->format('Y-m-d H:i:s');

        $tPerDay = $cPerDay = $gPerDay = $rPerDay = $certPerDay = $jobPerDay = [];
        $part(function () use ($db, $tz, $startUtc, &$tPerDay, &$cPerDay, &$gPerDay, &$months): void {
            $rows = $db->fetchAll('SELECT t.injected_at, t.applied_g, t.topup_g, (SELECT COUNT(*) FROM ap_treatment_containers tc WHERE tc.treatment_id = t.id) AS n
                FROM ap_treatments t WHERE t.applied_g IS NOT NULL AND t.injected_at >= ?', [$startUtc]);
            foreach ($rows as $r) {
                $day = self::localDay((string)$r['injected_at'], $tz);
                if ($day === '') { continue; }
                $n = (int)$r['n'];
                $tPerDay[$day] = ($tPerDay[$day] ?? 0) + 1;
                $cPerDay[$day] = ($cPerDay[$day] ?? 0) + $n;
                $gPerDay[$day] = ($gPerDay[$day] ?? 0) + ((float)$r['applied_g'] + (float)$r['topup_g']) / 1000;
                $mk = substr($day, 0, 7);
                if (isset($months[$mk])) { $months[$mk]['treatments']++; $months[$mk]['containers'] += $n; }
            }
        }, null);
        $part(function () use ($db, $startDay, &$rPerDay, &$months): void {
            foreach ($db->fetchAll("SELECT invoice_date, total FROM ap_invoices WHERE status <> 'draft' AND invoice_date >= ?", [$startDay]) as $r) {
                $day = substr((string)$r['invoice_date'], 0, 10);
                $rPerDay[$day] = ($rPerDay[$day] ?? 0) + (float)$r['total'];
                $mk = substr($day, 0, 7);
                if (isset($months[$mk])) { $months[$mk]['revenue'] += (float)$r['total']; }
            }
        }, null);
        $part(function () use ($db, $tz, $startUtc, &$certPerDay): void {
            foreach ($db->fetchAll('SELECT issued_at FROM ap_certificates WHERE issued_at >= ? AND revoked_at IS NULL', [$startUtc]) as $r) {
                $day = self::localDay((string)$r['issued_at'], $tz);
                if ($day !== '') { $certPerDay[$day] = ($certPerDay[$day] ?? 0) + 1; }
            }
        }, null);
        $part(function () use ($db, $tz, $startUtc, &$jobPerDay): void {
            foreach ($db->fetchAll("SELECT completed_at FROM ap_jobs WHERE status = 'completed' AND completed_at >= ?", [$startUtc]) as $r) {
                $day = self::localDay((string)$r['completed_at'], $tz);
                if ($day !== '') { $jobPerDay[$day] = ($jobPerDay[$day] ?? 0) + 1; }
            }
        }, null);

        $kpis = [
            'treatments' => self::series($tPerDay, $today),
            'containers' => self::series($cPerDay, $today),
            'gas_kg' => self::series($gPerDay, $today),
            'revenue' => self::series($rPerDay, $today),
            'certificates' => self::series($certPerDay, $today),
            'jobs' => self::series($jobPerDay, $today),
        ];
        foreach (['gas_kg'] as $k) { $kpis[$k]['value'] = round($kpis[$k]['value'], 1); $kpis[$k]['prev'] = round($kpis[$k]['prev'], 1); }

        $monthRows = array_map(static function ($m) { $m['revenue'] = round($m['revenue'], 2); return $m; }, array_values($months));

        return [
            'generated_at' => $now->format('Y-m-d H:i:s'),
            'today' => $today,
            'window_days' => self::WINDOW,
            'kpis' => $kpis,
            'attention' => $part(fn () => self::attention($now), []),
            'pipeline' => $part(fn () => self::pipeline(), []),
            'months' => $monthRows,
            'top_clients' => $part(fn () => self::topClients($today), []),
            'recent' => $part(fn () => self::recent(), []),
        ];
    }

    /** @return array<int,array{key:string,tone:string,title:string,detail:string,count:int,go:string,params:string}> only what needs action */
    private static function attention(DateTimeImmutable $now): array
    {
        $db = ApDb::get();
        $n = static fn (string $sql, array $p = []): int => (int)($db->fetchOne($sql, $p)['n'] ?? 0);
        $out = [];
        $add = static function (string $key, string $tone, string $title, string $detail, int $count, string $go, string $params = '') use (&$out): void {
            if ($count > 0) { $out[] = ['key' => $key, 'tone' => $tone, 'title' => $title, 'detail' => $detail, 'count' => $count, 'go' => $go, 'params' => $params]; }
        };
        $add('failed_containers', 'bad', 'Failed containers', 'Need re-treatment or review (last 30 days)',
            $n("SELECT COUNT(*) AS n FROM ap_treatment_containers tc JOIN ap_treatments t ON t.id = tc.treatment_id WHERE tc.result = 'fail' AND t.closed_at >= ?", [$now->modify('-30 day')->format('Y-m-d H:i:s')]), 'allpest_records', 'view=failed');
        try {
            $eq = ApEquipment::view($now);
            $worst = ($eq['counts']['overdue'] + $eq['counts']['expired']) > 0 ? 'bad' : 'warn';
            $add('equipment_due', $worst, 'Equipment needs attention', 'Calibration or expiry overdue or due within a month', (int)$eq['attention'], 'allpest_equipment');
        } catch (Throwable $e) { error_log('[ApHome] equipment: ' . $e->getMessage()); }
        try {
            $s = ApStock::summary((float)ApSettings::get('stock.low_threshold_g', '7000'));
            $add('stock_low', 'warn', 'Stock running low', 'Lots that are low, empty or overdrawn', (int)$s['totals']['attention'], 'allpest_stock');
        } catch (Throwable $e) { error_log('[ApHome] stock: ' . $e->getMessage()); }
        $add('invoices_failed', 'bad', 'Invoices that failed to post', 'The ledger refused them; open to see why', $n("SELECT COUNT(*) AS n FROM ap_invoices WHERE status <> 'posted' AND last_error IS NOT NULL AND last_error <> ''"), 'allpest_invoices');
        $add('requests_new', 'info', 'New requests', 'Waiting to be confirmed', $n("SELECT COUNT(*) AS n FROM ap_requests WHERE status = 'new'"), 'allpest_board');
        $add('open_treatments', 'info', 'Treatments in progress', 'Not yet closed', $n("SELECT COUNT(*) AS n FROM ap_treatments WHERE status NOT IN ('closed', 'failed')"), 'allpest_records', 'view=open');
        $add('cert_emails', 'warn', 'Certificate emails waiting', 'Not yet with the customer', $n('SELECT COUNT(*) AS n FROM ap_certificates WHERE email_pending = 1'), 'allpest_records', 'view=cert_email');
        $add('invoices_waiting', 'info', 'Invoices awaiting finance', 'Draft or verified, not yet posted', $n("SELECT COUNT(*) AS n FROM ap_invoices WHERE status IN ('draft', 'verified')"), 'allpest_invoices');
        return $out;
    }

    /** @return array<string,int> open requests by status */
    private static function pipeline(): array
    {
        $out = ['new' => 0, 'confirmed' => 0, 'scheduled' => 0, 'in_progress' => 0];
        foreach (ApDb::get()->fetchAll('SELECT status, COUNT(*) AS n FROM ap_requests GROUP BY status') as $r) {
            if (isset($out[(string)$r['status']])) { $out[(string)$r['status']] = (int)$r['n']; }
        }
        return $out;
    }

    /** @return array<int,array{name:string,revenue:float,invoices:int}> the five biggest by issued invoice value over 90 days */
    private static function topClients(string $today): array
    {
        $rows = ApDb::get()->fetchAll("SELECT COALESCE(NULLIF(customer_name, ''), 'Not set') AS name, SUM(total) AS revenue, COUNT(*) AS invoices
            FROM ap_invoices WHERE status <> 'draft' AND invoice_date >= ? GROUP BY COALESCE(NULLIF(customer_name, ''), 'Not set') ORDER BY revenue DESC, name LIMIT 5",
            [date('Y-m-d', strtotime($today . ' -90 day'))]);
        return array_map(static fn ($r) => ['name' => (string)$r['name'], 'revenue' => round((float)$r['revenue'], 2), 'invoices' => (int)$r['invoices']], $rows);
    }

    /** @return array<int,array{kind:string,title:string,detail:string,at:string}> the ten most recent requests, treatments, certificates and invoices */
    private static function recent(): array
    {
        $db = ApDb::get();
        $rows = [];
        foreach ($db->fetchAll('SELECT reference, customer_name, created_at FROM ap_requests ORDER BY created_at DESC LIMIT 10') as $r) {
            $rows[] = ['kind' => 'request', 'title' => 'Request ' . $r['reference'], 'detail' => (string)$r['customer_name'], 'at' => (string)$r['created_at']];
        }
        foreach ($db->fetchAll('SELECT t.status, t.injected_at, r.customer_name, r.reference FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id WHERE t.injected_at IS NOT NULL ORDER BY t.injected_at DESC LIMIT 10') as $r) {
            $rows[] = ['kind' => 'treatment', 'title' => 'Treatment ' . ($r['status'] === 'closed' ? 'completed' : 'started') . ' for ' . $r['customer_name'], 'detail' => (string)$r['reference'], 'at' => (string)$r['injected_at']];
        }
        foreach ($db->fetchAll('SELECT number, issued_at FROM ap_certificates WHERE issued_at IS NOT NULL ORDER BY issued_at DESC LIMIT 10') as $r) {
            $rows[] = ['kind' => 'certificate', 'title' => 'Certificate ' . $r['number'] . ' issued', 'detail' => '', 'at' => (string)$r['issued_at']];
        }
        foreach ($db->fetchAll("SELECT invoice_no, customer_name, total, created_at FROM ap_invoices WHERE status <> 'draft' ORDER BY created_at DESC LIMIT 10") as $r) {
            $rows[] = ['kind' => 'invoice', 'title' => 'Invoice ' . $r['invoice_no'], 'detail' => (string)$r['customer_name'] . ' · FJD ' . number_format((float)$r['total'], 2), 'at' => (string)$r['created_at']];
        }
        usort($rows, static fn ($a, $b) => strcmp($b['at'], $a['at']));
        return array_slice($rows, 0, 10);
    }
}
