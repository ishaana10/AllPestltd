<?php
declare(strict_types=1);

require_once __DIR__ . '/ApRedis.php';

/** A small cache that uses Redis when it is on and working, and otherwise does nothing: callers always get a correct answer. */
final class ApCache
{
    /** The cached answer for $key, or the result of $compute (saved for $ttl seconds when Redis is available). @template T @param callable():T $compute @return T */
    public static function remember(string $key, int $ttl, callable $compute)
    {
        $r = ApRedis::connect();
        if ($r === null) { return $compute(); }
        $k = ApRedis::PREFIX . $key;
        try {
            $hit = $r->get($k);
            if (is_string($hit)) {
                $d = json_decode($hit, true);
                if (is_array($d) && array_key_exists('v', $d)) { return $d['v']; }
            }
        } catch (Throwable $e) { return $compute(); }
        $v = $compute();
        try { $r->setex($k, max(1, $ttl), (string)json_encode(['v' => $v])); } catch (Throwable $e) { /* not cached this time */ }
        return $v;
    }

    /** Seconds a screen view is kept. Short, so numbers never look stale for long. */
    public const VIEW_TTL = 30;

    /** A report or dashboard screen: kept for VIEW_TTL seconds per name and set of filters (the order of the filters does not matter). $fresh skips the saved copy and refreshes it. @template T @param array<string,mixed> $params @param callable():T $compute @return T */
    public static function view(string $name, array $params, callable $compute, bool $fresh = false)
    {
        $norm = static function ($v) use (&$norm) { if (is_array($v)) { ksort($v); return array_map($norm, $v); } return $v; };
        $key = 'view:' . $name . ':' . sha1((string)json_encode($norm($params)));
        if ($fresh) { self::forget($key); }
        return self::remember($key, self::VIEW_TTL, $compute);
    }

    public static function forget(string $key): void
    {
        $r = ApRedis::connect();
        if ($r === null) { return; }
        try { $r->del(ApRedis::PREFIX . $key); } catch (Throwable $e) { /* nothing to do */ }
    }
}
