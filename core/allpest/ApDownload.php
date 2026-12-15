<?php
declare(strict_types=1);

/** Sends a generated file (PDF, Excel) as a download: nothing else may come before or after its bytes, or Excel refuses to open it. */
final class ApDownload
{
    /** @return array<int,string> the response headers for $data */
    public static function headers(string $data, string $mime, string $filename): array
    {
        $ascii = trim((string)preg_replace('/[^A-Za-z0-9_. -]+/', '_', $filename), ' ._') ?: 'download';
        return [
            'Content-Type: ' . $mime,
            'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length: ' . strlen($data),
            'Content-Encoding: identity',
            'Cache-Control: private, max-age=0, must-revalidate',
            'X-Content-Type-Options: nosniff',
        ];
    }

    /** Builds the file first. If that fails, the person gets a clear JSON error (HTTP 500) instead of an empty or broken file with download headers. */
    public static function sendBuilt(callable $build, string $mime, string $filename): never
    {
        try {
            $data = (string)$build();
            if ($data === '') { throw new RuntimeException('The file came out empty'); }
        } catch (Throwable $e) {
            error_log('[allpest download] ' . $e->getMessage());
            while (ob_get_level() > 0) { @ob_end_clean(); }
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Could not build the file: ' . $e->getMessage()]);
            exit;
        }
        self::send($data, $mime, $filename);
    }

    public static function send(string $data, string $mime, string $filename): never
    {
        if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) { @ob_end_clean(); }   // drop anything an included file printed before the file
        foreach (self::headers($data, $mime, $filename) as $h) { header($h); }
        echo $data;
        flush();
        exit;
    }
}
