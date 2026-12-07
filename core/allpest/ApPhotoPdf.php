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
    public const PER_PAGE = [1, 2, 4, 6, 8, 10];
    /** What staff can pick: photos to a page. The setting and the upload choice both use these. */
    public const CHOICES = [4, 6, 8, 10];
    public const DEFAULT_PER_PAGE = 8;
    private const CELL_PX = 800;   // longest side of a photo placed 2 or 4 to a page (about 150 dpi at that size)
    private const CELL_PX_SIX = 650;
    private const CELL_PX_EIGHT = 560;
    private const CELL_PX_TEN = 480;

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
     * @param string|null $engine 'imagick' | 'builtin' | null = best available (Imagick only for one photo per page)
     * @param int $perPage photos on each A4 page: 1, 2, 4 (2 x 2), 6, 8 or 10 (the page turns to suit the shots)
     * @return array{bytes:string,engine:string,pages:int,photos:int,compressed:bool}
     */
    /** Photos to a page saved in Settings (photos.per_page); eight when nothing valid is saved. */
    public static function configured(): int
    {
        try {
            require_once __DIR__ . '/ApSettings.php';
            $v = (int)ApSettings::get('photos.per_page', '');
        } catch (Throwable $e) { return self::DEFAULT_PER_PAGE; }
        return in_array($v, self::CHOICES, true) ? $v : self::DEFAULT_PER_PAGE;
    }

    /** A choice made when uploading (4, 6, 8 or 10), else the setting. @param mixed $value */
    public static function choose($value): int
    {
        $v = (int)$value;
        return in_array($v, self::CHOICES, true) ? $v : self::configured();
    }

    public static function build(array $fileIds, ?string $engine = null, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        if (!in_array($perPage, self::PER_PAGE, true)) { throw new InvalidArgumentException('Photos per page must be 1, 2, 4, 6, 8 or 10.'); }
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

        $use = $engine ?? (extension_loaded('imagick') && $perPage === 1 ? 'imagick' : 'builtin');
        if ($perPage > 1) { $use = 'builtin'; }
        $bytes = null;
        if ($use === 'imagick') {
            try { $bytes = self::withImagick($photos); } catch (Throwable $e) { error_log('[allpest photo pdf] imagick failed, using the built-in writer: ' . $e->getMessage()); $use = 'builtin'; }
        }
        if ($bytes === null) { $bytes = self::builtin($photos, $perPage); $use = 'builtin'; }

        $compressed = false;
        try {
            $smaller = self::ghostscript($bytes);
            if ($smaller !== null && strncmp($smaller, '%PDF-', 5) === 0 && strlen($smaller) < strlen($bytes)) { $bytes = $smaller; $compressed = true; }
        } catch (Throwable $e) {
            error_log('[allpest photo pdf] ghostscript failed: ' . $e->getMessage());
        }
        return ['bytes' => $bytes, 'engine' => $use, 'pages' => (int)ceil(count($photos) / $perPage), 'photos' => count($photos), 'compressed' => $compressed];
    }

    /**
     * Build the PDF and keep it as a stored file.
     * @param string[] $fileIds
     * @return array{file_id:string,bytes:int,sha256:string,pages:int,photos:int}
     */
    public static function storePdf(array $fileIds, string $name, string $purpose, string $userOrIp, string $device, ?string $engine = null, ?int $perPage = null): array
    {
        $r = self::build($fileIds, $engine, $perPage ?? self::configured());
        $s = ApUploads::storeBytes($r['bytes'], 'pdf', 'application/pdf', $name, $purpose, $userOrIp, $device);
        return $s + ['pages' => $r['pages'], 'photos' => $r['photos']];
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

    /**
     * A4 pages (portrait; one photo to a page uses landscape for a wide photo). With several photos to a page they sit in a grid, each scaled
     * to fit its cell and centred, and are first shrunk to about 150 dpi at that size so the PDF stays small. One to a page embeds the stored JPEG as it is.
     */
    private static function builtin(array $photos, int $perPage): string
    {
        // 6, 8 and 10 to a page: mostly tall shots go on a landscape page (more across), mostly wide shots on a portrait page (more down), so the photos stay as big as they can
        $tall = count(array_filter($photos, fn (array $p): bool => $p['h'] > $p['w'])) * 2 > count($photos);
        $landscapePage = $perPage >= 6 && $tall;
        $cols = $perPage >= 4 ? 2 : 1;
        if ($landscapePage) { $cols = intdiv($perPage, 2); }
        $rowsPer = (int)($perPage / $cols);
        $margin = 24.0; $gap = 12.0;
        $pages = array_chunk($photos, $perPage);
        $objs = [];
        $kids = [];
        $next = 3 + count($pages);      // 1 catalog, 2 pages, 3.. one page object each, then per-page contents and images
        foreach ($pages as $pi => $group) { $kids[] = (3 + $pi) . ' 0 R'; }
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        foreach ($pages as $pi => $group) {
            [$pw, $ph] = (($perPage === 1 && $group[0]['w'] > $group[0]['h']) || $landscapePage) ? [842, 595] : [595, 842];
            $cellW = ($pw - 2 * $margin - ($cols - 1) * $gap) / $cols;
            $cellH = ($ph - 2 * $margin - ($rowsPer - 1) * $gap) / $rowsPer;
            $xobj = []; $stream = '';
            foreach ($group as $k => $p) {
                $img = $perPage > 1 ? self::shrink($p, $perPage >= 10 ? self::CELL_PX_TEN : ($perPage >= 8 ? self::CELL_PX_EIGHT : ($perPage >= 6 ? self::CELL_PX_SIX : self::CELL_PX))) : $p;
                $scale = min($cellW / $img['w'], $cellH / $img['h']);
                $dw = $img['w'] * $scale; $dh = $img['h'] * $scale;
                $cx = $margin + ($k % $cols) * ($cellW + $gap); $cy = $ph - $margin - (intdiv($k, $cols) + 1) * $cellH - intdiv($k, $cols) * $gap;
                $x = $cx + ($cellW - $dw) / 2; $y = $cy + ($cellH - $dh) / 2;
                $num = $next++;
                $objs[$num] = '<< /Type /XObject /Subtype /Image /Width ' . $img['w'] . ' /Height ' . $img['h'] . ' /ColorSpace /' . ($img['comps'] === 1 ? 'DeviceGray' : 'DeviceRGB')
                    . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($img['raw']) . " >>\nstream\n" . $img['raw'] . "\nendstream";
                $xobj[] = "/Im$k $num 0 R";
                $stream .= sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /Im%d Do Q\n", $dw, $dh, $x, $y, $k);
            }
            $content = $next++;
            $objs[$content] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
            $objs[3 + $pi] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pw $ph] /Resources << /XObject << " . implode(' ', $xobj) . " >> >> /Contents $content 0 R >>";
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

    /** @return array{raw:string,w:int,h:int,comps:int} the photo scaled so its longest side is at most $maxPx (as is when already smaller) */
    private static function shrink(array $p, int $maxPx): array
    {
        if (max($p['w'], $p['h']) <= $maxPx || !function_exists('imagecreatefromstring')) { return $p; }
        $im = @imagecreatefromstring($p['raw']);
        if ($im === false) { return $p; }
        $k = $maxPx / max($p['w'], $p['h']);
        $small = imagescale($im, max(1, (int)round($p['w'] * $k)), max(1, (int)round($p['h'] * $k)));
        if ($small === false) { return $p; }
        ob_start(); imagejpeg($small, null, 75); $raw = (string)ob_get_clean();
        $info = self::jpegInfo($raw);
        return $info === null ? $p : ['raw' => $raw] + $info;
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
