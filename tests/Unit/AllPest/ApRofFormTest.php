<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

foreach (['ApBranding', 'ApRofRenderer'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The ROF PDFs must read like the methodology v3.0 record forms (non-perishable and perishable). */
final class ApRofFormTest extends TestCase
{
    private function doc(string $variant = 'general', array $over = []): array
    {
        $per = $variant === 'perishable';
        $set = fn (string $stage, string $at, array $vals, string $eq = '', string $std = '') => ['stage' => $stage, 'taken_at' => $at, 'initials' => 'ST', 'standard' => $std, 'equilibrium_pct' => $eq,
            'values' => array_map(fn ($loc, $v) => ['container_id' => 'c1', 'location' => (string)$loc, 'value' => $v, 'meets' => 1], array_keys($vals), $vals)];
        $vals = [1 => '90', 2 => '85', 3 => '80'];
        return array_replace_recursive([
            'variant' => $variant,
            'title' => $per ? 'Record of treatment – Methyl bromide fumigation (perishable commodity)' : 'Record of fumigation – Methyl bromide fumigation (non-perishable commodity)',
            'A' => ['full_name' => 'Sam Tech', 'accreditation_no' => 'ACC-9'],
            'B' => ['provider_id' => 'AEI-123', 'client' => "Pacific Timber\nLautoka", 'job_no' => 'AP-202611-0001', 'order_no' => 'AP-202611-0001', 'street' => 'Queens Wharf', 'suburb' => 'Lautoka',
                'country' => 'Fiji', 'postcode' => '', 'description' => 'Logs', 'port_of_loading' => 'Suva', 'targets' => ['commodity'], 'target_other' => '',
                'containers' => [['id' => 'c1', 'container_no' => 'MSKU1234567', 'seal_no' => 'S1']]],
            'C' => ['schedule' => ['name' => 'S1', 'dose_rate' => '48', 'exposure_hours' => '24', 'min_temp_c' => '21'], 'suitable' => 1, 'remedial_action' => '', 'enclosure_type' => 'sheeted', 'enclosure_other' => '',
                'length_m' => '5', 'height_m' => '2', 'width_m' => '2', 'volume_m3' => '20', 'fumigation_type' => 'ambient', 'forecast_min_c' => '22', 'min_enclosure_temp_c' => '', 'heaters_used' => 0,
                'dose_rate_used' => '48', 'calculated_dose_g' => '960', 'chloropicrin' => false, 'chloropicrin_pct' => null, 'applied_g' => '960',
                'retention_pct' => '70', 'ct_product' => '', 'probe_location' => 'pulp', 'load_factor_max' => '50', 'load_factor_est' => '40'],
            'D' => ['serials' => ['SN-1'], 'injected_at' => '2026-11-27 09:00:00', 'start_point_at' => '2026-11-27 09:30:00', 'ventilation_at' => '2026-11-28 09:30:00', 'topup_at' => '2026-11-27 21:00:00', 'topup_g' => '100',
                'reading_sets' => [$set('start_point', '2026-11-27 09:30:00', $vals, '12.5', '38.4'), $set('exposure', '2026-11-27 21:00:00', $vals), $set('end_exposure', '2026-11-28 09:00:00', $vals)],
                'temperatures' => [['taken_at' => '2026-11-27 09:30:00', 'initials' => 'ST', 'values' => [1 => '20.5', 7 => '21.0']]],
                'tlv' => [['container_no' => 'MSKU1234567', 'ppm' => '3', 'at' => '2026-11-28 10:00:00']]],
            'E' => ['signatures' => [['role' => 'fumigator', 'signer_name' => 'Sam Tech', 'signer_designation' => '', 'signed_at' => '2026-11-28 10:30:00']],
                'results' => [['container_no' => 'MSKU1234567', 'result' => 'pass']], 'officer' => []],
            '_assets' => [], '_branding' => [],
        ], $over);
    }

    private function text(array $d): string
    {
        $pdf = ApRofRenderer::render($d);
        $p = proc_open(['pdftotext', '-layout', '-', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $pdf); fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); proc_close($p);
        return $out;
    }

    private function inOrder(string $t, array $needles): void
    {
        $last = -1;
        foreach ($needles as $n) {
            $pos = strpos($t, $n, $last + 1);
            $this->assertTrue($pos !== false, "missing or out of order: $n");
            $last = $pos;
        }
    }

    public function testGeneralFormHeadingsInOrder(): void
    {
        $t = $this->text($this->doc());
        $this->inOrder($t, ['Record of fumigation – Methyl bromide fumigation (non-perishable commodity)', 'Section A: Fumigator in charge', 'Section B: Job details', 'Location of fumigation',
            'Section C: Fumigation details', 'Specified treatment schedule', 'Enclosure type (select one)', 'Consignment suitability (Section 3 of the methodology)', 'Enclosure volume', 'Fumigation type (select one)',
            'Section D: Concentration readings', 'Top-up details', 'Section E: Fumigator declaration', 'Government officer if supervised']);
        $this->assertTrue(!str_contains($t, 'Temperature readings'), 'no temperature grid on the non-perishable form');
    }

    public function testGeneralMonitoringGridHasFiveLocationColumnsAndBands(): void
    {
        $t = $this->text($this->doc());
        foreach (['Equilibrium result (%)', 'Standard (g/m³)', 'Date (dd/mm)', 'Time (hh:mm)', "Fumigator/s initials", 'Start', 'During', 'End', 'Final TLV readings (all)'] as $h) {
            $this->assertTrue(str_contains($t, $h), "missing: $h");
        }
        $this->assertTrue(preg_match('/1\s+2\s+3\s+4\s+5\s+Equilibrium/s', $t) === 1, 'five numbered location columns');
    }

    public function testReadingValuesLandInTheirLocationColumn(): void
    {
        $t = $this->text($this->doc());
        $this->assertTrue(preg_match('/90\s+85\s+80/', $t) === 1, 'locations 1-3 read left to right');
        $d = $this->doc();
        $d['D']['reading_sets'] = [['stage' => 'start_point', 'taken_at' => '2026-11-27 09:30:00', 'initials' => 'ST', 'standard' => '', 'equilibrium_pct' => '',
            'values' => [['container_id' => 'c1', 'location' => '3', 'value' => '77', 'meets' => 1]]]];
        $lines = explode("\n", $this->text($d));
        $head = ''; $row = '';
        foreach ($lines as $line) { if (str_contains($line, 'Equilibrium')) { $head = $line; } if (str_contains($line, '77')) { $row = $line; } }
        $this->assertTrue($head !== '' && $row !== '');
        $at = strpos($row, '77');
        $cols = [];
        foreach ([1, 2, 3, 4, 5] as $n) { $cols[$n] = strpos($head, (string)$n); }
        $nearest = 1;
        foreach ($cols as $n => $o) { if (abs($o - $at) < abs($cols[$nearest] - $at)) { $nearest = $n; } }
        $this->assertTrue($nearest === 3, "value 77 (offset $at) should sit under column 3, nearest was column $nearest");
    }

    public function testTopUpTableShowsAmountTimeAndConcentration(): void
    {
        $t = $this->text($this->doc());
        foreach (['Amount (g/m³)', 'Time (hh:mm)', 'Concentration (g/m³)'] as $h) { $this->assertTrue(str_contains($t, $h), "missing: $h"); }
    }

    public function testFooterAndPageNumber(): void
    {
        $t = $this->text($this->doc());
        $this->assertTrue(str_contains($t, 'Department of Agriculture, Fisheries and Forestry') && preg_match('/\n\s*1\s*\n/', $t) === 1);
    }

    public function testBallotBoxes(): void
    {
        $t = $this->text($this->doc());
        $this->assertTrue(str_contains($t, '☒ Commodity') && str_contains($t, '☐ Container') && str_contains($t, '☒ Sheeted enclosure'));
        $this->assertTrue(!str_contains($t, '[X]'));
    }

    public function testManyReadingSetsAndContainersStillRender(): void
    {
        $d = $this->doc();
        $d['B']['containers'][] = ['id' => 'c2', 'container_no' => 'TCLU7654321', 'seal_no' => ''];
        $d['D']['reading_sets'][0]['values'][] = ['container_id' => 'c2', 'location' => '1', 'value' => '66', 'meets' => 1];
        $t = $this->text($d);
        $this->assertTrue(str_contains($t, 'TCLU7654321') && str_contains($t, '66'));
    }

    public function testPerishableFormHeadingsInOrder(): void
    {
        $t = $this->text($this->doc('perishable'));
        $this->inOrder($t, ['Record of treatment – Methyl bromide fumigation (perishable commodity)', 'Section A: Fumigator in charge', 'Section B: Job details', 'Section C: Fumigation details',
            'Consignment suitability (section 3 of the methodology)', 'Enclosure volume', 'Specified treatment schedule', 'Retention rate (%)', 'or CT product', 'Temperature probe location', 'Load factor',
            'Section D: Concentration and temperature readings', 'Temperature readings (°C)', 'Monitoring readings by locations', 'Section E: Fumigator declaration']);
        $this->assertTrue(!str_contains($t, 'Top-up details'), 'perishable form has no top-up table');
    }

    public function testPerishableProbeLocationAndLoadFactorBoxes(): void
    {
        $t = $this->text($this->doc('perishable'));
        $this->assertTrue(str_contains($t, '☐ Inside packaging') && str_contains($t, '☒ Inserted into pulp'));
        $this->assertTrue(str_contains($t, 'Maximum') && str_contains($t, 'Estimated') && str_contains($t, '50') && str_contains($t, '40'));
    }

    public function testPerishableTemperatureGridHasSevenProbesAndSignatureColumn(): void
    {
        $t = $this->text($this->doc('perishable'));
        $this->assertTrue(preg_match('/1\s+2\s+3\s+4\s+5\s+6\s+7\s+Date \(dd\/mm\)/', $t) === 1, 'probes 1 to 7 then Date');
        $this->assertTrue(str_contains($t, 'Time (hh:mm)') && str_contains($t, "Fumigator(s) signature") && str_contains($t, '20.5') && str_contains($t, '21.0'));
    }

    public function testPerishableMonitoringGridMatchesGeneral(): void
    {
        $t = $this->text($this->doc('perishable'));
        foreach (['Equilibrium result (%)', 'Standard (g/m³)', 'Start', 'During', 'End', 'Final TLV readings (all)', 'Serial number of monitoring device(s)'] as $h) { $this->assertTrue(str_contains($t, $h), "missing: $h"); }
    }

    public function testPerishableWithNoTemperaturesStillPrintsTheGrid(): void
    {
        $d = $this->doc('perishable');
        $d['D']['temperatures'] = [];
        $t = $this->text($d);
        $this->assertTrue(str_contains($t, 'Temperature readings (°C)') && preg_match('/1\s+2\s+3\s+4\s+5\s+6\s+7/', $t) === 1);
    }
}
