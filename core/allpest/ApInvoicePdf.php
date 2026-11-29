<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/lib/tcpdf/tcpdf.php';

/** Page frame for the invoice: a running footer with the page number. */
final class ApInvoicePdfDoc extends TCPDF
{
    public string $footerText = '';

    public function __construct(...$args)
    {
        parent::__construct(...$args);
        $this->tcpdflink = false;   // no hidden "Powered by" text layer in a customer's invoice
    }

    public function Footer(): void
    {
        $this->SetY(-14);
        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(120, 130, 145);
        $this->Cell(0, 5, $this->footerText, 0, 0, 'L');
        $this->Cell(0, 5, 'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}

/**
 * An invoice as a PDF, laid out like the NuvisERPX invoice (same letterhead, title block, Bill to, items table, totals, notes,
 * how to pay and footer text, in the same positions and colours).
 *
 * Built and returned as a string in memory. It is never written to disk by this class or any caller: it is streamed to the
 * browser or attached to an email and is then gone.
 */
final class ApInvoicePdf
{
    private static function money(float $v): string
    {
        return number_format($v, 2);
    }

    /** "Invoice-AP-INV-2026-00001.pdf": letters, digits, dot and dash only. */
    public static function filename(string $invoiceNo): string
    {
        $slug = trim((string)preg_replace('/[^A-Za-z0-9.]+/', '-', $invoiceNo), '-.');
        return 'Invoice-' . ($slug !== '' ? substr($slug, 0, 50) : 'document') . '.pdf';
    }

    /** "#1e3a8a" to [30, 58, 138]; anything that is not a 6-digit hex colour gives the fallback. */
    public static function rgb(string $hex, array $fallback = [30, 58, 138]): array
    {
        return preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', trim($hex), $m) ? [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])] : $fallback;
    }

    private static function letterhead(ApInvoicePdfDoc $pdf, array $brand): void
    {
        $file = (string)($brand['logo_path'] ?? '');
        $pdf->SetY(15);
        if ($file !== '' && is_file($file) && filesize($file) <= 1572864
            && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif'], true) && @getimagesize($file)) {
            try {
                $pdf->Image($file, 15, 14, 0, 16);
                $pdf->SetY(32);
            } catch (Throwable $e) {
                $pdf->SetY(15);
            }
        }
        $pdf->SetX(15);
        $pdf->SetFont('helvetica', 'B', 14);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(110, 7, (string)($brand['name'] ?? ''), 0, 1);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(90, 100, 115);
        foreach (array_slice(array_filter(array_map('trim', explode("\n", (string)($brand['address'] ?? '')))), 0, 4) as $line) {
            $pdf->Cell(110, 4.5, $line, 0, 1);
        }
        $contact = trim((string)($brand['email'] ?? '') . '  ' . (string)($brand['phone'] ?? ''));
        if ($contact !== '') { $pdf->Cell(110, 4.5, $contact, 0, 1); }
        $web = trim((string)($brand['website'] ?? ''));
        if ($web !== '') { $pdf->Cell(110, 4.5, (string)preg_replace('#^https?://#i', '', $web), 0, 1); }
        $ids = trim(((string)($brand['tin'] ?? '') !== '' ? 'TIN ' . $brand['tin'] : '') . '   ' . ((string)($brand['vat_no'] ?? '') !== '' ? 'VAT reg. ' . $brand['vat_no'] : ''));
        if ($ids !== '') { $pdf->Cell(110, 4.5, $ids, 0, 1); }
    }

    /**
     * @param array $invoice  invoice_no, invoice_date, due_date, subtotal, discount, tax_amount, total, paid_amount, balance, status, notes
     * @param array $items    item_name, description, qty, unit_price, tax_rate, amount
     * @param array $customer name, address, tin
     * @param array $brand    name, address, email, phone, website, tin, vat_no, logo_path, bank_details
     * @param array $tmpl     label_color, footer_notes
     */
    public static function render(array $invoice, array $items, array $customer, array $brand, array $tmpl, string $currency): string
    {
        $label = self::rgb((string)($tmpl['label_color'] ?? ''));
        $pdf = new ApInvoicePdfDoc('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->SetCreator('All Pest');
        $pdf->SetTitle('Invoice ' . (string)$invoice['invoice_no']);
        $pdf->footerText = (string)($brand['name'] ?? '') . ' - Invoice ' . (string)$invoice['invoice_no'];
        $pdf->AddPage();
        self::letterhead($pdf, $brand);

        $pdf->Ln(5);
        $pdf->SetFont('helvetica', 'B', 20);
        $pdf->SetTextColor($label[0], $label[1], $label[2]);
        $pdf->Cell(0, 10, ((float)$invoice['tax_amount'] > 0 ? 'TAX INVOICE' : 'INVOICE'), 0, 1);

        $pdf->SetFont('helvetica', '', 9.5);
        $pdf->SetTextColor(51, 65, 85);
        $meta = [
            ['Invoice no.', '#' . (string)$invoice['invoice_no']],
            ['Date', date('d M Y', strtotime((string)$invoice['invoice_date']))],
            ['Due', !empty($invoice['due_date']) ? date('d M Y', strtotime((string)$invoice['due_date'])) : '-'],
            ['Status', ucwords(str_replace('_', ' ', (string)$invoice['status']))],
        ];
        $top = $pdf->GetY();
        foreach ($meta as [$k, $v]) {
            $pdf->SetFont('helvetica', 'B', 9.5);
            $pdf->Cell(26, 5.5, $k, 0, 0);
            $pdf->SetFont('helvetica', '', 9.5);
            $pdf->Cell(60, 5.5, $v, 0, 1);
        }
        $after = $pdf->GetY();

        $pdf->SetXY(110, $top);
        $pdf->SetFont('helvetica', 'B', 8.5);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(0, 5, 'BILL TO', 0, 1);
        $pdf->SetX(110);
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->MultiCell(85, 5.5, (string)$customer['name'], 0, 'L', false, 1, 110);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(90, 100, 115);
        foreach (array_slice(array_filter(array_map('trim', explode("\n", (string)($customer['address'] ?? '')))), 0, 4) as $line) {
            $pdf->SetX(110);
            $pdf->Cell(85, 4.5, $line, 0, 1);
        }
        if (trim((string)($customer['tin'] ?? '')) !== '') {
            $pdf->SetX(110);
            $pdf->Cell(85, 4.5, 'TIN: ' . (string)$customer['tin'], 0, 1);
        }
        $pdf->SetY(max($after, $pdf->GetY()) + 6);

        $w = [78, 18, 30, 24, 30];
        $head = function () use ($pdf, $w, $label): void {
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->SetFillColor($label[0], $label[1], $label[2]);
            $pdf->SetTextColor(255, 255, 255);
            foreach (['Description', 'Qty', 'Unit price', 'Tax', 'Amount'] as $i => $h) {
                $pdf->Cell($w[$i], 7.5, $h, 0, 0, $i === 0 ? 'L' : 'R', true);
            }
            $pdf->Ln();
        };
        $head();
        foreach ($items as $it) {
            $name = mb_substr((string)$it['item_name'], 0, 160);
            $desc = mb_substr(trim((string)($it['description'] ?? '')), 0, 300);
            $lines = max(1, (int)ceil($pdf->GetStringWidth($name) / ($w[0] - 3))) + ($desc !== '' ? max(1, (int)ceil($pdf->GetStringWidth($desc) / ($w[0] - 3))) : 0);
            if ($pdf->GetY() + $lines * 5 + 3 > $pdf->getPageHeight() - 22) {
                $pdf->AddPage();
                $head();
            }
            $y = $pdf->GetY();
            $pdf->SetXY(15, $y);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->MultiCell($w[0], 5, $name, 0, 'L', false, 1, 15);
            if ($desc !== '') {
                $pdf->SetFont('helvetica', '', 8.5);
                $pdf->SetTextColor(100, 116, 139);
                $pdf->MultiCell($w[0], 4.5, $desc, 0, 'L', false, 1, 15);
            }
            $end = $pdf->GetY() + 1.5;
            $pdf->SetXY(15 + $w[0], $y);
            $pdf->SetFont('helvetica', '', 9);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell($w[1], 5, rtrim(rtrim(number_format((float)$it['qty'], 2), '0'), '.'), 0, 0, 'R');
            $pdf->Cell($w[2], 5, self::money((float)$it['unit_price']), 0, 0, 'R');
            $rate = (float)($it['tax_rate'] ?? 0);
            $pdf->Cell($w[3], 5, $rate > 0 ? rtrim(rtrim(number_format($rate, 2), '0'), '.') . '%' : '-', 0, 0, 'R');
            $pdf->Cell($w[4], 5, self::money((float)$it['amount']), 0, 0, 'R');
            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Line(15, $end, 195, $end);
            $pdf->SetY($end + 1);
        }

        $pdf->Ln(2);
        $line = function (string $k, string $v, bool $bold = false, ?array $color = null) use ($pdf, $w): void {
            $pdf->SetFont('helvetica', $bold ? 'B' : '', $bold ? 11 : 9.5);
            $pdf->SetTextColor($color[0] ?? 30, $color[1] ?? 41, $color[2] ?? 59);
            $pdf->Cell($w[0] + $w[1] + $w[2], $bold ? 7.5 : 6, $k, 0, 0, 'R');
            $pdf->Cell($w[3] + $w[4], $bold ? 7.5 : 6, $v, 0, 1, 'R');
        };
        if ($pdf->GetY() + 40 > $pdf->getPageHeight() - 22) {
            $pdf->AddPage();
        }
        $line('Subtotal', self::money((float)$invoice['subtotal']));
        if ((float)($invoice['discount'] ?? 0) > 0) { $line('Discount', '-' . self::money((float)$invoice['discount'])); }
        if ((float)$invoice['tax_amount'] > 0) { $line('Tax', self::money((float)$invoice['tax_amount'])); }
        $line('Total ' . trim($currency), self::money((float)$invoice['total']), true, $label);
        if ((float)($invoice['paid_amount'] ?? 0) > 0) { $line('Paid', '-' . self::money((float)$invoice['paid_amount'])); }
        if ((float)$invoice['balance'] > 0) {
            $line('Balance due', self::money((float)$invoice['balance']), true, [185, 28, 28]);
        } elseif ((string)$invoice['status'] === 'paid') {
            $line('Paid in full', '', true, [22, 163, 74]);
        }

        foreach ([['Notes', (string)($invoice['notes'] ?? '')], ['How to pay', (string)($brand['bank_details'] ?? '')], ['', (string)($tmpl['footer_notes'] ?? '')]] as [$h, $txt]) {
            if (trim($txt) === '') { continue; }
            $pdf->Ln(5);
            if ($h !== '') {
                $pdf->SetFont('helvetica', 'B', 9);
                $pdf->SetTextColor(51, 65, 85);
                $pdf->Cell(0, 5, $h, 0, 1);
            }
            $pdf->SetFont('helvetica', '', 9);
            $pdf->SetTextColor(71, 85, 105);
            $pdf->MultiCell(0, 4.8, mb_substr(trim($txt), 0, 1500), 0, 'L', false, 1, 15);
        }

        return $pdf->Output('invoice.pdf', 'S');
    }
}
