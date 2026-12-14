<?php
declare(strict_types=1);
/** Admin API: methyl bromide stock. GET ?report=usage&from=&to= | low&threshold= | default lots+balances ; POST action=create_lot|receive|adjust. */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApNum', 'ApSettings', 'ApStock'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.stock');
$utc = new DateTimeZone('UTC');
$user = (string)($_SESSION['nu_user_id'] ?? '');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!empty($_GET['summary'])) {
            $low = (float)ApSettings::get('stock.low_threshold_g', '7000');
            echo json_encode(ApStock::summary($low, null, (string)($_GET['kind'] ?? '')) + ['low_threshold_g' => $low]);
            exit;
        }
        if (!empty($_GET['files'])) {
            echo json_encode(ApStock::files((string)($_GET['lot_id'] ?? '')));
            exit;
        }
        if (!empty($_GET['history'])) {
            echo json_encode(ApStock::history((string)($_GET['lot_id'] ?? ''), (int)($_GET['limit'] ?? 50)));
            exit;
        }
        switch ((string)($_GET['report'] ?? '')) {
            case 'usage':
                echo json_encode(ApStock::usageReport(new DateTimeImmutable((string)($_GET['from'] ?? 'first day of this month 00:00:00'), $utc), new DateTimeImmutable((string)($_GET['to'] ?? 'now'), $utc)));
                break;
            case 'low':
                echo json_encode(ApStock::lowStock((float)($_GET['threshold'] ?? 7000)));
                break;
            default:
                $lots = $db->fetchAll('SELECT * FROM ap_stock_lots ORDER BY lot_ref');
                foreach ($lots as &$l) { $l['balance'] = ApStock::balance((string)$l['id']); }
                echo json_encode($lots);
        }
        exit;
    }
    switch ((string)($_POST['action'] ?? '')) {
        case 'create_lot':
            if ((string)($_POST['kind'] ?? '') === 'chemical') {
                $lvl = trim((string)($_POST['low_level'] ?? ''));
                echo json_encode(['id' => ApStock::createChemicalLot((string)($_POST['lot_ref'] ?? ''), (string)($_POST['product'] ?? ''), (string)($_POST['unit'] ?? ''), $lvl === '' ? null : ApNum::strict($lvl, 'Alert level'), (string)($_POST['description'] ?? ''))]);
            } else {
                echo json_encode(['id' => ApStock::createLot((string)($_POST['lot_ref'] ?? ''), (string)($_POST['description'] ?? ''), ApNum::strict($_POST['mb_fraction'] ?? '1', 'MB fraction'))]);
            }
            break;
        case 'set_level':
            $lvl = trim((string)($_POST['low_level'] ?? ''));
            ApStock::setLowLevel((string)($_POST['lot_id'] ?? ''), $lvl === '' ? null : ApNum::strict($lvl, 'Alert level'));
            echo json_encode(['ok' => true]);
            break;
        case 'receive': ApStock::receive((string)($_POST['lot_id'] ?? ''), ApNum::strict($_POST['grams'] ?? '', 'Grams'), $user, (string)($_POST['note'] ?? ''), (string)($_POST['file_id'] ?? '')); echo json_encode(['ok' => true]); break;
        case 'attach': ApStock::attachFile((string)($_POST['lot_id'] ?? ''), (string)($_POST['file_id'] ?? ''), (string)($_POST['label'] ?? ''), $user); echo json_encode(['ok' => true]); break;
        case 'adjust': ApStock::adjust((string)($_POST['lot_id'] ?? ''), ApNum::strict($_POST['grams'] ?? '', 'Grams'), (string)($_POST['reason'] ?? ''), $user); echo json_encode(['ok' => true]); break;
        default: http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
