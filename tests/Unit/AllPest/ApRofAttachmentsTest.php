<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTechnicians', 'ApEquipment', 'ApSchedules', 'ApStock', 'ApCountryList', 'ApLookups',
          'ApStandards', 'ApDose', 'ApReadings', 'ApTemperature', 'ApResult', 'ApTreatments', 'ApRof'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** One attachments list on the record (uploaded once, viewed in the studio viewer for audit) and red/green equilibrium. */
final class ApRofAttachmentsTest extends TestCase
{
    private ApTestDb $db;
    private string $tid;

    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApRequests::setMailer(function (): void {});
        ApTreatments::setAuditor(function (): void {});
        $tech = ApTechnicians::create(['user_id' => 'u1', 'full_name' => 'T One', 'registration_no' => 'R1', 'registration_expiry' => '2099-12-31']);
        $officer = ApTechnicians::addOfficer('J Naidu', 'Biosecurity Officer');
        $sched = ApSchedules::save(['name' => 'General 48', 'treatment_type' => 'general', 'dose_rate' => 48, 'exposure_hours' => 24, 'min_temp_c' => 21, 'compensation_allowed' => 1, 'topups_allowed' => 1]);
        $r = ApRequests::submitPublic(['customer_name' => 'PT', 'customer_email' => 'b@example.com', 'site_address' => 'Wharf', 'client_token' => bin2hex(random_bytes(5)),
            'consignments' => [['container_no' => 'MSKU0000001', 'commodity' => 'Logs', 'stated_volume_m3' => '33.2']]], [], '203.0.113.9');
        ApRequests::confirm($r['request_id'], [], 'a');
        $cid = (string)$this->db->fetchOne('SELECT id FROM ap_consignments WHERE request_id = ?', [$r['request_id']])['id'];
        $this->tid = ApRequests::createTreatment($r['request_id'], [$cid], ['scheduled_start' => '2026-12-10 06:00:00', 'site_lat' => -17.6, 'site_lng' => 177.45, 'technician_id' => $tech, 'officer_id' => $officer,
            'schedule_id' => $sched, 'rof_type' => 'general', 'enclosure_type' => 'container', 'fumigation_type' => 'ambient']);
    }

    private function file(string $name): string
    {
        $id = ApId::uuid();
        $this->db->insert('ap_files', ['id' => $id, 'purpose' => 'other', 'original_name' => $name, 'stored_name' => $id . '.jpg', 'mime' => 'image/jpeg', 'bytes' => 1234, 'created_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    public function testAttachmentsAreListedOnTheRecordWithName(): void
    {
        $f = $this->file('delivery-note.jpg');
        ApRof::attach($this->tid, $f, 'u1');
        $list = ApRof::document($this->tid)['F']['attachments'];
        $this->assertCount(1, $list);
        $this->assertSame($f, $list[0]['file_id']);
        $this->assertSame('delivery-note.jpg', $list[0]['name']);
        $this->assertSame('record', $list[0]['source']);
    }

    public function testEarlierReadingPhotosAreStillListed(): void
    {
        $f = $this->file('reading.jpg');
        $rs = ApId::uuid();
        $this->db->insert('ap_reading_sets', ['id' => $rs, 'treatment_id' => $this->tid, 'client_uuid' => ApId::uuid(), 'stage' => 'start_point', 'taken_at' => '2026-12-10 06:30:00', 'initials' => 'T', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->insert('ap_reading_set_files', ['id' => ApId::uuid(), 'reading_set_id' => $rs, 'file_id' => $f]);
        $list = ApRof::document($this->tid)['F']['attachments'];
        $this->assertSame('reading', $list[0]['source']);
    }

    public function testSeveralPhotosAreCombinedIntoOnePdfOnTheRecord(): void
    {
        $dir = sys_get_temp_dir() . '/ap_rofph_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $ids = [];
        foreach ([[400, 300], [300, 400], [500, 500]] as [$w, $h]) {
            $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 4, 4, $w / 2, $h / 2, random_int(0, 0xFFFFFF));
            $p = tempnam(sys_get_temp_dir(), 'rp'); imagejpeg($im, $p, 80);
            $ids[] = ApUploads::store(['name' => 'p.jpg', 'tmp_name' => $p, 'error' => 0], 'rof_photo', 'u1', 't')['file_id'];
        }
        $r = ApRof::attachPhotosPdf($this->tid, $ids, 'u1');
        $this->assertSame(3, $r['photos']);
        $list = ApRof::document($this->tid)['F']['attachments'];
        $this->assertCount(1, $list);
        $this->assertSame($r['file_id'], $list[0]['file_id']);
        $this->assertSame('application/pdf', $list[0]['mime']);
        $this->assertSame('.pdf', substr($list[0]['name'], -4));
        $threw = false;
        try { ApRof::attachPhotosPdf($this->tid, [], 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'at least one photo');
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testAnAttachmentCanBeDeletedAndUploadedAgain(): void
    {
        $dir = sys_get_temp_dir() . '/ap_rofdel_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $im = imagecreatetruecolor(200, 150); $p = tempnam(sys_get_temp_dir(), 'rd'); imagejpeg($im, $p, 80);
        $id = ApUploads::store(['name' => 'a.jpg', 'tmp_name' => $p, 'error' => 0], 'other', 'u1', 't')['file_id'];
        $path = (string)ApUploads::path($id);
        ApRof::attach($this->tid, $id, 'u1');
        $audit = [];
        ApTreatments::setAuditor(function (string $a, string $t, array $d) use (&$audit): void { $audit[] = $a; });
        ApRof::detach($this->tid, $id, 'u1');
        $this->assertSame([], ApRof::document($this->tid)['F']['attachments']);
        $this->assertFalse(is_file($path));
        $this->assertNull($this->db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$id]) ?: null);
        $this->assertContains('treatment.attachment_removed', $audit);
        $id2 = ApUploads::store(['name' => 'b.jpg', 'tmp_name' => $p, 'error' => 0], 'other', 'u1', 't')['file_id'];
        ApRof::attach($this->tid, $id2, 'u1');
        $this->assertCount(1, ApRof::document($this->tid)['F']['attachments']);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testOnlyPicturesCanBeAttachedToARecord(): void
    {
        $pdf = ApId::uuid();
        $this->db->insert('ap_files', ['id' => $pdf, 'purpose' => 'other', 'original_name' => 'scan.pdf', 'stored_name' => $pdf . '.pdf', 'mime' => 'application/pdf', 'bytes' => 1234, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $threw = false;
        try { ApRof::attach($this->tid, $pdf, 'u1'); } catch (InvalidArgumentException $e) { $threw = true; $msg = $e->getMessage(); }
        $this->assertTrue($threw, 'a PDF is refused');
        $this->assertStringContainsString('pictures', $msg);
        $this->assertSame([], ApRof::document($this->tid)['F']['attachments']);
        ApRof::attach($this->tid, $this->file('ok.jpg'), 'u1');
        $this->assertCount(1, ApRof::document($this->tid)['F']['attachments'], 'a picture is fine');
    }

    public function testOnlyTheRecordsTechnicianCanUploadToARecord(): void
    {
        $dir = sys_get_temp_dir() . '/ap_rofup_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $p = tempnam(sys_get_temp_dir(), 'ru'); $im = imagecreatetruecolor(20, 20); imagejpeg($im, $p);
        $id = ApUploads::store(['name' => 'a.jpg', 'tmp_name' => $p, 'error' => 0], 'other', 'u1', 't')['file_id'];
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'user_id' => 'u-other', 'full_name' => 'Other Tech', 'status' => 'active']);
        foreach (['u-office', 'u-other', ''] as $who) {
            $threw = false; $msg = '';
            try { ApRof::attach($this->tid, $id, $who); } catch (InvalidArgumentException $e) { $threw = true; $msg = $e->getMessage(); }
            $this->assertTrue($threw, 'attach refused for "' . $who . '"');
            $this->assertStringContainsString('technician', $msg);
            $threw = false;
            try { ApRof::attachPhotosPdf($this->tid, [$id], $who); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, 'photo PDF refused for "' . $who . '"');
        }
        $this->assertSame([], ApRof::document($this->tid)['F']['attachments']);
        $this->assertTrue(ApRof::document($this->tid, 'u1')['F']['can_upload'], 'the technician is offered the upload box');
        $this->assertFalse(ApRof::document($this->tid, 'u-office')['F']['can_upload']);
        ApRof::attach($this->tid, $id, 'u1');
        $this->assertCount(1, ApRof::document($this->tid)['F']['attachments']);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testOnlyTheRecordsTechnicianCanDeleteUploads(): void
    {
        $dir = sys_get_temp_dir() . '/ap_rofdel_' . bin2hex(random_bytes(3)); mkdir($dir);
        ApUploads::configure($this->db, $dir);
        $p = tempnam(sys_get_temp_dir(), 'ra'); $im = imagecreatetruecolor(20, 20); imagejpeg($im, $p);
        $id = ApUploads::store(['name' => 'wrong.jpg', 'tmp_name' => $p, 'error' => 0], 'other', 'u1', 't')['file_id'];
        ApRof::attach($this->tid, $id, 'u1');
        $this->assertTrue(ApRof::document($this->tid, 'u1')['F']['can_delete'], 'the technician sees the delete buttons');
        $this->assertFalse(ApRof::document($this->tid, 'u-office')['F']['can_delete'], 'nobody else does');
        $this->assertFalse(ApRof::document($this->tid)['F']['can_delete'], 'no viewer: no buttons');
        $this->db->insert('ap_technicians', ['id' => ApId::uuid(), 'user_id' => 'u-other', 'full_name' => 'Other Tech', 'status' => 'active']);
        foreach (['u-office', 'u-other', ''] as $who) {
            $threw = false;
            try { ApRof::detach($this->tid, $id, $who); } catch (InvalidArgumentException $e) { $threw = true; }
            $this->assertTrue($threw, 'refused for "' . $who . '"');
        }
        $this->assertCount(1, ApRof::document($this->tid)['F']['attachments'], 'still attached');
        ApRof::detach($this->tid, $id, 'u1');
        $this->assertSame([], ApRof::document($this->tid)['F']['attachments']);
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } } @rmdir($dir);
    }

    public function testReadingPhotosAndOtherRecordsFilesCannotBeDeletedHere(): void
    {
        $f = $this->file('reading.jpg');
        $rs = ApId::uuid();
        $this->db->insert('ap_reading_sets', ['id' => $rs, 'treatment_id' => $this->tid, 'client_uuid' => ApId::uuid(), 'stage' => 'start_point', 'taken_at' => '2026-12-10 06:30:00', 'initials' => 'T']);
        $this->db->insert('ap_reading_set_files', ['id' => ApId::uuid(), 'reading_set_id' => $rs, 'file_id' => $f]);
        $threw = false;
        try { ApRof::detach($this->tid, $f, 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'a photo taken with a reading is evidence, not an attachment');
        $this->assertNotNull($this->db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$f]) ?: null);
    }

    public function testUnknownFileAndLockedRecordAreRefused(): void
    {
        $threw = false;
        try { ApRof::attach($this->tid, ApId::uuid(), 'u1'); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'unknown file refused');
        $this->db->update('ap_treatments', ['locked_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$this->tid]);
        $threw = false;
        try { ApRof::attach($this->tid, $this->file('x.jpg'), 'u1'); } catch (ApLockedException $e) { $threw = true; }
        $this->assertTrue($threw, 'locked record refused');
    }

    public function testClosedRecordStillTakesAttachmentsEvenWhenSigned(): void
    {
        $this->db->update('ap_treatments', ['status' => 'closed', 'locked_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$this->tid]);
        ApRof::attach($this->tid, $this->file('after.jpg'), 'u1');
        $this->assertCount(1, ApRof::document($this->tid)['F']['attachments']);
    }

    public function testViewerEndpointAndRecordScreenWiring(): void
    {
        $api = $this->src('api/allpest/file.php');
        foreach (['module_bootstrap', 'ApAccess', 'meta', 'Content-Type', 'ApUploads::path'] as $n) { $this->assertTrue(str_contains($api, $n), "file.php has $n"); }
        $this->assertTrue(str_contains($this->src('api/allpest/rof.php'), "case 'attach'"), 'attach action');
        $v = $this->src('assets/js/nu-doc-viewer.js');
        $this->assertTrue(str_contains($v, 'spec.base'), 'the studio viewer can read from another file endpoint');
        $m = $this->src('modules/allpest_rof/allpest_rof.php');
        foreach (['NuViewer.openList', 'id="attfile"', "action: 'attach'", 'Section F', 'data-att', 'upload.php'] as $n) { $this->assertTrue(str_contains($m, $n), "record screen has $n"); }
        $this->assertTrue(!str_contains($m, 'm_photo') , 'no photo field in the reading modal');
        $this->assertTrue(!str_contains($this->src('assets/js/allpest/rof.js'), 'Take a photo of the instrument'), 'workspace no longer demands a photo');
    }

    public function testEquilibriumBadgeIsGreenAtOrBelow15AndRedAbove(): void
    {
        $m = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertTrue(str_contains($m, 'function eqBadge') && str_contains($m, '<= 15') && str_contains($m, 'eq-ok') && str_contains($m, 'eq-bad'), 'badge helper');
        $css = $this->src('assets/css/allpest-studio.css');
        $this->assertTrue(str_contains($css, 'eq-ok') && str_contains($css, 'eq-bad'), 'badge colours');
    }
}
