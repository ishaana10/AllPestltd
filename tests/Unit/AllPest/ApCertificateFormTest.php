<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

foreach (['ApBranding', 'ApCertificateRenderer'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The certificate PDF must read like the methodology v3.0 treatment certificate form. */
final class ApCertificateFormTest extends TestCase
{
    private function data(array $over = []): array
    {
        return array_replace_recursive([
            'number' => 'AP-C-0001', 'issued_at' => '2026-11-27 18:51', 'request_reference' => 'AP-202611-0001',
            'provider' => ['name' => 'All Pest Hygiene Solutions', 'address' => 'Lautoka', 'provider_id' => 'AEI-123'],
            'client' => ['name' => 'Pacific Timber', 'address' => 'Lautoka'],
            'consignment' => ['container_no' => 'MSKU1234567', 'seal_no' => 'S1', 'commodity' => 'Logs', 'origin' => 'Fiji', 'destination' => 'India', 'quantity' => '40 pcs', 'port_of_loading' => 'Suva'],
            'targets' => ['container'], 'target_other' => '', 'enclosure_type' => 'container', 'enclosure_other' => '',
            'place_parts' => ['street' => 'Queens Wharf', 'suburb' => 'Lautoka', 'country' => 'Fiji', 'postcode' => ''],
            'accreditation_no' => 'ACC-9',
            'schedule' => ['name' => 'S1', 'dose_rate' => '48.00', 'exposure_hours' => '24.00', 'min_temp_c' => '21.0'],
            'applied' => ['dose_rate_used' => '48.00', 'exposure_hours' => '24.50', 'forecast_min_c' => '22.0'],
            'times' => ['start_point_at' => '27/11/2026 09:00', 'ventilation_at' => '28/11/2026 09:30'],
            'tlv_ppm' => '3.00', 'tlv_at' => '28/11/2026 10:00',
            'signatures' => ['fumigator' => ['name' => 'Sam Tech', 'designation' => '', 'signed_at' => '27/11/2026 18:50']],
            'declaration' => "1. The fumigation certified was conducted in accordance with the treatment schedule.\n2. The information I have provided is true and correct.",
            'additional_declarations' => 'Extra note',
            '_assets' => [], '_branding' => [],
        ], $over);
    }

    private function text(array $d): string
    {
        $pdf = ApCertificateRenderer::render($d);
        $p = proc_open(['pdftotext', '-layout', '-', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $pdf); fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); proc_close($p);
        return $out;
    }

    public function testHeadingsAppearInFormOrder(): void
    {
        $t = $this->text($this->data());
        $last = -1;
        foreach (['Treatment certificate', 'Certificate number', 'Treatment provider ID number', 'Consignment details', 'Target of fumigation (pick all that apply)', 'Enclosure type (pick one)',
            'Treatment schedule (prescribed/specified treatment schedule)', 'Fumigation details (treatment applied)', 'Declaration', 'Additional declarations'] as $h) {
            $pos = strpos($t, $h);
            $this->assertTrue($pos !== false, "missing heading: $h");
            $this->assertTrue($pos > $last, "out of order: $h");
            $last = $pos;
        }
    }

    public function testTickBoxesUseBallotBoxes(): void
    {
        $t = $this->text($this->data());
        $this->assertTrue(str_contains($t, '☒ Container'), 'ticked box');
        $this->assertTrue(str_contains($t, '☐ Packaging'), 'unticked box');
        $this->assertTrue(!str_contains($t, '[X]') && !str_contains($t, '[ ]'));
    }

    public function testFormLabelsAndNoExtraJobReference(): void
    {
        $t = $this->text($this->data());
        foreach (['Date issued (dd/mm/yyyy)', 'Commodity country of origin', 'Destination country', 'Final TLV reading (ppm)', 'Signature (sign your name)', 'Accreditation number', '27/11/2026'] as $s) {
            $this->assertTrue(str_contains($t, $s), "missing: $s");
        }
        $this->assertTrue(!str_contains($t, 'Job reference'));
        $this->assertTrue(str_contains($t, 'MSKU1234567') && str_contains($t, 'AEI-123') && str_contains($t, 'Extra note'));
    }

    public function testEmptyOptionalFieldsStillPrintEveryLabel(): void
    {
        $t = $this->text($this->data(['consignment' => ['seal_no' => '', 'quantity' => '', 'port_of_loading' => ''], 'additional_declarations' => '']));
        foreach (['Seal number(s) (if applicable)', 'Commodity quantity', 'Port of loading'] as $s) { $this->assertTrue(str_contains($t, $s), "missing: $s"); }
    }
}
