<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApTechnicians', 'ApSignatureImage'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** A technician's signature: a photo or scan of it on paper becomes a clean transparent PNG kept on their profile. */
final class ApTechnicianSignatureTest extends TestCase
{
    private ApTestDb $db;
    private string $dir;

    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->dir = sys_get_temp_dir() . '/ap_sig_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        ApUploads::configure($this->db, $this->dir);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($this->dir);
    }

    /** A pen stroke on off-white paper with a little grey shading, as a phone photo would give. */
    private function photo(string $type = 'jpeg', bool $blank = false): string
    {
        $im = imagecreatetruecolor(800, 400);
        imagefill($im, 0, 0, imagecolorallocate($im, 244, 243, 238));
        imagefilledrectangle($im, 0, 0, 800, 60, imagecolorallocate($im, 226, 225, 220));   // shadow band
        if (!$blank) {
            imagesetthickness($im, 6);
            $ink = imagecolorallocate($im, 20, 30, 90);
            imageline($im, 200, 250, 420, 150, $ink);
            imageline($im, 420, 150, 600, 260, $ink);
        }
        ob_start();
        $type === 'png' ? imagepng($im) : imagejpeg($im, null, 90);
        return (string)ob_get_clean();
    }

    private function tech(): string
    {
        return ApTechnicians::save(['full_name' => 'Sam Rao', 'registration_no' => 'R-1', 'registration_expiry' => '2027-09-01'], null);
    }

    public function testPhotoBecomesTransparentPngCroppedToTheInk(): void
    {
        $png = ApSignatureImage::fromPhoto($this->photo());
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $im = imagecreatefromstring($png);
        $w = imagesx($im); $h = imagesy($im);
        $this->assertLessThan(500, $w);                                            // cropped from 800 wide to the stroke
        $this->assertLessThan(250, $h);
        $this->assertGreaterThan(100, ((imagecolorat($im, 1, 1) >> 24) & 0x7F));   // the paper corner is transparent
        $opaque = 0;
        for ($y = 0; $y < $h; $y++) { for ($x = 0; $x < $w; $x++) { if (((imagecolorat($im, $x, $y) >> 24) & 0x7F) < 40) { $opaque++; } } }
        $this->assertGreaterThan(300, $opaque);                                    // the stroke stays
    }

    public function testPngPhotoAndLongEdgeLimit(): void
    {
        $big = imagecreatetruecolor(2400, 1200);
        imagefill($big, 0, 0, imagecolorallocate($big, 255, 255, 255));
        imagesetthickness($big, 12);
        imageline($big, 100, 1000, 2300, 200, imagecolorallocate($big, 0, 0, 0));
        ob_start(); imagepng($big); $bytes = (string)ob_get_clean();
        $im = imagecreatefromstring(ApSignatureImage::fromPhoto($bytes));
        $this->assertLessThanOrEqual(600, max(imagesx($im), imagesy($im)));
    }

    public function testBlankPaperAndNonImagesAreRefused(): void
    {
        foreach ([$this->photo('jpeg', true), 'not an image at all', ''] as $bad) {
            $msg = '';
            try { ApSignatureImage::fromPhoto($bad); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
            $this->assertNotSame('', $msg);
        }
    }

    public function testOversizedFileIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApSignatureImage::fromPhoto(str_repeat('x', 9 * 1048576));
    }

    public function testSetSignatureStoresTheFileAndPointsTheProfileAtIt(): void
    {
        $id = $this->tech();
        $fid = ApTechnicians::setSignature($id, ApSignatureImage::fromPhoto($this->photo()), 'admin', 'test');
        $this->assertSame($fid, $this->db->fetchOne('SELECT signature_file_id FROM ap_technicians WHERE id = ?', [$id])['signature_file_id']);
        $f = $this->db->fetchOne('SELECT purpose, mime FROM ap_files WHERE id = ?', [$fid]);
        $this->assertSame('signature', $f['purpose']);
        $this->assertSame('image/png', $f['mime']);
    }

    public function testReplacingKeepsTheOldFileBecauseSignedRecordsPointAtIt(): void
    {
        $id = $this->tech();
        $a = ApTechnicians::setSignature($id, ApSignatureImage::fromPhoto($this->photo()), 'admin', 'test');
        $b = ApTechnicians::setSignature($id, ApSignatureImage::fromPhoto($this->photo('png')), 'admin', 'test');
        $this->assertNotSame($a, $b);
        $this->assertNotNull($this->db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$a]));
        $this->assertSame($b, $this->db->fetchOne('SELECT signature_file_id FROM ap_technicians WHERE id = ?', [$id])['signature_file_id']);
    }

    public function testUnknownTechnicianIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApTechnicians::setSignature('nope', ApSignatureImage::fromPhoto($this->photo()), 'admin', 'test');
    }

    public function testRemoveClearsTheLinkOnly(): void
    {
        $id = $this->tech();
        $fid = ApTechnicians::setSignature($id, ApSignatureImage::fromPhoto($this->photo()), 'admin', 'test');
        ApTechnicians::clearSignature($id);
        $this->assertNull($this->db->fetchOne('SELECT signature_file_id FROM ap_technicians WHERE id = ?', [$id])['signature_file_id']);
        $this->assertNotNull($this->db->fetchOne('SELECT id FROM ap_files WHERE id = ?', [$fid]));
    }

    public function testApiAndScreenOfferUploadAndDraw(): void
    {
        $api = $this->src('api/allpest/technicians.php');
        $this->assertStringContainsString("case 'set_signature'", $api);
        $this->assertStringContainsString("case 'clear_signature'", $api);
        $this->assertStringContainsString('ApAccess::guard(\'admin.technicians\')', $api);
        $ui = $this->src('modules/allpest_technicians/allpest_technicians.php');
        $this->assertStringContainsString('data-act="sig"', $ui);
        $this->assertStringContainsString('type="file" accept="image/*"', $ui);
        $this->assertStringContainsString('ApSignPad', $ui);
    }
}
