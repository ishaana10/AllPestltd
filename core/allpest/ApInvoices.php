<?php
declare(strict_types=1);

require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApErpxClient.php';
require_once __DIR__ . '/ApErpxCatalog.php';
require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApAudit.php';
require_once __DIR__ . '/ApAccess.php';
require_once __DIR__ . '/ApBranding.php';
require_once __DIR__ . '/ApUploads.php';
require_once __DIR__ . '/ApInvoicePdf.php';

/**
 * One local invoice per request (ap_invoices + ap_invoice_lines), laid out like a NuvisERPX invoice. Created when the last
 * ROF closes. Default way (invoice.mode = erpx_draft): it goes into ERPX as a DRAFT straight away (status in_erpx) and finance verifies, posts and emails it
 * there; this app only watches for it to be posted (syncFromErpx). Older ways, kept as options: auto / reviewed, where it is created as a draft here and
 * finance checks it here too. In the older ways:
 * ROF closes; finance edits and verifies it; a finance click posts it to ERPX. States: draft -> verified -> posting -> posted
 * (posting = sent by finance but ERPX has not accepted it yet; the worker retries with backoff). Posting never throws on ERPX trouble.
 * Money is handled as integer cents. ERPX prices are cached so an invoice can still be raised while ERPX is down.
 */
final class ApInvoices
{
    private static $clock = null;
    private static ?ApErpxClient $client = null;

    public static function setClock(?callable $clock): void { self::$clock = $clock; }
    public static function setClient(?ApErpxClient $c): void { self::$client = $c; }

    /** @var callable|null fn(string $to, string $subject, string $htmlBody, array $attachments): void  (throws on failure) */
    private static $mailer = null;
    public static function setMailer(?callable $m): void { self::$mailer = $m; }

    /** How invoices are released. erpx_draft (default): a person checks it here, then Approve puts it into ERPX as a draft and finance finishes it there. reviewed: finance checks and posts here. auto: posted without a check. */
    public static function mode(): string
    {
        $m = (string)ApSettings::get('invoice.mode', 'erpx_draft');
        return in_array($m, ['auto', 'reviewed', 'erpx_draft'], true) ? $m : 'erpx_draft';
    }

