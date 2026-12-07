<?php
declare(strict_types=1);

require_once __DIR__ . '/ApUploads.php';

/**
 * Many photos in, one compressed PDF out. The photos are files already stored by ApUploads (JPEG, long edge <= 1600 px, EXIF stripped).
 * Engines: Imagick when the extension is loaded, otherwise a small built-in writer that embeds each stored JPEG as it is (no re-encoding).
 * Ghostscript (gs) then squeezes the PDF further when it is installed; its result is kept only if it is a smaller, valid PDF.
 */
final class ApPhotoPdf
{
    public const MAX_PHOTOS = 50;

    /** @var (callable(string):?string)|null null = use the real gs binary when there is one */
    private static $gs = null;
    private static bool $gsOverridden = false;

    /** Replace the Ghostscript step (tests). null restores the real one. @param (callable(string):?string)|null $fn */
    public static function setGhostscript(?callable $fn): void
    {
        self::$gs = $fn;
        self::$gsOverridden = $fn !== null;
    }

    /**
     * @param string[] $fileIds ap_files ids of JPEG photos, in page order
     * @param string|null $engine 'imagick' | 'builtin' | null = best available
     * @return array{bytes:string,engine:string,pages:int,compressed:bool}
     */
    public static function build(array $fileIds, ?string $engine = null): array
    {
        $fileIds = array_values(array_filter(array_map('strval', $fileIds), fn (string $s): bool => $s !== ''));
        if (count($fileIds) < 1) { throw new InvalidArgumentException('Choose at least one photo.'); }
        if (count($fileIds) > self::MAX_PHOTOS) { throw new InvalidArgumentException('At most ' . self::MAX_PHOTOS . ' photos can go into one PDF.'); }
        $photos = [];
        foreach ($fileIds as $id) {
            $path = ApUploads::path($id);
            if ($path === null || !is_file($path)) { throw new InvalidArgumentException('A photo was not uploaded correctly. Upload it again.'); }
            $raw = (string)file_get_contents($path);
            $info = self::jpegInfo($raw);
            if ($info === null) { throw new InvalidArgumentException('Only photos can be combined into a PDF.'); }
            $photos[] = ['path' => $path, 'raw' => $raw] + $info;
        }

        $use = $engine ?? (extension_loaded('imagick') ? 'imagick' : 'builtin');
        $bytes = null;
        if ($use === 'imagick') {
            try { $bytes = self::withImagick($photos); } catch (Throwable $e) { error_log('[allpest photo pdf] imagick failed, using the built-in writer: ' . $e->getMessage()); $use = 'builtin'; }
        }
        if ($bytes === null) { $bytes = self::builtin($photos); $use = 'builtin'; }

        $compressed = false;
        try {
            $smaller = self::ghostscript($bytes);
            if ($smaller !== null && strncmp($smaller, '%PDF-', 5) === 0 && strlen($smaller) < strlen($bytes)) { $bytes = $smaller; $compressed = true; }
        } catch (Throwable $e) {
            error_log('[allpest photo pdf] ghostscript failed: ' . $e->getMessage());
        }
        return ['bytes' => $bytes, 'engine' => $use, 'pages' => count($photos), 'compressed' => $compressed];
    }

    /**
     * Build the PDF and keep it as a stored file.
     * @param string[] $fileIds
     * @return array{file_id:string,bytes:int,sha256:string,pages:int}
     */
    public static function storePdf(array $fileIds, string $name, string $purpose, string $userOrIp, string $device, ?string $engine = null): array
    {
        $r = self::build($fileIds, $engine);
        $s = ApUploads::storeBytes($r['bytes'], 'pdf', 'application/pdf', $name, $purpose, $userOrIp, $device);
        return $s + ['pages' => $r['pages']];
    }

