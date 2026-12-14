<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApStock', 'ApEquipment', 'ApReadiness'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Go-live checklist: what is still missing before All Pest staff can test. */
final class ApReadinessTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApReadiness::setProbe(['gs' => static fn (): bool => true, 'logo' => static fn (): bool => true]);
    }

    private function by(): array { return array_column(ApReadiness::run(new DateTimeImmutable('2026-12-14 03:00:00', new DateTimeZone('UTC')))['items'], null, 'id'); }

    public function testAnEmptyInstallListsWhatIsMissing(): void
    {
        $r = ApReadiness::run(new DateTimeImmutable('2026-12-14 03:00:00', new DateTimeZone('UTC')));
        $by = array_column($r['items'], null, 'id');
        foreach (['company', 'email', 'logo', 'erpx', 'cert_no', 'technician', 'stock', 'equipment', 'worker', 'ghostscript'] as $id) { $this->assertArrayHasKey($id, $by, $id); }
        $this->assertFalse($by['company']['ok']);
        $this->assertFalse($by['email']['ok']);
        $this->assertFalse($by['technician']['ok']);
        $this->assertFalse($by['stock']['ok']);
        $this->assertFalse($by['equipment']['ok']);
        $this->assertFalse($by['worker']['ok']);
        $this->assertTrue($by['ghostscript']['ok']);
        foreach ($r['items'] as $i) { $this->assertNotSame('', $i['fix'], $i['id'] . ' says where to fix it'); $this->assertNotSame('', $i['label']); }
        $this->assertSame(count($r['items']), $r['total']);
        $this->assertSame(2, $r['done'], 'logo and ghostscript are the only ones passing');
    }

    public function testEachCheckTurnsGreenWhenItsThingIsDone(): void
    {
        ApSettings::set('company_name', 'All Pest');
        ApSettings::set('company_email', 'office@allpest.test');
        ApSettings::set('erpx.base_url', 'https://erp.example.test');
        ApSettings::set('erpx.api_key', 'k');
        ApSettings::set('jobcert.next', '71');
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'full_name' => 'Sam', 'registration_no' => 'R1', 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $lot = ApStock::createLot('L1', 'x', 1.0);
        ApStock::receive($lot, 5000, 'u', 'dn');
        ApEquipment::save(['kind' => 'detector', 'name' => 'D', 'next_audit_due' => '2027-06-01'], null);
        ApSettings::set('worker.last_run', '2026-12-14 02:00:00');
        $by = $this->by();
        foreach ($by as $id => $i) { $this->assertTrue($i['ok'], "$id should pass: " . $i['detail']); }
    }

    public function testATechnicianNeedsARegistrationAndTheWorkerMustBeRecent(): void
    {
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'full_name' => 'Sam', 'registration_no' => '', 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->assertFalse($this->by()['technician']['ok'], 'registration number is needed on certificates');
        ApSettings::set('worker.last_run', '2026-12-12 02:00:00');
        $this->assertFalse($this->by()['worker']['ok'], 'two days ago: cron has stopped');
        $this->assertTrue(str_contains($this->by()['worker']['detail'], '2026-12-12'));
    }

    public function testMissingGhostscriptIsReportedAndEquipmentWithoutDatesDoesNotCount(): void
    {
        ApReadiness::setProbe(['gs' => static fn (): bool => false, 'logo' => static fn (): bool => false]);
        $this->assertFalse($this->by()['ghostscript']['ok']);
        $this->assertFalse($this->by()['logo']['ok']);
        ApEquipment::save(['kind' => 'detector', 'name' => 'D'], null);
        $this->assertFalse($this->by()['equipment']['ok'], 'an item with no calibration date cannot be tracked');
    }

    public function testApiScreenAndWorkerAreWiredUp(): void
    {
        $root = dirname(__DIR__, 3);
        $api = (string)file_get_contents($root . '/api/allpest/readiness.php');
        $this->assertTrue(str_contains($api, 'ApReadiness::run') && str_contains($api, "ApAccess::guard"));
        $m = (string)file_get_contents($root . '/modules/allpest_settings/allpest_settings.php');
        $this->assertTrue(str_contains($m, "'readiness'") && str_contains($m, 'api/allpest/readiness.php') && str_contains($m, 'id="rd-list"'));
        $this->assertTrue(str_contains((string)file_get_contents($root . '/cron/allpest_worker.php'), "worker.last_run"));
    }
}
