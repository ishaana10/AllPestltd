<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock',
          'ApStandards', 'ApDose', 'ApReadings', 'ApTemperature', 'ApResult', 'ApTreatments', 'ApRof', 'ApRofRenderer', 'ApBranding'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** The site visit finds that one container needs sheeting: the planned record can change its enclosure or give that container its own record. */
final class ApRofEnclosureChangeTest extends TestCase
{
    private ApTestDb $db;
    private string $request;
    private array $cids = [];
    private array $plan = [];
    private array $audit = [];

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApRequests::setMailer(function (): void {});
        ApTreatments::setAuditor(function (string $a, string $t, array $d): void { $this->audit[] = $a; });
        $r = ApRequests::submitPublic(['customer_name' => 'PT Pacific', 'customer_email' => 'b@example.com', 'site_address' => 'Queens Wharf', 'client_token' => bin2hex(random_bytes(5)),
            'consignments' => [['container_no' => 'MSKU0000001'], ['container_no' => 'MSKU0000002'], ['container_no' => 'MSKU0000003']]], [], '1.1.1.1');
        $this->request = $r['request_id'];
        $this->cids = array_column($this->db->fetchAll('SELECT id FROM ap_consignments WHERE request_id = ? ORDER BY container_no', [$this->request]), 'id');
        $tech = ApTechnicians::create(['full_name' => 'T One', 'registration_no' => 'R1', 'registration_expiry' => '2099-12-31', 'accreditation_no' => 'ACC-9']);
        $officer = ApTechnicians::addOfficer('J Naidu', 'Biosecurity Officer');
        $sched = ApSchedules::save(['name' => 'General 48', 'treatment_type' => 'general', 'dose_rate' => 48, 'exposure_hours' => 24, 'min_temp_c' => 21, 'compensation_allowed' => 1, 'topups_allowed' => 1, 'retention_class' => 'standard']);
        ApRequests::confirm($this->request, [], 'a');
        $this->plan = ['scheduled_start' => '2026-12-10 06:00:00', 'technician_id' => $tech, 'officer_id' => $officer, 'schedule_id' => $sched, 'rof_type' => 'general', 'fumigation_type' => 'ambient'];
    }

    protected function tearDown(): void { ApTreatments::setAuditor(null); }

    private function plain(): array { return ApRequests::createTreatments($this->request, $this->cids, $this->plan + ['enclosure_type' => 'container']); }

    private function stack(): string { return ApRequests::createTreatment($this->request, $this->cids, $this->plan + ['enclosure_type' => 'container_stack']); }

    private function row(string $tid): array { return $this->db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [$tid]); }

    public function testOneContainerPlannedUnsheetedCanBeChangedToSheeted(): void
    {
        [$a, $b] = $this->plain();
        $this->db->update('ap_treatments', ['status' => 'prechecked', 'volume_m3' => 33.2, 'dose_g' => 1600, 'height_m' => 2.5], 'id = ?', [$a]);
        ApRof::changeEnclosure($a, 'sheeted', '', 'u1');
        $t = $this->row($a);
        $this->assertSame('sheeted', $t['enclosure_type']);
        $this->assertSame('planned', $t['status'], 'the pre-treatment check has to be done again');
        $this->assertNull($t['volume_m3']); $this->assertNull($t['dose_g']); $this->assertNull($t['height_m']);
        $this->assertSame('container', $this->row($b)['enclosure_type'], 'the other containers are untouched');
        $this->assertContains('treatment.enclosure_changed', $this->audit);
    }

    public function testSeveralContainersCannotBecomeUnsheetedAndOtherNeedsADescription(): void
    {
        $s = $this->stack();
        foreach ([['container', ''], ['other', ''], ['igloo', '']] as [$type, $other]) {
            $threw = false;
            try { ApRof::changeEnclosure($s, $type, $other, 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, $type);
        }
        ApRof::changeEnclosure($s, 'other', 'Warehouse bay 3', 'u1');
        $this->assertSame('Warehouse bay 3', $this->row($s)['enclosure_other']);
    }

    public function testItCannotBeChangedOnceGassingHasStartedOrTheRecordIsSigned(): void
    {
        [$a, $b] = $this->plain();
        $this->db->update('ap_treatments', ['status' => 'dosing'], 'id = ?', [$a]);
        $this->db->update('ap_treatments', ['locked_at' => '2026-12-10 08:00:00'], 'id = ?', [$b]);
        foreach ([$a, $b] as $t) {
            $threw = false;
            try { ApRof::changeEnclosure($t, 'sheeted', '', 'u1'); } catch (ApTreatmentError | ApLockedException $e) { $threw = true; }
            $this->assertTrue($threw, $t);
        }
    }

    public function testOneContainerOfAStackCanBeMovedToItsOwnSheetedRecord(): void
    {
        $s = $this->stack();
        $new = ApRof::splitContainer($s, $this->cids[1], 'sheeted', '', 'u1');
        $n = $this->row($new);
        $this->assertSame('planned', $n['status']);
        $this->assertSame('sheeted', $n['enclosure_type']);
        $old = $this->row($s);
        $this->assertSame([$old['technician_id'], $old['officer_id'], $old['schedule_id'], $old['scheduled_start'], $old['rof_type'], $old['fumigation_type']], [$n['technician_id'], $n['officer_id'], $n['schedule_id'], $n['scheduled_start'], $n['rof_type'], $n['fumigation_type']], 'same plan');
        $this->assertNotSame($old['rof_no'], $n['rof_no']);
        $this->assertSame([$this->cids[1]], array_column($this->db->fetchAll('SELECT consignment_id FROM ap_treatment_containers WHERE treatment_id = ?', [$new]), 'consignment_id'));
        $this->assertCount(2, $this->db->fetchAll('SELECT id FROM ap_treatment_containers WHERE treatment_id = ?', [$s]));
        $this->assertSame('planned', $old['status']);
        $this->assertContains('treatment.container_split', $this->audit);
    }

    public function testTheOnlyContainerOfARecordCannotBeSplitOff(): void
    {
        [$a] = $this->plain();
        $threw = false;
        try { ApRof::splitContainer($a, $this->cids[0], 'sheeted', '', 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'nothing to split from');
    }

    public function testWhatIsLeftAfterASplitIsCheckedAgain(): void
    {
        $s = $this->stack();
        $this->db->update('ap_treatments', ['status' => 'prechecked', 'volume_m3' => 80, 'dose_g' => 3000], 'id = ?', [$s]);
        ApRof::splitContainer($s, $this->cids[2], 'sheeted', '', 'u1');
        $o = $this->row($s);
        $this->assertSame('planned', $o['status'], 'the remaining containers are a different load');
        $this->assertNull($o['volume_m3']);
    }
}
