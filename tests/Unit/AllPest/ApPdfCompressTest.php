<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApId.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApSchema.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApUploads.php';
require_once dirname(__DIR__, 3) . '/core/allpest/ApPdfCompress.php';

final class ApPdfCompressTest extends TestCase
{
    private ApTestDb $db;
    private string $dir;
    /** @var string[] */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        $this->dir = sys_get_temp_dir() . '/ap_pc_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        ApUploads::configure($this->db, $this->dir);
        ApPdfCompress::setRunner(null);
    }

    protected function tearDown(): void
    {
        ApPdfCompress::setRunner(null);
        foreach (array_merge($this->tmp, glob($this->dir . '/{,.}*', GLOB_BRACE) ?: []) as $f) { if (is_file($f)) { @unlink($f); } }
        @rmdir($this->dir);
    }

    private function bigPdf(int $kb = 600): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n" . str_repeat('x', $kb * 1024) . "\ntrailer\n<< >>\n%%EOF\n";
    }

    public function testASmallerValidResultIsKept(): void
    {
        $pdf = $this->bigPdf();
        ApPdfCompress::setRunner(fn (string $in): ?string => "%PDF-1.4\nsmall\n%%EOF\n");
        $out = ApPdfCompress::shrink($pdf);
        $this->assertLessThan(strlen($pdf) * 0.5, strlen($out));
        $this->assertSame('%PDF-', substr($out, 0, 5));
    }

    public function testTheOriginalIsKeptWhenCompressionDoesNotHelpOrGoesWrong(): void
    {
        $pdf = $this->bigPdf();
        ApPdfCompress::setRunner(fn (string $in): ?string => $in . 'more');
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'bigger is refused');
        ApPdfCompress::setRunner(fn (string $in): ?string => substr($in, 0, (int)(strlen($in) * 0.95)));
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'a saving under 15% is not worth rewriting the file');
        ApPdfCompress::setRunner(fn (string $in): ?string => 'not a pdf');
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'garbage is refused');
        ApPdfCompress::setRunner(fn (string $in): ?string => "%PDF-1.4\ncut off, no end marker\n");
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'a truncated file is refused');
        ApPdfCompress::setRunner(fn (string $in): ?string => null);
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'no Ghostscript on the server');
        ApPdfCompress::setRunner(function (string $in): ?string { throw new RuntimeException('gs crashed'); });
        $this->assertSame($pdf, ApPdfCompress::shrink($pdf), 'a crash never loses the upload');
    }

    public function testSmallPdfsAreNotTouched(): void
    {
        $called = false;
        ApPdfCompress::setRunner(function (string $in) use (&$called): ?string { $called = true; return "%PDF-1.4\nx\n%%EOF\n"; });
        $small = $this->bigPdf(50);
        $this->assertSame($small, ApPdfCompress::shrink($small));
        $this->assertFalse($called, 'under 200 KB: nothing to gain');
    }

    public function testAnUploadedPdfIsStoredCompressed(): void
    {
        ApPdfCompress::setRunner(fn (string $in): ?string => "%PDF-1.4\nsmall\n%%EOF\n");
        $p = tempnam(sys_get_temp_dir(), 'up'); $this->tmp[] = $p;
        file_put_contents($p, $this->bigPdf(900));
        $r = ApUploads::store(['name' => 'bill-of-lading.pdf', 'tmp_name' => $p, 'error' => 0], 'other', 'u', 'test');
        $this->assertLessThan(10000, $r['bytes'], 'the stored copy is the small one');
        $row = $this->db->fetchOne('SELECT mime, bytes FROM ap_files WHERE id = ?', [$r['file_id']]);
        $this->assertSame('application/pdf', $row['mime']);
        $this->assertSame($r['bytes'], (int)$row['bytes']);
        $this->assertStringStartsWith('%PDF-', (string)file_get_contents((string)ApUploads::path($r['file_id'])));
    }

    public function testWithoutGhostscriptAnUploadedPdfIsStoredAsItWas(): void
    {
        ApPdfCompress::setRunner(fn (string $in): ?string => null);
        $p = tempnam(sys_get_temp_dir(), 'up'); $this->tmp[] = $p;
        $pdf = $this->bigPdf(300); file_put_contents($p, $pdf);
        $r = ApUploads::store(['name' => 'a.pdf', 'tmp_name' => $p, 'error' => 0], 'other', 'u', 'test');
        $this->assertSame(strlen($pdf), $r['bytes']);
    }
}