    private static function now(): DateTimeImmutable
    {
        return self::$clock !== null ? (self::$clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function client(): ApErpxClient
    {
        if (self::$client) { return self::$client; }
        $url = (string)ApSettings::get('erpx.base_url', '');
        $key = (string)ApSettings::get('erpx.api_key', '');
        if ($url === '' || $key === '') { throw new RuntimeException('ERPX base URL / API key is not set.'); }
        return new ApErpxClient($url, $key, ApErpxClient::curlHttp());
    }

    /** "120.00" -> 12000. */
    public static function toCents(string $dec): int
    {
        if (!preg_match('/^\s*(-?)(\d+)(?:\.(\d*))?\s*$/', $dec, $m)) { throw new RuntimeException("Bad amount '{$dec}'."); }
        $frac = str_pad(substr(($m[3] ?? '') . '000', 0, 3), 3, '0');
        $cents = (int)$m[2] * 100 + (int)substr($frac, 0, 2) + ((int)$frac[2] >= 5 ? 1 : 0);
        return $m[1] === '-' ? -$cents : $cents;
    }

    private static function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Tax in cents for a line at a percentage given with up to two decimals (basis points). */
    private static function taxCents(int $cents, string $rate): int
    {
        $bp = self::toCents($rate === '' ? '0' : $rate);
        return intdiv($cents * $bp + 5000, 10000);
    }

    private static function dec($v): string { return number_format((float)$v, 2, '.', ''); }

    private static function nextNumber(): string
    {
        $year = self::now()->format('Y');
        $last = ApDb::get()->fetchOne('SELECT invoice_no FROM ap_invoices WHERE invoice_no LIKE ? ORDER BY invoice_no DESC LIMIT 1', ["AP-INV-$year-%"]);
        return sprintf('AP-INV-%s-%05d', $year, $last ? (int)substr((string)$last['invoice_no'], -5) + 1 : 1);
    }

    /**
     * An ERPX product as the invoice needs it: price in cents and the name ERPX gives it. Read live when ERPX answers (and saved); when it does not, the saved
     * copy (or the older price cache) is used, else price 0 and no name (the person enters the price).
     * @return array{cents:int,name:string}
     */
    private static function productFor(string $code): array
    {
        if ($code === '') { return ['cents' => 0, 'name' => '']; }
        try {
            $row = self::client()->product($code);
            $price = (string)$row['selling_price'];
            $cents = self::toCents($price);
            ApErpxCatalog::remember($code, trim((string)($row['name'] ?? '')), $price, trim((string)($row['unit'] ?? '')));
            return ['cents' => $cents, 'name' => trim((string)($row['name'] ?? ''))];
        } catch (Throwable $e) {
            $saved = ApErpxCatalog::product($code);
            $price = $saved ? (string)$saved['selling_price'] : (string)ApSettings::get('price.cache.' . $code, '');
            return ['cents' => $price === '' ? 0 : self::toCents($price), 'name' => $saved ? trim((string)$saved['name']) : ''];
        }
    }

    /**
     * Where a request stands for invoicing: the invoice if there is one, otherwise whether it can be raised now and, if not, why in plain words.
     * @return array{invoice_id:?string,status:?string,can_raise:bool,reason:string}
     */
    public static function readiness(string $requestId): array
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT id, status FROM ap_invoices WHERE request_id = ?', [$requestId]);
        if ($inv) { return ['invoice_id' => (string)$inv['id'], 'status' => (string)$inv['status'], 'can_raise' => false, 'reason' => '']; }
        $none = ['invoice_id' => null, 'status' => null, 'can_raise' => false];
        if (!(int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_treatments WHERE request_id = ?', [$requestId])['n']) { return $none + ['reason' => 'No record of fumigation has been created for this request yet.']; }
        $open = (int)$db->fetchOne("SELECT COUNT(*) AS n FROM ap_treatments WHERE request_id = ? AND status <> 'closed'", [$requestId])['n'];
        if ($open > 0) { return $none + ['reason' => $open === 1 ? '1 record of fumigation is not closed yet.' : "$open records of fumigation are not closed yet."]; }
        $left = (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_consignments c WHERE c.request_id = ? AND NOT EXISTS (SELECT 1 FROM ap_treatment_containers tc WHERE tc.consignment_id = c.id)', [$requestId])['n'];
        if ($left > 0) { return $none + ['reason' => $left === 1 ? '1 container is not in a record of fumigation yet.' : "$left containers are not in a record of fumigation yet."]; }
        return ['invoice_id' => null, 'status' => null, 'can_raise' => true, 'reason' => ''];
    }

    /** The "Raise invoice" button: returns the invoice id (an existing invoice is returned, never doubled) or says in plain words why it cannot be raised yet. */
    public static function raiseNow(string $requestId): string
    {
        $r = self::readiness($requestId);
        if ($r['invoice_id'] !== null) { return $r['invoice_id']; }
        if (!$r['can_raise']) { throw new InvalidArgumentException($r['reason']); }
        self::raiseForRequest($requestId);
        $inv = ApDb::get()->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$requestId]);
        if (!$inv) { throw new InvalidArgumentException('The invoice could not be raised. Check the ERPX product codes and prices in Settings.'); }
        return (string)$inv['id'];
    }

    public static function raiseForRequest(string $requestId): void
    {
        $db = ApDb::get();
        if ($db->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$requestId])) { return; }
        $treatments = $db->fetchAll('SELECT id, status, rof_type FROM ap_treatments WHERE request_id = ?', [$requestId]);
        if (!$treatments) { return; }
        foreach ($treatments as $t) { if ($t['status'] !== 'closed') { return; } }
        $uncovered = $db->fetchOne('SELECT COUNT(*) AS n FROM ap_consignments c WHERE c.request_id = ? AND NOT EXISTS (SELECT 1 FROM ap_treatment_containers tc WHERE tc.consignment_id = c.id)', [$requestId]);
        if ((int)$uncovered['n'] > 0) { return; }   // never invoice a partial request

        $req = $db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$requestId]);
        $rate = (string)ApSettings::get('erpx.tax_rate', '0');
        $fiji = self::now()->setTimezone(new DateTimeZone('Pacific/Fiji'));
        $now = self::now()->format('Y-m-d H:i:s');
        $id = ApId::uuid();
        $lines = [];
        $prices = [];
        $prod = [];
        $sub = 0;
        $tax = 0;
        $n = 0;
        foreach ($treatments as $t) {
            $code = trim((string)ApSettings::get('erpx.product.' . $t['rof_type'], ''));
            $prod[$code] ??= self::productFor($code);
            $prices[$code] = $prod[$code]['cents'];
            $pname = $prod[$code]['name'];
            $rows = $db->fetchAll('SELECT tc.id, tc.result, c.container_no FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no, tc.id', [$t['id']]);
            foreach ($rows as $r) {
                $p = $prices[$code];
                $lt = self::taxCents($p, $rate);
                $sub += $p; $tax += $lt;
                $lines[] = ['id' => ApId::uuid(), 'invoice_id' => $id, 'sort_no' => ++$n, 'treatment_id' => $t['id'], 'container_id' => $r['id'],
                    'item_name' => $pname !== '' ? $pname : null,
                    'description' => ($pname !== '' ? $pname : 'Methyl bromide fumigation (' . $t['rof_type'] . ')') . ' - container ' . ($r['container_no'] ?: 'n/a') . ' - ' . ($r['result'] === 'pass' ? 'passed' : 'treated'),
                    'qty' => '1.00', 'unit_price' => self::money($p), 'tax_amount' => self::money($lt), 'amount' => self::money($p + $lt)];
            }
        }
        if (!$lines) { return; }
        try {
            $db->insert('ap_invoices', ['id' => $id, 'request_id' => $requestId, 'invoice_no' => self::nextNumber(), 'status' => 'draft',
                'invoice_date' => $fiji->format('Y-m-d'), 'due_date' => $fiji->modify('+30 days')->format('Y-m-d'),
                'customer_name' => $req['customer_name'], 'customer_email' => strtolower((string)$req['customer_email']), 'customer_tin' => $req['customer_tin'],
                'customer_phone' => $req['customer_phone'], 'customer_address' => $req['customer_address'], 'tax_rate' => $rate === '' ? '0' : $rate,
                'subtotal' => self::money($sub), 'tax_amount' => self::money($tax), 'discount' => '0.00', 'total' => self::money($sub + $tax),
                'notes' => 'Fumigation request ' . $req['reference'], 'created_at' => $now, 'updated_at' => $now]);
        } catch (Throwable $e) {
            return;   // another process raised it a moment ago
        }
        foreach ($lines as $l) { $db->insert('ap_invoice_lines', $l); }
        ApAudit::request('invoice.drafted', $requestId, ['invoice_id' => $id]);
        self::autoPost($id);
        self::autoEmail($id, 'generated');
    }

    /**
     * Invoice a finished spraying / misting / fogging job: one draft line, price from the ERPX product of that service (erpx.product.<service>)
     * times the quantity (area or visits). Same draft, review, post and email path as a fumigation invoice. Returns the invoice id.
     */
    public static function raiseForJob(string $requestId): ?string
    {
        $db = ApDb::get();
        if ($db->fetchOne('SELECT id FROM ap_invoices WHERE request_id = ?', [$requestId])) { return null; }
        $req = $db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$requestId]);
        $job = $db->fetchOne('SELECT * FROM ap_jobs WHERE request_id = ?', [$requestId]);
        if (!$req || !$job) { return null; }
        $rate = (string)ApSettings::get('erpx.tax_rate', '0');
        $fiji = self::now()->setTimezone(new DateTimeZone('Pacific/Fiji'));
        $now = self::now()->format('Y-m-d H:i:s');
        $svc = (string)$job['service'];
        $where = ucfirst($svc) . ' - ' . trim((string)$req['site_address']);
        $pests = $job['target_pests'] ? ' - ' . $job['target_pests'] : '';
        $fmt = static fn (float $q): string => rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
        // One line per size when a treatment has both 20ft and 40ft containers; otherwise one line.
        if ($job['unit'] === 'mixed') {
            $plan = [];
            foreach (['20ft' => (int)$job['qty_20ft'], '40ft' => (int)$job['qty_40ft']] as $size => $n) { if ($n > 0) { $plan[] = [$size, (float)$n, $size . ' container(s)']; } }
        } else {
            $plan = [[in_array($job['unit'], ['20ft', '40ft'], true) ? (string)$job['unit'] : '', (float)$job['qty'], ['m2' => 'm²', '20ft' => '20ft container(s)', '40ft' => '40ft container(s)'][$job['unit']] ?? 'visit(s)']];
        }
        $lines = []; $netAll = 0; $taxAll = 0;
        foreach ($plan as [$size, $qty, $unit]) {
            $code = trim((string)ApSettings::get('erpx.product.' . $svc . ($size !== '' ? '_' . $size : ''), ''));
            $prodRow = self::productFor($code);
            $price = $prodRow['cents'];
            $label = $prodRow['name'] !== '' ? $prodRow['name'] : ucfirst($svc);
            $where = $label . ' - ' . trim((string)$req['site_address']);
            $net = (int)round($price * $qty); $tax = self::taxCents($net, $rate);
            $netAll += $net; $taxAll += $tax;
            $lines[] = ['item' => $prodRow['name'], 'desc' => $where . ' - ' . $fmt($qty) . ' ' . $unit . $pests, 'qty' => $qty, 'price' => $price, 'net' => $net, 'tax' => $tax];
        }
        $id = ApId::uuid();
        try {
            $db->insert('ap_invoices', ['id' => $id, 'request_id' => $requestId, 'invoice_no' => self::nextNumber(), 'status' => 'draft',
                'invoice_date' => $fiji->format('Y-m-d'), 'due_date' => $fiji->modify('+30 days')->format('Y-m-d'),
                'customer_name' => $req['customer_name'], 'customer_email' => strtolower((string)$req['customer_email']), 'customer_tin' => $req['customer_tin'],
                'customer_phone' => $req['customer_phone'], 'customer_address' => $req['customer_address'], 'tax_rate' => $rate === '' ? '0' : $rate,
                'subtotal' => self::money($netAll), 'tax_amount' => self::money($taxAll), 'discount' => '0.00', 'total' => self::money($netAll + $taxAll),
                'notes' => ucfirst($svc) . ' job ' . $job['job_no'], 'created_at' => $now, 'updated_at' => $now]);
        } catch (Throwable $e) {
            return null;
        }
        foreach ($lines as $i => $l) {
            $db->insert('ap_invoice_lines', ['id' => ApId::uuid(), 'invoice_id' => $id, 'sort_no' => $i + 1, 'item_name' => $l['item'] !== '' ? mb_substr($l['item'], 0, 200) : null, 'description' => mb_substr($l['desc'], 0, 255), 'qty' => number_format($l['qty'], 2, '.', ''),
                'unit_price' => self::money($l['price']), 'tax_amount' => self::money($l['tax']), 'amount' => self::money($l['net'] + $l['tax'])]);
        }
        ApAudit::request('invoice.drafted', $requestId, ['invoice_id' => $id]);
        self::autoPost($id);
        self::autoEmail($id, 'generated');
        return $id;
    }

    /**
     * Only the 'auto' way sends a new invoice on its own (posted to ERPX, no check). In erpx_draft and reviewed a person looks the invoice over first:
     * it waits here as a draft, the technician or finance corrects it and presses Approve (which sends it to ERPX as a draft). Only when a person would also
     * be allowed to: every line priced, customer identifiable. Otherwise the draft waits with the reason. ERPX being down is fine: the invoice
     * is queued and the worker finishes it.
     */
    private static function autoPost(string $invoiceId): void
    {
        if (self::mode() !== 'auto') { return; }
        try {
            self::verify($invoiceId, 'system');
            self::post($invoiceId, 'system');
        } catch (InvalidArgumentException $e) {
            // not ready (no price, or the customer cannot be told apart in ERPX): stays a draft for finance, with the reason shown on it
            ApDb::get()->update('ap_invoices', ['last_error' => substr($e->getMessage(), 0, 500)], "id = ? AND status = 'draft'", [$invoiceId]);
        } catch (Throwable $e) {
            error_log('[allpest auto-post] ' . $e->getMessage());
        }
    }

    /**
     * Setting invoice.auto_email: off ('0'), 'posted' ('1') = when it posts to ERPX, or 'generated' = as soon as the invoice is made
     * (and, if it was not sendable then, when it posts). Once per invoice; a failed email never undoes anything.
     * @param string $moment 'generated' or 'posted': the event that just happened
     */
    private static function autoEmail(string $invoiceId, string $moment): void
    {
        if (self::mode() === 'erpx_draft') { return; }   // finance emails it from ERPX
        $mode = (string)ApSettings::get('invoice.auto_email', '0');
        $wanted = $mode === 'generated' || ($moment === 'posted' && in_array($mode, ['1', 'posted'], true));
        $inv = ApDb::get()->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$wanted || !$inv || !empty($inv['sent_at'])) { return; }
        try {
            self::sendToCustomer($invoiceId, 'system');
        } catch (Throwable $e) {
            // An unpriced invoice or a missing email is simply not sendable yet; it is retried when it posts.
            ApAudit::request('invoice.email_failed', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'reason' => substr($e->getMessage(), 0, 200)]);
        }
    }

    private static function load(string $id, array $allowed, string $what): array
    {
        $inv = ApDb::get()->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$id]);
        if (!$inv) { throw new InvalidArgumentException('Unknown invoice.'); }
        if (!in_array($inv['status'], $allowed, true)) { throw new InvalidArgumentException("An invoice that is {$inv['status']} cannot be $what."); }
        return $inv;
    }

    /** Recompute line amounts and invoice totals from unit prices, quantity, tax rate and discount. */
    private static function recalc(string $invoiceId): void
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT tax_rate, discount FROM ap_invoices WHERE id = ?', [$invoiceId]);
        $rate = self::dec($inv['tax_rate']);
        $sub = 0; $tax = 0;
        foreach ($db->fetchAll('SELECT id, qty, unit_price FROM ap_invoice_lines WHERE invoice_id = ?', [$invoiceId]) as $l) {
            $net = (int)round((float)$l['qty'] * self::toCents(self::dec($l['unit_price'])));
            $lt = self::taxCents($net, $rate);
            $sub += $net; $tax += $lt;
            $db->update('ap_invoice_lines', ['tax_amount' => self::money($lt), 'amount' => self::money($net + $lt)], 'id = ?', [$l['id']]);
        }
        $disc = self::toCents(self::dec($inv['discount']));
        $db->update('ap_invoices', ['subtotal' => self::money($sub), 'tax_amount' => self::money($tax), 'total' => self::money($sub + $tax - $disc), 'updated_at' => self::now()->format('Y-m-d H:i:s')], 'id = ?', [$invoiceId]);
    }

    /** Finance edits a draft. $in: discount, notes, due_date, lines[] of {id, description?, qty?, unit_price?}. */
    public static function update(string $invoiceId, array $in): void
    {
        $db = ApDb::get();
        self::load($invoiceId, ['draft'], 'edited');
        $set = [];
        if (isset($in['notes'])) { $set['notes'] = (string)$in['notes']; }
        if (!empty($in['due_date'])) { $set['due_date'] = (string)$in['due_date']; }
        if (isset($in['customer_name'])) {
            $n = mb_substr(trim((string)$in['customer_name']), 0, 190);
            if ($n === '') { throw new InvalidArgumentException('The customer name cannot be empty.'); }
            $set['customer_name'] = $n;
        }
        if (isset($in['customer_email'])) {
            $e = strtolower(trim((string)$in['customer_email']));
            if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('That email address is not valid.'); }
            $set['customer_email'] = $e;
        }
        if (!empty($in['erpx_party_id'])) {
            // Picked from the saved ERPX customer list: bill exactly that ERPX customer and take their details.
            $pid = (int)$in['erpx_party_id'];
            $hit = $db->fetchOne('SELECT * FROM ap_erpx_parties WHERE conn_key = ? AND erpx_id = ?', [ApErpxCatalog::connKey(), $pid]);
            if (!$hit) { throw new InvalidArgumentException('That customer is not in the ERPX customer list. Sync from ERPX first.'); }
            $set['customer_name'] = (string)$hit['name'];
            $set['customer_email'] = strtolower((string)($hit['email'] ?? ''));
            $set['customer_tin'] = (string)($hit['tin'] ?? '');
            $set['customer_phone'] = (string)($hit['phone'] ?? '');
            $set['customer_address'] = (string)($hit['address'] ?? '');
            $inv = $db->fetchOne('SELECT request_id FROM ap_invoices WHERE id = ?', [$invoiceId]);
            $db->update('ap_requests', ['erpx_party_id' => $pid], 'id = ?', [$inv['request_id']]);
        }
        if (isset($in['customer_tin'])) { $set['customer_tin'] = mb_substr(trim((string)$in['customer_tin']), 0, 50); }
        if (isset($in['discount'])) {
            $d = self::toCents((string)$in['discount']);
            if ($d < 0) { throw new InvalidArgumentException('Discount cannot be negative.'); }
            $set['discount'] = self::money($d);
        }
        if ($set) { $db->update('ap_invoices', $set, 'id = ?', [$invoiceId]); }
        foreach ((array)($in['lines'] ?? []) as $l) {
            $line = $db->fetchOne('SELECT id FROM ap_invoice_lines WHERE id = ? AND invoice_id = ?', [(string)($l['id'] ?? ''), $invoiceId]);
            if (!$line) { throw new InvalidArgumentException('Unknown invoice line.'); }
            $c = [];
            if (isset($l['description'])) { $c['description'] = mb_substr(trim((string)$l['description']), 0, 255); }
            if (isset($l['qty'])) { $q = (float)$l['qty']; if ($q <= 0) { throw new InvalidArgumentException('Quantity must be greater than 0.'); } $c['qty'] = number_format($q, 2, '.', ''); }
            if (isset($l['unit_price'])) { $u = self::toCents((string)$l['unit_price']); if ($u < 0) { throw new InvalidArgumentException('Price cannot be negative.'); } $c['unit_price'] = self::money($u); }
            if ($c) { $db->update('ap_invoice_lines', $c, 'id = ?', [$line['id']]); }
        }
        self::recalc($invoiceId);
    }

    /**
     * The one button on a draft: save the edits, check the invoice (customer identifiable, every line priced) and post it to ERPX.
     * Stops at the first problem with a message; the edits are kept and the invoice stays a draft. An invoice already verified is just posted.
     */
    public static function approve(string $invoiceId, array $in, string $userId): void
    {
        $inv = ApDb::get()->fetchOne('SELECT status FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$inv) { throw new InvalidArgumentException('Unknown invoice.'); }
        if ($inv['status'] === 'draft') {
            self::update($invoiceId, $in);
            self::verify($invoiceId, $userId);
        }
        self::post($invoiceId, $userId);
    }

    /**
     * What a person should do with this invoice next, in plain words (the invoice screen shows it as the single highlighted step).
     * @param array<string,mixed> $inv an ap_invoices row
     * @return array{key:string,step:int,title:string,text:string}
     */
    public static function nextStep(array $inv): array
    {
        $status = (string)($inv['status'] ?? 'draft');
        $sent = !empty($inv['sent_at']);
        if ($status === 'draft') { return ['key' => 'check', 'step' => 1, 'title' => 'Check the invoice', 'text' => 'Look over who is billed and the charges. Change anything that is wrong, then approve it. Approving sends it to ERPX' . (self::mode() === 'erpx_draft' ? ' as a draft for finance.' : '.')]; }
        if ($status === 'verified') { return ['key' => 'post', 'step' => 2, 'title' => 'Send it to ERPX', 'text' => 'The invoice is checked. Post it to ERPX so it appears in the accounts.']; }
        if (in_array($status, ['posting', 'sending'], true)) {
            if (!empty($inv['last_error'])) { return ['key' => 'fix', 'step' => 2, 'title' => 'ERPX did not accept it yet', 'text' => 'It is tried again automatically. If the message below does not clear, fix what it names (usually the customer) and try again.']; }
            return ['key' => 'wait', 'step' => 2, 'title' => 'Sending to ERPX', 'text' => 'This takes a moment. Nothing more to do; it retries by itself if ERPX is busy.'];
        }
        if ($status === 'in_erpx') { return ['key' => 'erpx', 'step' => 2, 'title' => 'With finance in ERPX', 'text' => 'It is in ERPX as a draft. Finance checks it there, posts it and emails the customer. If they change the charges, the amounts here follow. Nothing more to do here.']; }
        if ($status === 'posted' && !$sent && self::mode() === 'erpx_draft') { return ['key' => 'done', 'step' => 4, 'title' => 'Posted in ERPX', 'text' => 'Finance posted it in ERPX and sends it to the customer from there.']; }
        if ($status === 'posted' && !$sent) { return ['key' => 'email', 'step' => 3, 'title' => 'Email it to the customer', 'text' => 'It is in ERPX. Send the customer their invoice by email.']; }
        return ['key' => 'done', 'step' => 4, 'title' => 'All done', 'text' => 'Posted to ERPX and emailed to the customer.'];
    }

    /** Admins see every invoice; a technician only those of requests they have a treatment on. */
    public static function visibleTo(string $userId, string $requestId): bool
    {
        if (ApAccess::can($userId, 'admin.invoices')) { return true; }
        if (!ApAccess::can($userId, 'invoice.view')) { return false; }
        $db = ApDb::get();
        $tech = $db->fetchOne("SELECT id FROM ap_technicians WHERE user_id = ? AND status = 'active'", [$userId]);
        return $tech && ($db->fetchOne('SELECT id FROM ap_treatments WHERE request_id = ? AND technician_id = ?', [$requestId, $tech['id']])
            || $db->fetchOne('SELECT id FROM ap_jobs WHERE request_id = ? AND technician_id = ?', [$requestId, $tech['id']]));
    }

    /** The invoice as a PDF in the ERPX layout, built in memory (never stored). @return array{name:string,data:string} */
    public static function pdf(string $invoiceId): array
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$inv) { throw new InvalidArgumentException('Unknown invoice.'); }
        $rate = (float)$inv['tax_rate'];
        $items = [];
        foreach ($db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$invoiceId]) as $l) {
            $items[] = ['item_name' => $l['description'], 'description' => '', 'qty' => $l['qty'], 'unit_price' => $l['unit_price'],
                'tax_rate' => (float)$l['tax_amount'] > 0 ? $rate : 0, 'amount' => round((float)$l['amount'] - (float)$l['tax_amount'], 2)];
        }
        $b = ApBranding::load();
        $brand = ['name' => $b['name'], 'address' => $b['address'], 'email' => $b['email'], 'phone' => $b['phone'], 'website' => $b['website'], 'logo_path' => $b['logo_path'],
            'tin' => (string)ApSettings::get('invoice.company_tin', ''), 'vat_no' => (string)ApSettings::get('invoice.vat_no', ''), 'bank_details' => (string)ApSettings::get('invoice.bank_details', '')];
        $invoice = ['invoice_no' => $inv['invoice_no'], 'invoice_date' => $inv['invoice_date'], 'due_date' => $inv['due_date'], 'subtotal' => $inv['subtotal'], 'discount' => $inv['discount'],
            'tax_amount' => $inv['tax_amount'], 'total' => $inv['total'], 'paid_amount' => 0, 'balance' => $inv['total'], 'status' => 'unpaid', 'notes' => $inv['notes']];
        $customer = ['name' => $inv['customer_name'], 'address' => $inv['customer_address'], 'tin' => $inv['customer_tin']];
        $tmpl = ['label_color' => (string)ApSettings::get('invoice.label_color', ''), 'footer_notes' => (string)ApSettings::get('invoice.footer_notes', '')];
        return ['name' => ApInvoicePdf::filename((string)$inv['invoice_no']), 'data' => ApInvoicePdf::render($invoice, $items, $customer, $brand, $tmpl, (string)ApSettings::get('invoice.currency', 'FJD'))];
    }

    /**
     * Email the invoice PDF to the customer straight from this portal. Does not verify or post anything. The PDF is generated for the
     * email and not kept. A failed send throws and is not recorded; a successful one is (sent_at, sent_to, sent_by) and audited.
     */
    public static function sendToCustomer(string $invoiceId, string $userId, ?string $to = null): void
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$inv) { throw new InvalidArgumentException('Unknown invoice.'); }
        $to = strtolower(trim((string)($to !== null && trim($to) !== '' ? $to : $inv['customer_email'])));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || str_ends_with($to, '@invalid.example')) {
            throw new InvalidArgumentException('Enter the customer\'s email address first.');
        }
        $unpriced = $db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoice_lines WHERE invoice_id = ? AND unit_price <= 0', [$invoiceId]);
        if ((int)$unpriced['n'] > 0 || self::toCents(self::dec($inv['total'])) <= 0) { throw new InvalidArgumentException('Every line needs a price above 0 before the invoice can be sent.'); }

        $pdf = self::pdf($invoiceId);
        $e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $company = (string)ApSettings::get('company_name', 'All Pest Hygiene Solutions');
        $cur = (string)ApSettings::get('invoice.currency', 'FJD');
        $subject = 'Invoice ' . $inv['invoice_no'] . ' from ' . $company;
        $body = '<p>Dear ' . $e((string)$inv['customer_name']) . ',</p><p>Please find attached invoice <b>' . $e((string)$inv['invoice_no']) . '</b> for ' . $e((string)$inv['notes'])
            . '. Total ' . $e($cur) . ' ' . number_format((float)$inv['total'], 2) . ($inv['due_date'] ? ', due ' . $e(date('d M Y', strtotime((string)$inv['due_date']))) : '') . '.</p><p>Thank you,<br>' . $e($company) . '</p>';
        $attachments = [['filename' => $pdf['name'], 'mimetype' => 'application/pdf', 'data' => $pdf['data']]];
        try {   // a fogging job's signed certificate of treatment travels with the invoice
            require_once __DIR__ . '/ApJobCert.php';
            $cert = ApJobCert::issuedPdfForRequest((string)$inv['request_id']);
            if ($cert !== null) { $attachments[] = ['filename' => $cert['name'], 'mimetype' => 'application/pdf', 'data' => $cert['data']]; $body .= '<p>The signed certificate of treatment is attached.</p>'; }
        } catch (Throwable $e) { error_log('[allpest jobcert mail] ' . $e->getMessage()); }
        if (self::$mailer !== null) {
            (self::$mailer)($to, $subject, $body, $attachments);
        } else {
            if (!class_exists('EmailService') && is_file(dirname(__DIR__) . '/EmailService.php')) { require_once dirname(__DIR__) . '/EmailService.php'; }
            if (!class_exists('EmailService')) { throw new RuntimeException('Email is not available.'); }
            $r = (new EmailService())->send($to, $subject, $body, ['attachments' => $attachments, 'source' => 'allpest']);
            if (empty($r['success'])) { throw new RuntimeException((string)($r['message'] ?? 'send failed')); }
        }
        $now = self::now()->format('Y-m-d H:i:s');
        $db->update('ap_invoices', ['sent_at' => $now, 'sent_to' => $to, 'sent_by' => $userId, 'updated_at' => $now], 'id = ?', [$invoiceId]);
        ApAudit::request('invoice.sent', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'to' => $to, 'by' => $userId]);
    }

    /** Finance drops a charge that should not be billed (draft only). The last remaining line stays: cancel the invoice instead. */
    public static function removeLine(string $invoiceId, string $lineId, string $userId): void
    {
        $db = ApDb::get();
        $inv = self::load($invoiceId, ['draft'], 'edited');
        $line = $db->fetchOne('SELECT id, description FROM ap_invoice_lines WHERE id = ? AND invoice_id = ?', [$lineId, $invoiceId]);
        if (!$line) { throw new InvalidArgumentException('Unknown invoice line.'); }
        $n = $db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoice_lines WHERE invoice_id = ?', [$invoiceId]);
        if ((int)$n['n'] <= 1) { throw new InvalidArgumentException('The last line cannot be removed.'); }
        $db->delete('ap_invoice_lines', 'id = ?', [$lineId]);
        self::recalc($invoiceId);
        ApAudit::request('invoice.line_removed', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'line' => $line['description'], 'by' => $userId]);
    }

    /** Finance confirms the charges. Locks the invoice for editing; it can be reopened until it is posted. */
    public static function verify(string $invoiceId, string $userId): void
    {
        $db = ApDb::get();
        $inv = self::load($invoiceId, ['draft'], 'verified');
        // ERPX tells customers apart by email, then TIN. A placeholder or missing email with no TIN would merge this customer into someone else's account.
        $hasPortalId = (bool)$db->fetchOne('SELECT id FROM ap_requests WHERE id = ? AND erpx_party_id IS NOT NULL', [(string)$inv['request_id']]);
        $email = strtolower(trim((string)$inv['customer_email']));
        $realEmail = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !str_ends_with($email, '@invalid.example');
        if (!$hasPortalId && !$realEmail && trim((string)$inv['customer_tin']) === '') {
            throw new InvalidArgumentException("Enter the customer's real email address or TIN before this invoice can be verified. ERPX uses it to tell customers apart.");
        }
        $unpriced = $db->fetchOne('SELECT COUNT(*) AS n FROM ap_invoice_lines WHERE invoice_id = ? AND unit_price <= 0', [$invoiceId]);
        if ((int)$unpriced['n'] > 0) { throw new InvalidArgumentException('Every line needs a price above 0 before the invoice can be verified.'); }
        if (self::toCents(self::dec($inv['total'])) <= 0) { throw new InvalidArgumentException('The invoice total must be above 0.'); }
        $now = self::now()->format('Y-m-d H:i:s');
        $db->update('ap_invoices', ['status' => 'verified', 'verified_by' => $userId, 'verified_at' => $now, 'updated_at' => $now], "id = ? AND status = 'draft'", [$invoiceId]);
        ApAudit::request('invoice.verified', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'total' => $inv['total']]);
    }

    public static function reopen(string $invoiceId, string $userId): void
    {
        $inv = self::load($invoiceId, ['verified'], 'reopened');
        ApDb::get()->update('ap_invoices', ['status' => 'draft', 'verified_by' => null, 'verified_at' => null, 'updated_at' => self::now()->format('Y-m-d H:i:s')], "id = ? AND status = 'verified'", [$invoiceId]);
        ApAudit::request('invoice.reopened', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'by' => $userId]);
    }

    /** Finance clicks Post: queue the verified invoice for ERPX and try now. A repeated click does nothing. */
    public static function post(string $invoiceId, string $userId): void
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$inv) { throw new InvalidArgumentException('Unknown invoice.'); }
        if (in_array($inv['status'], ['posting', 'sending', 'posted', 'in_erpx'], true)) { return; }
        if ($inv['status'] !== 'verified') { throw new InvalidArgumentException('Only a verified invoice can be posted to ERPX.'); }
        $now = self::now()->format('Y-m-d H:i:s');
        if ($db->update('ap_invoices', ['status' => 'posting', 'posted_by' => $userId, 'next_attempt_at' => null, 'updated_at' => $now], "id = ? AND status = 'verified'", [$invoiceId]) !== 1) { return; }
        ApAudit::request('invoice.post_requested', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'by' => $userId]);
        self::attempt($invoiceId);
    }

    /** One send to ERPX. Claims the invoice so two callers never send at once; failures are stored with a backoff, never thrown. */
    private static function attempt(string $invoiceId): void
    {
        $db = ApDb::get();
        $now = self::now()->format('Y-m-d H:i:s');
        $stale = self::now()->modify('-10 minutes')->format('Y-m-d H:i:s');
        if ($db->update('ap_invoices', ['status' => 'sending', 'updated_at' => $now], "id = ? AND (status = 'posting' OR (status = 'sending' AND updated_at <= ?))", [$invoiceId, $stale]) !== 1) { return; }
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        try {
            $erpx = self::send($inv);
            if (self::mode() === 'erpx_draft') {
                // In ERPX as a draft. Finance verifies, posts and emails it there.
                $db->update('ap_invoices', ['status' => 'in_erpx', 'erpx_invoice_id' => $erpx['id'], 'erpx_invoice_no' => $erpx['invoice_no'], 'last_error' => null, 'next_attempt_at' => null, 'updated_at' => $now], 'id = ?', [$invoiceId]);
                ApAudit::request('invoice.sent_as_erpx_draft', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'erpx_invoice_no' => $erpx['invoice_no']]);
            } else {
                $db->update('ap_invoices', ['status' => 'posted', 'erpx_invoice_id' => $erpx['id'], 'erpx_invoice_no' => $erpx['invoice_no'], 'posted_at' => $now, 'last_error' => null, 'next_attempt_at' => null, 'updated_at' => $now], 'id = ?', [$invoiceId]);
                ApAudit::request('invoice.posted', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'erpx_invoice_no' => $erpx['invoice_no']]);
                self::autoEmail($invoiceId, 'posted');
            }
        } catch (Throwable $e) {
            $attempts = (int)$inv['attempts'] + 1;
            $delay = min(21600, 60 * (2 ** ($attempts - 1)));
            $db->update('ap_invoices', ['status' => 'posting', 'attempts' => $attempts, 'last_error' => substr($e->getMessage(), 0, 500),
                'next_attempt_at' => self::now()->modify("+{$delay} seconds")->format('Y-m-d H:i:s'), 'updated_at' => $now], 'id = ?', [$invoiceId]);
        }
    }

    /** @return array{id:int,invoice_no:string,duplicate:bool} */
    private static function send(array $inv): array
    {
        $db = ApDb::get();
        $req = $db->fetchOne('SELECT reference, erpx_party_id FROM ap_requests WHERE id = ?', [$inv['request_id']]);
        $client = self::client();
        $rate = (float)$inv['tax_rate'];
        $job = $db->fetchOne('SELECT service FROM ap_jobs WHERE request_id = ?', [$inv['request_id']]);
        $itemName = $job ? ucfirst((string)$job['service']) : 'Methyl bromide fumigation';
        $items = [];
        foreach ($db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$inv['id']]) as $l) {
            $items[] = ['item_name' => ((string)($l['item_name'] ?? '') !== '' ? (string)$l['item_name'] : $itemName), 'description' => $l['description'], 'qty' => (float)$l['qty'], 'unit_price' => self::dec($l['unit_price']),
                'tax_rate' => $rate, 'tax_amount' => self::dec($l['tax_amount']), 'amount' => self::dec($l['amount'])];
        }
        // A customer who came from the ERPX portal already has their ERPX id; otherwise find or create them by email / TIN.
        $partyId = !empty($req['erpx_party_id']) ? (int)$req['erpx_party_id'] : $client->findOrCreateParty(['name' => $inv['customer_name'], 'email' => $inv['customer_email'], 'tin' => $inv['customer_tin'], 'phone' => $inv['customer_phone'], 'address' => $inv['customer_address']]);
        return $client->createInvoice([
            'party_id' => $partyId, 'invoice_date' => $inv['invoice_date'], 'due_date' => $inv['due_date'],
            'subtotal' => self::dec($inv['subtotal']), 'tax_amount' => self::dec($inv['tax_amount']), 'discount' => self::dec($inv['discount']), 'total' => self::dec($inv['total']),
            'notes' => trim((string)$inv['notes'] . ' [' . $inv['invoice_no'] . ']'), 'external_ref' => $req['reference'], 'status' => self::mode() === 'erpx_draft' ? 'draft' : 'unpaid', 'items' => $items,
        ]);
    }

    /**
     * One look at the invoice in ERPX. Copies accounts' changes to the amounts and lines here (keeping what was first raised in adjusted_from),
     * and moves in_erpx to posted once ERPX no longer calls it a draft. ERPX being unreachable, or sending no amounts, changes nothing.
     * @return bool true when anything here changed
     */
    public static function refreshFromErpx(string $invoiceId): bool
    {
        $db = ApDb::get();
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$invoiceId]);
        if (!$inv || $inv['status'] !== 'in_erpx' || empty($inv['erpx_invoice_id'])) { return false; }
        try {
            $e = self::client()->invoice((int)$inv['erpx_invoice_id']);
        } catch (Throwable $ex) {
            return false;
        }
        $st = strtolower((string)($e['status'] ?? ''));
        if ($st === 'cancelled') { return false; }
        $changed = self::mirrorAmounts($inv, $e);
        if ($st === '' || $st === 'draft') { return $changed; }
        $now = self::now()->format('Y-m-d H:i:s');
        if ($db->update('ap_invoices', ['status' => 'posted', 'posted_at' => $now, 'updated_at' => $now], "id = ? AND status = 'in_erpx'", [$invoiceId]) !== 1) { return $changed; }
        ApAudit::request('invoice.posted', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'erpx_invoice_no' => $inv['erpx_invoice_no'], 'by' => 'ERPX']);
        return true;
    }

    /** Take ERPX's totals and lines when accounts changed them. @param array<string,mixed> $inv @param array<string,mixed> $e @return bool */
    private static function mirrorAmounts(array $inv, array $e): bool
    {
        $items = $e['items'] ?? null;
        if (!isset($e['total']) || !is_array($items) || $items === []) { return false; }
        $db = ApDb::get();
        $total = self::dec($e['total']);
        $lines = $db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$inv['id']]);
        $same = self::toCents(self::dec($inv['total'])) === self::toCents(self::dec($total)) && count($lines) === count($items);
        foreach ($lines as $i => $l) {
            if (!$same) { break; }
            $it = $items[$i];
            $same = self::toCents(self::dec($l['amount'])) === self::toCents(self::dec(self::dec(($it['amount'] ?? 0))))
                && self::toCents(self::dec($l['unit_price'])) === self::toCents(self::dec(self::dec(($it['unit_price'] ?? 0))));
        }
        if ($same) { return false; }
        $now = self::now()->format('Y-m-d H:i:s');
        $upd = ['subtotal' => self::dec(($e['subtotal'] ?? 0)), 'tax_amount' => self::dec(($e['tax_amount'] ?? 0)), 'discount' => self::dec(($e['discount'] ?? 0)), 'total' => $total, 'updated_at' => $now];
        if ($inv['adjusted_from'] === null || $inv['adjusted_from'] === '') { $upd['adjusted_from'] = self::dec($inv['total']); }
        if (count($lines) === count($items)) {
            foreach ($lines as $i => $l) {
                $it = $items[$i];
                $db->update('ap_invoice_lines', ['qty' => self::dec(($it['qty'] ?? 1)), 'unit_price' => self::dec(($it['unit_price'] ?? 0)), 'tax_amount' => self::dec(($it['tax_amount'] ?? 0)), 'amount' => self::dec(($it['amount'] ?? 0))], 'id = ?', [$l['id']]);
            }
        } else {
            $db->delete('ap_invoice_lines', 'invoice_id = ?', [$inv['id']]);
            foreach (array_values($items) as $i => $it) {
                $db->insert('ap_invoice_lines', ['id' => ApId::uuid(), 'invoice_id' => $inv['id'], 'sort_no' => $i + 1, 'item_name' => (string)($it['item_name'] ?? '') !== '' ? mb_substr((string)$it['item_name'], 0, 200) : null, 'description' => mb_substr((string)($it['description'] ?? '') !== '' ? (string)$it['description'] : (string)($it['item_name'] ?? 'Charge'), 0, 255),
                    'qty' => self::dec(($it['qty'] ?? 1)), 'unit_price' => self::dec(($it['unit_price'] ?? 0)), 'tax_amount' => self::dec(($it['tax_amount'] ?? 0)), 'amount' => self::dec(($it['amount'] ?? 0))]);
            }
        }
        $db->update('ap_invoices', $upd, 'id = ?', [$inv['id']]);
        ApAudit::request('invoice.adjusted_in_erpx', (string)$inv['request_id'], ['invoice_no' => $inv['invoice_no'], 'was' => $inv['total'], 'now' => $total]);
        return true;
    }

    /** The worker's check of every invoice waiting in ERPX as a draft. @return int invoices that changed here (posted, or amounts adjusted) */
    public static function syncFromErpx(): int
    {
        $n = 0;
        foreach (ApDb::get()->fetchAll("SELECT id FROM ap_invoices WHERE status = 'in_erpx' ORDER BY created_at") as $r) {
            if (self::refreshFromErpx((string)$r['id'])) { $n++; }
        }
        return $n;
    }

    /** Retry postings whose backoff has elapsed (and any send abandoned by a crashed process). @return int invoices now posted */
    public static function retryPending(): int
    {
        $db = ApDb::get();
        $due = $db->fetchAll("SELECT id FROM ap_invoices WHERE (status = 'posting' AND (next_attempt_at IS NULL OR next_attempt_at <= ?)) OR (status = 'sending' AND updated_at <= ?) ORDER BY created_at", [self::now()->format('Y-m-d H:i:s'), self::now()->modify('-10 minutes')->format('Y-m-d H:i:s')]);
        $ok = 0;
        foreach ($due as $d) {
            self::attempt((string)$d['id']);
            $r = $db->fetchOne('SELECT status FROM ap_invoices WHERE id = ?', [$d['id']]);
            if ($r && $r['status'] === 'posted') { $ok++; }
        }
        return $ok;
    }
}
