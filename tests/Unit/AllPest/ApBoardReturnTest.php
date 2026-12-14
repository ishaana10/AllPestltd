<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Opening the request form from the board must bring the user back to the board, not to the generic browse list. */
final class ApBoardReturnTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testTheShellReturnsToTheModuleThatOpenedTheForm(): void
    {
        $js = $this->src('assets/js/nubuilder-next.js');
        $this->assertTrue(str_contains($js, 'NuApp.openFrom = function'), 'a helper that opens a record and remembers where to return');
        $b = substr($js, (int)strpos($js, 'async browseForm('), 700);
        $this->assertTrue(str_contains($b, '_returnTo') && str_contains($b, 'loadModule(back)'), 'saving or cancelling goes back to the origin');
        $l = substr($js, (int)strpos($js, 'async loadModule('), 400);
        $this->assertTrue(str_contains($l, '_returnTo = null'), 'a normal menu click never gets hijacked by a stale return');
    }

    public function testTheBoardOpensTheFormThroughIt(): void
    {
        $m = $this->src('modules/allpest_board/allpest_board.php');
        $this->assertTrue(str_contains($m, "NuApp.openFrom('allpest_board'"));
        $this->assertFalse(str_contains($m, "NuApp.editRecord('ap_requests'"), 'no direct edit that strands the user in the browse list');
        $this->assertTrue(str_contains($m, "'Request board'"), 'the breadcrumb says Request board');
    }

    public function testTheOldTechniciansFormAlwaysOpensTheTechniciansScreen(): void
    {
        $js = $this->src('assets/js/nubuilder-next.js');
        $this->assertTrue(str_contains($js, "NuApp.SCREEN_FOR_FORM = {ap_technicians: 'allpest_technicians', ap_schedules: 'allpest_schedules', ap_officers: 'allpest_officers'}"));
        $this->assertTrue(str_contains(substr($js, (int)strpos($js, 'async loadModule('), 300), 'SCREEN_FOR_FORM[module]'));
        $this->assertTrue(str_contains(substr($js, (int)strpos($js, 'async browseForm('), 400), 'SCREEN_FOR_FORM[code]'));
    }
}
