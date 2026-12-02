<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once dirname(__DIR__) . '/XlsxWriter.php';

/**
 * Gas usage report in the environment's layout: one row per container (date, client, container, dosage, import, export, size 20'/40'/LCL, qty, gas usage kg,
 * total, location) plus the fumigator and the BAF officer. A treatment's gas (applied plus top-up) is shared evenly across its containers.
 */
final class ApGasReport
{
    public const HEADERS = ['DATE', 'STOCK IN / CLIENT NAME', 'CONTAINER NUMBER', 'DOSAGE', 'IMPORT', 'EXPORT', 'SIZE', 'QTY', 'GAS USAGE', 'TOTAL', 'LOCATION', 'FUMIGATOR', 'BAF OFFICER'];

    private static function zone(): DateTimeZone
    {
        try { return new DateTimeZone((string)(ApSettings::get('timezone', 'Pacific/Fiji') ?: 'Pacific/Fiji')); } catch (Throwable $e) { return new DateTimeZone('Pacific/Fiji'); }
    }

    /** @return array<int,array<string,mixed>> */
    public static function rows(string $from, string $to): array
    {
        $tz = self::zone();
        $lo = (new DateTimeImmutable($from . ' 00:00:00', new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s');
        $hi = (new DateTimeImmutable($to . ' 23:59:59', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        $db = ApDb::get();
        $ts = $db->fetchAll('SELECT t.id, t.injected_at, t.dose_rate_used, t.applied_g, t.topup_g, r.customer_name, r.site_address, tech.full_name AS fumigator, o.full_name AS officer
            FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id LEFT JOIN ap_technicians tech ON tech.id = t.technician_id LEFT JOIN ap_officers o ON o.id = t.officer_id
            WHERE t.applied_g IS NOT NULL AND t.injected_at >= ? AND t.injected_at <= ? ORDER BY t.injected_at, t.id', [$lo, $hi]);
        $out = [];
        foreach ($ts as $t) {
            $local = (new DateTimeImmutable((string)$t['injected_at'], new DateTimeZone('UTC')))->setTimezone($tz);
            $day = $local->format('Y-m-d');
            if ($day < $from || $day > $to) { continue; }
            $cons = $db->fetchAll('SELECT c.container_no, c.container_size, c.movement FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$t['id']]);
            if (!$cons) { continue; }
            $kg = round(((float)$t['applied_g'] + (float)$t['topup_g']) / 1000 / count($cons), 1);
            foreach ($cons as $c) {
                $mv = strtolower((string)$c['movement']);
                $size = (string)$c['container_size'];
                $out[] = ['date' => $local->format('d-M-y'), 'client' => (string)$t['customer_name'], 'container_no' => (string)$c['container_no'], 'dosage' => (float)$t['dose_rate_used'],
                    'import' => $mv === 'import' ? 1 : '', 'export' => $mv === 'export' ? 1 : '', 'size' => $size === 'LCL' ? 'LCL' : ($size !== '' ? $size . "'" : ''), 'qty' => 1, 'gas_usage' => $kg, 'total' => $kg,
                    'location' => (string)$t['site_address'], 'fumigator' => (string)$t['fumigator'], 'officer' => (string)$t['officer']];
            }
        }
        return $out;
    }

    public static function xlsx(string $from, string $to): string
    {
        $rows = self::rows($from, $to);
        $x = NuXlsx::create('Gas usage');
        $s = $x->sheet('Gas usage');
        $s->header(self::HEADERS, ['bold' => true, 'bg' => 'E5E7EB', 'border' => 'thin', 'wrap' => true]);
        foreach ($rows as $r) { $s->row(array_values($r), ['border' => 'thin']); }
        $sum = round(array_sum(array_column($rows, 'total')), 1);
        $s->row(['TOTAL', '', '', '', count(array_filter(array_column($rows, 'import'), 'is_int')) ?: '', count(array_filter(array_column($rows, 'export'), 'is_int')) ?: '', '', count($rows), '', $sum, '', '', ''], ['bold' => true, 'border' => 'thin']);
        $s->freeze('A2');
        $s->autoWidth();
        return $x->toString();
    }
}
