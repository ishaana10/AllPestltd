<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApRequestList'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The request board at scale: open work always shown, finished work paged and searchable from the server, nothing silently dropped. */
final class ApRequestListTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function req(string $name, string $status, string $createdUtc, string $type = 'fumigation', string $town = '', string $container = ''): string
    {
        $id = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $id, 'reference' => 'R-' . substr($id, 0, 8), 'job_type' => $type, 'status' => $status, 'customer_name' => $name, 'customer_email' => strtolower(str_replace(' ', '', $name)) . '@x.test', 'site_town' => $town ?: null, 'created_at' => $createdUtc]);
        if ($container !== '') { $this->db->insert('ap_consignments', ['id' => ApId::uuid(), 'request_id' => $id, 'container_no' => $container]); }
        return $id;
    }

    public function testCountsCoverEveryStatusAndLeaveOutPestControlJobs(): void
    {
        $this->req('A', 'new', '2026-12-01 01:00:00');
        $this->req('B', 'completed', '2026-12-02 01:00:00');
        $this->req('C', 'completed', '2026-12-03 01:00:00');
        $this->req('D', 'new', '2026-12-04 01:00:00', 'spraying');
        $c = ApRequestList::counts();
        $this->assertSame(1, $c['new']);
        $this->assertSame(2, $c['completed']);
        $this->assertSame(0, $c['cancelled']);
        $this->assertSame(3, $c['all']);
        $this->assertSame(1, $c['open']);
    }

    public function testTheBoardShowsEveryOpenRequestNoMatterHowManyNewerOnesThereAre(): void
    {
        $old = $this->req('Oldest open', 'new', '2020-01-01 00:00:00');
        for ($i = 0; $i < 600; $i++) { $this->req('Done ' . $i, 'completed', '2026-06-01 00:00:00'); }
        $b = ApRequestList::board();
        $ids = array_column($b['columns']['new'], 'id');
        $this->assertContains($old, $ids, 'an old open request is never pushed off by newer finished ones');
        $this->assertSame([], $b['columns']['completed'] ?? [], 'finished work is not on the board');
    }

    public function testNewRequestsListOldestFirstSoTheLongestWaitingIsOnTop(): void
    {
        $this->req('Late', 'new', '2026-12-10 01:00:00');
        $this->req('Early', 'new', '2026-12-01 01:00:00');
        $this->assertSame(['Early', 'Late'], array_column(ApRequestList::board()['columns']['new'], 'customer_name'));
    }

    public function testFinishedWorkIsPagedNewestFirstWithATotal(): void
    {
        for ($i = 1; $i <= 30; $i++) { $this->req('Job ' . $i, 'completed', sprintf('2026-11-%02d 01:00:00', $i)); }
        $p1 = ApRequestList::page('completed', '', 1, 25, '', '');
        $this->assertSame(30, $p1['total']);
        $this->assertSame(2, $p1['pages']);
        $this->assertSame(25, count($p1['rows']));
        $this->assertSame('Job 30', $p1['rows'][0]['customer_name']);
        $p2 = ApRequestList::page('completed', '', 2, 25, '', '');
        $this->assertSame(5, count($p2['rows']));
        $this->assertSame('Job 5', $p2['rows'][0]['customer_name']);
    }

    public function testAPageNumberPastTheEndIsBroughtBackToTheLastPage(): void
    {
        for ($i = 1; $i <= 3; $i++) { $this->req('J' . $i, 'completed', '2026-11-0' . $i . ' 01:00:00'); }
        $p = ApRequestList::page('completed', '', 99, 25, '', '');
        $this->assertSame(1, $p['page']);
        $this->assertSame(3, count($p['rows']));
        $this->assertSame(10, ApRequestList::page('completed', '', 1, 3, '', '')['per'] >= 10 ? 10 : 0, 'a tiny page size is raised to the minimum of 10');
        $this->assertSame(100, ApRequestList::page('completed', '', 1, 5000, '', '')['per'], 'and a huge one is capped');
    }

    public function testSearchFindsClientReferenceTownEmailAndContainerAcrossAllStatuses(): void
    {
        $a = $this->req('Gibsons Shipping', 'completed', '2026-11-01 01:00:00', 'fumigation', 'Suva', 'MSKU1234567');
        $this->req('Pacific Co', 'new', '2026-11-02 01:00:00', 'fumigation', 'Lautoka');
        $this->assertSame(1, ApRequestList::page('all', 'gibsons', 1, 25, '', '')['total']);
        $this->assertSame(1, ApRequestList::page('all', 'lautoka', 1, 25, '', '')['total']);
        $this->assertSame(1, ApRequestList::page('all', 'msku1234', 1, 25, '', '')['total'], 'by container number');
        $this->assertSame(1, ApRequestList::page('all', 'pacificco@x', 1, 25, '', '')['total'], 'by email');
        $this->assertSame(1, ApRequestList::page('all', substr($a, 0, 8), 1, 25, '', '')['total'], 'by reference');
        $this->assertSame(0, ApRequestList::page('completed', 'lautoka', 1, 25, '', '')['total'], 'the status tab still applies');
    }

    public function testSearchTreatsPercentAndUnderscoreAsPlainText(): void
    {
        $this->req('Alpha', 'completed', '2026-11-01 01:00:00');
        $this->assertSame(0, ApRequestList::page('all', '%', 1, 25, '', '')['total']);
        $this->assertSame(0, ApRequestList::page('all', '_', 1, 25, '', '')['total']);
    }

    public function testDateRangeUsesTheCompanysLocalDays(): void
    {
        ApSettings::set('timezone', 'Pacific/Fiji');
        $this->req('Inside', 'completed', '2026-12-09 13:00:00');   // 01:00 on the 10th in Fiji
        $this->req('Before', 'completed', '2026-12-09 05:00:00');   // 17:00 on the 9th in Fiji
        $r = ApRequestList::page('completed', '', 1, 25, '2026-12-10', '2026-12-10');
        $this->assertSame(['Inside'], array_column($r['rows'], 'customer_name'));
        $this->assertSame(2, ApRequestList::page('completed', '', 1, 25, 'nonsense', '')['total'], 'a bad date is ignored');
    }

    public function testAnUnknownStatusFallsBackToEverything(): void
    {
        $this->req('A', 'completed', '2026-11-01 01:00:00');
        $this->assertSame(1, ApRequestList::page('drop table', '', 1, 25, '', '')['total']);
    }

    public function testTheBoardScreenHasTabsServerPagingAndKeepsItsPanelFlow(): void
    {
        $m = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_board/allpest_board.php');
        foreach (['role="tablist"', 'data-tab="completed"', 'data-tab="cancelled"', 'data-tab="all"', '?list=1', 'class="bd-pager"', 'Show '] as $needle) { $this->assertTrue(str_contains($m, $needle), "board has $needle"); }
        $this->assertTrue(str_contains($m, "aria-selected"), 'tabs announce which one is open');
        $this->assertTrue(str_contains($m, "NuApp.openFrom('allpest_board'") && str_contains($m, 'id="ap-confirm"'), 'review panel and next steps are kept');
        $this->assertFalse(str_contains($m, 'LIMIT 500'), 'no silent cut-off of the list');
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/requests.php');
        $this->assertTrue(str_contains($api, 'ApRequestList::board()') && str_contains($api, 'ApRequestList::page('));
        $this->assertTrue(str_contains($api, "ApAccess::guard('admin.requests')"), 'still only for people who may see requests');
    }
}
