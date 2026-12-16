<?php
declare(strict_types=1);

require_once __DIR__ . '/ApSettings.php';

/**
 * Optional Redis connection. Settings: redis.enabled (1 = on), redis.host, redis.port, redis.password, redis.db.
 * Redis only ever speeds things up: connect() never throws and returns null when Redis is off or unreachable, so the app works the same without it.
 */
final class ApRedis
{
    public const PREFIX = 'allpest:';

    /** @var callable|null */
    private static $factory = null;
    private static ?bool $ext = null;
    private static ?object $client = null;
    private static bool $tried = false;

    public static function useFactory(?callable $f): void { self::$factory = $f; }
    public static function useExtension(?bool $loaded): void { self::$ext = $loaded; }
    public static function reset(): void { self::$client = null; self::$tried = false; }

    public static function enabled(): bool { return trim((string)ApSettings::get('redis.enabled', '')) === '1'; }

    public static function extensionLoaded(): bool { return self::$ext ?? (extension_loaded('redis') && class_exists('Redis')); }

    /** @return array{host:string,port:int,password:string,db:int} */
    public static function config(): array
    {
        $host = trim((string)ApSettings::get('redis.host', ''));
        $port = (int)trim((string)ApSettings::get('redis.port', ''));
        return [
            'host' => $host !== '' ? $host : '127.0.0.1',
            'port' => $port > 0 ? $port : 6379,
            'password' => (string)ApSettings::get('redis.password', ''),
            'db' => max(0, (int)trim((string)ApSettings::get('redis.db', '0'))),
        ];
    }

    private static function make(): object
    {
        if (self::$factory) { return (self::$factory)(); }
        return new Redis();
    }

    /** A logged-in client, or null when Redis is off, missing or unreachable. Never throws. One connection per request. */
    public static function connect(): ?object
    {
        if (self::$tried) { return self::$client; }
        self::$tried = true;
        if (!self::enabled() || !self::extensionLoaded()) { return null; }
        try {
            $c = self::config();
            $r = self::make();
            $r->connect($c['host'], $c['port'], 1.5);
            if ($c['password'] !== '') { $r->auth($c['password']); }
            if ($c['db'] > 0) { $r->select($c['db']); }
            self::$client = $r;
        } catch (Throwable $e) {
            self::$client = null;
        }
        return self::$client;
    }

    /**
     * Walk through the connection step by step and say in plain words what is wrong. The password is never included.
     * @return array{ok:bool,state:string,message:string,steps:array<int,array{label:string,ok:bool,detail:string}>,version:string,memory:string}
     */
    public static function check(): array
    {
        $out = ['ok' => false, 'state' => 'off', 'message' => 'Redis is switched off. The app works without it.', 'steps' => [], 'version' => '', 'memory' => ''];
        if (!self::enabled()) { return $out; }
        $c = self::config();
        $labels = ['PHP Redis extension', 'Reach the server', 'Log in', 'Answer a ping', 'Save and read back a value'];
        $steps = array_map(static fn ($l) => ['label' => $l, 'ok' => false, 'detail' => 'Not tested'], $labels);
        $out['steps'] = $steps;
        $out['state'] = 'error';
        $clean = static fn (string $m): string => $c['password'] !== '' ? str_replace($c['password'], '***', $m) : $m;
        $fail = static function (int $i, string $message, string $detail = '') use (&$out): array { $out['steps'][$i]['detail'] = $detail !== '' ? $detail : 'Failed'; $out['message'] = $message; return $out; };

        if (!self::extensionLoaded()) {
            return $fail(0, 'The PHP Redis extension is not installed on this server. Ask the host to enable "redis" for this PHP version.', 'Not installed');
        }
        $out['steps'][0] = ['label' => $labels[0], 'ok' => true, 'detail' => 'Installed'];
        try {
            $r = self::make();
            $r->connect($c['host'], $c['port'], 1.5);
        } catch (Throwable $e) {
            return $fail(1, 'Could not reach Redis at ' . $c['host'] . ':' . $c['port'] . '. Is it running, and are the address and port right?', $clean($e->getMessage()));
        }
        $out['steps'][1] = ['label' => $labels[1], 'ok' => true, 'detail' => $c['host'] . ':' . $c['port']];
        try {
            if ($c['password'] !== '') { $r->auth($c['password']); }
            if ($c['db'] > 0) { $r->select($c['db']); }
        } catch (Throwable $e) {
            $m = $e->getMessage();
            if (stripos($m, 'without any password') !== false) { return $fail(2, 'Redis has no password set, but one is saved here. Clear the password setting.', $clean($m)); }
            return $fail(2, 'Redis refused the password. Check it in the Redis page of your hosting panel.', $clean($m));
        }
        $out['steps'][2] = ['label' => $labels[2], 'ok' => true, 'detail' => $c['password'] !== '' ? 'Password accepted' : 'No password needed'];
        try {
            $r->ping();
        } catch (Throwable $e) {
            $m = $e->getMessage();
            if (stripos($m, 'NOAUTH') !== false) { return $fail(3, 'Redis wants a password and none is saved here. Enter the password.', $clean($m)); }
            return $fail(3, 'Redis did not answer. Try again, and ask the host if it keeps happening.', $clean($m));
        }
        $out['steps'][3] = ['label' => $labels[3], 'ok' => true, 'detail' => 'PONG'];
        try {
            $k = self::PREFIX . 'healthcheck:' . bin2hex(random_bytes(4));
            $v = bin2hex(random_bytes(6));
            $r->setex($k, 10, $v);
            $back = $r->get($k);
            $r->del($k);
            if ($back !== $v) { return $fail(4, 'Redis answered but did not return the value that was saved. It may be full or read-only.', 'Mismatch'); }
        } catch (Throwable $e) {
            return $fail(4, 'Redis answered but would not save a value: ' . $clean($e->getMessage()), $clean($e->getMessage()));
        }
        $out['steps'][4] = ['label' => $labels[4], 'ok' => true, 'detail' => 'Saved, read back and removed'];
        try {
            $i = $r->info();
            if (is_array($i)) { $out['version'] = (string)($i['redis_version'] ?? ''); $out['memory'] = (string)($i['used_memory_human'] ?? '') . (isset($i['maxmemory_human']) && $i['maxmemory_human'] !== '0B' ? ' of ' . $i['maxmemory_human'] : ''); }
        } catch (Throwable $e) { /* the server details are a bonus */ }
        try { $r->close(); } catch (Throwable $e) { /* nothing to do */ }
        $out['ok'] = true; $out['state'] = 'ok';
        $out['message'] = 'Redis is working' . ($out['version'] !== '' ? ' (version ' . $out['version'] . ')' : '') . '.';
        return $out;
    }
}
