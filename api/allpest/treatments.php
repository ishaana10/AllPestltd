<?php
declare(strict_types=1);
/**
 * Technician API for the ROF. POST action = handover (to_technician_id, note) | precheck | core_temp | dose | readings | topup | ventilation | tlv | close ; GET ?id= returns the treatment.
 * Times arrive as ISO-8601 (the tablet sends its local time with offset) and are stored in UTC.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApNum', 'ApTreatments', 'ApStock', 'ApErpxClient', 'ApInvoices', 'ApRof'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

/** Fetch the forecast on the server (never trusted from the tablet) for the treatment's site and exposure window. */
function apFetchForecast(object $db, string $tid, DateTimeZone $utc): array
{
    require_once dirname(__DIR__, 2) . '/core/allpest/ApForecastService.php';
    return ApForecastService::forTreatment($db, $tid, [ApForecastService::class, 'curl']);
}

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('treatment.record');
$utc = new DateTimeZone('UTC');
$when = function (string $k) use ($utc): DateTimeImmutable {
    $v = (string)($_POST[$k] ?? '');
    try { return (new DateTimeImmutable($v))->setTimezone($utc); } catch (Throwable $e) { throw new InvalidArgumentException("A valid date and time is required ($k)."); }
};

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!empty($_GET['lots'])) {
            $lots = $db->fetchAll("SELECT id, lot_ref FROM ap_stock_lots WHERE product_kind = 'methyl_bromide' ORDER BY lot_ref");
            foreach ($lots as &$l) { $l['balance'] = ApStock::balance((string)$l['id']); }
            echo json_encode($lots);
            exit;
        }
        if (!empty($_GET['list'])) {
            $uid = (string)($_SESSION['nu_user_id'] ?? '');
            echo json_encode(ApRof::listRecords(ApAccess::can($uid, 'admin.treatments'), $uid, (string)($_GET['q'] ?? ''), (string)($_GET['status'] ?? ''), (int)($_GET['page'] ?? 1), (int)($_GET['per'] ?? 15), (string)($_GET['type'] ?? ''), (string)($_GET['sort'] ?? ''), (string)($_GET['origin'] ?? ''), (string)($_GET['destination'] ?? ''), (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')));
            exit;
        }
        if (!empty($_GET['handover_list'])) {   // who a record can be handed to: active technicians with a registration that has not expired
            ApAccess::guard('treatment.record');
            $now = (new DateTimeImmutable('now', $utc))->format('Y-m-d');
            echo json_encode($db->fetchAll("SELECT id, full_name FROM ap_technicians WHERE status = 'active' AND registration_expiry >= ? ORDER BY full_name", [$now]));
            exit;
        }
        if (!empty($_GET['mine'])) {
            $uid = (string)($_SESSION['nu_user_id'] ?? '');
            $admin = ApAccess::can($uid, 'admin.treatments');
            $rows = $db->fetchAll("SELECT t.id, t.status, t.rof_type, t.scheduled_start, r.reference, r.customer_name, r.site_address FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id "
                . ($admin ? '' : 'WHERE t.technician_id IN (SELECT id FROM ap_technicians WHERE user_id = ?) ') . 'ORDER BY t.scheduled_start DESC LIMIT 100', $admin ? [] : [$uid]);
            echo json_encode($rows);
            exit;
        }
        ApAccess::guard('treatment.view', (string)($_GET['id'] ?? ''));
        $t = $db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [(string)($_GET['id'] ?? '')]);
        if (!$t) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
        if (!empty($_GET['forecast_check'])) {   // a trial of the automatic forecast: nothing is saved except coordinates found from the address
            try {
                $f = apFetchForecast($db, (string)$t['id'], $utc);
                $s = $db->fetchOne('SELECT exposure_hours FROM ap_schedules WHERE id = ?', [$t['schedule_id']]);
                $w = ApTemperature::exposureWindow(new DateTimeImmutable((string)$t['scheduled_start'], $utc), (float)$s['exposure_hours']);
                $min = ApTemperature::lowestForecast($f['hourly'], $w['from'], $w['to']);
                echo json_encode(['min_c' => $min, 'location' => $f['location']['source'], 'lat' => $f['location']['lat'], 'lng' => $f['location']['lng'], 'retrieved_at' => $f['retrieved_at'], 'window_from' => $w['from']->format('c'), 'window_to' => $w['to']->format('c'), 'ambient_allowed' => ApTemperature::ambientAllowed($min)]);
            } catch (InvalidArgumentException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]); }
            exit;
        }
        if (!empty($_GET['live'])) {
            $liveAt = new DateTimeImmutable('now', $utc);
            if (!empty($_GET['at'])) { try { $liveAt = (new DateTimeImmutable((string)$_GET['at']))->setTimezone($utc); } catch (Throwable $e) { /* keep now */ } }
            $t['live'] = ApTreatments::liveView($t['id'], $liveAt);
        }
        $tn = $t['technician_id'] ? $db->fetchOne('SELECT full_name FROM ap_technicians WHERE id = ?', [$t['technician_id']]) : null;
        $t['technician_name'] = $tn['full_name'] ?? '';
        $t['containers'] = $db->fetchAll('SELECT tc.*, c.container_no, c.seal_no, c.stated_volume_m3 FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$t['id']]);
        echo json_encode($t);
        exit;
    }
    $tid = (string)($_POST['treatment_id'] ?? '');
    ApAccess::guard('treatment.record', $tid);
    switch ((string)($_POST['action'] ?? '')) {
        case 'precheck':
            $in = json_decode((string)($_POST['input'] ?? ''), true);
            if (is_array($in)) {
                $in['forecast'] = ($in['forecast'] ?? null) === 'auto' ? apFetchForecast($db, $tid, $utc) : ApTreatments::sanitizeClientForecast($in['forecast'] ?? null);
            }
            echo json_encode(ApTreatments::preCheck($tid, is_array($in) ? $in : [], new DateTimeImmutable('now', $utc)));
            break;
        case 'core_temp':
            ApTreatments::recordCoreTemp($tid, (string)($_POST['container_id'] ?? ''), ApNum::strict($_POST['temp_c'] ?? '', 'Core temperature'));
            echo json_encode(['ok' => true]);
            break;
        case 'dose':
            ApTreatments::recordDosing($tid, $when('injected_at'), ApNum::strict($_POST['grams'] ?? '', 'Grams'), (string)($_POST['lot_id'] ?? ''));
            echo json_encode(['ok' => true]);
            break;
        case 'readings':
            $values = json_decode((string)($_POST['values'] ?? ''), true);
            echo json_encode(ApTreatments::recordReadingSet($tid, (string)($_POST['client_uuid'] ?? ''), (string)($_POST['stage'] ?? ''), $when('at'), is_array($values) ? $values : [], (array)($_POST['file_ids'] ?? []), (string)($_POST['initials'] ?? ''), (isset($_POST['standard']) && trim((string)$_POST['standard']) !== '') ? ApNum::strict($_POST['standard'], 'Standard') : null));
            break;
        case 'applied':
            ApTreatments::updateApplied($tid, $when('injected_at'), ApNum::strict($_POST['grams'] ?? '', 'Grams'), (string)($_POST['lot_id'] ?? ''), (string)($_SESSION['nu_user_id'] ?? ''));
            echo json_encode(['ok' => true]);
            break;
        case 'topup':
            ApTreatments::recordTopUp($tid, $when('at'), ApNum::strict($_POST['grams'] ?? '', 'Grams'), (string)($_POST['lot_id'] ?? ''));
            echo json_encode(['ok' => true]);
            break;
        case 'ventilation':
            ApTreatments::recordVentilation($tid, $when('at'));
            echo json_encode(['ok' => true]);
            break;
        case 'tlv':
            ApTreatments::recordTlv($tid, (string)($_POST['container_id'] ?? ''), ApNum::strict($_POST['ppm'] ?? '', 'TLV ppm'), $when('at'));
            echo json_encode(['ok' => true]);
            break;
        case 'handover':   // the technician in charge (or finance) gives the record to another technician; it is audited
            ApTreatments::handOver($tid, (string)($_POST['to_technician_id'] ?? ''), (string)($_SESSION['nu_user_id'] ?? ''), (string)($_POST['note'] ?? ''));
            echo json_encode(['ok' => true]);
            break;
        case 'close':
            echo json_encode(ApTreatments::close($tid));
            break;
        default:
            http_response_code(400); echo json_encode(['error' => 'Unknown action']);
    }
} catch (ApLockedException $e) {
    http_response_code(423); echo json_encode(['error' => $e->getMessage()]);
} catch (InvalidArgumentException | ApTreatmentError | ApRequestStateError $e) {
    http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
}
