<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests'] as $c) { require_once dirname(__DIR__, 3) . "/core/allpest/$c.php"; }

/** Many customers can share one network address; the limits stop floods, not busy days. */
final class ApIntakeLimitsTest extends TestCase
{
    private function one(string $ip, string $email): void
    {
        ApRequests::submitPublic(['customer_name' => 'C', 'customer_email' => $email, 'site_address' => 'Lautoka', 'client_token' => bin2hex(random_bytes(8)), 'consignments' => [['container_no' => 'ABCD' . random_int(1000000, 9999999)]]], [], $ip);
    }

    private function blocked(callable $f): bool
    {
        try { $f(); } catch (ApIntakeRejected $e) { return true; }
        return false;
    }

    protected function setUp(): void
    {
        $db = new ApTestDb();
        ApSchema::ensure($db);
        ApDb::set($db);
        ApRequests::setMailer(function (): void {});
    }

    public function testTenDifferentCustomersOnOneNetworkAreAllAccepted(): void
    {
        for ($i = 0; $i < 10; $i++) { $this->one('5.5.5.5', "cust$i@example.com"); }
        $this->assertTrue(true);
    }

    public function testTheSameEmailIsLimitedPerHourWhateverTheAddress(): void
    {
        for ($i = 0; $i < 5; $i++) { $this->one("7.7.7.$i", 'busy@example.com'); }
        $this->assertTrue($this->blocked(fn () => $this->one('7.7.7.99', 'BUSY@example.com')), 'email match ignores case');
    }

    public function testAFloodFromOneAddressIsStillStopped(): void
    {
        for ($i = 0; $i < 30; $i++) { $this->one('6.6.6.6', "flood$i@example.com"); }
        $this->assertTrue($this->blocked(fn () => $this->one('6.6.6.6', 'flood-last@example.com')));
    }

    public function testLimitsCanBeChangedInSettings(): void
    {
        ApSettings::set('intake_limit_ip', '2');
        ApSettings::set('intake_limit_email', '1');
        $this->one('4.4.4.4', 'a@example.com');
        $this->assertTrue($this->blocked(fn () => $this->one('3.3.3.3', 'a@example.com')), 'second request for one email');
        $this->one('4.4.4.4', 'b@example.com');
        $this->assertTrue($this->blocked(fn () => $this->one('4.4.4.4', 'c@example.com')), 'third from one address');
    }

    public function testStaffAreNeverLimited(): void
    {
        for ($i = 0; $i < 40; $i++) { $this->one('staff:u1', 'same@example.com'); }
        $this->assertTrue(true);
    }
}
