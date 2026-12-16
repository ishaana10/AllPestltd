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

    public static function forget(string $key): void
    {
        $r = ApRedis::connect();
        if ($r === null) { return; }
        try { $r->del(ApRedis::PREFIX . $key); } catch (Throwable $e) { /* nothing to do */ }
    }
}
