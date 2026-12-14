<?php
declare(strict_types=1);
/**
 * Spraying / misting / fogging jobs. A technician sees and works their own jobs; an administrator sees all.
 * GET [?status=requested|open|completed|cancelled]   -> {data: jobs}      GET ?options=1 -> {technicians, is_admin} for the add/edit form
 * POST action = create | update (id; a completed job can still have its details corrected, not its service, site or quantity) | complete (id: finishes the job and raises the invoice at once) | raise_invoice (id: a completed job whose invoice was not made) | accept (id + job fields + technician_id: an administrator turns a customer's request into an open job) | decline (id) | remove_photos (id: delete the photos so a new set can be uploaded) | photos (id, file_ids[]: site photos from upload.php, kept as one compressed PDF)
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog', 'ApAudit', 'ApRequests', 'ApInvoices', 'ApUploads', 'ApJobs'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApUploads::configure($db, null);
$user = (string)($_SESSION['nu_user_id'] ?? '');
$isAdmin = ApAccess::can($user, 'admin.jobs');
if (!$isAdmin) { ApAccess::guard('job.manage'); }
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['options'])) {
        echo json_encode(['technicians' => ApJobs::technicians($user), 'is_admin' => $isAdmin, 'chemical_lots' => ApJobs::chemicalLots()]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['data' => ApJobs::list($user, $isAdmin, (string)($_GET['status'] ?? ''))]);
        exit;
    }
    $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
    $action = (string)($in['action'] ?? '');
    $id = (string)($in['id'] ?? '');
    switch ($action) {
        case 'create': $r = ApJobs::create($in, $user); break;
        case 'update': ApJobs::update($id, $in, $user); $r = ['ok' => true]; break;
        case 'accept': ApJobs::accept($id, $in, $user); $r = ['ok' => true]; break;
        case 'decline': ApJobs::decline($id, $user); $r = ['ok' => true]; break;
        case 'complete': $r = ApJobs::complete($id, $user, (array)($in['chemicals'] ?? [])); break;
        case 'chemicals': $r = ApJobs::recordChemicals($id, (array)($in['chemicals'] ?? []), $user); break;
        case 'raise_invoice': $r = ApJobs::raiseInvoice($id, $user); break;
        case 'remove_photos': ApJobs::removePhotos($id, $user); $r = ['ok' => true]; break;
        case 'photos': $r = ApJobs::addPhotos($id, (array)($in['file_ids'] ?? []), $user, ApPhotoPdf::choose($in['per_page'] ?? '')); break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']); exit;
    }
    echo json_encode($r);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[allpest jobs] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not save the job.']);
}
