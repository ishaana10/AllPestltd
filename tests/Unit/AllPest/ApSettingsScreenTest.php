<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The settings page is split into tabs, each setting sits on exactly one of them, and the existing controls keep their ids. */
final class ApSettingsScreenTest extends TestCase
{
    private function src(): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_settings/allpest_settings.php'); }

    public function testPageHasAccessibleTabs(): void
    {
        $m = $this->src();
        foreach (['role="tablist"', 'role="tab"', 'role="tabpanel"', 'aria-selected', 'aria-controls', 'ap-set-tabs', 'ap-set-grid', 'ap-set-msg', 'ArrowRight', 'sessionStorage'] as $n) {
            $this->assertTrue(str_contains($m, $n), "settings screen has $n");
        }
    }

    public function testEveryGroupOfSettingsIsOnATab(): void
    {
        $m = $this->src();
        preg_match_all("/^    '([^']+)' => \[\[/m", $m, $found);
        $this->assertGreaterThanOrEqual(8, count($found[1]), 'the field groups were found');
        $tabsAt = strpos($m, '$tabs = [');
        $this->assertTrue($tabsAt !== false, 'a $tabs map decides what sits where');
        $map = substr($m, $tabsAt, 1500);
        foreach ($found[1] as $group) { $this->assertSame(1, substr_count($map, "'" . $group . "'"), "'$group' is on exactly one tab"); }
        foreach (['@logo', '@sync', '@lists', '@setup'] as $card) { $this->assertSame(1, substr_count($map, "'" . $card . "'"), "$card is on exactly one tab"); }
    }

    public function testExistingControlsKeepTheirIds(): void
    {
        $m = $this->src();
        foreach (['id="msg"', 'id="sync-now"', 'id="sync-info"', 'id="lk-kind"', 'id="lk-list"', 'id="lk-code"', 'id="lk-label"', 'id="lk-add"', 'id="logo-prev"', 'id="logo-file"', 'id="logo-up"', 'id="logo-clear"', 'id="install"', 'id="link"'] as $n) {
            $this->assertTrue(str_contains($m, $n), "keeps $n");
        }
    }
}
