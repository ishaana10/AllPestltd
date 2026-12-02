<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApFijiTowns', 'ApForecastLocator'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Fiji towns and cities (Lautoka, Nadi, Ba...) give the automatic forecast its location without any outside lookup. */
final class ApFijiTownsTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    private function treatment(?string $town, string $site): string
    {
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . substr($rid, 0, 6), 'customer_name' => 'C', 'customer_email' => 'a@b.c', 'site_address' => $site, 'site_town' => $town]);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid]);
        return $tid;
    }

    public function testKnownTownsHaveCoordinatesInsideFiji(): void
    {
        foreach (['Lautoka', 'Nadi', 'Ba', 'Suva', 'Labasa', 'Sigatoka', 'Savusavu', 'Levuka'] as $n) {
            $p = ApFijiTowns::find($n);
            $this->assertNotNull($p, $n);
            $this->assertTrue($p['lat'] < -15 && $p['lat'] > -20 && $p['lng'] > 176, $n);
        }
        $this->assertNull(ApFijiTowns::find('Atlantis'));
    }

    public function testFindIsCaseInsensitive(): void
    {
        $this->assertSame(ApFijiTowns::find('Lautoka'), ApFijiTowns::find(' lautoka '));
    }

    public function testTownInsideAnAddressIsFoundAsAWholeWord(): void
    {
        $this->assertSame('Lautoka', ApFijiTowns::inText('Queens Wharf, Lautoka'));
        $this->assertSame('Ba', ApFijiTowns::inText('Ba Town, Viti Levu'));
        $this->assertNull(ApFijiTowns::inText('Baker Street yard'));
        $this->assertSame('Pacific Harbour', ApFijiTowns::inText('Yard at Pacific Harbour'));
    }

    public function testSelectedTownIsUsedWithoutAnyLookup(): void
    {
        $tid = $this->treatment('Nadi', 'punjas yard');
        $calls = 0;
        $r = ApForecastLocator::resolve($this->db, $tid, function (string $u) use (&$calls): string { $calls++; return '{}'; });
        $this->assertSame('town: Nadi', $r['source']);
        $this->assertSame(0, $calls);
        $this->assertEquals(ApFijiTowns::find('Nadi')['lat'], $r['lat']);
    }

    public function testTownWrittenInTheAddressIsUsedWhenNoneIsSelected(): void
    {
        $tid = $this->treatment(null, 'Queens Wharf, Lautoka');
        $r = ApForecastLocator::resolve($this->db, $tid, function (string $u): string { throw new RuntimeException('offline'); });
        $this->assertSame('town in address: Lautoka', $r['source']);
    }

    public function testRequestsStoreOnlyKnownTowns(): void
    {
        $this->assertSame('Ba', ApFijiTowns::clean(' ba '));
        $this->assertNull(ApFijiTowns::clean('Atlantis'));
        $this->assertNull(ApFijiTowns::clean(''));
    }
}
