<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApJobs', 'ApJobCert'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** The certificate of treatment that a fogging job produces: prefilled from the job, signed by the technician (stored signature) and the officer (drawn on a pad). */
final class ApJobCertTest extends TestCase
{
    private ApTestDb $db;
    private string $tech;
    private string $dir;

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
        foreach ([['u-tech', 'ap_technician'], ['u-other', 'ap_technician'], ['admin', 'ap_admin']] as [$id, $role]) { $this->db->insert('nu_users', ['usr_id' => $id, 'usr_role' => $role]); }
        $this->tech = ApId::uuid();
        $this->db->insert('ap_technicians', ['id' => $this->tech, 'user_id' => 'u-tech', 'full_name' => 'Demo Technician', 'status' => 'active']);
        $this->dir = sys_get_temp_dir() . '/ap_cert_' . bin2hex(random_bytes(3)); mkdir($this->dir);
        ApUploads::configure($this->db, $this->dir);
    }

    private function fog(string $user = 'u-tech', array $over = []): string
    {
        return ApJobs::create($over + ['service' => 'fogging', 'customer_name' => 'Carpenters Shipping', 'customer_email' => 'ship@carp.fj', 'site_address' => 'Lautoka Wharf', 'qty' => '5400', 'unit' => 'm2',
            'chemical' => 'Barricade / Astrfog', 'chemical_qty' => '20', 'chemical_unit' => 'l', 'dilution' => '2:1', 'job_date' => '2026-11-05'], $user)['job_id'];
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(200, 80); imagesavealpha($im, true); imagealphablending($im, false);
        $clear = imagecolorallocatealpha($im, 0, 0, 0, 127); imagefill($im, 0, 0, $clear);
        $ink = imagecolorallocate($im, 0, 0, 0); imagesetthickness($im, 4); imageline($im, 10, 10, 190, 70, $ink); imageline($im, 10, 70, 190, 10, $ink);
        ob_start(); imagepng($im); return 'data:image/png;base64,' . base64_encode((string)ob_get_clean());
    }

    private function storedSignature(): string
    {
        $b64 = substr($this->png(), strlen('data:image/png;base64,'));
        $id = ApUploads::storePng((string)base64_decode($b64), 'signature', 'u-tech', 'test')['file_id'];
        $this->db->update('ap_technicians', ['signature_file_id' => $id], 'id = ?', [$this->tech]);
        return $id;
    }

    public function testACertificateIsPrefilledFromTheFoggingJobAndNumberedFromTheSetting(): void
    {
        ApSettings::set('jobcert.next', '71');
        $c = ApJobCert::ensure($this->fog(), 'u-tech');
        $this->assertSame('AP-FO-071', $c['cert_no']);
        $this->assertSame('Carpenters Shipping', $c['agent']);
        $this->assertSame('Lautoka Wharf', $c['place']);
        $this->assertSame('Fogging', $c['method']);
        $this->assertSame('Barricade / Astrfog', $c['chemical']);
        $this->assertSame('2:1', $c['dose']);
        $this->assertSame('Demo Technician', $c['technician_names']);
        $this->assertSame('draft', $c['status']);
        $again = ApJobCert::ensure($c['job_id'], 'u-tech');
        $this->assertSame('AP-FO-071', $again['cert_no'], 'asking again does not use another number');
        $c2 = ApJobCert::ensure($this->fog(), 'u-tech');
        $this->assertSame('AP-FO-072', $c2['cert_no']);
        $this->assertSame('73', ApSettings::get('jobcert.next'));
    }

    public function testSprayingAndMistingJobsGetCertificatesTooAndOnlyTheirTechnicianOrAnAdmin(): void
    {
        foreach (['spraying' => 'Spraying', 'misting' => 'Misting'] as $svc => $label) {
            $j = $this->fog('u-tech', ['service' => $svc]);
            $this->assertSame($label, ApJobCert::ensure($j, 'u-tech')['method']);
        }
        $job = $this->fog();
        try { ApJobCert::ensure($job, 'u-other'); $this->fail('not their job'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('not your job', $e->getMessage()); }
        $this->assertSame('draft', ApJobCert::ensure($job, 'admin')['status']);
    }

    public function testDetailsAreSavedAndCleaned(): void
    {
        $job = $this->fog();
        $c = ApJobCert::save($job, ['agent' => '  Carpenters Shipping ', 'origin' => 'China', 'destination' => 'Fiji', 'vessel' => 'Master MV. South Islander', 'description' => 'Car carrier',
            'areas' => "Hold No.1: 998.95 m3\nHold No.2: 2135.53 m3", 'duration' => '6 hours', 'treated_at' => '2026-11-05T11:30', 'cleared_at' => '2026-11-05T17:30', 'technician_names' => 'Jasneel / Joshua / Nem'], 'u-tech');
        $this->assertSame('Carpenters Shipping', $c['agent']);
        $this->assertSame('2026-11-05 11:30:00', $c['treated_at']);
        $this->assertSame('2026-11-05 17:30:00', $c['cleared_at']);
        $this->assertStringContainsString("Hold No.2", $c['areas']);
        try { ApJobCert::save($job, ['treated_at' => 'yesterday'], 'u-tech'); $this->fail('bad date'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('date', strtolower($e->getMessage())); }
        try { ApJobCert::save($job, ['treated_at' => '2026-11-05T11:30', 'cleared_at' => '2026-11-05T09:00'], 'u-tech'); $this->fail('clearance before treatment'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('after', $e->getMessage()); }
    }

    public function testTheOfficerSignsOnThePadAndTheTechniciansStoredSignatureIsInserted(): void
    {
        $job = $this->fog();
        $stored = $this->storedSignature();
        $c = ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech');
        $this->assertSame('issued', $c['status']);
        $this->assertSame($stored, $c['tech_signature_file_id'], 'the technician signature comes from the profile, nothing to draw');
        $this->assertNotEmpty($c['officer_signature_file_id']);
        $this->assertSame('Laisiana', $c['officer_name']);
        $this->assertNotEmpty($c['issued_at']);
        try { ApJobCert::save($job, ['agent' => 'Changed'], 'u-tech'); $this->fail('locked'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('issued', $e->getMessage()); }
        try { ApJobCert::sign($job, 'Other', 'Officer', $this->png(), 'u-tech'); $this->fail('already signed'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('issued', $e->getMessage()); }
    }

    public function testSigningNeedsATechnicianSignatureOnFileAndARealDrawing(): void
    {
        $job = $this->fog();
        try { ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech'); $this->fail('no stored signature'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('signature', strtolower($e->getMessage())); }
        $this->storedSignature();
        try { ApJobCert::sign($job, '', 'Biosecurity Officer', $this->png(), 'u-tech'); $this->fail('name'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('name', strtolower($e->getMessage())); }
        $blank = imagecreatetruecolor(50, 20); imagesavealpha($blank, true); imagealphablending($blank, false); imagefill($blank, 0, 0, imagecolorallocatealpha($blank, 0, 0, 0, 127));
        ob_start(); imagepng($blank); $b = 'data:image/png;base64,' . base64_encode((string)ob_get_clean());
        try { ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $b, 'u-tech'); $this->fail('blank'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('signature', strtolower($e->getMessage())); }
        try { ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', 'data:image/png;base64,AAAA', 'u-tech'); $this->fail('junk'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('not valid', $e->getMessage()); }
        try { ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-other'); $this->fail('not their job'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('not your job', $e->getMessage()); }
    }

    public function testOnlyAnAdministratorReopensAnIssuedCertificate(): void
    {
        $job = $this->fog(); $this->storedSignature();
        ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech');
        try { ApJobCert::reopen($job, 'u-tech'); $this->fail('technician cannot'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('administrator', $e->getMessage()); }
        ApJobCert::reopen($job, 'admin');
        $c = ApJobCert::ensure($job, 'u-tech');
        $this->assertSame('draft', $c['status']);
        $this->assertEmpty($c['officer_signature_file_id']);
        $this->assertSame('AP-FO-001', $c['cert_no'], 'the number stays with the certificate');
    }

    public function testThePdfIsBuiltFromTheSettingsBrandingAndGrowsWhenSigned(): void
    {
        ApSettings::set('company_name', 'All Pest & Hygiene Solutions PTE Ltd');
        ApSettings::set('company_address', 'Lot 1/Shop 4, All Trade Building');
        $job = $this->fog(); $this->storedSignature();
        ApJobCert::save($job, ['vessel' => 'Master MV. South Islander', 'treated_at' => '2026-11-05T11:30', 'cleared_at' => '2026-11-05T17:30'], 'u-tech');
        $draft = ApJobCert::pdf($job, 'u-tech');
        $this->assertStringStartsWith('%PDF', $draft['data']);
        $this->assertSame('certificate-AP-FO-001.pdf', $draft['name']);
        ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech');
        $signed = ApJobCert::pdf($job, 'u-tech');
        $this->assertGreaterThan(strlen($draft['data']), strlen($signed['data']), 'the two signature images are in the signed copy');
        $req = (string)$this->db->fetchOne('SELECT request_id FROM ap_jobs WHERE id = ?', [$job])['request_id'];
        $this->assertSame($signed['name'], ApJobCert::issuedPdfForRequest($req)['name']);
    }

    public function testNoIssuedPdfForARequestUntilTheOfficerHasSigned(): void
    {
        $job = $this->fog(); ApJobCert::ensure($job, 'u-tech');
        $req = (string)$this->db->fetchOne('SELECT request_id FROM ap_jobs WHERE id = ?', [$job])['request_id'];
        $this->assertNull(ApJobCert::issuedPdfForRequest($req));
    }

    public function testTheNumberContinuesAfterTheHighestUsedEvenIfTheSettingIsBehind(): void
    {
        $first = $this->fog();
        $this->db->insert('ap_job_certs', ['id' => ApId::uuid(), 'job_id' => ApId::uuid(), 'cert_no' => 'C:070', 'status' => 'issued', 'created_at' => '2026-11-05 00:00:00']);
        ApSettings::set('jobcert.next', '1');
        $this->assertSame('AP-FO-071', ApJobCert::ensure($first, 'u-tech')['cert_no']);
        $this->assertSame('AP-FO-072', ApJobCert::ensure($this->fog(), 'u-tech')['cert_no']);
        $this->assertSame('73', ApSettings::get('jobcert.next'));
    }

    public function testTheOfficerNameSurvivesSavingTheDetails(): void
    {
        $job = $this->fog();
        $c = ApJobCert::save($job, ['agent' => 'X', 'officer_name' => ' Laisiana ', 'officer_designation' => 'Biosecurity Officer'], 'u-tech');
        $this->assertSame('Laisiana', $c['officer_name']);
        $this->assertSame('Biosecurity Officer', $c['officer_designation']);
        $this->assertSame('Laisiana', ApJobCert::ensure($job, 'u-tech')['officer_name']);
    }

    public function testATechnicianWithoutAStoredSignatureSignsOnThePadAndItIsKeptForNextTime(): void
    {
        $job = $this->fog();
        $c = ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech', $this->png());
        $this->assertSame('issued', $c['status']);
        $stored = (string)$this->db->fetchOne('SELECT signature_file_id FROM ap_technicians WHERE id = ?', [$this->tech])['signature_file_id'];
        $this->assertNotSame('', $stored, 'saved to the profile');
        $this->assertSame($stored, $c['tech_signature_file_id']);
        $next = ApJobCert::sign($this->fog(), 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech');
        $this->assertSame($stored, $next['tech_signature_file_id'], 'the stored signature is used from now on');
    }

    public function testAnAdministratorCanDrawTheTechniciansSignatureButAnotherTechnicianCannot(): void
    {
        $job = $this->fog();
        $threw = false;
        try { ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-other', $this->png()); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'another technician cannot');
        $c = ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'admin', $this->png());
        $this->assertSame('issued', $c['status']);
        $this->assertNotEmpty($this->db->fetchOne('SELECT signature_file_id FROM ap_technicians WHERE id = ?', [$this->tech])['signature_file_id'], 'kept on the technician profile for next time');
    }

    public function testOriginAndDestinationMustBeCountriesFromTheList(): void
    {
        $job = $this->fog();
        $c = ApJobCert::save($job, ['origin' => 'Fiji', 'destination' => 'New Zealand'], 'u-tech');
        $this->assertSame('Fiji', $c['origin']);
        try { ApJobCert::save($job, ['origin' => 'Narnia'], 'u-tech'); $this->fail('not a country'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('country', strtolower($e->getMessage())); }
        $this->assertSame('Fiji', ApJobCert::save($job, ['agent' => 'x'], 'u-tech')['origin'], 'a field left alone is not re-checked');
        $this->assertNull(ApJobCert::save($job, ['destination' => ''], 'u-tech')['destination'], 'blank is allowed');
    }

    public function testADraftWithAnOldStyleNumberIsRenumberedButAnIssuedOneIsNot(): void
    {
        $job = $this->fog();
        $this->db->insert('ap_job_certs', ['id' => ApId::uuid(), 'job_id' => $job, 'cert_no' => 'C:001', 'status' => 'draft', 'created_at' => '2026-11-05 00:00:00']);
        $this->assertSame('AP-FO-002', ApJobCert::ensure($job, 'u-tech')['cert_no'], 'continues after the old numbers, in the new format');
        $this->storedSignature();
        $other = $this->fog();
        $this->db->insert('ap_job_certs', ['id' => ApId::uuid(), 'job_id' => $other, 'cert_no' => 'C:009', 'status' => 'issued', 'created_at' => '2026-11-05 00:00:00']);
        $this->assertSame('C:009', ApJobCert::ensure($other, 'u-tech')['cert_no'], 'an issued certificate keeps its number');
    }

    public function testIssuingGivesAVerificationCodeThatTheQrPageChecks(): void
    {
        $job = $this->fog(); $this->storedSignature();
        $draft = ApJobCert::ensure($job, 'u-tech');
        $this->assertNull(ApJobCert::publicStatus($draft['cert_no'], str_repeat('a', 12))['found'] ? 'x' : null, 'a draft cannot be verified');
        $c = ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'u-tech');
        $this->assertSame(64, strlen((string)$c['content_sha256']));
        $h = substr((string)$c['content_sha256'], 0, 12);
        $ok = ApJobCert::publicStatus($c['cert_no'], $h);
        $this->assertTrue($ok['found']);
        $this->assertSame('valid', $ok['status']);
        $this->assertSame('Laisiana', $ok['officer']);
        foreach (['agent', 'place', 'vessel', 'areas', 'customer_name'] as $secret) { $this->assertFalse(array_key_exists($secret, $ok), 'no customer details on the public page'); }
        $this->assertFalse(ApJobCert::publicStatus($c['cert_no'], str_repeat('0', 12))['found'], 'a wrong code finds nothing');
        $this->assertFalse(ApJobCert::publicStatus('AP-FO-999', $h)['found']);
        $url = ApJobCert::verifyUrl($c);
        $this->assertStringContainsString('verify_allpest_certificate.php?c=' . rawurlencode($c['cert_no']) . '&h=' . $h . '&t=job', $url);
        ApJobCert::reopen($job, 'admin');
        $this->assertFalse(ApJobCert::publicStatus($c['cert_no'], $h)['found'], 'a reopened certificate no longer verifies');
    }

    public function testReopeningAnOldNumberedCertificateRenumbersItAndWorks(): void
    {
        $job = $this->fog();
        ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'admin', $this->png());
        $this->db->update('ap_job_certs', ['cert_no' => 'C:001'], 'job_id = ?', [$job]);
        ApJobCert::reopen($job, 'admin');
        $c = ApJobCert::ensure($job, 'admin');
        $this->assertSame('draft', $c['status']);
        $this->assertStringStartsWith('AP-FO-', $c['cert_no']);
        $this->assertSame(null, $c['officer_signed_at']);
    }

    public function testAnInstallFromBeforeTheQrCodeGetsTheVerificationColumns(): void
    {
        $this->db->exec('ALTER TABLE ap_job_certs DROP COLUMN content_sha256');
        $this->db->exec('ALTER TABLE ap_job_certs DROP COLUMN container_nos');
        ApSchema::ensure($this->db);
        $job = $this->fog();
        $c = ApJobCert::sign($job, 'Laisiana', 'Biosecurity Officer', $this->png(), 'admin', $this->png());
        $this->assertNotEmpty($c['content_sha256']);
        ApJobCert::reopen($job, 'admin');
        $this->assertSame('draft', ApJobCert::ensure($job, 'admin')['status']);
    }
}
