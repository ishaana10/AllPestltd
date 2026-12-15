<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog', 'ApUploads', 'ApRequests'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

/** Staff can match a request to a customer in the saved ERPX copy, so the invoice bills the right party. */
final class ApLinkCustomerTest extends TestCase
{
    private ApTestDb $db;
    private string $req;

    protected function setUp(): void
    {
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        ApSettings::set('erpx.base_url', 'https://erp.test');
        ApSettings::set('erpx.api_key', 'key-a');
        $this->req = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $this->req, 'reference' => 'AP-209901-0001', 'status' => 'new', 'customer_name' => 'coral bay', 'customer_email' => 'x@invalid.example', 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
        $this->db->insert('ap_erpx_parties', ['id' => ApId::uuid(), 'conn_key' => ApErpxCatalog::connKey(), 'erpx_id' => 42, 'party_code' => 'CUST-42', 'name' => 'Coral Bay Resort Ltd', 'email' => 'accounts@coral.fj', 'tin' => '12-3', 'phone' => '999', 'address' => 'Lautoka']);
    }

    public function testLinkCopiesTheCustomerDetailsAndRemembersTheErpxId(): void
    {
        ApRequests::linkCustomer($this->req, 42, 'u1');
        $r = $this->db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$this->req]);
        $this->assertSame('Coral Bay Resort Ltd', $r['customer_name']);
        $this->assertSame('accounts@coral.fj', $r['customer_email']);
        $this->assertSame('12-3', $r['customer_tin']);
        $this->assertSame('999', $r['customer_phone']);
        $this->assertSame('Lautoka', $r['customer_address']);
        $this->assertSame(42, (int)$r['erpx_party_id']);
    }

    public function testLinkKeepsExistingDetailsWhenTheErpxCustomerHasNone(): void
    {
        $this->db->update('ap_erpx_parties', ['email' => null, 'phone' => null], 'erpx_id = ?', [42]);
        $this->db->update('ap_requests', ['customer_email' => 'keep@x.fj', 'customer_phone' => '555'], 'id = ?', [$this->req]);
        ApRequests::linkCustomer($this->req, 42, 'u1');
        $r = $this->db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$this->req]);
        $this->assertSame('keep@x.fj', $r['customer_email']);
        $this->assertSame('555', $r['customer_phone']);
    }

    public function testLinkRefusesACustomerNotInTheSavedCopy(): void
    {
        $msg = '';
        try { ApRequests::linkCustomer($this->req, 999, 'u1'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertSame('That customer is not in the saved ERPX list. Sync from ERPX and try again.', $msg);
    }

    public function testLinkRefusesAnUnknownRequest(): void
    {
        $msg = '';
        try { ApRequests::linkCustomer(ApId::uuid(), 42, 'u1'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertSame('Unknown request.', $msg);
    }

    public function testUnlinkClearsOnlyTheErpxId(): void
    {
        ApRequests::linkCustomer($this->req, 42, 'u1');
        ApRequests::unlinkCustomer($this->req, 'u1');
        $r = $this->db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$this->req]);
        $this->assertSame(null, $r['erpx_party_id']);
        $this->assertSame('Coral Bay Resort Ltd', $r['customer_name']);
    }

    public function testApiAndScreenAreWired(): void
    {
        $api = file_get_contents(dirname(__DIR__, 3) . '/api/allpest/requests.php');
        $this->assertTrue(str_contains($api, "case 'link_customer'") && str_contains($api, "case 'unlink_customer'"));
        $cat = file_get_contents(dirname(__DIR__, 3) . '/api/allpest/erpx_catalog.php');
        $this->assertTrue(str_contains($cat, "isset(\$_GET['all'])"));
        $f = file_get_contents(dirname(__DIR__, 3) . '/core/allpest/ApForms.php');
        $this->assertTrue(str_contains($f, "'allpest_customers' =>"));
        $js = file_get_contents(dirname(__DIR__, 3) . '/assets/js/nubuilder-next.js');
        $this->assertTrue(str_contains($js, "'allpest_customers'"));
        $this->assertTrue(is_file(dirname(__DIR__, 3) . '/modules/allpest_customers/allpest_customers.php'));
        $b = file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_board/allpest_board.php');
        $this->assertTrue(str_contains($b, 'link_customer') && str_contains($b, 'Find a customer in ERPX'));
    }
}
