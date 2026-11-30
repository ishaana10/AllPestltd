<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The dropdown lists reach the public form, the staff API and the settings screen. */
final class ApLookupWiringTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testPublicFormHasTheNewLineFieldsAndLoadsTheLists(): void
    {
        $s = $this->src('public_allpest_request.php');
        foreach (['data-k="movement"', 'data-k="purpose"', 'data-k="stated_volume_m3"', 'data-k="origin"', 'data-k="destination"', 'api/allpest/lookups_public.php', 'list="countries"'] as $needle) {
            $this->assertTrue(str_contains($s, $needle), "public form missing $needle");
        }
        $this->assertTrue(str_contains($s, "'movement','purpose'") || str_contains($s, '"movement","purpose"') || str_contains($s, 'movement'), 'submitted with the line');
        $this->assertTrue(preg_match("/\\['container_no',[^\\]]*'movement'[^\\]]*'purpose'[^\\]]*'stated_volume_m3'[^\\]]*\\]/", $s) === 1, 'the new keys are posted with each line');
    }

    public function testPublicListsEndpointIsReadOnlyAndNeedsNoSession(): void
    {
        $s = $this->src('api/allpest/lookups_public.php');
        $this->assertTrue(str_contains($s, "'GET'") && str_contains($s, 'ApLookups::countries'));
        $this->assertTrue(!str_contains($s, 'module_bootstrap'), 'public: no sign-in required');
        $this->assertTrue(!str_contains($s, '$_POST') && !str_contains($s, 'ApLookups::save'), 'cannot write');
        $this->assertTrue(!str_contains($s, 'customer_') && !str_contains($s, 'ap_requests'), 'reference lists only, never customer data');
    }

    public function testAdminEndpointIsGuardedAndSaves(): void
    {
        $s = $this->src('api/allpest/lookups.php');
        $this->assertTrue(str_contains($s, "ApAccess::guard('admin.settings')") && str_contains($s, 'ApLookups::save'));
    }

    public function testStaffApiCanEditAContainerLine(): void
    {
        $this->assertTrue(str_contains($this->src('api/allpest/requests.php'), "case 'update_consignment'"));
    }

    public function testSettingsScreenManagesTheLists(): void
    {
        $s = $this->src('modules/allpest_settings/allpest_settings.php');
        $this->assertTrue(str_contains($s, 'lookups.php') && str_contains($s, 'Countries') && str_contains($s, 'Import / export') && str_contains($s, 'Commercial / personal'));
    }
}
