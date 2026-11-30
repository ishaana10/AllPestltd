<?php
declare(strict_types=1);

require_once __DIR__ . '/ApBranding.php';

require_once dirname(__DIR__, 2) . '/lib/tcpdf/tcpdf.php';

/** Renders ApRof::document() as a PDF laid out like the methodology v3.0 record of fumigation (sections A to E). Times are shown in Fiji time. */
/** TCPDF page with the methodology's footer line and page number (non-perishable form). */
final class ApRofPdfDoc extends TCPDF
{
    public bool $formFooter = false;

    public function Footer(): void
    {
        if (!$this->formFooter) { return; }
        $this->SetY(-14);
        $this->SetFont('helvetica', '', 9);
        $this->Cell(0, 5, 'Department of Agriculture, Fisheries and Forestry', 0, 1, 'C');
        $this->Cell(0, 5, (string)$this->getAliasNumPage(), 0, 0, 'C');
    }
}

final class ApRofRenderer
{
    private static function fiji(?string $utc): string
    {
        if ($utc === null || $utc === '') { return ''; }
        try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Pacific/Fiji'))->format('d/m/Y H:i'); } catch (Throwable $e) { return $utc; }
    }

    private static function fijiDt(?string $utc): ?DateTimeImmutable
    {
        if ($utc === null || $utc === '') { return null; }
        try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Pacific/Fiji')); } catch (Throwable $e) { return null; }
    }

    private static function dm(?string $utc): string { $x = self::fijiDt($utc); return $x ? $x->format('d/m') : ''; }

    private static function hm(?string $utc): string { $x = self::fijiDt($utc); return $x ? $x->format('h:i') . ' ' . $x->format('a') : ''; }

    private static function esc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    private static function box(string $label, bool $on): string
    {
        return '<span style="font-family:dejavusans">' . ($on ? '☒' : '☐') . '</span> ' . self::esc($label);
    }

    private static function lab(string $t): string { return '<span style="font-size:6.5pt;color:#333">' . self::esc($t) . '</span>'; }

    /** A label-over-value cell, as the form prints them. */
    private static function cell(string $label, $value, string $w, int $colspan = 1): string
    {
        return '<td width="' . $w . '"' . ($colspan > 1 ? ' colspan="' . $colspan . '"' : '') . '>' . self::lab($label) . '<br/>' . nl2br(self::esc($value)) . '</td>';
    }

    private static function bar(string $t, int $cols): string
    {
        return '<tr><td colspan="' . $cols . '" style="background-color:#d9d9d9"><b>' . self::esc($t) . '</b></td></tr>';
    }

    /**
     * The monitoring-readings grid shared by both forms: five numbered location columns, equilibrium, standard, date, time, initials,
     * with Start / During / End bands. One row per reading set per container; each band always prints at least one row.
     * @param array<int,array<string,mixed>> $sets ApRof::document()['D']['reading_sets'] @param array<string,string> $names container id => number
     */
    public static function readingGrid(array $sets, array $names): string
    {
        $bands = ['start_point' => 'Start', 'exposure' => 'During', 'end_exposure' => 'End'];
        $h = '<table border="1" cellpadding="2"><tr style="background-color:#f2f2f2"><td width="7%"></td>';
        for ($n = 1; $n <= 5; $n++) { $h .= '<td width="6%" align="center"><b>' . $n . '</b></td>'; }
        $h .= '<td width="15%">' . self::lab('Equilibrium result (%)') . '</td><td width="13%">' . self::lab('Standard (g/m³)') . '</td><td width="10%">' . self::lab('Date (dd/mm)') . '</td><td width="12%">' . self::lab('Time (hh:mm)') . '</td><td width="13%">' . self::lab("Fumigator/s initials") . '</td></tr>';
        foreach ($bands as $stage => $label) {
            $rows = [];
            foreach ($sets as $set) {
                if ((string)$set['stage'] !== $stage) { continue; }
                $by = [];
                foreach ((array)($set['values'] ?? []) as $x) { $by[(string)$x['container_id']][] = $x; }
                if (!$by) { $by = ['' => []]; }
                foreach ($by as $cid => $vals) { $rows[] = [$set, (string)$cid, $vals]; }
            }
            if (!$rows) { $rows[] = [null, '', []]; }
            foreach ($rows as $i => [$set, $cid, $vals]) {
                $cols = array_fill(1, 5, '');
                $free = 1;
                foreach ($vals as $x) {
                    $loc = (int)$x['location'];
                    if ($loc < 1 || $loc > 5) { while ($free <= 5 && $cols[$free] !== '') { $free++; } $loc = min($free, 5); }
                    $cols[$loc] = (string)$x['value'];
                }
                $h .= '<tr><td width="7%">' . ($i === 0 ? '<b>' . $label . '</b>' : '') . ($cid !== '' && count($names) > 1 ? '<br/><span style="font-size:5.5pt">' . self::esc($names[$cid] ?? '') . '</span>' : '') . '</td>';
                foreach ($cols as $v) { $h .= '<td width="6%">' . self::esc($v) . '</td>'; }
                $first = $i === 0 || $cid === '';
                $h .= '<td width="15%">' . ($set && $first ? self::esc($set['equilibrium_pct']) : '') . '</td><td width="13%">' . ($set && $first ? self::esc($set['standard']) : '') . '</td><td width="10%">' . ($set ? self::dm($set['taken_at']) : '')
                    . '</td><td width="12%">' . ($set ? self::hm($set['taken_at']) : '') . '</td><td width="13%">' . ($set ? self::esc($set['initials']) : '') . '</td></tr>';
            }
        }
        return $h . '</table>';
    }

