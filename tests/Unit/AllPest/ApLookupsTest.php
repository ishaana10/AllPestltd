<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApCountryList', 'ApLookups'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

final class ApLookupsTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    public function testSeedsExistAndRunningEnsureAgainDoesNotDuplicate(): void
    {
        ApSchema::ensure($this->db);
        $n = (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_countries')['n'];
        $this->assertTrue($n >= 240 && $n === count(ApCountryList::ALL), "countries seeded once ($n)");
        $this->assertSame(2, (int)$this->db->fetchOne("SELECT COUNT(*) AS n FROM ap_lookups WHERE kind = 'movement'")['n']);
        $this->assertSame(2, (int)$this->db->fetchOne("SELECT COUNT(*) AS n FROM ap_lookups WHERE kind = 'purpose'")['n']);
    }

    public function testCountryChecksAndFijiComesFirst(): void
    {
        $this->assertTrue(ApLookups::isCountry('Fiji'));
        $this->assertTrue(ApLookups::isCountry('India'));
        $this->assertTrue(!ApLookups::isCountry('Narnia'));
        $this->assertTrue(!ApLookups::isCountry(''));
        $this->assertSame('Fiji', ApLookups::countries()[0]['name']);
    }

    public function testInactiveCountryIsHiddenAndRejected(): void
    {
        ApLookups::save('country', 'IN', 'India', false, 'u1');
        $this->assertTrue(!ApLookups::isCountry('India'));
        $names = array_column(ApLookups::countries(), 'name');
        $this->assertTrue(!in_array('India', $names, true));
        $this->assertTrue(in_array('India', array_column(ApLookups::countries(false), 'name'), true), 'admin list still shows it');
    }

    public function testMovementAndPurposeOptions(): void
    {
        $this->assertSame(['import', 'export'], array_column(ApLookups::options('movement'), 'code'));
        $this->assertSame(['commercial', 'personal'], array_column(ApLookups::options('purpose'), 'code'));
        $this->assertTrue(ApLookups::isOption('movement', 'import') && !ApLookups::isOption('movement', 'transit'));
    }

    public function testAdminCanAddAndDisableAnOption(): void
    {
        ApLookups::save('purpose', 'diplomatic', 'Diplomatic', true, 'u1');
        $this->assertTrue(ApLookups::isOption('purpose', 'diplomatic'));
        ApLookups::save('purpose', 'diplomatic', 'Diplomatic', false, 'u1');
        $this->assertTrue(!ApLookups::isOption('purpose', 'diplomatic'));
    }

    public function testBadInputIsRejected(): void
    {
        foreach ([['colour', 'x', 'X'], ['purpose', '', 'X'], ['purpose', 'x', ''], ['country', 'FJI', 'Fiji'], ['purpose', 'Bad Code!', 'X']] as [$k, $c, $l]) {
            $threw = false;
            try { ApLookups::save($k, $c, $l, true, 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, "rejected: $k/$c/$l");
        }
    }
}
