<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApOperationsReport'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The operations report: one period, headline figures, trend by month, and breakdowns by client, technician and schedule, as a screen, a PDF and an Excel file. */
final class ApOperationsReportTest extends TestCase
{
    private ApTestDb $db;
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function job(string $client, string $tech, string $sched, string $utcDay, float $g, int $containers, float $topUp = 0.0): void
    {
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . substr($rid, 0, 6), 'customer_name' => $client, 'customer_email' => 'a@b.c', 'created_at' => $utcDay . ' 01:00:00']);
        $te = $this->db->fetchOne('SELECT id FROM ap_technicians WHERE full_name = ?', [$tech])['id'] ?? null;
        if (!$te) { $te = ApId::uuid(); $this->db->insert('ap_technicians', ['id' => $te, 'full_name' => $tech]); }
        $sc = $this->db->fetchOne('SELECT id FROM ap_schedules WHERE name = ?', [$sched])['id'] ?? null;
        if (!$sc) { $sc = ApId::uuid(); $this->db->insert('ap_schedules', ['id' => $sc, 'name' => $sched, 'treatment_type' => 'general', 'dose_rate' => 48, 'exposure_hours' => 24, 'min_temp_c' => 21]); }
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'technician_id' => $te, 'schedule_id' => $sc, 'status' => 'closed', 'applied_g' => $g, 'topup_g' => $topUp ?: null, 'injected_at' => $utcDay . ' 02:00:00', 'closed_at' => $utcDay . ' 20:00:00']);
        for ($i = 0; $i < $containers; $i++) {
            $cid = ApId::uuid();
            $this->db->insert('ap_consignments', ['id' => $cid, 'request_id' => $rid, 'container_no' => 'C' . $i . substr($tid, 0, 4)]);
            $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $cid]);
        }
    }

    private function seed(): void
    {
        $this->job('Gibsons', 'Jone', 'General 48', '2026-01-10', 1600, 2);
        $this->job('Gibsons', 'Jone', 'General 48', '2026-02-05', 800, 1, 200);
        $this->job('Pacific Co', 'Ana', 'Perishable 32', '2026-02-20', 400, 1);
        $this->job('Outside', 'Ana', 'Perishable 32', '2025-06-01', 9999, 5);
    }

    public function testHeadlineFiguresCoverOnlyThePeriod(): void
    {
        $this->seed();
        $d = ApOperationsReport::data('2026-01-01', '2026-02-28');
        $this->assertSame(3, $d['kpis']['treatments']);
        $this->assertSame(4, $d['kpis']['containers']);
        $this->assertSame(3.0, $d['kpis']['gas_kg']);   // 1600 + 800 + 200 + 400 g
        $this->assertSame(3, $d['kpis']['requests']);
    }

    public function testBreakdownsAreRankedByGas(): void
    {
        $this->seed();
        $d = ApOperationsReport::data('2026-01-01', '2026-02-28');
        $this->assertSame('Gibsons', $d['clients'][0]['name']);
        $this->assertSame(2, $d['clients'][0]['treatments']);
        $this->assertSame(2.6, $d['clients'][0]['gas_kg']);
        $this->assertSame(['Jone', 'Ana'], array_column($d['technicians'], 'name'));
        $this->assertSame(['General 48', 'Perishable 32'], array_column($d['schedules'], 'name'));
    }

    public function testMonthlyTrendListsEveryMonthEvenIfEmpty(): void
    {
        $this->seed();
        $d = ApOperationsReport::data('2026-01-01', '2026-03-31');
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($d['months'], 'month'));
        $this->assertSame(0, $d['months'][2]['treatments']);
        $this->assertSame(1.6, $d['months'][0]['gas_kg']);
    }

    public function testEmptyPeriodGivesZerosNotErrors(): void
    {
        $d = ApOperationsReport::data('2030-01-01', '2030-01-31');
        $this->assertSame(0, $d['kpis']['treatments']);
        $this->assertSame([], $d['clients']);
        $this->assertStringStartsWith('%PDF', ApOperationsReport::pdf($d));
    }

    public function testRangeIsValidated(): void
    {
        foreach ([['2026-02-01', '2026-01-01'], ['nope', '2026-01-01'], ['2026-13-01', '2026-13-02']] as [$a, $b]) {
            $this->assertFalse(ApOperationsReport::validRange($a, $b), "$a $b");
        }
        $this->assertTrue(ApOperationsReport::validRange('2026-01-01', '2026-01-31'));
    }

    public function testPdfAndExcelAreRealFiles(): void
    {
        $this->seed();
        $d = ApOperationsReport::data('2026-01-01', '2026-02-28');
        $this->assertStringStartsWith('%PDF', ApOperationsReport::pdf($d));
        $x = ApOperationsReport::xlsx($d);
        $this->assertStringStartsWith('PK', $x);
        $tmp = sys_get_temp_dir() . '/ap_ops_' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($tmp, $x);
        $z = new ZipArchive();
        $this->assertTrue($z->open($tmp) === true);
        $wb = (string)$z->getFromName('xl/workbook.xml');
        foreach (['Summary', 'By month', 'By client', 'By technician', 'By schedule'] as $n) { $this->assertTrue(str_contains($wb, $n), "sheet $n"); }
        $z->close(); unlink($tmp);
    }

    public function testScreenApiAndWiring(): void
    {
        $m = $this->src('modules/allpest_ops_report/allpest_ops_report.php');
        foreach (['admin.pages', 'api/allpest/ops_report.php', 'id="rp-from"', 'id="rp-to"', 'data-range="month"', 'data-range="last-month"', 'data-range="quarter"', 'data-range="year"', 'Download PDF', 'Download Excel', 'role="status"'] as $n) {
            $this->assertTrue(str_contains($m, $n), "screen has $n");
        }
        $a = $this->src('api/allpest/ops_report.php');
        foreach (['admin.pages', 'pdf', 'xlsx', 'validRange'] as $n) { $this->assertTrue(str_contains($a, $n), "api has $n"); }
        $this->assertTrue(str_contains($this->src('core/allpest/ApForms.php'), "'allpest_ops_report' =>"));
        $this->assertTrue(str_contains($this->src('assets/js/nubuilder-next.js'), "'allpest_ops_report'"));
    }
}
