<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApEquipment'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Equipment: status from the dates, calibration records with the certificate file, and the 30-day / 7-day / overdue emails to the office. */
final class ApEquipmentCalibrationTest extends TestCase
{
    private ApTestDb $db;
    /** @var array<int,array{0:string,1:string,2:string}> */
    private array $sent = [];

    private function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->sent = [];
        ApEquipment::setMailer(function (string $to, string $s, string $b): void { $this->sent[] = [$to, $s, $b]; });
        ApSettings::set('company_email', 'office@allpest.test');
    }

    private function item(array $over = []): string
    {
        return ApEquipment::save($over + ['kind' => 'detector', 'name' => 'Interscan 1', 'serial_no' => 'SN-12345', 'next_audit_due' => '2027-06-30', 'expiry_date' => ''], null);
    }

    private function file(): string
    {
        $id = ApId::uuid();
        $this->db->insert('ap_files', ['id' => $id, 'purpose' => 'equipment', 'original_name' => 'cal.pdf', 'stored_name' => 'x.pdf', 'mime' => 'application/pdf', 'bytes' => 10, 'sha256' => str_repeat('a', 64), 'uploader' => 'u', 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    public function testStatusFollowsTheDates(): void
    {
        $now = $this->utc('2026-12-14 03:00:00');
        $st = static fn (array $i) => ApEquipment::statusOf($i + ['status' => 'in_service', 'next_audit_due' => null, 'expiry_date' => null], $now);
        $this->assertSame('ok', $st(['next_audit_due' => '2027-03-01'])['state']);
        $this->assertSame('due_soon', $st(['next_audit_due' => '2027-01-13'])['state'], '30 days is inside the window');
        $this->assertSame(30, $st(['next_audit_due' => '2027-01-13'])['days']);
        $this->assertSame('ok', $st(['next_audit_due' => '2027-01-14'])['state'], '31 days is not');
        $this->assertSame('due_soon', $st(['next_audit_due' => '2026-12-14'])['state'], 'due today is still in date');
        $this->assertSame('overdue', $st(['next_audit_due' => '2026-12-13'])['state']);
        $this->assertSame(-1, $st(['next_audit_due' => '2026-12-13'])['days']);
        $this->assertSame('expired', $st(['expiry_date' => '2026-12-01', 'next_audit_due' => '2027-03-01'])['state'], 'expired beats a good calibration');
        $e = $st(['expiry_date' => '2026-12-20', 'next_audit_due' => '2027-03-01']);
        $this->assertSame('due_soon', $e['state']);
        $this->assertSame('expiry', $e['reason']);
        $this->assertSame('no_date', $st([])['state']);
        $this->assertSame('out', $st(['status' => 'discarded'])['state']);
        $this->assertSame('out', $st(['status' => 'in_repair'])['state']);
    }

    public function testSaveValidatesAndUpdates(): void
    {
        $id = $this->item(['make_model' => 'Interscan 4000', 'location' => 'Lautoka store', 'calibration_interval_months' => '6']);
        $row = $this->db->fetchOne('SELECT * FROM ap_equipment WHERE id = ?', [$id]);
        $this->assertSame('Interscan 4000', $row['make_model']);
        $this->assertSame(6, (int)$row['calibration_interval_months']);
        ApEquipment::save(['kind' => 'detector', 'name' => 'Interscan 1b', 'serial_no' => 'SN-12345', 'next_audit_due' => '2027-07-01', 'expiry_date' => '2030-01-01'], $id);
        $row = $this->db->fetchOne('SELECT * FROM ap_equipment WHERE id = ?', [$id]);
        $this->assertSame('Interscan 1b', $row['name']);
        $this->assertSame('2030-01-01', $row['expiry_date']);
        $bad = 0;
        foreach ([['kind' => '', 'name' => 'x'], ['kind' => 'fan', 'name' => ''], ['kind' => 'fan', 'name' => 'x', 'next_audit_due' => '31/12/2026'], ['kind' => 'fan', 'name' => 'x', 'expiry_date' => '2026-02-31'], ['kind' => 'fan', 'name' => 'x', 'calibration_interval_months' => '500']] as $in) {
            try { ApEquipment::save($in, null); } catch (InvalidArgumentException $e) { $bad++; }
        }
        $this->assertSame(5, $bad);
        $threw = false;
        try { ApEquipment::save(['kind' => 'fan', 'name' => 'x'], 'nope'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'cannot edit an item that does not exist');
    }

    public function testACalibrationRecordMovesTheDueDateAndKeepsTheCertificate(): void
    {
        $id = $this->item();
        $f = $this->file();
        $rec = ApEquipment::recordCalibration($id, ['done_on' => '2026-12-10', 'next_due' => '2027-06-10', 'provider' => 'Pacific Calibrations', 'certificate_no' => 'PC-889', 'result' => 'pass', 'note' => 'Span 50 ppm ok', 'file_id' => $f], 'u1', $this->utc('2026-12-14 00:00:00'));
        $row = $this->db->fetchOne('SELECT * FROM ap_equipment WHERE id = ?', [$id]);
        $this->assertSame('2027-06-10', $row['next_audit_due']);
        $this->assertSame('2026-12-10', $row['last_calibrated_on']);
        $this->assertSame('in_service', $row['status']);
        $list = ApEquipment::records($id);
        $this->assertCount(1, $list);
        $this->assertSame($rec, $list[0]['id']);
        $this->assertSame($f, $list[0]['file_id']);
        $this->assertSame('cal.pdf', $list[0]['file_name']);
        $this->assertSame('PC-889', $list[0]['certificate_no']);
        $this->assertSame(1, (int)$this->db->fetchOne("SELECT COUNT(*) AS n FROM ap_equipment_log WHERE equipment_id = '$id' AND kind = 'audit'")['n'], 'the service log keeps its entry');
    }

    public function testNextDueIsWorkedOutFromTheIntervalWhenLeftBlank(): void
    {
        $id = $this->item(['calibration_interval_months' => '6']);
        ApEquipment::recordCalibration($id, ['done_on' => '2026-08-31', 'result' => 'pass'], 'u1', $this->utc('2026-12-14 00:00:00'));
        $this->assertSame('2027-02-28', $this->db->fetchOne('SELECT next_audit_due FROM ap_equipment WHERE id = ?', [$id])['next_audit_due'], 'six months on, clipped to the end of February');
        $noInterval = $this->item(['name' => 'Fan', 'kind' => 'fan']);
        $keep = $this->db->fetchOne('SELECT next_audit_due FROM ap_equipment WHERE id = ?', [$noInterval])['next_audit_due'];
        ApEquipment::recordCalibration($noInterval, ['done_on' => '2026-12-01', 'result' => 'pass'], 'u1', $this->utc('2026-12-14 00:00:00'));
        $this->assertSame($keep, $this->db->fetchOne('SELECT next_audit_due FROM ap_equipment WHERE id = ?', [$noInterval])['next_audit_due'], 'no interval and no date: the old due date stays');
    }

    public function testAFailedCalibrationTakesTheItemOutOfService(): void
    {
        $id = $this->item();
        ApEquipment::recordCalibration($id, ['done_on' => '2026-12-10', 'next_due' => '2027-06-10', 'result' => 'fail', 'note' => 'Drifts'], 'u1', $this->utc('2026-12-14 00:00:00'));
        $row = $this->db->fetchOne('SELECT * FROM ap_equipment WHERE id = ?', [$id]);
        $this->assertSame('in_repair', $row['status']);
        $this->assertSame('2027-06-30', $row['next_audit_due'], 'a failed calibration does not buy more time');
        $this->assertSame('fail', ApEquipment::records($id)[0]['result']);
        $this->assertCount(0, ApEquipment::selectable($this->utc('2026-12-14 00:00:00')), 'it cannot be picked for a treatment');
    }

    public function testBadCalibrationInputIsRefused(): void
    {
        $id = $this->item(); $now = $this->utc('2026-12-14 00:00:00');
        $bad = 0;
        foreach ([
            ['done_on' => '', 'result' => 'pass'], ['done_on' => '2026-12-15', 'result' => 'pass'], ['done_on' => '14/12/2026', 'result' => 'pass'],
            ['done_on' => '2026-12-10', 'result' => 'maybe'], ['done_on' => '2026-12-10', 'result' => 'pass', 'next_due' => '2026-12-01'], ['done_on' => '2026-12-10', 'result' => 'pass', 'file_id' => 'nope'],
        ] as $in) { try { ApEquipment::recordCalibration($id, $in, 'u1', $now); } catch (InvalidArgumentException $e) { $bad++; } }
        $this->assertSame(6, $bad);
        $threw = false;
        try { ApEquipment::recordCalibration('nope', ['done_on' => '2026-12-10', 'result' => 'pass'], 'u1', $now); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
        $this->assertCount(0, ApEquipment::records($id), 'nothing half saved');
    }

    public function testViewCountsAndListEachItemWithItsStatus(): void
    {
        $now = $this->utc('2026-12-14 03:00:00');
        $this->item(['name' => 'A', 'next_audit_due' => '2027-06-01']);
        $this->item(['name' => 'B', 'next_audit_due' => '2026-12-30']);
        $this->item(['name' => 'C', 'next_audit_due' => '2026-11-01']);
        $this->item(['name' => 'D', 'next_audit_due' => '2027-06-01', 'expiry_date' => '2026-10-01']);
        $e = $this->item(['name' => 'E']); ApEquipment::logEvent($e, 'discard', 'beyond repair', 'u1');
        $v = ApEquipment::view($now);
        $this->assertSame(['ok' => 1, 'due_soon' => 1, 'overdue' => 1, 'expired' => 1, 'out' => 1, 'no_date' => 0], $v['counts']);
        $by = array_column($v['items'], null, 'name');
        $this->assertSame('due_soon', $by['B']['state']);
        $this->assertSame(16, $by['B']['days']);
        $this->assertSame(0, $by['A']['records']);
        $this->assertSame(3, $v['attention'], 'due soon, overdue and expired need attention');
    }

    public function testOfficeIsWarnedAMonthBeforeAWeekBeforeAndWhenOverdue(): void
    {
        $id = $this->item(['name' => 'Interscan 1', 'next_audit_due' => '2027-01-15']);
        ApEquipment::checkAlerts($this->utc('2026-12-10 00:00:00'));
        $this->assertCount(0, $this->sent, '36 days away: too early');
        $this->assertSame(1, ApEquipment::checkAlerts($this->utc('2026-12-16 00:00:00')), '30 days away');
        $this->assertCount(1, $this->sent);
        $this->assertSame('office@allpest.test', $this->sent[0][0]);
        $this->assertTrue(str_contains($this->sent[0][2], 'Interscan 1') && str_contains($this->sent[0][2], '2027-01-15') && str_contains($this->sent[0][2], '30 days'));
        $this->assertSame(0, ApEquipment::checkAlerts($this->utc('2026-12-30 00:00:00')), 'the same stage is not repeated');
        $this->assertSame(1, ApEquipment::checkAlerts($this->utc('2027-01-08 00:00:00')), 'a week before');
        $this->assertCount(2, $this->sent);
        $this->assertSame(0, ApEquipment::checkAlerts($this->utc('2027-01-14 00:00:00')));
        $this->assertSame(1, ApEquipment::checkAlerts($this->utc('2027-01-16 00:00:00')), 'overdue');
        $this->assertTrue(str_contains($this->sent[2][2], 'overdue'));
        ApEquipment::recordCalibration($id, ['done_on' => '2027-01-17', 'next_due' => '2027-07-17', 'result' => 'pass'], 'u1', $this->utc('2027-01-17 00:00:00'));
        $this->assertSame(0, ApEquipment::checkAlerts($this->utc('2027-01-18 00:00:00')), 'calibrated: quiet again');
        $this->assertSame(1, ApEquipment::checkAlerts($this->utc('2027-06-20 00:00:00')), 'and a month before the new date it warns again');
    }

    public function testExpiryIsWatchedSeparatelyAndOutOfServiceItemsAreSkipped(): void
    {
        $this->item(['name' => 'Sensor', 'next_audit_due' => '2028-01-01', 'expiry_date' => '2027-01-05']);
        $out = $this->item(['name' => 'Old fan', 'kind' => 'fan', 'next_audit_due' => '2026-12-20']);
        ApEquipment::logEvent($out, 'discard', 'gone', 'u1');
        $this->assertSame(1, ApEquipment::checkAlerts($this->utc('2026-12-20 00:00:00')));
        $this->assertTrue(str_contains($this->sent[0][2], 'Sensor') && str_contains($this->sent[0][2], 'xpire'));
        $this->assertFalse(str_contains($this->sent[0][2], 'Old fan'));
    }

    public function testOneEmailListsEverythingNewAndNothingIsMarkedWithoutAnAddressOrWhenMailFails(): void
    {
        ApSettings::set('company_email', '');
        $this->item(['name' => 'A', 'next_audit_due' => '2026-12-20']);
        $this->item(['name' => 'B', 'kind' => 'fan', 'next_audit_due' => '2026-12-25']);
        $now = $this->utc('2026-12-14 00:00:00');
        $this->assertSame(0, ApEquipment::checkAlerts($now));
        $this->assertCount(0, $this->sent, 'no address yet');
        ApSettings::set('staff_email', 'staff@allpest.test');
        ApEquipment::setMailer(function (): void { throw new RuntimeException('smtp down'); });
        $this->assertSame(0, ApEquipment::checkAlerts($now));
        ApEquipment::setMailer(function (string $to, string $s, string $b): void { $this->sent[] = [$to, $s, $b]; });
        $this->assertSame(2, ApEquipment::checkAlerts($now), 'the missed ones go out later, together');
        $this->assertCount(1, $this->sent, 'one email for both');
        $this->assertSame('staff@allpest.test', $this->sent[0][0], 'the staff address is the fallback');
    }

    public function testScreenMenuAndWorkerAreWiredUp(): void
    {
        $m = $this->src('modules/allpest_equipment/allpest_equipment.php');
        foreach (['id="eq-list"', 'id="eq-chips"', 'role="alert"', 'data-act="calibrate"', 'data-act="records"', 'data-act="edit"', 'data-act="service"', 'type="file"', 'purpose', 'api/allpest/upload.php', 'api/allpest/file.php', 'ApModal.open', 'Calibration due', 'Expiry'] as $n) { $this->assertTrue(str_contains($m, $n), "equipment screen has $n"); }
        require_once dirname(__DIR__, 3) . '/core/allpest/ApForms.php';
        $this->assertTrue(str_contains($this->src('core/allpest/ApForms.php'), "'allpest_equipment' =>"), 'menu entry');
        $this->assertTrue(str_contains($this->src('assets/js/nubuilder-next.js'), "'allpest_equipment'"), 'shell knows the module');
        $this->assertTrue(str_contains($this->src('cron/allpest_worker.php'), 'ApEquipment::checkAlerts'));
        $api = $this->src('api/allpest/equipment.php');
        foreach (["\$_GET['view']", "\$_GET['records']", "case 'calibration'", "case 'update'", 'ApEquipment::recordCalibration', 'ApEquipment::save'] as $n) { $this->assertTrue(str_contains($api, $n), "equipment api has $n"); }
    }
}
