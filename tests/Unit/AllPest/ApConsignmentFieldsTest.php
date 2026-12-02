<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApCountryList', 'ApLookups', 'ApTreatments'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Per-container fields the customer fills in: countries, import/export, commercial/personal, stated volume. */
final class ApConsignmentFieldsTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApUploads::configure($this->db, sys_get_temp_dir());
        ApRequests::setMailer(function (): void {});
    }

    private function submit(array $line): array
    {
        return ApRequests::submitPublic(['customer_name' => 'Pacific Timber', 'customer_email' => 'b' . random_int(1, 999999) . '@example.com', 'site_address' => 'Queens Wharf', 'client_token' => bin2hex(random_bytes(5)),
            'consignments' => [array_merge(['container_no' => 'MSKU0000001', 'commodity' => 'Logs'], $line)]], [], '203.0.113.' . random_int(1, 250));
    }

    private function row(string $requestId): array
    {
        return $this->db->fetchOne('SELECT * FROM ap_consignments WHERE request_id = ?', [$requestId]);
    }

    private function rejected(array $line, string $needle): void
    {
        try { $this->submit($line); $this->assertTrue(false, 'should have been rejected: ' . json_encode($line)); }
        catch (ApIntakeRejected $e) { $this->assertTrue(str_contains($e->getMessage(), $needle), $e->getMessage()); }
    }

    public function testAllFieldsAreStored(): void
    {
        $r = $this->submit(['origin' => 'New Zealand', 'destination' => 'India', 'movement' => 'export', 'purpose' => 'commercial', 'stated_volume_m3' => '33.2']);
        $c = $this->row($r['request_id']);
        $this->assertSame('New Zealand', $c['origin']);
        $this->assertSame('India', $c['destination']);
        $this->assertSame('export', $c['movement']);
        $this->assertSame('commercial', $c['purpose']);
        $this->assertEquals(33.2, (float)$c['stated_volume_m3']);
    }

    public function testCountryCodesAreAcceptedAndStoredAsTheName(): void
    {
        $c = $this->row($this->submit(['origin' => 'NZ', 'destination' => 'fj'])['request_id']);
        $this->assertSame('New Zealand', $c['origin']);
        $this->assertSame('Fiji', $c['destination']);
    }

    public function testUnknownCountryIsRejectedWithAClearMessage(): void
    {
        $this->rejected(['origin' => 'Narnia'], 'origin');
        $this->rejected(['destination' => 'Atlantis'], 'destination');
    }

    public function testMovementAndPurposeMustBeListedWhenGiven(): void
    {
        $this->rejected(['movement' => 'transit'], 'import or export');
        $this->rejected(['purpose' => 'gift'], 'commercial or personal');
        $c = $this->row($this->submit([])['request_id']);
        $this->assertSame(null, $c['movement']);
    }

    public function testStatedVolumeMustBeANumberInRange(): void
    {
        foreach (['abc', '0', '-5', '201', 'NaN'] as $v) { $this->rejected(['stated_volume_m3' => $v], 'volume'); }
        $this->assertEquals(1.0, (float)$this->row($this->submit(['stated_volume_m3' => '1'])['request_id'])['stated_volume_m3']);
        $this->assertSame(null, $this->row($this->submit(['stated_volume_m3' => ''])['request_id'])['stated_volume_m3']);
    }

    public function testStaffCanEditEveryFieldBeforeSignOff(): void
    {
        $c = $this->row($this->submit(['origin' => 'Fiji'])['request_id']);
        ApRequests::updateConsignment((string)$c['id'], ['container_no' => 'TCLU7654321', 'seal_no' => 'Z9', 'commodity' => 'Sawn timber', 'quantity' => '12 t', 'origin' => 'Australia', 'destination' => 'Fiji',
            'movement' => 'import', 'purpose' => 'personal', 'stated_volume_m3' => '67.7', 'port_of_loading' => 'Sydney'], 'u1');
        $n = $this->db->fetchOne('SELECT * FROM ap_consignments WHERE id = ?', [$c['id']]);
        $this->assertSame('TCLU7654321', $n['container_no']);
        $this->assertSame('Australia', $n['origin']);
        $this->assertSame('import', $n['movement']);
        $this->assertSame('personal', $n['purpose']);
        $this->assertSame('Sydney', $n['port_of_loading']);
        $this->assertEquals(67.7, (float)$n['stated_volume_m3']);
    }

    public function testStaffEditIsRefusedOnceTheRecordIsLocked(): void
    {
        $r = $this->submit([]);
        $c = $this->row($r['request_id']);
        $tid = ApId::uuid();
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $r['request_id'], 'locked_at' => '2026-11-27 10:00:00']);
        $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $c['id']]);
        $threw = false;
        try { ApRequests::updateConsignment((string)$c['id'], ['commodity' => 'Changed'], 'u1'); } catch (ApLockedException $e) { $threw = true; }
        $this->assertTrue($threw);
        $this->assertSame('Logs', $this->row($r['request_id'])['commodity']);
    }

    public function testStaffEditValidatesLikeTheCustomerForm(): void
    {
        $c = $this->row($this->submit([])['request_id']);
        foreach ([['origin' => 'Narnia'], ['movement' => 'x'], ['purpose' => 'x'], ['stated_volume_m3' => '999']] as $bad) {
            $threw = false;
            try { ApRequests::updateConsignment((string)$c['id'], $bad, 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, json_encode($bad));
        }
    }
}
