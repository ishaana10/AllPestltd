<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApEquipment', 'ApStock', 'ApHome'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The All Pest home dashboard: headline figures with trend, things needing attention, a six-month chart, recent activity and top clients. */
final class ApHomeTest extends TestCase
{
    private ApTestDb $db;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->now = new DateTimeImmutable('2026-12-15 03:00:00', new DateTimeZone('UTC'));
    }

    private function treatment(string $client, string $utcDay, float $g, int $containers, string $status = 'closed'): string
    {
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . substr($rid, 0, 6), 'customer_name' => $client, 'customer_email' => 'a@b.c', 'status' => 'in_progress', 'created_at' => $utcDay . ' 01:00:00']);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'status' => $status, 'applied_g' => $g, 'injected_at' => $utcDay . ' 02:00:00', 'closed_at' => $utcDay . ' 20:00:00']);
        for ($i = 0; $i < $containers; $i++) {
            $cid = ApId::uuid();
            $this->db->insert('ap_consignments', ['id' => $cid, 'request_id' => $rid, 'container_no' => 'C' . $i . substr($tid, 0, 4)]);
            $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $cid]);
        }
        return $rid;
    }

    private function invoice(string $rid, string $client, string $date, float $total, string $status = 'posted'): void
    {
        $this->db->insert('ap_invoices', ['id' => ApId::uuid(), 'request_id' => $rid, 'invoice_no' => 'INV-' . substr($rid, 0, 6), 'status' => $status, 'invoice_date' => $date, 'customer_name' => $client, 'total' => $total]);
    }

    public function testHeadlineFiguresCompareThirtyDaysWithTheThirtyBefore(): void
    {
        $this->treatment('Gibsons', '2026-12-10', 1600, 2);   // this period
        $this->treatment('Gibsons', '2026-12-01', 800, 1);    // this period
        $this->treatment('Gibsons', '2026-11-05', 400, 1);    // previous period
        $this->treatment('Gibsons', '2026-05-05', 9999, 9);   // outside both
        $d = ApHome::data($this->now);
        $this->assertSame(2.0, (float)$d['kpis']['treatments']['value']);
        $this->assertSame(1.0, (float)$d['kpis']['treatments']['prev']);
        $this->assertSame(100, $d['kpis']['treatments']['delta_pct']);
        $this->assertSame(3.0, (float)$d['kpis']['containers']['value']);
        $this->assertSame(2.4, (float)$d['kpis']['gas_kg']['value']);
        $this->assertSame(14, count($d['kpis']['treatments']['spark']));
        $this->assertSame(1.0, $d['kpis']['treatments']['spark'][13 - 5], 'the 10th falls five days before the 15th');
    }

    public function testCompletedPestControlJobsAreCounted(): void
    {
        $rid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-J1', 'customer_name' => 'Coral Bay', 'customer_email' => 'a@b.c']);
        $this->db->insert('ap_jobs', ['id' => ApId::uuid(), 'request_id' => $rid, 'job_no' => 'J-1', 'service' => 'spraying', 'status' => 'completed', 'job_date' => '2026-12-12', 'completed_at' => '2026-12-12 03:00:00']);
        $this->db->insert('ap_jobs', ['id' => ApId::uuid(), 'request_id' => $rid, 'job_no' => 'J-2', 'service' => 'spraying', 'status' => 'open', 'job_date' => '2026-12-12']);
        $this->assertSame(1.0, (float)ApHome::data($this->now)['kpis']['jobs']['value'], 'only the completed job counts');
    }

    public function testNoPreviousFiguresGivesNoPercentageInsteadOfDividingByZero(): void
    {
        $this->treatment('Gibsons', '2026-12-10', 1600, 2);
        $this->assertNull(ApHome::data($this->now)['kpis']['treatments']['delta_pct']);
    }

    public function testRevenueCountsIssuedInvoicesNotDrafts(): void
    {
        $r1 = $this->treatment('Gibsons', '2026-12-10', 1600, 1);
        $r2 = $this->treatment('Pacific Co', '2026-12-09', 800, 1);
        $this->invoice($r1, 'Gibsons', '2026-12-11', 1000.50);
        $this->invoice($r2, 'Pacific Co', '2026-12-11', 500, 'draft');
        $d = ApHome::data($this->now);
        $this->assertSame(1000.5, (float)$d['kpis']['revenue']['value']);
    }

    public function testAttentionListsOnlyWhatNeedsAction(): void
    {
        $this->assertSame([], ApHome::data($this->now)['attention'], 'a quiet system has nothing to flag');

        $r = $this->treatment('Gibsons', '2026-12-10', 1600, 1, 'injected');   // still open
        $this->invoice($r, 'Gibsons', '2026-12-11', 100, 'draft');
        $this->db->insert('ap_equipment', ['id' => ApId::uuid(), 'kind' => 'detector', 'name' => 'Halide', 'status' => 'in_service', 'next_audit_due' => '2026-12-01']);
        $keys = array_column(ApHome::data($this->now)['attention'], 'key');
        $this->assertContains('open_treatments', $keys);
        $this->assertContains('invoices_waiting', $keys);
        $this->assertContains('equipment_due', $keys);
        foreach (ApHome::data($this->now)['attention'] as $a) {
            $this->assertTrue($a['count'] > 0 && $a['title'] !== '' && $a['go'] !== '' && in_array($a['tone'], ['warn', 'bad', 'info'], true));
        }
    }

    public function testSixMonthChartIsZeroFilledAndOldestFirst(): void
    {
        $this->treatment('Gibsons', '2026-12-10', 1600, 2);
        $this->treatment('Gibsons', '2026-10-10', 800, 1);
        $m = ApHome::data($this->now)['months'];
        $this->assertSame(6, count($m));
        $this->assertSame('Jul 2026', $m[0]['label']);
        $this->assertSame('Dec 2026', $m[5]['label']);
        $this->assertSame(1, $m[3]['treatments']);
        $this->assertSame(0, $m[4]['treatments']);
        $this->assertSame(1, $m[5]['treatments']);
        $this->assertSame(2, $m[5]['containers']);
    }

    public function testTopClientsAreRankedByRevenueOverNinetyDays(): void
    {
        $a = $this->treatment('Gibsons', '2026-12-10', 100, 1);
        $b = $this->treatment('Pacific Co', '2026-11-10', 100, 1);
        $c = $this->treatment('Old Co', '2026-01-10', 100, 1);
        $this->invoice($a, 'Gibsons', '2026-12-11', 300);
        $this->invoice($b, 'Pacific Co', '2026-11-11', 900);
        $this->invoice($c, 'Old Co', '2026-01-11', 5000);
        $t = ApHome::data($this->now)['top_clients'];
        $this->assertSame(['Pacific Co', 'Gibsons'], array_column($t, 'name'));
        $this->assertSame(900.0, (float)$t[0]['revenue']);
    }

    public function testRecentActivityIsNewestFirstAndCapped(): void
    {
        for ($i = 1; $i <= 12; $i++) { $this->treatment('Client ' . $i, sprintf('2026-12-%02d', $i), 100, 1); }
        $r = ApHome::data($this->now)['recent'];
        $this->assertSame(10, count($r));
        $this->assertTrue(strcmp($r[0]['at'], $r[9]['at']) >= 0);
        foreach ($r as $row) { $this->assertTrue($row['title'] !== '' && $row['kind'] !== ''); }
    }

    public function testEmptySystemStillReturnsEveryPart(): void
    {
        $d = ApHome::data($this->now);
        foreach (['kpis', 'attention', 'months', 'top_clients', 'recent', 'pipeline', 'generated_at'] as $k) { $this->assertArrayHasKey($k, $d); }
        $this->assertSame(0, (int)$d['kpis']['treatments']['value']);
    }
}
