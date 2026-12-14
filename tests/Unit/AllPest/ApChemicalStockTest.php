<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApStock'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Pest-control chemicals in the same stock book as methyl bromide: own product name, unit and alert level, kept apart from the gas figures. */
final class ApChemicalStockTest extends TestCase
{
    private ApTestDb $db;
    /** @var array<int,array{0:string,1:string,2:string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->sent = [];
        ApStock::setMailer(function (string $to, string $s, string $b): void { $this->sent[] = [$to, $s, $b]; });
        ApSettings::set('company_email', 'office@allpest.test');
    }

    private function chem(string $ref = 'CH-1', string $product = 'Cypermethrin 10% EC', string $unit = 'ml', ?float $level = 5000): string
    {
        return ApStock::createChemicalLot($ref, $product, $unit, $level, 'Bayer, 5 L drums');
    }

    public function testChemicalLotNeedsAProductAndAKnownUnit(): void
    {
        $id = $this->chem();
        $row = $this->db->fetchOne('SELECT * FROM ap_stock_lots WHERE id = ?', [$id]);
        $this->assertSame('chemical', $row['product_kind']);
        $this->assertSame('Cypermethrin 10% EC', $row['product']);
        $this->assertSame('ml', $row['unit']);
        $this->assertEquals(5000, (float)$row['low_level']);
        $bad = 0;
        foreach ([fn () => ApStock::createChemicalLot('X', '', 'ml', null, ''), fn () => ApStock::createChemicalLot('X', 'Product', 'gallons', null, ''), fn () => ApStock::createChemicalLot('X', 'Product', 'g', -1.0, '')] as $f) {
            try { $f(); } catch (InvalidArgumentException $e) { $bad++; }
        }
        $this->assertSame(3, $bad);
        $mb = ApStock::createLot('MB-1', '', 1.0);
        $this->assertSame('methyl_bromide', $this->db->fetchOne('SELECT product_kind FROM ap_stock_lots WHERE id = ?', [$mb])['product_kind'], 'existing lots stay methyl bromide');
        $this->assertSame('g', $this->db->fetchOne('SELECT unit FROM ap_stock_lots WHERE id = ?', [$mb])['unit']);
    }

    public function testChemicalReferencesShareTheUniquenessRuleWithGasLots(): void
    {
        ApStock::createLot('LOT-9', '', 1.0);
        $threw = false;
        try { $this->chem('lot-9'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testSummaryKeepsGasAndChemicalsApart(): void
    {
        $mb = ApStock::createLot('MB-1', '', 1.0); ApStock::receive($mb, 20000, 'u');
        $c = $this->chem(); ApStock::receive($c, 12000, 'u');
        $gas = ApStock::summary(7000, null, 'methyl_bromide');
        $chem = ApStock::summary(7000, null, 'chemical');
        $this->assertSame(['MB-1'], array_column($gas['lots'], 'lot_ref'));
        $this->assertSame(['CH-1'], array_column($chem['lots'], 'lot_ref'));
        $this->assertEquals(20000, $gas['totals']['balance_g']);
        $this->assertEquals(12000, $chem['totals']['balance_g']);
        $this->assertSame('ml', $chem['lots'][0]['unit']);
        $this->assertSame('Cypermethrin 10% EC', $chem['lots'][0]['product']);
        $this->assertCount(2, ApStock::summary(7000)['lots'], 'no kind means everything');
    }

    public function testAChemicalUsesItsOwnLevelAndNoLevelMeansNoLowWarning(): void
    {
        $a = $this->chem('CH-A', 'A', 'ml', 5000); ApStock::receive($a, 4000, 'u');
        $b = $this->chem('CH-B', 'B', 'g', null); ApStock::receive($b, 10, 'u');
        $by = array_column(ApStock::summary(7000, null, 'chemical')['lots'], null, 'lot_ref');
        $this->assertSame('low', $by['CH-A']['status'], '4000 is under its own 5000');
        $this->assertSame('ok', $by['CH-B']['status'], 'no level set: only empty or overdrawn warn');
        $this->assertEquals(5000, $by['CH-A']['low_level']);
    }

    public function testGasFiguresIgnoreChemicals(): void
    {
        $mb = ApStock::createLot('MB-1', '', 1.0); ApStock::receive($mb, 20000, 'u'); ApStock::consume($mb, 't1', 500, 'u');
        $c = $this->chem(); ApStock::receive($c, 100, 'u'); ApStock::consumeForJob($c, 'job-1', 40, 'u');
        $low = ApStock::lowStock(1000000);
        $this->assertSame(['MB-1'], array_column($low, 'lot_ref'), 'the gas low-stock list is gas only');
        $r = ApStock::usageReport(new DateTimeImmutable('2000-01-01', new DateTimeZone('UTC')), new DateTimeImmutable('2100-01-01', new DateTimeZone('UTC')));
        $this->assertEquals(500, $r['total_g'], 'gas usage report counts gas only');
    }

    public function testConsumeForJobTakesChemicalOffStockAndShowsTheJobInHistory(): void
    {
        $c = $this->chem(); ApStock::receive($c, 3000, 'u');
        $req = ApId::uuid(); $job = ApId::uuid(); $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('ap_requests', ['id' => $req, 'reference' => 'AP-J-1', 'customer_name' => 'C', 'customer_email' => 'c@example.com', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_jobs', ['id' => $job, 'request_id' => $req, 'job_no' => 'JOB-0001', 'service' => 'spraying', 'job_date' => '2026-12-14', 'created_at' => $now, 'updated_at' => $now]);
        ApStock::consumeForJob($c, $job, 750, 'u');
        $this->assertEquals(2250, ApStock::balance($c));
        $h = ApStock::history($c, 5);
        $this->assertSame('consume', $h[0]['kind']);
        $this->assertSame('JOB-0001', $h[0]['job_no']);
        $this->assertSame(0, $h[0]['discrepancy']);
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-02 01:00:00' WHERE kind = 'consume'");
        $this->db->exec("UPDATE ap_stock_movements SET created_at = '2026-12-01 01:00:00' WHERE kind = 'receive'");
        ApStock::consumeForJob($c, $job, 5000, 'u');
        $this->assertSame(1, ApStock::history($c, 1)[0]['discrepancy'], 'using more than is on the books is recorded and flagged, not refused');
    }

    public function testConsumeForJobRefusesGasLotsUnknownLotsAndBadQuantities(): void
    {
        $mb = ApStock::createLot('MB-1', '', 1.0); ApStock::receive($mb, 1000, 'u');
        $c = $this->chem();
        $bad = 0;
        foreach ([fn () => ApStock::consumeForJob($mb, 'j', 10, 'u'), fn () => ApStock::consumeForJob('nope', 'j', 10, 'u'), fn () => ApStock::consumeForJob($c, 'j', 0, 'u'), fn () => ApStock::consumeForJob($c, 'j', -4, 'u')] as $f) {
            try { $f(); } catch (InvalidArgumentException $e) { $bad++; }
        }
        $this->assertSame(4, $bad);
    }

    public function testChemicalAlertEmailUsesItsUnitAndLevel(): void
    {
        $c = $this->chem('CH-1', 'Cypermethrin 10% EC', 'ml', 5000);
        ApStock::receive($c, 6000, 'u');
        ApStock::consumeForJob($c, 'job-1', 1500, 'u');
        $this->assertCount(1, $this->sent);
        $this->assertTrue(str_contains($this->sent[0][2], 'Cypermethrin 10% EC'));
        $this->assertTrue(str_contains($this->sent[0][2], '4,500 ml'));
        $this->assertTrue(str_contains($this->sent[0][2], '5,000 ml'), 'its own alert level is shown');
        $this->assertFalse(str_contains($this->sent[0][2], '7,000 g'), 'not the gas level');
    }

    public function testExistingDashboardTilesAreMovedToGasOnly(): void
    {
        require_once dirname(__DIR__, 3) . '/core/allpest/ApDashboard.php';
        $w = [];
        foreach (ApDashboard::widgets() as $x) { $w[$x['key']] = $x['config']['sql']; }
        $this->assertTrue(str_contains($w['allpest.stock_kg'], 'methyl_bromide'), 'gas in stock counts gas only');
        $this->assertTrue(str_contains($w['allpest.chart_stock'], 'methyl_bromide'));
        $this->assertArrayHasKey('allpest.stock_kg', ApDashboard::LEGACY_SQL, 'an untouched old tile is upgraded');
        $this->assertArrayHasKey('allpest.chart_stock', ApDashboard::LEGACY_SQL);
    }

    public function testAlertLevelCanBeChangedOrCleared(): void
    {
        $c = $this->chem('CH-1', 'P', 'ml', 5000);
        ApStock::setLowLevel($c, 800.0);
        $this->assertEquals(800, (float)$this->db->fetchOne('SELECT low_level FROM ap_stock_lots WHERE id = ?', [$c])['low_level']);
        ApStock::setLowLevel($c, null);
        $this->assertNull($this->db->fetchOne('SELECT low_level FROM ap_stock_lots WHERE id = ?', [$c])['low_level']);
        $bad = 0;
        foreach ([fn () => ApStock::setLowLevel($c, -1.0), fn () => ApStock::setLowLevel('nope', 5.0)] as $f) { try { $f(); } catch (InvalidArgumentException $e) { $bad++; } }
        $this->assertSame(2, $bad);
    }

    public function testApiAndScreenKnowAboutChemicals(): void
    {
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/stock.php');
        foreach (["\$_GET['kind']", 'createChemicalLot', 'setLowLevel', "case 'set_level'", "\$_POST['product']", "\$_POST['unit']"] as $n) { $this->assertTrue(str_contains($api, $n), "stock api has $n"); }
        $t = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/treatments.php');
        $this->assertTrue(str_contains($t, "product_kind = 'methyl_bromide'"), 'the fumigation lot picker offers gas lots only');
        $m = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_stock/allpest_stock.php');
        foreach (['role="tablist"', 'data-kind="chemical"', 'data-kind="methyl_bromide"', 'data-act="level"', 'kind=', 'Chemical or product name', 'job_no'] as $n) { $this->assertTrue(str_contains($m, $n), "stock screen has $n"); }
    }
}
