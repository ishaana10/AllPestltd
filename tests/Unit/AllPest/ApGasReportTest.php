<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApRequests', 'ApGasReport'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Gas usage report in the layout the environment asked for: one row per container, size as 20', 40' or LCL, with fumigator and BAF officer. */
final class ApGasReportTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    /** @param array<int,array{no:string,size:?string,mv:?string}> $cons */
    private function job(string $client, string $site, string $day, ?float $appliedG, array $cons, float $topUpG = 0.0): string
    {
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . substr($rid, 0, 6), 'customer_name' => $client, 'customer_email' => 'a@b.c', 'site_address' => $site]);
        $tech = ApId::uuid(); $off = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $tech, 'full_name' => 'Jone Tech']);
        $this->db->insert('ap_officers', ['id' => $off, 'full_name' => 'Ana Officer']);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'technician_id' => $tech, 'officer_id' => $off, 'status' => 'closed', 'dose_rate_used' => 48, 'applied_g' => $appliedG, 'topup_g' => $topUpG ?: null, 'injected_at' => $day . ' 02:00:00']);
        foreach ($cons as $c) {
            $cid = ApId::uuid();
            $this->db->insert('ap_consignments', ['id' => $cid, 'request_id' => $rid, 'container_no' => $c['no'], 'container_size' => $c['size'], 'movement' => $c['mv']]);
            $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $cid]);
        }
        return $tid;
    }

    public function testOneRowPerContainerInTheRequestedColumns(): void
    {
        $this->job('GIBSONS FREIGHT', 'GIBSON FREIGHT YARD - NADI', '2026-01-06', 1600.0, [['no' => 'CAIU 6870078', 'size' => '20', 'mv' => 'import']]);
        $r = ApGasReport::rows('2026-01-01', '2026-01-31');
        $this->assertCount(1, $r);
        $this->assertSame(['date' => '06-Jan-26', 'client' => 'GIBSONS FREIGHT', 'container_no' => 'CAIU 6870078', 'dosage' => 48.0, 'import' => 1, 'export' => '', 'size' => "20'", 'qty' => 1, 'gas_usage' => 1.6, 'total' => 1.6,
            'location' => 'GIBSON FREIGHT YARD - NADI', 'fumigator' => 'Jone Tech', 'officer' => 'Ana Officer'], $r[0]);
    }

    public function testSizeIsTwentyFortyOrLclAndExportGoesInItsOwnColumn(): void
    {
        $this->job('A', 's', '2026-01-07', 3700.0, [['no' => 'X1', 'size' => '40', 'mv' => 'export']]);
        $this->job('B', 's', '2026-01-08', 800.0, [['no' => 'X2', 'size' => 'LCL', 'mv' => 'import']]);
        $r = ApGasReport::rows('2026-01-01', '2026-01-31');
        $this->assertSame(["40'", 'LCL'], array_column($r, 'size'));
        $this->assertSame([1, ''], [$r[0]['export'], $r[1]['export']]);
    }

    public function testTreatmentGasIsSharedAcrossItsContainersAndTopUpCounts(): void
    {
        $this->job('A', 's', '2026-01-09', 3000.0, [['no' => 'X1', 'size' => '20', 'mv' => 'import'], ['no' => 'X2', 'size' => '20', 'mv' => 'import']], 400.0);
        $r = ApGasReport::rows('2026-01-01', '2026-01-31');
        $this->assertSame([1.7, 1.7], array_column($r, 'gas_usage'));
    }

    public function testOnlyTreatmentsWithGasAppliedInThePeriodAreListed(): void
    {
        $this->job('A', 's', '2026-01-09', null, [['no' => 'X1', 'size' => '20', 'mv' => 'import']]);
        $this->job('B', 's', '2026-03-09', 1600.0, [['no' => 'X2', 'size' => '20', 'mv' => 'import']]);
        $this->assertSame([], ApGasReport::rows('2026-01-01', '2026-01-31'));
    }

    public function testXlsxHasHeadersAndATotalRow(): void
    {
        $this->job('A', 's', '2026-01-09', 1600.0, [['no' => 'X1', 'size' => '20', 'mv' => 'import']]);
        $this->job('B', 's', '2026-01-10', 3700.0, [['no' => 'X2', 'size' => '40', 'mv' => 'import']]);
        $bin = ApGasReport::xlsx('2026-01-01', '2026-01-31');
        $this->assertSame('PK', substr($bin, 0, 2));
        $tmp = tempnam(sys_get_temp_dir(), 'gas') . '.xlsx'; file_put_contents($tmp, $bin);
        $z = new ZipArchive(); $z->open($tmp);
        $strings = (string)$z->getFromName('xl/sharedStrings.xml'); $sheet = (string)$z->getFromName('xl/worksheets/sheet1.xml');
        foreach (['DATE', 'STOCK IN / CLIENT NAME', 'CONTAINER NUMBER', 'DOSAGE', 'IMPORT', 'EXPORT', 'SIZE', 'QTY', 'GAS USAGE', 'TOTAL', 'LOCATION', 'FUMIGATOR', 'BAF OFFICER'] as $h) { $this->assertStringContainsString($h, $strings); }
        $this->assertStringContainsString('5.3', $sheet);
        $z->close(); unlink($tmp);
    }

    public function testContainerSizeIsSavedFromTheRofAndRejectsOtherValues(): void
    {
        $tid = $this->job('A', 's', '2026-01-09', 1600.0, [['no' => 'X1', 'size' => null, 'mv' => 'import']]);
        $cid = (string)$this->db->fetchOne('SELECT consignment_id c FROM ap_treatment_containers WHERE treatment_id = ?', [$tid])['c'];
        ApRequests::updateConsignment($cid, ['container_size' => '40'], 'u1');
        $this->assertSame('40', $this->db->fetchOne('SELECT container_size s FROM ap_consignments WHERE id = ?', [$cid])['s']);
        $this->expectException(InvalidArgumentException::class);
        ApRequests::updateConsignment($cid, ['container_size' => '45'], 'u1');
    }
}
