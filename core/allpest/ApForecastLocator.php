<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApFijiTowns.php';

/**
 * Finds the coordinates the automatic forecast is taken for: the treatment's saved coordinates, then the request's, then the selected town (or one named in the address), then a lookup of the site
 * address (Open-Meteo geocoding, last part of the address first, e.g. "Queens Wharf, Lautoka" tries "Lautoka"), then the configured default location.
 * The result says which one was used so the technician can see it.
 */
final class ApForecastLocator
{
    /**
     * @param callable(string):string $http returns the response body or throws
     * @return array{lat:float,lng:float,source:string}
     */
    public static function resolve(object $db, string $treatmentId, callable $http): array
    {
        $t = $db->fetchOne('SELECT t.site_lat, t.site_lng, r.site_lat AS r_lat, r.site_lng AS r_lng, r.site_address, r.site_town FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id WHERE t.id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (self::ok($t['site_lat'], $t['site_lng'])) { return ['lat' => (float)$t['site_lat'], 'lng' => (float)$t['site_lng'], 'source' => 'saved site coordinates']; }
        if (self::ok($t['r_lat'], $t['r_lng'])) { return ['lat' => (float)$t['r_lat'], 'lng' => (float)$t['r_lng'], 'source' => 'request coordinates']; }
        $town = ApFijiTowns::find((string)($t['site_town'] ?? ''));
        if ($town) { return ['lat' => $town['lat'], 'lng' => $town['lng'], 'source' => 'town: ' . $town['name']]; }
        $inAddr = ApFijiTowns::find((string)ApFijiTowns::inText((string)$t['site_address']));
        if ($inAddr) { return ['lat' => $inAddr['lat'], 'lng' => $inAddr['lng'], 'source' => 'town in address: ' . $inAddr['name']]; }
        $country = strtoupper(trim((string)ApSettings::get('country_code', 'FJ'))) ?: 'FJ';
        $parts = array_reverse(array_values(array_filter(array_map('trim', explode(',', (string)$t['site_address'])), fn (string $p): bool => strlen($p) >= 3 && !ctype_digit($p))));
        $tried = []; $down = '';
        foreach ($parts as $name) {
            $tried[] = $name;
            try {
                $body = $http('https://geocoding-api.open-meteo.com/v1/search?' . http_build_query(['name' => $name, 'count' => 1, 'language' => 'en', 'format' => 'json', 'country_code' => $country], '', '&', PHP_QUERY_RFC3986));
            } catch (Throwable $e) { $down = $e->getMessage(); break; }   // the service is down: fall through to the default rather than trying every part
            $r = json_decode($body, true)['results'][0] ?? null;
            if (is_array($r) && self::ok($r['latitude'] ?? null, $r['longitude'] ?? null)) {
                $db->update('ap_treatments', ['site_lat' => (float)$r['latitude'], 'site_lng' => (float)$r['longitude']], 'id = ?', [$treatmentId]);
                return ['lat' => (float)$r['latitude'], 'lng' => (float)$r['longitude'], 'source' => 'address lookup: ' . $name];
            }
        }
        $dl = ApSettings::get('default_site_lat', ''); $dg = ApSettings::get('default_site_lng', '');
        if (self::ok($dl, $dg)) { return ['lat' => (float)$dl, 'lng' => (float)$dg, 'source' => 'default location (address not found)']; }
        $why = $down !== '' ? 'The address lookup service could not be reached (' . $down . ').' : ($tried ? 'No place was found for "' . implode('", "', $tried) . '".' : 'The request has no site address.');
        throw new InvalidArgumentException($why . ' Set a default site latitude and longitude in Settings (Automatic forecast), add the site coordinates, or enter a manual forecast with a note.');
    }

    private static function ok(mixed $lat, mixed $lng): bool
    {
        return is_numeric($lat) && is_numeric($lng) && abs((float)$lat) <= 90 && abs((float)$lng) <= 180 && !((float)$lat === 0.0 && (float)$lng === 0.0);
    }
}
