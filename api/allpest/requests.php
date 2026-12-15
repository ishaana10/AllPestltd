<?php
declare(strict_types=1);
/** Admin API: request inbox. GET ?id= (one, with consignments and treatments) | ?board=1 (every open request by column, with counts) | ?list=1&status=&q=&page=&per=&from=&to= (one page of requests) ; POST action=confirm|schedule. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTreatments', 'ApRequestList', 'ApErpxClient', 'ApErpxCatalog'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.requests');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!empty($_GET['board'])) {
            echo json_encode(ApRequestList::board());
        } elseif (!empty($_GET['list'])) {
            echo json_encode(ApRequestList::page((string)($_GET['status'] ?? 'all'), (string)($_GET['q'] ?? ''), (int)($_GET['page'] ?? 1), (int)($_GET['per'] ?? 25), (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
        } elseif (!empty($_GET['id'])) {
            $id = (string)$_GET['id'];
            $req = $db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$id]);
            if (!$req) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            $inv = $db->fetchOne('SELECT status FROM ap_invoices WHERE request_id = ?', [$id]);
            $req['invoice_status'] = $inv ? (string)$inv['status'] : null;
            $req['consignments'] = $db->fetchAll('SELECT c.*, tc.treatment_id FROM ap_consignments c LEFT JOIN ap_treatment_containers tc ON tc.consignment_id = c.id WHERE c.request_id = ? ORDER BY c.container_no', [$id]);
            $req['treatments'] = $db->fetchAll('SELECT id, rof_type, status, technician_id, scheduled_start FROM ap_treatments WHERE request_id = ? ORDER BY scheduled_start', [$id]);
            foreach ($req['treatments'] as &$tr) {
                $cn = $db->fetchAll('SELECT c.container_no FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$tr['id']]);
                $tr['containers'] = array_column($cn, 'container_no');
            }
            unset($tr);
            usort($req['treatments'], fn ($a, $b) => strcmp((string)($a['containers'][0] ?? ''), (string)($b['containers'][0] ?? '')));
            echo json_encode($req);
        } else {
            $st = (string)($_GET['status'] ?? '');
            echo json_encode($st !== ''
                ? $db->fetchAll('SELECT id, reference, customer_name, status, requested_date, created_at FROM ap_requests WHERE status = ? ORDER BY created_at DESC LIMIT 200', [$st])
                : $db->fetchAll('SELECT id, reference, customer_name, status, requested_date, created_at FROM ap_requests ORDER BY created_at DESC LIMIT 200'));
        }
        exit;
    }
    $user = (string)($_SESSION['nu_user_id'] ?? '');
    switch ((string)($_POST['action'] ?? '')) {
        case 'confirm':
            ApRequests::confirm((string)($_POST['request_id'] ?? ''), $_POST, $user);
            echo json_encode(['ok' => true]);
            break;
        case 'schedule':
            $tids = ApRequests::createTreatments((string)($_POST['request_id'] ?? ''), (array)($_POST['container_ids'] ?? []), $_POST);
            echo json_encode(['treatment_id' => $tids[0], 'treatment_ids' => $tids]);
            break;
        case 'update_consignment':
            ApRequests::updateConsignment((string)($_POST['consignment_id'] ?? ''), $_POST, $user);
            echo json_encode(['ok' => true]);
            break;
        case 'link_customer':
            ApRequests::linkCustomer((string)($_POST['request_id'] ?? ''), (int)($_POST['erpx_party_id'] ?? 0), $user);
            echo json_encode(['ok' => true]);
            break;
        case 'unlink_customer':
            ApRequests::unlinkCustomer((string)($_POST['request_id'] ?? ''), $user);
            echo json_encode(['ok' => true]);
            break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (ApLockedException $e) {
    http_response_code(409); echo json_encode(['error' => $e->getMessage()]);
} catch (InvalidArgumentException | ApRequestStateError $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
