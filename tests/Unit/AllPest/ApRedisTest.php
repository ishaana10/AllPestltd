<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApRedis', 'ApCache'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** A stand-in for the PHP Redis extension class, so the tests need no Redis server. */
final class FakeRedisServer
{
    public array $store = [];
    public ?string $needsPassword = null;
    public bool $unreachable = false;
    public array $calls = [];
    public function connect(string $host, int $port, float $timeout = 0.0): bool { $this->calls[] = "connect $host:$port"; if ($this->unreachable) { throw new RuntimeException('Connection refused'); } return true; }
    public function auth($pw): bool { if ($this->needsPassword === null) { throw new RuntimeException('ERR AUTH <password> called without any password configured'); } if ($pw !== $this->needsPassword) { throw new RuntimeException('WRONGPASS invalid username-password pair'); } return true; }
    public function select(int $db): bool { $this->calls[] = "select $db"; return true; }
    public function ping() { if ($this->needsPassword !== null && !in_array('authed', $this->calls, true)) { throw new RuntimeException('NOAUTH Authentication required.'); } return true; }
    public function set(string $k, string $v, $o = null) { $this->store[$k] = $v; return true; }
    public function setex(string $k, int $ttl, string $v) { $this->store[$k] = $v; return true; }
    public function get(string $k) { return $this->store[$k] ?? false; }
    public function del($k) { unset($this->store[$k]); return 1; }
    public function info(string $s = '') { return ['redis_version' => '7.2.4', 'used_memory_human' => '1.2M', 'maxmemory_human' => '128.00M']; }
    public function close(): bool { return true; }
}

/** Redis is an optional speed-up: off by default, never needed for the app to work, and its check explains each failure in plain words. */
final class ApRedisTest extends TestCase
{
    private FakeRedisServer $srv;

    protected function setUp(): void
    {
        $db = new ApTestDb();
        ApSchema::ensure($db);
        ApDb::set($db);
        $this->srv = new FakeRedisServer();
        ApRedis::useFactory(fn () => $this->srv);
        ApRedis::useExtension(true);
        ApRedis::reset();
    }

    protected function tearDown(): void { ApRedis::useFactory(null); ApRedis::useExtension(null); ApRedis::reset(); }

    private function on(): void { ApSettings::set('redis.enabled', '1'); ApSettings::set('redis.host', '127.0.0.1'); ApSettings::set('redis.port', '54445'); ApSettings::set('redis.password', 's3cret-pw'); }

    public function testItIsOffByDefaultAndTheAppNeverNeedsIt(): void
    {
        $this->assertSame(null, ApRedis::connect());
        $r = ApRedis::check();
        $this->assertSame(false, $r['ok']);
        $this->assertSame('off', $r['state']);
        $this->assertSame('Redis is switched off. The app works without it.', $r['message']);
    }

    public function testAMissingPhpExtensionIsExplained(): void
    {
        $this->on();
        ApRedis::useExtension(false);
        $r = ApRedis::check();
        $this->assertSame(false, $r['ok']);
        $this->assertSame('The PHP Redis extension is not installed on this server. Ask the host to enable "redis" for this PHP version.', $r['message']);
    }

    public function testAWorkingServerPassesEveryStepAndNeverShowsThePassword(): void
    {
        $this->on();
        $this->srv->needsPassword = 's3cret-pw';
        $this->srv->calls[] = 'authed';
        $r = ApRedis::check();
        $this->assertSame(true, $r['ok'], json_encode($r));
        $this->assertSame('ok', $r['state']);
        $labels = array_column($r['steps'], 'label');
        $this->assertSame(['PHP Redis extension', 'Reach the server', 'Log in', 'Answer a ping', 'Save and read back a value'], $labels);
        $this->assertSame([true, true, true, true, true], array_column($r['steps'], 'ok'));
        $this->assertSame('7.2.4', $r['version']);
        $this->assertTrue(!str_contains(json_encode($r), 's3cret-pw'));
        $this->assertSame([], $this->srv->store, 'the test value is removed again');
        $this->assertContains('connect 127.0.0.1:54445', $this->srv->calls);
    }

    public function testAWrongPasswordIsSaidInPlainWords(): void
    {
        $this->on();
        $this->srv->needsPassword = 'another';
        $r = ApRedis::check();
        $this->assertSame(false, $r['ok']);
        $this->assertSame('Redis refused the password. Check it in the Redis page of your hosting panel.', $r['message']);
        $this->assertSame(false, $r['steps'][2]['ok']);
        $this->assertTrue(!str_contains(json_encode($r), 's3cret-pw'));
    }

    public function testAServerThatIsDownIsSaidInPlainWords(): void
    {
        $this->on();
        $this->srv->unreachable = true;
        $r = ApRedis::check();
        $this->assertSame('Could not reach Redis at 127.0.0.1:54445. Is it running, and are the address and port right?', $r['message']);
        $this->assertSame(false, $r['steps'][1]['ok']);
    }

