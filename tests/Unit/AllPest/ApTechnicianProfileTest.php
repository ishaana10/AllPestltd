<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApTechnicians'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Technician profiles: licence and certificate uploads with expiry, status badges, and the 30/7-day and overdue emails to the office. */
final class ApTechnicianProfileTest extends TestCase
{
    private ApTestDb $db;
    /** @var array<int,array{0:string,1:string,2:string}> */
    private array $sent = [];

    private function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->sent = [];
        ApTechnicians::setMailer(function (string $to, string $s, string $b): void { $this->sent[] = [$to, $s, $b]; });
        ApSettings::set('company_email', 'office@allpest.test');
    }

    private function tech(array $over = []): string
    {
        return ApTechnicians::save($over + ['full_name' => 'Sam Rao', 'registration_no' => 'R-1', 'registration_expiry' => '2027-09-01', 'phone' => '999', 'email' => 'sam@x.test'], null);
    }

    private function file(string $n = 'lic.pdf'): string
    {
        $id = ApId::uuid();
        $this->db->insert('ap_files', ['id' => $id, 'purpose' => 'technician_cert', 'original_name' => $n, 'stored_name' => 'x', 'mime' => 'application/pdf', 'bytes' => 10, 'sha256' => str_repeat('c', 64), 'uploader' => 'u', 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    public function testSaveCreatesAndUpdatesAndValidates(): void
    {
        $id = $this->tech();
        $row = $this->db->fetchOne('SELECT * FROM ap_technicians WHERE id = ?', [$id]);
        $this->assertSame('Sam Rao', $row['full_name']);
        $this->assertSame('sam@x.test', $row['email']);
        $this->assertSame('active', $row['status']);
        ApTechnicians::save(['full_name' => 'Sam R. Rao', 'status' => 'inactive'], $id);
        $row = $this->db->fetchOne('SELECT * FROM ap_technicians WHERE id = ?', [$id]);
        $this->assertSame('Sam R. Rao', $row['full_name']);
        $this->assertSame('inactive', $row['status']);
        $this->assertSame('R-1', $row['registration_no'], 'a field not sent is kept');
        $bad = 0;
        foreach ([['full_name' => ''], ['full_name' => 'x', 'registration_expiry' => '1/2/2027'], ['full_name' => 'x', 'status' => 'gone'], ['full_name' => 'x', 'email' => 'nope']] as $in) {
            try { ApTechnicians::save($in, null); } catch (InvalidArgumentException $e) { $bad++; }
        }
        $this->assertSame(4, $bad);
        $threw = false;
        try { ApTechnicians::save(['full_name' => 'x'], 'nope'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testDocumentsKeepKindNumberExpiryAndFile(): void
    {
        $id = $this->tech();
        $f = $this->file('licence.pdf');
        ApTechnicians::addDocument($id, $f, 'licence', 'Fumigator licence', 'L-77', '2027-03-31', 'u1');
        $d = ApTechnicians::documents($id, $this->utc('2026-12-14 00:00:00'));
        $this->assertCount(1, $d);
        $this->assertSame('licence', $d[0]['kind']);
        $this->assertSame('L-77', $d[0]['doc_no']);
        $this->assertSame('2027-03-31', $d[0]['expires_on']);
        $this->assertSame('licence.pdf', $d[0]['file_name']);
        $this->assertSame('ok', $d[0]['state']);
        $this->assertSame(1, ApTechnicians::fileCounts()[$id]);
        $bad = 0;
        foreach ([[$id, 'nope', 'licence', ''], ['nope', $f, 'licence', ''], [$id, $f, 'passport', ''], [$id, $f, 'licence', '31/03/2027']] as [$t, $ff, $k, $e]) {
            try { ApTechnicians::addDocument($t, $ff, $k, '', '', $e, 'u'); } catch (InvalidArgumentException $x) { $bad++; }
        }
        $this->assertSame(4, $bad);
        $this->assertCount(1, ApTechnicians::documents($id, $this->utc('2026-12-14 00:00:00')), 'nothing half saved');
    }

    public function testOldCertificateTableRowsStillShowWithoutAKind(): void
    {
        $id = $this->tech();
        $f = $this->file();
        ApTechnicians::attachFile($id, $f, 'Old upload');
        $d = ApTechnicians::documents($id, $this->utc('2026-12-14 00:00:00'));
        $this->assertCount(1, $d);
        $this->assertSame('other', $d[0]['kind']);
        $this->assertSame('Old upload', $d[0]['label']);
    }

    public function testStatusIsTheWorstOfRegistrationAndLatestDocumentPerKind(): void
    {
        $now = $this->utc('2026-12-14 03:00:00');
        $by = static fn (array $items) => array_column($items, null, 'full_name');
        $a = $this->tech(['full_name' => 'A', 'registration_expiry' => '2027-09-01']);
        $b = $this->tech(['full_name' => 'B', 'registration_expiry' => '2026-12-30']);
        $c = $this->tech(['full_name' => 'C', 'registration_expiry' => '2026-11-01']);
        $d = $this->tech(['full_name' => 'D', 'registration_expiry' => '']);
        $e = $this->tech(['full_name' => 'E', 'registration_expiry' => '2027-09-01', 'status' => 'inactive']);
        $g = $this->tech(['full_name' => 'G', 'registration_expiry' => '2027-09-01']);
        ApTechnicians::addDocument($g, $this->file(), 'licence', '', '', '2026-12-01', 'u');
        $h = $this->tech(['full_name' => 'H', 'registration_expiry' => '2027-09-01']);
        ApTechnicians::addDocument($h, $this->file(), 'licence', '', '', '2026-12-01', 'u');
        ApTechnicians::addDocument($h, $this->file(), 'licence', '', '', '2027-12-01', 'u');
        $v = ApTechnicians::view($now);
        $x = $by($v['items']);
        $this->assertSame('ok', $x['A']['state']);
        $this->assertSame('due_soon', $x['B']['state']);
        $this->assertSame(16, $x['B']['days']);
        $this->assertSame('expired', $x['C']['state']);
        $this->assertSame('no_date', $x['D']['state'], 'no registration expiry: cannot sign');
        $this->assertSame('out', $x['E']['state']);
        $this->assertSame('expired', $x['G']['state']);
        $this->assertSame('licence', $x['G']['reason']);
        $this->assertSame('ok', $x['H']['state'], 'a renewed licence replaces the old one');
        $this->assertSame(['ok' => 2, 'due_soon' => 1, 'expired' => 2, 'no_date' => 1, 'out' => 1], array_intersect_key($v['counts'], array_flip(['ok', 'due_soon', 'expired', 'no_date', 'out'])));
        $this->assertSame(4, $v['attention'], 'due soon, expired and no date');
        $this->assertSame('C', $v['items'][0]['full_name'] === 'C' || $v['items'][0]['full_name'] === 'G' ? 'C' : 'x');
    }

    public function testAZeroDateFromTheOldFormMeansNoDate(): void
    {
        $id = $this->tech(['full_name' => 'Zed']);
        $this->db->exec("UPDATE ap_technicians SET registration_expiry = '0000-00-00' WHERE id = '$id'");
        $x = array_column(ApTechnicians::view($this->utc('2026-12-14 00:00:00'))['items'], null, 'full_name')['Zed'];
        $this->assertSame('no_date', $x['state'], 'not "expired in the year 0"');
        $this->assertNull($x['registration_expiry']);
        $this->assertSame(0, ApTechnicians::checkAlerts($this->utc('2026-12-14 00:00:00')));
    }

    public function testOfficeIsWarnedAMonthAWeekAndAfter(): void
    {
        $id = $this->tech(['registration_expiry' => '2027-09-01']);
        ApTechnicians::addDocument($id, $this->file(), 'licence', '', 'L-1', '2027-01-15', 'u');
        $this->assertSame(0, ApTechnicians::checkAlerts($this->utc('2026-12-10 00:00:00')));
        $this->assertSame(1, ApTechnicians::checkAlerts($this->utc('2026-12-16 00:00:00')));
        $this->assertSame('office@allpest.test', $this->sent[0][0]);
        $this->assertTrue(str_contains($this->sent[0][2], 'Sam Rao') && str_contains($this->sent[0][2], 'icence') && str_contains($this->sent[0][2], '2027-01-15'));
        $this->assertSame(0, ApTechnicians::checkAlerts($this->utc('2026-12-30 00:00:00')));
        $this->assertSame(1, ApTechnicians::checkAlerts($this->utc('2027-01-09 00:00:00')));
        $this->assertSame(1, ApTechnicians::checkAlerts($this->utc('2027-01-16 00:00:00')));
        $this->assertTrue(str_contains($this->sent[2][2], 'expired'));
        ApTechnicians::addDocument($id, $this->file(), 'licence', '', 'L-2', '2028-01-15', 'u');
        $this->assertSame(0, ApTechnicians::checkAlerts($this->utc('2027-01-20 00:00:00')), 'renewed: quiet');
    }

    public function testRegistrationExpiryIsWatchedInactiveSkippedAndMailRetried(): void
    {
        $this->tech(['full_name' => 'A', 'registration_expiry' => '2026-12-20']);
        $this->tech(['full_name' => 'Gone', 'registration_expiry' => '2026-12-20', 'status' => 'inactive']);
        ApSettings::set('company_email', '');
        $now = $this->utc('2026-12-14 00:00:00');
        $this->assertSame(0, ApTechnicians::checkAlerts($now), 'no address');
        ApSettings::set('staff_email', 'staff@allpest.test');
        ApTechnicians::setMailer(function (): void { throw new RuntimeException('down'); });
        $this->assertSame(0, ApTechnicians::checkAlerts($now));
        ApTechnicians::setMailer(function (string $to, string $s, string $b): void { $this->sent[] = [$to, $s, $b]; });
        $this->assertSame(1, ApTechnicians::checkAlerts($now));
        $this->assertSame('staff@allpest.test', $this->sent[0][0]);
        $this->assertTrue(str_contains($this->sent[0][2], 'A') && str_contains($this->sent[0][2], 'egistration') && !str_contains($this->sent[0][2], 'Gone'));
    }

    public function testApiScreenMenuAndWorkerAreWired(): void
    {
        $api = $this->src('api/allpest/technicians.php');
        foreach (["\$_GET['view']", "\$_GET['documents']", "case 'save'", "case 'add_document'", 'ApTechnicians::save', 'ApTechnicians::addDocument'] as $n) { $this->assertTrue(str_contains($api, $n), "api $n"); }
        $m = $this->src('modules/allpest_technicians/allpest_technicians.php');
        foreach (['id="tc-list"', 'id="tc-chips"', 'role="alert"', 'data-act="docs"', 'data-act="edit"', 'type="file"', "'technician_cert'", 'NuViewer.openList', '&dl=1', 'Licence', 'Certificate', 'id="hbadge"'] as $n) { $this->assertTrue(str_contains($m, $n), "screen $n"); }
        $this->assertTrue(str_contains($this->src('core/allpest/ApForms.php'), "'allpest_technicians' =>"));
        $this->assertTrue(str_contains($this->src('assets/js/nubuilder-next.js'), "'allpest_technicians'"));
        $this->assertTrue(str_contains($this->src('cron/allpest_worker.php'), 'ApTechnicians::checkAlerts'));
    }
}
