<?php
// admin/dokumen_terbitan.php
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin','petugas']);

$nama = (string)($_GET['file'] ?? '');
$nama = basename(str_replace('\\', '/', $nama));
$mode = (string)($_GET['mode'] ?? 'view');

if ($nama === '' || !preg_match('/^TERBITAN_[A-Za-z0-9._-]+\.pdf$/i', $nama)) {
    http_response_code(400);
    exit('Nama dokumen tidak valid.');
}

$folder = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'dokumen_terbitan';
$path = $folder . DIRECTORY_SEPARATOR . $nama;

if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Dokumen terbitan tidak ditemukan pada folder uploads/dokumen_terbitan.');
}

$handle = @fopen($path, 'rb');
if (!$handle) {
    http_response_code(404);
    exit('Dokumen tidak dapat dibaca.');
}
$signature = fread($handle, 5);
fclose($handle);
if ($signature !== '%PDF-') {
    http_response_code(415);
    exit('File terbitan bukan PDF yang valid.');
}

header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Disposition: ' . ($mode === 'download' ? 'attachment' : 'inline') . '; filename="' . str_replace('"', '', $nama) . '"');
readfile($path);
exit;