    /** @param array<string,mixed> $d ApRof::document() output, optionally with '_assets' and '_branding' */
    public static function render(array $d): string
    {
        return ($d['variant'] ?? '') === 'perishable' ? self::legacy($d) : self::renderGeneral($d);
    }

    private static function renderGeneral(array $d): string
    {
        $e = fn ($v): string => self::esc($v);
        $A = $d['A'] ?? []; $B = $d['B'] ?? []; $C = $d['C'] ?? []; $D = $d['D'] ?? []; $E = $d['E'] ?? [];
        $cell = fn (string $l, $v, string $w, int $cs = 1): string => self::cell($l, $v, $w, $cs);
        $yn = fn ($v): string => $v === null ? '' : ((int)$v === 1 ? 'Yes' : 'No');
        $targets = (array)($B['targets'] ?? []);
        $enc = (string)($C['enclosure_type'] ?? '');
        $names = [];
        foreach ((array)($B['containers'] ?? []) as $c) { $names[(string)$c['id']] = (string)$c['container_no']; }
        $s = $C['schedule'] ?? [];
        $ctrl = ($C['fumigation_type'] ?? '') === 'controlled';
        $vol = (float)($C['volume_m3'] ?? 0);

        $h = (!empty($d['_branding']) ? ApBranding::headerHtml((array)$d['_branding']) : '')
            . '<table border="1" cellpadding="3"><tr><td style="background-color:#000;color:#fff"><b>' . $e($d['title'] ?? '') . '</b></td></tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section A: Fumigator in charge', 2) . '<tr>' . $cell('Full Name', $A['full_name'] ?? '', '60%') . $cell('Accreditation number (if applicable)', $A['accreditation_no'] ?? '', '40%') . '</tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section B: Job details', 2)
            . '<tr><td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Treatment provider ID') . '<br/>' . $e($B['provider_id'] ?? '') . '</td></tr><tr><td>' . self::lab('Job identification number') . '<br/>' . $e($B['job_no'] ?? '') . '</td></tr></table></td>'
            . $cell('Client name/details', $B['client'] ?? '', '50%') . '</tr>'
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Location of fumigation</b></td></tr>'
            . '<tr><td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Street address') . '<br/>' . $e($B['street'] ?? '') . '</td></tr><tr><td>' . self::lab('Suburb/town/city') . '<br/>' . $e($B['suburb'] ?? '') . '</td></tr><tr><td>' . self::lab('Country') . ' ' . $e($B['country'] ?? '') . '   ' . self::lab('Postcode') . ' ' . $e($B['postcode'] ?? '') . '</td></tr></table></td>'
            . '<td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Description of consignment') . '<br/>' . nl2br($e($B['description'] ?? '')) . '</td></tr><tr><td>' . self::lab('Target of fumigation') . '<br/>' . self::box('Commodity', in_array('commodity', $targets, true)) . '  ' . self::box('Container', in_array('container', $targets, true)) . '  '
            . self::box('Packaging', in_array('packaging', $targets, true)) . '<br/>' . self::box('Other: ' . ($B['target_other'] ?? ''), in_array('other', $targets, true)) . '</td></tr></table></td></tr>'
            . '<tr>' . $cell('Consignment identification/Container numbers', implode(', ', array_map(fn ($c) => $c['container_no'] . (!empty($c['seal_no']) ? ' (seal ' . $c['seal_no'] . ')' : ''), (array)($B['containers'] ?? []))), '100%', 2) . '</tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section C: Fumigation details', 4)
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Specified treatment schedule</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Enclosure type (select one)</b></td></tr>'
            . '<tr>' . $cell('Dose rate (g/m³)', $s['dose_rate'] ?? '', '25%') . $cell('Exposure period (hrs)', $s['exposure_hours'] ?? '', '25%')
            . '<td width="50%" colspan="2">' . self::box('Sheeted enclosure', in_array($enc, ['sheeted', 'container_stack'], true)) . '  ' . self::box('Fumigation chamber', $enc === 'chamber') . '<br/>' . self::box('Un-sheeted container(s)', $enc === 'container') . '  ' . self::box('Other: ' . ($C['enclosure_other'] ?? ''), $enc === 'other') . '</td></tr>'
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Consignment suitability (Section 3 of the methodology)</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Enclosure volume</b></td></tr>'
            . '<tr><td colspan="2">' . self::lab('Was the consignment suitable for fumigation?') . '<br/>' . self::box('Yes – consignment suitable', ($C['suitable'] ?? null) === 1) . '  ' . self::box('No – remedial action taken', ($C['suitable'] ?? null) === 0) . '</td>'
            . $cell('Length / Height / Width (m)', trim(($C['length_m'] ?? '') . ' / ' . ($C['height_m'] ?? '') . ' / ' . ($C['width_m'] ?? '')), '50%', 2) . '</tr>'
            . '<tr>' . $cell('If no, what action?', $C['remedial_action'] ?? '', '50%', 2) . $cell('Total volume (m³)', $C['volume_m3'] ?? '', '50%', 2) . '</tr>'
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Fumigation type (select one)</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Dose</b></td></tr>'
            . '<tr><td colspan="2">' . self::box('Ambient temperature: Forecast min temp ' . ($ctrl ? '' : ($C['forecast_min_c'] ?? '')) . ' °C', !$ctrl) . '<br/>' . self::box('Controlled temperature: Min enclosure temp ' . ($ctrl ? ($C['min_enclosure_temp_c'] ?? '') : '') . ' °C', $ctrl) . '</td>'
            . '<td colspan="2">' . self::lab('Dose rate used (g/m³)') . ' ' . $e($C['dose_rate_used'] ?? '') . '<br/>' . self::lab('Calculated dose (g)') . ' ' . $e($C['calculated_dose_g'] ?? '') . '<br/>' . self::lab('If yes (chloropicrin) %') . ' ' . $e(!empty($C['chloropicrin']) ? $C['chloropicrin_pct'] : '') . '</td></tr>'
            . '<tr><td colspan="2">' . self::lab('Heaters used?') . ' ' . self::box('Yes', ($C['heaters_used'] ?? null) === 1) . ' ' . self::box('No', ($C['heaters_used'] ?? null) === 0) . '</td>' . $cell('Amount CH<sub>3</sub>Br applied (g)', $C['applied_g'] ?? '', '50%', 2) . '</tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section D: Concentration readings   Monitoring readings by locations - each reading must be initialled by the fumigator(s) who took the reading', 1)
            . '<tr>' . $cell('Serial number(s) of monitoring device(s)', implode(', ', (array)($D['serials'] ?? [])), '100%') . '</tr>'
            . '<tr><td>' . self::lab('Time and date: Fumigant injection finished') . ' <b>' . $e(self::dm($D['injected_at'] ?? null) . ' ' . self::hm($D['injected_at'] ?? null)) . '</b></td></tr></table>'
            . self::readingGrid((array)($D['reading_sets'] ?? []), $names)
            . '<table border="1" cellpadding="3"><tr><td>' . self::lab('Time and date: Enclosure ventilation start') . ' <b>' . $e(self::dm($D['ventilation_at'] ?? null) . ' ' . self::hm($D['ventilation_at'] ?? null)) . '</b></td></tr>'
            . '<tr><td>' . self::lab('Final TLV readings (all)') . ' ' . $e(implode('   ', array_map(fn ($t) => ($t['ppm'] === null ? '-' : $t['ppm']) . ' ppm' . (count($names) > 1 ? ' (' . $t['container_no'] . ')' : ''), (array)($D['tlv'] ?? [])))) . '</td></tr></table>'
            . self::topUpTable($D, $vol)
            . '<table border="1" cellpadding="3">' . self::bar('Section E: Fumigator declaration – To be completed by the fumigator in charge named in Section A of this record', 3)
            . '<tr><td colspan="3">I, the fumigator-in-charge declare that the fumigation was conducted in accordance with the treatment schedule and all the requirements in the Methyl Bromide Fumigation Methodology, and the information I have provided is true and correct.</td></tr>';
        $assets = (array)($d['_assets'] ?? []);
        $fsig = null; $osig = null;
        foreach ((array)($E['signatures'] ?? []) as $sg) { if ($sg['role'] === 'officer') { $osig = $sg; } else { $fsig = $sg; } }
        $img = fn ($role) => !empty($assets[$role]) && is_file($assets[$role]) ? '<img src="' . $e($assets[$role]) . '" height="30"/>' : '';
        $h .= '<tr><td width="50%">' . self::lab('Signature') . '<br/>' . ($img('fumigator') ?: '<br/>') . ($fsig ? '<br/>' . $e($fsig['signer_name']) : '') . '</td><td width="50%" colspan="2">' . self::lab('Date (dd/mm/yyyy)') . '<br/>' . $e($fsig ? (self::fijiDt($fsig['signed_at'])?->format('d/m/Y') ?? '') : '') . '</td></tr>'
            . '<tr><td width="30%">' . self::lab('Government officer if supervised') . '</td><td width="35%">' . self::lab('Name') . ' ' . $e($osig['signer_name'] ?? ($E['officer']['full_name'] ?? '')) . '</td><td width="35%">' . self::lab('Signature') . ' ' . $img('officer') . '</td></tr></table>';

        $pdf = new ApRofPdfDoc('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->formFooter = true;
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Record of fumigation');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(12, 10, 12);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->SetFont('helvetica', '', 8, '', true);
        $pdf->AddPage();
        $pdf->writeHTML($h, true, false, true, false, '');
        return $pdf->Output('', 'S');
    }

    /** Top-up details: amount in g/m³ (grams added / enclosure volume), time, and the readings of the first set taken after the top-up (blank if none). */
    private static function topUpTable(array $D, float $vol): string
    {
        $has = !empty($D['topup_at']);
        $amount = ($has && $vol > 0) ? rtrim(rtrim(number_format((float)$D['topup_g'] / $vol, 2, '.', ''), '0'), '.') : '';
        $conc = '';
        if ($has) {
            $after = array_values(array_filter((array)($D['reading_sets'] ?? []), fn ($x) => strcmp((string)$x['taken_at'], (string)$D['topup_at']) > 0));
            usort($after, fn ($a, $b) => strcmp((string)$a['taken_at'], (string)$b['taken_at']));
            if ($after) { $conc = implode(' / ', array_map(fn ($v) => (string)$v['value'], (array)$after[0]['values'])); }
        }
        return '<table border="1" cellpadding="3">' . self::bar('Top-up details', 3) . '<tr>' . self::cell('Amount (g/m³)', $amount, '34%') . self::cell('Time (hh:mm)', $has ? self::hm((string)$D['topup_at']) : '', '33%') . self::cell('Concentration (g/m³)', $conc, '33%') . '</tr></table>';
    }

    /** @param array<string,mixed> $d ApRof::document() output, optionally with '_assets' => role => image path */
    private static function legacy(array $d): string
    {
        $e = fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $cell = fn (string $label, $value, string $w = '50%'): string => '<td width="' . $w . '"><span style="font-size:7pt;color:#475569">' . $e($label) . '</span><br/>' . nl2br($e($value)) . '</td>';
        $sec = fn (string $t, int $cols = 2): string => '<tr><td colspan="' . $cols . '" style="background-color:#e2e8f0"><b>' . $e($t) . '</b></td></tr>';
        $box = fn (string $label, bool $on): string => ($on ? '[X] ' : '[ ] ') . $e($label);
        $yn = fn ($v): string => $v === null ? '' : ((int)$v === 1 ? 'Yes' : 'No');
        $A = $d['A'] ?? []; $B = $d['B'] ?? []; $C = $d['C'] ?? []; $D = $d['D'] ?? []; $E = $d['E'] ?? [];
        $per = ($d['variant'] ?? '') === 'perishable';
        $targets = (array)($B['targets'] ?? []);
        $enc = (string)($C['enclosure_type'] ?? '');
        $names = [];
        foreach ((array)($B['containers'] ?? []) as $c) { $names[(string)$c['id']] = (string)$c['container_no']; }

        $h = (!empty($d['_branding']) ? ApBranding::headerHtml((array)$d['_branding']) : '') . '<h3 style="text-align:center">' . $e($d['title'] ?? '') . '</h3>';
        $h .= '<table border="1" cellpadding="3">' . $sec('Section A: Fumigator in charge') . '<tr>' . $cell('Full name', $A['full_name'] ?? '') . $cell('Accreditation number (if applicable)', $A['accreditation_no'] ?? '') . '</tr></table><br/>';
        $h .= '<table border="1" cellpadding="3">' . $sec('Section B: Job details')
            . '<tr>' . $cell('Treatment provider ID', $B['provider_id'] ?? '') . $cell('Client name/details', $B['client'] ?? '') . '</tr>'
            . '<tr>' . $cell('Job identification number', $B['job_no'] ?? '') . $cell('Description of consignment', $B['description'] ?? '') . '</tr>'
            . '<tr>' . $cell('Street address', $B['street'] ?? '') . '<td width="50%"><span style="font-size:7pt;color:#475569">Target of fumigation</span><br/>' . $box('Commodity', in_array('commodity', $targets, true)) . ' ' . $box('Container', in_array('container', $targets, true)) . ' '
                . $box('Packaging', in_array('packaging', $targets, true)) . ' ' . $box('Other: ' . ($B['target_other'] ?? ''), in_array('other', $targets, true)) . '</td></tr>'
            . '<tr>' . $cell('Suburb/town/city', $B['suburb'] ?? '') . $cell('Country / postcode', trim(($B['country'] ?? '') . ' ' . ($B['postcode'] ?? ''))) . '</tr>'
            . '<tr>' . $cell('Port of loading', $B['port_of_loading'] ?? '') . $cell('Order reference', $B['order_no'] ?? '') . '</tr>'
            . '<tr><td colspan="2"><span style="font-size:7pt;color:#475569">Consignment identification/Container numbers</span><br/>'
            . $e(implode(', ', array_map(fn ($c) => $c['container_no'] . ($c['seal_no'] ? ' (seal ' . $c['seal_no'] . ')' : ''), (array)($B['containers'] ?? [])))) . '</td></tr></table><br/>';
        $s = $C['schedule'] ?? [];
        $h .= '<table border="1" cellpadding="3">' . $sec('Section C: Fumigation details', 4)
            . '<tr>' . $cell('Specified treatment schedule', $s['name'] ?? '', '25%') . $cell('Dose rate (g/m3)', $s['dose_rate'] ?? '', '25%') . $cell('Exposure period (hrs)', $s['exposure_hours'] ?? '', '25%') . $cell('Temperature (C)', $s['min_temp_c'] ?? '', '25%') . '</tr>'
            . '<tr><td colspan="2"><span style="font-size:7pt;color:#475569">Enclosure type</span><br/>' . $box('Sheeted enclosure', in_array($enc, ['sheeted', 'container_stack'], true)) . ' ' . $box('Fumigation chamber', $enc === 'chamber') . ' '
                . $box('Un-sheeted container(s)', $enc === 'container') . ' ' . $box('Other: ' . ($C['enclosure_other'] ?? ''), $enc === 'other') . '</td>'
                . $cell('Length / height / width (m)', ($C['length_m'] ?? '') . ' / ' . ($C['height_m'] ?? '') . ' / ' . ($C['width_m'] ?? ''), '25%') . $cell('Total volume (m3)', $C['volume_m3'] ?? '', '25%') . '</tr>'
            . '<tr>' . $cell('Consignment suitable for fumigation?', $yn($C['suitable'] ?? null), '25%') . $cell('If no, what action?', $C['remedial_action'] ?? '', '25%') . $cell('Dose rate used (g/m3)', $C['dose_rate_used'] ?? '', '25%') . $cell('Calculated dose (g)', $C['calculated_dose_g'] ?? '', '25%') . '</tr>'
            . '<tr>' . $cell('Fumigation type', ($C['fumigation_type'] ?? '') === 'controlled' ? 'Controlled temperature' : 'Ambient temperature', '25%') . $cell('Forecast min temp (C)', $C['forecast_min_c'] ?? '', '25%')
                . $cell('Min enclosure temp (C)', $C['min_enclosure_temp_c'] ?? '', '25%') . $cell('Heaters used?', $yn($C['heaters_used'] ?? null), '25%') . '</tr>'
            . '<tr>' . $cell('Chloropicrin', !empty($C['chloropicrin']) ? 'Yes, ' . ($C['chloropicrin_pct'] ?? '') . '%' : 'No', '25%') . $cell('Amount CH3Br applied (g)', $C['applied_g'] ?? '', '25%')
                . ($per ? $cell('Retention rate (%) or CT product', trim(($C['retention_pct'] ?? '') . ' ' . ($C['ct_product'] ?? '')), '25%') . $cell('Probe location / load factor max, est (%)', trim(($C['probe_location'] ?? '') . ' ' . ($C['load_factor_max'] ?? '') . ' / ' . ($C['load_factor_est'] ?? '')), '25%') : '<td colspan="2"></td>') . '</tr></table><br/>';
        $h .= '<table border="1" cellpadding="3">' . $sec('Section D: Concentration' . ($per ? ' and temperature' : '') . ' readings', 7)
            . '<tr><td colspan="7"><span style="font-size:7pt;color:#475569">Serial number(s) of monitoring device(s)</span><br/>' . $e(implode(', ', (array)($D['serials'] ?? []))) . '</td></tr>'
            . '<tr><td colspan="7"><span style="font-size:7pt;color:#475569">Fumigant injection finished</span><br/>' . $e(self::fiji($D['injected_at'] ?? null)) . '</td></tr>'
            . '<tr style="background-color:#f1f5f9"><td width="12%"><b>Stage</b></td><td width="16%"><b>Date / time</b></td><td width="14%"><b>Container</b></td><td width="30%"><b>Locations</b></td><td width="10%"><b>Equil. %</b></td><td width="9%"><b>Std g/m3</b></td><td width="9%"><b>Initials</b></td></tr>';
        foreach ((array)($D['reading_sets'] ?? []) as $set) {
            $by = [];
            foreach ((array)$set['values'] as $x) { $by[(string)$x['container_id']][] = $x['location'] . ': ' . $x['value']; }
            if (!$by) { $by = ['' => []]; }
            $first = true;
            foreach ($by as $cid => $vals) {
                $h .= '<tr><td>' . ($first ? $e($set['stage']) : '') . '</td><td>' . ($first ? $e(self::fiji($set['taken_at'])) : '') . '</td><td>' . $e($names[$cid] ?? '') . '</td><td>' . $e(implode('; ', $vals)) . '</td><td>'
                    . ($first ? $e($set['equilibrium_pct']) : '') . '</td><td>' . ($first ? $e($set['standard']) : '') . '</td><td>' . ($first ? $e($set['initials']) : '') . '</td></tr>';
                $first = false;
            }
        }
        if (!$D['reading_sets']) { $h .= '<tr><td colspan="7">No readings recorded.</td></tr>'; }
        $h .= '<tr><td colspan="7"><span style="font-size:7pt;color:#475569">Top-up</span><br/>' . (!empty($D['topup_at']) ? $e($D['topup_g']) . ' g at ' . $e(self::fiji($D['topup_at'])) : 'None') . '</td></tr>'
            . '<tr><td colspan="7"><span style="font-size:7pt;color:#475569">Enclosure ventilation start</span><br/>' . $e(self::fiji($D['ventilation_at'] ?? null)) . '</td></tr>'
            . '<tr><td colspan="7"><span style="font-size:7pt;color:#475569">Final TLV readings (ppm)</span><br/>' . $e(implode('; ', array_map(fn ($t) => $t['container_no'] . ': ' . ($t['ppm'] === null ? '-' : $t['ppm']) . ($t['at'] ? ' at ' . self::fiji($t['at']) : ''), (array)($D['tlv'] ?? [])))) . '</td></tr></table><br/>';
        if ($per) {
            $h .= '<table border="1" cellpadding="3">' . $sec('Temperature readings (C), probes 1 to 7', 9) . '<tr style="background-color:#f1f5f9"><td width="19%"><b>Date / time</b></td>';
            for ($n = 1; $n <= 7; $n++) { $h .= '<td width="9%"><b>' . $n . '</b></td>'; }
            $h .= '<td width="18%"><b>Initials</b></td></tr>';
            foreach ((array)($D['temperatures'] ?? []) as $t) {
                $h .= '<tr><td>' . $e(self::fiji($t['taken_at'])) . '</td>';
                for ($n = 1; $n <= 7; $n++) { $h .= '<td>' . $e($t['values'][$n] ?? '') . '</td>'; }
                $h .= '<td>' . $e($t['initials']) . '</td></tr>';
            }
            if (!$D['temperatures']) { $h .= '<tr><td colspan="9">No temperature readings recorded.</td></tr>'; }
            $h .= '</table><br/>';
        }
        $h .= '<table border="1" cellpadding="3">' . $sec('Section E: Fumigator declaration', 3)
            . '<tr><td colspan="3">I, the fumigator-in-charge declare that the fumigation was conducted in accordance with the treatment schedule and all the requirements in the Methyl Bromide Fumigation Methodology, and the information I have provided is true and correct.</td></tr>';
        $assets = (array)($d['_assets'] ?? []);
        foreach ((array)($E['signatures'] ?? []) as $sig) {
            $img = $assets[$sig['role']] ?? null;
            $h .= '<tr><td width="30%">' . $e($sig['role'] === 'officer' ? 'Government officer if supervised' : 'Fumigator-in-charge') . '</td><td width="40%">' . $e($sig['signer_name']) . ($sig['signer_designation'] ? ', ' . $e($sig['signer_designation']) : '')
                . '<br/>' . $e(self::fiji($sig['signed_at'])) . '</td><td width="30%">' . ($img && is_file($img) ? '<img src="' . $e($img) . '" height="32"/>' : '') . '</td></tr>';
        }
        if (empty($E['signatures'])) { $h .= '<tr><td colspan="3">Not signed.</td></tr>'; }
        $h .= '<tr><td colspan="3"><span style="font-size:7pt;color:#475569">Fumigation result (Pass/Fail)</span><br/>' . $e(implode('; ', array_map(fn ($r) => $r['container_no'] . ': ' . ($r['result'] ?: 'pending'), (array)($E['results'] ?? [])))) . '</td></tr>';
        if (!empty($E['officer']['full_name'])) { $h .= '<tr><td colspan="3"><span style="font-size:7pt;color:#475569">Supervising officer</span><br/>' . $e($E['officer']['full_name']) . ($E['officer']['designation'] ? ', ' . $e($E['officer']['designation']) : '') . '</td></tr>'; }
        $h .= '</table>';

        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Record of fumigation');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 12);
        $pdf->SetFont('helvetica', '', 8, '', true);
        $pdf->AddPage();
        $pdf->writeHTML($h, true, false, true, false, '');
        return $pdf->Output('', 'S');
    }
}
