<?php
declare(strict_types=1);

/**
 * Table 6, the methyl bromide monitoring ready reckoner (methodology v3.0, appendix), as data.
 * One source of truth: calculations look values up here, and the screen and the monitoring preview render it as HTML.
 * A = standard concentration, B = minimum concentration that still allows a top-up, C = maximum a top-up may reach (all g/m3).
 * Pure: no database, no I/O.
 */
final class ApReckoner
{
    private const DOSES = [32, 40, 48, 56, 64, 72, 80, 88, 128];

    /** Gas distribution phase. Start Point is reached once ALL readings are at or above A. [label, percent of initial dose, from minute (exclusive), to minute (inclusive), A per dose] */
    private const START_POINT = [
        ['label' => '1/4 - 1/2 hr', 'percent' => 85, 'from' => 15, 'to' => 30, 'standard' => [27.2, 34, 40.8, 47.6, 54.4, 61.2, 68, 74.8, 108.8]],
        ['label' => '1/2 - 1 hr', 'percent' => 75, 'from' => 30, 'to' => 60, 'standard' => [24, 30, 36, 42, 48, 54, 60, 66, 96]],
        ['label' => '> 1 hr', 'percent' => 70, 'from' => 60, 'to' => null, 'standard' => [22.4, 28, 33.6, 39.2, 44.8, 50.4, 56, 61.6, 89.6]],
    ];

    /** Fumigation phase, by hours since the Start Point. */
    private const EXPOSURE = [
        ['hours' => 2, 'percent' => 60,
            'max' => [24.2, 29, 33.8, 38.6, 46.4, 51.2, 56, 60.8, 84.8], 'standard' => [19.2, 24, 28.8, 33.6, 38.4, 43.2, 48, 52.8, 76.8], 'min' => [14.2, 19, 23.8, 28.6, 30.4, 35.2, 40, 44.8, 68.8]],
        ['hours' => 4, 'percent' => 50,
            'max' => [21, 25, 29, 33, 40, 44, 48, 52, 72], 'standard' => [16, 20, 24, 28, 32, 36, 40, 44, 64], 'min' => [11, 15, 19, 23, 24, 28, 32, 36, 56]],
        ['hours' => 12, 'percent' => 35,
            'max' => [16.2, 19, 21.8, 24.6, 30.4, 33.2, 36, 38.8, 52.8], 'standard' => [11.2, 14, 16.8, 19.6, 22.4, 25.2, 28, 30.8, 44.8], 'min' => [6.2, 9, 11.8, 14.6, 14.4, 17.2, 20, 22.8, 36.8]],
        ['hours' => 24, 'percent' => 30,
            'max' => [14.6, 17, 19.4, 21.8, 27.2, 29.6, 32, 34.4, 46.4], 'standard' => [9.6, 12, 14.4, 16.8, 19.2, 21.6, 24, 26.4, 38.4], 'min' => [4.6, 7, 9.4, 11.8, 11.2, 13.6, 16, 18.4, 30.4]],
        ['hours' => 48, 'percent' => 25,
            'max' => [13, 15, 17, 19, 24, 26, 28, 30, 40], 'standard' => [8, 10, 12, 14, 16, 18, 20, 22, 32], 'min' => [3, 5, 7, 9, 8, 10, 12, 14, 24]],
    ];

    /** The whole table as data. */
    public static function table(): array
    {
        return ['doses' => self::DOSES, 'startPoint' => self::START_POINT, 'exposure' => self::EXPOSURE];
    }

    private static function col(float $dose): ?int
    {
        foreach (self::DOSES as $i => $d) { if (abs($d - $dose) < 0.0001) { return $i; } }
        return null;
    }

    /** Start-point standard (A) for an initial dose and minutes since injection. Null if the dose is not in the table or it is under 15 minutes. */
    public static function startPoint(float $dose, float $minutesSinceInjection): ?float
    {
        $i = self::col($dose);
        if ($i === null || $minutesSinceInjection < 15) { return null; }
        foreach (self::START_POINT as $r) {
            if ($r['to'] === null || $minutesSinceInjection <= $r['to']) { return (float)$r['standard'][$i]; }
        }
        return null;
    }

    /** ['standard','min','max'] for an initial dose and one of the printed times (2, 4, 12, 24, 48 hrs). Null for anything not printed. */
    public static function exposure(float $dose, float $hours): ?array
    {
        $i = self::col($dose);
        if ($i === null) { return null; }
        foreach (self::EXPOSURE as $r) {
            if (abs($r['hours'] - $hours) < 0.0001) { return ['standard' => (float)$r['standard'][$i], 'min' => (float)$r['min'][$i], 'max' => (float)$r['max'][$i]]; }
        }
        return null;
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** The table as an HTML fragment. $highlightDose marks that dose's column (the treatment being monitored). */
    public static function html(?float $highlightDose = null): string
    {
        $hl = $highlightDose === null ? null : self::col($highlightDose);
        $cls = static fn (int $i, string $base): string => $i === $hl ? ' class="hl"' : '';
        $h = '<div class="ap-reckoner"><h3>Table 6 Methyl bromide monitoring ready reckoner</h3><table class="ap-rr"><thead><tr><th>Phase</th><th>Initial dose</th>';
        foreach (self::DOSES as $i => $d) { $h .= '<th data-dose="' . $d . '"' . $cls($i, '') . '>' . $d . ' g/m<sup>3</sup></th>'; }
        $h .= '</tr></thead><tbody>';
        foreach (self::START_POINT as $k => $r) {
            $h .= '<tr class="gd">' . ($k === 0 ? '<th rowspan="3">Gas distribution (Start Point)</th>' : '') . '<th>' . htmlspecialchars($r['label'], ENT_QUOTES) . '<br><small>' . $r['percent'] . '% or more of initial dose</small></th>';
            foreach (self::DOSES as $i => $d) { $h .= '<td data-dose="' . $d . '"' . $cls($i, '') . '><b>' . self::n($r['standard'][$i]) . '</b></td>'; }
            $h .= '</tr>';
        }
        foreach (self::EXPOSURE as $k => $r) {
            $h .= '<tr class="fu">' . ($k === 0 ? '<th rowspan="5">Fumigation (after Start Point)</th>' : '') . '<th>' . $r['hours'] . ' hrs<br><small>' . $r['percent'] . '% or more of initial dose</small></th>';
            foreach (self::DOSES as $i => $d) {
                $h .= '<td data-dose="' . $d . '"' . $cls($i, '') . '><span class="c">' . self::n($r['max'][$i]) . '</span><b>' . self::n($r['standard'][$i]) . '</b><span class="b">' . self::n($r['min'][$i]) . '</span></td>';
            }
            $h .= '</tr>';
        }
        $h .= '</tbody></table><ul class="ap-rr-key"><li>Dosing is complete once ALL the required amount of gas has been applied to the enclosure.</li>'
            . '<li>Start Point is achieved when ALL concentration readings are at or above the Standard.</li>'
            . '<li>The duration of the fumigation is measured from when the Start Point is achieved. A 24 hr fumigation that reaches Start Point 1 1/2 hrs after dosing is completed 25 1/2 hrs after applying the dose, and ALL concentrations must be at or above the standard specified for 24 hrs.</li>'
            . '<li><b>A</b> = Standard Concentration (large figure) &middot; <span class="b">B</span> = Minimum concentration to allow top-up (bottom right) &middot; <span class="c">C</span> = Maximum top-up concentration (top left). All in g/m<sup>3</sup>.</li></ul></div>';
        return $h;
    }
}
