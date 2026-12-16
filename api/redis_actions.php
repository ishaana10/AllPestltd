<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/module_bootstrap.php';
require_once dirname(__DIR__) . '/core/Cache.php';
require_once dirname(__DIR__) . '/core/RedisConfig.php';
require_once dirname(__DIR__) . '/core/allpest/ApRedis.php';

header('Content-Type: application/json; charset=utf-8');

function rd_audit(string $a, string $s, array $d = []): void { try { require_once dirname(__DIR__) . '/core/Audit.php'; (new NuAudit())->event($a, $s, $d); } catch (Throwable $t) {} }
function rd_out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d); exit; }

// Administrative role check (globeadmin or admin)
$currentUser = $auth->getCurrentUser();
$role = strtolower((string)($currentUser['usr_role'] ?? $_SESSION['nu_role'] ?? $_SESSION['usr_role'] ?? $_SESSION['user_role'] ?? ''));
if (!$currentUser && empty($_SESSION['nu_user_id']) && empty($_SESSION['user_id'])) rd_out(['success' => false, 'error' => 'Authentication required'], 401);
if ($role !== 'globeadmin' && $role !== 'admin' && strtolower((string)($_SESSION['nu_username'] ?? '')) !== 'globeadmin') rd_out(['success' => false, 'error' => 'Unauthorized'], 403);

$input = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $decoded = json_decode((string)file_get_contents('php://input'), true);
    $input = is_array($decoded) ? $decoded : $_POST;
}
$action = (string)($_GET['action'] ?? $input['action'] ?? '');

// State-changing calls must be POST + JSON (blocks cross-site form posts).
$readOnly = ['get_redis_status', 'get_config'];
if ($action !== '' && !in_array($action, $readOnly, true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rd_out(['success' => false, 'error' => 'POST required'], 405);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) rd_out(['success' => false, 'error' => 'JSON body required'], 415);
}

$cfg = NuRedisConfig::get();

switch ($action) {
    case 'get_config':
        rd_out(['success' => true, 'config' => NuRedisConfig::publicView($cfg),
                'extension' => extension_loaded('redis'), 'file_writable' => is_writable(dirname(NuRedisConfig::file()))]);

    case 'save_config':
        try {
            $saved = NuRedisConfig::save(is_array($input['config'] ?? null) ? $input['config'] : [], !empty($input['clear_password']));
        } catch (Throwable $e) {
            rd_out(['success' => false, 'error' => $e->getMessage()]);
        }
        rd_audit('redis_settings_save', 'Redis settings changed', ['enabled' => $saved['enabled'], 'host' => $saved['host'], 'port' => $saved['port']]);
        rd_out(['success' => true, 'message' => 'Redis settings saved.', 'config' => NuRedisConfig::publicView($saved)]);

    case 'check':
        // Walk through the values in the form (saved or not) step by step. A blank password means "use the saved one". The password is never sent back.
        $try = is_array($input['config'] ?? null) ? $input['config'] : [];
        $pw = isset($try['password']) && $try['password'] !== '' && $try['password'] !== '********' ? (string)$try['password'] : (string)$cfg['password'];
        $host = trim((string)($try['host'] ?? $cfg['host']));
        $port = (int)($try['port'] ?? $cfg['port']);
        $db = (int)($try['database'] ?? $cfg['database']);
        if ($host !== '' && !preg_match('#^[A-Za-z0-9._:-]{1,200}$#', $host)) rd_out(['ok' => false, 'state' => 'error', 'message' => 'The address is a name or number like 127.0.0.1.', 'steps' => [], 'version' => '', 'memory' => '']);
        if ($port < 1 || $port > 65535) rd_out(['ok' => false, 'state' => 'error', 'message' => 'The port is a number from 1 to 65535. It is on the Redis page of your hosting panel.', 'steps' => [], 'version' => '', 'memory' => '']);
        rd_out(ApRedis::check(['host' => $host !== '' ? $host : '127.0.0.1', 'port' => $port, 'password' => $pw, 'db' => max(0, $db)]));

    case 'get_redis_status':
        $cache = NuCache::getInstance();
        $connected = $cache->isEnabled();
        $res = [
            'success' => true, 'enabled' => $cfg['enabled'], 'redis_extension' => extension_loaded('redis'),
            'endpoint' => $cfg['host'] . ':' . $cfg['port'],
            'is_connected' => $connected, 'persistent' => $cfg['persistent'], 'use_for_sessions' => $cfg['use_for_sessions'],
            'prefix' => $cfg['prefix'], 'last_error' => $connected ? '' : ($cache->lastError() ?: ($cfg['enabled'] ? '' : 'Redis is switched off in the settings.')),
            'used_memory' => 'N/A', 'redis_version' => 'N/A', 'cached_keys_count' => 0, 'active_sessions_count' => 0, 'keys_sample' => [],
        ];
        if ($connected && ($nr = $cache->client())) {
            try {
                $info = $nr->info();
                $res['used_memory'] = $info['used_memory_human'] ?? '0B';
                $res['redis_version'] = $info['redis_version'] ?? 'Unknown';
                $px = $cfg['prefix'];
                $keys = [];
                $it = null;
                while (($batch = $nr->scan($it, $px . '*', 500)) !== false && count($keys) < 5000) {
                    foreach ($batch as $kk) $keys[] = $kk;
                    if ($it === 0 || $it === null) break;
                }
                $res['cached_keys_count'] = count($keys);
                $res['active_sessions_count'] = count(array_filter($keys, fn($k) => strpos($k, $px . 'sess:') === 0));
                foreach (array_slice($keys, 0, 15) as $full) {
                    $ttl = $nr->ttl($full);
                    $res['keys_sample'][] = ['key' => substr($full, strlen($px)), 'full_key' => $full, 'ttl' => ($ttl === -1 ? '∞' : ($ttl >= 0 ? $ttl . 's' : 'Expired'))];
                }
            } catch (Throwable $e) { $res['last_error'] = $e->getMessage(); }
        }
        rd_out($res);

    case 'test_redis_ping':
        $t0 = microtime(true);
        $cache = NuCache::getInstance();
        if (!$cache->isEnabled()) rd_out(['success' => false, 'error' => $cache->lastError() ?: 'Redis is not connected. Enable it and save the settings first.']);
        $k = 'ping_test_' . time();
        $cache->set($k, 'ok', 10); $v = $cache->get($k); $cache->delete($k);
        $ms = round((microtime(true) - $t0) * 1000, 2);
        rd_out($v === 'ok' ? ['success' => true, 'latency_ms' => $ms, 'message' => "SET/GET/DEL successful. Latency: {$ms} ms"] : ['success' => false, 'error' => 'Redis write verification failed.']);

    case 'toggle_redis_config':
        try { $saved = NuRedisConfig::save(['enabled' => !empty($input['enable'])]); }
        catch (Throwable $e) { rd_out(['success' => false, 'error' => $e->getMessage()]); }
        rd_out(['success' => true, 'message' => 'Redis ' . ($saved['enabled'] ? 'enabled' : 'disabled') . '.']);

    case 'flush_cache':
        $cache = NuCache::getInstance();
        if (!$cache->isEnabled()) rd_out(['success' => false, 'error' => 'Redis cache is not active.']);
        $cache->flush();
        rd_audit('redis_flush', 'Application cache flushed');
        rd_out(['success' => true, 'message' => 'Application cache cleared (sessions are kept).']);

    default:
        rd_out(['success' => false, 'error' => 'Invalid action'], 400);
}
