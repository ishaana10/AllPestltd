<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog', 'ApInvoices', 'ApJobs'] as $c) {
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
        $threw = false;
        try { ApJobs::update($j['job_id'], ['qty' => '5'], 'u-tech'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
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
}
