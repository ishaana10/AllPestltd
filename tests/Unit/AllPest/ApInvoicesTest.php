<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/ApTestDb.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApInvoices', 'ApErpxCatalog', 'ApForms'] as $c) {
    require_once dirname(__DIR__, 3) . "/core/allpest/$c.php";
}

final class ApInvoicesTest extends TestCase
{
    private ApTestDb $db;
    private string $reqId;
    /** @var array<int,array{method:string,url:string,body:?string}> */
    private array $calls = [];
    private int $now;
    private int $invoiceCount = 0;
    /** @var array<string,int> external_ref => invoice id */
    private array $byRef = [];
    private bool $timeoutAfterCreate = false;
    private bool $failNext = false;
    private bool $erpxDown = false;
    private string $price = '120.00';
    private string $productName = '';
    private int $productCalls = 0;
    private string $erpxStatus = 'draft';
    /** @var array<string,mixed> what ERPX returns for the invoice besides its status (totals and items), when accounts has changed it */
    private array $erpxData = [];

    /** @var array<int,array{to:string,subject:string,body:string,attachments:array}> */
    private array $sent = [];
    private bool $mailFails = false;

    private function pdfText(string $pdf): string
    {
        $p = proc_open(['pdftotext', '-layout', '-', '-'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $pdf);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        proc_close($p);
        return $out;
    }

    protected function setUp(): void
    {
        $this->sent = [];
        $this->mailFails = false;
        ApInvoices::setMailer(function (string $to, string $subject, string $body, array $attachments): void {
            if ($this->mailFails) { throw new RuntimeException('smtp down'); }
            $this->sent[] = compact('to', 'subject', 'body', 'attachments');
        });
        $this->db = new ApTestDb();
        ApSchema::ensure($this->db);
        ApDb::set($this->db);
        $this->now = strtotime('2099-01-05 00:00:00 UTC');
        ApInvoices::setClock(fn () => new DateTimeImmutable('@' . $this->now));
        foreach (['erpx.base_url' => 'https://erp.test', 'erpx.api_key' => 'k', 'erpx.product.general' => 'FUM-GEN', 'erpx.product.perishable' => 'FUM-PER', 'erpx.tax_rate' => '15', 'invoice.mode' => 'reviewed'] as $k => $v) {
            ApSettings::set($k, $v);
        }
        $this->reqId = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $this->reqId, 'reference' => 'AP-209901-0001', 'status' => 'in_progress', 'customer_name' => 'Pacific Timber', 'customer_email' => 'B@Example.com', 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
        $this->calls = [];
    }

    private function http(): callable
    {
        return function (string $method, string $url, array $headers, ?string $body): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
            if ($this->erpxDown) { throw new RuntimeException('connection refused'); }
            if ($this->failNext) { $this->failNext = false; throw new RuntimeException('timeout'); }
            $b = $body !== null ? json_decode($body, true) : [];
            if (str_contains($url, 'parties.php')) { return ['status' => 201, 'body' => json_encode(['status' => 'success', 'id' => 7, 'party_code' => 'CUST-1', 'created' => true])]; }
            if (str_contains($url, 'products.php')) { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return ['status' => 200, 'body' => json_encode(['status' => 'success', 'data' => [['product_code' => (string)($q['code'] ?? 'x'), 'selling_price' => $this->price] + ($this->productName !== '' ? ['name' => $this->productName, 'unit' => 'container'] : [])]])]; }
            if ($method === 'POST' && str_contains($url, 'invoices.php')) {
                $ref = $b['external_ref'];
                $dup = isset($this->byRef[$ref]);
                $this->byRef[$ref] ??= ++$this->invoiceCount + 100;
                if ($this->timeoutAfterCreate) { $this->timeoutAfterCreate = false; throw new RuntimeException('timeout after create'); }
                return ['status' => $dup ? 200 : 201, 'body' => json_encode(['status' => 'success', 'invoice_id' => $this->byRef[$ref], 'invoice_no' => 'INV-' . $this->byRef[$ref]] + ($dup ? ['duplicate' => true] : []))];
            }
            if ($method === 'GET' && str_contains($url, 'invoices.php')) { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return ['status' => 200, 'body' => json_encode(['status' => 'success', 'data' => ['id' => (int)($q['id'] ?? 0), 'status' => $this->erpxStatus] + $this->erpxData])]; }
            if ($method === 'PATCH') { return ['status' => 200, 'body' => json_encode(['status' => 'success'])]; }
            return ['status' => 404, 'body' => '{}'];
        };
    }

    private function raise(): void
    {
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::raiseForRequest($this->reqId);
    }

