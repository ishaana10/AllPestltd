<?php
declare(strict_types=1);

/**
 * The signed hand-over from a NuvisERPX customer portal to the request form: "this is customer <pid> of tenant <tid>".
 * Token = base64url(JSON claims) . '.' . base64url(HMAC-SHA256 of the first part with the shared secret). It expires (exp, unix seconds).
 * The same format is built by the ERPX portal (src/Support/AllPestLink.php there); change both together.
 */
final class ApPortalLink
{
    private static function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), true); }

    public static function sign(array $claims, string $secret): string
    {
        $body = self::b64((string)json_encode($claims));
        return $body . '.' . self::b64(hash_hmac('sha256', $body, $secret, true));
    }

    /** @return array{tid:int,pid:int,name:string,email:string,phone:string,tin:string,address:string,exp:int}|null null when not trustworthy */
    public static function verify(string $token, string $secret, int $now): ?array
    {
        if ($secret === '' || substr_count($token, '.') !== 1) { return null; }
        [$body, $sig] = explode('.', $token);
        if (!hash_equals(self::b64(hash_hmac('sha256', $body, $secret, true)), $sig)) { return null; }
        $c = json_decode(self::unb64($body), true);
        if (!is_array($c) || (int)($c['exp'] ?? 0) < $now || (int)($c['pid'] ?? 0) < 1 || (int)($c['tid'] ?? 0) < 1) { return null; }
        $s = static fn (string $k): string => mb_substr(trim((string)($c[$k] ?? '')), 0, 200);
        return ['tid' => (int)$c['tid'], 'pid' => (int)$c['pid'], 'name' => $s('name'), 'email' => $s('email'), 'phone' => $s('phone'), 'tin' => $s('tin'), 'address' => $s('address'), 'exp' => (int)$c['exp']];
    }
}
