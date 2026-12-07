<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** All Pest keeps its own copy of the ERPX customers and products so it can invoice when ERPX is down, and never mixes two ERPX companies. */
final class ApErpxCatalogTest extends TestCase
{
    private ApTestDb $db;
    private bool $down = false;
    /** @var array<string,array<int,array<string,mixed>>> per api key: ['products' => rows, 'parties' => rows] */
    private array $erpx = [];

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->down = false;
        $this->erpx = [
            'key-a' => ['products' => [['product_code' => 'FUM-GEN', 'name' => 'Fumigation general', 'unit' => 'container', 'selling_price' => '120.00'], ['product_code' => 'FUM-PER', 'name' => 'Fumigation perishable', 'unit' => 'container', 'selling_price' => '180.00']],
                'parties' => [['id' => 7, 'party_code' => 'CUST-1', 'name' => 'Coral Bay Exports', 'email' => 'accounts@coral.fj', 'tin' => '11-1', 'phone' => '999', 'address' => 'Lautoka'], ['id' => 8, 'party_code' => 'CUST-2', 'name' => 'Pacific Fresh', 'email' => 'hello@pacific.fj', 'tin' => null, 'phone' => null, 'address' => null]]],
            'key-b' => ['products' => [['product_code' => 'FUM-GEN', 'name' => 'Other company product', 'unit' => 'each', 'selling_price' => '999.00']],
                'parties' => [['id' => 1, 'party_code' => 'CUST-9', 'name' => 'Someone Else Ltd', 'email' => 'x@else.fj', 'tin' => null, 'phone' => null, 'address' => null]]],
        ];
        ApSettings::set('erpx.base_url', 'https://erp.test');
        ApSettings::set('erpx.api_key', 'key-a');
    }

    private function client(string $key = 'key-a'): ApErpxClient
    {
        return new ApErpxClient('https://erp.test', $key, function (string $m, string $u, array $h) use ($key): array {
            if ($this->down) { throw new RuntimeException('connection refused'); }
            $data = str_contains($u, 'parties.php') ? $this->erpx[$key]['parties'] : $this->erpx[$key]['products'];
            return ['status' => 200, 'body' => json_encode(['status' => 'success', 'data' => $data])];
        });
    }

    public function testSyncCopiesCustomersAndProducts(): void
    {
        $r = ApErpxCatalog::sync($this->client());
        $this->assertSame(['products' => 2, 'customers' => 2, 'error' => null], $r);
        $c = ApErpxCatalog::customers('coral');
        $this->assertCount(1, $c);
        $this->assertSame('Coral Bay Exports', $c[0]['name']);
        $this->assertSame(7, $c[0]['erpx_id']);
        $this->assertSame('accounts@coral.fj', $c[0]['email']);
        $this->assertSame('180.00', ApErpxCatalog::price('FUM-PER'));
        $this->assertSame('120.00', ApErpxCatalog::price('fum-gen'));
        $this->assertNotNull(ApSettings::get('erpx.last_sync', null));
    }

    public function testSyncTwiceDoesNotDuplicateAndPicksUpPriceChanges(): void
    {
        ApErpxCatalog::sync($this->client());
        $this->erpx['key-a']['products'][1]['selling_price'] = '195.00';
        ApErpxCatalog::sync($this->client());
        $this->assertCount(2, ApErpxCatalog::products());
        $this->assertCount(2, ApErpxCatalog::customers());
        $this->assertSame('195.00', ApErpxCatalog::price('FUM-PER'));
    }

    public function testAnUnreachableErpxKeepsTheCopyAndSaysSo(): void
    {
        ApErpxCatalog::sync($this->client());
        $this->down = true;
        $r = ApErpxCatalog::sync($this->client());
        $this->assertSame(0, $r['products'] + $r['customers']);
        $this->assertStringContainsString('connection refused', (string)$r['error']);
        $this->assertCount(2, ApErpxCatalog::customers(), 'the saved customers are still there');
        $this->assertSame('180.00', ApErpxCatalog::price('FUM-PER'));
        $this->assertStringContainsString('connection refused', (string)ApSettings::get('erpx.last_sync_error', ''));
    }

    public function testRowsRemovedInErpxDisappearAfterASuccessfulSync(): void
    {
        ApErpxCatalog::sync($this->client());
        array_pop($this->erpx['key-a']['parties']);
        ApErpxCatalog::sync($this->client());
        $this->assertCount(1, ApErpxCatalog::customers());
    }

    public function testAnotherErpxCompanyNeverSeesThisOnesData(): void
    {
        ApErpxCatalog::sync($this->client('key-a'));
        ApSettings::set('erpx.api_key', 'key-b');
        $this->assertSame([], ApErpxCatalog::customers(), 'a different ERPX company starts empty');
        $this->assertNull(ApErpxCatalog::price('FUM-GEN'));
        ApErpxCatalog::sync($this->client('key-b'));
        $this->assertSame('999.00', ApErpxCatalog::price('FUM-GEN'));
        $this->assertSame('Someone Else Ltd', ApErpxCatalog::customers()[0]['name']);
        ApSettings::set('erpx.api_key', 'key-a');
        $this->assertSame('120.00', ApErpxCatalog::price('FUM-GEN'), 'switching back finds the first company\'s copy again');
        $this->assertCount(2, ApErpxCatalog::customers());
    }

    public function testNotConfiguredIsAMessageNotACrash(): void
    {
        ApSettings::set('erpx.api_key', '');
        $r = ApErpxCatalog::sync();
        $this->assertStringContainsString('not set', (string)$r['error']);
    }

    public function testSearchMatchesNameEmailTinAndIsSafe(): void
    {
        ApErpxCatalog::sync($this->client());
        $this->assertCount(1, ApErpxCatalog::customers('hello@pacific'));
        $this->assertCount(1, ApErpxCatalog::customers('11-1'));
        $this->assertSame([], ApErpxCatalog::customers("x' OR '1'='1"));
        $this->assertCount(1, ApErpxCatalog::products('perish'));
    }

    public function testAPriceSeenLiveIsRememberedForOfflineUse(): void
    {
        ApErpxCatalog::remember('FUM-GEN', 'Fumigation general', '125.50');
        $this->assertSame('125.50', ApErpxCatalog::price('FUM-GEN'));
        ApErpxCatalog::remember('FUM-GEN', 'Fumigation general', '130.00');
        $this->assertCount(1, ApErpxCatalog::products());
        $this->assertSame('130.00', ApErpxCatalog::price('FUM-GEN'));
    }
}
