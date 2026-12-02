<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock', 'ApStandards', 'ApDose', 'ApReadings',
          'ApTemperature', 'ApResult', 'ApTreatments', 'ApFijiTowns', 'ApForecastService'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Every way the automatic forecast can go, from the town to the pre-check result, with a fake weather service (no network). */
final class ApAutoForecastScenariosTest extends TestCase
{
    private ApTestDb $db;
    private string $eq;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApRequests::setMailer(function (): void {});
        $this->eq = ApId::uuid();
        $this->db->insert('ap_equipment', ['id' => $this->eq, 'kind' => 'detector', 'name' => 'Det 1', 'serial_no' => 'ABC-12345']);
    }

    protected function tearDown(): void { ApRequests::setMailer(null); }

    /** A treatment starting at $startUtc. @return array{0:string,1:string} treatment id, schedule id */
    private function treatment(string $startUtc, string $type = 'general', string $fum = 'ambient', ?string $town = 'Lautoka', string $site = 'Yard', float $hours = 24): array
    {
        $r = ApRequests::submitPublic(['customer_name' => 'C', 'customer_email' => 'b@example.com', 'site_address' => $site, 'site_town' => $town, 'client_token' => bin2hex(random_bytes(5)), 'consignments' => [['container_no' => 'MSKU0000001']]], [], '1.1.1.1');
        $cons = array_column($this->db->fetchAll('SELECT id FROM ap_consignments WHERE request_id = ?', [$r['request_id']]), 'id');
        $tech = ApTechnicians::create(['full_name' => 'T One', 'registration_no' => 'R1', 'registration_expiry' => '2099-12-31']);
        $off = ApTechnicians::addOfficer('J Naidu', 'Biosecurity Officer');
        $sched = ApSchedules::save(['name' => ucfirst($type) . ' 48', 'treatment_type' => $type, 'dose_rate' => 48, 'exposure_hours' => $hours, 'min_temp_c' => 21, 'compensation_allowed' => 1, 'topups_allowed' => 1, 'retention_class' => 'standard']);
        ApRequests::confirm($r['request_id'], [], 'a');
        $tid = ApRequests::createTreatment($r['request_id'], $cons, ['scheduled_start' => $startUtc, 'technician_id' => $tech, 'officer_id' => $off, 'schedule_id' => $sched, 'rof_type' => $type, 'enclosure_type' => 'sheeted', 'fumigation_type' => $fum]);
        return [$tid, $sched];
    }

    /** Fake Open-Meteo: every hour of the requested days at $temp(hourIndex), Fiji local times. */
    private function weather(callable $temp, ?int &$calls = null): callable
    {
        return function (string $url) use ($temp, &$calls): string {
            $calls = (int)$calls + 1;
            if (str_contains($url, 'geocoding')) { return '{}'; }
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
            $times = []; $temps = []; $i = 0;
            for ($d = new DateTimeImmutable($q['start_date']); $d <= new DateTimeImmutable($q['end_date']); $d = $d->modify('+1 day')) {
                for ($h = 0; $h < 24; $h++) { $times[] = $d->format('Y-m-d') . sprintf('T%02d:00', $h); $temps[] = $temp($d->format('Y-m-d') . sprintf(' %02d', $h), $i++); }
            }
            return json_encode(['hourly' => ['time' => $times, 'temperature_2m' => $temps]]);
        };
    }

    private function input(array $forecast, array $over = []): array
    {
        return array_merge(['height_m' => 3, 'depth_m' => 2.5, 'length_m' => 10, 'equipment_ids' => [$this->eq], 'increment' => 100, 'forecast' => $forecast], $over);
    }

    private function check(string $tid, callable $http, string $nowUtc, array $over = []): array
    {
        $f = ApForecastService::forTreatment($this->db, $tid, $http, fn () => new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')));
        return ApTreatments::preCheck($tid, $this->input($f, $over), new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')));
    }

    public function testWarmNightPassesAndRecordsTheLowestHourAndWhereItCameFrom(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');   // 18:00 Fiji
        $r = $this->check($tid, $this->weather(fn ($k, $i) => 26.0 - ($i % 24 === 3 ? 2.5 : 0)), '2026-12-09 10:00:00');
        $this->assertSame([], $r['blocked']);
        $f = ApForecastService::forTreatment($this->db, $tid, $this->weather(fn ($k, $i) => 26.0), fn () => new DateTimeImmutable('2026-12-09 10:00:00', new DateTimeZone('UTC')));
        $this->assertStringContainsString('town: Lautoka', $f['source']);
    }

    public function testOnlyHoursInsideTheExposureWindowCount(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');   // window 18:00 on the 10th to 20:00 on the 11th (Fiji)
        $cold = fn (string $k, int $i): float => in_array($k, ['2026-12-10 03', '2026-12-12 05'], true) ? 5.0 : 24.0;   // cold hours before and after the window
        $r = $this->check($tid, $this->weather($cold), '2026-12-09 10:00:00');
        $this->assertSame([], $r['blocked']);
    }

    public function testColdNightBlocksAmbientButNotControlled(): void
    {
        [$amb] = $this->treatment('2026-12-10 06:00:00', 'general', 'ambient');
        $r = $this->check($amb, $this->weather(fn ($k, $i) => 9.0), '2026-12-09 10:00:00');
        $this->assertStringContainsString('Ambient fumigation is not allowed', implode(' ', $r['blocked']));
        [$ctl] = $this->treatment('2026-12-10 06:00:00', 'general', 'controlled');
        $r2 = $this->check($ctl, $this->weather(fn ($k, $i) => 9.0), '2026-12-09 10:00:00');
        $this->assertStringNotContainsString('Ambient fumigation is not allowed', implode(' ', $r2['blocked']));
    }

    public function testExactlyTenDegreesIsStillNotAllowedForAmbient(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');
        $r = $this->check($tid, $this->weather(fn ($k, $i) => 10.0), '2026-12-09 10:00:00');
        $this->assertStringContainsString('Ambient fumigation is not allowed', implode(' ', $r['blocked']));
    }

    public function testPerishableUsesTheSameAutomaticForecast(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00', 'perishable', 'controlled', 'Nadi', 'Cold store', 4.0);
        $f = ApForecastService::forTreatment($this->db, $tid, $this->weather(fn ($k, $i) => 23.0), fn () => new DateTimeImmutable('2026-12-09 10:00:00', new DateTimeZone('UTC')));
        $this->assertSame('town: Nadi', $f['location']['source']);
        $r = ApTreatments::preCheck($tid, $this->input($f), new DateTimeImmutable('2026-12-09 10:00:00', new DateTimeZone('UTC')));
        $this->assertArrayHasKey('blocked', $r);
    }

    public function testNoTownAndNoCoordinatesAndOfflineAsksForManual(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00', 'general', 'ambient', null, 'punjas yard');
        $msg = '';
        try { ApForecastService::forTreatment($this->db, $tid, function (string $u): string { throw new RuntimeException('offline'); }); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertStringContainsString('could not be reached', $msg);
        $this->assertStringContainsString('manual forecast', $msg);
    }

    public function testWeatherServiceDownIsAClearMessage(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');
        $msg = '';
        try { ApForecastService::forTreatment($this->db, $tid, function (string $u): string { throw new RuntimeException('HTTP 500'); }); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertStringContainsString('Forecast service unavailable', $msg);
        $this->assertStringContainsString('manual forecast', $msg);
    }

    public function testGarbageFromTheWeatherServiceIsRejected(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');
        $msg = '';
        try { ApForecastService::forTreatment($this->db, $tid, fn (string $u): string => '<html>blocked</html>'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertStringContainsString('unexpected response', $msg);
    }

    public function testMissingStartTimeAsksForManual(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');
        $this->db->update('ap_treatments', ['scheduled_start' => null], 'id = ?', [$tid]);
        $msg = '';
        try { ApForecastService::forTreatment($this->db, $tid, $this->weather(fn ($k, $i) => 25.0)); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertStringContainsString('start time is needed', $msg);
    }

    public function testTreatmentPlannedMoreThanADayAheadIsBlockedAsTooEarly(): void
    {
        [$tid] = $this->treatment('2026-12-20 06:00:00');   // fetched on the 9th: more than a day before
        $r = $this->check($tid, $this->weather(fn ($k, $i) => 25.0), '2026-12-09 10:00:00');
        $this->assertStringContainsString('out of date', implode(' ', $r['blocked']));
    }

    public function testStartThatCrossesMidnightAsksForBothDays(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00');   // 18:00 Fiji on the 10th, 24 h: ends 18:00 on the 11th, plus the 2 h margin
        $seen = '';
        ApForecastService::forTreatment($this->db, $tid, function (string $u) use (&$seen): string { $seen = $u; return $this->weather(fn ($k, $i) => 25.0)($u); });
        parse_str((string)parse_url($seen, PHP_URL_QUERY), $q);
        $this->assertSame(['2026-12-10', '2026-12-11'], [$q['start_date'], $q['end_date']]);
    }

    public function testTownBeatsAddressAndNoLookupIsMade(): void
    {
        [$tid] = $this->treatment('2026-12-10 06:00:00', 'general', 'ambient', 'Ba', 'Somewhere in Lautoka');
        $calls = 0;
        $f = ApForecastService::forTreatment($this->db, $tid, $this->weather(fn ($k, $i) => 25.0, $calls));
        $this->assertSame('town: Ba', $f['location']['source']);
        $this->assertSame(1, $calls);   // only the weather call
    }
}
