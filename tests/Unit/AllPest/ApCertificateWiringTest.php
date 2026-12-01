<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The certificate pages and endpoints are wired together and locked down as agreed (public by private link or QR only). */
final class ApCertificateWiringTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testPublicPagesCallTheirEndpoints(): void
    {
        $this->assertStringContainsString('api/allpest/officer_public.php', $this->src('public_allpest_officer.php'));
        $this->assertStringContainsString('api/allpest/verify_public.php', $this->src('verify_allpest_certificate.php'));
    }

    public function testPublicPagesAreNotIndexedOrCached(): void
    {
        foreach (['public_allpest_officer.php', 'verify_allpest_certificate.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('noindex', $s);
            $this->assertStringContainsString('no-store', $s);
            $this->assertStringContainsString("Content-Security-Policy", $s);
        }
    }

    public function testVerifyPageNeverShowsCustomerDetails(): void
    {
        $s = $this->src('api/allpest/verify_public.php') . $this->src('verify_allpest_certificate.php');
        $this->assertFalse(stripos($s, 'customer_name') !== false);
    }

    public function testTechnicianCanIssueAndSendFromTheRecord(): void
    {
        $sign = $this->src('api/allpest/sign.php');
        $this->assertStringContainsString("case 'issue_certs'", $sign);
        $this->assertStringContainsString("case 'officer_link'", $sign);
        $rof = $this->src('modules/allpest_rof/allpest_rof.php');
        $this->assertStringContainsString('Send to officer', $rof);
        $this->assertStringContainsString('Issue certificates', $rof);
    }

    public function testNoStampIsStoredByTheApplication(): void
    {
        $this->assertFalse(stripos($this->src('core/allpest/ApSchema.php'), 'stamp_file') !== false);
    }
}
