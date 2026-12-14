<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApStock'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Stock screen support: per-lot summary with a status, a movement history with running balance, receipts with a note, and checks on lots. */
final class ApStockLedgerTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testSummaryGivesPerLotTotalsAndStatus(): void
    {
        $a = ApStock::createLot('MB-A', 'Cylinders A', 1.0);
        $b = ApStock::createLot('MB-B', 'Cylinders B', 1.0);
        $c = ApStock::createLot('MB-C', 'Cylinders C', 1.0);
        ApStock::receive($a, 50000, 'u1');
        ApStock::receive($b, 5000, 'u1');
        ApStock::consume($c, 'treat-1', 100, 'u1');   // nothing received: overdrawn and flagged
        ApStock::consume($a, 'treat-2', 2000, 'u1');
        ApStock::adjust($a, -250, 'leak', 'u1');
        $s = ApStock::summary(7000);
        $by = array_column($s['lots'], null, 'lot_ref');
        $this->assertEquals(50000, $by['MB-A']['received_g']);
        $this->assertEquals(2000, $by['MB-A']['consumed_g']);
        $this->assertEquals(-250, $by['MB-A']['adjusted_g']);
        $this->assertEquals(47750, $by['MB-A']['balance_g']);
        $this->assertSame('ok', $by['MB-A']['status']);
        $this->assertSame('low', $by['MB-B']['status']);
        $this->assertSame('negative', $by['MB-C']['status']);
        $this->assertSame(1, $by['MB-C']['discrepancies']);
        $this->assertNotSame('', (string)$by['MB-A']['last_movement_at']);
        $this->assertSame(3, $s['totals']['lots']);
        $this->assertEquals(47750 + 5000 - 100, $s['totals']['balance_g']);
        $this->assertSame(2, $s['totals']['attention'], 'low and negative lots need attention');
    }

    public function testSummaryMarksAnEmptyLot(): void
    {
        $a = ApStock::createLot('MB-E', '', 1.0);
        ApStock::receive($a, 500, 'u1');
        ApStock::consume($a, 'treat-1', 500, 'u1');
        $this->assertSame('empty', ApStock::summary(7000)['lots'][0]['status']);
    }

    public function testSummaryCountsGasUsedSinceTheGivenDay(): void
    {
        $a = ApStock::createLot('MB-A', '', 1.0);
        ApStock::receive($a, 9000, 'u1');
        ApStock::consume($a, 'treat-1', 1000, 'u1');
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2020-01-05 00:00:00' WHERE kind = 'consume'");
        ApStock::consume($a, 'treat-2', 400, 'u1');
        $s = ApStock::summary(7000, new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC')));
        $this->assertEquals(400, $s['totals']['used_g']);
    }

    public function testHistoryListsMovementsNewestFirstWithRunningBalance(): void
    {
        $a = ApStock::createLot('MB-A', '', 1.0);
        ApStock::receive($a, 10000, 'u1', 'Delivery note 88');
        ApStock::consume($a, 'treat-1', 1500, 'u1');
        ApStock::adjust($a, -100, 'stocktake', 'u1');
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-01 01:00:00' WHERE kind = 'receive'");
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-02 01:00:00' WHERE kind = 'consume'");
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-03 01:00:00' WHERE kind = 'adjust'");
        $h = ApStock::history($a, 50);
        $this->assertSame(['adjust', 'consume', 'receive'], array_column($h, 'kind'));
        $this->assertEquals([8400, 8500, 10000], array_map('floatval', array_column($h, 'balance_after')));
        $this->assertSame('Delivery note 88', $h[2]['reason']);
        $this->assertCount(2, ApStock::history($a, 2));
    }

    public function testHistoryNamesTheRecordGasWasUsedOn(): void
    {
        $a = ApStock::createLot('MB-A', '', 1.0);
        $req = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $req, 'reference' => 'AP-X-1', 'customer_name' => 'C', 'customer_email' => 'c@example.com', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $req, 'rof_no' => 'AP-X-1-1', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        ApStock::receive($a, 5000, 'u1');
        ApStock::consume($a, $tid, 300, 'u1');
        $h = ApStock::history($a, 10);
        $this->assertSame('AP-X-1-1', $h[0]['rof_no']);
    }

    public function testReceiveNeedsARealLotAndKeepsTheNote(): void
    {
        $threw = 0;
        foreach ([fn () => ApStock::receive('nope', 100, 'u1'), fn () => ApStock::adjust('nope', 5, 'x', 'u1')] as $f) {
            try { $f(); } catch (InvalidArgumentException $e) { $threw++; }
        }
        $this->assertSame(2, $threw, 'an unknown lot is refused');
        $a = ApStock::createLot('MB-A', '', 1.0);
        ApStock::receive($a, 100, 'u1', '  Supplier invoice 12  ');
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-01 01:00:00'");
        $this->assertSame('Supplier invoice 12', ApStock::history($a, 1)[0]['reason']);
        ApStock::receive($a, 100, 'u1');
        $this->assertNull(ApStock::history($a, 1)[0]['reason']);
    }

    public function testLotReferenceMustBeUnique(): void
    {
        ApStock::createLot('MB-A', '', 1.0);
        $threw = false;
        try { ApStock::createLot(' mb-a ', '', 1.0); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'the same reference twice, whatever the case or spaces, is refused');
    }

    public function testScreenAndApiUseTheNewPieces(): void
    {
        $m = $this->src('modules/allpest_stock/allpest_stock.php');
        foreach (['id="tiles"', 'id="lots"', 'id="n_go"', 'data-act="receive"', 'data-act="adjust"', 'data-act="history"', 'summary=1', 'history=1', 'low_threshold', 'What is a lot', 'ApModal.open', 'apLoadModal'] as $n) {
            $this->assertTrue(str_contains($m, $n), "stock screen has $n");
        }
        $a = $this->src('api/allpest/stock.php');
        foreach (["\$_GET['summary']", "\$_GET['history']", 'ApStock::summary', 'ApStock::history', "\$_POST['note']"] as $n) { $this->assertTrue(str_contains($a, $n), "stock api has $n"); }
    }
}