    /** @return string[] container ids */
    private function treatment(string $rof, array $results, string $status = 'closed'): array
    {
        $tid = ApId::uuid();
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $this->reqId, 'rof_type' => $rof, 'status' => $status, 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
        $ids = [];
        foreach ($results as $i => $res) {
            $cid = ApId::uuid();
            $con = ApId::uuid();
            $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $this->reqId, 'container_no' => "MSKU000000$i", 'created_at' => '2099-01-01 00:00:00']);
            $this->db->insert('ap_treatment_containers', ['id' => $cid, 'treatment_id' => $tid, 'consignment_id' => $con, 'result' => $res]);
            $ids[] = $cid;
        }
        return $ids;
    }

    private function inv(): array
    {
        return $this->db->fetchOne('SELECT * FROM ap_invoices WHERE request_id = ?', [$this->reqId]);
    }

    /** @return array<int,array<string,mixed>> */
    private function lines(): array
    {
        return $this->db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$this->inv()['id']]);
    }

    private function erpxPosts(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && str_contains($c['url'], 'invoices.php')));
    }

    private function verified(): string
    {
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        ApInvoices::verify($id, 'fin1');
        return $id;
    }

    private function verifyError(string $id): ?string
    {
        try { ApInvoices::verify($id, 'fin1'); return null; } catch (InvalidArgumentException $e) { return $e->getMessage(); }
    }

    private function draftWithCustomer(string $email, string $tin = ''): string
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $this->db->update('ap_invoices', ['customer_email' => $email, 'customer_tin' => $tin], 'id = ?', [$id]);
        return $id;
    }

    public function testPlaceholderEmailWithoutTinCannotBeVerifiedBecauseErpxWouldMergeCustomers(): void
    {
        $id = $this->draftWithCustomer('none@invalid.example');
        $this->assertStringContainsString('email', (string)$this->verifyError($id));
        $this->assertSame('draft', $this->inv()['status']);
    }

    public function testStaffCanFixTheCustomerContactOnADraftThenVerify(): void
    {
        $id = $this->draftWithCustomer('none@invalid.example');
        ApInvoices::update($id, ['customer_email' => 'Accounts@Pacific.test ', 'customer_tin' => '12-345']);
        $this->assertSame('accounts@pacific.test', $this->inv()['customer_email']);
        $this->assertSame('12-345', $this->inv()['customer_tin']);
        $this->assertNull($this->verifyError($id));
    }

    public function testTinAloneIsEnoughToIdentifyTheCustomer(): void
    {
        $this->assertNull($this->verifyError($this->draftWithCustomer('none@invalid.example', '98-765')));
    }

    public function testAPortalCustomerNeedsNoEmailBecauseTheyAlreadyHaveAnErpxId(): void
    {
        $id = $this->draftWithCustomer('none@invalid.example');
        $this->db->update('ap_requests', ['erpx_party_id' => 7, 'erpx_tenant_id' => 1], 'id = ?', [$this->reqId]);
        $this->assertNull($this->verifyError($id));
    }

    public function testABadCustomerEmailIsRefusedWhenEditing(): void
    {
        $id = $this->draftWithCustomer('none@invalid.example');
        $err = null;
        try { ApInvoices::update($id, ['customer_email' => 'not-an-email']); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
        $this->assertNotNull($err);
    }

    public function testClosingTheLastRofRaisesALocalDraftAndDoesNotCallErpxForTheInvoice(): void
    {
        $this->treatment('general', ['pass', 'pass', 'pass', 'pass', 'pass']);
        $this->raise();
        $i = $this->inv();
        $this->assertSame('draft', $i['status']);
        $this->assertMatchesRegularExpression('/^AP-INV-\d{4}-\d{5}$/', $i['invoice_no']);
        $this->assertSame('Pacific Timber', $i['customer_name']);
        $this->assertCount(5, $this->lines());
        $this->assertSame(600.0, (float)$i['subtotal']);
        $this->assertSame(90.0, (float)$i['tax_amount']);
        $this->assertSame(690.0, (float)$i['total']);
        $this->assertSame([], $this->erpxPosts(), 'nothing is posted to ERPX until finance clicks Post');
    }

    public function testFailedContainerIsStillBilledAndRaisingTwiceMakesOneInvoice(): void
    {
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $this->raise();
        $this->assertCount(2, $this->lines());
        $this->assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoices')['n']);
    }

    public function testPriceComesFromErpxAndIsCachedForWhenErpxIsDown(): void
    {
        $this->treatment('perishable', ['pass']);
        $this->price = '99.99';
        $this->raise();
        $this->assertEqualsWithDelta(99.99, (float)$this->lines()[0]['unit_price'], 0.0001);
        // ERPX down at the next request: the cached price is used and the invoice is still created
        $req2 = ApId::uuid();
        $this->db->insert('ap_requests', ['id' => $req2, 'reference' => 'AP-209901-0002', 'status' => 'in_progress', 'customer_name' => 'B', 'customer_email' => 'b@x.com', 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
        $tid = ApId::uuid(); $con = ApId::uuid();
        $this->db->insert('ap_treatments', ['id' => $tid, 'request_id' => $req2, 'rof_type' => 'perishable', 'status' => 'closed', 'created_at' => '2099-01-01 00:00:00', 'updated_at' => '2099-01-01 00:00:00']);
        $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $req2, 'container_no' => 'MSKU1', 'created_at' => '2099-01-01 00:00:00']);
        $this->db->insert('ap_treatment_containers', ['id' => ApId::uuid(), 'treatment_id' => $tid, 'consignment_id' => $con, 'result' => 'pass']);
        $this->failNext = true;
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::raiseForRequest($req2);
        $i2 = $this->db->fetchOne('SELECT * FROM ap_invoices WHERE request_id = ?', [$req2]);
        $this->assertNotNull($i2);
        $this->assertEqualsWithDelta(99.99, (float)$this->db->fetchOne('SELECT unit_price FROM ap_invoice_lines WHERE invoice_id = ?', [$i2['id']])['unit_price'], 0.0001);
    }

    public function testNothingIsRaisedWhileATreatmentIsOpenOrAConsignmentIsUntreated(): void
    {
        $this->treatment('general', ['pass']);
        $this->treatment('general', [null], 'exposure');
        $this->raise();
        $this->assertNull($this->db->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$this->reqId]));
    }

    public function testReadinessSaysWhyNoInvoiceExistsAndWhenItCanBeRaised(): void
    {
        $r = ApInvoices::readiness($this->reqId);
        $this->assertSame(false, $r['can_raise']);
        $this->assertSame('No record of fumigation has been created for this request yet.', $r['reason']);
        $this->treatment('general', ['pass']);
        $this->treatment('general', [null], 'exposure');
        $r = ApInvoices::readiness($this->reqId);
        $this->assertSame(false, $r['can_raise']);
        $this->assertSame('1 record of fumigation is not closed yet.', $r['reason']);
        $this->db->update('ap_treatments', ['status' => 'closed'], "status = 'exposure'", []);
        $con = ApId::uuid();
        $this->db->insert('ap_consignments', ['id' => $con, 'request_id' => $this->reqId, 'container_no' => 'MSKU9999999', 'created_at' => '2099-01-01 00:00:00']);
        $r = ApInvoices::readiness($this->reqId);
        $this->assertSame('1 container is not in a record of fumigation yet.', $r['reason']);
        $this->db->delete('ap_consignments', 'id = ?', [$con]);
        $r = ApInvoices::readiness($this->reqId);
        $this->assertSame(true, $r['can_raise']);
        $this->assertSame('', $r['reason']);
        $this->assertSame(null, $r['invoice_id']);
    }

    public function testReadinessReportsAnExistingInvoice(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $r = ApInvoices::readiness($this->reqId);
        $this->assertSame((string)$this->inv()['id'], $r['invoice_id']);
        $this->assertSame('draft', $r['status']);
        $this->assertSame(false, $r['can_raise']);
    }

    public function testRaiseNowRaisesOrExplainsWhyNot(): void
    {
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        $msg = '';
        try { ApInvoices::raiseNow($this->reqId); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertSame('No record of fumigation has been created for this request yet.', $msg);
        $this->treatment('general', ['pass']);
        $id = ApInvoices::raiseNow($this->reqId);
        $this->assertSame((string)$this->inv()['id'], $id);
        $this->assertSame($id, ApInvoices::raiseNow($this->reqId));   // a second click finds the same invoice
    }

    public function testOneSharedInvoiceLineIsUsedByTheWorkspaceTheRecordAndTheBoard(): void
    {
        $root = dirname(__DIR__, 3) . '/';
        $api = (string)file_get_contents($root . 'api/allpest/invoices.php');
        $this->assertTrue(str_contains($api, "'readiness'") && str_contains($api, 'raiseNow'));
        $line = (string)file_get_contents($root . 'assets/js/allpest/invoice_line.js');
        foreach (['window.apInvoiceLine', 'Invoice not raised yet', 'Raise invoice', 'readiness=', 'raise_now'] as $n) { $this->assertTrue(str_contains($line, $n), "shared invoice line has $n"); }
        foreach (['modules/allpest_board/allpest_board.php', 'modules/allpest_rof/allpest_rof.php'] as $f) {
            $m = (string)file_get_contents($root . $f);
            $this->assertTrue(str_contains($m, 'invoice_line.js') && str_contains($m, 'apInvoiceLine'), "$f uses the shared line");
            $this->assertTrue(!str_contains($m, 'function invoiceLine'), "$f no longer carries its own copy");
        }
        $work = (string)file_get_contents($root . 'modules/allpest_work/allpest_work.php');
        $this->assertTrue(str_contains($work, 'id="s_inv"') && str_contains($work, 'invoice_line.js'), 'the technician workspace has an Invoice step');
        $rofjs = (string)file_get_contents($root . 'assets/js/allpest/rof.js');
        $this->assertTrue(str_contains($rofjs, 'apInvoiceLine') && str_contains($rofjs, 'T.request_id') && str_contains($rofjs, 'comes after'), 'the workspace explains the step before the record is closed');
        $rof = (string)file_get_contents($root . 'core/allpest/ApRof.php');
        $this->assertTrue(str_contains($rof, "'request_id' => \$t['request_id']"), 'the record carries its request id');
    }

    public function testFinanceCanEditADraftAndTotalsFollow(): void
    {
        $this->treatment('general', ['pass', 'pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $l = $this->lines();
        ApInvoices::update($id, ['discount' => '20.00', 'notes' => 'Agreed rate', 'lines' => [['id' => $l[0]['id'], 'unit_price' => '150.00', 'description' => 'Container A - special']]]);
        $i = $this->inv();
        $this->assertSame(270.0, (float)$i['subtotal']);       // 150 + 120
        $this->assertSame(20.0, (float)$i['discount']);
        $this->assertSame('Agreed rate', $i['notes']);
        $this->assertSame('Container A - special', $this->lines()[0]['description']);
        $this->assertGreaterThan(0.0, (float)$i['tax_amount']);
        $this->assertSame(round((float)$i['subtotal'] + (float)$i['tax_amount'] - 20, 2), round((float)$i['total'], 2));
    }

    public function testVerifyNeedsEveryLinePricedAndLocksTheInvoice(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $l = $this->lines();
        ApInvoices::update($id, ['lines' => [['id' => $l[0]['id'], 'unit_price' => '0']]]);
        try { ApInvoices::verify($id, 'fin1'); $this->fail('a zero-priced line must block verification'); } catch (InvalidArgumentException $e) { $this->assertStringContainsString('price', $e->getMessage()); }
        ApInvoices::update($id, ['lines' => [['id' => $l[0]['id'], 'unit_price' => '100']]]);
        ApInvoices::verify($id, 'fin1');
        $this->assertSame('verified', $this->inv()['status']);
        $this->assertSame('fin1', $this->inv()['verified_by']);
        $this->expectException(InvalidArgumentException::class);
        ApInvoices::update($id, ['notes' => 'late change']);
    }

    public function testVerifiedInvoiceCanBeReopenedUntilPosted(): void
    {
        $id = $this->verified();
        ApInvoices::reopen($id, 'fin1');
        $this->assertSame('draft', $this->inv()['status']);
    }

    public function testPostSendsToErpxOnceAndLocksTheInvoice(): void
    {
        $id = $this->verified();
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::post($id, 'fin1');
        ApInvoices::post($id, 'fin2');
        $posts = $this->erpxPosts();
        $this->assertCount(1, $posts);
        $b = json_decode((string)$posts[0]['body'], true);
        $this->assertCount(2, $b['items']);
        $this->assertSame('AP-209901-0001', $b['external_ref']);
        $this->assertSame('unpaid', $b['status']);
        $this->assertSame(7, $b['party_id']);
        $this->assertEqualsWithDelta((float)$this->inv()['total'], (float)$b['total'], 0.001);
        $i = $this->inv();
        $this->assertSame('posted', $i['status']);
        $this->assertSame('INV-101', $i['erpx_invoice_no']);
        $this->assertSame('fin1', $i['posted_by']);
    }

    public function testACustomerFromThePortalIsBilledToTheirErpxIdWithoutLookingThemUp(): void
    {
        $this->db->update('ap_requests', ['erpx_party_id' => 555], 'id = ?', [$this->reqId]);
        $id = $this->verified();
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::post($id, 'fin1');
        $this->assertSame(555, json_decode((string)$this->erpxPosts()[0]['body'], true)['party_id']);
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => str_contains($c['url'], 'parties.php'))));
    }

    public function testPostingADraftIsRefused(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->expectException(InvalidArgumentException::class);
        ApInvoices::post((string)$this->inv()['id'], 'fin1');
    }

    public function testFailedPostKeepsTheInvoiceAndTheWorkerRetriesIt(): void
    {
        $id = $this->verified();
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        $this->failNext = true;
        ApInvoices::post($id, 'fin1');                      // must not throw: ERPX trouble is retried later
        $i = $this->inv();
        $this->assertSame('posting', $i['status']);
        $this->assertSame(1, (int)$i['attempts']);
        $this->assertStringContainsString('timeout', (string)$i['last_error']);
        $this->assertSame(0, ApInvoices::retryPending(), 'backoff not elapsed');
        $this->now += 3600;
        $this->assertSame(1, ApInvoices::retryPending());
        $this->assertSame('posted', $this->inv()['status']);
        $this->assertSame(1, $this->invoiceCount);
    }

    public function testTimeoutAfterErpxCreatedItDoesNotMakeASecondErpxInvoice(): void
    {
        $id = $this->verified();
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        $this->timeoutAfterCreate = true;
        ApInvoices::post($id, 'fin1');
        $this->now += 3600;
        ApInvoices::retryPending();
        $this->assertSame(1, $this->invoiceCount);
        $this->assertSame('posted', $this->inv()['status']);
    }

    public function testInvoiceNumbersAreSequentialPerYear(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertTrue(str_ends_with((string)$this->inv()['invoice_no'], '-00001'));
    }

    public function testFinanceCanRemoveAChargeFromADraftAndTotalsFollow(): void
    {
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $l = $this->lines();
        ApInvoices::removeLine($id, (string)$l[1]['id'], 'fin1');
        $this->assertCount(1, $this->lines());
        $this->assertSame(120.0, (float)$this->inv()['subtotal']);
        $this->assertSame(138.0, (float)$this->inv()['total']);
    }

    public function testLastLineCannotBeRemovedAndAVerifiedInvoiceIsLocked(): void
    {
        $this->treatment('general', ['pass', 'pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $l = $this->lines();
        ApInvoices::removeLine($id, (string)$l[0]['id'], 'fin1');
        try { ApInvoices::removeLine($id, (string)$l[1]['id'], 'fin1'); $this->fail('the last line must stay'); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), 'last')); }
        ApInvoices::update($id, ['lines' => [['id' => $l[1]['id'], 'unit_price' => '100']]]);
        ApInvoices::verify($id, 'fin1');
        try { ApInvoices::removeLine($id, (string)$l[1]['id'], 'fin1'); $this->fail('verified invoice is locked'); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), 'verified')); }
    }

    public function testRemovedChargeStaysRemovedWhenTheScreenAndApiAreWired(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertTrue(str_contains((string)file_get_contents($root . '/api/allpest/invoices.php'), "'remove_line'"));
        $this->assertTrue(str_contains((string)file_get_contents($root . '/modules/allpest_invoices/allpest_invoices.php'), 'Remove'));
    }

    public function testPdfIsBuiltInMemoryWithTheErpxInvoiceLayout(): void
    {
        ApSettings::set('company_name', 'All Pest Hygiene Solutions');
        ApSettings::set('company_address', "12 Wharf Rd\nLautoka");
        ApSettings::set('invoice.bank_details', 'BSP 1234567 All Pest');
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $pdf = ApInvoices::pdf((string)$this->inv()['id']);
        $this->assertSame('Invoice-AP-INV-2099-00001.pdf', $pdf['name']);
        $this->assertSame('%PDF', substr($pdf['data'], 0, 4));
        $t = $this->pdfText($pdf['data']);
        foreach (['All Pest Hygiene Solutions', 'TAX INVOICE', 'Invoice no.', '#AP-INV-2099-00001', 'BILL TO', 'Pacific Timber', 'Description', 'Unit price', 'Methyl bromide fumigation (general) - container',
            'Subtotal', '240.00', '36.00', 'Total FJD', '276.00', 'Balance due', 'How to pay', 'BSP 1234567 All Pest', 'Fumigation request AP-209901-0001'] as $needle) {
            $this->assertTrue(str_contains($t, $needle), 'PDF should show: ' . $needle . "\n" . $t);
        }
        $this->assertFalse(str_contains($t, 'Draft'), 'the customer never sees internal statuses');
        $this->assertFalse(str_contains($t, 'Powered by'));
    }

    public function testNoInvoiceCodeWritesAPdfToDisk(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['core/allpest/ApInvoicePdf.php', 'core/allpest/ApInvoices.php', 'api/allpest/invoices.php'] as $f) {
            $src = (string)file_get_contents($root . '/' . $f);
            preg_match_all('~->Output\(([^)]*)\)~', $src, $m);
            foreach ($m[1] as $args) { $this->assertTrue((bool)preg_match('~[\'"]S[\'"]\s*$~', $args), "$f must only build the PDF in memory (Output $args)"); }
            $this->assertSame(0, preg_match('~(file_put_contents|fwrite|fputs|move_uploaded_file|tempnam|tmpfile)\(~', $src), "$f must not write files");
        }
    }

    public function testSendingEmailsThePdfToTheCustomerAndRecordsItWithoutTouchingErpx(): void
    {
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        ApInvoices::sendToCustomer($id, 'tech1');
        $this->assertCount(1, $this->sent);
        $m = $this->sent[0];
        $this->assertSame('b@example.com', $m['to']);
        $this->assertTrue(str_contains($m['subject'], 'AP-INV-2099-00001'));
        $this->assertTrue(str_contains($m['body'], 'Pacific Timber'));
        $this->assertSame('Invoice-AP-INV-2099-00001.pdf', $m['attachments'][0]['filename']);
        $this->assertSame('application/pdf', $m['attachments'][0]['mimetype']);
        $this->assertSame('%PDF', substr($m['attachments'][0]['data'], 0, 4));
        $i = $this->inv();
        $this->assertNotEmpty($i['sent_at']);
        $this->assertSame('b@example.com', $i['sent_to']);
        $this->assertSame('tech1', $i['sent_by']);
        $this->assertSame('draft', $i['status'], 'sending to the customer does not post or verify anything');
        $this->assertSame([], $this->erpxPosts());
    }

    public function testSendCanGoToAnotherAddressAndRefusesBadOnes(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        ApInvoices::sendToCustomer($id, 'tech1', 'accounts@customer.example');
        $this->assertSame('accounts@customer.example', $this->sent[0]['to']);
        foreach (['not-an-email', '', 'none@invalid.example'] as $bad) {
            $this->db->update('ap_invoices', ['customer_email' => $bad], 'id = ?', [$id]);
            try { ApInvoices::sendToCustomer($id, 'tech1'); $this->fail("'$bad' must be refused"); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), 'email')); }
        }
        $this->assertCount(1, $this->sent);
    }

    public function testAnUnpricedInvoiceCannotBeSentAndAFailedSendIsNotRecorded(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        $l = $this->lines();
        ApInvoices::update($id, ['lines' => [['id' => $l[0]['id'], 'unit_price' => '0']]]);
        try { ApInvoices::sendToCustomer($id, 'tech1'); $this->fail('unpriced'); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), 'price')); }
        ApInvoices::update($id, ['lines' => [['id' => $l[0]['id'], 'unit_price' => '100']]]);
        $this->mailFails = true;
        try { ApInvoices::sendToCustomer($id, 'tech1'); $this->fail('mail down'); } catch (RuntimeException $e) { $this->assertTrue(str_contains($e->getMessage(), 'smtp down')); }
        $this->assertEmpty($this->inv()['sent_at'], 'a failed send is not recorded as sent');
        $this->assertSame([], $this->sent);
    }

    public function testPostingToErpxStillWorksAfterTheCustomerWasEmailed(): void
    {
        $id = $this->verified();
        ApInvoices::sendToCustomer($id, 'tech1');
        ApInvoices::post($id, 'fin1');
        $this->assertContains($this->inv()['status'], ['posted', 'posting']);
        $this->assertNotEmpty($this->inv()['sent_at']);
    }

    public function testInvoicesScreenApiAndMenuAreWired(): void
    {
        $root = dirname(__DIR__, 3);
        $mod = (string)file_get_contents($root . '/modules/allpest_invoices/allpest_invoices.php');
        $api = (string)file_get_contents($root . '/api/allpest/invoices.php');
        foreach (['Send to ERPX', 'Approve and send to ERPX', 'Reopen for changes', 'api/allpest/invoices.php'] as $needle) { $this->assertTrue(str_contains($mod, $needle), $needle); }
        foreach (["'verify'", "'post'", "'approve'", "'update'", "'reopen'", "'admin.invoices'"] as $needle) { $this->assertTrue(str_contains($api, $needle), $needle); }
        $this->assertTrue(isset(ApForms::moduleEntries()['allpest_invoices']));
        $this->assertFalse(str_contains($mod, 'alert('));
        $settings = (string)file_get_contents($root . '/api/allpest/settings.php') . (string)file_get_contents($root . '/modules/allpest_settings/allpest_settings.php');
        foreach (['invoice.bank_details', 'invoice.footer_notes', 'invoice.label_color', 'invoice.currency', 'invoice.company_tin', 'invoice.vat_no'] as $needle) { $this->assertTrue(str_contains($settings, "'$needle'"), $needle); }
        foreach (['Download PDF', 'Email to customer'] as $needle) { $this->assertTrue(str_contains($mod, $needle), $needle); }
        foreach (["'send'", "'invoice.send'", "'invoice.view'", 'application/pdf'] as $needle) { $this->assertTrue(str_contains($api, $needle), $needle); }
    }

    public function testPricesFallBackToTheLocalCopyWhenErpxIsDown(): void
    {
        ApErpxCatalog::remember('FUM-GEN', 'Fumigation general', '133.00');
        $this->treatment('general', ['pass']);
        $this->erpxDown = true;
        $this->raise();
        $this->assertSame('133.00', number_format((float)$this->lines()[0]['unit_price'], 2, '.', ''), 'invoicing carries on from the saved ERPX price');
    }

    public function testALivePriceIsKeptForNextTime(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('120.00', ApErpxCatalog::price('FUM-GEN'));
    }

    public function testAutoPostIsOffByDefault(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('draft', $this->inv()['status']);
        $this->assertCount(0, $this->sent);
    }

    public function testAutoPostVerifiesAndPostsWhenEverythingIsReady(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('posted', $this->inv()['status']);
        $this->assertNotEmpty($this->inv()['erpx_invoice_no']);
        $this->assertSame('system', $this->inv()['verified_by']);
    }

    public function testAutoPostWaitsForAHumanWhenTheCustomerCannotBeIdentified(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $this->db->update('ap_requests', ['customer_email' => 'x@invalid.example', 'customer_tin' => null], 'id = ?', [$this->reqId]);
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('draft', $this->inv()['status'], 'a placeholder email would merge customers in ERPX');
    }

    public function testAutoPostWaitsWhenALineHasNoPrice(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $this->price = '0.00';
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('draft', $this->inv()['status']);
    }

    public function testAutoPostQueuesWhenErpxIsDownAndTheWorkerFinishesIt(): void
    {
        ApErpxCatalog::remember('FUM-GEN', 'Fumigation general', '120.00');
        ApSettings::set('invoice.mode', 'auto');
        $this->treatment('general', ['pass']);
        $this->erpxDown = true;
        $this->raise();
        $this->assertSame('posting', $this->inv()['status'], 'invoice exists locally and waits for ERPX');
        $this->erpxDown = false;
        $this->now += 4000;
        ApInvoices::retryPending();
        $this->assertSame('posted', $this->inv()['status']);
    }

    public function testAutoEmailSendsThePdfOnceWhenTheInvoicePosts(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        ApSettings::set('invoice.auto_email', '1');
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertCount(1, $this->sent);
        $this->assertSame('b@example.com', $this->sent[0]['to']);
        $this->assertNotNull($this->inv()['sent_at']);
        ApInvoices::retryPending();
        $this->assertCount(1, $this->sent, 'never emailed twice');
    }

    public function testAFailedAutoEmailDoesNotUndoThePosting(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        ApSettings::set('invoice.auto_email', '1');
        $this->mailFails = true;
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('posted', $this->inv()['status']);
        $this->assertNull($this->inv()['sent_at']);
    }

    public function testAutoEmailAlsoFollowsAManualPost(): void
    {
        ApSettings::set('invoice.auto_email', '1');
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertCount(0, $this->sent, 'nothing is sent while the invoice is still a draft');
        ApInvoices::verify($this->inv()['id'], 'fin');
        ApInvoices::post($this->inv()['id'], 'fin');
        $this->assertCount(1, $this->sent);
    }

    public function testAnInvoiceCanBeBilledToACustomerPickedFromTheErpxCopy(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->db->insert('ap_erpx_parties', ['id' => ApId::uuid(), 'conn_key' => ApErpxCatalog::connKey(), 'erpx_id' => 42, 'party_code' => 'CUST-42', 'name' => 'Coral Bay Exports', 'email' => 'accounts@coral.fj', 'tin' => '11-1', 'phone' => '999', 'address' => 'Lautoka']);
        ApInvoices::update($this->inv()['id'], ['erpx_party_id' => 42]);
        $i = $this->inv();
        $this->assertSame('Coral Bay Exports', $i['customer_name']);
        $this->assertSame('accounts@coral.fj', $i['customer_email']);
        $this->assertSame('11-1', $i['customer_tin']);
        $this->assertSame('Lautoka', $i['customer_address']);
        $this->assertSame(42, (int)$this->db->fetchOne('SELECT erpx_party_id FROM ap_requests WHERE id = ?', [$this->reqId])['erpx_party_id']);
        ApInvoices::verify($i['id'], 'fin');
        ApInvoices::post($i['id'], 'fin');
        $created = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && str_contains($c['url'], 'invoices.php')));
        $this->assertSame(42, json_decode((string)$created[0]['body'], true)['party_id'], 'posted to exactly that ERPX customer');
        $this->assertCount(0, array_filter($this->calls, fn ($c) => str_contains($c['url'], 'parties.php')), 'no find-or-create needed');
    }

    public function testAnUnknownErpxCustomerIsRefused(): void
    {
        $this->treatment('general', ['pass']);
        $this->raise();
        $threw = false;
        try { ApInvoices::update($this->inv()['id'], ['erpx_party_id' => 999]); } catch (InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw);
    }

    public function testEmailOnGenerationSendsAtOnceEvenWhenFinanceReviewsBeforePosting(): void
    {
        ApSettings::set('invoice.auto_email', 'generated');
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('draft', $this->inv()['status'], 'posting to ERPX is still finance\'s call');
        $this->assertCount(1, $this->sent);
        $this->assertSame('b@example.com', $this->sent[0]['to']);
        ApInvoices::verify($this->inv()['id'], 'fin');
        ApInvoices::post($this->inv()['id'], 'fin');
        $this->assertCount(1, $this->sent, 'not emailed a second time when it posts');
    }

    public function testEmailOnGenerationWaitsUntilTheInvoiceIsSendable(): void
    {
        ApSettings::set('invoice.auto_email', 'generated');
        $this->price = '0.00';
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertCount(0, $this->sent, 'never email an unpriced invoice');
        $this->price = '120.00';
        $this->db->update('ap_invoice_lines', ['unit_price' => '120.00'], 'invoice_id = ?', [$this->inv()['id']]);
        ApInvoices::update($this->inv()['id'], ['notes' => 'priced']);
        ApInvoices::verify($this->inv()['id'], 'fin');
        ApInvoices::post($this->inv()['id'], 'fin');
        $this->assertCount(1, $this->sent, 'goes out when it posts instead');
    }

    public function testEmailOnGenerationWithAutoPostSendsOnceAndPostsToo(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        ApSettings::set('invoice.auto_email', 'generated');
        $this->treatment('general', ['pass']);
        $this->raise();
        $this->assertSame('posted', $this->inv()['status']);
        $this->assertCount(1, $this->sent);
    }

    public function testApproveSavesChecksAndPostsInOneStep(): void
    {
        $this->treatment('general', ['pass', 'fail']);
        $this->raise();
        $id = (string)$this->inv()['id'];
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::approve($id, ['notes' => 'Checked by finance', 'discount' => '5'], 'fin1');
        $i = $this->inv();
        $this->assertSame('posted', $i['status']);
        $this->assertSame('Checked by finance', $i['notes']);
        $this->assertSame('fin1', $i['verified_by']);
        $this->assertSame('fin1', $i['posted_by']);
        $this->assertCount(1, $this->erpxPosts());
    }

    public function testApproveStopsAtTheFirstProblemAndKeepsTheEditsAsADraft(): void
    {
        $id = $this->draftWithCustomer('', '');
        $this->db->update('ap_requests', ['erpx_party_id' => null], 'id = ?', [$this->reqId]);
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        $msg = '';
        try { ApInvoices::approve($id, ['notes' => 'kept'], 'fin1'); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
        $this->assertStringContainsString('email address or TIN', $msg);
        $this->assertSame('draft', $this->inv()['status']);
        $this->assertSame('kept', $this->inv()['notes']);
        $this->assertCount(0, $this->erpxPosts());
    }

    public function testApproveOnAnAlreadyVerifiedInvoiceJustPostsIt(): void
    {
        $id = $this->verified();
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::approve($id, [], 'fin2');
        $this->assertSame('posted', $this->inv()['status']);
    }

    public function testNextStepNamesWhatToDoForEachStage(): void
    {
        $this->assertSame('check', ApInvoices::nextStep(['status' => 'draft', 'sent_at' => null])['key']);
        $this->assertSame('post', ApInvoices::nextStep(['status' => 'verified', 'sent_at' => null])['key']);
        $this->assertSame('wait', ApInvoices::nextStep(['status' => 'posting', 'sent_at' => null, 'last_error' => null])['key']);
        $this->assertSame('fix', ApInvoices::nextStep(['status' => 'posting', 'sent_at' => null, 'last_error' => 'ERPX down'])['key']);
        $this->assertSame('email', ApInvoices::nextStep(['status' => 'posted', 'sent_at' => null])['key']);
        $this->assertSame('done', ApInvoices::nextStep(['status' => 'posted', 'sent_at' => '2099-01-05 00:00:00'])['key']);
    }

    // ---- ERPX draft flow: raised when every record is closed, kept as a DRAFT in ERPX; finance verifies, posts and emails there ----

    private function erpxDraftMode(): void { ApSettings::set('invoice.mode', 'erpx_draft'); ApSettings::set('invoice.auto_email', 'generated'); }

    /** @return array<int,array<string,mixed>> the bodies sent to POST invoices.php */
    private function invoicePosts(): array
    {
        $out = [];
        foreach ($this->calls as $c) { if ($c['method'] === 'POST' && str_contains($c['url'], 'invoices.php')) { $out[] = json_decode((string)$c['body'], true); } }
        return $out;
    }

    public function testErpxDraftIsTheDefaultWay(): void
    {
        $this->db->query("DELETE FROM ap_settings WHERE setting_key = 'invoice.mode'");
        $this->assertSame('erpx_draft', ApInvoices::mode());
        ApSettings::set('invoice.mode', 'auto');
        $this->assertSame('auto', ApInvoices::mode());
    }

    public function testWhenTheLastRecordClosesTheInvoiceGoesIntoErpxAsADraftAndIsNeitherPostedNorEmailed(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass', 'pass']);
        $this->raiseAndApprove();
        $inv = $this->inv();
        $this->assertSame('in_erpx', $inv['status']);
        $this->assertSame(101, (int)$inv['erpx_invoice_id']);
        $posts = $this->invoicePosts();
        $this->assertSame(1, count($posts));
        $this->assertSame('draft', $posts[0]['status'], 'ERPX keeps it as a draft for finance');
        $this->assertSame(2, count($posts[0]['items']));
        $this->assertSame([], $this->sent, 'finance emails it from ERPX, not this app');
        foreach ($this->calls as $c) { $this->assertTrue($c['method'] !== 'PATCH', 'nothing posts it'); }
        $this->assertSame('erpx', ApInvoices::nextStep($inv)['key']);
    }

    public function testNothingGoesToErpxWhileARecordOfTheRequestIsStillOpen(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass']);
        $this->treatment('perishable', ['pass'], 'dosed');
        $this->raise();
        $this->assertTrue(!$this->db->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$this->reqId]));
        $this->assertSame([], $this->invoicePosts());
    }

    public function testACustomerERPXCannotTellApartStaysALocalDraftWithTheReason(): void
    {
        $this->erpxDraftMode();
        $this->db->update('ap_requests', ['customer_email' => '', 'customer_tin' => ''], 'id = ?', [$this->reqId]);
        $this->treatment('perishable', ['pass']);
        $this->raise();
        $inv = $this->inv();
        $this->assertSame('draft', $inv['status']);
        try { ApInvoices::approve((string)$inv['id'], [], 'u-tech'); $this->assertTrue(false, 'approve must refuse'); } catch (InvalidArgumentException $e) { $this->assertTrue(str_contains($e->getMessage(), "customer's real email address or TIN"), 'the person sees what to fix'); }
        $this->assertSame('draft', $this->inv()['status']);
        $this->assertSame([], $this->invoicePosts());
        ApInvoices::approve((string)$inv['id'], ['customer_email' => 'accounts@coral.example'], 'u-tech');
        $this->assertSame('in_erpx', $this->inv()['status'], 'once the email is entered it goes');
    }

    public function testWhenErpxIsDownTheDraftIsQueuedAndStillGoesAsADraftLater(): void
    {
        $this->erpxDraftMode();
        ApSettings::set('price.cache.FUM-PER', '120.00');   // the saved ERPX price list still prices it while ERPX is unreachable
        $this->erpxDown = true;
        $this->treatment('perishable', ['pass']);
        $this->raiseAndApprove();
        $this->assertSame('posting', $this->inv()['status']);
        $this->erpxDown = false;
        $this->now += 7200;
        ApInvoices::setClient(new ApErpxClient('https://erp.test', 'k', $this->http()));
        ApInvoices::retryPending();
        $this->assertSame('in_erpx', $this->inv()['status']);
        $posts = $this->invoicePosts();
        $this->assertSame('draft', end($posts)['status']);
    }

    public function testOnceFinanceHasPostedItInErpxThisAppShowsItAsPostedAndNeverEmailsIt(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass']);
        $this->raiseAndApprove();
        $id = (string)$this->inv()['id'];
        $this->assertSame(false, ApInvoices::refreshFromErpx($id), 'still a draft in ERPX: nothing changes');
        $this->assertSame('in_erpx', $this->inv()['status']);
        $this->erpxStatus = 'unpaid';
        $this->assertSame(true, ApInvoices::refreshFromErpx($id));
        $inv = $this->inv();
        $this->assertSame('posted', $inv['status']);
        $this->assertTrue(!empty($inv['posted_at']));
        $this->assertSame([], $this->sent);
        $this->assertSame('done', ApInvoices::nextStep($inv)['key']);
        $this->assertSame(false, ApInvoices::refreshFromErpx($id), 'already posted');
    }

    public function testTheWorkerChecksInvoicesWaitingInErpxAndAnErpxProblemNeverBreaksIt(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass']);
        $this->raiseAndApprove();
        $this->erpxStatus = 'paid';
        $this->assertSame(1, ApInvoices::syncFromErpx());
        $this->assertSame('posted', $this->inv()['status']);
        $this->db->update('ap_invoices', ['status' => 'in_erpx'], 'request_id = ?', [$this->reqId]);
        $this->erpxDown = true;
        $this->assertSame(0, ApInvoices::syncFromErpx());
        $this->assertSame('in_erpx', $this->inv()['status']);
    }

    public function testTheInvoiceScreensKnowTheNewStage(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['modules/allpest_invoices/allpest_invoices.php', 'modules/allpest_jobs/allpest_jobs.php', 'assets/js/allpest/invoice_line.js'] as $f) {
            $this->assertTrue(str_contains((string)file_get_contents($root . '/' . $f), 'in_erpx'), "$f shows the In ERPX stage");
        }
        $st = (string)file_get_contents($root . '/api/allpest/settings.php');
        $this->assertTrue(str_contains($st, "'erpx_draft'"), 'the release setting accepts the new way');
    }

    private function accountsAdjust(): void
    {
        $this->erpxData = ['subtotal' => '100.00', 'tax_amount' => '15.00', 'discount' => '0.00', 'total' => '115.00', 'items' => [
            ['item_name' => 'Fumigation', 'description' => 'Fumigation, 1 container (adjusted by accounts)', 'qty' => '1.00', 'unit_price' => '100.00', 'tax_rate' => '15.00', 'tax_amount' => '15.00', 'amount' => '115.00']]];
    }

    public function testWhenAccountsChangesTheDraftInErpxTheAmountsAndLinesHereFollow(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass']);
        $this->raiseAndApprove();
        $id = (string)$this->inv()['id'];
        $this->assertSame(138.0, (float)$this->inv()['total']);
        $this->accountsAdjust();
        $this->assertSame(true, ApInvoices::refreshFromErpx($id));
        $inv = $this->inv();
        $this->assertSame('in_erpx', $inv['status'], 'still a draft in ERPX');
        $this->assertSame(115.0, (float)$inv['total']);
        $this->assertSame(100.0, (float)$inv['subtotal']);
        $this->assertSame(15.0, (float)$inv['tax_amount']);
        $this->assertSame(138.0, (float)$inv['adjusted_from'], 'what All Pest first raised is kept so staff can see it was adjusted');
        $lines = $this->lines();
        $this->assertSame(1, count($lines));
        $this->assertSame(100.0, (float)$lines[0]['unit_price']);
        $this->assertSame(115.0, (float)$lines[0]['amount']);
        $this->assertSame(false, ApInvoices::refreshFromErpx($id), 'nothing new in ERPX');
        $this->assertSame(138.0, (float)$this->inv()['adjusted_from']);
    }

    public function testTheAmountsAreAlsoTakenWhenItIsPostedAndERPXSendsNoAmountsChangesNothing(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass']);
        $this->raiseAndApprove();
        $id = (string)$this->inv()['id'];
        $this->erpxStatus = 'unpaid';
        $this->accountsAdjust();
        $this->assertSame(true, ApInvoices::refreshFromErpx($id));
        $inv = $this->inv();
        $this->assertSame('posted', $inv['status']);
        $this->assertSame(115.0, (float)$inv['total']);
        $this->assertSame(138.0, (float)$inv['adjusted_from']);
        // an ERPX reply with no amounts (older server) must not blank the invoice
        $this->db->update('ap_invoices', ['status' => 'in_erpx'], 'id = ?', [$id]);
        $this->erpxData = [];
        $this->assertSame(true, ApInvoices::refreshFromErpx($id));
        $this->assertSame(115.0, (float)$this->inv()['total']);
    }

    public function testStaffSeeThatAccountsAdjustedTheInvoice(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertTrue(str_contains((string)file_get_contents($root . '/modules/allpest_invoices/allpest_invoices.php'), 'adjusted_from'));
    }
    private function raiseAndApprove(): void
    {
        $this->raise();
        $inv = $this->inv();
        if ($inv && $inv['status'] === 'draft') { ApInvoices::approve((string)$inv['id'], [], 'u-tech'); }
    }

    public function testTheInvoiceWaitsAsADraftForTheTechnicianAndNothingGoesToErpxUntilApproved(): void
    {
        $this->erpxDraftMode();
        $this->treatment('perishable', ['pass', 'pass']);
        $this->raise();
        $inv = $this->inv();
        $this->assertSame('draft', $inv['status']);
        $this->assertSame([], $this->invoicePosts(), 'nothing is sent while it waits for a check');
        $this->assertSame('check', ApInvoices::nextStep($inv)['key']);
        $lines = $this->lines();
        ApInvoices::approve((string)$inv['id'], ['lines' => [['id' => $lines[0]['id'], 'unit_price' => '100.00']]], 'u-tech');
        $after = $this->inv();
        $this->assertSame('in_erpx', $after['status']);
        $posts = $this->invoicePosts();
        $this->assertSame(1, count($posts));
        $this->assertSame('draft', $posts[0]['status']);
        $this->assertSame(100.0, (float)$posts[0]['items'][0]['unit_price'], 'the technician\'s change is what finance receives');
    }

    public function testTheAutoWayStillSendsWithoutACheck(): void
    {
        ApSettings::set('invoice.mode', 'auto');
        $this->treatment('perishable', ['pass']);
        $this->raise();
        $this->assertSame('posted', $this->inv()['status']);
    }

    public function testATechnicianMayEditAndApproveTheDraftOfTheirOwnJobOnly(): void
    {
        $api = (string)file_get_contents(dirname(__DIR__, 3) . '/api/allpest/invoices.php');
        $this->assertTrue(str_contains($api, "'invoice.edit'"), 'the API has a technician edit permission');
        $acc = (string)file_get_contents(dirname(__DIR__, 3) . '/core/allpest/ApAccess.php');
        $this->assertTrue(str_contains($acc, "'invoice.edit'"), 'technicians hold it');
        $mod = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/allpest_invoices/allpest_invoices.php');
        $this->assertTrue(str_contains($mod, "'invoice.edit'"), 'the screen shows the edit and approve controls to them');
    }


    // ---- invoice lines and prices come from the ERPX products, with a saved local copy for when ERPX is unreachable ----

    public function testLinesUseTheErpxProductNameAndPriceAndGoToErpxUnderThatName(): void
    {
        $this->erpxDraftMode();
        $this->productName = 'Methyl bromide fumigation - perishable';
        $this->treatment('perishable', ['pass', 'pass']);
        $this->raiseAndApprove();
        $lines = $this->lines();
        $this->assertTrue(str_starts_with((string)$lines[0]['description'], 'Methyl bromide fumigation - perishable - container'), 'the ERPX product name leads the line');
        $this->assertSame(120.0, (float)$lines[0]['unit_price']);
        $posts = $this->invoicePosts();
        $this->assertSame('Methyl bromide fumigation - perishable', $posts[0]['items'][0]['item_name'], 'ERPX shows its own product name');
    }

    public function testWhenErpxIsUnreachableTheSavedProductNameAndPriceAreUsed(): void
    {
        ApErpxCatalog::remember('FUM-PER', 'Perishable fumigation (saved)', '95.00', 'container');
        $this->erpxDown = true;
        $this->treatment('perishable', ['pass']);
        $this->raise();
        $l = $this->lines()[0];
        $this->assertSame(95.0, (float)$l['unit_price']);
        $this->assertTrue(str_starts_with((string)$l['description'], 'Perishable fumigation (saved) - container'));
    }

    public function testASavedNameIsNotWipedByAPriceOnlyRefresh(): void
    {
        ApErpxCatalog::remember('FUM-PER', 'Perishable fumigation', '95.00', 'container');
        ApErpxCatalog::remember('FUM-PER', '', '99.00');
        $p = ApErpxCatalog::product('FUM-PER');
        $this->assertSame('Perishable fumigation', $p['name']);
        $this->assertSame(99.0, (float)$p['selling_price']);
    }

    public function testTheProductCopyRefreshesByItselfWhenOldAndNotBefore(): void
    {
        $this->productName = 'Fumigation';
        $client = new ApErpxClient('https://erp.test', 'k', $this->http());
        $this->assertTrue(ApErpxCatalog::syncIfStale(3600, $client) !== null, 'never synced: do it');
        $before = count($this->calls);
        $this->assertSame(null, ApErpxCatalog::syncIfStale(3600, $client), 'fresh: leave it');
        $this->assertSame($before, count($this->calls));
        ApSettings::set('erpx.last_sync', gmdate('Y-m-d H:i:s', time() - 7200));
        $this->assertTrue(ApErpxCatalog::syncIfStale(3600, $client) !== null, 'two hours old: do it');
        $this->assertTrue(str_contains((string)file_get_contents(dirname(__DIR__, 3) . '/cron/allpest_worker.php'), 'syncIfStale'), 'the worker runs it');
    }
}
