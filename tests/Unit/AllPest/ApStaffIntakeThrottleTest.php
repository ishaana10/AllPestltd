<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** The per-hour limit is for the public form; staff starting records are signed in and must not hit it. */
final class ApStaffIntakeThrottleTest extends TestCase
{
    private function one(string $who): array
    {
        return ApRequests::submitPublic(['customer_name' => 'C', 'customer_email' => 'c' . random_int(1, 99999999) . '@example.com', 'site_address' => 'Lautoka', 'client_token' => bin2hex(random_bytes(8)), 'consignments' => [['container_no' => 'ABCD' . random_int(1000000, 9999999)]]], [], $who);
    }

    protected function setUp(): void
    {
        $db = new ApTestDb();
        ApSchema::ensure($db);
        ApDb::set($db);
        ApRequests::setMailer(function (): void {});
    }

    public function testStaffCanStartMoreRecordsThanThePublicLimitInAnHour(): void
    {
        for ($i = 0; $i < ApRequests::MAX_PER_IP_PER_HOUR + 3; $i++) { $this->one('staff:user-1'); }
        $this->assertTrue(true);
    }

    public function testThePublicFormIsStillLimitedPerAddress(): void
    {
        for ($i = 0; $i < ApRequests::MAX_PER_IP_PER_HOUR; $i++) { $this->one('9.9.9.9'); }
        $blocked = false;
        try { $this->one('9.9.9.9'); } catch (ApIntakeRejected $e) { $blocked = true; }
        $this->assertTrue($blocked);
    }
}
