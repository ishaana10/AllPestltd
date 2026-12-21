<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
require_once dirname(__DIR__, 3) . '/core/SecurityGate.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApAccess', 'ApSettings', 'ApErpxClient', 'ApInvoices', 'ApTechnicians', 'ApTreatments'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

final class ApAccessTest extends TestCase
{
    private ApTestDb $db;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->db->exec('CREATE TABLE nu_users (usr_id TEXT PRIMARY KEY, usr_role TEXT, usr_active INTEGER DEFAULT 1)');
        $this->db->exec('CREATE TABLE nu_roles (role_id INTEGER PRIMARY KEY AUTOINCREMENT, role_code TEXT UNIQUE, role_name TEXT, role_description TEXT DEFAULT "", role_active INTEGER DEFAULT 1, role_is_system INTEGER DEFAULT 0, tenant_code TEXT DEFAULT "default")');
        $this->db->exec('CREATE TABLE nu_permissions (perm_id INTEGER PRIMARY KEY AUTOINCREMENT, perm_code TEXT UNIQUE, perm_name TEXT, perm_category TEXT, perm_description TEXT)');
        $this->db->exec('CREATE TABLE nu_role_permissions (rp_id INTEGER PRIMARY KEY AUTOINCREMENT, rp_role_id INTEGER, rp_perm_id INTEGER, UNIQUE (rp_role_id, rp_perm_id))');
        $this->db->exec('CREATE TABLE nu_menus (menu_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER DEFAULT 1, menu_label TEXT, menu_type TEXT, menu_target TEXT, menu_parent_id INTEGER DEFAULT 0, menu_order INTEGER DEFAULT 0, menu_roles TEXT, menu_role_access TEXT, menu_active INTEGER DEFAULT 1, menu_icon TEXT, menu_open_mode TEXT, menu_browse_mode TEXT, menu_preview_mode TEXT, menu_default_view TEXT)');
        ApAccess::install($this->db, 1);
        foreach ([['u-tech1', 'ap_technician'], ['u-tech2', 'ap_technician'], ['u-admin', 'ap_admin'], ['u-glob', 'globeadmin'], ['u-other', 'user']] as [$id, $role]) {
            $this->db->insert('nu_users', ['usr_id' => $id, 'usr_role' => $role]);
        }
        $this->tech1 = ApId::uuid();
        $this->tech2 = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $this->tech1, 'user_id' => 'u-tech1', 'full_name' => 'One', 'created_at' => '2099-01-01 00:00:00']);
        $this->db->insert('ap_technicians', ['id' => $this->tech2, 'user_id' => 'u-tech2', 'full_name' => 'Two', 'created_at' => '2099-01-01 00:00:00']);
        $this->mine = $this->treatmentFor($this->tech1);
        $this->theirs = $this->treatmentFor($this->tech2);
    }

    private string $tech1;
    private string $tech2;
    private string $mine;
    private string $theirs;

    private function treatmentFor(string $tech): string
    {
        $r = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $r, 'reference' => 'R' . substr($r, 0, 8), 'customer_name' => 'C', 'customer_email' => 'c@x.com', 'created_at' => '2099-01-01 00:00:00']);
        $t = ApId::uuid();
        $this->db->insert('ap_treatments', ['id' => $t, 'request_id' => $r, 'technician_id' => $tech, 'created_at' => '2099-01-01 00:00:00']);
        return $t;
    }

    public function testTechnicianActsOnOwnTreatmentOnly(): void
    {
        foreach (['treatment.view', 'treatment.record', 'treatment.sign'] as $a) {
            $this->assertTrue(ApAccess::can('u-tech1', $a, $this->mine), "own $a");
            $this->assertFalse(ApAccess::can('u-tech1', $a, $this->theirs), "other $a");
        }
        $this->assertFalse(ApAccess::can('u-tech1', 'treatment.record', ApId::uuid()), 'unknown treatment');
    }

    public function testTechnicianCannotCallAdminActions(): void
    {
        foreach (['admin.stock', 'admin.technicians', 'admin.invoices', 'admin.requests', 'admin.audit_pack'] as $a) {
            $this->assertFalse(ApAccess::can('u-tech1', $a), $a);
        }
    }

    public function testAdminsCanDoEverything(): void
    {
        foreach (['u-admin', 'u-glob'] as $u) {
            $this->assertTrue(ApAccess::can($u, 'admin.stock'));
            $this->assertTrue(ApAccess::can($u, 'treatment.record', $this->theirs));
            $this->assertTrue(ApAccess::can($u, 'treatment.view', $this->mine));
        }
    }

    public function testOutsidersAndUnknownActionsAreRefused(): void
    {
        $this->assertFalse(ApAccess::can('u-other', 'treatment.view', $this->mine));
        $this->assertFalse(ApAccess::can('u-other', 'admin.stock'));
        $this->assertFalse(ApAccess::can('nobody', 'treatment.view', $this->mine));
        $this->assertFalse(ApAccess::can('', 'treatment.view'));
        $this->assertFalse(ApAccess::can('u-admin', 'something.else'));
    }

    public function testInactiveTechnicianIsRefused(): void
    {
        $this->db->update('ap_technicians', ['status' => 'inactive'], 'id = ?', [$this->tech1]);
        $this->assertFalse(ApAccess::can('u-tech1', 'treatment.record', $this->mine));
    }

    public function testTechnicianWithoutTreatmentIdMayEnterFieldApis(): void
    {
        $this->assertTrue(ApAccess::can('u-tech1', 'treatment.record'));
    }

    public function testInstallCreatesRolesPermissionsAndMenuOnceOnly(): void
    {
        ApAccess::install($this->db, 1);
        $this->assertSame(2, (int)$this->db->fetchOne("SELECT COUNT(*) AS n FROM nu_roles WHERE role_code IN ('ap_admin','ap_technician')")['n']);
        $this->assertSame(2, (int)$this->db->fetchOne("SELECT COUNT(*) AS n FROM nu_permissions WHERE perm_code IN ('allpest.admin','allpest.field')")['n']);
        $perms = fn (string $role) => array_column($this->db->fetchAll('SELECT p.perm_code FROM nu_permissions p JOIN nu_role_permissions rp ON rp.rp_perm_id = p.perm_id JOIN nu_roles r ON r.role_id = rp.rp_role_id WHERE r.role_code = ? ORDER BY 1', [$role]), 'perm_code');
        $this->assertSame(['allpest.admin', 'allpest.field'], $perms('ap_admin'));
        $this->assertSame(['allpest.field'], $perms('ap_technician'));
    }

    /** @return string[] */
    private function endpoints(): array
    {
        return array_values(array_filter(glob(dirname(__DIR__, 3) . '/api/allpest/*.php') ?: [], fn ($f) => !in_array(basename($f), ['request_public.php', 'service_public.php', 'lookups_public.php', 'verify_public.php', 'officer_public.php'], true)));
    }

    public function testEveryNonPublicEndpointSitsBehindLoginAndTheAccessCheck(): void
    {
        $this->assertGreaterThanOrEqual(10, count($this->endpoints()));
        foreach ($this->endpoints() as $f) {
            $src = (string)file_get_contents($f);
            $this->assertStringContainsString('core/module_bootstrap.php', $src, basename($f) . ' needs login');
            $this->assertStringContainsString('ApAccess::', $src, basename($f) . ' needs ApAccess');
            $this->assertTrue(strpos($src, 'module_bootstrap.php') < strpos($src, 'ApAccess::'), basename($f) . ' order');
        }
    }

    public function testStateChangingCallsWithoutTheCsrfTokenAreRefused(): void
    {
        $session = ['nu_user_id' => 'u-tech1', 'nu_csrf' => 'tok'];
        foreach ($this->endpoints() as $f) {
            $server = ['REQUEST_METHOD' => 'POST', 'SCRIPT_NAME' => '/api/allpest/' . basename($f), 'HTTP_HOST' => 'ap.test'];
            $r = NuSecurityGate::check($server, [], [], $session, []);
            $this->assertSame(403, $r['status'] ?? 0, basename($f) . ' without token');
            $this->assertNull(NuSecurityGate::check($server + ['HTTP_X_CSRF_TOKEN' => 'tok'], [], [], $session, []), basename($f) . ' with token');
        }
        $cfg = (string)file_get_contents(dirname(__DIR__, 3) . '/config.php');
        $this->assertStringNotContainsString('allpest', strtolower((string)preg_replace('/\/\/.*$/m', '', explode('csrfExemptScripts', $cfg)[1] ?? '')));
    }

    public function testTechniciansMayViewAndSendInvoicesOfTheirOwnJobsButNotEditOrPostThem(): void
    {
        $this->assertTrue(ApAccess::can('u-tech1', 'invoice.view'));
        $this->assertTrue(ApAccess::can('u-tech1', 'invoice.send'));
        $this->assertFalse(ApAccess::can('u-tech1', 'admin.invoices'), 'verify, edit and post stay with finance');
        $this->assertFalse(ApAccess::can('u-other', 'invoice.send'));
        $this->assertTrue(ApAccess::can('u-admin', 'invoice.send'));
        $req = $this->db->fetchOne('SELECT request_id FROM ap_treatments WHERE id = ?', [$this->mine])['request_id'];
        $other = $this->db->fetchOne('SELECT request_id FROM ap_treatments WHERE id = ?', [$this->theirs])['request_id'];
        $this->assertTrue(ApInvoices::visibleTo('u-tech1', $req));
        $this->assertFalse(ApInvoices::visibleTo('u-tech1', $other), "a technician does not see other technicians' customers");
        $this->assertTrue(ApInvoices::visibleTo('u-admin', $other));
    }
    // ---- a fumigation started by one technician can be finished by another ----

    private function ready(string $techId): void { $this->db->update('ap_technicians', ['status' => 'active', 'registration_expiry' => '2099-12-31'], 'id = ?', [$techId]); }

    public function testTheTechnicianInChargeCanHandTheRecordOverAndTheOtherTechnicianTakesItOn(): void
    {
        $this->ready($this->tech1); $this->ready($this->tech2);
        $events = [];
        ApTreatments::setAuditor(function (string $a, string $id, array $d) use (&$events): void { $events[] = [$a, $d]; });
        $this->assertFalse(ApAccess::can('u-tech2', 'treatment.record', $this->mine));
        ApTreatments::handOver($this->mine, $this->tech2, 'u-tech1');
        $this->assertTrue(ApAccess::can('u-tech2', 'treatment.record', $this->mine), 'the second technician can now record and close it');
        $this->assertFalse(ApAccess::can('u-tech1', 'treatment.record', $this->mine), 'the first no longer edits it');
        $this->assertSame('treatment.handover', $events[0][0]);
        $this->assertSame($this->tech1, $events[0][1]['from']);
        $this->assertSame($this->tech2, $events[0][1]['to']);
        $this->assertSame('u-tech1', $events[0][1]['by']);
        $req = $this->db->fetchOne('SELECT request_id FROM ap_treatments WHERE id = ?', [$this->mine])['request_id'];
        $this->assertTrue(ApInvoices::visibleTo('u-tech2', $req), 'and the invoice of the job');
        $this->assertFalse(ApInvoices::visibleTo('u-tech1', $req));
        ApTreatments::setAuditor(null);
    }

    public function testFinanceCanReassignAndOnlyTheTechnicianInChargeOrFinanceMayHandOver(): void
    {
        $this->ready($this->tech1); $this->ready($this->tech2);
        try { ApTreatments::handOver($this->mine, $this->tech2, 'u-tech2'); $this->assertTrue(false, 'someone else may not take it'); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), 'in charge'), $e->getMessage()); }
        try { ApTreatments::handOver($this->mine, $this->tech2, 'u-other'); $this->assertTrue(false); } catch (InvalidArgumentException $e) { $this->assertTrue(true); }
        ApTreatments::handOver($this->mine, $this->tech2, 'u-admin');
        $this->assertTrue(ApAccess::can('u-tech2', 'treatment.record', $this->mine));
    }

    public function testHandOverNeedsAnActiveRegisteredTechnicianAnOpenRecordAndADifferentPerson(): void
    {
        $this->ready($this->tech1);
        foreach ([[$this->tech2, 'registration'], [$this->tech1, 'different'], ['no-such-tech', 'not found']] as [$to, $why]) {
            try { ApTreatments::handOver($this->mine, $to, 'u-tech1'); $this->assertTrue(false, $why); } catch (InvalidArgumentException $e) { $this->assertTrue(true); }
        }
        $this->ready($this->tech2);
        $this->db->update('ap_treatments', ['locked_at' => '2099-01-02 00:00:00'], 'id = ?', [$this->mine]);
        try { ApTreatments::handOver($this->mine, $this->tech2, 'u-tech1'); $this->assertTrue(false, 'locked'); } catch (ApLockedException $e) { $this->assertTrue(true); }
        $this->assertTrue(ApAccess::can('u-tech1', 'treatment.record', $this->mine), 'nothing moved');
    }

    public function testTheHandoverIsOnTheRecordScreenAndTechniciansCanListWhoToHandTo(): void
    {
        $root = dirname(__DIR__, 3);
        $api = (string)file_get_contents($root . '/api/allpest/treatments.php');
        $this->assertTrue(str_contains($api, "'handover'") && str_contains($api, 'handOver('), 'POST action handover');
        $this->assertTrue(str_contains($api, "['handover_list']") || str_contains($api, "handover_list"), 'a technician can list the technicians to hand to');
        $ui = (string)file_get_contents($root . '/modules/allpest_work/allpest_work.php') . (string)file_get_contents($root . '/assets/js/allpest/rof.js');
        $this->assertTrue(str_contains($ui, 'Hand over'), 'a Hand over button');
    }
}
