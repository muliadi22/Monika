<?php
// admin/hapus_permohonan.php  — hapus data permohonan terpilih beserta file-nya
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['superadmin', 'admin']);
if (!isset($_SESSION['admin_logged_in'])) { header("Location: login.php"); exit(); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: dashboard.php"); exit(); }

// Nama pelaku untuk riwayat aktivitas.
// Admin selalu dicatat dengan nama tetap "Administrator Utama",
// tanpa mengambil nama_lengkap lama yang mungkin berisi nama pribadi/username.
$role_hapus = strtolower(trim((string)($_SESSION['role'] ?? '')));
$aktor_hapus = in_array($role_hapus, ['admin', 'superadmin'], true)
    ? 'Administrator Utama'
    : '';

$username_hapus = trim((string)($_SESSION['admin_username'] ?? ''));

if ($aktor_hapus === '' && $username_hapus !== '') {
    $st_aktor = mysqli_prepare($conn, "SELECT nama_lengkap FROM admin WHERE username = ? LIMIT 1");
    if ($st_aktor) {
        mysqli_stmt_bind_param($st_aktor, 's', $username_hapus);
        mysqli_stmt_execute($st_aktor);
        $rs_aktor = mysqli_stmt_get_result($st_aktor);
        if ($rs_aktor && ($row_aktor = mysqli_fetch_assoc($rs_aktor))) {
            $aktor_hapus = trim((string)($row_aktor['nama_lengkap'] ?? ''));
        }
        mysqli_stmt_close($st_aktor);
    }
}

// Fallback hanya jika nama akun tidak tersedia di database.
if ($aktor_hapus === '') {
    $aktor_hapus = trim((string)($_SESSION['nama_lengkap'] ?? ''));
}
if ($aktor_hapus === '') $aktor_hapus = 'Admin';
$aktor_hapus = mb_substr($aktor_hapus, 0, 100);
mysqli_query($conn, "SET @eicv_aktor = '" . mysqli_real_escape_string($conn, $aktor_hapus) . "'");

$balik = 'dashboard.php';
$qs = [];
foreach (['search', 'bulan', 'tahun'] as $k) {
    if (isset($_POST[$k]) && $_POST[$k] !== '') $qs[$k] = (string)$_POST[$k];
}
if ($qs) $balik .= '?' . http_build_query($qs);
$sep = strpos($balik, '?') === false ? '?' : '&';

if (empty($_POST['csrf']) || empty($_SESSION['csrf_hapus']) || !hash_equals($_SESSION['csrf_hapus'], $_POST['csrf'])) {
    header("Location: {$balik}{$sep}hapus=gagal"); exit();
}

$ids = [];
if (!empty($_POST['ids']) && is_array($_POST['ids'])) {
    foreach ($_POST['ids'] as $v) { if (ctype_digit((string)$v)) $ids[] = (int)$v; }
}
$ids = array_values(array_unique($ids));
if (!$ids) { header("Location: {$balik}{$sep}hapus=kosong"); exit(); }

function hapus_file($folder, $nama) {
    $nama = basename((string)$nama);
    if ($nama === '' || $nama === '.' || $nama === '..') return;
    $path = __DIR__ . '/../uploads/' . $folder . '/' . $nama;
    if (is_file($path)) @unlink($path);
}

// Admin dapat menghapus permohonan apa pun, tanpa pengecualian status atau kunci proses.
$terhapus = 0;
$sel = mysqli_prepare($conn, "SELECT file_syarat, file_terbitan FROM permohonan WHERE id_permohonan = ? LIMIT 1");
$del = mysqli_prepare($conn, "DELETE FROM permohonan WHERE id_permohonan = ?");
if (!$sel || !$del) {
    header("Location: {$balik}{$sep}hapus=gagal");
    exit();
}
foreach ($ids as $id) {
    mysqli_stmt_bind_param($sel, "i", $id);
    if (!mysqli_stmt_execute($sel)) continue;
    $res = mysqli_stmt_get_result($sel);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) continue;

    mysqli_stmt_bind_param($del, "i", $id);
    if (mysqli_stmt_execute($del) && mysqli_stmt_affected_rows($del) > 0) {
        hapus_file('dokumen_syarat',   $row['file_syarat']   ?? '');
        hapus_file('dokumen_terbitan', $row['file_terbitan'] ?? '');
        $terhapus++;
    }
}
mysqli_stmt_close($sel);
mysqli_stmt_close($del);
header("Location: {$balik}{$sep}hapus=ok&n={$terhapus}");
exit();
