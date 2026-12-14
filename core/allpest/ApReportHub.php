<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApDashboard.php';
require_once __DIR__ . '/ApInvoicePdf.php';   // ApInvoicePdfDoc, the page frame with a page-number footer
require_once dirname(__DIR__) . '/XlsxWriter.php';

/**
 * The Reports hub. Each All Pest report (the same queries the studio Reports list runs) becomes a tab with a period and field filters, and downloads as PDF or Excel.
 * Filter values are always bound as parameters. Column names that reach SQL come from this class's own lists, never from the request.
 */
final class ApReportHub
{
    public const SCREEN_ROWS = 200;
    public const EXPORT_ROWS = 20000;

    /** tab label, columns [field, label, type: text|date|num|int|money|badge|bool], order, and the columns that get a total */
    private const DEFS = [
        'ap_fumigations' => ['tab' => 'Fumigations', 'order' => [['closed_date', 'DESC'], ['rof_no', 'DESC']], 'totals' => ['dose_g', 'applied_g'], 'columns' => [['closed_date', 'Closed', 'date'], ['rof_no', 'ROF', 'text'], ['request_no', 'Request', 'text'], ['customer', 'Customer', 'text'],
            ['container_no', 'Container', 'text'], ['rof_type', 'Type', 'text'], ['result', 'Result', 'badge'], ['tlv_ppm', 'TLV ppm', 'num'], ['dose_g', 'Dose g', 'num'], ['applied_g', 'Applied g', 'num'], ['technician', 'Technician', 'text'], ['certificate_no', 'Certificate', 'text']]],
        'ap_gas_usage' => ['tab' => 'Gas usage', 'order' => [['date', 'DESC'], ['container_no', 'ASC']], 'totals' => ['qty', 'total_kg'], 'columns' => [['date', 'Date', 'date'], ['client', 'Client', 'text'], ['container_no', 'Container', 'text'], ['dosage', 'Dosage', 'num'],
            ['import', 'Import', 'int'], ['export', 'Export', 'int'], ['size', 'Size', 'text'], ['qty', 'Qty', 'int'], ['gas_usage_kg', 'Gas kg', 'num'], ['total_kg', 'Total kg', 'num'], ['location', 'Location', 'text'], ['fumigator', 'Fumigator', 'text'], ['baf_officer', 'BAF officer', 'text']]],
        'ap_inventory' => ['tab' => 'Stock by lot', 'order' => [['lot_ref', 'ASC']], 'totals' => ['balance_g', 'received_g', 'consumed_g', 'adjusted_g', 'discrepancies'], 'columns' => [['lot_ref', 'Lot', 'text'], ['description', 'Description', 'text'], ['product', 'Product', 'text'], ['unit', 'Unit', 'text'],
            ['balance_g', 'Balance g', 'num'], ['received_g', 'Received g', 'num'], ['consumed_g', 'Used g', 'num'], ['adjusted_g', 'Adjusted g', 'num'], ['discrepancies', 'Discrepancies', 'int']]],
        'ap_stock_ledger' => ['tab' => 'Stock ledger', 'order' => [['created_at', 'DESC']], 'totals' => ['grams'], 'columns' => [['created_date', 'Date', 'date'], ['lot_ref', 'Lot', 'text'], ['kind', 'Kind', 'badge'], ['grams', 'Grams', 'num'], ['discrepancy', 'Discrepancy', 'bool'], ['reason', 'Reason', 'text'], ['user_id', 'By', 'text']]],
        'ap_invoices' => ['tab' => 'Invoices', 'order' => [['created_date', 'DESC'], ['invoice_no', 'DESC']], 'totals' => ['subtotal', 'tax_amount', 'discount', 'total'], 'columns' => [['invoice_no', 'Invoice', 'text'], ['created_date', 'Date', 'date'], ['request_no', 'Request', 'text'], ['customer', 'Customer', 'text'],
            ['status', 'Status', 'badge'], ['subtotal', 'Subtotal', 'money'], ['tax_amount', 'Tax', 'money'], ['discount', 'Discount', 'money'], ['total', 'Total', 'money'], ['erpx_invoice_no', 'ERPX no.', 'text'], ['last_error', 'Last error', 'text']]],
        'ap_certificates' => ['tab' => 'Certificates', 'order' => [['number', 'DESC']], 'totals' => [], 'columns' => [['number', 'Certificate', 'text'], ['issued_date', 'Issued', 'date'], ['container_no', 'Container', 'text'], ['rof_no', 'ROF', 'text'], ['request_no', 'Request', 'text'], ['emailed_at', 'Emailed', 'text'], ['email_pending', 'Email pending', 'bool']]],
        'ap_technicians' => ['tab' => 'Technicians', 'order' => [['full_name', 'ASC']], 'totals' => ['rofs_closed'], 'columns' => [['full_name', 'Technician', 'text'], ['registration_no', 'Registration', 'text'], ['registration_expiry', 'Expires', 'date'], ['status', 'Status', 'badge'], ['rofs_closed', 'ROFs closed', 'int']]],
    ];

