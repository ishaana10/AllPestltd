<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Concentration readings: recorded in a modal; saved sets can only be viewed (read-only); no path edits a saved set. */
final class ApReadingsModalTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testReadingsFormOpensInAModalAndSavedSetsAreReadOnly(): void
    {
        $js = $this->src('assets/js/allpest/rof.js');
        foreach (['ApModal.open', 'readOnly: true', 'readopen', 'readsaved'] as $n) { $this->assertTrue(str_contains($js, $n), "rof.js has $n"); }
        $w = $this->src('modules/allpest_work/allpest_work.php');
        $this->assertTrue(str_contains($w, 'id="readopen"') && str_contains($w, 'id="readsaved"'), 'work module has the readings launcher and list');
    }

    public function testNoCodePathUpdatesOrDeletesASavedReading(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/{core,api}/allpest/*.php', GLOB_BRACE) as $f) {
            $s = (string)file_get_contents($f);
            $this->assertTrue(!preg_match('/\b(UPDATE|DELETE\s+FROM)\s+ap_readings?\b|\b(UPDATE|DELETE\s+FROM)\s+ap_reading_sets\b/i', $s), basename($f) . ' never edits saved readings');
            $this->assertTrue(!preg_match('/->(update|delete)\(\s*[\'"]ap_reading(s|_sets)[\'"]/', $s), basename($f) . ' never edits saved readings (helper)');
        }
    }

    public function testCorrectionAfterSignOffGoesThroughSigningWithAReason(): void
    {
        $s = $this->src('core/allpest/ApSigning.php');
        $this->assertTrue(str_contains($s, 'function correct'), 'ApSigning::correct exists');
        $this->assertTrue(str_contains($s, 'reason'), 'a reason is required');
    }

    public function testEveryWorkspaceStepOpensInAModal(): void
    {
        $js = $this->src('assets/js/allpest/rof.js');
        foreach (["stepModal('s_pre'", "stepModal('s_dose'", "stepModal('s_end'", 'function stepModal'] as $n) { $this->assertTrue(str_contains($js, $n), "rof.js has $n"); }
    }
}
