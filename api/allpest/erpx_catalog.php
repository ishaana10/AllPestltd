<?php
declare(strict_types=1);
/**
 * The saved copy of this ERPX company's customers and products.
 * GET                  -> {customers, products, last_sync, last_error}   (admin.invoices or admin.settings)
 * GET ?all=text        -> up to 500 saved customers (text optional) with the sync status, for the Customers screen
 * GET ?customers=text  -> matching customers, for the customer picker on an invoice
 * GET ?products=text   -> matching products with their saved price
 * POST                 -> refresh from ERPX now (admin.settings). ERPX being down is reported, never an error page; the saved copy stays in use.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApErpxClient', 'ApErpxCatalog'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$user = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($user, 'admin.invoices') && !ApAccess::can($user, 'admin.settings')) { http_response_code(403); echo json_encode(['error' => 'Not allowed.']); exit; }

$status = static fn (): array => [
    'customers' => count(ApErpxCatalog::customers('', 500)), 'products' => count(ApErpxCatalog::products('', 1000)),
    'last_sync' => (string)ApSettings::get('erpx.last_sync', ''), 'last_error' => (string)ApSettings::get('erpx.last_sync_error', ''),
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ApAccess::can($user, 'admin.settings')) { http_response_code(403); echo json_encode(['error' => 'Only an administrator can sync.']); exit; }
    $r = ApErpxCatalog::sync();
    echo json_encode($status() + ['error' => $r['error']]);
    exit;
}
if (isset($_GET['all'])) { echo json_encode(['data' => ApErpxCatalog::customers((string)$_GET['all'], 500)] + $status()); exit; }
if (isset($_GET['customers'])) { echo json_encode(['data' => ApErpxCatalog::customers((string)$_GET['customers'], 20)]); exit; }
if (isset($_GET['products'])) { echo json_encode(['data' => ApErpxCatalog::products((string)$_GET['products'], 50)]); exit; }
echo json_encode($status());
