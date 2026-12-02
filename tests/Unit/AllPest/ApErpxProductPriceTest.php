<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/core/allpest/ApErpxClient.php';

/** ERPX returns every product when the filter is not understood; the price must come from the row with the requested code. */
final class ApErpxProductPriceTest extends TestCase
{
    private function client(array $rows, ?string &$url = null): ApErpxClient
    {
        return new ApErpxClient('https://erp.test', 'k', function (string $m, string $u) use ($rows, &$url): array {
            $url = $u;
            return ['status' => 200, 'body' => json_encode(['status' => 'success', 'data' => $rows])];
        });
    }

    public function testPriceComesFromTheRowWithTheRequestedCodeEvenWhenAllProductsAreReturned(): void
    {
        $rows = [['product_code' => 'FUMIG-GENERAL', 'selling_price' => '120.00'], ['product_code' => 'FUMIG-PERISHABLE', 'selling_price' => '180.00']];
        $this->assertSame('180.00', $this->client($rows)->productPrice('FUMIG-PERISHABLE'));
        $this->assertSame('120.00', $this->client($rows)->productPrice('FUMIG-GENERAL'));
    }

    public function testCodeMatchIsNotCaseSensitive(): void
    {
        $this->assertSame('180.00', $this->client([['product_code' => 'fumig-perishable', 'selling_price' => '180.00']])->productPrice('FUMIG-PERISHABLE'));
    }

    public function testAMissingCodeIsAnErrorNotSomeOtherProductsPrice(): void
    {
        $got = null;
        try {
            $got = $this->client([['product_code' => 'FUMIG-GENERAL', 'selling_price' => '120.00'], ['product_code' => 'OTHER', 'selling_price' => '5.00']])->productPrice('FUMIG-PERISHABLE');
        } catch (RuntimeException $e) {
            $got = 'error';
        }
        $this->assertSame('error', $got);
    }

    public function testBothFilterNamesAreSentSoAnyErpxVersionFiltersByCode(): void
    {
        $url = null;
        $this->client([['product_code' => 'A', 'selling_price' => '1.00']], $url)->productPrice('A');
        $this->assertStringContainsString('?code=A', (string)$url);
        $this->assertStringContainsString('&product_code=A', (string)$url);
    }
}