    public function testConnectNeverThrowsSoACrashingRedisCannotBreakTheApp(): void
    {
        $this->on();
        $this->srv->unreachable = true;
        $this->assertSame(null, ApRedis::connect());
    }

    public function testCacheRemembersWhileRedisIsUpAndStillWorksWithoutIt(): void
    {
        $n = 0;
        $calc = function () use (&$n) { $n++; return ['v' => $n]; };
        $this->assertSame(['v' => 1], ApCache::remember('k', 60, $calc));
        $this->assertSame(['v' => 2], ApCache::remember('k', 60, $calc), 'no Redis: nothing is cached, the answer is always fresh');
        $this->on();
        $this->srv->needsPassword = 's3cret-pw';
        ApRedis::reset();
        $this->assertSame(['v' => 3], ApCache::remember('k', 60, $calc));
        $this->assertSame(['v' => 3], ApCache::remember('k', 60, $calc), 'cached');
        $this->assertSame(1, count($this->srv->store));
        $this->assertTrue(str_starts_with((string)array_key_first($this->srv->store), 'allpest:'));
        ApCache::forget('k');
        $this->assertSame([], $this->srv->store);
    }

    public function testSettingsKeepThePasswordSecretAndValidateTheAddress(): void
    {
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/settings.php');
        foreach (['redis.enabled', 'redis.host', 'redis.port', 'redis.password', 'redis.db'] as $k) { $this->assertTrue(str_contains($api, "'$k'"), "$k is a setting"); }
        $this->assertTrue(substr_count($api, "'redis.password'") >= 3, 'the password is masked on read, ignored when unchanged, and listed as a key');
        $this->assertTrue(str_contains($api, "redis.port") && str_contains($api, 'Port is a number'));
    }

    public function testSettingsScreenHasTheRedisSectionAndATestButton(): void
    {
        $m = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_settings/allpest_settings.php');
        foreach (['Redis cache', 'redis.enabled', 'redis.password', 'id="rd-test"', 'Test Redis', 'api/allpest/redis.php'] as $n) { $this->assertTrue(str_contains($m, $n), "settings has $n"); }
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/redis.php');
        $this->assertTrue(str_contains($api, "guard('admin.settings')") && str_contains($api, 'ApRedis::check'));
        $r = (string)file_get_contents(dirname(__DIR__, 3) . '/core/allpest/ApReadiness.php');
        $this->assertTrue(str_contains($r, "'redis'"), 'readiness lists Redis once it is switched on');
    }

    public function testViewCacheKeepsEachRangeAndFilterApartAndCanBeSkipped(): void
    {
        $this->on();
        $this->srv->needsPassword = 's3cret-pw';
        ApRedis::reset();
        $n = 0;
        $calc = function () use (&$n) { return ['n' => ++$n]; };
        $this->assertSame(['n' => 1], ApCache::view('ops', ['from' => '2026-01-01', 'to' => '2026-01-31'], $calc));
        $this->assertSame(['n' => 1], ApCache::view('ops', ['to' => '2026-01-31', 'from' => '2026-01-01'], $calc), 'same range in another order is the same view');
        $this->assertSame(['n' => 2], ApCache::view('ops', ['from' => '2026-02-01', 'to' => '2026-02-28'], $calc), 'another range is its own view');
        $this->assertSame(['n' => 3], ApCache::view('ops', ['from' => '2026-01-01', 'to' => '2026-01-31'], $calc, true), 'fresh skips the saved copy');
        $this->assertSame(['n' => 3], ApCache::view('ops', ['from' => '2026-01-01', 'to' => '2026-01-31'], $calc), 'and refreshes it');
    }

    public function testReportsAndHomeScreensUseTheViewCacheButDownloadsStayFresh(): void
    {
        $root = dirname(__DIR__, 3) . '/api/allpest/';
        foreach (['home' => "ApCache::view('home'", 'ops_report' => "ApCache::view('ops'", 'gas_report' => "ApCache::view('gas'", 'report_hub' => "ApCache::view('hub'"] as $f => $needle) {
            $src = (string)file_get_contents($root . $f . '.php');
            $this->assertTrue(str_contains($src, $needle), "$f.php caches its screen view");
            $this->assertTrue(str_contains($src, 'ApCache'), "$f.php loads the cache");
        }
        $ops = (string)file_get_contents($root . 'ops_report.php');
        $this->assertTrue(strpos($ops, 'pdf') < strpos($ops, "ApCache::view('ops'") || str_contains($ops, 'ApOperationsReport::data($from, $to)'), 'downloads read the data directly');
        $m = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_settings/allpest_settings.php');
        $this->assertTrue(str_contains($m, "'developer'") && str_contains($m, 'Developer'), 'Redis lives on a Developer tab');
        $this->assertTrue(!str_contains($m, "['@setup', 'Redis cache (optional)', '@redis']"), 'and no longer on the Setup tab');
    }
}
