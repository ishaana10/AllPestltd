<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The shared modal helper: behaviour (node + jsdom when available) and wiring. */
final class ApModalTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testModalHelperExistsAndParses(): void
    {
        $js = $this->src('assets/js/allpest/modal.js');
        $this->assertTrue(str_contains($js, 'ApModal') && str_contains($js, 'aria-modal') && str_contains($js, 'Escape'));
        $out = []; $rc = 0;
        exec('node --check ' . escapeshellarg(dirname(__DIR__, 3) . '/assets/js/allpest/modal.js') . ' 2>&1', $out, $rc);
        if ($rc === 127) { return; } // node not installed: wiring checks only
        $this->assertSame(0, $rc, implode("\n", $out));
    }

    public function testModalBehaviourInJsdom(): void
    {
        $jsdom = getenv('AP_JSDOM') ?: '/tmp/jd/node_modules/jsdom';
        if (!is_dir($jsdom)) { return; } // jsdom not installed here; the same script runs wherever it is
        $out = []; $rc = 0;
        exec('node ' . escapeshellarg(dirname(__DIR__, 3) . '/tests/js/modal.test.js') . ' ' . escapeshellarg($jsdom) . ' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
    }

    public function testStylesAreScopedAndTheScriptIsVersioned(): void
    {
        $css = $this->src('assets/css/allpest-studio.css');
        foreach (['.ap-scope .ap-modal-back', '.ap-scope .ap-modal', '.ap-scope .ap-modal-body', '.ap-scope .ap-modal-foot'] as $sel) { $this->assertTrue(str_contains($css, $sel), "css missing $sel"); }
        foreach (['modules/allpest_work/allpest_work.php', 'modules/allpest_rof/allpest_rof.php'] as $f) {
            $s = $this->src($f);
            $this->assertTrue(str_contains($s, 'modal.js'), "$f loads the modal helper");
        }
        $this->assertTrue(str_contains($this->src('modules/allpest_work/allpest_work.php'), "filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/rof.js')"));
    }
}
