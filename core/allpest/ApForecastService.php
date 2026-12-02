<?php
declare(strict_types=1);

require_once __DIR__ . '/ApForecastClient.php';
require_once __DIR__ . '/ApForecastLocator.php';

/** The automatic forecast for one treatment: where (town, coordinates or address), when (planned start plus exposure) and the hourly temperatures. */
final class ApForecastService
{
    /**
     * @param callable(string):string $http returns the response body or throws
     * @return array{source:string,retrieved_at:string,hourly:array<int,array{time:string,temp:float}>,location:array{lat:float,lng:float,source:string}}
     */
    public static function forTreatment(object $db, string $treatmentId, callable $http, ?callable $clock = null): array
    {
        $utc = new DateTimeZone('UTC');
        $t = $db->fetchOne('SELECT t.scheduled_start, s.exposure_hours FROM ap_treatments t JOIN ap_schedules s ON s.id = t.schedule_id WHERE t.id = ?', [$treatmentId]);
        if (!$t || !$t['scheduled_start']) { throw new InvalidArgumentException('The start time is needed for the automatic forecast. Enter a manual forecast with a note instead.'); }
        $from = new DateTimeImmutable((string)$t['scheduled_start'], $utc);
        $to = $from->modify('+' . (int)ceil((float)$t['exposure_hours'] + 2) . ' hours');   // the exposure plus the two-hour margin the minimum is taken over
        try {
            $loc = ApForecastLocator::resolve($db, $treatmentId, $http);
            $f = (new ApForecastClient($http, $clock))->fetch($loc['lat'], $loc['lng'], $from, $to);
        } catch (ApForecastUnavailable $e) {
            throw new InvalidArgumentException($e->getMessage() . ' Enter a manual forecast with a note instead.');
        }
        $f['source'] .= ' [location: ' . $loc['source'] . ']';
        $f['location'] = $loc;
        return $f;
    }

    /** The server's real HTTP transport. */
    public static function curl(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false]);
        $out = curl_exec($ch);
        if ($out === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException($e); }
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 400) { throw new RuntimeException('HTTP ' . $code); }
        return (string)$out;
    }
}
