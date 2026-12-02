<?php
declare(strict_types=1);

/** Fiji towns and cities with their coordinates, so the automatic forecast needs no address lookup. */
final class ApFijiTowns
{
    private const TOWNS = [
        'Lautoka' => [-17.6167, 177.4667], 'Nadi' => [-17.8000, 177.4167], 'Ba' => [-17.5333, 177.6833], 'Tavua' => [-17.4500, 177.8667], 'Vatukoula' => [-17.5000, 177.8500],
        'Rakiraki' => [-17.3667, 178.1667], 'Sigatoka' => [-18.1500, 177.5000], 'Suva' => [-18.1416, 178.4415], 'Lami' => [-18.1167, 178.3500], 'Nausori' => [-18.0167, 178.5500],
        'Navua' => [-18.2333, 178.1667], 'Pacific Harbour' => [-18.2667, 178.0667], 'Korovou' => [-17.8000, 178.5333], 'Levuka' => [-17.6833, 178.8333],
        'Labasa' => [-16.4333, 179.3667], 'Savusavu' => [-16.7833, 179.3333], 'Seaqaqa' => [-16.5167, 179.1500], 'Taveuni' => [-16.8000, 179.9833],
    ];

    /** @return array<int,string> town names in A-Z order */
    public static function names(): array { $n = array_keys(self::TOWNS); sort($n); return $n; }

    /** @return array{name:string,lat:float,lng:float}|null */
    public static function find(string $name): ?array
    {
        $want = strtolower(trim($name));
        foreach (self::TOWNS as $n => $c) {
            if (strtolower($n) === $want) { return ['name' => $n, 'lat' => $c[0], 'lng' => $c[1]]; }
        }
        return null;
    }

    /** The canonical town name, or null when it is not one we know (blank or unknown values are not stored). */
    public static function clean(?string $name): ?string { $f = self::find((string)$name); return $f ? $f['name'] : null; }

    /** A town named in free text as a whole word or phrase ("Queens Wharf, Lautoka"); the longest name wins. */
    public static function inText(string $text): ?string
    {
        $best = null;
        foreach (array_keys(self::TOWNS) as $n) {
            if (preg_match('/(?<![A-Za-z])' . preg_quote($n, '/') . '(?![A-Za-z])/i', $text) && ($best === null || strlen($n) > strlen($best))) { $best = $n; }
        }
        return $best;
    }
}
