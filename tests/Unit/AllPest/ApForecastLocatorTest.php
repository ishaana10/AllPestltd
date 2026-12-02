<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApForecastLocator'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The automatic forecast finds the site by saved coordinates, then the address, then a default, and says which it used. */
final class ApForecastLocatorTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
    }

    /** Runs $fn, expects an InvalidArgumentException containing $needle and returns the needle (the test shim has no expectExceptionMessage). */
    private function msg(callable $fn, string $needle): string
    {
        try { $fn(); } catch (InvalidArgumentException $e) { return str_contains($e->getMessage(), $needle) ? $needle : $e->getMessage(); }
        return 'no exception';
    }

    private function treatment(?float $tLat, ?float $tLng, ?float $rLat, ?float $rLng, string $site): string
    {
        $rid = ApId::uuid(); $tid = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'R-' . substr($rid, 0, 6), 'customer_name' => 'C', 'customer_email' => 'a@b.c', 'site_address' => $site, 'site_lat' => $rLat, 'site_lng' => $rLng]);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'site_lat' => $tLat, 'site_lng' => $tLng]);
        return $tid;
    }

    public function testSavedTreatmentCoordinatesWinAndNoLookupIsMade(): void
    {
        $tid = $this->treatment(-17.6, 177.4, -18.0, 178.0, 'Queens Wharf, Lautoka');
        $calls = 0;
        $r = ApForecastLocator::resolve($this->db, $tid, function (string $u) use (&$calls): string { $calls++; return '{}'; });
        $this->assertSame([-17.6, 177.4, 'saved site coordinates'], [$r['lat'], $r['lng'], $r['source']]);
        $this->assertSame(0, $calls);
    }

    public function testRequestCoordinatesAreUsedWhenTheTreatmentHasNone(): void
    {
        $tid = $this->treatment(null, null, -18.0, 178.0, 'x');
        $r = ApForecastLocator::resolve($this->db, $tid, fn (string $u): string => '{}');
        $this->assertSame([-18.0, 178.0, 'request coordinates'], [$r['lat'], $r['lng'], $r['source']]);
    }

    public function testAddressIsLookedUpFromTheLastPartFirstAndSaved(): void
    {
        $tid = $this->treatment(null, null, null, null, 'Queens Wharf, Wainibuka');
        $seen = [];
        $http = function (string $u) use (&$seen): string {
            $seen[] = $u;
            return str_contains($u, 'name=Wainibuka') ? json_encode(['results' => [['name' => 'Lautoka', 'latitude' => -17.6167, 'longitude' => 177.45]]]) : '{}';
        };
        $r = ApForecastLocator::resolve($this->db, $tid, $http);
        $this->assertSame([-17.6167, 177.45], [$r['lat'], $r['lng']]);
        $this->assertSame('address lookup: Wainibuka', $r['source']);
        $this->assertStringContainsString('country_code=FJ', $seen[0]);
        $row = $this->db->fetchOne('SELECT site_lat a, site_lng b FROM ap_treatments WHERE id = ?', [$tid]);
        $this->assertEquals(-17.6167, (float)$row['a']);
    }

    public function testFallsBackToTheConfiguredDefaultAndSaysSo(): void
    {
        ApSettings::set('default_site_lat', '-18.14');
        ApSettings::set('default_site_lng', '178.44');
        $tid = $this->treatment(null, null, null, null, 'Somewhere unknown');
        $r = ApForecastLocator::resolve($this->db, $tid, fn (string $u): string => '{}');
        $this->assertSame([-18.14, 178.44, 'default location (address not found)'], [$r['lat'], $r['lng'], $r['source']]);
    }

    public function testNoCoordinatesAnywhereIsAClearError(): void
    {
        $tid = $this->treatment(null, null, null, null, 'Somewhere unknown');
        $this->assertSame('could not be reached (offline)', $this->msg(fn () => ApForecastLocator::resolve($this->db, $tid, function (string $u): string { throw new RuntimeException('offline'); }), 'could not be reached (offline)'));
    }

    public function testSaysWhichNamesWereNotFoundWhenTheServiceAnswersEmpty(): void
    {
        $tid = $this->treatment(null, null, null, null, 'punjas yard');
        $this->assertSame('No place was found for "punjas yard"', $this->msg(fn () => ApForecastLocator::resolve($this->db, $tid, fn (string $u): string => json_encode(['generationtime_ms' => 0.1])), 'No place was found for "punjas yard"'));
    }
}
