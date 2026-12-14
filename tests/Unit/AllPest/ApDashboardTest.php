<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApForms', 'ApDashboard', 'ApRecords'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}
require_once dirname(__DIR__, 3) . '/core/WidgetSql.php';
require_once dirname(__DIR__, 3) . '/core/WidgetRegistry.php';

final class ApDashboardTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->db->exec('CREATE TABLE nu_dashboard_widgets (widget_id INTEGER PRIMARY KEY AUTOINCREMENT, widget_user_id TEXT NULL, widget_role TEXT, widget_type TEXT NOT NULL, widget_title TEXT NOT NULL DEFAULT "", widget_icon TEXT NULL, widget_config TEXT NOT NULL, widget_width INTEGER NOT NULL DEFAULT 1, widget_height INTEGER NOT NULL DEFAULT 1, widget_position INTEGER NOT NULL DEFAULT 0, widget_active INTEGER NOT NULL DEFAULT 1, widget_key TEXT NULL, widget_locked INTEGER NOT NULL DEFAULT 0, widget_refresh INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE nu_reports (report_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL DEFAULT 1, report_code TEXT NOT NULL, report_name TEXT NOT NULL, report_type TEXT DEFAULT "table", report_view_mode TEXT DEFAULT "table", report_sql TEXT, report_columns TEXT, report_filters TEXT, report_settings TEXT, report_active INTEGER DEFAULT 1)');
        NuWidgetRegistry::reset();
    }

    private function seedData(): void
    {
        $now = date('Y-m-d H:i:s');
        $rid = ApId::uuid(); $tid = ApId::uuid(); $con = ApId::uuid(); $tc = ApId::uuid(); $tech = ApId::uuid(); $lot = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $tech, 'full_name' => 'Demo Technician', 'registration_no' => 'R1', 'registration_expiry' => '2020-01-01', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_requests', ['id' => $rid, 'reference' => 'AP-1', 'status' => 'completed', 'customer_name' => 'Pacific Timber', 'customer_email' => 'a@b.c', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'rof_type' => 'general', 'status' => 'closed', 'rof_no' => 'AP-1-1', 'technician_id' => $tech, 'applied_g' => 40000, 'closed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $rid, 'container_no' => 'MSKU1', 'created_at' => $now]);
        $this->db->insert('ap_treatment_containers', ['id' => $tc, 'treatment_id' => $tid, 'consignment_id' => $con, 'result' => 'pass']);
        $this->db->insert('ap_certificates', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'container_id' => $tc, 'number' => 'AP-2026-00001', 'content_sha256' => str_repeat('a', 64), 'issued_at' => $now, 'created_at' => $now]);
        $this->db->insert('ap_stock_lots', ['id' => $lot, 'lot_ref' => 'LOT-1', 'description' => 'MB', 'mb_fraction' => 1, 'created_at' => $now]);
        $this->db->insert('ap_stock_movements', ['id' => ApId::uuid(), 'lot_id' => $lot, 'kind' => 'receive', 'grams' => 3000, 'discrepancy' => 0, 'user_id' => 'u', 'created_at' => $now]);
        $this->db->insert('ap_invoices', ['id' => ApId::uuid(), 'request_id' => $rid, 'invoice_no' => 'AP-INV-2026-00001', 'status' => 'draft', 'total' => 690, 'customer_name' => 'X', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function testSqlMacrosGiveRollingDates(): void
    {
        $sql = NuWidgetSql::substitute("a '{{days_ago_90}}' b '{{days_ago_30}}' c '{{days_ahead_30}}' d '{{days_ago_365}}' e '{{days_ago_7}}'", 'u', 'r');
        $this->assertStringContainsString("'" . date('Y-m-d', strtotime('-90 days')) . "'", $sql);
        $this->assertStringContainsString("'" . date('Y-m-d', strtotime('+30 days')) . "'", $sql);
        $this->assertStringNotContainsString('{{', $sql);
    }

    public function testEveryWidgetUsesARegisteredStudioTypeWithValidSql(): void
    {
        $keys = [];
        foreach (ApDashboard::widgets() as $w) {
            $this->assertNotNull(NuWidgetRegistry::get($w['type']), $w['type'] . ' must be a studio widget type');
            $this->assertMatchesRegularExpression('/^SELECT\b/i', $w['config']['sql'], $w['key']);
            $keys[] = $w['key'];
        }
        $this->assertSame($keys, array_values(array_unique($keys)), 'widget keys are unique');
        $this->assertNotNull(NuWidgetRegistry::get('chart_stacked'));
    }

    public function testEveryWidgetAndReportQueryRunsAndReturnsRows(): void
    {
        $this->seedData();
        foreach (ApDashboard::widgets() as $w) {
            $rows = $this->db->fetchAll(NuWidgetSql::substitute($w['config']['sql'], 'u', 'ap_admin'));
            $this->assertNotEmpty($rows, $w['key'] . ' returned nothing for sample data');
            if (in_array($w['type'], ['chart_bar', 'chart_stacked', 'chart_doughnut'], true)) { $this->assertArrayHasKey('label', $rows[0], $w['key']); }
            if ($w['type'] === 'chart_bar' || $w['type'] === 'chart_doughnut') { $this->assertArrayHasKey('value', $rows[0], $w['key']); }
        }
        foreach (ApDashboard::reports() as $r) {
            $rows = $this->db->fetchAll(rtrim(trim($r['sql']), ';'));
            $this->assertNotEmpty($rows, $r['code'] . ' returned nothing');
            foreach ($r['filters'] as $f) { $this->assertArrayHasKey($f['field'], $rows[0], $r['code'] . ' filter column ' . $f['field']); }
        }
    }

    public function testStatValuesAreCorrect(): void
    {
        $this->seedData();
        $by = [];
        foreach (ApDashboard::widgets() as $w) { $by[$w['key']] = $this->db->fetchAll(NuWidgetSql::substitute($w['config']['sql'], 'u', 'r')); }
        $this->assertEquals(1, $by['allpest.rofs_closed'][0]['value']);
        $this->assertEquals(100, $by['allpest.pass_rate'][0]['value']);
        $this->assertEquals(0, $by['allpest.failed'][0]['value']);
        $this->assertEquals(40, $by['allpest.mb_used'][0]['value']);
        $this->assertEquals(3, $by['allpest.stock_kg'][0]['value']);
        $this->assertEquals(1, $by['allpest.invoices_draft'][0]['value']);
    }

    public function testDashboardHoldsOnlyKpisAndCharts(): void
    {
        foreach (ApDashboard::widgets() as $w) { $this->assertTrue(in_array($w['type'], ['stat', 'chart_bar', 'chart_stacked', 'chart_doughnut'], true), $w['key'] . ' is ' . $w['type']); }
    }

    public function testReportsFilterByDateRangeNotJustText(): void
    {
        foreach (ApDashboard::reports() as $r) {
            if ($r['code'] === 'ap_technicians' || $r['code'] === 'ap_inventory') { continue; }
            $params = array_column(array_filter($r['filters'], fn ($f) => ($f['type'] ?? '') === 'date'), 'param');
            $this->assertSame(['from', 'to'], $params, $r['code']);
        }
    }

    public function testProvisionSeedsBothRolesAndReportsOnceAndNeverOverwritesDeveloperEdits(): void
    {
        $a = ApDashboard::provision($this->db, 1);
        $this->assertSame(count(ApDashboard::widgets()) * count(ApDashboard::ROLES), $a['widgets']);
        $this->assertSame(count(ApDashboard::reports()), $a['reports']);
        // a developer changes a tile and removes nothing else
        $this->db->exec("UPDATE nu_dashboard_widgets SET widget_title = 'My title', widget_config = '{\"sql\":\"SELECT 7 AS value\"}' WHERE widget_key = 'allpest.rofs_open' AND widget_role = 'ap_admin'");
        $this->db->exec("UPDATE nu_reports SET report_sql = 'SELECT 1' WHERE report_code = 'ap_invoices'");
        $b = ApDashboard::provision($this->db, 1);
        $this->assertSame(['widgets' => 0, 'reports' => 0], $b);
        $this->assertSame('My title', $this->db->fetchOne("SELECT widget_title FROM nu_dashboard_widgets WHERE widget_key = 'allpest.rofs_open' AND widget_role = 'ap_admin'")['widget_title']);
        $this->assertSame('SELECT 1', $this->db->fetchOne("SELECT report_sql FROM nu_reports WHERE report_code = 'ap_invoices'")['report_sql']);
        // a deleted tile comes back on the next provision, other roles are unaffected
        $this->db->exec("DELETE FROM nu_dashboard_widgets WHERE widget_key = 'allpest.certs' AND widget_role = 'globeadmin'");
        $this->assertSame(1, ApDashboard::provision($this->db, 1)['widgets']);
    }

    public function testMenuUsesTheStudioDashboardAndReportsAndTheHardCodedModuleIsGone(): void
    {
        $root = dirname(__DIR__, 3);
        $m = ApForms::moduleEntries();
        $this->assertArrayHasKey('dashboard', $m);
        $this->assertArrayHasKey('allpest_reports', $m);
        $this->assertFalse(isset($m['allpest_dashboard']));
        $shim = (string)file_get_contents($root . '/modules/allpest_dashboard/allpest_dashboard.php');
        $this->assertTrue(str_contains($shim, "loadModule('dashboard')") && str_contains($shim, 'ApForms::provision'), 'the stale menu entry refreshes the menu and opens the studio dashboard');
        $this->assertTrue(str_contains((string)file_get_contents($root . '/assets/js/nubuilder-next.js'), "'allpest_dashboard'"), 'the shell still knows the stale entry');
        $this->assertFalse(is_file($root . '/api/allpest/reports.php'));
        $js = (string)file_get_contents($root . '/assets/js/nu-widgets.js');
        $this->assertTrue(str_contains($js, 'cfg.series') && str_contains($js, 'stacked'), 'the chart renderer draws multi-series stacked bars');
    }

    private function tile(string $key): array
    {
        foreach (ApDashboard::widgets() as $w) { if ($w['key'] === 'allpest.' . $key) { return $w; } }
        $this->fail("no tile $key");
    }

    private function renderTile(string $key): string
    {
        $w = $this->tile($key);
        $def = NuWidgetRegistry::get('stat');
        return ($def['render'])(['widget_icon' => $w['icon']], $w['config'], ['db' => $this->db, 'userId' => 'u', 'role' => 'ap_admin']);
    }

    public function testLinkAttrsCarryDrillParameters(): void
    {
        $a = NuWidgetRegistry::linkAttrs(['module' => 'allpest_records', 'mode' => 'inline', 'params' => 'view=failed']);
        $this->assertStringContainsString('data-nu-drill="allpest_records"', $a);
        $this->assertStringContainsString('data-nu-params="view=failed"', $a);
        $bad = NuWidgetRegistry::linkAttrs(['module' => 'allpest_records', 'params' => 'view=failed"><script>']);
        $this->assertStringNotContainsString('<script', $bad);
        $this->assertStringNotContainsString('data-nu-params', $bad);
    }

    public function testFailedAndPendingTilesOpenTheMatchingRecords(): void
    {
        foreach (['failed' => 'failed', 'rofs_open' => 'open', 'cert_emails' => 'cert_email'] as $key => $view) {
            $c = $this->tile($key)['config'];
            $this->assertSame('allpest_records', $c['link_module'], $key);
            $this->assertSame('view=' . $view, $c['link_params'], $key);
        }
        $this->assertSame('allpest_invoices', $this->tile('invoices_draft')['config']['link_module']);
        $this->assertSame('allpest_certificates', $this->tile('certs')['config']['link_module']);
    }

    public function testTilesAgreeWithTheRecordsTheyOpen(): void
    {
        $this->seedData();
        $now = date('Y-m-d H:i:s');
        $rid = $this->db->fetchOne('SELECT id FROM ap_requests')['id'];
        $tid = ApId::uuid(); $con = ApId::uuid(); $tc = ApId::uuid();
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $rid, 'rof_type' => 'general', 'status' => 'closed', 'rof_no' => 'AP-1-2', 'closed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $rid, 'container_no' => 'MSKU2', 'created_at' => $now]);
        $this->db->insert('ap_treatment_containers', ['id' => $tc, 'treatment_id' => $tid, 'consignment_id' => $con, 'result' => 'fail']);
        $this->db->exec("UPDATE ap_certificates SET email_pending = 1");
        $counts = ApRecords::counts(90);
        foreach (['failed' => 'failed', 'rofs_open' => 'open', 'cert_emails' => 'cert_email'] as $key => $view) {
            $v = $this->db->fetchAll(NuWidgetSql::substitute($this->tile($key)['config']['sql'], 'u', 'r'))[0]['value'];
            $this->assertEquals($v, $counts[$view], "$key tile equals the $view list");
        }
        $this->assertSame(1, $counts['failed']);
    }

    public function testStatCardIsCommercialGrade(): void
    {
        $this->seedData();
        $html = $this->renderTile('failed');
        $this->assertStringContainsString('data-nu-drill="allpest_records"', $html);
        $this->assertStringContainsString('data-nu-params="view=failed"', $html);
        $this->assertStringContainsString('nu-wg-stat-cta', $html, 'a visible call to action');
        $this->assertStringContainsString('All clear', $html, 'zero failures reads as good news');
        $money = $this->renderTile('invoices_unposted');
        $this->assertStringContainsString('FJD', $money, 'money tiles carry the currency');
        $pct = $this->renderTile('pass_rate');
        $this->assertStringContainsString('%', $pct);
        $kg = $this->renderTile('mb_used');
        $this->assertStringContainsString('kg', $kg);
    }

    public function testDeltaVersusThePreviousPeriod(): void
    {
        $def = NuWidgetRegistry::get('stat');
        $r = static fn (string $cur, string $prev, array $x = []) => ($def['render'])([], ['sql' => "SELECT $cur AS value", 'prev_sql' => "SELECT $prev AS value"] + $x, ['db' => null, 'userId' => 'u', 'role' => 'r']);
        $this->db->exec('SELECT 1');
        $GLOBALS['__d'] = 1;
        $up = ($def['render'])([], ['sql' => 'SELECT 12 AS value', 'prev_sql' => 'SELECT 10 AS value'], ['db' => $this->db, 'userId' => 'u', 'role' => 'r']);
        $this->assertStringContainsString('20%', $up);
        $this->assertStringContainsString('is-up', $up);
        $dnBad = ($def['render'])([], ['sql' => 'SELECT 5 AS value', 'prev_sql' => 'SELECT 10 AS value'], ['db' => $this->db, 'userId' => 'u', 'role' => 'r']);
        $this->assertStringContainsString('50%', $dnBad);
        $this->assertStringContainsString('is-down', $dnBad);
        $failUp = ($def['render'])([], ['sql' => 'SELECT 4 AS value', 'prev_sql' => 'SELECT 2 AS value', 'good_when' => 'down'], ['db' => $this->db, 'userId' => 'u', 'role' => 'r']);
        $this->assertStringContainsString('is-bad', $failUp, 'more failures is bad');
        $none = ($def['render'])([], ['sql' => 'SELECT 3 AS value', 'prev_sql' => 'SELECT 0 AS value'], ['db' => $this->db, 'userId' => 'u', 'role' => 'r']);
        $this->assertStringContainsString('New', $none);
        $this->assertStringNotContainsString('INF', $none);
    }

    public function testProvisionUpgradesUntouchedTilesButNeverADevelopersEdit(): void
    {
        ApDashboard::provision($this->db, 1);
        // an old install: the failed tile has the original query and no link; the open tile was edited by a developer
        $old = json_encode(['sql' => $this->tile('failed')['config']['sql'], 'color' => 'success', 'warn_at' => 1, 'error_at' => 5]);
        $this->db->update('nu_dashboard_widgets', ['widget_config' => $old], "widget_key = 'allpest.failed' AND widget_role = 'ap_admin'");
        $this->db->exec("UPDATE nu_dashboard_widgets SET widget_config = '{\"sql\":\"SELECT 7 AS value\"}' WHERE widget_key = 'allpest.rofs_open' AND widget_role = 'ap_admin'");
        ApDashboard::provision($this->db, 1);
        $cfg = json_decode($this->db->fetchOne("SELECT widget_config FROM nu_dashboard_widgets WHERE widget_key = 'allpest.failed' AND widget_role = 'ap_admin'")['widget_config'], true);
        $this->assertSame('allpest_records', $cfg['link_module'] ?? null);
        $this->assertSame('view=failed', $cfg['link_params'] ?? null);
        $this->assertSame(5, $cfg['error_at'], "the developer's own threshold is kept");
        $dev = json_decode($this->db->fetchOne("SELECT widget_config FROM nu_dashboard_widgets WHERE widget_key = 'allpest.rofs_open' AND widget_role = 'ap_admin'")['widget_config'], true);
        $this->assertSame('SELECT 7 AS value', $dev['sql'], 'a changed query is a developer edit and is left alone');
        $this->assertFalse(isset($dev['link_module']));
    }

    public function testDrillOpensModulesBeforeFallingBackToFormBrowsing(): void
    {
        $js = (string)file_get_contents(dirname(__DIR__, 3) . '/assets/js/nu-widgets.js');
        $this->assertTrue(strpos($js, "NuApp.loadModule(code)") < strpos($js, "NuApp._browseInline(code)"), 'a module code such as allpest_records is not a form');
        $this->assertTrue(str_contains($js, 'NuDrillParams'));
    }

    public function testPagesUseTheFullWidthAndTheHeaderToolsSitRight(): void
    {
        $root = dirname(__DIR__, 3);
        $ap = (string)file_get_contents($root . '/assets/css/allpest-studio.css');
        $this->assertFalse(str_contains(explode("\n", $ap)[1], 'max-width:1000px'), 'All Pest pages are not capped at 1000px');
        $this->assertTrue(str_contains((string)file_get_contents($root . '/assets/css/nubuilder-next.css'), 'align-items: center; margin-left: auto; }'), 'search, theme and user menu are pushed to the right');
    }
}
