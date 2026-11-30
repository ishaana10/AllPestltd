<?php
declare(strict_types=1);
/**
 * Serves an All Pest file (record attachments, reading photos) to staff for audit and verification, through the studio viewer.
 * GET ?id=<file id>[&meta=1][&dl=1]. meta=1 returns {success,name,mime,size} (the shape the viewer expects), otherwise the bytes.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSchema.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApUploads.php';

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$uid = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($uid, 'admin.pages') && !ApAccess::can($uid, 'treatment.record')) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'Access denied']); exit; }
ApUploads::configure($db, null);
$id = (string)($_GET['id'] ?? '');
$f = $id !== '' ? $db->fetchOne('SELECT original_name, mime, bytes FROM ap_files WHERE id = ?', [$id]) : null;
$path = $f ? ApUploads::path($id) : null;
if (!$f || !$path || !is_file($path)) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not found']);
    exit;
}
$name = (string)($f['original_name'] ?: 'file');
$mime = (string)($f['mime'] ?: 'application/octet-stream');
if (!empty($_GET['meta'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'name' => $name, 'mime' => $mime, 'size' => (int)($f['bytes'] ?? filesize($path))]);
    exit;
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
header('Content-Length: ' . (string)filesize($path));
readfile($path);
