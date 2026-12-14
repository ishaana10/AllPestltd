<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApInvoicePdf.php';   // ApInvoicePdfDoc, the page frame with a page-number footer
require_once dirname(__DIR__) . '/XlsxWriter.php';

/**
 * The operations report for a period: headline figures, a month-by-month trend, and breakdowns by client, technician and treatment schedule.
 * Treatment figures follow the date the gas went in (injected), the same basis as the Gas usage report. Days are the company's local days.
 */
final class ApOperationsReport
{
    private static function zone(): DateTimeZone
    {
        try { return new DateTimeZone((string)(ApSettings::get('timezone', 'Pacific/Fiji') ?: 'Pacific/Fiji')); } catch (Throwable $e) { return new DateTimeZone('Pacific/Fiji'); }
    }

    public static function validRange(string $from, string $to): bool
    {
        $ok = static fn (string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
        return $ok($from) && $ok($to) && $from <= $to;
    }

    /** @return array{0:string,1:string} the period as UTC date-times, from the start of the first local day to the end of the last */
    private static function bounds(string $from, string $to): array
    {
        $utc = new DateTimeZone('UTC');
        $lo = (new DateTimeImmutable($from . ' 00:00:00', self::zone()))->setTimezone($utc)->format('Y-m-d H:i:s');
        $hi = (new DateTimeImmutable($to . ' 23:59:59', self::zone()))->setTimezone($utc)->format('Y-m-d H:i:s');
        return [$lo, $hi];
    }

    /** @return array<string,mixed> */
    public static function data(string $from, string $to): array
    {
        if (!self::validRange($from, $to)) { throw new InvalidArgumentException('Choose a valid date range.'); }
        [$lo, $hi] = self::bounds($from, $to);
        $db = ApDb::get();
        $tz = self::zone();

        $treatments = $db->fetchAll('SELECT t.id, t.injected_at, t.applied_g, t.topup_g, r.customer_name, tech.full_name AS technician, s.name AS schedule,
                (SELECT COUNT(*) FROM ap_treatment_containers tc WHERE tc.treatment_id = t.id) AS containers
            FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id LEFT JOIN ap_technicians tech ON tech.id = t.technician_id LEFT JOIN ap_schedules s ON s.id = t.schedule_id
            WHERE t.applied_g IS NOT NULL AND t.injected_at >= ? AND t.injected_at <= ?', [$lo, $hi]);

        $months = [];
        for ($m = new DateTimeImmutable(substr($from, 0, 7) . '-01'); $m->format('Y-m') <= substr($to, 0, 7); $m = $m->modify('+1 month')) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'label' => $m->format('M Y'), 'treatments' => 0, 'containers' => 0, 'gas_g' => 0.0];
        }
        $groups = ['clients' => [], 'technicians' => [], 'schedules' => []];
        $kpi = ['treatments' => 0, 'containers' => 0, 'gas_g' => 0.0];
        foreach ($treatments as $t) {
            $local = (new DateTimeImmutable((string)$t['injected_at'], new DateTimeZone('UTC')))->setTimezone($tz);
            $gas = (float)$t['applied_g'] + (float)$t['topup_g'];
            $n = (int)$t['containers'];
            $key = $local->format('Y-m');
            if (!isset($months[$key])) { continue; }   // a boundary day that is outside the period once converted to local time
            $day = $local->format('Y-m-d');
            if ($day < $from || $day > $to) { continue; }
            $months[$key]['treatments']++; $months[$key]['containers'] += $n; $months[$key]['gas_g'] += $gas;
            $kpi['treatments']++; $kpi['containers'] += $n; $kpi['gas_g'] += $gas;
            foreach (['clients' => (string)$t['customer_name'], 'technicians' => (string)$t['technician'], 'schedules' => (string)$t['schedule']] as $g => $name) {
                $name = $name !== '' ? $name : 'Not set';
                $groups[$g][$name] ??= ['name' => $name, 'treatments' => 0, 'containers' => 0, 'gas_g' => 0.0];
                $groups[$g][$name]['treatments']++; $groups[$g][$name]['containers'] += $n; $groups[$g][$name]['gas_g'] += $gas;
            }
        }
        $kg = static fn (float $g): float => round($g / 1000, 1);
        $rank = static function (array $rows) use ($kg): array {
            usort($rows, static fn ($a, $b) => [$b['gas_g'], $b['treatments'], $a['name']] <=> [$a['gas_g'], $a['treatments'], $b['name']]);
            return array_map(static function ($r) use ($kg) { $r['gas_kg'] = $kg($r['gas_g']); unset($r['gas_g']); return $r; }, array_values($rows));
        };
        $monthRows = array_map(static function ($r) use ($kg) { $r['gas_kg'] = $kg($r['gas_g']); unset($r['gas_g']); return $r; }, array_values($months));

        $requests = (int)($db->fetchOne('SELECT COUNT(*) AS n FROM ap_requests WHERE created_at >= ? AND created_at <= ?', [$lo, $hi])['n'] ?? 0);
        $certs = (int)($db->fetchOne('SELECT COUNT(*) AS n FROM ap_certificates WHERE issued_at >= ? AND issued_at <= ? AND revoked_at IS NULL', [$lo, $hi])['n'] ?? 0);
        $inv = $db->fetchOne("SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS s FROM ap_invoices WHERE invoice_date >= ? AND invoice_date <= ? AND status <> 'draft'", [$from, $to]) ?: ['n' => 0, 's' => 0];

        return [
            'from' => $from, 'to' => $to, 'generated' => gmdate('Y-m-d H:i') . ' UTC',
            'company' => (string)ApSettings::get('company_name', 'All Pest Hygiene Solutions'),
            'kpis' => ['requests' => $requests, 'treatments' => $kpi['treatments'], 'containers' => $kpi['containers'], 'gas_kg' => $kg($kpi['gas_g']), 'certificates' => $certs,
                'invoices' => (int)$inv['n'], 'invoiced' => round((float)$inv['s'], 2)],
            'months' => $monthRows, 'clients' => $rank($groups['clients']), 'technicians' => $rank($groups['technicians']), 'schedules' => $rank($groups['schedules']),
        ];
    }

