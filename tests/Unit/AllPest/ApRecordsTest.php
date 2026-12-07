<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApRecords', 'ApDashboard'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}
require_once dirname(__DIR__, 3) . '/core/WidgetSql.php';

/** What the dashboard tiles link to: the records behind each number, using the same rules as the tile. */
final class ApRecordsTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->tech = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $this->tech, 'full_name' => 'Tane Rua', 'registration_no' => 'R1', 'registration_expiry' => '2030-01-01', 'status' => 'active', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }
    private string $tech;

    /** One ROF with the given container results (null = still untested). @return array{rof:string,containers:array<int,string>} */
    private function rof(string $status, array $results, string $customer = 'Pacific Timber', ?string $closedDaysAgo = '2', string $ref = 'AP-1'): array
    {
        $now = date('Y-m-d H:i:s');
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => $ref, 'status' => 'in_progress', 'customer_name' => $customer, 'customer_email' => 'a@b.c', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'rof_type' => 'general', 'status' => $status, 'rof_no' => $ref . '-1', 'technician_id' => $this->tech,
            'closed_at' => $closedDaysAgo === null ? null : date('Y-m-d H:i:s', strtotime("-{$closedDaysAgo} days")), 'created_at' => $now, 'updated_at' => $now]);
        $nos = [];
        foreach ($results as $i => $res) {
            $con = ApId::uuid(); $no = $ref . '-C' . ($i + 1); $nos[] = $no;
            $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $rid, 'container_no' => $no, 'created_at' => $now]);
            $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $con, 'result' => $res, 'tlv_ppm' => $res === 'fail' ? 4.5 : null]);
        }
        return ['rof' => $tid, 'containers' => $nos];
    }

    public function testFailedListsEveryFailedContainerWithWhereItCameFrom(): void
    {
        $this->rof('closed', ['pass', 'fail', 'fail'], 'Pacific Timber', '2', 'AP-1');
        $this->rof('closed', ['pass'], 'Other Co', '2', 'AP-2');
        $rows = ApRecords::list('failed');
        $this->assertCount(2, $rows);
        $this->assertSame(['AP-1-C2', 'AP-1-C3'], array_column($rows, 'container_no'));
        $this->assertSame('fail', $rows[0]['result']);
        $this->assertSame('Pacific Timber', $rows[0]['customer']);
        $this->assertSame('AP-1', $rows[0]['reference']);
        $this->assertSame('AP-1-1', $rows[0]['rof_no']);
        $this->assertSame('Tane Rua', $rows[0]['technician']);
        $this->assertNotEmpty($rows[0]['treatment_id']);
    }

    public function testFailedCountMatchesTheDashboardTileForTheSameWindow(): void
    {
        $this->rof('closed', ['fail', 'pass'], 'A', '2', 'AP-1');
        $this->rof('closed', ['fail'], 'B', '200', 'AP-2');            // older than 90 days: outside the tile and the default list
        $this->rof('exposure', ['fail'], 'C', null, 'AP-3');            // not closed yet: not counted
        $tile = null;
        foreach (ApDashboard::widgets() as $w) { if ($w['key'] === 'allpest.failed') { $tile = $w; } }
        $value = (int)$this->db->fetchOne(NuWidgetSql::substitute($tile['config']['sql'], 'u', 'r'))['value'];
        $this->assertSame($value, ApRecords::counts(90)['failed']);
        $this->assertSame($value, count(ApRecords::list('failed', '', date('Y-m-d', strtotime('-90 days')))));
        $this->assertSame(1, $value);
    }

    public function testOpenListsOneRowPerRofThatIsNotFinished(): void
    {
        $this->rof('exposure', [null, null], 'Open Co', null, 'AP-5');
        $this->rof('closed', ['pass'], 'Done Co', '1', 'AP-6');
        $rows = ApRecords::list('open');
        $this->assertCount(1, $rows);
        $this->assertSame('Open Co', $rows[0]['customer']);
        $this->assertSame('AP-5-C1, AP-5-C2', $rows[0]['containers']);
        $this->assertSame(2, $rows[0]['container_count']);
        $this->assertSame('exposure', $rows[0]['status']);
        $tile = null;
        foreach (ApDashboard::widgets() as $w) { if ($w['key'] === 'allpest.rofs_open') { $tile = $w; } }
        $this->assertSame((int)$this->db->fetchOne($tile['config']['sql'])['value'], ApRecords::counts(90)['open']);
    }

    public function testCertEmailListsCertificatesWaitingToBeEmailed(): void
    {
        $r = $this->rof('closed', ['pass', 'pass'], 'Mail Co', '1', 'AP-7');
        $tcs = $this->db->fetchAll('SELECT id FROM ap_treatment_containers WHERE treatment_id = ?', [$r['rof']]);
        foreach ($tcs as $i => $tc) {
            $this->db->insert('ap_certificates', ['id' => ApId::uuid(), 'treatment_id' => $r['rof'], 'container_id' => $tc['id'], 'number' => 'AP-2026-0000' . ($i + 1), 'content_sha256' => str_repeat('a', 64), 'issued_at' => date('Y-m-d H:i:s'), 'email_pending' => $i === 0 ? 1 : 0, 'created_at' => date('Y-m-d H:i:s')]);
        }
        $rows = ApRecords::list('cert_email');
        $this->assertCount(1, $rows);
        $this->assertSame('AP-2026-00001', $rows[0]['certificate_no']);
        $this->assertSame('Mail Co', $rows[0]['customer']);
        $this->assertSame(1, ApRecords::counts(90)['cert_email']);
    }

    public function testSearchNarrowsByCustomerContainerOrRof(): void
    {
        $this->rof('closed', ['fail'], 'Pacific Timber', '2', 'AP-1');
        $this->rof('closed', ['fail'], 'Harbour Foods', '2', 'AP-2');
        $this->assertCount(1, ApRecords::list('failed', 'harbour'));
        $this->assertCount(1, ApRecords::list('failed', 'AP-1-C1'));
        $this->assertCount(2, ApRecords::list('failed', ''));
        $this->assertCount(0, ApRecords::list('failed', 'nobody'));
    }

    public function testDateRangeAppliesToWhenTheRofClosed(): void
    {
        $this->rof('closed', ['fail'], 'Recent', '2', 'AP-1');
        $this->rof('closed', ['fail'], 'Old', '40', 'AP-2');
        $this->assertCount(1, ApRecords::list('failed', '', date('Y-m-d', strtotime('-10 days'))));
        $this->assertCount(1, ApRecords::list('failed', '', date('Y-m-d', strtotime('-60 days')), date('Y-m-d', strtotime('-20 days'))));
    }

    public function testNewestFirstAndAnUnknownViewIsRefused(): void
    {
        $this->rof('closed', ['fail'], 'Older', '5', 'AP-1');
        $this->rof('closed', ['fail'], 'Newer', '1', 'AP-2');
        $this->assertSame(['Newer', 'Older'], array_column(ApRecords::list('failed'), 'customer'));
        $threw = false;
        try { ApRecords::list('everything'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testPassedAndAllViews(): void
    {
        $this->rof('closed', ['pass', 'fail'], 'A', '2', 'AP-1');
        $this->assertCount(1, ApRecords::list('passed'));
        $this->assertCount(2, ApRecords::list('all'));
    }
}
