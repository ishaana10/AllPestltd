<?php
declare(strict_types=1);
/** Admin API: every certificate with its signing state. GET ?q= (number, ROF reference, customer or container). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApUploads', 'ApRequests', 'ApTreatments', 'ApCertificates'] as $c) { require_once dirname(__DIR__, 2) . "/core/allpest/$c.php"; }

header('Content-Type: application/json');
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
ApAccess::guard('admin.certificates');
$q = '%' . trim((string)($_GET['q'] ?? '')) . '%';
$rows = $db->fetchAll('SELECT ce.number, ce.treatment_id, ce.issued_at, ce.emailed_at, ce.officer_file_id, ce.officer_name, ce.officer_signed_at, ce.revoked_at, ce.content_sha256, ce.container_id,
        c.container_no, r.reference, r.customer_name
    FROM ap_certificates ce JOIN ap_treatments t ON t.id = ce.treatment_id JOIN ap_requests r ON r.id = t.request_id
    JOIN ap_treatment_containers tc ON tc.id = ce.container_id JOIN ap_consignments c ON c.id = tc.consignment_id
    WHERE ce.number LIKE ? OR r.reference LIKE ? OR r.customer_name LIKE ? OR c.container_no LIKE ? ORDER BY ce.issued_at DESC LIMIT 200', [$q, $q, $q, $q]);
echo json_encode(array_map(fn ($r) => [
    'number' => $r['number'], 'treatment_id' => $r['treatment_id'], 'reference' => $r['reference'], 'customer' => $r['customer_name'], 'container_no' => $r['container_no'], 'issued_at' => $r['issued_at'],
    'officer' => (string)($r['officer_name'] ?? ''), 'officer_signed_at' => $r['officer_signed_at'], 'stamped' => !empty($r['officer_file_id']), 'revoked' => !empty($r['revoked_at']), 'emailed' => !empty($r['emailed_at']),
    'verify_url' => ApCertificates::verifyUrl((string)$r['number'], (string)$r['content_sha256']),
], $rows));
