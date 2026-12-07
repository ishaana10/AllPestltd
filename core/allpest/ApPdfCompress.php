<?php
declare(strict_types=1);

/**
 * Squeezes an uploaded PDF with Ghostscript (the "ebook" preset: pictures are resampled to about 150 dpi). The result is used only when it is
 * a complete PDF and at least 15% smaller; in every other case (no Ghostscript, a crash, a slow file, a bigger result) the original is kept,
 * so an upload is never lost or damaged by this step. Small files (under 200 KB) are left alone.
 */
final class ApPdfCompress
{
    public const MIN_BYTES = 204800;
    public const MAX_SECONDS = 40;
    private const KEEP_BELOW = 0.85;

    /** @var callable|null */
    private static $runner = null;

    /** Tests: replace the Ghostscript run. The callable takes the PDF bytes and returns the squeezed bytes or null. */
    public static function setRunner(?callable $fn): void { self::$runner = $fn; }

    /** The squeezed PDF when that is safe and worthwhile, otherwise the PDF as it came. */
    public static function shrink(string $pdf): string
    {
        if (strlen($pdf) < self::MIN_BYTES || strncmp($pdf, '%PDF-', 5) !== 0) { return $pdf; }
        try { $out = self::run($pdf); }
        catch (Throwable $e) { error_log('[allpest pdf compress] ' . $e->getMessage()); return $pdf; }
        return self::acceptable($pdf, $out) ? (string)$out : $pdf;
    }

    /** True when $out is a complete PDF and enough smaller than $orig. */
    public static function acceptable(string $orig, ?string $out): bool
    {
        if ($out === null || $out === '' || strncmp($out, '%PDF-', 5) !== 0) { return false; }
        if (strpos(substr($out, -2048), '%%EOF') === false) { return false; }
        return strlen($out) < strlen($orig) * self::KEEP_BELOW;
    }

    /** @return string|null Ghostscript's output, or null when it is not available or did not finish */
    public static function run(string $pdf): ?string
    {
        if (self::$runner !== null) { return (self::$runner)($pdf); }
        if (!function_exists('proc_open') || in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) { return null; }
        $bin = null;
        foreach (['/usr/bin/gs', '/usr/local/bin/gs', '/bin/gs'] as $c) { if (is_executable($c)) { $bin = $c; break; } }
        if ($bin === null) { return null; }
        $in = tempnam(sys_get_temp_dir(), 'appdf'); $out = $in . '.out.pdf';
        try {
            file_put_contents($in, $pdf);
            $cmd = [$bin, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4', '-dPDFSETTINGS=/ebook', '-dNOPAUSE', '-dQUIET', '-dBATCH', '-sOutputFile=' . $out, $in];
            $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($proc)) { return null; }
            $deadline = microtime(true) + self::MAX_SECONDS;
            while (true) {
                $st = proc_get_status($proc);
                if (!$st['running']) { $code = (int)$st['exitcode']; break; }
                if (microtime(true) > $deadline) { proc_terminate($proc, 9); proc_close($proc); return null; }
                usleep(50000);
            }
            proc_close($proc);
            if ($code !== 0 || !is_file($out)) { return null; }
            return (string)file_get_contents($out);
        } finally {
            @unlink($in); @unlink($out);
        }
    }
}