    private static function nice(string $d): string { return (new DateTimeImmutable($d))->format('j M Y'); }

    /** @param array<string,mixed> $d */
    public static function xlsx(array $d): string
    {
        $x = NuXlsx::create('Operations report');
        $head = ['bold' => true, 'bg' => 'E5E7EB', 'border' => 'thin'];
        $s = $x->sheet('Summary');
        $s->row([$d['company']], ['bold' => true, 'size' => 14]);
        $s->row(['Operations report, ' . self::nice($d['from']) . ' to ' . self::nice($d['to'])]);
        $s->row(['Generated ' . $d['generated']], ['italic' => true, 'color' => '64748B']);
        $s->row([]);
        $s->row(['Measure', 'Value'], $head);
        foreach ([['Requests received', $d['kpis']['requests']], ['Treatments', $d['kpis']['treatments']], ['Containers treated', $d['kpis']['containers']], ['Gas used (kg)', $d['kpis']['gas_kg']],
            ['Certificates issued', $d['kpis']['certificates']], ['Invoices (not draft)', $d['kpis']['invoices']], ['Invoiced total', $d['kpis']['invoiced']]] as $r) { $s->row($r, ['border' => 'thin']); }
        $s->width('A', 28); $s->width('B', 16);

        $sheet = function (string $name, string $first, array $rows, string $key) use ($x, $head): void {
            $t = $x->sheet($name);
            $t->header([$first, 'Treatments', 'Containers', 'Gas used (kg)'], $head);
            foreach ($rows as $r) { $t->row([$r[$key], $r['treatments'], $r['containers'], $r['gas_kg']], ['border' => 'thin']); }
            $n = count($rows);
            $t->row(['TOTAL', array_sum(array_column($rows, 'treatments')), array_sum(array_column($rows, 'containers')), round(array_sum(array_column($rows, 'gas_kg')), 1)], ['bold' => true, 'border' => 'thin']);
            $t->width('A', 30); $t->width('B', 14); $t->width('C', 14); $t->width('D', 16);
        };
        $sheet('By month', 'Month', $d['months'], 'label');
        $sheet('By client', 'Client', $d['clients'], 'name');
        $sheet('By technician', 'Technician', $d['technicians'], 'name');
        $sheet('By schedule', 'Treatment schedule', $d['schedules'], 'name');
        return $x->toString();
    }

    private static function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

