<?php
declare(strict_types=1);

require_once __DIR__ . '/ApBranding.php';

require_once dirname(__DIR__, 2) . '/lib/tcpdf/tcpdf.php';

/** Renders a certificate's canonical data (see ApCertificates::data) as a PDF string. Certificates are never stored as files. */
final class ApCertificateRenderer
{
    /** 2026-11-27 18:51 -> 27/11/2026 (display only; the stored data and its hash are unchanged). */
    private static function dmy(string $v): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) ? "$m[3]/$m[2]/$m[1]" : $v;
    }

    public static function render(array $d): string
    {
        $e = fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lab = fn (string $t): string => '<span style="font-size:7pt;color:#222"><b>' . $e($t) . '</b></span>';
        // A form row: right-aligned label cell then value cell, as on the methodology form.
        $row = fn (string $label, $value): string => '<tr><td width="30%" align="right" style="background-color:#f2f2f2">' . $lab($label) . '</td><td width="70%">' . nl2br($e($value)) . '</td></tr>';
        $pair = fn (string $l1, $v1, string $l2, $v2): string => '<tr><td width="30%" align="right" style="background-color:#f2f2f2">' . $lab($l1) . '</td><td width="25%">' . $e($v1) . '</td><td width="20%" align="right" style="background-color:#f2f2f2">' . $lab($l2) . '</td><td width="25%">' . $e($v2) . '</td></tr>';
        $sec = fn (string $t): string => '<p style="font-size:10pt;color:#2e5b9a"><b>' . $e($t) . '</b></p>';
        $box = fn (string $label, bool $on): string => '<span style="font-family:dejavusans">' . ($on ? '☒' : '☐') . '</span> ' . $e($label);
        $unit = fn (string $label, $value, string $u): string => '<td width="15%" align="right" style="background-color:#f2f2f2">' . $lab($label) . '</td><td width="10%">' . $e($value) . '</td><td width="8%"><span style="font-family:dejavusans;font-size:7pt">' . $e($u) . '</span></td>';
        $c = $d['consignment'] ?? [];
        $s = $d['schedule'] ?? [];
        $a = $d['applied'] ?? [];
        $t = $d['times'] ?? [];
        $pp = $d['place_parts'] ?? [];
        $targets = (array)($d['targets'] ?? []);
        $enc = (string)($d['enclosure_type'] ?? '');

        $html = (!empty($d['_branding'])
            ? ApBranding::headerHtml((array)$d['_branding'])
            : '<h2 style="text-align:center">' . $e($d['provider']['name'] ?? '') . '</h2><p style="text-align:center">' . nl2br($e($d['provider']['address'] ?? '')) . '</p>')
            . '<p style="text-align:right">' . $lab('Date issued (dd/mm/yyyy)') . ' <b>' . $e(self::dmy($d['issued_at'] ?? '')) . '</b></p>'
            . '<h3 style="color:#2e5b9a">Treatment certificate – Methyl bromide fumigation</h3>'
            . '<table border="1" cellpadding="3"><tr style="background-color:#e5e5e5"><td width="50%">' . $lab('Certificate number') . '<br/><b>' . $e($d['number'] ?? '') . '</b></td><td width="50%">' . $lab('Treatment provider ID number') . '<br/><b>' . $e($d['provider']['provider_id'] ?? '') . '</b></td></tr></table>'
            . $sec('Consignment details') . '<table border="1" cellpadding="3">'
            . $row('Consignment link (container numbers if applicable)', $c['container_no'] ?? '') . $row('Seal number(s) (if applicable)', $c['seal_no'] ?? '')
            . $row('Client name', $d['client']['name'] ?? '') . $row('Client address', $d['client']['address'] ?? '')
            . $row('Commodity description', $c['commodity'] ?? '')
            . $pair('Commodity country of origin', $c['origin'] ?? '', 'Commodity quantity', $c['quantity'] ?? '')
            . $pair('Port of loading', $c['port_of_loading'] ?? '', 'Destination country', $c['destination'] ?? '') . '</table><br/>'
            . '<table border="1" cellpadding="3"><tr><td width="50%">' . $sec('Target of fumigation (pick all that apply)') . $box('Commodity', in_array('commodity', $targets, true)) . '  ' . $box('Container', in_array('container', $targets, true)) . '  '
            . $box('Packaging', in_array('packaging', $targets, true)) . '<br/>' . $box('Other (provide details): ' . ($d['target_other'] ?? ''), in_array('other', $targets, true)) . '</td>'
            . '<td width="50%">' . $sec('Enclosure type (pick one)') . $box('Sheeted enclosure', in_array($enc, ['sheeted', 'container_stack'], true)) . '  ' . $box('Fumigation chamber', $enc === 'chamber') . '  '
            . $box('Un-sheeted container', $enc === 'container') . '<br/>' . $box('Other (provide details): ' . ($d['enclosure_other'] ?? ''), $enc === 'other') . '</td></tr></table>'
            . $sec('Treatment schedule (prescribed/specified treatment schedule)') . '<table border="1" cellpadding="3"><tr>'
            . $unit('Dose rate', $s['dose_rate'] ?? '', '(g/m³)') . $unit('Exposure period', $s['exposure_hours'] ?? '', '(hours)') . $unit('Temperature', $s['min_temp_c'] ?? '', '(°C)') . '</tr></table>'
            . $sec('Fumigation details (treatment applied)') . '<table border="1" cellpadding="3"><tr>'
            . $unit('Applied dose', $a['dose_rate_used'] ?? '', '(g/m³)') . $unit('Exposure period', $a['exposure_hours'] ?? '', '(hours)') . $unit('Temperature', $a['forecast_min_c'] ?? '', '(°C)') . '</tr></table>'
            . '<table border="1" cellpadding="3">'
            . $row('Place of fumigation (Full address): Street address', $pp['street'] ?? '') . $row('Suburb/town/city', $pp['suburb'] ?? '')
            . $pair('Country', $pp['country'] ?? '', 'Postcode', $pp['postcode'] ?? '')
            . $row('Date and time fumigation commenced (dd/mm/yyyy – HH:MM) am/pm', ($t['start_point_at'] ?? '') . ' (Fiji time)')
            . $row('Date and time fumigation completed (dd/mm/yyyy – HH:MM) am/pm', ($t['ventilation_at'] ?? '') . ' (Fiji time)')
            . $row('Final TLV reading (ppm)', trim(($d['tlv_ppm'] ?? '') . ' ' . (($d['tlv_at'] ?? '') !== '' ? 'at ' . $d['tlv_at'] : ''))) . '</table>'
            . $sec('Declaration') . '<p>I, the fumigator-in-charge declare:<br/>' . nl2br($e($d['declaration'] ?? '')) . '</p>';
        $sig = $d['signatures']['fumigator'] ?? [];
        $img = $d['_assets']['fumigator_png'] ?? null;
        $html .= '<table border="1" cellpadding="3"><tr><td width="30%" align="right" style="background-color:#f2f2f2">' . $lab('Signature (sign your name)') . '</td><td width="70%">' . ($img && is_file($img) ? '<img src="' . $e($img) . '" height="40"/>' : '<br/><br/>') . '</td></tr>'
            . $row('Full name', $sig['name'] ?? '') . $pair('Date (dd/mm/yyyy)', self::dmy($sig['signed_at'] ?? ''), 'Accreditation number', $d['accreditation_no'] ?? '') . '</table>';
        $osig = $d['signatures']['officer'] ?? [];
        if ($osig) {
            $oimg = $d['_assets']['officer_png'] ?? null;
            $html .= '<p><b>Supervising Biosecurity officer</b><br/>' . ($oimg && is_file($oimg) ? '<img src="' . $e($oimg) . '" height="40"/><br/>' : '') . $e($osig['name'] ?? '') . ', ' . $e($osig['designation'] ?? '') . '<br/>' . $e(self::dmy($osig['signed_at'] ?? '')) . '</p>';
        } else {
            // Left empty on purpose: the officer signs and applies the official stamp in Acrobat after the technician issues the certificate.
            $html .= '<table border="1" cellpadding="3"><tr><td width="30%" align="right" style="background-color:#f2f2f2">' . $lab('Supervising Biosecurity officer: signature and official stamp') . '</td><td width="70%" height="70"></td></tr>'
                . '<tr><td align="right" style="background-color:#f2f2f2">' . $lab('Name, designation and date') . '</td><td></td></tr></table>';
        }
        $html .= $sec('Additional declarations') . '<p>' . nl2br($e($d['additional_declarations'] ?? '')) . '</p><hr/><p></p><hr/>';

        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Fumigation certificate ' . ($d['number'] ?? ''));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 8, 15);
        $pdf->SetAutoPageBreak(true, 8);
        $pdf->SetFont('helvetica', '', 8, '', true);
        $pdf->AddPage();
        $pdf->writeHTML($html, true, false, true, false, '');
        if (!empty($d['_verify_url'])) {
            // The QR points at the live verification page, so a printed or forwarded copy can always be checked.
            if ($pdf->GetY() > 255) { $pdf->AddPage(); }
            $y = $pdf->GetY() + 2;
            $pdf->write2DBarcode((string)$d['_verify_url'], 'QRCODE,M', 15, $y, 26, 26, ['border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false], 'N');
            $pdf->SetFont('helvetica', '', 8, '', true);
            $pdf->SetXY(44, $y + 4);
            $pdf->MultiCell(140, 4, 'Scan to verify this certificate (' . ($d['number'] ?? '') . ') live. A certificate is valid only while the verification page confirms it.', 0, 'L', false, 1);
        }
        return $pdf->Output('', 'S');
    }
}