    /** @return array{w:int,h:int,comps:int}|null */
    private static function jpegInfo(string $raw): ?array
    {
        if (strncmp($raw, "\xFF\xD8", 2) !== 0) { return null; }
        $i = 2; $n = strlen($raw);
        while ($i + 9 < $n) {
            if ($raw[$i] !== "\xFF") { $i++; continue; }
            $m = ord($raw[$i + 1]);
            if ($m === 0xFF) { $i++; continue; }
            if ($m === 0xD8 || ($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) { $i += 2; continue; }
            $len = (ord($raw[$i + 2]) << 8) | ord($raw[$i + 3]);
            if (in_array($m, [0xC0, 0xC1, 0xC2], true)) {
                $h = (ord($raw[$i + 5]) << 8) | ord($raw[$i + 6]);
                $w = (ord($raw[$i + 7]) << 8) | ord($raw[$i + 8]);
                $c = ord($raw[$i + 9]);
                return $w > 0 && $h > 0 && in_array($c, [1, 3], true) ? ['w' => $w, 'h' => $h, 'comps' => $c] : null;
            }
            $i += 2 + $len;
        }
        return null;
    }

    /** One A4 page per photo (portrait or landscape to suit it), the photo scaled to fit inside a 20 pt margin and centred. */
    private static function builtin(array $photos): string
    {
        $objs = [];                       // object number => body
        $n = count($photos);
        $kids = [];
        // 1 catalog, 2 pages, then per photo: page, contents, image
        for ($k = 0; $k < $n; $k++) { $kids[] = (3 + $k * 3) . ' 0 R'; }
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        foreach ($photos as $k => $p) {
            [$pw, $ph] = $p['w'] > $p['h'] ? [842, 595] : [595, 842];
            $box = 20.0;
            $scale = min(($pw - 2 * $box) / $p['w'], ($ph - 2 * $box) / $p['h']);
            $dw = $p['w'] * $scale; $dh = $p['h'] * $scale;
            $x = ($pw - $dw) / 2; $y = ($ph - $dh) / 2;
            $page = 3 + $k * 3; $content = $page + 1; $img = $page + 2;
            $stream = sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /Im0 Do Q", $dw, $dh, $x, $y);
            $objs[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pw $ph] /Resources << /XObject << /Im0 $img 0 R >> >> /Contents $content 0 R >>";
            $objs[$content] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
            $objs[$img] = '<< /Type /XObject /Subtype /Image /Width ' . $p['w'] . ' /Height ' . $p['h'] . ' /ColorSpace /' . ($p['comps'] === 1 ? 'DeviceGray' : 'DeviceRGB')
                . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($p['raw']) . " >>\nstream\n" . $p['raw'] . "\nendstream";
        }
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        ksort($objs);
        foreach ($objs as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "$num 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $count = count($objs) + 1;
        $out .= "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($offsets as $off) { $out .= sprintf("%010d 00000 n \n", $off); }
        $out .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $out;
    }

    private static function withImagick(array $photos): string
    {
        $pdf = new Imagick();
        foreach ($photos as $p) {
            $im = new Imagick($p['path']);
            $im->setImageUnits(Imagick::RESOLUTION_PIXELSPERINCH);
            $im->setImageResolution(150, 150);
            $im->setImageFormat('jpeg');
            $im->setImageCompression(Imagick::COMPRESSION_JPEG);
            $im->setImageCompressionQuality(75);
            $im->stripImage();
            $pdf->addImage($im);
            $im->clear();
        }
        $pdf->setImageFormat('pdf');
        $pdf->setCompression(Imagick::COMPRESSION_JPEG);
        $pdf->setImageCompressionQuality(75);
        $bytes = $pdf->getImagesBlob();
        $pdf->clear();
        if (strncmp($bytes, '%PDF-', 5) !== 0) { throw new RuntimeException('Imagick did not produce a PDF.'); }
        return $bytes;
    }

    /** @return string|null the squeezed PDF, or null when Ghostscript is not available */
    private static function ghostscript(string $pdf): ?string
    {
        if (self::$gsOverridden) { return (self::$gs)($pdf); }
        if (!function_exists('proc_open') || in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) { return null; }
        $bin = null;
        foreach (['/usr/bin/gs', '/usr/local/bin/gs', '/bin/gs'] as $c) { if (is_executable($c)) { $bin = $c; break; } }
        if ($bin === null) { return null; }
        $in = tempnam(sys_get_temp_dir(), 'appdf'); $out = $in . '.out.pdf';
        try {
            file_put_contents($in, $pdf);
            $cmd = [$bin, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4', '-dPDFSETTINGS=/ebook', '-dNOPAUSE', '-dQUIET', '-dBATCH', '-sOutputFile=' . $out, $in];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) { return null; }
            stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
            if (proc_close($proc) !== 0 || !is_file($out)) { return null; }
            return (string)file_get_contents($out);
        } finally {
            @unlink($in); @unlink($out);
        }
    }
}
