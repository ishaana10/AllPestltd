<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApStock', 'ApEquipment'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Purchase documents on stock lots and certificates on equipment: attach, list, view and download. */
final class ApDocumentsTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    private function file(string $name = 'inv.pdf'): string
    {
        $id = ApId::uuid();
        $this->db->insert('ap_files', ['id' => $id, 'purpose' => 'other', 'original_name' => $name, 'stored_name' => 'x', 'mime' => 'application/pdf', 'bytes' => 10, 'sha256' => str_repeat('b', 64), 'uploader' => 'u', 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    public function testAPurchaseDocumentIsKeptOnTheLot(): void
    {
        $lot = ApStock::createLot('MB-77', '', 1.0);
        $f = $this->file('invoice-123.pdf');
        ApStock::attachFile($lot, $f, 'Invoice 123', 'u1');
        $docs = ApStock::files($lot);
        $this->assertCount(1, $docs);
        $this->assertSame($f, $docs[0]['file_id']);
        $this->assertSame('Invoice 123', $docs[0]['label']);
        $this->assertSame('invoice-123.pdf', $docs[0]['file_name']);
        $this->assertSame(1, ApStock::fileCounts()[$lot]);
    }

    public function testReceivingWithAFileAttachesItWithTheDeliveryNote(): void
    {
        $lot = ApStock::createLot('MB-78', '', 1.0);
        $f = $this->file();
        ApStock::receive($lot, 13600, 'u1', 'DN-55', $f);
        $this->assertSame(13600.0, (float)ApStock::summary(7000.0)['totals']['balance_g']);
        $docs = ApStock::files($lot);
        $this->assertCount(1, $docs);
        $this->assertSame('Delivery DN-55', $docs[0]['label']);
        ApStock::receive($lot, 100, 'u1', '', $this->file('b.pdf'));
        $this->assertSame('Delivery', ApStock::files($lot)[0]['label'] === 'Delivery' ? 'Delivery' : ApStock::files($lot)[1]['label'], 'a receive without a note is just labelled Delivery');
    }

    public function testABadFileOrLotIsRefusedAndNothingIsHalfDone(): void
    {
        $lot = ApStock::createLot('MB-79', '', 1.0);
        $n = 0;
        foreach ([[$lot, 'nope'], ['nope', $this->file()]] as [$l, $f]) { try { ApStock::attachFile($l, $f, 'x', 'u'); } catch (InvalidArgumentException $e) { $n++; } }
        $this->assertSame(2, $n);
        try { ApStock::receive($lot, 500, 'u', 'dn', 'missing-file'); } catch (InvalidArgumentException $e) { $n++; }
        $this->assertSame(3, $n);
        $this->assertSame(0.0, (float)ApStock::summary(7000.0)['totals']['balance_g'], 'a bad file stops the receive');
    }

    public function testEquipmentDocumentsCombineUploadsAndCalibrationCertificates(): void
    {
        $id = ApEquipment::save(['kind' => 'detector', 'name' => 'D1', 'next_audit_due' => '2027-06-01'], null);
        $up = $this->file('manual.pdf');
        ApEquipment::attachFile($id, $up, 'Calibration certificate 2026', 'u1');
        $cert = $this->file('cal.pdf');
        ApEquipment::recordCalibration($id, ['done_on' => '2026-12-10', 'result' => 'pass', 'next_due' => '2027-06-10', 'certificate_no' => 'PC-1', 'file_id' => $cert], 'u1', new DateTimeImmutable('2026-12-14', new DateTimeZone('UTC')));
        $docs = ApEquipment::documents($id);
        $this->assertCount(2, $docs);
        $by = array_column($docs, null, 'file_id');
        $this->assertSame('Calibration certificate 2026', $by[$up]['label']);
        $this->assertSame('upload', $by[$up]['source']);
        $this->assertSame('calibration', $by[$cert]['source']);
        $this->assertTrue(str_contains($by[$cert]['label'], '2026-12-10') && str_contains($by[$cert]['label'], 'PC-1'));
        $this->assertSame(2, ApEquipment::fileCounts()[$id]);
        $threw = false;
        try { ApEquipment::attachFile($id, 'nope', 'x', 'u'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testApisAndScreensAreWired(): void
    {
        $up = $this->src('api/allpest/upload.php');
        $this->assertTrue(str_contains($up, "'stock_doc'"));
        $st = $this->src('api/allpest/stock.php');
        foreach (["\$_GET['files']", "case 'attach'", 'ApStock::attachFile', "\$_POST['file_id']"] as $n) { $this->assertTrue(str_contains($st, $n), "stock api $n"); }
        $eq = $this->src('api/allpest/equipment.php');
        foreach (["\$_GET['documents']", "case 'attach'", 'ApEquipment::attachFile'] as $n) { $this->assertTrue(str_contains($eq, $n), "equipment api $n"); }
        $sm = $this->src('modules/allpest_stock/allpest_stock.php');
        foreach (['data-act="docs"', 'NuViewer.openList', 'api/allpest/file.php', '&dl=1', 'type="file"', "'stock_doc'", 'id="m_file"'] as $n) { $this->assertTrue(str_contains($sm, $n), "stock screen $n"); }
        $em = $this->src('modules/allpest_equipment/allpest_equipment.php');
        foreach (['data-act="docs"', 'NuViewer.openList', '&dl=1', "action: 'attach'"] as $n) { $this->assertTrue(str_contains($em, $n), "equipment screen $n"); }
    }
}
