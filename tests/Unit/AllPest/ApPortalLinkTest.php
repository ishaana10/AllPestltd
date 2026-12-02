<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApPortalLink', 'ApRequests'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The signed link a NuvisERPX portal customer follows to the request form: who they are, vouched for by ERPX. */
final class ApPortalLinkTest extends TestCase
{
    private const SECRET = 'shared-secret-for-tests';

    private function claims(array $over = []): array
    {
        return array_merge(['tid' => 1, 'pid' => 42, 'name' => 'Pacific Timber Ltd', 'email' => 'buyer@example.com', 'phone' => '+679 999 0000', 'tin' => '12-34567-8-9', 'address' => 'Lautoka', 'exp' => 2000000000], $over);
    }

    private function ok(string $token): bool
    {
        return ApPortalLink::verify($token, self::SECRET, 1900000000) !== null;
    }

    protected function setUp(): void
    {
        $db = new ApTestDb();
        ApSchema::ensure($db);
        ApDb::set($db);
        ApRequests::setMailer(function (): void {});
    }

    private function submit(string $ip, array $over = []): array
    {
        return ApRequests::submitPublic(array_merge(['customer_name' => 'Forged Name', 'customer_email' => 'forged@example.com', 'site_address' => 'Lautoka', 'client_token' => bin2hex(random_bytes(8)),
            'consignments' => [['container_no' => 'ABCD' . random_int(1000000, 9999999)]]], $over), [], $ip);
    }

    public function testAGoodTokenGivesBackTheCustomer(): void
    {
        $c = ApPortalLink::verify(ApPortalLink::sign($this->claims(), self::SECRET), self::SECRET, 1900000000);
        $this->assertSame(42, $c['pid']);
        $this->assertSame('buyer@example.com', $c['email']);
    }

    public function testExpiredTamperedAndWrongSecretAreRefused(): void
    {
        $this->assertFalse($this->ok(ApPortalLink::sign($this->claims(['exp' => 1800000000]), self::SECRET)), 'expired');
        $good = ApPortalLink::sign($this->claims(), self::SECRET);
        [$body, $sig] = explode('.', $good);
        $forged = rtrim(strtr(base64_encode(json_encode($this->claims(['pid' => 99]))), '+/', '-_'), '=') . '.' . $sig;
        $this->assertFalse($this->ok($forged), 'changed customer');
        $this->assertFalse(ApPortalLink::verify($good, 'another-secret', 1900000000) !== null, 'wrong secret');
        $this->assertFalse($this->ok('garbage'), 'not a token');
        $this->assertFalse($this->ok(ApPortalLink::sign($this->claims(['pid' => 0]), self::SECRET)), 'no customer');
    }

    public function testAnEmptySecretNeverVerifies(): void
    {
        $this->assertNull(ApPortalLink::verify(ApPortalLink::sign($this->claims(), ''), '', 1900000000));
    }

    public function testPortalRequestTakesTheCustomerFromTheTokenAndKeepsTheErpxId(): void
    {
        ApSettings::set('erpx.portal_secret', self::SECRET);
        $tok = ApPortalLink::sign($this->claims(['exp' => time() + 600]), self::SECRET);
        $r = $this->submit('1.1.1.1', ['erpx' => $tok]);
        $row = ApDb::get()->fetchOne('SELECT customer_name, customer_email, erpx_party_id, erpx_tenant_id FROM ap_requests WHERE id = ?', [$r['request_id']]);
        $this->assertSame('Pacific Timber Ltd', $row['customer_name']);
        $this->assertSame('buyer@example.com', $row['customer_email']);
        $this->assertSame(42, (int)$row['erpx_party_id']);
        $this->assertSame(1, (int)$row['erpx_tenant_id']);
    }

    public function testABadOrUnconfiguredTokenIsRejectedNotIgnored(): void
    {
        $tok = ApPortalLink::sign($this->claims(['exp' => time() + 600]), self::SECRET);
        $threw = false;
        try { $this->submit('1.1.1.1', ['erpx' => $tok]); } catch (ApIntakeRejected $e) { $threw = true; }
        $this->assertTrue($threw, 'no secret saved here, so the link cannot be trusted');
        ApSettings::set('erpx.portal_secret', self::SECRET);
        $threw = false;
        try { $this->submit('1.1.1.1', ['erpx' => 'x.y']); } catch (ApIntakeRejected $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testPortalCustomersAreLimitedPerCustomerNotPerAddress(): void
    {
        ApSettings::set('erpx.portal_secret', self::SECRET);
        ApSettings::set('intake_limit_ip', '2');
        for ($i = 1; $i <= 5; $i++) {   // five different customers on one address, past the address limit of 2
            $this->submit('2.2.2.2', ['erpx' => ApPortalLink::sign($this->claims(['pid' => $i, 'email' => "c$i@example.com", 'exp' => time() + 600]), self::SECRET)]);
        }
        ApSettings::set('intake_limit_portal', '3');
        $tok = ApPortalLink::sign($this->claims(['pid' => 77, 'email' => 'one@example.com', 'exp' => time() + 600]), self::SECRET);
        for ($i = 0; $i < 3; $i++) { $this->submit('2.2.2.2', ['erpx' => $tok]); }
        $threw = false;
        try { $this->submit('2.2.2.2', ['erpx' => $tok]); } catch (ApIntakeRejected $e) { $threw = true; }
        $this->assertTrue($threw, 'fourth request from one portal customer');
    }
}