    /** @return array<int,array{code:string,tab:string,name:string,filters:array<int,array<string,string>>}> */
    public static function tabs(): array
    {
        $by = [];
        foreach (ApDashboard::reports() as $r) { $by[$r['code']] = $r; }
        $out = [];
        foreach (self::DEFS as $code => $d) {
            if (!isset($by[$code])) { continue; }
            $filters = array_map(static fn (array $f): array => ['field' => $f['field'], 'param' => $f['param'] ?? $f['field'], 'label' => $f['label'], 'type' => $f['type'], 'operator' => $f['operator']], $by[$code]['filters']);
            $out[] = ['code' => $code, 'tab' => $d['tab'], 'name' => preg_replace('/^All Pest:\s*/', '', $by[$code]['name']), 'filters' => $filters, 'has_period' => (bool)array_filter($filters, static fn ($f) => $f['type'] === 'date')];
        }
        return $out;
    }

    private static function dateOk(string $d): bool { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)); }

    /**
     * @param array<string,string> $params from, to and one value per text filter. $limit 0 means every row (for exports).
     * @return array<string,mixed>
     */
    public static function run(string $code, array $params, int $limit = self::SCREEN_ROWS): array
    {
        $tab = null;
        foreach (self::tabs() as $t) { if ($t['code'] === $code) { $tab = $t; } }
        if ($tab === null) { throw new InvalidArgumentException('Unknown report.'); }
        $def = self::DEFS[$code];
        $source = null;
        foreach (ApDashboard::reports() as $r) { if ($r['code'] === $code) { $source = trim((string)preg_replace('/\s+ORDER BY [^()]*$/i', '', trim((string)preg_replace('/\s+/', ' ', $r['sql'])))); } }
        $from = trim((string)($params['from'] ?? '')); $to = trim((string)($params['to'] ?? ''));
        foreach ([$from, $to] as $d) { if ($d !== '' && !self::dateOk($d)) { throw new InvalidArgumentException('Choose valid dates.'); } }
        if ($from !== '' && $to !== '' && $from > $to) { throw new InvalidArgumentException('The From date must not be after the To date.'); }

        $where = []; $bind = []; $applied = [];
        foreach ($tab['filters'] as $f) {
            $v = trim((string)($params[$f['param']] ?? ''));
            if ($v === '') { continue; }
            $col = '`x`.`' . $f['field'] . '`';
            if ($f['type'] === 'date') { $where[] = "$col {$f['operator']} ?"; $bind[] = $v; }
            elseif ($f['operator'] === '=') { $where[] = "LOWER($col) = ?"; $bind[] = strtolower($v); }
            else { $where[] = "$col LIKE ?"; $bind[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v) . '%'; }
            $applied[] = ['label' => $f['label'], 'value' => $v];
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $db = ApDb::get();
        $total = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM ($source) x$w", $bind)['n'] ?? 0);
        $totals = [];
        if ($def['totals'] && $total) {
            $sel = implode(', ', array_map(static fn ($f) => 'COALESCE(SUM(`x`.`' . $f . '`), 0) AS `' . $f . '`', $def['totals']));
            $row = $db->fetchOne("SELECT $sel FROM ($source) x$w", $bind) ?: [];
            foreach ($def['totals'] as $f) { $totals[$f] = round((float)($row[$f] ?? 0), 2); }
        }
        $order = implode(', ', array_map(static fn ($o) => '`x`.`' . $o[0] . '` ' . $o[1], $def['order']));
        $lim = $limit > 0 ? min($limit, self::EXPORT_ROWS) : self::EXPORT_ROWS;
        $rows = $total ? $db->fetchAll("SELECT * FROM ($source) x$w ORDER BY $order LIMIT " . (int)$lim, $bind) : [];
        $cols = array_map(static fn ($c) => ['field' => $c[0], 'label' => $c[1], 'type' => $c[2], 'total' => in_array($c[0], $def['totals'], true)], $def['columns']);
        $keep = array_column($cols, 'field');
        $rows = array_map(static fn ($r) => array_intersect_key($r, array_flip($keep)), $rows);
        return ['code' => $code, 'name' => $tab['name'], 'tab' => $tab['tab'], 'columns' => $cols, 'rows' => $rows, 'total' => $total, 'shown' => count($rows), 'totals' => $totals, 'from' => $from, 'to' => $to, 'applied' => $applied,
            'company' => (string)ApSettings::get('company_name', 'All Pest Hygiene Solutions'), 'generated' => gmdate('Y-m-d H:i') . ' UTC'];
    }

    private static function cell(array $col, mixed $v): string
    {
        if ($v === null || $v === '') { return ''; }
        switch ($col['type']) {
            case 'bool': return (string)$v === '1' ? 'Yes' : 'No';
            case 'money': return number_format((float)$v, 2);
            case 'num': return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
            case 'int': return (string)(int)$v;
            case 'date': $s = substr((string)$v, 0, 10); return self::dateOk($s) ? (new DateTimeImmutable($s))->format('j M Y') : (string)$v;
            default: return (string)$v;
        }
    }

    private static function periodText(array $r): string
    {
        $p = [];
        if ($r['from'] !== '' || $r['to'] !== '') { $p[] = 'Period: ' . ($r['from'] !== '' ? $r['from'] : 'start') . ' to ' . ($r['to'] !== '' ? $r['to'] : 'today'); }
        foreach ($r['applied'] as $a) { if (!in_array($a['label'], ['From', 'To'], true)) { $p[] = $a['label'] . ': ' . $a['value']; } }
        return $p ? implode('   |   ', $p) : 'All records';
    }

    /** @param array<string,mixed> $r a run() result with every row */
    public static function xlsx(array $r): string
    {
        $x = NuXlsx::create($r['name']);
        $s = $x->sheet(mb_substr($r['tab'], 0, 28));
        $s->header(array_column($r['columns'], 'label'), ['bold' => true, 'bg' => 'E5E7EB', 'border' => 'thin', 'wrap' => true]);
        foreach ($r['rows'] as $row) {
            $out = [];
            foreach ($r['columns'] as $c) {
                $v = $row[$c['field']] ?? null;
                if ($v !== null && $v !== '' && in_array($c['type'], ['num', 'money', 'int'], true)) { $v = $c['type'] === 'int' ? (int)$v : (float)$v; }
                elseif ($c['type'] === 'bool') { $v = $v === null || $v === '' ? '' : ((string)$v === '1' ? 'Yes' : 'No'); }
                $out[] = $v;
            }
            $s->row($out, ['border' => 'thin']);
        }
        if ($r['totals']) {
            $tot = [];
            foreach ($r['columns'] as $i => $c) { $tot[] = $i === 0 ? 'TOTAL' : ($c['total'] ? $r['totals'][$c['field']] : ''); }
            $s->row($tot, ['bold' => true, 'border' => 'thin']);
        }
        $s->autoWidth();
        $d = $x->sheet('Details');
        $d->row([$r['company']], ['bold' => true, 'size' => 14]);
        $d->row([$r['name']], ['bold' => true]);
        $d->row([self::periodText($r)]);
        $d->row(['Rows: ' . $r['total']]);
        $d->row(['Generated ' . $r['generated']], ['italic' => true, 'color' => '64748B']);
        $d->width('A', 60);
        return $x->toString();
    }

    private static function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

    /** @param array<string,mixed> $r a run() result with every row */
    public static function pdf(array $r): string
    {
        $pdf = new ApInvoicePdfDoc('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->footerText = $r['company'] . '  |  ' . $r['name'] . '  |  Generated ' . $r['generated'];
        $pdf->SetCreator('Nuvis StudioX'); $pdf->SetTitle($r['name']);
        $pdf->setPrintHeader(false); $pdf->setPrintFooter(true);
        $pdf->SetMargins(10, 12, 10); $pdf->SetAutoPageBreak(true, 16);
        $pdf->AddPage();
        $weight = ['text' => 1.5, 'badge' => 0.9, 'date' => 0.95, 'num' => 0.8, 'int' => 0.55, 'money' => 0.9, 'bool' => 0.7];
        $sum = array_sum(array_map(static fn ($c) => $weight[$c['type']], $r['columns']));
        $w = array_map(static fn ($c) => round(100 * $weight[$c['type']] / $sum, 2), $r['columns']);
        $align = static fn ($c) => in_array($c['type'], ['num', 'int', 'money'], true) ? 'right' : 'left';
        $h = '<h1 style="color:#14532d;font-size:17pt">' . self::h($r['name']) . '</h1><p style="color:#475569;font-size:9pt">' . self::h($r['company']) . '<br>' . self::h(self::periodText($r)) . '<br>' . $r['total'] . ' record' . ($r['total'] === 1 ? '' : 's') . '</p>';
        if (!$r['rows']) { return self::finish($pdf, $h . '<p style="color:#64748b">Nothing matches these filters.</p>'); }
        $h .= '<table cellpadding="3" border="0"><thead><tr style="background-color:#e8f3ec;font-weight:bold">';
        foreach ($r['columns'] as $i => $c) { $h .= '<td width="' . $w[$i] . '%" align="' . $align($c) . '">' . self::h($c['label']) . '</td>'; }
        $h .= '</tr></thead>';
        foreach ($r['rows'] as $n => $row) {
            $h .= '<tr' . ($n % 2 ? ' style="background-color:#f7faf8"' : '') . '>';
            foreach ($r['columns'] as $i => $c) { $h .= '<td width="' . $w[$i] . '%" align="' . $align($c) . '">' . self::h(mb_substr(self::cell($c, $row[$c['field']] ?? null), 0, 60)) . '</td>'; }
            $h .= '</tr>';
        }
        if ($r['totals']) {
            $h .= '<tr style="background-color:#e8f3ec;font-weight:bold">';
            foreach ($r['columns'] as $i => $c) { $h .= '<td width="' . $w[$i] . '%" align="' . $align($c) . '">' . ($i === 0 ? 'TOTAL' : ($c['total'] ? self::cell($c, $r['totals'][$c['field']]) : '')) . '</td>'; }
            $h .= '</tr>';
        }
        return self::finish($pdf, $h . '</table>');
    }

    private static function finish(ApInvoicePdfDoc $pdf, string $html): string
    {
        $pdf->SetFont('helvetica', '', 7.5);
        $pdf->writeHTML($html, true, false, true, false, '');
        return $pdf->Output('', 'S');
    }
}
