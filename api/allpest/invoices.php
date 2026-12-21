<?php
declare(strict_types=1);
/**
 * Admin / finance API: local invoices. GET (no args) = list | ?id= | ?request_id= (invoice with its lines).
 * GET ?pdf=<id>[&download=1] streams the invoice PDF (built in memory, never stored). POST action = send (id, to?: emails the PDF to the customer; technicians too) | update (id, discount?, notes?, due_date?, lines[]) | verify | reopen | post (id) | raise (request_id).
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApInvoices'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$user = (string)($_SESSION['nu_user_id'] ?? '');
// Finance (admin.invoices) edits, verifies and posts. A technician (invoice.view / invoice.send) sees and emails the invoices of their own jobs.
$isAdmin = ApAccess::can($user, 'admin.invoices');
ApAccess::guard('invoice.view');
function ap_deny(): void { http_response_code(404); echo json_encode(['error' => 'No such invoice.']); exit; }

function ap_invoice_full($db, array $inv): array
{
    $inv['lines'] = $db->fetchAll('SELECT * FROM ap_invoice_lines WHERE invoice_id = ? ORDER BY sort_no', [$inv['id']]);
    $r = $db->fetchOne('SELECT reference FROM ap_requests WHERE id = ?', [$inv['request_id']]);
    $inv['reference'] = $r['reference'] ?? '';
    $inv['next'] = ApInvoices::nextStep($inv);
    $pid = $db->fetchOne('SELECT erpx_party_id FROM ap_requests WHERE id = ?', [$inv['request_id']]);
    $inv['erpx_party_id'] = $pid && $pid['erpx_party_id'] !== null ? (int)$pid['erpx_party_id'] : null;
    return $inv;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['readiness'])) {
            $rid = (string)$_GET['readiness'];
            if (!ApInvoices::visibleTo($user, $rid)) { ap_deny(); }
            echo json_encode(ApInvoices::readiness($rid));
            exit;
        }
        $pdfId = (string)($_GET['pdf'] ?? '');
        if ($pdfId !== '') {
            $row = $db->fetchOne('SELECT request_id FROM ap_invoices WHERE id = ?', [$pdfId]);
            if (!$row || !ApInvoices::visibleTo($user, (string)$row['request_id'])) { ap_deny(); }
            $pdf = ApInvoices::pdf($pdfId);   // built in memory and streamed; nothing is saved on the server
            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $pdf['name'] . '"');
            header('Content-Length: ' . strlen($pdf['data']));
            header('Cache-Control: private, no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
            echo $pdf['data'];
            exit;
        }
        $id = (string)($_GET['id'] ?? '');
        $rid = (string)($_GET['request_id'] ?? '');
        if ($id !== '' || $rid !== '') {
            $inv = $id !== '' ? $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$id]) : $db->fetchOne('SELECT * FROM ap_invoices WHERE request_id = ?', [$rid]);
            if (!$inv) { http_response_code(404); echo json_encode(['error' => 'No invoice yet. It is raised when every ROF of the request is closed.']); exit; }
            if (!ApInvoices::visibleTo($user, (string)$inv['request_id'])) { ap_deny(); }
            echo json_encode(ap_invoice_full($db, $inv));
            exit;
        }
        $mine = $isAdmin ? '' : ' WHERE EXISTS (SELECT 1 FROM ap_treatments t JOIN ap_technicians k ON k.id = t.technician_id WHERE t.request_id = i.request_id AND k.user_id = ?)';
        echo json_encode(array_map(static function (array $r): array { $r['next'] = ApInvoices::nextStep($r); return $r; }, $db->fetchAll('SELECT i.id, i.invoice_no, i.status, i.invoice_date, i.customer_name, i.total, i.erpx_invoice_no, i.last_error, i.attempts, i.sent_at, r.reference, r.job_type FROM ap_invoices i JOIN ap_requests r ON r.id = i.request_id' . $mine . ' ORDER BY i.created_at DESC LIMIT 1000', $isAdmin ? [] : [$user])));
        exit;
    }
    $in = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $id = (string)($in['id'] ?? '');
    $action = (string)($in['action'] ?? '');
    if ($action === 'send') {
        ApAccess::guard('invoice.send');
        $row = $db->fetchOne('SELECT request_id FROM ap_invoices WHERE id = ?', [$id]);
        if (!$row || !ApInvoices::visibleTo($user, (string)$row['request_id'])) { ap_deny(); }
        ApInvoices::sendToCustomer($id, $user, isset($in['to']) ? (string)$in['to'] : null);
        echo json_encode(ap_invoice_full($db, $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$id])));
        exit;
    }
    if ($action === 'raise_now') {   // finance, or the technician of the job: raising only makes a draft for finance to check
        $rid = (string)($in['request_id'] ?? '');
        if (!ApInvoices::visibleTo($user, $rid)) { ap_deny(); }
        $iid = ApInvoices::raiseNow($rid);
        echo json_encode(['invoice_id' => $iid] + ApInvoices::readiness($rid));
        exit;
    }
    if (!$isAdmin && in_array($action, ['update', 'remove_line', 'approve'], true) && $id !== '') {
        // The technician of the job checks and corrects the draft before it goes to ERPX. Only a draft, only their own job.
        ApAccess::guard('invoice.edit');
        $row = $db->fetchOne('SELECT request_id, status FROM ap_invoices WHERE id = ?', [$id]);
        if (!$row || !ApInvoices::visibleTo($user, (string)$row['request_id'])) { ap_deny(); }
        if ($row['status'] !== 'draft') { http_response_code(422); echo json_encode(['error' => 'Only a draft can be changed. Finance takes it from here.']); exit; }
    } elseif (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'Access denied']); exit; }
    if ($action === 'raise') {
        ApInvoices::raiseForRequest((string)($in['request_id'] ?? ''));
        $inv = $db->fetchOne('SELECT * FROM ap_invoices WHERE request_id = ?', [(string)($in['request_id'] ?? '')]);
        echo json_encode($inv ? ap_invoice_full($db, $inv) : ['error' => 'Not ready: every ROF of the request must be closed.']);
        exit;
    }
    if ($id === '') { http_response_code(400); echo json_encode(['error' => 'id is required']); exit; }
    switch ($action) {
        case 'update': ApInvoices::update($id, $in); break;
        case 'remove_line': ApInvoices::removeLine($id, (string)($in['line_id'] ?? ''), $user); break;
        case 'verify': ApInvoices::verify($id, $user); break;
        case 'reopen': ApInvoices::reopen($id, $user); break;
        case 'post': ApInvoices::post($id, $user); break;
        case 'approve': ApInvoices::approve($id, $in, $user); break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']); exit;
    }
    echo json_encode(ap_invoice_full($db, $db->fetchOne('SELECT * FROM ap_invoices WHERE id = ?', [$id])));
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => $e->getMessage()]);
}
