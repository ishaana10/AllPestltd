<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The Treatment schedules screen replaces the plain table form, in the same style as Stock. */
final class ApSchedulesScreenTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testScreenHasTilesFiltersAndPopupForm(): void
    {
        $m = $this->src('modules/allpest_schedules/allpest_schedules.php');
        foreach (['admin.schedules', 'id="tiles"', 'id="sc-chips"', 'id="sc-list"', 'id="q"', 'treatment_type', 'api/allpest/schedules.php', 'ApModal.open', 'data-act="edit"', 'data-act="toggle"', 'id="n_go"',
            'Dose rate (g/m3)', 'Exposure (hours)', 'Minimum temperature', 'Retention class', 'Dose compensation allowed', 'Top-ups allowed', 'What is a schedule?', 'role="status"'] as $n) {
            $this->assertTrue(str_contains($m, $n) || str_contains($m, str_replace('name=', 'id=', $n)), "screen has $n");
        }
    }

    public function testMenuShellAndOldFormAreWired(): void
    {
        $f = $this->src('core/allpest/ApForms.php');
        $this->assertTrue(str_contains($f, "'allpest_schedules' =>"));
        $this->assertTrue(str_contains($f, "'ap_schedules' => 'allpest_schedules'"), 'old table entry is replaced');
        $js = $this->src('assets/js/nubuilder-next.js');
        $this->assertTrue(str_contains($js, "'allpest_schedules'"));
        $this->assertTrue(str_contains($js, "ap_schedules: 'allpest_schedules'"), 'the old form always opens the screen');
    }
}
