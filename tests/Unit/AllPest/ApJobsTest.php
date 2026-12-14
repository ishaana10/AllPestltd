<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog', 'ApInvoices', 'ApUploads', 'ApStock', 'ApJobs', 'ApJobCert'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** Spraying, misting and fogging: a technician makes the job themselves (no portal request), does it, and the invoice is raised on completion. */
final class ApJobsTest extends TestCase
{
    private ApTestDb $db;
    private string $tech;
    private array $calls = [];
    private array $sent = [];
    private int $invNo = 0;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->calls = []; $this->sent = []; $this->invNo = 0;
        $this->db->exec('CREATE TABLE nu_users (usr_id TEXT PRIMARY KEY, usr_role TEXT, usr_active INTEGER DEFAULT 1)');
        $this->db->exec('CREATE TABLE nu_roles (role_id INTEGER PRIMARY KEY AUTOINCREMENT, role_code TEXT UNIQUE, role_name TEXT, role_description TEXT DEFAULT "", role_active INTEGER DEFAULT 1, role_is_system INTEGER DEFAULT 0, tenant_code TEXT DEFAULT "default")');
        $this->db->exec('CREATE TABLE nu_permissions (perm_id INTEGER PRIMARY KEY AUTOINCREMENT, perm_code TEXT UNIQUE, perm_name TEXT, perm_category TEXT, perm_description TEXT)');
        $this->db->exec('CREATE TABLE nu_role_permissions (rp_id INTEGER PRIMARY KEY AUTOINCREMENT, rp_role_id INTEGER, rp_perm_id INTEGER, UNIQUE (rp_role_id, rp_perm_id))');
        $this->db->exec('CREATE TABLE nu_menus (menu_id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER DEFAULT 1, menu_label TEXT, menu_type TEXT, menu_target TEXT, menu_parent_id INTEGER DEFAULT 0, menu_order INTEGER DEFAULT 0, menu_roles TEXT, menu_role_access TEXT, menu_active INTEGER DEFAULT 1, menu_icon TEXT, menu_open_mode TEXT, menu_browse_mode TEXT, menu_preview_mode TEXT, menu_default_view TEXT)');
        ApAccess::install($this->db, 1);
        foreach ([['u-tech', 'ap_technician'], ['u-other', 'ap_technician'], ['admin', 'ap_admin']] as [$id, $role]) { $this->db->insert('nu_users', ['usr_id' => $id, 'usr_role' => $role]); }
        $this->tech = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $this->tech, 'user_id' => 'u-tech', 'full_name' => 'Demo Technician', 'status' => 'active']);
        foreach (['erpx.base_url' => 'https://erp.test', 'erpx.api_key' => 'k', 'erpx.product.spraying' => 'PEST-SPRAY', 'erpx.product.misting' => 'PEST-MIST', 'erpx.product.fogging' => 'PEST-FOG', 'erpx.product.spraying_20ft' => 'PEST-SPRAY-20FT', 'erpx.product.spraying_40ft' => 'PEST-SPRAY-40FT', 'erpx.tax_rate' => '12.5', 'invoice.mode' => 'reviewed'] as $k => $v) { ApSettings::set($k, $v); }
        ApInvoices::setClock(fn () => new DateTimeImmutable('2099-01-05 00:00:00', new DateTimeZone('UTC')));
        ApInvoices::setMailer(function (string $to, string $subject, string $body, array $att): void { $this->sent[] = compact('to', 'subject', 'att'); });
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', function (string $m, string $u, array $h, ?string $b): array {
            $this->calls[] = compact('m', 'u', 'b');
            if (str_contains($u, 'products.php')) {
                $prices = ['PEST-SPRAY' => '2.00', 'PEST-MIST' => '3.50', 'PEST-FOG' => '4.00', 'PEST-SPRAY-20FT' => '60.00', 'PEST-SPRAY-40FT' => '100.00'];
                parse_str((string)parse_url($u, PHP_URL_QUERY), $q);
                $c = (string)($q['code'] ?? '');
                return ['status' => 200, 'body' => json_encode(['status' => 'success', 'data' => isset($prices[$c]) ? [['product_code' => $c, 'selling_price' => $prices[$c]]] : []])];
            }
            if (str_contains($u, 'parties.php')) { return ['status' => 201, 'body' => json_encode(['status' => 'success', 'id' => 9, 'party_code' => 'C9', 'created' => true])]; }
            if ($m === 'POST') { $this->invNo++; return ['status' => 201, 'body' => json_encode(['status' => 'success', 'invoice_id' => 500 + $this->invNo, 'invoice_no' => 'INV-' . $this->invNo])]; }
            return ['status' => 200, 'body' => '{}'];
        }));
    }

    private function job(array $over = []): array
    {
        return ApJobs::create($over + ['service' => 'spraying', 'customer_name' => 'Hotel Lagoon', 'customer_email' => 'Accounts@Lagoon.fj', 'site_address' => '12 Beach Rd, Nadi', 'qty' => '150', 'unit' => 'm2',
            'target_pests' => 'cockroaches, ants', 'chemical' => 'Cypermethrin 10%', 'chemical_qty' => '1.5', 'chemical_unit' => 'l', 'dilution' => '1:50'], 'u-tech');
    }

    public function testTechnicianCreatesAJobWithoutAPortalRequest(): void
    {
        $j = $this->job();
        $req = $this->db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$j['request_id']]);
        $this->assertSame('spraying', $req['job_type']);
        $this->assertSame('in_progress', $req['status']);
        $this->assertSame('accounts@lagoon.fj', $req['customer_email']);
        $this->assertStringStartsWith('AP-', $req['reference']);
        $d = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame($this->tech, $d['technician_id']);
        $this->assertSame('cockroaches, ants', $d['target_pests']);
        $this->assertSame('1:50', $d['dilution']);
        $this->assertSame('open', $d['status']);
    }

    /** @var array<int,array{0:string,1:string}> */
    private array $mail = [];

    /** @return array<string,mixed> what the public service form sends */
    private function ask(array $over = []): array
    {
        return $over + ['website' => '', 'service' => 'misting', 'customer_name' => 'Cafe Blue', 'customer_email' => 'blue@cafe.fj', 'customer_phone' => '999 1234', 'site_address' => '5 Main St', 'site_town' => 'Nadi',
            'requested_date' => '2099-02-03', 'qty' => '', 'unit' => 'm2', 'target_pests' => 'flies', 'notes' => 'Rear kitchen', 'client_token' => bin2hex(random_bytes(6))];
    }

    private function mailCapture(): void
    {
        $this->mail = [];
        ApRequests::setMailer(function (string $to, string $subject, string $body): void { $this->mail[] = [$to, $subject]; });
        ApSettings::set('staff_email', 'office@allpest.fj');
    }

    public function testACustomerRequestArrivesAsARequestedJobWithNoTechnician(): void
    {
        $this->mailCapture();
        $r = ApJobs::submitPublic($this->ask(), [], '203.0.113.5');
        $this->assertMatchesRegularExpression('/^AP-\d{6}-\d{4}$/', $r['reference']);
        $req = $this->db->fetchOne('SELECT * FROM ap_requests WHERE reference = ?', [$r['reference']]);
        $this->assertSame('misting', $req['job_type']);
        $this->assertSame('new', $req['status']);
        $this->assertSame('Cafe Blue', $req['customer_name']);
        $this->assertSame('Nadi', $req['site_town']);
        $job = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE request_id = ?', [$req['id']]);
        $this->assertSame('requested', $job['status']);
        $this->assertNull($job['technician_id']);
        $this->assertSame('2099-02-03', $job['job_date']);
        $this->assertSame('misting', $job['service']);
        $this->assertSame('flies', $job['target_pests']);
        $this->assertSame('Rear kitchen', $job['notes']);
        $this->assertSame('', (string)$job['customer_qty'], 'no estimate given');
        $this->assertSame(['office@allpest.fj', 'blue@cafe.fj'], array_column($this->mail, 0), 'the office and the customer are both told');
        $this->assertStringContainsString('misting', strtolower($this->mail[0][1]));
        $this->assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoices')['n'], 'nothing is billed for a request');
    }

    public function testACustomersEstimateIsKept(): void
    {
        $this->mailCapture();
        $r = ApJobs::submitPublic($this->ask(['qty' => '120', 'unit' => 'm2', 'service' => 'fogging']), [], '203.0.113.5');
        $job = $this->db->fetchOne('SELECT j.* FROM ap_jobs j JOIN ap_requests r ON r.id = j.request_id WHERE r.reference = ?', [$r['reference']]);
        $this->assertSame('120 m2', $job['customer_qty']);
        $this->assertSame('fogging', $job['service']);
    }

    public function testResendingTheSameFormMakesOneRequest(): void
    {
        $this->mailCapture();
        $in = $this->ask(['client_token' => 'same-token']);
        $a = ApJobs::submitPublic($in, [], '203.0.113.5');
        $b = ApJobs::submitPublic($in, [], '203.0.113.5');
        $this->assertSame($a['reference'], $b['reference']);
        $this->assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_jobs')['n']);
    }

    public function testPublicServiceRequestRefusals(): void
    {
        $this->mailCapture();
        $bad = [['service' => 'fumigation'], ['service' => ''], ['customer_name' => ''], ['customer_email' => 'nope'], ['site_address' => ''], ['website' => 'http://spam'], ['qty' => '-4'], ['qty' => 'lots'], ['unit' => 'acres'], ['unit' => '20ft', 'qty' => '2.5'], ['requested_date' => 'tomorrow']];
        foreach ($bad as $over) {
            $threw = false;
            try { ApJobs::submitPublic($this->ask($over), [], '203.0.113.5'); } catch (ApIntakeRejected $e) { $threw = true; }
            $this->assertTrue($threw, json_encode($over));
        }
        $this->assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_requests')['n']);
        $this->assertSame([], $this->mail);
    }

    public function testPublicServiceRequestKeepsPhotosAndPdfs(): void
    {
        $this->mailCapture();
        $dir = sys_get_temp_dir() . '/ap_svc_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $im = imagecreatetruecolor(300, 200); imagefilledrectangle($im, 5, 5, 100, 100, 0xAA3355);
        $jp = tempnam(sys_get_temp_dir(), 'sj'); imagejpeg($im, $jp);
        $pp = tempnam(sys_get_temp_dir(), 'sp'); file_put_contents($pp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $r = ApJobs::submitPublic($this->ask(), [['name' => 'a.jpg', 'tmp_name' => $jp, 'error' => 0], ['name' => 'plan.pdf', 'tmp_name' => $pp, 'error' => 0]], '203.0.113.5');
        $req = $this->db->fetchOne('SELECT photos_pdf_file_id, extra_pdf_ids FROM ap_requests WHERE reference = ?', [$r['reference']]);
        $this->assertStringStartsWith('Photos ', $this->db->fetchOne('SELECT original_name FROM ap_files WHERE id = ?', [$req['photos_pdf_file_id']])['original_name']);
        $this->assertCount(1, json_decode((string)$req['extra_pdf_ids'], true));
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir); @unlink($jp); @unlink($pp);
    }

    public function testAnAdministratorAcceptsARequestAndItBecomesAnOpenJob(): void
    {
        $this->mailCapture();
        $r = ApJobs::submitPublic($this->ask(), [], '203.0.113.5');
        $id = (string)$this->db->fetchOne('SELECT j.id FROM ap_jobs j JOIN ap_requests q ON q.id = j.request_id WHERE q.reference = ?', [$r['reference']])['id'];
        foreach (['u-tech', 'u-other'] as $who) {
            $threw = false;
            try { ApJobs::accept($id, ['qty' => '80', 'technician_id' => $this->tech], $who); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, 'only an administrator accepts');
        }
        foreach ([['qty' => ''], ['qty' => '0'], ['technician_id' => ''], ['technician_id' => ApId::uuid()]] as $over) {
            $threw = false;
            try { ApJobs::accept($id, $over + ['qty' => '80', 'unit' => 'm2', 'technician_id' => $this->tech], 'admin'); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, 'refused: ' . json_encode($over));
        }
        $this->assertSame('requested', $this->db->fetchOne('SELECT status FROM ap_jobs WHERE id = ?', [$id])['status']);
        ApJobs::accept($id, ['qty' => '80', 'unit' => 'm2', 'job_date' => '2099-02-04', 'technician_id' => $this->tech, 'chemical' => 'Deltamethrin'], 'admin');
        $job = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$id]);
        $this->assertSame('open', $job['status']);
        $this->assertSame($this->tech, $job['technician_id']);
        $this->assertSame(80.0, (float)$job['qty']);
        $this->assertSame('2099-02-04', $job['job_date']);
        $this->assertSame('Deltamethrin', $job['chemical']);
        $this->assertSame('in_progress', $this->db->fetchOne('SELECT status FROM ap_requests WHERE id = ?', [$job['request_id']])['status']);
        $threw = false;
        try { ApJobs::accept($id, ['qty' => '80', 'technician_id' => $this->tech], 'admin'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'a job already open cannot be accepted again');
        $this->assertNotEmpty(ApJobs::complete($id, 'u-tech')['invoice_id'], 'from here it is an ordinary job: complete raises the invoice');
    }

    public function testAnAdministratorDeclinesARequest(): void
    {
        $this->mailCapture();
        $r = ApJobs::submitPublic($this->ask(), [], '203.0.113.5');
        $row = $this->db->fetchOne('SELECT j.id, j.request_id FROM ap_jobs j JOIN ap_requests q ON q.id = j.request_id WHERE q.reference = ?', [$r['reference']]);
        $threw = false;
        try { ApJobs::decline((string)$row['id'], 'u-tech'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'only an administrator declines');
        ApJobs::decline((string)$row['id'], 'admin');
        $this->assertSame('cancelled', $this->db->fetchOne('SELECT status FROM ap_jobs WHERE id = ?', [$row['id']])['status']);
        $this->assertSame('cancelled', $this->db->fetchOne('SELECT status FROM ap_requests WHERE id = ?', [$row['request_id']])['status']);
        $threw = false;
        try { ApJobs::accept((string)$row['id'], ['qty' => '5', 'technician_id' => $this->tech], 'admin'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'a declined request cannot be accepted');
    }

    public function testRequestedJobsShowToAdministratorsWithTheCustomersDetails(): void
    {
        $this->mailCapture();
        ApJobs::submitPublic($this->ask(['qty' => '60']), [], '203.0.113.5');
        $this->job();
        $admin = ApJobs::list('admin', true, 'requested');
        $this->assertCount(1, $admin);
        $this->assertSame('999 1234', $admin[0]['customer_phone']);
        $this->assertSame('60 m2', $admin[0]['customer_qty']);
        $this->assertArrayHasKey('request_photos_file_id', $admin[0]);
        $this->assertCount(2, ApJobs::list('admin', true, ''));
        $this->assertCount(1, ApJobs::list('admin', true, 'open'));
        $this->assertCount(1, ApJobs::list('u-tech', false, ''), 'a technician sees only their own jobs, not the unassigned requests');
        $this->assertCount(1, ApJobs::technicians('u-tech'), 'a technician can only pick themselves');
        $this->assertCount(1, ApJobs::technicians('admin'));
    }

    public function testBadInputIsRefused(): void
    {
        $bad = [['service' => 'bombing'], ['customer_name' => ''], ['site_address' => ''], ['qty' => '0'], ['qty' => 'abc'], ['unit' => 'acres'], ['customer_email' => 'nope']];
        foreach ($bad as $over) {
            $threw = false;
            try { $this->job($over); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, json_encode($over));
        }
        $this->assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_jobs')['n']);
    }

    public function testACustomerCanBePickedFromTheErpxCopy(): void
    {
        $this->db->insert('ap_erpx_parties', ['id' => ApId::uuid(), 'conn_key' => ApErpxCatalog::connKey(), 'erpx_id' => 42, 'party_code' => 'CUST-42', 'name' => 'Coral Bay Resort', 'email' => 'nilesh@x.fj', 'tin' => '9-9', 'phone' => '1', 'address' => 'Lautoka']);
        $j = $this->job(['customer_name' => '', 'customer_email' => '', 'erpx_party_id' => 42]);
        $req = $this->db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$j['request_id']]);
        $this->assertSame('Coral Bay Resort', $req['customer_name']);
        $this->assertSame(42, (int)$req['erpx_party_id']);
    }

    public function testCompletingRaisesTheInvoiceStraightAway(): void
    {
        $j = $this->job();
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $this->assertNotNull($r['invoice_id']);
        $inv = $this->db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$r['invoice_id']]);
        $this->assertSame('draft', $inv['status']);
        $this->assertSame($j['request_id'], $inv['request_id']);
        $lines = $this->db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ?', [$inv['id']]);
        $this->assertCount(1, $lines);
        $this->assertSame(150.0, (float)$lines[0]['qty']);
        $this->assertSame(2.0, (float)$lines[0]['unit_price']);
        $this->assertSame(37.5, (float)$lines[0]['tax_amount'], '12.5% of 300.00');
        $this->assertSame(337.5, (float)$lines[0]['amount']);
        $this->assertSame(337.5, (float)$inv['total']);
        $this->assertStringContainsString('Spraying', (string)$lines[0]['description']);
        $this->assertStringContainsString('12 Beach Rd', (string)$lines[0]['description']);
        $this->assertSame('completed', $this->db->fetchOne('SELECT status FROM ap_requests WHERE id = ?', [$j['request_id']])['status']);
        $this->assertSame('completed', $this->db->fetchOne('SELECT status FROM ap_jobs WHERE id = ?', [$j['job_id']])['status']);
    }

    public function testSprayingCanBeBilledPerContainerBySize(): void
    {
        foreach (['20ft' => [60.0, 3, 180.0], '40ft' => [100.0, 2, 200.0]] as $unit => [$price, $qty, $net]) {
            $j = $this->job(['unit' => $unit, 'qty' => (string)$qty, 'site_address' => 'Lautoka wharf']);
            $r = ApJobs::complete($j['job_id'], 'u-tech');
            $line = $this->db->fetchOne('SELECT * FROM ap_invoice_lines WHERE invoice_id = ?', [$r['invoice_id']]);
            $this->assertSame($price, (float)$line['unit_price'], $unit);
            $this->assertSame((float)$qty, (float)$line['qty']);
            $this->assertSame($net * 1.125, (float)$line['amount']);
            $this->assertStringContainsString($unit . ' container', (string)$line['description']);
        }
    }

    public function testAContainerSizeWithNoErpxProductLeavesADraftAtZero(): void
    {
        $j = $this->job(['service' => 'fogging', 'unit' => '20ft', 'qty' => '1']);
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $this->assertSame(0.0, (float)$this->db->fetchOne('SELECT unit_price FROM ap_invoice_lines WHERE invoice_id = ?', [$r['invoice_id']])['unit_price']);
    }

    public function testContainersMustBeWholeNumbers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->job(['unit' => '20ft', 'qty' => '1.5']);
    }

    private function photoId(int $w = 400, int $h = 300): string
    {
        $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 5, 5, $w / 2, $h / 2, random_int(0, 0xFFFFFF));
        $p = tempnam(sys_get_temp_dir(), 'jp'); imagejpeg($im, $p, 80);
        return ApUploads::store(['name' => 'site.jpg', 'tmp_name' => $p, 'error' => 0], 'job_photo', 'u-tech', 'test')['file_id'];
    }

    public function testJobPhotosBecomeOneCompressedPdf(): void
    {
        $dir = sys_get_temp_dir() . '/ap_jobph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $j = $this->job();
        $r = ApJobs::addPhotos($j['job_id'], [$this->photoId(), $this->photoId(300, 500)], 'u-tech');
        $this->assertSame(2, $r['photos']);
        $row = $this->db->fetchOne('SELECT photos_pdf_file_id, photo_ids FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame($r['file_id'], $row['photos_pdf_file_id']);
        $this->assertSame('application/pdf', $this->db->fetchOne('SELECT mime FROM ap_files WHERE id = ?', [$r['file_id']])['mime']);
        // adding more later rebuilds one PDF from all the photos and removes the old one
        $r2 = ApJobs::addPhotos($j['job_id'], [$this->photoId()], 'u-tech');
        $this->assertSame(3, $r2['photos']);
        $this->assertNotSame($r['file_id'], $r2['file_id']);
        $this->assertNull($this->db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$r['file_id']]) ?: null);
        $this->assertSame($r2['file_id'], ApJobs::list('u-tech', false)[0]['photos_pdf_file_id']);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testJobPhotosFollowTheChosenNumberToAPage(): void
    {
        $dir = sys_get_temp_dir() . '/ap_jobph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $j = $this->job();
        $ids = []; for ($i = 0; $i < 5; $i++) { $ids[] = $this->photoId(); }
        $this->assertSame(2, ApJobs::addPhotos($j['job_id'], $ids, 'u-tech', 4)['pages'], 'five photos, four to a page');
        ApJobs::removePhotos($j['job_id'], 'u-tech');
        $again = []; for ($i = 0; $i < 5; $i++) { $again[] = $this->photoId(); }
        $this->assertSame(1, ApJobs::addPhotos($j['job_id'], $again, 'u-tech')['pages'], 'no choice: the default of ten');
        ApJobs::removePhotos($j['job_id'], 'u-tech');
        $eleven = []; for ($i = 0; $i < 11; $i++) { $eleven[] = $this->photoId(); }
        $this->assertSame(2, ApJobs::addPhotos($j['job_id'], $eleven, 'u-tech')['pages'], 'eleven photos need a second page at ten to a page');
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testRemovingJobPhotosClearsThemAndAllowsAFreshUpload(): void
    {
        $dir = sys_get_temp_dir() . '/ap_jobph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $j = $this->job();
        $ids = [$this->photoId(), $this->photoId()];
        $r = ApJobs::addPhotos($j['job_id'], $ids, 'u-tech');
        $path = (string)ApUploads::path($r['file_id']);
        $this->assertTrue(is_file($path));
        ApJobs::removePhotos($j['job_id'], 'u-tech');
        $row = $this->db->fetchOne('SELECT photo_ids, photos_pdf_file_id FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertTrue(empty($row['photos_pdf_file_id']) && empty($row['photo_ids']));
        $this->assertFalse(is_file($path), 'the PDF is gone from disk');
        $this->assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_files')['n'], 'and so are the photos');
        $again = ApJobs::addPhotos($j['job_id'], [$this->photoId()], 'u-tech');
        $this->assertSame(1, $again['photos'], 'a new upload starts from scratch');
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testOnlyTheJobsTechnicianCanRemovePhotos(): void
    {
        $dir = sys_get_temp_dir() . '/ap_jobph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $j = $this->job();
        ApJobs::addPhotos($j['job_id'], [$this->photoId()], 'u-tech');
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'user_id' => 'u-other', 'full_name' => 'Other Tech', 'status' => 'active']);
        $threw = false;
        try { ApJobs::removePhotos($j['job_id'], 'u-other'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testOnlyTheJobsTechnicianCanAddPhotos(): void
    {
        $dir = sys_get_temp_dir() . '/ap_jobph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $j = $this->job();
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'user_id' => 'u-other', 'full_name' => 'Other Tech', 'status' => 'active']);
        $threw = false;
        try { ApJobs::addPhotos($j['job_id'], [$this->photoId()], 'u-other'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testTheErpxLineIsNamedAfterTheServiceNotFumigation(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $j = $this->job(['service' => 'misting']);
        ApJobs::complete($j['job_id'], 'u-tech');
        $posted = array_values(array_filter($this->calls, fn ($c) => $c['m'] === 'POST' && str_contains($c['u'], 'invoices.php')));
        $this->assertCount(1, $posted);
        $item = json_decode((string)$posted[0]['b'], true)['items'][0] ?? [];
        $this->assertSame('Misting', $item['item_name'] ?? null);
    }

    public function testEachServiceUsesItsOwnErpxProduct(): void
    {
        $this->assertSame(3.5, $this->unitPriceFor('misting'));
        $this->assertSame(4.0, $this->unitPriceFor('fogging'));
    }

    private function unitPriceFor(string $svc): float
    {
        $j = $this->job(['service' => $svc]);
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        return (float)$this->db->fetchOne('SELECT unit_price FROM ap_invoice_lines WHERE invoice_id = ?', [$r['invoice_id']])['unit_price'];
    }

    public function testCompletingTwiceDoesNotInvoiceTwice(): void
    {
        $j = $this->job();
        ApJobs::complete($j['job_id'], 'u-tech');
        $threw = false;
        try { ApJobs::complete($j['job_id'], 'u-tech'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
        $this->assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoices')['n']);
    }

    public function testAJobCanBeCorrectedWhileOpenButNotAfter(): void
    {
        $j = $this->job();
        ApJobs::update($j['job_id'], ['qty' => '200', 'target_pests' => 'rats'], 'u-tech');
        $this->assertSame(200.0, (float)$this->db->fetchOne('SELECT qty FROM ap_jobs WHERE id = ?', [$j['job_id']])['qty']);
        ApJobs::complete($j['job_id'], 'u-tech');
        ApJobs::update($j['job_id'], ['qty' => '5', 'target_pests' => 'flies'], 'u-tech');
        $row = $this->db->fetchOne('SELECT qty, target_pests FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame(200.0, (float)$row['qty'], 'the billed quantity stays once completed');
        $this->assertSame('flies', $row['target_pests'], 'but the details can still be corrected');
    }

    public function testATechnicianSeesOnlyTheirOwnJobs(): void
    {
        $mine = $this->job();
        $other = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $other, 'user_id' => 'u-other', 'full_name' => 'Other Tech', 'status' => 'active']);
        $theirs = ApJobs::create(['service' => 'fogging', 'customer_name' => 'X', 'customer_email' => 'x@x.fj', 'site_address' => 'Suva', 'qty' => '1', 'unit' => 'visit'], 'u-other');
        $this->assertSame([$mine['job_id']], array_column(ApJobs::list('u-tech', false), 'id'));
        $this->assertCount(2, ApJobs::list('admin', true));
        $threw = false;
        try { ApJobs::complete($theirs['job_id'], 'u-tech'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'cannot complete another technician\'s job');
    }

    public function testAutoPostAndEmailApplyToJobInvoicesToo(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        ApSettings::set('invoice.auto_email', 'generated');
        $j = $this->job();
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $inv = $this->db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$r['invoice_id']]);
        $this->assertSame('posted', $inv['status']);
        $this->assertCount(1, $this->sent);
        $this->assertSame('accounts@lagoon.fj', $this->sent[0]['to']);
    }

    public function testAWalkInWithNoEmailOrTinWaitsForFinanceBeforePosting(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $j = $this->job(['customer_email' => '']);
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $this->assertSame('draft', $this->db->fetchOne('SELECT status FROM ap_invoices WHERE id = ?', [$r['invoice_id']])['status']);
    }

    public function testNoPriceInErpxLeavesADraftForFinanceToPrice(): void
    {
        ApSettings::set('erpx.product.spraying', 'NOT-THERE');
        $j = $this->job();
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $this->assertSame(0.0, (float)$this->db->fetchOne('SELECT unit_price FROM ap_invoice_lines WHERE invoice_id = ?', [$r['invoice_id']])['unit_price']);
    }

    public function testCompletingAServiceJobMakesItsDraftCertificate(): void
    {
        $f = $this->job(['service' => 'fogging']);
        ApJobs::complete($f['job_id'], 'u-tech');
        $c = $this->db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$f['job_id']]);
        $this->assertSame('draft', $c['status']);
        $this->assertSame('Hotel Lagoon', $c['agent']);
        $s = $this->job();
        ApJobs::complete($s['job_id'], 'u-tech');
        $this->assertSame(2, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_job_certs')['n'], 'spraying and misting get one too');
    }

    public function testTheSignedCertificateTravelsWithTheInvoiceEmail(): void
    {
        $dir = sys_get_temp_dir() . '/ap_cm_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        ApSettings::set('invoice.mode', 'auto');
        ApSettings::set('invoice.auto_email', 'generated');
        $im = imagecreatetruecolor(200, 80); imagesavealpha($im, true); imagealphablending($im, false); imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagesetthickness($im, 4); imageline($im, 10, 10, 190, 70, imagecolorallocate($im, 0, 0, 0));
        ob_start(); imagepng($im); $png = (string)ob_get_clean();
        $this->db->update('ap_technicians', ['signature_file_id' => ApUploads::storePng($png, 'signature', 'u-tech', 't')['file_id']], 'id = ?', [$this->tech]);
        $f = $this->job(['service' => 'fogging']);
        ApJobCert::sign($f['job_id'], 'Laisiana', 'Biosecurity Officer', 'data:image/png;base64,' . base64_encode($png), 'u-tech');
        ApJobs::complete($f['job_id'], 'u-tech');
        $this->assertCount(1, $this->sent);
        $this->assertCount(2, $this->sent[0]['att'], 'invoice plus certificate');
        $this->assertStringStartsWith('certificate-', $this->sent[0]['att'][1]['filename']);
        $this->assertStringStartsWith('%PDF', $this->sent[0]['att'][1]['data']);
    }

    public function testAJobKeepsContainerNumbersAndTheVessel(): void
    {
        $j = $this->job(['unit' => '20ft', 'qty' => '3', 'vessel' => ' MV Pacific Star ', 'container_nos' => "tgbu 1234567, MSKU7654321\nTGBU 1234567;  "]);
        $row = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame('MV Pacific Star', $row['vessel']);
        $this->assertSame("TGBU 1234567\nMSKU7654321", $row['container_nos'], 'split on commas, semicolons and lines; upper case; no repeats');
        $blank = $this->job();
        $this->assertNull($this->db->fetchOne('SELECT vessel FROM ap_jobs WHERE id = ?', [$blank['job_id']])['vessel']);
        $threw = false;
        try { $this->job(['container_nos' => implode(',', array_map(fn ($n) => 'C' . $n, range(1, 101)))]); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'at most 100 container numbers');
        $this->assertNotSame('', $j['job_id']);
    }

    public function testAnOpenJobCanBeEditedForContainersAndVessel(): void
    {
        $j = $this->job();
        ApJobs::update($j['job_id'], ['service' => 'fogging', 'site_address' => '12 Beach Rd, Nadi', 'qty' => '2', 'unit' => '40ft', 'vessel' => 'MV Tui', 'container_nos' => 'abcd1111111'], 'u-tech');
        $row = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame('MV Tui', $row['vessel']);
        $this->assertSame('ABCD1111111', $row['container_nos']);
        $this->assertSame('fogging', $row['service']);
    }

    public function testACompletedJobCanStillHaveItsDetailsCorrectedButNotItsBilling(): void
    {
        $j = $this->job(['service' => 'fogging']);
        ApJobs::complete($j['job_id'], 'u-tech');
        ApJobs::update($j['job_id'], ['service' => 'spraying', 'site_address' => 'elsewhere', 'qty' => '999', 'unit' => 'visit', 'vessel' => 'MV Late', 'container_nos' => 'TEMU1', 'chemical' => 'Fixed Chem', 'notes' => 'corrected'], 'u-tech');
        $row = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame('completed', $row['status']);
        $this->assertSame('MV Late', $row['vessel']);
        $this->assertSame('Fixed Chem', $row['chemical']);
        $this->assertSame('corrected', $row['notes']);
        $this->assertSame('fogging', $row['service'], 'the service is not changed after the invoice');
        $this->assertSame(150.0, (float)$row['qty'], 'nor the quantity that was billed');
        $this->assertSame('m2', $row['unit']);
        $this->assertSame('12 Beach Rd, Nadi', (string)$this->db->fetchOne('SELECT site_address FROM ap_requests WHERE id = ?', [$row['request_id']])['site_address']);
        $c = $this->db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$j['job_id']]);
        $this->assertSame('MV Late', $c['vessel'], 'the draft certificate follows the correction');
        $this->assertSame('TEMU1', $c['container_nos']);
    }

    public function testAnIssuedCertificateIsNotChangedByEditingTheJob(): void
    {
        $j = $this->job(['service' => 'fogging', 'vessel' => 'MV One']);
        ApJobs::complete($j['job_id'], 'u-tech');
        $this->db->update('ap_job_certs', ['status' => 'issued'], 'job_id = ?', [$j['job_id']]);
        ApJobs::update($j['job_id'], ['vessel' => 'MV Two'], 'u-tech');
        $this->assertSame('MV One', $this->db->fetchOne('SELECT vessel FROM ap_job_certs WHERE job_id = ?', [$j['job_id']])['vessel']);
    }

    public function testTheDraftCertificateStartsWithTheJobsVesselAndContainers(): void
    {
        $j = $this->job(['service' => 'fogging', 'vessel' => 'MV Pacific', 'container_nos' => 'TGBU1111111, TGBU2222222']);
        ApJobs::complete($j['job_id'], 'u-tech');
        $c = $this->db->fetchOne('SELECT * FROM ap_job_certs WHERE job_id = ?', [$j['job_id']]);
        $this->assertSame('MV Pacific', $c['vessel']);
        $this->assertSame("TGBU1111111\nTGBU2222222", $c['container_nos']);
        $this->assertStringContainsString('Container', (string)file_get_contents(dirname(__DIR__, 3) . '/core/allpest/ApJobCertRenderer.php'));
    }

    public function testACustomerCanGiveContainersAndAVesselOnThePublicRequest(): void
    {
        $this->mailCapture();
        $r = ApJobs::submitPublic($this->ask(['vessel' => 'MV Pacific', 'container_nos' => "tgbu1111111\ntgbu2222222"]), [], '203.0.113.5');
        $row = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE job_no = ?', [$r['reference']]);
        $this->assertSame('MV Pacific', $row['vessel']);
        $this->assertSame("TGBU1111111\nTGBU2222222", $row['container_nos']);
    }

    public function testOneTreatmentCanHaveBothTwentyAndFortyFootContainers(): void
    {
        $j = $this->job(['unit' => 'mixed', 'qty_20ft' => '2', 'qty_40ft' => '1', 'site_address' => 'Lautoka wharf']);
        $row = $this->db->fetchOne('SELECT * FROM ap_jobs WHERE id = ?', [$j['job_id']]);
        $this->assertSame('mixed', $row['unit']);
        $this->assertSame(3.0, (float)$row['qty'], 'the quantity is the number of containers');
        $this->assertSame([2, 1], [(int)$row['qty_20ft'], (int)$row['qty_40ft']]);
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $lines = $this->db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$r['invoice_id']]);
        $this->assertCount(2, $lines, 'one invoice line per size');
        $this->assertSame([60.0, 2.0], [(float)$lines[0]['unit_price'], (float)$lines[0]['qty']]);
        $this->assertSame([100.0, 1.0], [(float)$lines[1]['unit_price'], (float)$lines[1]['qty']]);
        $inv = $this->db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$r['invoice_id']]);
        $this->assertSame(220.0, (float)$inv['subtotal']);
        $this->assertSame(247.5, (float)$inv['total']);
        $this->assertStringContainsString('20ft', (string)$lines[0]['description']);
        $this->assertStringContainsString('40ft', (string)$lines[1]['description']);
    }

    public function testMixedContainersNeedWholeNumbersAndAtLeastOne(): void
    {
        foreach ([['qty_20ft' => '0', 'qty_40ft' => '0'], ['qty_20ft' => '1.5', 'qty_40ft' => '1'], ['qty_20ft' => '-1', 'qty_40ft' => '2'], ['qty_20ft' => 'x', 'qty_40ft' => '1']] as $bad) {
            $threw = false;
            try { $this->job(['unit' => 'mixed'] + $bad); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, json_encode($bad));
        }
        $one = $this->job(['unit' => 'mixed', 'qty_20ft' => '', 'qty_40ft' => '2']);
        $this->assertSame(2.0, (float)$this->db->fetchOne('SELECT qty FROM ap_jobs WHERE id = ?', [$one['job_id']])['qty'], 'a blank size counts as none');
    }

    public function testTheJobListSaysWhichInvoiceBelongsToTheJob(): void
    {
        $j = $this->job();
        $row = ApJobs::list('u-tech', false)[0];
        $this->assertNull($row['invoice_id'], 'an open job has no invoice yet');
        $r = ApJobs::complete($j['job_id'], 'u-tech');
        $row = ApJobs::list('u-tech', false)[0];
        $this->assertSame($r['invoice_id'], $row['invoice_id']);
        $this->assertSame('draft', $row['invoice_status']);
        $this->assertNotEmpty($row['invoice_no']);
    }

    public function testACompletedJobWithNoInvoiceCanHaveOneRaised(): void
    {
        $j = $this->job();
        ApJobs::complete($j['job_id'], 'u-tech');
        $this->db->exec('DELETE FROM ap_invoice_lines'); $this->db->exec('DELETE FROM ap_invoices');
        $r = ApJobs::raiseInvoice($j['job_id'], 'u-tech');
        $this->assertNotEmpty($r['invoice_id']);
        $again = ApJobs::raiseInvoice($j['job_id'], 'u-tech');
        $this->assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoices')['n'], 'never a second invoice');
        $this->assertSame($r['invoice_id'], $again['invoice_id']);
        $open = $this->job();
        $threw = false;
        try { ApJobs::raiseInvoice($open['job_id'], 'u-tech'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'only a completed job is invoiced');
    }

    private function chemLot(float $stock = 5000.0, string $ref = 'CH-1', string $product = 'Cypermethrin 10% EC'): string
    {
        $id = ApStock::createChemicalLot($ref, $product, 'ml', null, '');
        ApStock::receive($id, $stock, 'admin');
        return $id;
    }

    public function testCompletingAJobTakesTheChemicalsOffStock(): void
    {
        $lot = $this->chemLot();
        $j = $this->job();
        ApJobs::complete($j['job_id'], 'u-tech', [['lot_id' => $lot, 'qty' => '750'], ['lot_id' => '', 'qty' => ''], ['lot_id' => $lot, 'qty' => '50']]);
        $this->assertEquals(4200, ApStock::balance($lot), 'blank rows are ignored, the rest are taken off');
        $use = ApStock::jobUse($j['job_id']);
        $this->assertCount(2, $use);
        $this->assertSame('Cypermethrin 10% EC', $use[0]['product']);
        $this->assertNotSame('', (string)ApStock::history($lot, 1)[0]['job_no'], 'history names the job');
        $row = array_column(ApJobs::list('admin', true), null, 'id')[$j['job_id']];
        $this->assertSame('Cypermethrin 10% EC 800 ml', $row['chemicals_used'], 'the job list says what was used');
    }

    public function testBadChemicalLinesStopTheCompletionAndChangeNothing(): void
    {
        $lot = $this->chemLot();
        $mb = ApStock::createLot('MB-1', '', 1.0); ApStock::receive($mb, 1000, 'admin');
        $j = $this->job();
        foreach ([[['lot_id' => 'nope', 'qty' => '5']], [['lot_id' => $lot, 'qty' => '-5']], [['lot_id' => $lot, 'qty' => 'abc']], [['lot_id' => $lot, 'qty' => '']] === [] ? [] : [['lot_id' => $mb, 'qty' => '5']]] as $items) {
            $threw = false;
            try { ApJobs::complete($j['job_id'], 'u-tech', $items); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw);
        }
        $this->assertSame('open', $this->db->fetchOne('SELECT status FROM ap_jobs WHERE id = ?', [$j['job_id']])['status'], 'the job is still open');
        $this->assertEquals(5000, ApStock::balance($lot));
        $this->assertSame([], ApStock::jobUse($j['job_id']));
    }

    public function testChemicalsCanBeAddedLaterByTheTechnicianOfTheJobOnly(): void
    {
        $lot = $this->chemLot();
        $j = $this->job();
        ApJobs::complete($j['job_id'], 'u-tech');
        ApJobs::recordChemicals($j['job_id'], [['lot_id' => $lot, 'qty' => '120.5']], 'u-tech');
        $this->assertEquals(4879.5, ApStock::balance($lot));
        $threw = false;
        try { ApJobs::recordChemicals($j['job_id'], [['lot_id' => $lot, 'qty' => '1']], 'u-other'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'not their job');
        $none = false;
        try { ApJobs::recordChemicals($j['job_id'], [['lot_id' => '', 'qty' => '']], 'u-tech'); } catch (InvalidArgumentException $e) { $none = true; }
        $this->assertTrue($none, 'nothing to record is an error, so the technician notices');
    }

    public function testJobOptionsListChemicalLotsWithBalancesButNotGas(): void
    {
        $lot = $this->chemLot(900);
        $mb = ApStock::createLot('MB-1', '', 1.0); ApStock::receive($mb, 1000, 'admin');
        $l = ApJobs::chemicalLots();
        $this->assertSame([$lot], array_column($l, 'id'));
        $this->assertSame('ml', $l[0]['unit']);
        $this->assertEquals(900, $l[0]['balance_g']);
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/jobs.php');
        foreach (["'chemical_lots'", "case 'chemicals'", "\$in['chemicals']"] as $n) { $this->assertTrue(str_contains($api, $n), "jobs api has $n"); }
        $m = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_jobs/allpest_jobs.php');
        foreach (['id="ch-dlg"', 'data-chem=', 'chemical_lots', 'chemicals_used', 'chemDialog', 'completeJob'] as $n) { $this->assertTrue(str_contains($m, $n), "jobs screen has $n"); }
    }
}
