<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock', 'ApCountryList', 'ApLookups',
          'ApStandards', 'ApDose', 'ApReadings', 'ApTemperature', 'ApResult', 'ApTreatments', 'ApRof'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** ROF sections open in modals and stay editable until sign-off; the technician can correct container lines on their own record. */
final class ApRofModalTest extends TestCase
{
    private ApTestDb $db;
    private string $tid;
    private string $mine;
    private string $other;

    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApRequests::setMailer(function (): void {});
        ApTreatments::setAuditor(function (): void {});
        $tech = ApTechnicians::create(['full_name' => 'T One', 'registration_no' => 'R1', 'registration_expiry' => '2099-12-31']);
        $officer = ApTechnicians::addOfficer('J Naidu', 'Biosecurity Officer');
        $sched = ApSchedules::save(['name' => 'General 48', 'treatment_type' => 'general', 'dose_rate' => 48, 'exposure_hours' => 24, 'min_temp_c' => 21, 'compensation_allowed' => 1, 'topups_allowed' => 1]);
        $make = function (string $no) use ($tech, $officer, $sched): array {
            $r = ApRequests::submitPublic(['customer_name' => 'PT', 'customer_email' => 'b@example.com', 'site_address' => 'Wharf', 'client_token' => bin2hex(random_bytes(5)),
                'consignments' => [['container_no' => $no, 'commodity' => 'Logs', 'stated_volume_m3' => '33.2']]], [], '203.0.113.' . random_int(1, 250));
            ApRequests::confirm($r['request_id'], [], 'a');
            $cid = (string)$this->db->fetchOne('SELECT id FROM ap_consignments WHERE request_id = ?', [$r['request_id']])['id'];
            $tid = ApRequests::createTreatment($r['request_id'], [$cid], ['scheduled_start' => '2026-12-10 06:00:00', 'site_lat' => -17.6, 'site_lng' => 177.45, 'technician_id' => $tech, 'officer_id' => $officer,
                'schedule_id' => $sched, 'rof_type' => 'general', 'enclosure_type' => 'container', 'fumigation_type' => 'ambient']);
            return [$tid, $cid];
        };
        [$this->tid, $this->mine] = $make('MSKU0000001');
        [, $this->other] = $make('TCLU7654321');
    }

    public function testDocumentGivesTheModalEverythingItEdits(): void
    {
        $c = ApRof::document($this->tid)['B']['containers'][0];
        foreach (['consignment_id', 'container_no', 'seal_no', 'commodity', 'origin', 'destination', 'quantity', 'movement', 'purpose', 'stated_volume_m3', 'port_of_loading'] as $k) {
            $this->assertTrue(array_key_exists($k, $c), "container line has $k");
        }
        $this->assertSame($this->mine, $c['consignment_id']);
    }

    public function testTechnicianEditsAContainerLineOfTheirOwnRecord(): void
    {
        ApRof::saveContainer($this->tid, $this->mine, ['commodity' => 'Sawn timber', 'origin' => 'Fiji', 'movement' => 'export', 'purpose' => 'commercial', 'stated_volume_m3' => '30'], 'u1');
        $c = ApRof::document($this->tid)['B']['containers'][0];
        $this->assertSame('Sawn timber', $c['commodity']);
        $this->assertSame('export', $c['movement']);
        $this->assertEquals(30.0, (float)$c['stated_volume_m3']);
    }

    public function testACrossRecordEditIsRefused(): void
    {
        $threw = false;
        try { ApRof::saveContainer($this->tid, $this->other, ['commodity' => 'Hacked'], 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'a container of another record cannot be edited through this one');
        $this->assertSame('Logs', $this->db->fetchOne('SELECT commodity FROM ap_consignments WHERE id = ?', [$this->other])['commodity']);
    }

    public function testAContainerLineIsReadOnlyOnceSigned(): void
    {
        $this->db->update('ap_treatments', ['locked_at' => '2026-12-11 10:00:00'], 'id = ?', [$this->tid]);
        $threw = false;
        try { ApRof::saveContainer($this->tid, $this->mine, ['commodity' => 'Late change'], 'u1'); } catch (ApLockedException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testSectionsOpenInModalsAndAreReadOnlyWhenLocked(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['data-edit="B"', 'data-edit="C"', 'data-edit="D"', 'ApModal.open', 'apLoadModal', "action: 'container'"] as $needle) { $this->assertTrue(str_contains($s, $needle), "record screen has $needle"); }
        $this->assertTrue(!str_contains($s, 'id="saveDet"') && !str_contains($s, 'id="addTemp"'), 'no inline save buttons any more');
        $this->assertTrue(str_contains($s, '!dis') || str_contains($s, 'if (dis)'), 'Edit buttons are only offered while unlocked');
        $api = $this->src('api/allpest/rof.php');
        $this->assertTrue(str_contains($api, "case 'container'") && str_contains($api, 'ApRof::saveContainer'));
    }

    public function testCountryFieldsOfTheModalComeFromTheCountryList(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertTrue(str_contains($s, 'lookups_public.php') && str_contains($s, 'countrySelect'), 'country dropdown is fed from the list');
    }

    public function testEditButtonsAreWiredInsideRenderAndNoStaleCodeRemains(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $a = strpos($s, 'function render()'); $b = strpos($s, 'function openEditor');
        $seg = substr($s, $a, $b - $a);
        $this->assertTrue(str_contains($seg, "querySelectorAll('[data-edit]')"), 'handlers are attached inside render()');
        $this->assertTrue(substr_count($seg, "$('doc').innerHTML = h") === 1, 'render writes the page once');
        $this->assertTrue(!str_contains($s, 'saveDetails') && !str_contains($s, 'saveDet'), 'old inline save code is gone');
        $this->assertTrue(substr_count($s, 'function radio') === 1, 'one radio helper');
    }

    public function testSavedReadingsOpenInAReadOnlyModalOnTheRecord(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertTrue(str_contains($s, 'data-view=') && str_contains($s, 'function viewReading') && str_contains($s, 'readOnly: true'), 'reading sets have a View button opening a read-only modal');
    }

    public function testAddReadingModalOnTheRecordHasNoContainerColumnEquilibriumOnlyAtStartAndTlvOnlyAtEnd(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['data-edit="R"', 'data-edit="T"', 'function addReading', 'function addTlv', 'Add concentration reading', 'Add TLV reading', 'Type of reading', 'Time of reading'] as $n) { $this->assertTrue(str_contains($s, $n), "record screen has $n"); }
        $a = strpos($s, 'Section D: Concentration'); $b = strpos($s, 'Temperature readings (');
        $d = substr($s, $a, $b - $a);
        $this->assertTrue(!str_contains($d, '<th>Container</th>'), 'no container column in the monitoring table');
        $this->assertTrue(str_contains($d, "s.stage === 'start_point'"), 'equilibrium is shown for the start point only');
        $this->assertTrue(str_contains($d, 'showTlv'), 'TLV row only once ventilation has begun');
        $this->assertTrue(str_contains($s, "val('m_stage') !== 'start_point'"), 'equilibrium field only for the start reading');
        $this->assertTrue(str_contains($s, "d.status === 'ventilating'"), 'TLV entry only at the end (ventilating)');
    }

    public function testSectionCIsTheOnePlaceForTheCheckInputsAndSectionBHasNoVolume(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $a = strpos($s, 'function editB'); $b = strpos($s, 'function editC'); $bb = substr($s, $a, $b - $a);
        $this->assertTrue(!str_contains($bb, 'stated_volume_m3'), 'Section B no longer carries the stated volume');
        $c = substr($s, $b, strpos($s, 'function tpost') - $b);
        foreach (["action: 'precheck'", 'm_inc', 'm_chl', 'm_eq', 'm_fc', 'm_sv', 'm_h', 'Save and calculate', 'm_suitable', 'm_heaters'] as $n) { $this->assertTrue(str_contains($c, $n), "Section C modal has $n"); }
        foreach (['eqCard', 'make_model', 'serial_no', 'location', 'last_calibrated_on', 'next_audit_due', 'S/N', 'ap-eq'] as $n) { $this->assertTrue(str_contains($c . $this->src('assets/css/allpest-studio.css'), $n), "Section C equipment list shows $n"); }
        $w = $this->src('assets/js/allpest/rof.js');
        $this->assertTrue(!str_contains($w, "action: 'precheck'") && str_contains($w, 'goC'), 'the workspace no longer collects the check inputs');
        $this->assertTrue(!str_contains($s . $w, 'locked_calc') , 'no lock mode added');
    }

    public function testSectionCHeaderHasDosageAndConcentrationReadingButtonsWithAnEditableCalculatedStandard(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $a = strpos($s, 'Section C: Fumigation details'); $hdr = substr($s, $a, 900);
        $this->assertTrue(str_contains($hdr, 'EDIT_ATTR.P') && str_contains($hdr, 'Gas applied') && !str_contains($hdr, 'EDIT_ATTR.R') && !str_contains($hdr, "prechecked' ?"), 'Section C header has the applied-amount button and not the reading button');
        $dp = strpos($s, 'Section D: Concentration'); $d = substr($s, $dp - 900, 1000);
        $this->assertTrue(str_contains($d, 'EDIT_ATTR.R') && str_contains($d, 'Add concentration reading'), 'the reading button is in Section D');
        $this->assertTrue(str_contains($s, "lbl('Time applied'"), 'applied time is shown in Section C');
        foreach (['function addDose', "action: 'applied'", 'm_std', 'dirty', 'reckoner.php', '&at=', 'm_reset', 'Lowest reading'] as $n) { $this->assertTrue(str_contains($s, $n), "modal has $n"); }
        $q = $this->src('assets/js/allpest/queue.js');
        $this->assertTrue(str_contains($q, "append('standard'"), 'an edited standard is sent with the reading');
        $api = $this->src('api/allpest/treatments.php');
        $this->assertTrue(str_contains($api, "_POST['standard']") && str_contains($api, "_GET['at']"), 'API takes the standard and the reading time');
    }

    public function testSectionsCanBeMinimisedGasAppliedWordingAndMidEndPointChoices(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertTrue(substr_count($s, 'data-fold') >= 4 && str_contains($s, 'FOLDED'), 'every section header has a minimise control');
        $this->assertTrue(str_contains($this->src('assets/css/allpest-studio.css'), 'ap-folded'), 'folded sections are hidden by css');
        $this->assertTrue(str_contains($s, '>Gas applied</button>') && !str_contains($s, 'Methyl bromide applied'), 'button reads Gas applied');
        $this->assertTrue(str_contains($s, "['exposure', 'Midpoint']") && str_contains($s, "['end_exposure', 'End Point']"), 'mid point and end point can be chosen');
        $this->assertTrue(str_contains($s, "val('m_stage') !== 'start_point'"), 'equilibrium only for the start point');
    }

    public function testDateTimeColumnSitsBetweenStandardAndInitialsAndEndPointRuleIsShown(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertTrue(str_contains($s, '<th>Stage</th><th>Locations (as taken)</th><th>Equilibrium %</th><th>Standard (g/m3)</th><th>Date and time</th><th>Initials</th>'), 'column order');
        foreach (['exposure_end_at', 'function endAllowed', 'm_rule', 'cannot be taken before'] as $n) { $this->assertTrue(str_contains($s, $n), "end point rule: $n"); }
    }

    public function testEndPointAlertAndTopUpVerdictAreShown(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['not permitted at this hour', 'whenD(', 'function topUpNote', 'TOP-UP IS PERMITTED', 'FAILED fumigation'] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
        $this->assertFalse(str_contains($s, 'when(e.toISOString())'), 'no double Z date');
    }

    public function testExtensionRuleIsShown(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['extended by 4 hours', 'still below the initial end point standard', 'end_standard'] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
    }

    public function testFailedStatusAndTopUpKgAreShown(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['r.failed', 'function topKg', 'Top-up amount: ', "['failed', 'Failed']"] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
    }

    public function testBottomButtonsOpenModalsAndTopUpIsRecordedFromTheReadingModal(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['function startVent', 'function closeTreatment', "V: 'data-edit=\"V\"'", "X: 'data-edit=\"X\"'", 'id="m_tu"', "action: 'topup'", 'Record the top-up now'] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
        $this->assertFalse(str_contains($s, 'Record dosing, readings, top-up and TLV'), 'the bottom button no longer sends the technician to the workspace');
    }

    public function testSigningButtonsOpenModals(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['function signFumigator', 'function signOfficer', 'fumigator_sign', 'officer_sign', 'apLoadSignPad', "d.status !== 'closed' ? ''"] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
    }

    public function testStageTitlesAndResultBadges(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (["start_point: 'Start Point'", "exposure: 'Midpoint'", "end_exposure: 'End Point'", 'function resBadge', "'eq-ok'", "'eq-bad'", 'stageName(s.stage)'] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
    }

    public function testSigningTimesShownAutomaticallyAndLayoutIsTouchFriendly(): void
    {
        $s = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['recorded automatically', 'Awaiting signature', 'ap-actions'] as $n) { $this->assertTrue(str_contains($s, $n), $n); }
        $css = $this->src('assets/css/allpest-studio.css');
        foreach (['.ap-scope .rof table .ap-btn', '@media (max-width:820px)', '@media (max-width:560px)', '.ap-actions'] as $n) { $this->assertTrue(str_contains($css, $n), $n); }
    }
}
