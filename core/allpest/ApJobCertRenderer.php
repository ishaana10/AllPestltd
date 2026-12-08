<?php
declare(strict_types=1);

require_once __DIR__ . '/ApBranding.php';
require_once dirname(__DIR__, 2) . '/lib/tcpdf/tcpdf.php';

/** Draws the certificate of treatment for a fogging job (A4). Logo and company details come from Settings (ApBranding); times are Fiji local, as entered. */
final class ApJobCertRenderer
{
    private const GREEN = [31, 111, 67];

    private static function when(?string $v): string
    {
        if (!$v || !preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/', $v, $m)) { return ''; }
        $h = (int)$m[4];
        return "$m[3]/$m[2]/$m[1], " . ($h % 12 === 0 ? 12 : $h % 12) . ':' . $m[5] . ' ' . ($h < 12 ? 'AM' : 'PM');
    }

    /** @param array<string,mixed> $c certificate row plus _branding, _sig_tech, _sig_officer */
    public static function render(array $c): string
    {
        $e = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $b = (array)($c['_branding'] ?? []);
        $g = self::GREEN;
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Certificate of treatment ' . ($c['cert_no'] ?? ''));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(16, 14, 16);
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->AddPage();
        $left = 16; $width = 178;

        // Letterhead: logo left, company details right.
        $y0 = 14; $textX = $left;
        if (!empty($b['logo_path']) && is_file((string)$b['logo_path'])) { $pdf->Image((string)$b['logo_path'], $left, $y0, 0, 22, '', '', '', false, 300); $textX = $left + 58; }
        $pdf->SetXY($textX, $y0);
        $pdf->SetTextColor(40, 50, 45);
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->MultiCell($left + $width - $textX, 5, (string)($b['name'] ?? ''), 0, $textX === $left ? 'L' : 'R', false, 1, $textX, $y0);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->SetTextColor(90, 100, 95);
        $contact = array_filter([(string)($b['phone'] ?? ''), (string)($b['email'] ?? ''), (string)($b['website'] ?? '')], static fn ($x) => $x !== '');
        $lines = trim((string)($b['address'] ?? '')) . ($contact ? "\n" . implode('  |  ', $contact) : '') . ((string)($b['provider_id'] ?? '') !== '' ? "\nTreatment provider ID: " . $b['provider_id'] : '');
        if (trim($lines) !== '') { $pdf->MultiCell($left + $width - $textX, 4.2, trim($lines), 0, $textX === $left ? 'L' : 'R', false, 1, $textX); }
        $y = max($pdf->GetY(), $y0 + 22) + 3;
        $pdf->SetDrawColor($g[0], $g[1], $g[2]);
        $pdf->SetLineWidth(0.9);
        $pdf->Line($left, $y, $left + $width, $y);
        $pdf->SetLineWidth(0.2);

        // Title and number.
        $pdf->SetY($y + 6);
        $pdf->SetTextColor($g[0], $g[1], $g[2]);
        $pdf->SetFont('helvetica', 'B', 21);
        $pdf->Cell($width, 10, 'CERTIFICATE OF TREATMENT', 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(100, 110, 105);
        $pdf->Cell($width, 5, 'Pest management and hygiene contract', 0, 1, 'C');
        $pdf->Ln(2);
        $pdf->SetFillColor($g[0], $g[1], $g[2]);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 12);
        $pdf->RoundedRect($left + $width - 42, $pdf->GetY(), 42, 9, 1.5, '1111', 'F');
        $pdf->SetXY($left + $width - 42, $pdf->GetY());
        $pdf->Cell(42, 9, 'No. ' . ($c['cert_no'] ?? ''), 0, 1, 'C');
        $issued = !empty($c['issued_at']) ? self::when((string)$c['issued_at']) : '';
        $pdf->SetTextColor(90, 100, 95);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->SetXY($left, $pdf->GetY() - 8);
        $pdf->Cell(100, 5, $issued !== '' ? 'Date issued: ' . substr($issued, 0, 10) : 'DRAFT - not yet signed by the officer', 0, 1, 'L');
        $pdf->Ln(6);

        // Details grid: shaded label column, value column.
        $rows = [
            ['Agent', $c['agent'] ?? ''], ['Country of origin', $c['origin'] ?? ''], ['Country of destination', $c['destination'] ?? ''],
            ['Container numbers', str_replace("\n", ', ', (string)($c['container_nos'] ?? ''))],
        ];
        $treat = [
            ['Chemical application', $c['chemical'] ?? ''], ['Dose applied', $c['dose'] ?? ''], ['Vessel', $c['vessel'] ?? ''], ['Description', $c['description'] ?? ''],
            ['Areas covered', $c['areas'] ?? ''], ['Place of treatment', $c['place'] ?? ''], ['Duration', $c['duration'] ?? ''],
            ['Date and time of treatment', self::when($c['treated_at'] ?? null)], ['Clearance date and time', self::when($c['cleared_at'] ?? null)],
            ['Method of treatment', $c['method'] ?? ''], ['Technician(s)', $c['technician_names'] ?? ''],
        ];
        $section = static function (TCPDF $pdf, string $title, array $items, array $g, int $left, int $width): void {
            $items = array_values(array_filter($items, static fn ($r) => trim((string)$r[1]) !== ''));
            if (!$items) { return; }
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->SetTextColor($g[0], $g[1], $g[2]);
            $pdf->Cell($width, 7, strtoupper($title), 0, 1, 'L');
            $pdf->SetDrawColor(210, 218, 213);
            $pdf->SetTextColor(35, 45, 40);
            foreach ($items as $i => $r) {
                $pdf->SetFont('helvetica', '', 9.5);
                $h = max(7, $pdf->getStringHeight($width - 60, (string)$r[1]) + 3);
                if ($pdf->GetY() + $h > 270) { $pdf->AddPage(); }
                $y = $pdf->GetY();
                $pdf->SetFillColor(240, 244, 241);
                $pdf->Rect($left, $y, 58, $h, 'DF');
                $pdf->Rect($left + 58, $y, $width - 58, $h, 'D');
                $pdf->SetFont('helvetica', 'B', 8.5);
                $pdf->SetXY($left + 2, $y);
                $pdf->MultiCell(54, $h, (string)$r[0], 0, 'L', false, 0, '', '', true, 0, false, true, $h, 'M');
                $pdf->SetFont('helvetica', '', 9.5);
                $pdf->MultiCell($width - 62, $h, (string)$r[1], 0, 'L', false, 1, $left + 60, $y, true, 0, false, true, $h, 'M');
            }
            $pdf->Ln(4);
        };
        $section($pdf, 'Consignment', $rows, $g, $left, $width);
        $section($pdf, 'Treatment details', $treat, $g, $left, $width);

        // Signatures: technician (stored signature) and the supervising officer (drawn on the pad).
        if ($pdf->GetY() > 220) { $pdf->AddPage(); }
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->SetTextColor($g[0], $g[1], $g[2]);
        $pdf->Cell($width, 7, 'SIGNATURES', 0, 1, 'L');
        $y = $pdf->GetY(); $bw = 86;
        $box = static function (TCPDF $pdf, float $x, float $y, float $w, string $title, ?string $img, string $name, string $sub, string $date): void {
            $pdf->SetDrawColor(210, 218, 213);
            $pdf->Rect($x, $y, $w, 36, 'D');
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->SetTextColor(90, 100, 95);
            $pdf->SetXY($x + 3, $y + 2);
            $pdf->Cell($w - 6, 4, strtoupper($title), 0, 1, 'L');
            if ($img !== null) { $pdf->Image($img, $x + 4, $y + 7, 0, 14, 'PNG', '', '', false, 300); }
            else { $pdf->SetDrawColor(150, 160, 155); $pdf->SetLineStyle(['dash' => '2,2']); $pdf->Line($x + 4, $y + 21, $x + $w - 4, $y + 21); $pdf->SetLineStyle(['dash' => 0]); }
            $pdf->SetFont('helvetica', 'B', 9.5);
            $pdf->SetTextColor(35, 45, 40);
            $pdf->SetXY($x + 3, $y + 23);
            $pdf->Cell($w - 6, 4.5, $name, 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->SetTextColor(90, 100, 95);
            $pdf->SetX($x + 3);
            $pdf->Cell($w - 6, 4, $sub, 0, 1, 'L');
            $pdf->SetX($x + 3);
            $pdf->Cell($w - 6, 4, $date !== '' ? 'Date: ' . $date : '', 0, 1, 'L');
        };
        $first = trim(explode('/', str_replace(',', '/', (string)($c['technician_names'] ?? '')))[0]);
        $box($pdf, $left, $y, $bw, 'Technician', $c['_sig_tech'] ?? null, $first, 'Fumigator / technician in charge', $issued !== '' ? substr($issued, 0, 10) : '');
        $box($pdf, $left + $width - $bw, $y, $bw, 'Biosecurity officer', $c['_sig_officer'] ?? null, (string)($c['officer_name'] ?? ''), (string)($c['officer_designation'] ?? ''), !empty($c['officer_signed_at']) ? substr(self::when((string)$c['officer_signed_at']), 0, 10) : '');
        $pdf->SetY($y + 40);
        $qrY = $pdf->GetY();
        if (!empty($c['_verify_url'])) {
            if ($qrY + 26 > 282) { $pdf->AddPage(); $qrY = $pdf->GetY(); }
            // The QR points at the live verification page, so a printed or forwarded copy can always be checked.
            $pdf->write2DBarcode((string)$c['_verify_url'], 'QRCODE,M', $left, $qrY, 24, 24, ['border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false], 'N');
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->SetTextColor($g[0], $g[1], $g[2]);
            $pdf->SetXY($left + 28, $qrY + 3);
            $pdf->Cell($width - 28, 5, 'Verify this certificate', 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->SetTextColor(90, 100, 95);
            $pdf->SetX($left + 28);
            $pdf->MultiCell($width - 28, 4, 'Scan the code to check certificate ' . ($c['cert_no'] ?? '') . ' live. It is valid only while the verification page says so.', 0, 'L', false, 1);
            $pdf->SetY($qrY + 26);
        }
        $pdf->SetAutoPageBreak(false);
        $pdf->SetFont('helvetica', 'I', 8);
        $pdf->SetTextColor(120, 130, 125);
        $pdf->MultiCell($width, 4, 'This certificate records the treatment named above. Times are Fiji local time. Issued by ' . ($b['name'] ?? '') . '.', 0, 'C');
        return $pdf->Output('', 'S');
    }
}
