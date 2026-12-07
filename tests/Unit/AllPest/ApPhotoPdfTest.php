<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApId.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApSchema.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApUploads.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApPhotoPdf.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApSettings.php';

final class ApPhotoPdfTest extends TestCase
{
    private ApTestDb $db;
    private string $dir;
    /** @var string[] */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        $this->dir = sys_get_temp_dir() . '/ap_pp_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        ApUploads::configure($this->db, $this->dir);
        ApPhotoPdf::setGhostscript(null);
    }

    protected function tearDown(): void
    {
        foreach (array_merge($this->tmp, glob($this->dir . '/{,.}*', GLOB_BRACE) ?: []) as $f) { if (is_file($f)) { @unlink($f); } }
        @rmdir($this->dir);
        ApPhotoPdf::setGhostscript(null);
    }

    private function photo(int $w, int $h, string $name = 'p.jpg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 40; $i++) { imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), random_int(0, 0xFFFFFF)); }
        ob_start(); imagejpeg($im, null, 95); $bytes = (string)ob_get_clean();
        $p = tempnam(sys_get_temp_dir(), 'pp'); file_put_contents($p, $bytes); $this->tmp[] = $p;
        return ApUploads::store(['name' => $name, 'tmp_name' => $p, 'error' => 0], 'other', 'u', 'test')['file_id'];
    }

    public function testManyPhotosBecomeOnePdfWithOnePagePerPhoto(): void
    {
        $ids = [$this->photo(800, 600), $this->photo(600, 900), $this->photo(1200, 1200)];
        $r = ApPhotoPdf::build($ids, 'builtin', 1);
        $this->assertStringStartsWith('%PDF-', $r['bytes']);
        $this->assertSame('builtin', $r['engine']);
        $this->assertSame(3, $r['pages']);
        $this->assertSame(3, preg_match_all('#/Type\s*/Page\b#', $r['bytes']));
        $this->assertSame(3, substr_count($r['bytes'], '/DCTDecode'));
        $this->assertStringContainsString('%%EOF', $r['bytes']);
    }

    public function testThePhotosAreNotRecompressed(): void
    {
        $id = $this->photo(800, 600);
        $jpeg = (string)file_get_contents((string)ApUploads::path($id));
        $r = ApPhotoPdf::build([$id], 'builtin', 1);
        $this->assertStringContainsString($jpeg, $r['bytes'], 'the stored JPEG is embedded as is');
        $this->assertLessThan(strlen($jpeg) + 2000, strlen($r['bytes']));
    }

    public function testTheCrossReferenceTableIsExact(): void
    {
        $r = ApPhotoPdf::build([$this->photo(400, 300), $this->photo(300, 400)], 'builtin');
        $b = $r['bytes'];
        preg_match('#startxref\s+(\d+)\s+%%EOF#', $b, $m);
        $this->assertSame('xref', substr($b, (int)$m[1], 4));
        preg_match('#xref\s+0 (\d+)\s#', substr($b, (int)$m[1]), $n);
        $count = (int)$n[1];
        $lines = preg_split('#\r?\n#', substr($b, (int)$m[1]));
        for ($i = 1; $i < $count; $i++) {
            $off = (int)substr($lines[2 + $i], 0, 10);
            $this->assertMatchesRegularExpression('#^' . $i . ' 0 obj#', substr($b, $off, 12), "object $i offset");
        }
    }

    public function testSixAndFourToAPageAndTheDefaultIsTen(): void
    {
        $ids = [];
        for ($i = 0; $i < 13; $i++) { $ids[] = $this->photo(1600, 1200); }
        $this->assertSame(2, ApPhotoPdf::build($ids, 'builtin')['pages'], 'the default is 10 a page: 13 photos make 2 pages');
        $this->assertSame(1, ApPhotoPdf::build(array_slice($ids, 0, 10), 'builtin')['pages'], 'ten photos fit one page by default');
        $r = ApPhotoPdf::build($ids, 'builtin', 6);
        $this->assertSame(3, $r['pages'], '13 photos at 6 a page');
        $this->assertSame(13, $r['photos']);
        $this->assertSame(3, preg_match_all('#/Type\s*/Page\b#', $r['bytes']));
        $this->assertSame(13, substr_count($r['bytes'], '/DCTDecode'));
        $four = ApPhotoPdf::build($ids, 'builtin', 4);
        $this->assertSame(4, $four['pages']);
        $one = ApPhotoPdf::build($ids, 'builtin', 1);
        $this->assertSame(13, $one['pages']);
        $this->assertLessThan(strlen($one['bytes']) * 0.5, strlen($r['bytes']), 'shrunk to the size they are shown at');
        $this->assertLessThan(strlen($four['bytes']), strlen($r['bytes']), 'six to a page is smaller than four');
    }

    public function testEightToAPageTurnsThePageToSuitTheShotsAndKeepsThemBig(): void
    {
        $tall = []; $wide = [];
        for ($i = 0; $i < 8; $i++) { $tall[] = $this->photo(1200, 1600); $wide[] = $this->photo(1600, 1200); }
        $t = ApPhotoPdf::build($tall, 'builtin', 8);
        $w = ApPhotoPdf::build($wide, 'builtin', 8);
        $this->assertSame(1, $t['pages']);
        $this->assertSame(1, $w['pages']);
        $this->assertStringContainsString('/MediaBox [0 0 842 595]', $t['bytes'], 'tall photos: landscape page, 4 across and 2 down');
        $this->assertStringContainsString('/MediaBox [0 0 595 842]', $w['bytes'], 'wide photos: portrait page, 2 across and 4 down');
        $this->assertSame(2, ApPhotoPdf::build(array_merge($tall, [$this->photo(1200, 1600)]), 'builtin', 8)['pages']);
        // the biggest the photo can be drawn: a tall shot in a 4 x 2 landscape grid is wider than in a 2 x 3 portrait grid cell
        $this->assertGreaterThan(185.0, $this->firstImageWidth($t['bytes']));
        $this->assertGreaterThan(160.0, $this->firstImageWidth($w['bytes']));
    }

    private function firstImageWidth(string $pdf): float
    {
        preg_match('#q ([\d.]+) 0 0 ([\d.]+) #', $pdf, $m);
        return (float)$m[1];
    }

    public function testTenToAPageUsesFiveAcrossOnALandscapePageOrFiveDownOnAPortraitPage(): void
    {
        $tall = []; $wide = [];
        for ($i = 0; $i < 10; $i++) { $tall[] = $this->photo(1200, 1600); $wide[] = $this->photo(1600, 1200); }
        $t = ApPhotoPdf::build($tall, 'builtin', 10);
        $w = ApPhotoPdf::build($wide, 'builtin', 10);
        $this->assertSame(1, $t['pages']);
        $this->assertSame(1, $w['pages']);
        $this->assertStringContainsString('/MediaBox [0 0 842 595]', $t['bytes'], 'tall photos: landscape page, 5 across and 2 down');
        $this->assertStringContainsString('/MediaBox [0 0 595 842]', $w['bytes'], 'wide photos: portrait page, 2 across and 5 down');
        $this->assertSame(10, substr_count($t['bytes'], '/DCTDecode'));
        $this->assertSame(2, ApPhotoPdf::build(array_merge($tall, [$this->photo(1200, 1600)]), 'builtin', 10)['pages']);
        $this->assertLessThan(strlen(ApPhotoPdf::build($tall, 'builtin', 8)['bytes']), strlen($t['bytes']), 'ten to a page is smaller than eight');
    }

    public function testThePerPageChoiceComesFromTheSettingAndFallsBackToTen(): void
    {
        $this->assertSame(10, ApPhotoPdf::configured(), 'nothing saved: ten');
        ApSettings::set('photos.per_page', '6');
        $this->assertSame(6, ApPhotoPdf::configured());
        ApSettings::set('photos.per_page', '7');
        $this->assertSame(10, ApPhotoPdf::configured(), 'a value that is not on offer is ignored');
        $this->assertSame(8, ApPhotoPdf::choose('8'), 'a choice made at upload time wins');
        $this->assertSame(10, ApPhotoPdf::choose(''), 'no choice: the setting (not valid, so ten)');
        ApSettings::set('photos.per_page', '6');
        $this->assertSame(6, ApPhotoPdf::choose(''), 'no choice: the setting');
        $this->assertSame(6, ApPhotoPdf::choose('3'), 'not on offer: the setting');
        $this->assertSame([4, 6, 8, 10], ApPhotoPdf::CHOICES);
    }

    public function testStorePdfWithoutAChoiceUsesTheSetting(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) { $ids[] = $this->photo(1200, 900); }
        ApSettings::set('photos.per_page', '4');
        $this->assertSame(2, ApPhotoPdf::storePdf($ids, 'a.pdf', 'photo_pdf', 'u', 'test')['pages'], 'setting 4: five photos need two pages');
        $this->assertSame(1, ApPhotoPdf::storePdf($ids, 'b.pdf', 'photo_pdf', 'u', 'test', null, 8)['pages'], 'an explicit choice beats the setting');
    }

    public function testPhotosPerPageMustBeOneTwoFourOrSix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApPhotoPdf::build([$this->photo(300, 300)], 'builtin', 3);
    }

    public function testBadInputIsRefused(): void
    {
        foreach ([[], ['nope-id']] as $ids) {
            try { ApPhotoPdf::build($ids, 'builtin'); $this->fail('expected refusal'); } catch (InvalidArgumentException $e) { $this->assertNotSame('', $e->getMessage()); }
        }
        $p = tempnam(sys_get_temp_dir(), 'pp'); file_put_contents($p, "%PDF-1.4\n%%EOF"); $this->tmp[] = $p;
        $pdf = ApUploads::store(['name' => 'a.pdf', 'tmp_name' => $p, 'error' => 0], 'other', 'u', 't')['file_id'];
        $this->expectException(InvalidArgumentException::class);
        ApPhotoPdf::build([$pdf], 'builtin');
    }

    public function testAtMostFiftyPhotos(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApPhotoPdf::build(array_fill(0, 51, 'x'), 'builtin');
    }

    public function testGhostscriptIsUsedOnlyWhenItMakesTheFileSmaller(): void
    {
        $ids = [$this->photo(800, 600)];
        $plain = ApPhotoPdf::build($ids, 'builtin');
        ApPhotoPdf::setGhostscript(fn (string $pdf): ?string => '%PDF-1.4 tiny');
        $smaller = ApPhotoPdf::build($ids, 'builtin');
        $this->assertSame('%PDF-1.4 tiny', $smaller['bytes']);
        $this->assertTrue($smaller['compressed']);
        ApPhotoPdf::setGhostscript(fn (string $pdf): ?string => $pdf . str_repeat('x', 100));
        $this->assertSame($plain['bytes'], ApPhotoPdf::build($ids, 'builtin')['bytes'], 'a bigger result is thrown away');
        ApPhotoPdf::setGhostscript(fn (string $pdf): ?string => 'not a pdf');
        $this->assertSame($plain['bytes'], ApPhotoPdf::build($ids, 'builtin')['bytes'], 'a non-PDF result is thrown away');
        ApPhotoPdf::setGhostscript(function (string $pdf): ?string { throw new RuntimeException('gs crashed'); });
        $this->assertSame($plain['bytes'], ApPhotoPdf::build($ids, 'builtin')['bytes'], 'a failing Ghostscript never loses the PDF');
    }

    public function testTheResultIsStoredAsAFileAndReadable(): void
    {
        $ids = [$this->photo(500, 400), $this->photo(400, 500)];
        $r = ApPhotoPdf::storePdf($ids, 'Job photos.pdf', 'photo_pdf', 'u-tech', 'test', 'builtin');
        $row = $this->db->fetchOne('SELECT * FROM ap_files WHERE id = ?', [$r['file_id']]);
        $this->assertSame('application/pdf', $row['mime']);
        $this->assertSame('Job photos.pdf', $row['original_name']);
        $this->assertSame('photo_pdf', $row['purpose']);
        $this->assertStringStartsWith('%PDF-', (string)file_get_contents((string)ApUploads::path($r['file_id'])));
        $this->assertSame(2, $r['photos']);
    }

    public function testAutoUsesBuiltInWhenImagickIsMissing(): void
    {
        $r = ApPhotoPdf::build([$this->photo(300, 300)]);
        $this->assertSame(extension_loaded('imagick') ? 'imagick' : 'builtin', $r['engine']);
        $this->assertStringStartsWith('%PDF-', $r['bytes']);
    }
}
