<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

foreach (['ApStandards', 'ApReckoner', 'ApForms'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Table 6, the methyl bromide monitoring ready reckoner (methodology v3.0 appendix). */
final class ApReckonerTest extends TestCase
{
    public function testShapeIsNineDosesThreeStartPointBandsFiveExposureRows(): void
    {
        $t = ApReckoner::table();
        $this->assertSame([32, 40, 48, 56, 64, 72, 80, 88, 128], $t['doses']);
        $this->assertCount(3, $t['startPoint']);
        $this->assertCount(5, $t['exposure']);
        foreach ($t['startPoint'] as $r) { $this->assertCount(9, $r['standard']); }
        foreach ($t['exposure'] as $r) { $this->assertCount(9, $r['standard']); $this->assertCount(9, $r['min']); $this->assertCount(9, $r['max']); }
    }

    public function testEveryPublishedNumberFollowsTheTableRules(): void
    {
        $t = ApReckoner::table();
        foreach ($t['startPoint'] as $r) {
            foreach ($t['doses'] as $i => $d) { $this->assertTrue(abs($r['standard'][$i] - $d * $r['percent'] / 100) < 0.001, "start {$r['label']} dose $d"); }
        }
        foreach ($t['exposure'] as $r) {
            foreach ($t['doses'] as $i => $d) {
                $step = $d <= 56 ? 5.0 : 8.0;
                $this->assertTrue(abs($r['standard'][$i] - $d * $r['percent'] / 100) < 0.001, "A {$r['hours']}h dose $d");
                $this->assertTrue(abs($r['min'][$i] - ($r['standard'][$i] - $step)) < 0.001, "B {$r['hours']}h dose $d");
                $this->assertTrue(abs($r['max'][$i] - ($r['standard'][$i] + $step)) < 0.001, "C {$r['hours']}h dose $d");
            }
        }
    }

    public function testSpotChecksAgainstThePrintedTable(): void
    {
        $this->assertSame(['standard' => 16.8, 'min' => 11.8, 'max' => 21.8], ApReckoner::exposure(48, 12));
        $this->assertSame(['standard' => 32.0, 'min' => 24.0, 'max' => 40.0], ApReckoner::exposure(128, 48));
        $this->assertSame(['standard' => 38.4, 'min' => 30.4, 'max' => 46.4], ApReckoner::exposure(64, 2));
        $this->assertSame(50.4, ApReckoner::startPoint(72, 90));
        $this->assertSame(27.2, ApReckoner::startPoint(32, 20));
        $this->assertSame(66.0, ApReckoner::startPoint(88, 45));
    }

    public function testItAgreesWithTheCalculationsTheAppAlreadyUses(): void
    {
        foreach (ApReckoner::table()['doses'] as $d) {
            foreach ([2, 4, 12, 24, 48] as $h) {
                $e = ApReckoner::exposure($d, $h);
                $this->assertSame(round(ApStandards::standardAt((float)$d, (float)$h), 2), round($e['standard'], 2), "standard $d/$h");
                $band = ApStandards::topUpBand((float)$d, $e['standard']);
                $this->assertSame($band['min'], round($e['min'], 2), "min $d/$h");
                $this->assertSame($band['max'], round($e['max'], 2), "max $d/$h");
            }
            foreach ([20, 45, 90] as $m) { $this->assertSame(ApStandards::startPointStandard((float)$d, (float)$m), ApReckoner::startPoint($d, $m), "start $d/$m"); }
        }
    }

    public function testDosesAndTimesOutsideThePrintedTableGiveNoAnswerRatherThanAGuess(): void
    {
        $this->assertNull(ApReckoner::exposure(50, 12));
        $this->assertNull(ApReckoner::exposure(48, 6));
        $this->assertNull(ApReckoner::startPoint(50, 20));
        $this->assertNull(ApReckoner::startPoint(48, 10));
    }

    public function testHtmlCopyShowsTheWholeTableAndHighlightsTheTreatmentsColumn(): void
    {
        $h = ApReckoner::html(56);
        $this->assertTrue(str_contains($h, 'Table 6'));
        foreach ([32, 40, 48, 56, 64, 72, 80, 88, 128] as $d) { $this->assertTrue(str_contains($h, $d . ' g/m'), "header $d"); }
        $this->assertTrue(str_contains($h, 'data-dose="56" class="hl"'));
        $this->assertFalse(str_contains(ApReckoner::html(null), 'class="hl"'));
        $this->assertTrue(str_contains($h, '108.8'));
        $this->assertTrue(str_contains($h, 'Minimum concentration to allow top-up'));
    }

    public function testScreenApiAndTreatmentPreviewAreWired(): void
    {
        $root = dirname(__DIR__, 3);
        $api = (string)file_get_contents($root . '/api/allpest/reckoner.php');
        $this->assertTrue(str_contains($api, 'ApReckoner::'));
        $this->assertTrue(isset(ApForms::moduleEntries()['allpest_reckoner']));
        $this->assertTrue(str_contains((string)file_get_contents($root . '/assets/js/nubuilder-next.js'), "'allpest_reckoner'"));
        $this->assertTrue(str_contains((string)file_get_contents($root . '/assets/js/allpest/rof.js'), 'reckoner'));
        $this->assertTrue(is_file($root . '/modules/allpest_reckoner/allpest_reckoner.php'));
    }

    public function testStylesheetLinksCarryAVersionSoANewReleaseIsNotHiddenByTheBrowserCache(): void
    {
        $root = dirname(__DIR__, 3);
        $n = 0;
        foreach (glob($root . '/modules/allpest_*/*.php') as $f) {
            $src = (string)file_get_contents($f);
            if (!str_contains($src, 'allpest-studio.css')) { continue; }
            $n++;
            $this->assertTrue((bool)preg_match('~allpest-studio\.css\?v=<\?php echo[^?]*filemtime~', $src), basename($f) . ' must version the stylesheet link');
        }
        $this->assertTrue($n >= 7);
    }

    public function testDosesAbove128AreCalculatedByTheTablesOwnRulesUpToTheMethodologysLimit(): void
    {
        $this->assertSame([136, 144, 152], ApReckoner::table()['extended']);
        foreach ([136, 144, 152] as $d) {
            foreach ([2, 4, 12, 24, 48] as $h) {
                $e = ApReckoner::exposure($d, $h);
                $this->assertSame(round(ApStandards::standardAt((float)$d, (float)$h), 2), round($e['standard'], 2), "standard $d/$h");
                $band = ApStandards::topUpBand((float)$d, $e['standard']);
                $this->assertSame($band['min'], round($e['min'], 2), "min $d/$h");
                $this->assertSame($band['max'], round($e['max'], 2), "max $d/$h");
            }
            foreach ([20, 45, 90] as $m) { $this->assertSame(ApStandards::startPointStandard((float)$d, (float)$m), ApReckoner::startPoint($d, $m), "start $d/$m"); }
        }
        $this->assertSame(['standard' => 45.6, 'min' => 37.6, 'max' => 53.6], ApReckoner::exposure(152, 24));
        $this->assertSame(115.6, ApReckoner::startPoint(136, 20));
        $this->assertNull(ApReckoner::exposure(160, 24), 'beyond the methodology limit there is no answer');
        $this->assertNull(ApReckoner::startPoint(160, 20));
        $this->assertSame([32, 40, 48, 56, 64, 72, 80, 88, 128], ApReckoner::table()['doses'], 'the printed columns are untouched');
    }

    public function testCalculatedColumnsAreShownAndClearlyMarkedAsNotPrinted(): void
    {
        $h = ApReckoner::html(144);
        foreach ([136, 144, 152] as $d) { $this->assertTrue(str_contains($h, $d . ' g/m'), "column $d"); }
        $this->assertTrue(str_contains($h, 'data-dose="144" class="hl calc"'));
        $this->assertTrue(str_contains($h, 'calculated'));
        $this->assertFalse(str_contains(ApReckoner::html(56), 'class="hl calc"'));
        $this->assertTrue(str_contains($h, 'data-dose="152" class="calc"'));
    }
}
