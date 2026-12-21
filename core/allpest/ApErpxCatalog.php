<?php
declare(strict_types=1);

require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApErpxClient.php';

/**
 * Local copy of the customers and products in this install's ERPX company. Invoicing reads it, so it keeps working when ERPX is
 * unreachable; sync() refreshes it. ERPX is multi-company: every row carries a key made from the ERPX address + API key (the API key
 * decides the company), so pointing this install at another company starts from an empty copy and switching back finds the old one.
 */
final class ApErpxCatalog
{
    public static function connKey(): string
    {
        return sha1(strtolower(rtrim((string)ApSettings::get('erpx.base_url', ''), '/')) . '|' . (string)ApSettings::get('erpx.api_key', ''));
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    private static function client(): ApErpxClient
    {
        $url = (string)ApSettings::get('erpx.base_url', '');
        $key = (string)ApSettings::get('erpx.api_key', '');
        if ($url === '' || $key === '') { throw new RuntimeException('ERPX base URL / API key is not set.'); }
        return new ApErpxClient($url, $key, ApErpxClient::curlHttp());
    }

    /** Refresh the copy from ERPX. Never throws: on failure the saved copy stays and the reason is returned and remembered. @return array{products:int,customers:int,error:?string} */
    public static function sync(?ApErpxClient $client = null): array
    {
        try {
            $client ??= self::client();
            $products = $client->products();
            $parties = $client->parties();
        } catch (Throwable $e) {
            $msg = substr($e->getMessage(), 0, 300);
            ApSettings::set('erpx.last_sync_error', gmdate('Y-m-d H:i') . ' UTC: ' . $msg);
            return ['products' => 0, 'customers' => 0, 'error' => $msg];
        }
        $db = ApDb::get();
        $k = self::connKey();
        $now = self::now();
        $keep = [];
        foreach ($products as $p) {
            $code = trim((string)($p['product_code'] ?? ''));
            if ($code === '') { continue; }
            $keep[strtolower($code)] = true;
            self::putProduct($k, $code, (string)($p['name'] ?? ''), (string)($p['unit'] ?? ''), number_format((float)($p['selling_price'] ?? 0), 2, '.', ''), $now);
        }
        foreach ($db->fetchAll('SELECT id, product_code FROM ap_erpx_products WHERE conn_key = ?', [$k]) as $row) {
            if (!isset($keep[strtolower((string)$row['product_code'])])) { $db->delete('ap_erpx_products', 'id = ?', [$row['id']]); }
        }
        $seen = [];
        foreach ($parties as $p) {
            $eid = (int)($p['id'] ?? 0);
            if ($eid <= 0) { continue; }
            $seen[$eid] = true;
            $row = ['party_code' => $p['party_code'] ?? null, 'name' => (string)($p['name'] ?? ''), 'email' => isset($p['email']) ? strtolower((string)$p['email']) : null, 'tin' => $p['tin'] ?? null,
                'phone' => $p['phone'] ?? null, 'address' => $p['address'] ?? null, 'synced_at' => $now];
            $have = $db->fetchOne('SELECT id FROM ap_erpx_parties WHERE conn_key = ? AND erpx_id = ?', [$k, $eid]);
            if ($have) { $db->update('ap_erpx_parties', $row, 'id = ?', [$have['id']]); }
            else { $db->insert('ap_erpx_parties', ['id' => ApId::uuid(), 'conn_key' => $k, 'erpx_id' => $eid] + $row); }
        }
        foreach ($db->fetchAll('SELECT id, erpx_id FROM ap_erpx_parties WHERE conn_key = ?', [$k]) as $row) {
            if (!isset($seen[(int)$row['erpx_id']])) { $db->delete('ap_erpx_parties', 'id = ?', [$row['id']]); }
        }
        ApSettings::set('erpx.last_sync', $now);
        ApSettings::set('erpx.last_sync_error', '');
        return ['products' => count($keep), 'customers' => count($seen), 'error' => null];
    }

    private static function putProduct(string $k, string $code, string $name, string $unit, string $price, string $now): void
    {
        $db = ApDb::get();
        $have = $db->fetchOne('SELECT id FROM ap_erpx_products WHERE conn_key = ? AND LOWER(product_code) = LOWER(?)', [$k, $code]);
        $row = ['name' => $name, 'unit' => $unit, 'selling_price' => $price, 'synced_at' => $now];
        if ($have) { $db->update('ap_erpx_products', $row, 'id = ?', [$have['id']]); }
        else { $db->insert('ap_erpx_products', ['id' => ApId::uuid(), 'conn_key' => $k, 'product_code' => $code] + $row); }
    }

    /** A price just read live from ERPX is kept, so the next invoice can use it while ERPX is down. */
    public static function remember(string $code, string $name, string $price, string $unit = ''): void
    {
        $old = self::product($code);
        self::putProduct(self::connKey(), $code, $name !== '' ? $name : (string)($old['name'] ?? ''), $unit !== '' ? $unit : (string)($old['unit'] ?? ''), number_format((float)$price, 2, '.', ''), self::now());
    }

    /** The saved copy of one ERPX product (name, unit, selling_price), or null. @return array<string,mixed>|null */
    public static function product(string $code): ?array
    {
        $r = ApDb::get()->fetchOne('SELECT product_code, name, unit, selling_price FROM ap_erpx_products WHERE conn_key = ? AND LOWER(product_code) = LOWER(?)', [self::connKey(), $code]);
        return $r ?: null;
    }

    /** Refresh the copy when it was never made or is older than $maxAgeSeconds (the worker calls this). Null when it was fresh enough and nothing was done. @return array{products:int,customers:int,error:?string}|null */
    public static function syncIfStale(int $maxAgeSeconds, ?ApErpxClient $client = null): ?array
    {
        if ((string)ApSettings::get('erpx.base_url', '') === '' || (string)ApSettings::get('erpx.api_key', '') === '') { return null; }
        $last = (string)ApSettings::get('erpx.last_sync', '');
        $t = $last !== '' ? strtotime($last . ' UTC') : false;
        if ($t !== false && time() - $t < $maxAgeSeconds) { return null; }
        return self::sync($client);
    }

    public static function price(string $code): ?string
    {
        $r = ApDb::get()->fetchOne('SELECT selling_price FROM ap_erpx_products WHERE conn_key = ? AND LOWER(product_code) = LOWER(?)', [self::connKey(), $code]);
        return $r ? number_format((float)$r['selling_price'], 2, '.', '') : null;
    }

    /** @return array<int,array<string,mixed>> */
    public static function products(string $q = '', int $limit = 200): array
    {
        $args = [self::connKey()];
        $w = '';
        if (trim($q) !== '') { $w = ' AND (product_code LIKE ? OR name LIKE ?)'; $l = '%' . trim($q) . '%'; array_push($args, $l, $l); }
        return ApDb::get()->fetchAll('SELECT product_code, name, unit, selling_price FROM ap_erpx_products WHERE conn_key = ?' . $w . ' ORDER BY product_code LIMIT ' . max(1, min(1000, $limit)), $args);
    }

    /** @return array<int,array<string,mixed>> erpx_id, party_code, name, email, tin, phone, address */
    public static function customers(string $q = '', int $limit = 50): array
    {
        $args = [self::connKey()];
        $w = '';
        if (trim($q) !== '') { $w = ' AND (name LIKE ? OR email LIKE ? OR tin LIKE ? OR party_code LIKE ?)'; $l = '%' . trim($q) . '%'; array_push($args, $l, $l, $l, $l); }
        $rows = ApDb::get()->fetchAll('SELECT erpx_id, party_code, name, email, tin, phone, address FROM ap_erpx_parties WHERE conn_key = ?' . $w . ' ORDER BY name LIMIT ' . max(1, min(500, $limit)), $args);
        foreach ($rows as &$r) { $r['erpx_id'] = (int)$r['erpx_id']; }
        return $rows;
    }

    /** One saved customer by its ERPX id, or null. @return array<string,mixed>|null */
    public static function customer(int $erpxId): ?array
    {
        $r = ApDb::get()->fetchOne('SELECT erpx_id, party_code, name, email, tin, phone, address FROM ap_erpx_parties WHERE conn_key = ? AND erpx_id = ?', [self::connKey(), $erpxId]);
        if (!$r) { return null; }
        $r['erpx_id'] = (int)$r['erpx_id'];
        return $r;
    }
}
