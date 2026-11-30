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
    public static function readingGrid(array $sets, array $names, string $sigLabel = 'Fumigator/s initials'): string
    {
        $bands = ['start_point' => 'Start', 'exposure' => 'During', 'end_exposure' => 'End'];
        $h = '<table border="1" cellpadding="2"><tr style="background-color:#f2f2f2"><td width="7%"></td>';
        for ($n = 1; $n <= 5; $n++) { $h .= '<td width="6%" align="center"><b>' . $n . '</b></td>'; }
        $h .= '<td width="15%">' . self::lab('Equilibrium result (%)') . '</td><td width="13%">' . self::lab('Standard (g/m³)') . '</td><td width="10%">' . self::lab('Date (dd/mm)') . '</td><td width="12%">' . self::lab('Time (hh:mm)') . '</td><td width="13%">' . self::lab($sigLabel) . '</td></tr>';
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
        return ($d['variant'] ?? '') === 'perishable' ? self::renderPerishable($d) : self::renderGeneral($d);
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
            . '<tr><td colspan="2">' . self::lab('Heaters used?') . ' ' . self::box('Yes', ($C['heaters_used'] ?? null) === 1) . ' ' . self::box('No', ($C['heaters_used'] ?? null) === 0) . '</td>' . $cell('Amount CH3Br applied (g)', $C['applied_g'] ?? '', '50%', 2) . '</tr></table>'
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

    private static function renderPerishable(array $d): string
    {
        $e = fn ($v): string => self::esc($v);
        $cell = fn (string $l, $v, string $w, int $cs = 1): string => self::cell($l, $v, $w, $cs);
        $A = $d['A'] ?? []; $B = $d['B'] ?? []; $C = $d['C'] ?? []; $D = $d['D'] ?? []; $E = $d['E'] ?? [];
        $targets = (array)($B['targets'] ?? []);
        $names = [];
        foreach ((array)($B['containers'] ?? []) as $c) { $names[(string)$c['id']] = (string)$c['container_no']; }
        $s = $C['schedule'] ?? [];
        $probe = (string)($C['probe_location'] ?? '');
        $sigLab = 'Fumigator(s) signature';

        $h = (!empty($d['_branding']) ? ApBranding::headerHtml((array)$d['_branding']) : '')
            . '<table border="1" cellpadding="3"><tr><td style="background-color:#000;color:#fff"><b>' . $e($d['title'] ?? '') . '</b></td></tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section A: Fumigator in charge', 2) . '<tr>' . $cell('Full Name', $A['full_name'] ?? '', '60%') . $cell('Accreditation number (if applicable)', $A['accreditation_no'] ?? '', '40%') . '</tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section B: Job details', 2)
            . '<tr><td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Treatment provider ID') . '<br/>' . $e($B['provider_id'] ?? '') . '</td></tr><tr><td>' . self::lab('Job identification number') . '<br/>' . $e($B['job_no'] ?? '') . '</td></tr></table></td>'
            . $cell('Client name/details', $B['client'] ?? '', '50%') . '</tr>'
            . '<tr><td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Location of fumigation') . '</td></tr><tr><td>' . self::lab('Street address') . '<br/>' . $e($B['street'] ?? '') . '</td></tr><tr><td>' . self::lab('Suburb/town/city') . '<br/>' . $e($B['suburb'] ?? '') . '</td></tr><tr><td>' . self::lab('Country') . ' ' . $e($B['country'] ?? '') . '   ' . self::lab('Postcode') . ' ' . $e($B['postcode'] ?? '') . '</td></tr></table></td>'
            . '<td width="50%"><table cellpadding="1"><tr><td>' . self::lab('Description of consignment') . '<br/>' . nl2br($e($B['description'] ?? '')) . '</td></tr><tr><td>' . self::lab('Target of fumigation') . '<br/>' . self::box('Commodity', in_array('commodity', $targets, true)) . '  ' . self::box('Container', in_array('container', $targets, true)) . '  '
            . self::box('Packaging', in_array('packaging', $targets, true)) . '<br/>' . self::box('Other: ' . ($B['target_other'] ?? ''), in_array('other', $targets, true)) . '</td></tr></table></td></tr>'
            . '<tr>' . $cell('Consignment identification/Container numbers', implode(', ', array_map(fn ($c) => $c['container_no'] . (!empty($c['seal_no']) ? ' (seal ' . $c['seal_no'] . ')' : ''), (array)($B['containers'] ?? []))), '100%', 2) . '</tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section C: Fumigation details', 4)
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Consignment suitability (section 3 of the methodology)</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Enclosure volume (m³)</b></td></tr>'
            . '<tr><td colspan="2">' . self::lab('Was the consignment suitable for fumigation?') . '<br/>' . self::box('Yes – consignment suitable', ($C['suitable'] ?? null) === 1) . '  ' . self::box('No – remedial action taken', ($C['suitable'] ?? null) === 0) . '</td>'
            . $cell('Length / Height / Width (m)', trim(($C['length_m'] ?? '') . ' / ' . ($C['height_m'] ?? '') . ' / ' . ($C['width_m'] ?? '')), '50%', 2) . '</tr>'
            . '<tr>' . $cell('If no, what action?', $C['remedial_action'] ?? '', '50%', 2) . $cell('Total volume (m³)', $C['volume_m3'] ?? '', '50%', 2) . '</tr>'
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Specified treatment schedule</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Dose</b></td></tr>'
            . '<tr>' . $cell('Dose rate (g/m³)', $s['dose_rate'] ?? '', '25%') . $cell('Exposure period (hrs)', $s['exposure_hours'] ?? '', '25%') . $cell('Dose rate used (g/m³)', $C['dose_rate_used'] ?? '', '50%', 2) . '</tr>'
            . '<tr>' . $cell('Temperature (°C)', $s['min_temp_c'] ?? '', '25%') . $cell('Retention rate (%)', $C['retention_pct'] ?? '', '25%') . $cell('Calculated dose (g)', $C['calculated_dose_g'] ?? '', '50%', 2) . '</tr>'
            . '<tr>' . $cell('or CT product', $C['ct_product'] ?? '', '50%', 2) . '<td colspan="2">' . self::lab('Chloropicrin') . ' ' . self::box('Yes', !empty($C['chloropicrin'])) . ' ' . self::box('No', empty($C['chloropicrin'])) . '   ' . self::lab('If yes: %') . ' ' . $e(!empty($C['chloropicrin']) ? $C['chloropicrin_pct'] : '') . '</td></tr>'
            . '<tr><td colspan="2" style="background-color:#e8e8e8"><b>Temperature probe location</b></td><td colspan="2" style="background-color:#e8e8e8"><b>Load factor</b></td></tr>'
            . '<tr><td colspan="2">' . self::box('Inside packaging', $probe === 'inside_packaging') . '    ' . self::box('Inserted into pulp', $probe === 'pulp') . '</td>'
            . '<td colspan="2">' . self::lab('Maximum') . ' ' . $e($C['load_factor_max'] ?? '') . ' %    ' . self::lab('Estimated') . ' ' . $e($C['load_factor_est'] ?? '') . ' %<br/>' . self::lab('Amount CH3Br applied (g)') . ' ' . $e($C['applied_g'] ?? '') . '</td></tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section D: Concentration and temperature readings', 1)
            . '<tr><td style="background-color:#e8e8e8"><b>Temperature readings (°C)</b> ' . self::lab('Each reading must be signed by the fumigator(s) who took the reading') . '</td></tr></table>'
            . '<table border="1" cellpadding="2"><tr style="background-color:#f2f2f2">';
        for ($n = 1; $n <= 7; $n++) { $h .= '<td width="6.5%" align="center"><b>' . $n . '</b></td>'; }
        $h .= '<td width="12.5%">' . self::lab('Date (dd/mm)') . '</td><td width="14%">' . self::lab('Time (hh:mm)') . '</td><td width="28%">' . self::lab($sigLab) . '</td></tr>';
        $temps = (array)($D['temperatures'] ?? []);
        for ($i = 0, $n = max(3, count($temps)); $i < $n; $i++) {
            $t = $temps[$i] ?? null;
            $h .= '<tr>';
            for ($p = 1; $p <= 7; $p++) { $h .= '<td width="6.5%">' . ($t ? $e($t['values'][$p] ?? '') : '') . '</td>'; }
            $h .= '<td width="12.5%">' . ($t ? self::dm($t['taken_at']) : '') . '</td><td width="14%">' . ($t ? self::hm($t['taken_at']) : '') . '</td><td width="28%">' . ($t ? $e($t['initials']) : '') . '</td></tr>';
        }
        $h .= '</table>'
            . '<table border="1" cellpadding="3"><tr><td style="background-color:#e8e8e8"><b>Monitoring readings by locations</b> ' . self::lab('Each reading must be signed by the fumigator(s) who took the reading') . '</td></tr>'
            . '<tr>' . $cell('Serial number of monitoring device(s)', implode(', ', (array)($D['serials'] ?? [])), '100%') . '</tr>'
            . '<tr><td>' . self::lab('Time and date: Fumigant injection finished') . ' <b>' . $e(self::dm($D['injected_at'] ?? null) . ' ' . self::hm($D['injected_at'] ?? null)) . '</b></td></tr></table>'
            . self::readingGrid((array)($D['reading_sets'] ?? []), $names, $sigLab)
            . '<table border="1" cellpadding="3"><tr><td>' . self::lab('Final TLV readings (all)') . ' ' . $e(implode('   ', array_map(fn ($t) => ($t['ppm'] === null ? '-' : $t['ppm']) . ' ppm' . (count($names) > 1 ? ' (' . $t['container_no'] . ')' : ''), (array)($D['tlv'] ?? [])))) . '</td></tr></table>'
            . '<table border="1" cellpadding="3">' . self::bar('Section E: Fumigator declaration – To be completed by the fumigator in charge named in Section A of this record', 3)
            . '<tr><td colspan="3">I, the fumigator-in-charge declare that the fumigation was conducted in accordance with the treatment schedule and all the requirements in the Methyl Bromide Fumigation Methodology, and the information I have provided is true and correct.</td></tr>';
        $assets = (array)($d['_assets'] ?? []);
        $fsig = null; $osig = null;
        foreach ((array)($E['signatures'] ?? []) as $sg) { if ($sg['role'] === 'officer') { $osig = $sg; } else { $fsig = $sg; } }
        $img = fn ($role) => !empty($assets[$role]) && is_file($assets[$role]) ? '<img src="' . $e($assets[$role]) . '" height="30"/>' : '';
        $h .= '<tr><td width="50%">' . self::lab('Signature') . '<br/>' . ($img('fumigator') ?: '<br/>') . ($fsig ? '<br/>' . $e($fsig['signer_name']) : '') . '</td><td width="50%" colspan="2">' . self::lab('Date (dd/mm/yyyy)') . '<br/>' . $e($fsig ? (self::fijiDt($fsig['signed_at'])?->format('d/m/Y') ?? '') : '') . '</td></tr>'
            . '<tr><td width="30%">' . self::lab('Government officer if supervised') . '</td><td width="35%">' . self::lab('Name') . ' ' . $e($osig['signer_name'] ?? ($E['officer']['full_name'] ?? '')) . '</td><td width="35%">' . self::lab('Signature') . ' ' . $img('officer') . '</td></tr></table>';

        $pdf = new ApRofPdfDoc('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Record of treatment');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(12, 6, 12);
        $pdf->SetAutoPageBreak(true, 4);
        $pdf->SetFont('helvetica', '', 8, '', true);
        $pdf->AddPage();
        $pdf->writeHTML($h, true, false, true, false, '');
        return $pdf->Output('', 'S');
    }
}
