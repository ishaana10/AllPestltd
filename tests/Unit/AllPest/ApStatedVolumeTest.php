<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock',
          'ApStandards', 'ApDose', 'ApReadings', 'ApTemperature', 'ApResult', 'ApTreatments', 'ApRof'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** Un-sheeted containers: the volume stated on each container is used as it is, no length x height x width. */
final class ApStatedVolumeTest extends TestCase
{
    private ApTestDb $db;
    private string $tid;
    private string $reqId;
    /** @var string[] treatment container ids, by container number */
    private array $tcs = [];
    private string $eq;

    private function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }

    private function build(string $enclosure, array $stated): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApRequests::setMailer(function (): void {});
        ApTreatments::setAuditor(function (): void {});
        $lines = [];
        foreach ($stated as $no => $v) { $lines[] = ['container_no' => $no, 'stated_volume_m3' => $v]; }
        $r = ApRequests::submitPublic(['customer_name' => 'PT', 'customer_email' => 'b@example.com', 'site_address' => 'Wharf', 'client_token' => bin2hex(random_bytes(5)), 'consignments' => $lines], [], '203.0.113.9');
        $this->reqId = $r['request_id'];
        $ids = array_column($this->db->fetchAll('SELECT id FROM ap_consignments WHERE request_id = ? ORDER BY container_no', [$this->reqId]), 'id');
        $tech = ApTechnicians::create(['full_name' => 'T One', 'registration_no' => 'R1', 'registration_expiry' => '2099-12-31']);
        $officer = ApTechnicians::addOfficer('J Naidu', 'Biosecurity Officer');
        $sched = ApSchedules::save(['name' => 'General 48', 'treatment_type' => 'general', 'dose_rate' => 48, 'exposure_hours' => 24, 'min_temp_c' => 21, 'compensation_allowed' => 1, 'topups_allowed' => 1]);
        ApRequests::confirm($this->reqId, [], 'a');
        $this->tid = ApRequests::createTreatment($this->reqId, $ids, ['scheduled_start' => '2026-12-10 06:00:00', 'site_lat' => -17.6, 'site_lng' => 177.45, 'technician_id' => $tech, 'officer_id' => $officer,
            'schedule_id' => $sched, 'rof_type' => 'general', 'enclosure_type' => $enclosure, 'fumigation_type' => 'ambient']);
        $rows = $this->db->fetchAll('SELECT tc.id, c.container_no FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ?', [$this->tid]);
        foreach ($rows as $row) { $this->tcs[(string)$row['container_no']] = (string)$row['id']; }
        $this->eq = ApId::uuid();
        $this->db->insert('ap_equipment', ['id' => $this->eq, 'kind' => 'detector', 'name' => 'Det 1', 'serial_no' => 'ABC-12345']);
    }

    private function pre(array $over = []): array
    {
        return ApTreatments::preCheck($this->tid, array_merge(['equipment_ids' => [$this->eq], 'chloropicrin' => false, 'increment' => 100, 'forecast' => ['manual_min_c' => 25.0, 'source_note' => 'x']], $over), $this->utc('2026-12-09 10:00:00'));
    }

    public function testVolumeIsTheStatedVolumeAndDoseFollowsIt(): void
    {
        $this->build('container', ['MSKU0000001' => '67.7']);
        $r = $this->pre();
        $this->assertEquals(67.7, $r['volume_m3']);
        $this->assertEquals(ApDose::roundUpToIncrement(ApDose::doseGrams(67.7, $r['dose_rate_used'], 1.0), 100), $r['rounded_dose_g']);
        $t = $this->db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [$this->tid]);
        $this->assertEquals(67.7, (float)$t['volume_m3']);
        $this->assertSame(null, $t['length_m'], 'no dimensions are stored for stated volumes');
    }

    public function testEnteredStatedVolumeOverridesAndIsKeptOnTheContainerLine(): void
    {
        $this->build('container', ['MSKU0000001' => '33.2']);
        $r = $this->pre(['stated_volumes' => [$this->tcs['MSKU0000001'] => '30']]);
        $this->assertEquals(30.0, $r['volume_m3']);
        $this->assertEquals(30.0, (float)$this->db->fetchOne("SELECT stated_volume_m3 AS v FROM ap_consignments WHERE container_no = 'MSKU0000001'")['v']);
    }

    public function testMissingStatedVolumeIsRejectedNotTreatedAsZero(): void
    {
        $this->build('container', ['MSKU0000001' => '']);
        $threw = false;
        try { $this->pre(); } catch (InvalidArgumentException $e) { $threw = str_contains($e->getMessage(), 'MSKU0000001') && str_contains($e->getMessage(), 'stated'); }
        $this->assertTrue($threw, 'names the container missing its stated volume');
        $this->assertSame('planned', $this->db->fetchOne('SELECT status FROM ap_treatments WHERE id = ?', [$this->tid])['status']);
    }

    public function testBadStatedVolumeIsRejected(): void
    {
        $this->build('container', ['MSKU0000001' => '33.2']);
        foreach (['0', '-3', 'abc', '500'] as $v) {
            $threw = false;
            try { $this->pre(['stated_volumes' => [$this->tcs['MSKU0000001'] => $v]]); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, "rejected: $v");
        }
    }

    public function testOtherEnclosuresStillNeedDimensions(): void
    {
        $this->build('sheeted', ['MSKU0000001' => '33.2']);
        $threw = false;
        try { $this->pre(); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'dimensions required for a sheeted enclosure');
        $r = $this->pre(['height_m' => 3, 'depth_m' => 2.5, 'length_m' => 10]);
        $this->assertEquals(75.0, $r['volume_m3']);
    }

    public function testRecordShowsTheVolumeWithBlankDimensions(): void
    {
        $this->build('container', ['MSKU0000001' => '33.2']);
        $this->pre();
        $c = ApRof::document($this->tid)['C'];
        $this->assertEquals(33.2, (float)$c['volume_m3']);
        $this->assertTrue($c['length_m'] === null && $c['height_m'] === null && $c['width_m'] === null);
    }

    public function testPreCheckScreenAsksForTheStatedVolumeOfUnsheetedContainers(): void
    {
        $js = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_rof/allpest_rof.php'); // Section C of the record is where the check's inputs are entered
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/treatments.php');
        $this->assertTrue(str_contains($js, "C.enclosure_type === 'container'") && str_contains($js, 'Volume stated on') && str_contains($js, 'stated_volumes'));
        $this->assertTrue(str_contains($api, 'c.stated_volume_m3'), 'the screen is given the stated volume to pre-fill');
    }
}
