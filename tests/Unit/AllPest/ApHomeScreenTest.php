<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The home dashboard screen and its API: who may open them, where the sidebar Dashboard entry lands, and the features the screen promises. */
final class ApHomeScreenTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testTheApiIsAdminOnlyReadOnlyAndNotCached(): void
    {
        $a = $this->src('api/allpest/home.php');
        $this->assertTrue(str_contains($a, "ApAccess::guard('admin.pages')"));
        $this->assertTrue(str_contains($a, 'no-store'));
        $this->assertTrue(str_contains($a, 'ApHome::data()'));
        $this->assertFalse(str_contains($a, '$_POST') || str_contains($a, '$_GET'), 'it takes no input');
    }

    public function testTheScreenIsAdminOnly(): void
    {
        $m = $this->src('modules/allpest_home/allpest_home.php');
        $this->assertTrue(str_contains($m, "'admin.pages'") && str_contains($m, 'http_response_code(403)'));
    }

    public function testTheSidebarDashboardOpensTheAllPestHomeButOnlyWhereAllPestIsInstalled(): void
    {
        $d = $this->src('modules/dashboard/dashboard.php');
        $this->assertTrue(str_contains($d, 'allpest_home/allpest_home.php'));
        $this->assertTrue(str_contains($d, 'FROM ap_requests'), 'it checks the All Pest tables are there');
        $this->assertTrue(strpos($d, 'allpest_home') < strpos($d, '_dash_helpers.php'), 'it hands over before the studio dashboard does any work');
    }

    public function testTheDashboardUsesTheWholeWidthOfTheScreen(): void
    {
        $m = $this->src('modules/allpest_home/allpest_home.php');
        $this->assertTrue(str_contains($m, 'width:100%;max-width:none'), 'no fixed maximum width');
        $this->assertFalse(str_contains($m, 'max-width:1280px'));
        $this->assertTrue(str_contains($m, '@media(min-width:1500px)'), 'six tiles in one row on a wide screen');
    }

    public function testTheScreenIsLiveResponsiveAndKindToReducedMotion(): void
    {
        $m = $this->src('modules/allpest_home/allpest_home.php');
        $this->assertTrue(str_contains($m, 'setInterval(tick, 60000)'), 'refreshes by itself every minute');
        $this->assertTrue(str_contains($m, 'document.hidden'), 'and not while the tab is hidden');
        $this->assertTrue(str_contains($m, 'prefers-reduced-motion'));
        $this->assertTrue(str_contains($m, '@media(max-width:720px)'));
        $this->assertTrue(str_contains($m, 'role="status"') && str_contains($m, 'aria-pressed'), 'status and toggle state are announced');
        $this->assertTrue(str_contains($m, 'esc('), 'data is escaped before it is put into the page');
        foreach (['allpest_rof', 'allpest_jobs', 'allpest_board', 'allpest_reports'] as $go) { $this->assertTrue(str_contains($m, $go), "quick action to $go"); }
    }
}