    /** @param array<int,array<string,mixed>> $rows */
    private static function table(string $title, string $first, array $rows, string $key, int $limit = 15): string
    {
        if (!$rows) { return ''; }
        $more = max(0, count($rows) - $limit);
        $h = '<h3 style="color:#14532d">' . self::h($title) . '</h3><table cellpadding="4" border="0"><tr style="background-color:#e8f3ec;font-weight:bold"><td width="46%">' . self::h($first) . '</td><td width="18%" align="right">Treatments</td><td width="18%" align="right">Containers</td><td width="18%" align="right">Gas (kg)</td></tr>';
        foreach (array_slice($rows, 0, $limit) as $i => $r) {
            $h .= '<tr' . ($i % 2 ? ' style="background-color:#f7faf8"' : '') . '><td>' . self::h((string)$r[$key]) . '</td><td align="right">' . $r['treatments'] . '</td><td align="right">' . $r['containers'] . '</td><td align="right">' . number_format((float)$r['gas_kg'], 1) . '</td></tr>';
        }
        return $h . '</table>' . ($more ? '<p style="color:#64748b;font-size:8pt">and ' . $more . ' more in the Excel file</p>' : '');
    }

    /** @param array<string,mixed> $d */
    public static function pdf(array $d): string
    {
        $pdf = new ApInvoicePdfDoc('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->footerText = $d['company'] . '  |  Operations report ' . $d['from'] . ' to ' . $d['to'] . '  |  Generated ' . $d['generated'];
        $pdf->SetCreator('Nuvis StudioX'); $pdf->SetTitle('Operations report ' . $d['from'] . ' to ' . $d['to']);
        $pdf->setPrintHeader(false); $pdf->setPrintFooter(true);
        $pdf->SetMargins(15, 15, 15); $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $k = $d['kpis'];
        $tile = static fn (string $v, string $l): string => '<td width="25%" style="background-color:#f1f7f3;border:1px solid #d5e5da" align="center"><span style="font-size:17pt;font-weight:bold;color:#14532d">' . $v . '</span><br><span style="font-size:8pt;color:#475569">' . $l . '</span></td>';
        $html = '<h1 style="color:#14532d;font-size:20pt">Operations report</h1><p style="color:#475569">' . self::h($d['company']) . '<br>' . self::h(self::nice($d['from'])) . ' to ' . self::h(self::nice($d['to'])) . '</p>'
            . '<table cellpadding="8" cellspacing="4"><tr>' . $tile((string)$k['treatments'], 'Treatments') . $tile((string)$k['containers'], 'Containers treated') . $tile(number_format((float)$k['gas_kg'], 1), 'Gas used (kg)') . $tile((string)$k['certificates'], 'Certificates issued') . '</tr>'
            . '<tr>' . $tile((string)$k['requests'], 'Requests received') . $tile((string)$k['invoices'], 'Invoices (not draft)') . $tile(number_format((float)$k['invoiced'], 2), 'Invoiced total') . '<td width="25%"></td></tr></table>';
        $max = max(array_merge([0.1], array_column($d['months'], 'gas_kg')));
        $html .= '<h3 style="color:#14532d">Gas used by month (kg)</h3><table cellpadding="3" border="0">';
        foreach ($d['months'] as $m) {
            $w = (int)round(100 * (float)$m['gas_kg'] / $max);
            $bar = $w > 0 ? '<table cellpadding="0" border="0"><tr><td width="' . $w . '%" style="background-color:#1f6f43"> </td><td width="' . (100 - $w) . '%"></td></tr></table>' : '';
            $html .= '<tr><td width="16%">' . self::h($m['label']) . '</td><td width="56%">' . $bar . '</td><td width="14%" align="right">' . number_format((float)$m['gas_kg'], 1) . '</td><td width="14%" align="right" style="color:#64748b">' . $m['treatments'] . ' jobs</td></tr>';
        }
        $html .= '</table>' . self::table('By client', 'Client', $d['clients'], 'name') . self::table('By technician', 'Technician', $d['technicians'], 'name') . self::table('By treatment schedule', 'Schedule', $d['schedules'], 'name');
        if (!$k['treatments']) { $html .= '<p style="color:#64748b">No gas was applied in this period.</p>'; }
        $pdf->SetFont('helvetica', '', 10);
        $pdf->writeHTML($html, true, false, true, false, '');
        return $pdf->Output('', 'S');
    }
}
