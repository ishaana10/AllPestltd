<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock', 'ApCountryList', 'ApLookups',
          'ApStandards', 'ApDose', 'ApReadings', 'ApTemperature', 'ApResult', 'ApTreatments', 'ApRof'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** The record list scales: server-side search, status filter and paging; a new fumigation starts from a button, in a modal. */
final class ApRofListTest extends TestCase
{
    private ApTestDb $db;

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
        foreach ([['Pacific Traders', 'MSKU0000001', '2026-12-01'], ['Island Timber', 'TCLU7654321', '2026-12-02'], ['Pacific Fruit', 'MSKU0000013', '2026-12-03']] as $i => [$name, $no, $day]) {
            $r = ApRequests::submitPublic(['customer_name' => $name, 'customer_email' => 'b@example.com', 'site_address' => 'Wharf ' . $i, 'client_token' => bin2hex(random_bytes(5)),
                'consignments' => [['container_no' => $no, 'commodity' => 'Logs', 'stated_volume_m3' => '33.2']]], [], '203.0.113.' . (10 + $i));
            ApRequests::confirm($r['request_id'], [], 'a');
            $cid = (string)$this->db->fetchOne('SELECT id FROM ap_consignments WHERE request_id = ?', [$r['request_id']])['id'];
            ApRequests::createTreatment($r['request_id'], [$cid], ['scheduled_start' => $day . ' 06:00:00', 'site_lat' => -17.6, 'site_lng' => 177.45, 'technician_id' => $tech, 'officer_id' => $officer,
                'schedule_id' => $sched, 'rof_type' => 'general', 'enclosure_type' => 'container', 'fumigation_type' => 'ambient']);
        }
    }

    public function testListPagesAndCountsEverything(): void
    {
        $p1 = ApRof::listRecords(true, '', '', '', 1, 2);
        $this->assertSame(3, $p1['total']);
        $this->assertCount(2, $p1['rows']);
        $this->assertSame('Pacific Fruit', $p1['rows'][0]['customer_name'], 'newest first');
        $p2 = ApRof::listRecords(true, '', '', '', 2, 2);
        $this->assertCount(1, $p2['rows']);
    }

    public function testListSearchesClientReferenceAndSite(): void
    {
        $this->assertSame(2, ApRof::listRecords(true, '', 'pacific', '', 1, 20)['total']);
        $this->assertSame(1, ApRof::listRecords(true, '', 'Wharf 1', '', 1, 20)['total']);
        $this->assertSame(0, ApRof::listRecords(true, '', 'nothing like this', '', 1, 20)['total']);
        $ref = ApRof::listRecords(true, '', '', '', 1, 1)['rows'][0]['reference'];
        $this->assertSame(1, ApRof::listRecords(true, '', $ref, '', 1, 20)['total']);
    }

    public function testListShowsAndSearchesContainerNumbers(): void
    {
        $rows = ApRof::listRecords(true, '', '', '', 1, 20)['rows'];
        $this->assertSame('MSKU0000013', $rows[0]['container_nos']);
        $this->assertSame(1, ApRof::listRecords(true, '', 'TCLU7654321', '', 1, 20)['total']);
        $this->assertTrue(str_contains((string)file_get_contents(__DIR__ . '/../../../modules/allpest_rof/allpest_rof.php'), '<th>Container no.</th>'));
    }

    public function testListFiltersByStatusAndTreatsPercentSignsLiterally(): void
    {
        $this->assertSame(3, ApRof::listRecords(true, '', '', 'planned', 1, 20)['total']);
        $this->assertSame(0, ApRof::listRecords(true, '', '', 'closed', 1, 20)['total']);
        $this->assertSame(0, ApRof::listRecords(true, '', '%', '', 1, 20)['total'], 'a percent sign is not a wildcard');
    }

    public function testNewFumigationIsStartedFromAButtonInAModal(): void
    {
        $m = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['id="newbtn"', 'New fumigation', 'id="q"', 'id="stf"', 'id="pgprev"', 'id="pgnext"', 'id="tyf"', 'id="srt"', 'id="pgsz"', 'id="chips"', 'data-pg=', 'st-closed', 'max-width:720px', 'data-l="Client"', 'list=1', "title: 'Start a new fumigation'"] as $n) { $this->assertTrue(str_contains($m, $n), "record screen has $n"); }
        $this->assertTrue(!str_contains($m, 'id="newcard"'), 'the form is no longer a card always on the page');
        $this->assertTrue(str_contains($this->src('api/allpest/treatments.php'), 'ApRof::listRecords'), 'API serves the paged list');
    }

    public function testListFiltersByTypeSortsAndCountsByStatus(): void
    {
        $this->db->exec("UPDATE ap_treatments SET rof_type = 'perishable' WHERE id = (SELECT id FROM ap_treatments ORDER BY scheduled_start LIMIT 1)");
        $this->db->exec("UPDATE ap_treatments SET status = 'closed' WHERE id = (SELECT id FROM ap_treatments ORDER BY scheduled_start DESC LIMIT 1)");
        $this->assertSame(1, ApRof::listRecords(true, '', '', '', 1, 20, 'perishable')['total']);
        $this->assertSame(2, ApRof::listRecords(true, '', '', '', 1, 20, 'general')['total']);
        $asc = ApRof::listRecords(true, '', '', '', 1, 20, '', 'start_asc')['rows'];
        $this->assertSame('2026-12-01', substr((string)$asc[0]['scheduled_start'], 0, 10));
        $byClient = array_column(ApRof::listRecords(true, '', '', '', 1, 20, '', 'client_asc')['rows'], 'customer_name');
        $sorted = $byClient; sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $byClient);
        $res = ApRof::listRecords(true, '', '', 'closed', 1, 20);
        $this->assertSame(['closed' => 1, 'planned' => 2], $res['counts'], 'counts ignore the status filter, so the chips stay whole');
        $this->assertSame(1, $res['total']);
        $this->assertArrayHasKey('technician', $res['rows'][0]);
        $this->assertSame('T One', $res['rows'][0]['technician']);
        $this->assertSame(3, ApRof::listRecords(true, '', '', '', 1, 20, '', 'bogus')['total'], 'an unknown sort falls back to newest first');
    }

    public function testListShowsCommodityAndFiltersByCountry(): void
    {
        $this->db->exec("UPDATE ap_consignments SET origin = 'Fiji', destination = 'New Zealand', commodity = 'Logs' WHERE container_no = 'MSKU0000001'");
        $this->db->exec("UPDATE ap_consignments SET origin = 'Samoa', destination = 'Australia', commodity = 'Taro' WHERE container_no = 'TCLU7654321'");
        $this->db->exec("UPDATE ap_consignments SET origin = 'Fiji', destination = 'Tonga', commodity = 'Kava' WHERE container_no = 'MSKU0000013'");
        $rows = ApRof::listRecords(true, '', '', '', 1, 20)['rows'];
        $byBox = array_column($rows, 'commodity', 'container_nos');
        $this->assertSame('Logs', $byBox['MSKU0000001']);
        $this->assertSame('Taro', $byBox['TCLU7654321']);
        $this->assertSame(2, ApRof::listRecords(true, '', '', '', 1, 20, '', '', 'Fiji')['total'], 'origin filter');
        $this->assertSame(0, ApRof::listRecords(true, '', '', '', 1, 20, '', '', 'Australia')['total'], 'Australia is only a destination');
        $this->assertSame(1, ApRof::listRecords(true, '', '', '', 1, 20, '', '', '', 'Australia')['total'], 'destination filter');
        $this->assertSame(0, ApRof::listRecords(true, '', '', '', 1, 20, '', '', '', 'Fiji')['total'], 'Fiji is only an origin');
        $this->assertSame(1, ApRof::listRecords(true, '', '', '', 1, 20, '', '', 'Fiji', 'Tonga')['total'], 'both together');
        $this->assertSame(0, ApRof::listRecords(true, '', '', '', 1, 20, '', '', 'Samoa', 'Tonga')['total']);
        $this->assertSame(3, ApRof::listRecords(true, '', '', '', 1, 20, '', '', '', '')['total'], 'no country means all');
        $this->assertSame(1, ApRof::listRecords(true, '', 'kava', '', 1, 20)['total'], 'search finds the commodity');
        $res = ApRof::listRecords(true, '', '', '', 1, 20, '', '', 'Fiji');
        $this->assertSame(['planned' => 2], $res['counts'], 'the status chips follow the country filter');
    }

    public function testListMergesCommoditiesOfOneRecordWithoutRepeats(): void
    {
        $t = (string)$this->db->fetchOne('SELECT id FROM ap_treatments ORDER BY scheduled_start LIMIT 1')['id'];
        $req = (string)$this->db->fetchOne('SELECT request_id FROM ap_treatments WHERE id = ?', [$t])['request_id'];
        $this->db->exec("UPDATE ap_consignments SET commodity = 'Logs' WHERE request_id = '$req'");
        $cid = ApId::uuid();
        $this->db->insert('ap_consignments', ['id' => $cid, 'request_id' => $req, 'container_no' => 'ZZZU1111111', 'commodity' => 'Pallets', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $t, 'consignment_id' => $cid]);
        $row = null;
        foreach (ApRof::listRecords(true, '', '', '', 1, 20)['rows'] as $r) { if ($r['id'] === $t) { $row = $r; } }
        $this->assertNotNull($row);
        $this->assertSame('Logs, Pallets', $row['commodity']);
    }

    public function testRecordScreenHasCommodityColumnAndCountryFilter(): void
    {
        $m = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['<th>Commodity</th>', 'id="cof"', 'id="cdf"', 'data-l="Commodity"', 'lookups_public.php', "'&origin='", "'&destination='"] as $n) { $this->assertTrue(str_contains($m, $n), "record screen has $n"); }
        $this->assertTrue(str_contains($this->src('api/allpest/treatments.php'), "\$_GET['origin']") && str_contains($this->src('api/allpest/treatments.php'), "\$_GET['destination']"), 'API passes both country filters');
    }

    public function testListFiltersByPlannedStartDates(): void
    {
        // the three records start on 1, 2 and 3 December 06:00 (UTC)
        $n = static fn (string $f, string $t): int => ApRof::listRecords(true, '', '', '', 1, 20, '', '', '', '', $f, $t)['total'];
        $this->assertSame(3, $n('', ''));
        $this->assertSame(2, $n('2026-12-02', ''), 'from is inclusive');
        $this->assertSame(2, $n('', '2026-12-02'), 'to takes in the whole day');
        $this->assertSame(1, $n('2026-12-02', '2026-12-02'));
        $this->assertSame(0, $n('2026-12-04', ''));
        $this->assertSame(1, $n('2026-12-02 05:00:00', '2026-12-02 07:00:00'), 'a full timestamp is used as given');
        $this->assertSame(3, $n('nonsense', 'rubbish'), 'a bad date is ignored');
        $this->assertSame(['planned' => 1], ApRof::listRecords(true, '', '', '', 1, 20, '', '', '', '', '2026-12-03', '')['counts']);
        $m = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['id="df"', 'id="dt"', "'&from='", "'&to='"] as $x) { $this->assertTrue(str_contains($m, $x), "screen has $x"); }
        $this->assertTrue(str_contains($this->src('api/allpest/treatments.php'), "\$_GET['from']"));
    }
}
