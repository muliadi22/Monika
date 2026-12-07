<?php
// Endpoint terproteksi untuk pratinjau dan unduh dokumen pemohon.
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin', 'petugas', 'arsiparis']);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$mode = (string)($_GET['mode'] ?? 'inline');
if (!$id || !in_array($mode, ['inline', 'download'], true)) { http_response_code(400); exit('Permintaan dokumen tidak valid.'); }
$stmt = mysqli_prepare($conn, 'SELECT file_syarat, kode_tracking FROM permohonan WHERE id_permohonan = ? LIMIT 1');
if (!$stmt) { http_response_code(500); exit('Dokumen tidak dapat diperiksa.'); }
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$row = $res ? mysqli_fetch_assoc($res) : null;
mysqli_stmt_close($stmt);
if (!$row || trim((string)$row['file_syarat']) === '') { http_response_code(404); exit('Dokumen tidak ditemukan.'); }
$name = basename((string)$row['file_syarat']);
if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') { http_response_code(415); exit('Arsip hanya mendukung dokumen PDF.'); }
$base = realpath(__DIR__ . '/../uploads/dokumen_syarat');
$path = $base ? realpath($base . DIRECTORY_SEPARATOR . $name) : false;
if (!$base || !$path || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) { http_response_code(404); exit('File arsip tidak tersedia.'); }
$tracking = trim((string)($row['kode_tracking'] ?? ''));
// Gunakan kode tracking sebagai nama file unduhan; karakter selain huruf/angka/dash/underscore dibuang.
$tracking = preg_replace('/[^A-Za-z0-9_-]+/', '-', $tracking);
$downloadName = ($tracking !== '' ? $tracking : 'dokumen-permohonan-' . $id) . '.pdf';
$mime = 'application/pdf';
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Length: ' . filesize($path));
$disposition = $mode === 'download' ? 'attachment' : 'inline';
header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
readfile($path);
exit;
