<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApDashboard', 'ApReportHub'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The Reports hub: every All Pest report as a tab with period and field filters, shown on screen and downloadable as PDF or Excel. */
final class ApReportHubTest extends TestCase
{
    private ApTestDb $db;
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function invoice(string $no, string $customer, string $status, string $day, float $total): void
    {
        $rid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . $no, 'customer_name' => $customer, 'customer_email' => 'a@b.c']);
        $this->db->insert('ap_invoices', ['id' => ApId::uuid(), 'request_id' => $rid, 'invoice_no' => $no, 'status' => $status, 'customer_name' => $customer, 'subtotal' => $total, 'total' => $total, 'created_at' => $day . ' 03:00:00']);
    }

    public function testEveryReportHasATabAndRunsOnAnEmptyInstall(): void
    {
        $tabs = ApReportHub::tabs();
        $this->assertSame(['ap_fumigations', 'ap_gas_usage', 'ap_inventory', 'ap_stock_ledger', 'ap_invoices', 'ap_certificates', 'ap_technicians'], array_column($tabs, 'code'));
        foreach ($tabs as $t) {
            $r = ApReportHub::run($t['code'], []);
            $this->assertSame(0, $r['total'], $t['code']);
            $this->assertSame([], $r['rows']);
            $this->assertNotSame([], $r['columns']);
        }
    }

    public function testPeriodAndFieldFiltersNarrowTheRows(): void
    {
        $this->invoice('INV-1', 'Gibsons', 'draft', '2026-01-10', 100.0);
        $this->invoice('INV-2', 'Gibsons', 'posted', '2026-02-10', 250.5);
        $this->invoice('INV-3', 'Pacific Co', 'posted', '2026-02-20', 40.0);
        $all = ApReportHub::run('ap_invoices', []);
        $this->assertSame(3, $all['total']);
        $this->assertSame(390.5, $all['totals']['total']);
        $feb = ApReportHub::run('ap_invoices', ['from' => '2026-02-01', 'to' => '2026-02-28']);
        $this->assertSame(2, $feb['total']);
        $this->assertSame(1, ApReportHub::run('ap_invoices', ['status' => 'draft'])['total']);
        $this->assertSame(2, ApReportHub::run('ap_invoices', ['customer' => 'gibs'])['total']);
        $this->assertSame(0, ApReportHub::run('ap_invoices', ['customer' => "x' OR '1'='1"])['total'], 'values are bound, never pasted into SQL');
    }

    public function testNewestFirstAndRowCapOnScreenOnly(): void
    {
        for ($i = 1; $i <= 5; $i++) { $this->invoice('INV-' . $i, 'C', 'draft', '2026-03-0' . $i, 10.0); }
        $r = ApReportHub::run('ap_invoices', [], 3);
        $this->assertSame(5, $r['total']);
        $this->assertCount(3, $r['rows']);
        $this->assertSame('INV-5', $r['rows'][0]['invoice_no']);
        $this->assertCount(5, ApReportHub::run('ap_invoices', [], 0)['rows'], 'an export has every row');
    }

    public function testUnknownReportAndBadDatesAreRefused(): void
    {
        foreach ([['nope', []], ['ap_invoices', ['from' => 'x']], ['ap_invoices', ['from' => '2026-03-01', 'to' => '2026-01-01']]] as [$c, $p]) {
            try { ApReportHub::run($c, $p); $this->assertTrue(false, "should refuse $c"); } catch (InvalidArgumentException $e) { $this->assertNotSame('', $e->getMessage()); }
        }
    }

    public function testPdfAndExcelAreRealFiles(): void
    {
        $this->invoice('INV-1', 'Gibsons', 'posted', '2026-02-10', 250.5);
        $r = ApReportHub::run('ap_invoices', ['from' => '2026-02-01', 'to' => '2026-02-28'], 0);
        $this->assertStringStartsWith('%PDF', ApReportHub::pdf($r));
        $this->assertStringStartsWith('%PDF', ApReportHub::pdf(ApReportHub::run('ap_technicians', [], 0)), 'an empty report still prints');
        $x = ApReportHub::xlsx($r);
        $this->assertStringStartsWith('PK', $x);
        $tmp = sys_get_temp_dir() . '/ap_hub_' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($tmp, $x);
        $z = new ZipArchive();
        $this->assertTrue($z->open($tmp) === true);
        $sheet = (string)$z->getFromName('xl/worksheets/sheet1.xml') . (string)$z->getFromName('xl/sharedStrings.xml');
        $this->assertTrue(str_contains($sheet, 'INV-1'));
        $z->close(); unlink($tmp);
    }

    public function testScreenApiMenuAndShellAreWired(): void
    {
        $m = $this->src('modules/allpest_reports/allpest_reports.php');
        foreach (['admin.pages', 'api/allpest/report_hub.php', 'id="rh-tabs"', 'role="tablist"', 'id="rh-chips"', 'id="rh-filters"', 'id="rh-table"', 'Download PDF', 'Download Excel', 'role="status"', 'data-range="month"'] as $n) {
            $this->assertTrue(str_contains($m, $n), "screen has $n");
        }
        // phone layout: rows become cards, filters fold away, the period buttons scroll sideways, touch targets are large
        foreach (['@media(max-width:720px)', 'class="rh-cards"', 'rh-card', 'id="rh-ftoggle"', 'aria-expanded', 'min-height:44px', 'overflow-x:auto', "addEventListener('change'"] as $n) {
            $this->assertTrue(str_contains($m, $n), "phone layout has $n");
        }
        $a = $this->src('api/allpest/report_hub.php');
        foreach (['admin.pages', 'pdf', 'xlsx', 'ApReportHub::run'] as $n) { $this->assertTrue(str_contains($a, $n), "api has $n"); }
        $this->assertTrue(str_contains($this->src('core/allpest/ApForms.php'), "'allpest_reports' => ['Reports'"));
        $this->assertTrue(str_contains($this->src('assets/js/nubuilder-next.js'), "'allpest_reports'"));
    }

    public function testDownloadsAreSentCleanAndAFailureIsNeverSavedAsAFile(): void
    {
        require_once dirname(__DIR__, 3) . '/core/allpest/ApDownload.php';
        $h = ApDownload::headers('abcd', 'application/pdf', 'My report 1.pdf');
        $this->assertContains('Content-Length: 4', $h);
        $this->assertContains('X-Content-Type-Options: nosniff', $h);
        $this->assertContains('Content-Encoding: identity', $h);
        $this->assertTrue(str_contains(implode("\n", $h), 'filename="My report 1.pdf"'));
        foreach (['api/allpest/report_hub.php', 'api/allpest/ops_report.php'] as $f) {
            $a = $this->src($f);
            $this->assertTrue(str_contains($a, 'ApDownload::sendBuilt'), "$f builds the file before sending any download headers");
            $this->assertFalse(str_contains($a, "header('Content-Disposition"), "$f leaves headers to ApDownload");
        }
        foreach (['modules/allpest_reports/allpest_reports.php', 'modules/allpest_ops_report/allpest_ops_report.php'] as $f) {
            $m = $this->src($f);
            $this->assertTrue(str_contains($m, "indexOf(magic) !== 0"), "$f checks the file before saving it");
            $this->assertFalse(str_contains($m, 'location.href'), "$f does not navigate away to download");
        }
    }
}
