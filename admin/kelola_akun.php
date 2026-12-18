<?php
// admin/kelola_akun.php — Manajemen akun MONIKA (khusus Admin)
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try {
    monika_role_patch($conn);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Auto patch database gagal. Periksa izin ALTER TABLE.');
}
monika_require_roles(['admin']);
$MONIKA_ROLE = monika_role();

// Hapus akun = soft delete: baris akun TIDAK dibuang dari tabel, hanya ditandai dihapus_pada
// dan statusnya dikunci 'nonaktif'. Data permohonan/riwayat yang memakai nama petugas tidak tersentuh.
$hasDihapus = false;
try {
    $cekDel = mysqli_query($conn, "SHOW COLUMNS FROM admin LIKE 'dihapus_pada'");
    if ($cekDel && mysqli_num_rows($cekDel) === 0) {
        mysqli_query($conn, "ALTER TABLE admin ADD COLUMN dihapus_pada DATETIME NULL DEFAULT NULL");
        $cekDel = mysqli_query($conn, "SHOW COLUMNS FROM admin LIKE 'dihapus_pada'");
    }
    $hasDihapus = $cekDel && mysqli_num_rows($cekDel) > 0;
} catch (Throwable $e) { $hasDihapus = false; }
$selDel = $hasDihapus ? ', dihapus_pada' : '';
if (empty($_SESSION['csrf_manage_akun'])) $_SESSION['csrf_manage_akun'] = bin2hex(random_bytes(32));

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$nama_login = trim((string)($_SESSION['nama_lengkap'] ?? 'Administrator Utama'));
$pesan = '';
$tipe = 'success';
$feedbackAksi = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $feedbackAksi = (string)($_POST['aksi'] ?? '');
    if (!hash_equals((string)$_SESSION['csrf_manage_akun'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }

    // Reset password hanya dapat dilakukan Admin untuk akun Petugas.
    if (($_POST['aksi'] ?? '') === 'reset_password') {
        $idTarget = filter_var($_POST['id_admin'] ?? null, FILTER_VALIDATE_INT);
        $passwordBaru = (string)($_POST['password_baru'] ?? '');
        $konfirmasiPassword = (string)($_POST['konfirmasi_password'] ?? '');
        if (!$idTarget) {
            $pesan = 'Akun Petugas tidak valid.'; $tipe = 'danger';
        } elseif (strlen($passwordBaru) < 8) {
            $pesan = 'Password baru minimal 8 karakter.'; $tipe = 'danger';
        } elseif (!hash_equals($passwordBaru, $konfirmasiPassword)) {
            $pesan = 'Konfirmasi password tidak sama.'; $tipe = 'danger';
        } else {
            try {
                $cekReset = mysqli_prepare($conn, 'SELECT id_admin, username, role' . $selDel . ' FROM admin WHERE id_admin = ? LIMIT 1');
                if (!$cekReset) throw new RuntimeException('Tidak dapat memeriksa akun.');
                mysqli_stmt_bind_param($cekReset, 'i', $idTarget);
                mysqli_stmt_execute($cekReset);
                $resReset = mysqli_stmt_get_result($cekReset);
                $akunReset = $resReset ? mysqli_fetch_assoc($resReset) : null;
                mysqli_stmt_close($cekReset);
                if (!$akunReset || !empty($akunReset['dihapus_pada'])) {
                    $pesan = 'Akun tidak ditemukan.'; $tipe = 'danger';
                } elseif (!in_array(strtolower((string)$akunReset['role']), ['petugas', 'arsiparis'], true)) {
                    $pesan = 'Reset password hanya diizinkan untuk akun Petugas atau Arsiparis. Akun Admin dilindungi.'; $tipe = 'danger';
                } else {
                    $hashBaru = password_hash($passwordBaru, PASSWORD_DEFAULT);
                    $ubahPassword = mysqli_prepare($conn, "UPDATE admin SET password = ? WHERE id_admin = ? AND LOWER(role) IN ('petugas','arsiparis')");
                    if (!$ubahPassword) throw new RuntimeException('Tidak dapat menyiapkan reset password.');
                    mysqli_stmt_bind_param($ubahPassword, 'si', $hashBaru, $idTarget);
                    if (!mysqli_stmt_execute($ubahPassword)) throw new RuntimeException('Reset password gagal disimpan.');
                    $pesan = 'Password akun ' . ucfirst(strtolower((string)$akunReset['role'])) . ' ' . $akunReset['username'] . ' berhasil direset.';
                    $tipe = 'success';
                    mysqli_stmt_close($ubahPassword);
                }
            } catch (Throwable $e) {
                $pesan = 'Password gagal direset. Periksa koneksi dan struktur tabel akun.'; $tipe = 'danger';
            }
        }
    // Aksi khusus untuk mengaktifkan/menonaktifkan akun Petugas dan Arsiparis.
    } elseif (($_POST['aksi'] ?? '') === 'ubah_status') {
        $idTarget = filter_var($_POST['id_admin'] ?? null, FILTER_VALIDATE_INT);
        $statusBaru = (string)($_POST['status_baru'] ?? '');
        if (!$idTarget || !in_array($statusBaru, ['aktif', 'nonaktif'], true)) {
            $pesan = 'Permintaan perubahan status akun tidak valid.'; $tipe = 'danger';
        } else {
            try {
                $cekAkun = mysqli_prepare($conn, "SELECT id_admin, username, role, status_akun" . $selDel . " FROM admin WHERE id_admin = ? LIMIT 1");
                if (!$cekAkun) throw new RuntimeException('Tidak dapat memeriksa akun.');
                mysqli_stmt_bind_param($cekAkun, 'i', $idTarget);
                mysqli_stmt_execute($cekAkun);
                $resAkun = mysqli_stmt_get_result($cekAkun);
                $akunTarget = $resAkun ? mysqli_fetch_assoc($resAkun) : null;
                mysqli_stmt_close($cekAkun);

                if (!$akunTarget || !empty($akunTarget['dihapus_pada'])) {
                    $pesan = 'Akun tidak ditemukan.'; $tipe = 'danger';
                } elseif (!in_array(strtolower((string)$akunTarget['role']), ['petugas', 'arsiparis'], true)) {
                    $pesan = 'Status hanya dapat diubah untuk akun Petugas atau Arsiparis. Akun Admin dilindungi.'; $tipe = 'danger';
                } elseif ((int)$akunTarget['id_admin'] === (int)($_SESSION['admin_id'] ?? 0)) {
                    $pesan = 'Anda tidak dapat menonaktifkan akun yang sedang digunakan.'; $tipe = 'danger';
                } elseif ((string)$akunTarget['status_akun'] === $statusBaru) {
                    $pesan = 'Status akun ' . $akunTarget['username'] . ' sudah ' . $statusBaru . '.';
                    $tipe = 'info';
                } else {
                    $ubah = mysqli_prepare($conn, "UPDATE admin SET status_akun = ? WHERE id_admin = ? AND LOWER(role) IN ('petugas','arsiparis')");
                    if (!$ubah) throw new RuntimeException('Tidak dapat menyiapkan perubahan status.');
                    mysqli_stmt_bind_param($ubah, 'si', $statusBaru, $idTarget);
                    if (!mysqli_stmt_execute($ubah)) throw new RuntimeException('Perubahan status gagal disimpan.');
                    $berubah = mysqli_stmt_affected_rows($ubah);
                    mysqli_stmt_close($ubah);
                    $pesan = $berubah > 0
                        ? 'Akun ' . ucfirst(strtolower((string)$akunTarget['role'])) . ' ' . $akunTarget['username'] . ' berhasil ' . ($statusBaru === 'aktif' ? 'diaktifkan' : 'dinonaktifkan') . '.'
                        : 'Tidak ada perubahan status akun.';
                    $tipe = $berubah > 0 ? 'success' : 'info';
                }
            } catch (Throwable $e) {
                $pesan = 'Status akun gagal diubah. Periksa koneksi dan kolom status_akun.'; $tipe = 'danger';
            }
        }
    // Hapus akun Petugas/Arsiparis: langsung terkunci (tidak bisa login), data lama tetap aman.
    } elseif (($_POST['aksi'] ?? '') === 'hapus_akun') {
        $idTarget = filter_var($_POST['id_admin'] ?? null, FILTER_VALIDATE_INT);
        if (!$hasDihapus) {
            $pesan = 'Fitur hapus akun belum siap: kolom dihapus_pada belum ada di tabel admin (periksa izin ALTER TABLE).'; $tipe = 'danger';
        } elseif (!$idTarget) {
            $pesan = 'Akun yang akan dihapus tidak valid.'; $tipe = 'danger';
        } else {
            try {
                $cekHapus = mysqli_prepare($conn, 'SELECT id_admin, username, role, dihapus_pada FROM admin WHERE id_admin = ? LIMIT 1');
                if (!$cekHapus) throw new RuntimeException('Tidak dapat memeriksa akun.');
                mysqli_stmt_bind_param($cekHapus, 'i', $idTarget);
                mysqli_stmt_execute($cekHapus);
                $resHapus = mysqli_stmt_get_result($cekHapus);
                $akunHapus = $resHapus ? mysqli_fetch_assoc($resHapus) : null;
                mysqli_stmt_close($cekHapus);
                if (!$akunHapus || !empty($akunHapus['dihapus_pada'])) {
                    $pesan = 'Akun tidak ditemukan.'; $tipe = 'danger';
                } elseif (!in_array(strtolower((string)$akunHapus['role']), ['petugas', 'arsiparis'], true)) {
                    $pesan = 'Hanya akun Petugas atau Arsiparis yang dapat dihapus. Akun Admin dilindungi.'; $tipe = 'danger';
                } elseif ((int)$akunHapus['id_admin'] === (int)($_SESSION['admin_id'] ?? 0)) {
                    $pesan = 'Anda tidak dapat menghapus akun yang sedang digunakan.'; $tipe = 'danger';
                } else {
                    $hapus = mysqli_prepare($conn, "UPDATE admin SET dihapus_pada = NOW(), status_akun = 'nonaktif' WHERE id_admin = ? AND dihapus_pada IS NULL AND LOWER(role) IN ('petugas','arsiparis')");
                    if (!$hapus) throw new RuntimeException('Tidak dapat menyiapkan penghapusan akun.');
                    mysqli_stmt_bind_param($hapus, 'i', $idTarget);
                    if (!mysqli_stmt_execute($hapus)) throw new RuntimeException('Akun gagal dihapus.');
                    $terhapus = mysqli_stmt_affected_rows($hapus);
                    mysqli_stmt_close($hapus);
                    if ($terhapus > 0) {
                        $pesan = 'Akun ' . ucfirst(strtolower((string)$akunHapus['role'])) . ' ' . $akunHapus['username'] . ' dihapus dan tidak dapat login lagi. Data permohonan dan riwayat tetap tersimpan.';
                        $tipe = 'success';
                    } else {
                        $pesan = 'Tidak ada akun yang dihapus.'; $tipe = 'info';
                    }
                }
            } catch (Throwable $e) {
                $pesan = 'Akun gagal dihapus. Periksa koneksi dan struktur tabel admin.'; $tipe = 'danger';
            }
        }
    } else {
    $nama = trim((string)($_POST['nama_lengkap'] ?? ''));
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $role = strtolower(trim((string)($_POST['role'] ?? '')));

    if ($nama === '' || mb_strlen($nama, 'UTF-8') > 100) {
        $pesan = 'Nama lengkap wajib diisi (maksimal 100 karakter).'; $tipe = 'danger';
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{4,30}$/', $username)) {
        $pesan = 'Username harus 4–30 karakter: huruf, angka, titik, garis bawah, atau strip.'; $tipe = 'danger';
    } elseif (strlen($password) < 8) {
        $pesan = 'Password minimal 8 karakter.'; $tipe = 'danger';
    } elseif (!in_array($role, ['admin', 'petugas', 'arsiparis'], true)) {
        $pesan = 'Jenis akun tidak valid.'; $tipe = 'danger';
    } else {
        try {
            $cek = mysqli_prepare($conn, 'SELECT id_admin FROM admin WHERE username = ? LIMIT 1');
            if (!$cek) throw new RuntimeException('Tidak dapat memeriksa username.');
            mysqli_stmt_bind_param($cek, 's', $username);
            mysqli_stmt_execute($cek);
            $ada = mysqli_stmt_get_result($cek);
            $exists = $ada && mysqli_num_rows($ada) > 0;
            mysqli_stmt_close($cek);

            if ($exists) {
                $pesan = 'Username sudah digunakan. Gunakan username lain.'; $tipe = 'danger';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $st = mysqli_prepare($conn, 'INSERT INTO admin (nama_lengkap, username, password, role) VALUES (?, ?, ?, ?)');
                if (!$st) throw new RuntimeException('Struktur tabel akun belum siap.');
                mysqli_stmt_bind_param($st, 'ssss', $nama, $username, $hash, $role);
                if (mysqli_stmt_execute($st)) $pesan = 'Akun ' . ucfirst($role) . ' berhasil dibuat.';
                else throw new RuntimeException('Akun gagal dibuat.');
                mysqli_stmt_close($st);
            }
        } catch (Throwable $e) {
            $pesan = 'Akun gagal dibuat. Periksa koneksi dan struktur tabel admin.'; $tipe = 'danger';
        }
    }
    }

    // Post/Redirect/Get: cegah browser meminta pengiriman ulang formulir saat halaman di-refresh.
    $_SESSION['flash_kelola_akun'] = [
        'pesan' => $pesan,
        'tipe' => $tipe,
        'aksi' => $feedbackAksi,
    ];
    header('Location: kelola_akun.php', true, 303);
    exit;
}

// Ambil notifikasi sekali saja setelah redirect; refresh berikutnya menjadi GET biasa.
if (isset($_SESSION['flash_kelola_akun']) && is_array($_SESSION['flash_kelola_akun'])) {
    $pesan = (string)($_SESSION['flash_kelola_akun']['pesan'] ?? '');
    $tipe = (string)($_SESSION['flash_kelola_akun']['tipe'] ?? 'success');
    $feedbackAksi = (string)($_SESSION['flash_kelola_akun']['aksi'] ?? '');
    unset($_SESSION['flash_kelola_akun']);
}

// created_at dan status_akun dibaca secara eksplisit untuk kompatibilitas struktur database.
$hasStatusAkun = false;
$colStatus = mysqli_query($conn, "SHOW COLUMNS FROM admin LIKE 'status_akun'");
if ($colStatus && mysqli_num_rows($colStatus) > 0) $hasStatusAkun = true;
if (!$hasStatusAkun) {
    http_response_code(500);
    exit('Kolom status_akun belum tersedia pada tabel admin. Periksa database sebelum menggunakan pengelolaan status.');
}

$sqlRows = 'SELECT id_admin, nama_lengkap, username, role, status_akun FROM admin' . ($hasDihapus ? ' WHERE dihapus_pada IS NULL' : '') . ' ORDER BY id_admin DESC';
$rows = mysqli_query($conn, $sqlRows);
$totalAkun = $rows ? mysqli_num_rows($rows) : 0;
?>
<!doctype html>
<html lang="id" data-theme="light" data-bs-theme="light">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manajemen Akun - Admin Portal</title>
<script>
(function(){var t='light';try{t=localStorage.getItem('eicv-theme')||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light');}catch(e){}document.documentElement.setAttribute('data-theme',t);document.documentElement.setAttribute('data-bs-theme',t);})();
</script>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root,[data-theme="light"]{--bg:#f8fafc;--surface:rgba(255,255,255,.9);--surface-2:#fff;--soft:#f1f5f9;--border:#e2e8f0;--text:#1e293b;--muted:#64748b;--primary:#4f46e5;--grad:linear-gradient(135deg,#6366f1 0%,#3b82f6 100%);--nav:rgba(255,255,255,.92);--shadow:0 20px 40px -15px rgba(0,0,0,.07)}
[data-theme="dark"]{--bg:#0b1020;--surface:rgba(21,27,48,.9);--surface-2:#151b30;--soft:#1b2340;--border:#29325a;--text:#e6e9f5;--muted:#98a2c3;--primary:#8b93ff;--grad:linear-gradient(135deg,#6366f1 0%,#3b82f6 100%);--nav:rgba(14,19,38,.94);--shadow:0 20px 40px -15px rgba(0,0,0,.55)}
*{box-sizing:border-box}body{font-family:'Plus Jakarta Sans',sans-serif;min-height:100vh;background:var(--bg);color:var(--text);background-image:radial-gradient(at 0% 0%,rgba(99,102,241,.10),transparent 48%),radial-gradient(at 100% 100%,rgba(6,182,212,.08),transparent 48%);background-attachment:fixed}
.navbar-admin{background:var(--nav);border-bottom:1px solid var(--border);backdrop-filter:blur(14px)}.brand-text{background:var(--grad);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}.user-chip{background:var(--surface-2);border:1px solid var(--border);color:var(--text)}
.theme-btn{width:42px;height:42px;border-radius:50%;border:1px solid var(--border);background:var(--surface-2);color:var(--text);display:grid;place-items:center;transition:.2s}.theme-btn:hover{transform:rotate(12deg)}[data-theme="light"] .theme-btn .bi-sun-fill,[data-theme="dark"] .theme-btn .bi-moon-stars-fill{display:none}
.btn-executive{border-radius:50px;padding:.6rem 1.35rem;font-weight:600;font-size:.88rem}.btn-logout-merah{background:#ef4444!important;color:#fff!important;border:1px solid #dc2626!important}.btn-back{background:rgba(99,102,241,.10);color:#4f46e5;border:1px solid rgba(99,102,241,.22);text-decoration:none;display:inline-flex;align-items:center;border-radius:999px;padding:.62rem 1.2rem;font-weight:700;box-shadow:0 3px 10px rgba(79,70,229,.07);transition:all .2s ease}.btn-back:hover{background:var(--grad);color:#fff;border-color:transparent;transform:translateY(-1px);box-shadow:0 8px 18px rgba(79,70,229,.18)}
.page-wrap{max-width:1500px}.page-kicker{font-size:.76rem;letter-spacing:.08em;text-transform:uppercase;font-weight:800;color:#10b981}.page-title{font-size:clamp(1.55rem,3vw,2rem);font-weight:800;letter-spacing:-.04em;color:var(--text)}.page-subtitle{color:var(--muted);font-size:.92rem}
.glass-card{background:var(--surface);border:1px solid var(--border);border-radius:24px;box-shadow:var(--shadow);backdrop-filter:blur(12px)}.card-heading{font-size:1.05rem;font-weight:800;color:var(--text)}.card-icon{width:38px;height:38px;border-radius:13px;display:grid;place-items:center;background:rgba(16,185,129,.12);color:#10b981;font-size:1.1rem}
.form-label{font-size:.84rem;font-weight:700;color:var(--text);margin-bottom:.48rem}.form-control,.form-select{background:var(--surface-2);color:var(--text);border:1px solid var(--border);border-radius:13px;padding:.78rem .9rem;min-height:48px}.form-control::placeholder{color:var(--muted);opacity:.8}.form-control:focus,.form-select:focus{background:var(--surface-2);color:var(--text);border-color:var(--primary);box-shadow:0 0 0 4px rgba(99,102,241,.13)}.form-text{color:var(--muted)}
/* Tombol lihat password pada form buat akun dan reset password */
.password-field{position:relative;width:100%}.password-field>.form-control{padding-right:3.1rem!important}.password-toggle{position:absolute;right:8px;top:50%;transform:translateY(-50%);z-index:3;width:36px;height:36px;display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:10px;background:transparent;color:var(--muted);font-size:1.08rem;cursor:pointer}.password-toggle:hover,.password-toggle:focus-visible{background:var(--soft);color:var(--primary);outline:2px solid rgba(99,102,241,.22);outline-offset:1px}
.btn-main{background:var(--grad);color:#fff;border:0;border-radius:13px;padding:.78rem 1.25rem;font-weight:800;box-shadow:0 7px 18px rgba(79,70,229,.2);transition:.2s}.btn-main:hover{color:#fff;transform:translateY(-1px);box-shadow:0 10px 22px rgba(79,70,229,.28)}
.table{--bs-table-bg:transparent;--bs-table-color:var(--text);--bs-table-border-color:var(--border);margin-bottom:0}.table thead th{font-size:.72rem;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;background:var(--soft);border-bottom:1px solid var(--border);padding:.9rem .85rem;white-space:nowrap}.table td{padding:.95rem .85rem;vertical-align:middle;color:var(--text);border-color:var(--border)}.table tbody tr:hover td{background:rgba(99,102,241,.045)}.role{display:inline-flex;align-items:center;gap:6px;border-radius:30px;padding:5px 11px;font-size:.73rem;font-weight:800}.role-superadmin{background:rgba(16,185,129,.13);color:#059669}.role-admin{background:rgba(99,102,241,.13);color:#6366f1}.role-petugas{background:rgba(14,165,233,.13);color:#0284c7}.role-arsiparis{background:rgba(245,158,11,.15);color:#b45309}[data-theme="dark"] .role-superadmin{color:#6ee7b7}[data-theme="dark"] .role-admin{color:#a5b4fc}[data-theme="dark"] .role-petugas{color:#7dd3fc}[data-theme="dark"] .role-arsiparis{color:#fcd34d}
.stat-chip{display:inline-flex;align-items:center;gap:8px;padding:7px 12px;border-radius:30px;background:var(--soft);border:1px solid var(--border);font-size:.78rem;font-weight:800;color:var(--muted)}.alert{border-radius:14px;border:0}.empty-state{padding:2.2rem 1rem;color:var(--muted);text-align:center}.empty-state i{font-size:2rem;display:block;margin-bottom:.6rem;opacity:.55}
/* Notifikasi tengah atas: seragam dengan menu Lampiran, Klinik, dan Laporan */
.notif-wrap{position:fixed;top:22px;left:0;right:0;z-index:6000;display:flex;flex-direction:column;align-items:center;gap:10px;pointer-events:none;padding:0 12px}
.notif{position:relative;overflow:hidden;display:flex;align-items:center;gap:14px;min-width:min(360px,100%);max-width:min(520px,100%);padding:14px 22px 16px 16px;border-radius:20px;background:var(--surface-2);color:var(--text);border:1px solid var(--border);box-shadow:0 24px 50px -12px rgba(15,23,42,.35);opacity:0;transform:translateY(-24px) scale(.96);transition:transform .35s cubic-bezier(.2,.8,.2,1),opacity .3s;pointer-events:auto}
.notif.tampil{opacity:1;transform:none}
.notif-ico{flex:none;width:42px;height:42px;border-radius:14px;display:grid;place-items:center;font-size:1.3rem;color:#fff}
.notif-nonaktif .notif-ico{background:linear-gradient(135deg,#f87171,#dc2626)}
.notif-aktif .notif-ico,.notif-baru .notif-ico{background:linear-gradient(135deg,#34d399,#059669)}
.notif-warning .notif-ico{background:linear-gradient(135deg,#fbbf24,#d97706)}
.notif-info .notif-ico{background:var(--grad)}
.notif b{display:block;font-size:.95rem;line-height:1.25}
.notif small{color:var(--muted);font-size:.8rem}
.notif-bar{position:absolute;left:0;bottom:0;height:3px;width:100%;transform-origin:left;animation:notifBar var(--dur,3.6s) linear forwards}
.notif-nonaktif .notif-bar{background:#ef4444}
.notif-aktif .notif-bar,.notif-baru .notif-bar{background:#10b981}
.notif-warning .notif-bar{background:#f59e0b}
.notif-info .notif-bar{background:var(--primary)}
@keyframes notifBar{to{transform:scaleX(0)}}
@media(prefers-reduced-motion:reduce){.notif,.notif-bar{animation:none!important;transition:none!important}}
@media(max-width:767px){.navbar-admin .container-fluid{padding-left:1rem!important;padding-right:1rem!important}.page-head{align-items:flex-start!important}.glass-card{border-radius:19px}.table td,.table th{padding:.75rem .65rem}}

/* Layout sidebar mengikuti dashboard MONIKA */
:root{--row-hover:rgba(99,102,241,.08)}
body{background-image:radial-gradient(at 0% 0%,rgba(99,102,241,.10),transparent 48%),radial-gradient(at 100% 100%,rgba(6,182,212,.08),transparent 48%);background-attachment:fixed}
.page-wrap{margin:0!important;width:100%;max-width:none;padding:18px clamp(16px,2vw,32px) 28px!important}
/* Halaman Manajemen Akun menggunakan seluruh ruang di sisi kanan sidebar. */
.page-head{margin-bottom:16px!important}
.page-wrap>.glass-card{border-radius:20px}
.page-wrap>.glass-card:first-of-type{padding:18px 22px!important;margin-bottom:18px!important}
.page-wrap>.glass-card:first-of-type .d-flex.align-items-center.gap-3.mb-4{margin-bottom:14px!important}
.page-wrap>.glass-card:first-of-type .row{--bs-gutter-y:12px}
.page-wrap .form-control,.page-wrap .form-select{min-height:42px;padding:.58rem .8rem}
.page-wrap>.glass-card:last-of-type{padding:18px 22px!important}
.page-wrap>.glass-card:last-of-type .table-responsive{max-height:calc(100vh - 535px);min-height:120px;overflow:auto;overscroll-behavior:contain}
.page-wrap>.glass-card:last-of-type .table thead th{position:sticky;top:0;z-index:2}
@media(max-height:800px) and (min-width:992px){
 .page-wrap{padding-top:12px!important;padding-bottom:18px!important}
 .page-title{font-size:1.65rem}
 .page-head{margin-bottom:10px!important}
 .page-wrap>.glass-card:first-of-type{padding:14px 18px!important;margin-bottom:12px!important}
 .page-wrap>.glass-card:first-of-type .form-label{margin-bottom:.25rem}
 .page-wrap>.glass-card:first-of-type .form-text{font-size:.75rem}
 .page-wrap>.glass-card:last-of-type{padding:14px 18px!important}
 .page-wrap>.glass-card:last-of-type .table-responsive{max-height:calc(100vh - 455px)}
}
/* ===== SIDEBAR MENU (menggantikan navbar atas; semua tombol & id tetap sama) ===== */
:root { --side-w: 264px; }
.side-admin, .side-admin * { box-sizing: border-box; }
.side-admin { position: fixed; top: 0; bottom: 0; left: 0; width: var(--side-w); z-index: 1030; display: flex; flex-direction: column;
    padding: 16px 12px 14px; background: var(--nav); border-right: 1px solid var(--border); border-bottom: 0; }
.side-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 2px 2px 14px; margin-bottom: 6px; border-bottom: 1px solid var(--border); }
.side-brand { display: flex; align-items: center; gap: 10px; min-width: 0; text-decoration: none; font-weight: 800; font-size: 1.2rem; }
.side-brand .brand-text { display: flex; flex-direction: column; line-height: 1.05; white-space: nowrap; min-width: 0; }
.side-brand .brand-text b { font-size: 1.4rem; font-weight: 800; letter-spacing: .09em; filter: drop-shadow(0 2px 0 rgba(30,27,110,.28)); background: var(--grad); -webkit-background-clip: text; background-clip: text; color: transparent; }
.monika-logo { flex: none; display: block; overflow: visible; transition: transform .35s cubic-bezier(.2,.8,.2,1); transform-origin: 50% 60%; }
.side-brand:hover .monika-logo { transform: perspective(180px) rotateY(-16deg) rotateX(9deg) scale(1.07); }
.mk-float { animation: mkBob 3.8s ease-in-out infinite; }
.mk-ground { transform-box: fill-box; transform-origin: center; animation: mkGround 3.8s ease-in-out infinite; }
.mk-shine { animation: mkShine 4.6s ease-in-out infinite; }
.mk-pulse { stroke-dasharray: 30 100; animation: mkPulse 2.4s linear infinite; }
.mk-ring { transform-box: fill-box; transform-origin: center; animation: mkRing 2s ease-out infinite; }
@keyframes mkBob { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-2.2px); } }
@keyframes mkGround { 0%, 100% { transform: scaleX(1); opacity: .35; } 50% { transform: scaleX(.82); opacity: .22; } }
@keyframes mkShine { 0%, 55% { transform: translateX(0) skewX(-18deg); } 100% { transform: translateX(120px) skewX(-18deg); } }
@keyframes mkPulse { from { stroke-dashoffset: 130; } to { stroke-dashoffset: 0; } }
@keyframes mkRing { 0% { transform: scale(1); opacity: .7; } 100% { transform: scale(2.8); opacity: 0; } }
body.modal-ringan .monika-logo *, body.pdf-aktif .monika-logo * { animation-play-state: paused; }
@media (prefers-reduced-motion: reduce) { .monika-logo *, .side-brand:hover .monika-logo { animation: none !important; transform: none; } }
.side-collapse { flex: none; width: 38px; height: 38px; display: grid; place-items: center; border-radius: 11px; border: 1px solid var(--border); background: var(--surface-2); color: var(--muted); font-size: 1.35rem; cursor: pointer; transition: color .2s, border-color .2s, background .2s; }
.side-collapse:hover { color: var(--primary); border-color: var(--primary); background: var(--row-hover); }
.side-collapse:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
.side-scroll { flex: 1; min-height: 0; overflow-y: auto; overflow-x: hidden; padding: 2px 0; overscroll-behavior: contain; scrollbar-width: none; }
.side-scroll::-webkit-scrollbar { display: none; }
.side-sec { font-size: .68rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--muted); opacity: .8; padding: 12px 12px 4px; }
.side-sec:first-child { padding-top: 4px; }
.side-admin .side-link { display: flex; align-items: center; gap: 12px; width: 100%; height: auto; padding: 9px 12px; margin: 1px 0;
    border: 0; border-radius: 12px; background: transparent; color: var(--muted); font-weight: 600; font-size: .9rem; line-height: 1.3; text-align: left; text-decoration: none;
    cursor: pointer; position: relative; transition: background .2s, color .2s; box-shadow: none; transform: none; }
.side-admin .side-link > i { width: 22px; flex: none; text-align: center; font-size: 1.1rem; }
.side-admin .side-link > span:not(.notif-badge) { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: inherit !important; }
.side-admin .side-link > i:last-child:not(:first-child) { flex: none; width: auto; margin-left: auto; font-size: .78rem; opacity: .55; }
.side-admin .side-link:hover { background: var(--row-hover); color: var(--text); transform: none; }
.side-admin .side-link.active { background: var(--grad); color: #fff; box-shadow: 0 8px 18px -8px rgba(79,70,229,.6); }
.side-admin .side-link:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
.side-admin .notif-badge { position: static; margin-left: auto; flex: none; border: 0; padding: 3px 8px; }
.side-admin .petugas-chip #namaPetugas { max-width: none; }
.side-admin .dropdown { position: static; }
.side-admin .notif-dropdown { z-index: 2000; }
.side-foot { padding-top: 12px; border-top: 1px solid var(--border); }
.side-foot .btn-logout-merah { display: flex; align-items: center; justify-content: center; width: 100%; }
.side-hamburger, .side-backdrop { display: none; }
.side-admin .side-pdf > i { color: #ef4444; }
.side-admin .side-xls > i { color: #16a34a; }
.side-admin .side-pdf:hover, .side-admin .side-xls:hover { color: var(--text); }
.side-foot .btn-logout-merah i { margin-right: .25rem; }

/* Mode sidebar kecil (hanya ikon) - desktop */
@media (min-width: 992px) {
    .side-admin { transition: width .2s ease; }
    body { transition: padding-left .2s ease; }
    html.side-mini { --side-w: 78px; }
    html.side-mini .side-admin { padding-left: 10px; padding-right: 10px; }
    html.side-mini .side-head { flex-direction: column; justify-content: center; gap: 10px; padding-bottom: 12px; }
    html.side-mini .side-brand .brand-text,
    html.side-mini .side-admin .side-link > span:not(.notif-badge),
    html.side-mini .side-admin .side-link > i:last-child:not(:first-child),
    html.side-mini .side-foot .btn-logout-merah .lbl { display: none; }
    html.side-mini .side-sec { height: 1px; margin: 10px 12px; padding: 0; font-size: 0; background: var(--border); opacity: 1; }
    html.side-mini .side-admin .side-link { justify-content: center; padding: 12px 0; gap: 0; }
    html.side-mini .side-admin .side-link > i { width: 1.4rem; font-size: 1.2rem; }
    html.side-mini .side-admin .notif-badge { position: absolute; top: 3px; right: 8px; margin: 0; padding: 2px 5px; font-size: .6rem; }
    html.side-mini .side-foot .btn-logout-merah { padding-left: 0 !important; padding-right: 0 !important; }
    html.side-mini .side-foot .btn-logout-merah i { margin: 0; }
}
@media (max-width: 991.98px) { .side-collapse { display: none !important; } }
@media (min-width: 992px) and (max-height: 820px) {
    .side-admin .side-link { padding: 7px 12px; }
    .side-sec { padding-top: 8px; }
    .side-head { padding-bottom: 10px; }
}

@media (min-width: 992px) {
    body { padding-left: var(--side-w); }
}
@media (min-width: 992px) and (max-width: 1399.98px) {
    #kpiRow > .col-xl { flex: 0 0 auto; width: 33.3333%; }
}
@media (max-width: 991.98px) {
    body { padding-top: 66px; }
    .side-hamburger { display: grid; place-items: center; position: fixed; top: 12px; left: 14px; z-index: 1029; width: 44px; height: 44px; border-radius: 12px;
        border: 1px solid var(--border); background: var(--surface-2); color: var(--text); font-size: 1.5rem; cursor: pointer; box-shadow: 0 4px 14px rgba(0,0,0,.08); }
    .side-admin { transform: translateX(-102%); transition: transform .25s cubic-bezier(.2,.8,.2,1); box-shadow: none; max-width: 86vw; }
    body.side-open .side-admin { transform: none; box-shadow: 0 0 40px rgba(0,0,0,.35); }
    .side-backdrop { display: block; position: fixed; inset: 0; z-index: 1025; background: rgba(15,23,42,.5); opacity: 0; pointer-events: none; transition: opacity .2s; }
    body.side-open .side-backdrop { opacity: 1; pointer-events: auto; }
}
@media (prefers-reduced-motion: reduce) { .side-admin, .side-backdrop { transition: none !important; } }

/* Dialog konfirmasi berada di dalam halaman aplikasi, bukan dialog browser. */
.akun-confirm-backdrop{position:fixed;inset:0;z-index:2000;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(15,23,42,.48);backdrop-filter:blur(3px)}
.akun-confirm-backdrop.show{display:flex;animation:akunFadeIn .16s ease-out}
.akun-confirm-dialog{width:min(100%,490px);background:var(--surface,#fff);color:var(--text,#1e293b);border:1px solid var(--border,#e2e8f0);border-radius:18px;padding:30px 28px 26px;text-align:center;box-shadow:0 24px 70px rgba(15,23,42,.22);transform:translateY(8px);animation:akunDialogIn .2s ease-out forwards}
.akun-confirm-icon{width:54px;height:54px;margin:0 auto 18px;display:grid;place-items:center;border-radius:15px;background:#fee2e2;color:#dc2626;font-size:27px}
.akun-confirm-dialog.is-activate .akun-confirm-icon{background:#d1fae5;color:#059669}
.akun-confirm-dialog h3{font-size:20px;font-weight:750;margin:0 0 9px}.akun-confirm-dialog p{font-size:14px;color:var(--muted,#64748b);margin:0 0 24px;line-height:1.6}.akun-confirm-actions{display:flex;justify-content:center;gap:10px}
@keyframes akunFadeIn{from{opacity:0}to{opacity:1}}@keyframes akunDialogIn{to{transform:translateY(0)}}
@media(prefers-reduced-motion:reduce){.akun-confirm-backdrop,.akun-confirm-dialog{animation:none}}


/* Halaman Manajemen Akun memakai layout penuh seperti halaman Target Kuota: tanpa sidebar. */
body{padding-left:0!important;padding-top:0!important}
.page-wrap{margin:0 auto!important;max-width:none!important;width:100%!important;padding-top:0!important}
.navbar-admin{background:var(--nav);border-bottom:1px solid var(--border);backdrop-filter:blur(14px)}
@media(min-width:992px){body{padding-left:0!important}}

/* Samakan tombol Kembali ke Dashboard dengan halaman Kelola Lampiran. */
.btn-back, .btn-back-dashboard {
    min-height:44px!important;
    padding:.68rem 1.35rem!important;
    border-radius:999px!important;
    display:inline-flex!important;
    align-items:center!important;
    justify-content:center!important;
    gap:.15rem!important;
    background:linear-gradient(115deg,#3155e7 0%,#2878ed 55%,#1596e8 100%)!important;
    color:#fff!important;
    border:1px solid #2865e8!important;
    box-shadow:0 6px 16px rgba(37,99,235,.30),inset 0 1px 0 rgba(255,255,255,.22)!important;
    font-family:inherit!important;
    font-size:.9rem!important;
    font-weight:700!important;
    line-height:1.2!important;
    text-decoration:none!important;
    transition:background .22s ease,color .22s ease,border-color .22s ease,box-shadow .22s ease,transform .22s ease!important;
}
.btn-back i, .btn-back-dashboard i {color:#fff!important;transition:transform .22s ease,color .22s ease!important}
.btn-back:hover, .btn-back:focus-visible, .btn-back-dashboard:hover, .btn-back-dashboard:focus-visible {
    background:linear-gradient(115deg,#2446c8 0%,#245fd1 55%,#087fca 100%)!important;
    color:#fff!important;border-color:#1d4ed8!important;
    box-shadow:0 9px 22px rgba(29,78,216,.40),inset 0 1px 0 rgba(255,255,255,.18)!important;
    transform:translateY(-2px)!important;outline:3px solid rgba(59,130,246,.24)!important;outline-offset:2px!important;
}
.btn-back:hover i, .btn-back:focus-visible i, .btn-back-dashboard:hover i, .btn-back-dashboard:focus-visible i {color:#fff!important;transform:translateX(-3px)!important}
.btn-back:active, .btn-back-dashboard:active {transform:translateY(0)!important}
/* Ganti aksen ikon hijau pada kartu agar selaras dengan palet biru-ungu MONIKA. */
.card-icon {background:rgba(99,102,241,.12)!important;color:#4f46e5!important}
[data-theme="dark"] .card-icon {background:rgba(129,140,248,.18)!important;color:#a5b4fc!important}
@media(max-width:576px){.btn-back,.btn-back-dashboard{min-height:42px!important;padding:.62rem 1.05rem!important;font-size:.84rem!important}}

/* Tabel akun rapi: kolom tetap, nama/username dipotong "…", tombol Aksi sejajar di kanan. */
.akun-table{table-layout:fixed;min-width:720px}
.akun-table td{padding:1rem .85rem}
.akun-table td:nth-child(1),.akun-table td:nth-child(2){overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.akun-table th:last-child,.akun-table td:last-child{text-align:right;padding-right:1.1rem}
.aksi-group{display:inline-flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap}
.aksi-group form{margin:0}
.aksi-group .btn{white-space:nowrap}
</style>

<link rel="stylesheet" href="../assets/css/monika-ui-standard.css?v=3">
<style id="monika-back-button-standard">
/* MONIKA: standardisasi tombol Kembali ke Dashboard pada seluruh menu admin */
.btn-back,
.btn-back-dashboard {
    box-sizing: border-box !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: .5rem !important;
    min-height: 44px !important;
    height: 44px !important;
    padding: 0 1.25rem !important;
    margin: 0 0 1rem 0 !important;
    border-radius: 999px !important;
    font-size: .875rem !important;
    font-weight: 700 !important;
    line-height: 1.2 !important;
    white-space: nowrap !important;
    vertical-align: middle !important;
}
.btn-back i,
.btn-back-dashboard i {
    margin: 0 !important;
    padding: 0 !important;
    line-height: 1 !important;
    flex: 0 0 auto !important;
}
@media (max-width: 576px) {
    .btn-back, .btn-back-dashboard {
        min-height: 42px !important; height: 42px !important;
        padding: 0 1rem !important; font-size: .84rem !important;
    }
}

/* MONIKA: samakan garis kiri/kanan area tombol Kembali ke Dashboard */
.dashboard-back-area {
    box-sizing: border-box !important;
    width: 100% !important;
    max-width: none !important;
    margin-left: 0 !important;
    margin-right: 0 !important;
    padding-left: 0 !important;
    padding-right: 0 !important;
}
/* Semua halaman memakai inset konten yang sama: 42px desktop, 16px mobile. */
.dashboard-content-inset {
    box-sizing: border-box !important;
    padding-left: clamp(16px, 3vw, 42px) !important;
    padding-right: clamp(16px, 3vw, 42px) !important;
}
</style>
<style id="monika-akun-list-fix">
/* Perbaikan tampilan Daftar Akun agar rapi & terlihat jelas (tanpa mengubah PHP/HTML/JS) */
.page-wrap > .glass-card:last-of-type .table-responsive {
    max-height: none !important;
    min-height: 0 !important;
    height: auto !important;
    overflow-y: visible !important;
    overflow-x: auto !important;
    overscroll-behavior: auto !important;
    -webkit-overflow-scrolling: touch;
}

/* Desktop & Tablet (>= 768px): semua kolom & baris terlihat utuh */
@media (min-width: 768px) {
    .page-wrap > .glass-card:last-of-type .table-responsive {
        border: 1px solid var(--border);
        border-radius: 16px;
        background: var(--surface-2);
    }
    .page-wrap > .glass-card:last-of-type .akun-table {
        width: 100% !important;
        min-width: 0 !important;
        table-layout: fixed;
        margin-bottom: 0;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead th {
        position: static !important;
        top: auto !important;
        z-index: auto !important;
        padding: .85rem .9rem;
        border-bottom: 1px solid var(--border);
        vertical-align: middle;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:first-child {
        border-top-left-radius: 15px;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:last-child {
        border-top-right-radius: 15px;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(1) { width: 24% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(2) { width: 17% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(3) { width: 14% !important; text-align: center; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(4) { width: 11% !important; text-align: center; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(5) { width: 34% !important; text-align: right; }

    .page-wrap > .glass-card:last-of-type .akun-table tbody td {
        padding: .95rem .9rem;
        vertical-align: middle;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(1),
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(2) {
        white-space: normal !important;
        overflow: visible !important;
        text-overflow: clip !important;
        overflow-wrap: break-word;
        word-break: break-word;
        line-height: 1.45;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(3),
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(4) {
        text-align: center;
        white-space: nowrap;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) {
        text-align: right;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody tr:last-child td {
        border-bottom: 0 !important;
    }
    .page-wrap > .glass-card:last-of-type .aksi-group {
        gap: 6px;
    }
    .page-wrap > .glass-card:last-of-type .aksi-group .btn {
        padding: .32rem .68rem;
        font-size: .78rem;
    }
}

/* Tablet portrait (768px - 991.98px): proporsi kolom dirapikan */
@media (min-width: 768px) and (max-width: 991.98px) {
    .page-wrap > .glass-card:last-of-type .akun-table thead th,
    .page-wrap > .glass-card:last-of-type .akun-table tbody td {
        padding: .75rem .55rem;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(1) { width: 22% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(2) { width: 16% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(3) { width: 15% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(4) { width: 12% !important; }
    .page-wrap > .glass-card:last-of-type .akun-table thead th:nth-child(5) { width: 35% !important; }
    .page-wrap > .glass-card:last-of-type .role {
        padding: 4px 8px;
        font-size: .69rem;
        gap: 4px;
    }
    .page-wrap > .glass-card:last-of-type .badge {
        font-size: .69rem;
    }
    .page-wrap > .glass-card:last-of-type .aksi-group .btn {
        padding: .28rem .55rem;
        font-size: .73rem;
    }
}

/* HP / layar sempit (< 768px): tampil sebagai kartu rapi agar seluruh data & tombol terlihat jelas tanpa scroll samping */
@media (max-width: 767.98px) {
    .page-wrap > .glass-card:last-of-type {
        padding: 16px 14px !important;
    }
    .page-wrap > .glass-card:last-of-type .table-responsive {
        overflow: visible !important;
        border: 0 !important;
        background: transparent !important;
    }
    .page-wrap > .glass-card:last-of-type .akun-table,
    .page-wrap > .glass-card:last-of-type .akun-table tbody {
        display: block;
        width: 100% !important;
        min-width: 0 !important;
        table-layout: auto;
        margin-bottom: 0;
    }
    .page-wrap > .glass-card:last-of-type .akun-table thead {
        display: none;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody tr {
        display: block;
        width: 100%;
        background: var(--surface-2);
        border: 1px solid var(--border);
        border-radius: 16px;
        padding: 12px 14px;
        margin-bottom: 12px;
        box-shadow: 0 6px 18px -12px rgba(15, 23, 42, .18);
    }
    [data-theme="dark"] .page-wrap > .glass-card:last-of-type .akun-table tbody tr {
        box-shadow: 0 8px 20px -12px rgba(0, 0, 0, .55);
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody tr:last-child {
        margin-bottom: 0;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody tr:hover td {
        background: transparent !important;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        width: 100% !important;
        padding: 8px 0 !important;
        border: 0 !important;
        border-bottom: 1px dashed var(--border) !important;
        text-align: right !important;
        white-space: normal !important;
        overflow: visible !important;
        text-overflow: clip !important;
        overflow-wrap: anywhere;
        line-height: 1.4;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td::before {
        content: "";
        flex: 0 0 auto;
        font-size: .68rem;
        font-weight: 800;
        letter-spacing: .06em;
        text-transform: uppercase;
        color: var(--muted);
        text-align: left;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(1) {
        padding-top: 2px !important;
        font-size: .95rem;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(1)::before { content: "Nama"; }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(2) {
        font-size: .88rem;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(2)::before { content: "Username"; }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(3)::before { content: "Role"; }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(4)::before { content: "Status"; }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) {
        flex-direction: column;
        align-items: stretch;
        gap: 8px;
        padding-top: 10px !important;
        padding-bottom: 2px !important;
        border-bottom: 0 !important;
        text-align: left !important;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5)::before { content: "Aksi"; }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5):not(:has(.aksi-group)) {
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
        text-align: right !important;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-start;
        gap: 8px;
        width: 100%;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group > form {
        margin: 0;
        display: flex;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group > form,
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group > button {
        flex: 1 1 auto;
        min-width: 112px;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group > form > .btn,
    .page-wrap > .glass-card:last-of-type .akun-table tbody td:nth-child(5) .aksi-group > button {
        width: 100%;
        min-height: 36px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: .78rem;
        padding: .4rem .7rem;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td[colspan] {
        display: block !important;
        border-bottom: 0 !important;
        text-align: center !important;
        padding: 0 !important;
    }
    .page-wrap > .glass-card:last-of-type .akun-table tbody td[colspan]::before {
        content: none !important;
    }
}
</style>
</head>
<body>
<nav class="navbar navbar-admin sticky-top py-3 mb-4 no-print">
 <div class="container-fluid px-3 px-md-5 d-flex justify-content-between align-items-center">
  <a class="navbar-brand fw-bold fs-4 d-flex align-items-center gap-2 m-0 text-decoration-none" href="dashboard.php">
   <span class="rounded-3 p-2 text-white d-flex align-items-center justify-content-center shadow-sm" style="background:var(--grad);width:38px;height:38px"><i class="bi bi-shield-lock-fill fs-6"></i></span><span class="brand-text">Admin Portal</span>
  </a>
  <div class="d-flex align-items-center gap-2 gap-md-3">
   <button type="button" class="theme-btn" id="themeToggle" aria-label="Ganti tema"><i class="bi bi-moon-stars-fill"></i><i class="bi bi-sun-fill"></i></button>
   <div class="user-chip d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill shadow-sm"><i class="bi bi-person-circle fs-5" style="color:var(--primary)"></i><span class="fw-semibold small"><?=h($nama_login)?></span></div>
   <a href="logout.php" class="btn btn-executive btn-logout-merah px-3 py-2 small"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
  </div>
 </div>
</nav>
<main class="container-fluid page-wrap dashboard-content-inset pb-5">
 <div class="mb-3 no-print dashboard-back-area"><a href="dashboard.php" class="btn btn-executive btn-back shadow-sm"><i class="bi bi-arrow-left-circle-fill me-2" style="color:var(--primary)"></i>Kembali ke Dashboard</a></div>
 <div class="d-flex page-head flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div><h1 class="page-title mb-1">Manajemen Akun</h1><p class="page-subtitle mb-0">Buat dan kelola akun Admin, Petugas, dan Arsiparis.</p></div>
 </div>

 <section class="glass-card p-3 p-md-4 mb-4">
  <div class="d-flex align-items-center gap-3 mb-4"><div class="card-icon"><i class="bi bi-person-plus-fill"></i></div><div><h2 class="card-heading mb-1">Buat Akun Baru</h2><div class="page-subtitle small">Lengkapi identitas dan tentukan hak akses akun.</div></div></div>
  <form method="post" autocomplete="off">
   <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf_manage_akun'])?>">
   <div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="nama_lengkap">Nama Lengkap</label><input id="nama_lengkap" class="form-control" name="nama_lengkap" maxlength="100" placeholder="Masukkan nama lengkap" required></div>
    <div class="col-md-6"><label class="form-label" for="username">Username</label><input id="username" class="form-control" name="username" minlength="4" maxlength="30" pattern="[A-Za-z0-9_.-]+" placeholder="Buat username" required><div class="form-text small">4–30 karakter, tanpa spasi.</div></div>
    <div class="col-md-6"><label class="form-label" for="password">Password</label><div class="password-field"><input id="password" class="form-control" type="password" name="password" minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter" required><button class="password-toggle" type="button" data-password-toggle="password" aria-label="Tampilkan password" aria-pressed="false" title="Tampilkan password"><i class="bi bi-eye"></i></button></div><div class="form-text small">Gunakan password yang kuat.</div></div>
    <div class="col-md-6"><label class="form-label" for="role">Jenis Akun</label><select id="role" class="form-select" name="role" required><option value="">Pilih jenis akun</option><option value="admin">Admin</option><option value="petugas">Petugas</option><option value="arsiparis">Arsiparis</option></select></div>
   </div>
   <div class="d-flex justify-content-end mt-4"><button class="btn btn-main" type="submit"><i class="bi bi-plus-circle me-1"></i>Buat Akun</button></div>
  </form>
 </section>

 <section class="glass-card p-3 p-md-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3"><div><h2 class="card-heading mb-1">Daftar Akun</h2><div class="page-subtitle small">Daftar akun yang terdaftar pada sistem MONIKA.</div></div><span class="stat-chip"><i class="bi bi-people-fill"></i><?=number_format($totalAkun,0,',','.')?> akun</span></div>
  <div class="table-responsive"><table class="table align-middle akun-table"><thead><tr><th style="width:27%">Nama</th><th style="width:20%">Username</th><th style="width:15%">Role</th><th style="width:12%">Status</th><th>Aksi</th></tr></thead><tbody>
  <?php if ($rows && mysqli_num_rows($rows) > 0): while ($r = mysqli_fetch_assoc($rows)): $roleRow = strtolower((string)($r['role'] ?? 'admin')); $roleClass = in_array($roleRow,['admin','petugas','arsiparis'],true) ? 'role-'.$roleRow : 'role-admin'; ?>
   <tr>
    <td class="fw-bold" title="<?=h($r['nama_lengkap'] ?? '-')?>"><?=h($r['nama_lengkap'] ?? '-')?></td>
    <td title="<?=h($r['username'] ?? '-')?>"><?=h($r['username'] ?? '-')?></td>
    <td><span class="role <?=$roleClass?>"><i class="bi bi-shield-check"></i><?=h(ucfirst($roleRow))?></span></td>
    <td><?php $statusRow = strtolower((string)($r['status_akun'] ?? 'nonaktif')); ?><span class="badge rounded-pill text-bg-<?= $statusRow === 'aktif' ? 'success' : 'secondary' ?>"><?=h(ucfirst($statusRow))?></span></td>
    <td><?php if (in_array($roleRow, ['petugas', 'arsiparis'], true)): ?><div class="aksi-group"><form method="post" class="js-confirm-status" data-username="<?=h($r['username'])?>" data-status="<?=$statusRow === 'aktif' ? 'nonaktif' : 'aktif'?>">
      <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf_manage_akun'])?>">
      <input type="hidden" name="aksi" value="ubah_status">
      <input type="hidden" name="id_admin" value="<?=(int)$r['id_admin']?>">
      <input type="hidden" name="status_baru" value="<?=$statusRow === 'aktif' ? 'nonaktif' : 'aktif'?>">
      <button type="submit" class="btn btn-sm <?=$statusRow === 'aktif' ? 'btn-outline-danger' : 'btn-outline-success'?> rounded-pill"><i class="bi <?=$statusRow === 'aktif' ? 'bi-person-x' : 'bi-person-check'?> me-1"></i><?=$statusRow === 'aktif' ? 'Nonaktifkan' : 'Aktifkan'?></button>
    </form>
      <button type="button" class="btn btn-sm btn-outline-primary rounded-pill js-reset-password" data-id="<?=(int)$r['id_admin']?>" data-username="<?=h($r['username'])?>"><i class="bi bi-key-fill me-1"></i>Reset Password</button>
      <?php if ($hasDihapus && (int)$r['id_admin'] !== (int)($_SESSION['admin_id'] ?? 0)): ?>
      <form method="post" class="js-confirm-hapus" data-username="<?=h($r['username'])?>" data-role="<?=h(ucfirst($roleRow))?>">
       <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf_manage_akun'])?>">
       <input type="hidden" name="aksi" value="hapus_akun">
       <input type="hidden" name="id_admin" value="<?=(int)$r['id_admin']?>">
       <button type="submit" class="btn btn-sm btn-danger rounded-pill"><i class="bi bi-trash3-fill me-1"></i>Hapus</button>
      </form>
      <?php endif; ?>
    </div><?php else: ?><span class="small" style="color:var(--muted)">Dilindungi</span><?php endif; ?></td>
   </tr>
  <?php endwhile; else: ?><tr><td colspan="5"><div class="empty-state"><i class="bi bi-person-x"></i>Belum ada akun yang terdaftar.</div></td></tr><?php endif; ?>
  </tbody></table></div>
 </section>
</main>
<div class="akun-confirm-backdrop" id="akunConfirm" aria-hidden="true">
 <section class="akun-confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="akunConfirmTitle" aria-describedby="akunConfirmText">
  <div class="akun-confirm-icon" id="akunConfirmIcon"><i class="bi bi-exclamation-octagon-fill"></i></div>
  <h3 id="akunConfirmTitle">Konfirmasi perubahan akun</h3>
  <p id="akunConfirmText">Apakah Anda yakin ingin mengubah status akun ini?</p>
  <div class="akun-confirm-actions"><button type="button" class="btn btn-light rounded-pill px-4" id="akunConfirmCancel">Batal</button><button type="button" class="btn btn-danger rounded-pill px-4" id="akunConfirmOk">Ya, Lanjutkan</button></div>
 </section>
</div>
<div class="akun-confirm-backdrop" id="resetPasswordLayer" aria-hidden="true">
 <section class="akun-confirm-dialog reset-password-dialog" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle">
  <div class="akun-confirm-icon" style="background:#dbeafe;color:#2563eb"><i class="bi bi-key-fill"></i></div>
  <h3 id="resetPasswordTitle">Reset Password Petugas</h3>
  <p id="resetPasswordInfo">Masukkan password baru untuk akun Petugas.</p>
  <form method="post" id="resetPasswordForm" class="text-start">
   <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf_manage_akun'])?>">
   <input type="hidden" name="aksi" value="reset_password">
   <input type="hidden" name="id_admin" id="resetPasswordId" value="">
   <label class="form-label" for="passwordBaru">Password Baru</label>
   <div class="password-field mb-3"><input class="form-control" type="password" id="passwordBaru" name="password_baru" minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter" required><button class="password-toggle" type="button" data-password-toggle="passwordBaru" aria-label="Tampilkan password" aria-pressed="false" title="Tampilkan password"><i class="bi bi-eye"></i></button></div>
   <label class="form-label" for="konfirmasiPassword">Konfirmasi Password Baru</label>
   <div class="password-field"><input class="form-control" type="password" id="konfirmasiPassword" name="konfirmasi_password" minlength="8" autocomplete="new-password" placeholder="Ulangi password baru" required><button class="password-toggle" type="button" data-password-toggle="konfirmasiPassword" aria-label="Tampilkan password" aria-pressed="false" title="Tampilkan password"><i class="bi bi-eye"></i></button></div>
   <div class="form-text mt-2">Password disimpan dalam bentuk hash. Berikan password baru kepada Petugas melalui saluran yang aman.</div>
   <div class="akun-confirm-actions mt-4"><button type="button" class="btn btn-light rounded-pill px-4" id="resetPasswordCancel">Batal</button><button type="submit" class="btn btn-primary rounded-pill px-4" id="resetPasswordSubmit"><i class="bi bi-check-lg me-1"></i>Simpan Password</button></div>
  </form>
 </section>
</div>
<div class="notif-wrap" id="notifWrap" aria-live="polite" aria-atomic="true"></div>
<script>
document.addEventListener('DOMContentLoaded',function(){
  // Tampilkan/sembunyikan password secara terpisah pada setiap kolom.
  document.querySelectorAll('[data-password-toggle]').forEach(function(button){
    button.addEventListener('click',function(){
      var field=document.getElementById(button.getAttribute('data-password-toggle'));
      if(!field)return;
      var tampil=field.type==='password';
      field.type=tampil?'text':'password';
      button.innerHTML=tampil?'<i class="bi bi-eye-slash"></i>':'<i class="bi bi-eye"></i>';
      button.setAttribute('aria-pressed',tampil?'true':'false');
      button.setAttribute('aria-label',tampil?'Sembunyikan password':'Tampilkan password');
      button.setAttribute('title',tampil?'Sembunyikan password':'Tampilkan password');
    });
  });

 // Pertahankan posisi halaman setelah POST redirect, tanpa mengunci atau menggeser halaman saat refresh biasa.
 var scrollKey='monika_kelola_akun_scroll';
 try {
  var savedScroll=sessionStorage.getItem(scrollKey);
  if(savedScroll!==null){sessionStorage.removeItem(scrollKey);requestAnimationFrame(function(){window.scrollTo(0,Math.max(0,parseInt(savedScroll,10)||0));});}
  document.querySelectorAll('form[method=post]').forEach(function(f){f.addEventListener('submit',function(){sessionStorage.setItem(scrollKey,String(window.scrollY||window.pageYOffset||0));},{capture:true});});
 } catch(e) {}
 var feedback = <?php echo json_encode(['pesan' => $pesan, 'tipe' => $tipe, 'aksi' => $feedbackAksi], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
 var confirmLayer=document.getElementById('akunConfirm'),confirmDialog=confirmLayer.querySelector('.akun-confirm-dialog'),confirmText=document.getElementById('akunConfirmText'),confirmTitle=document.getElementById('akunConfirmTitle'),confirmOk=document.getElementById('akunConfirmOk'),confirmCancel=document.getElementById('akunConfirmCancel'),pendingStatusForm=null;
 function tutupKonfirmasi(){confirmLayer.classList.remove('show');confirmLayer.setAttribute('aria-hidden','true');pendingStatusForm=null;}
 document.querySelectorAll('.js-confirm-status').forEach(function(form){form.addEventListener('submit',function(e){e.preventDefault();pendingStatusForm=form;var aktif=form.dataset.status==='aktif',username=form.dataset.username;confirmDialog.classList.toggle('is-activate',aktif);confirmTitle.textContent=aktif?'Aktifkan akun Petugas?':'Nonaktifkan akun Petugas?';confirmText.textContent=(aktif?'Akun Petugas ':'Akun Petugas ')+username+(aktif?' akan diaktifkan kembali dan dapat login.':' akan dinonaktifkan dan tidak dapat login.');confirmOk.className='btn rounded-pill px-4 '+(aktif?'btn-success':'btn-danger');confirmOk.textContent=aktif?'Ya, Aktifkan':'Ya, Nonaktifkan';confirmLayer.classList.add('show');confirmLayer.setAttribute('aria-hidden','false');confirmOk.focus();});});
 confirmCancel.addEventListener('click',tutupKonfirmasi);confirmLayer.addEventListener('click',function(e){if(e.target===confirmLayer)tutupKonfirmasi();});document.addEventListener('keydown',function(e){if(e.key==='Escape'&&confirmLayer.classList.contains('show'))tutupKonfirmasi();});confirmOk.addEventListener('click',function(){if(!pendingStatusForm)return;var form=pendingStatusForm;confirmOk.disabled=true;try{sessionStorage.setItem('monika_kelola_akun_scroll',String(window.scrollY||window.pageYOffset||0));}catch(e){}form.submit();});

 document.querySelectorAll('.js-confirm-hapus').forEach(function(form){form.addEventListener('submit',function(e){e.preventDefault();pendingStatusForm=form;confirmDialog.classList.remove('is-activate');confirmTitle.textContent='Hapus akun '+form.dataset.role+'?';confirmText.textContent='Akun '+form.dataset.role+' '+form.dataset.username+' akan dihapus dan langsung terkunci, tidak dapat login lagi. Data permohonan dan riwayat yang sudah ada tidak ikut terhapus.';confirmOk.className='btn btn-danger rounded-pill px-4';confirmOk.textContent='Ya, Hapus Akun';confirmLayer.classList.add('show');confirmLayer.setAttribute('aria-hidden','false');confirmOk.focus();});});

 var resetLayer=document.getElementById('resetPasswordLayer'),resetForm=document.getElementById('resetPasswordForm'),resetId=document.getElementById('resetPasswordId'),resetInfo=document.getElementById('resetPasswordInfo'),resetCancel=document.getElementById('resetPasswordCancel'),resetInput=document.getElementById('passwordBaru'),resetConfirm=document.getElementById('konfirmasiPassword');
 document.querySelectorAll('.js-reset-password').forEach(function(btn){btn.addEventListener('click',function(){resetId.value=btn.dataset.id;resetInfo.textContent='Password akun Petugas '+btn.dataset.username+' akan diganti. Masukkan password baru.';resetForm.reset();resetId.value=btn.dataset.id;resetLayer.classList.add('show');resetLayer.setAttribute('aria-hidden','false');resetInput.focus();});});
 function sembunyikanSemuaPassword(){document.querySelectorAll('[data-password-toggle]').forEach(function(button){var field=document.getElementById(button.getAttribute('data-password-toggle'));if(field)field.type='password';button.innerHTML='<i class="bi bi-eye"></i>';button.setAttribute('aria-pressed','false');button.setAttribute('aria-label','Tampilkan password');button.setAttribute('title','Tampilkan password');});}
 function tutupReset(){resetLayer.classList.remove('show');resetLayer.setAttribute('aria-hidden','true');resetForm.reset();sembunyikanSemuaPassword();}
 resetCancel.addEventListener('click',tutupReset);resetLayer.addEventListener('click',function(e){if(e.target===resetLayer)tutupReset();});
 resetForm.addEventListener('submit',function(e){if(resetInput.value.length<8){e.preventDefault();resetInput.setCustomValidity('Password minimal 8 karakter.');resetInput.reportValidity();resetInput.addEventListener('input',function(){resetInput.setCustomValidity('');},{once:true});return;}if(resetInput.value!==resetConfirm.value){e.preventDefault();resetConfirm.setCustomValidity('Konfirmasi password tidak sama.');resetConfirm.reportValidity();resetConfirm.addEventListener('input',function(){resetConfirm.setCustomValidity('');},{once:true});return;}try{sessionStorage.setItem('monika_kelola_akun_scroll',String(window.scrollY||window.pageYOffset||0));}catch(e){}});
 document.addEventListener('keydown',function(e){if(e.key==='Escape'&&resetLayer.classList.contains('show'))tutupReset();});
 function escNotif(v){return String(v == null ? '' : v).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
 function tampilNotif(jenis,judul,isi,durasi){
  var wrap=document.getElementById('notifWrap');if(!wrap)return;
  var ikon={aktif:'bi-person-check-fill',nonaktif:'bi-person-x-fill',baru:'bi-check-lg',warning:'bi-exclamation-triangle-fill',info:'bi-info-circle-fill'};
  var n=document.createElement('div');n.className='notif notif-'+jenis;n.style.setProperty('--dur',(durasi||3800)+'ms');
  n.innerHTML='<div class="notif-ico"><i class="bi '+(ikon[jenis]||ikon.info)+'"></i></div><div><b>'+escNotif(judul)+'</b>'+(isi?'<small>'+escNotif(isi)+'</small>':'')+'</div><span class="notif-bar"></span>';
  wrap.appendChild(n);requestAnimationFrame(function(){requestAnimationFrame(function(){n.classList.add('tampil');});});
  setTimeout(function(){n.classList.remove('tampil');setTimeout(function(){n.remove();},350);},durasi||3800);
 }
 if(feedback.pesan){
  var isStatus=feedback.aksi==='ubah_status';
  var isNonaktif=isStatus && /berhasil dinonaktifkan/i.test(feedback.pesan);
  var isAktif=isStatus && /berhasil diaktifkan/i.test(feedback.pesan);
  if(feedback.aksi==='hapus_akun'&&feedback.tipe==='success')tampilNotif('nonaktif','Akun dihapus',feedback.pesan,4500);
  else if(isNonaktif)tampilNotif('nonaktif','Akun Petugas dinonaktifkan',feedback.pesan,4000);
  else if(isAktif)tampilNotif('aktif','Akun Petugas diaktifkan',feedback.pesan,4000);
  else if(feedback.tipe==='danger')tampilNotif('warning','Terjadi Kesalahan',feedback.pesan,4500);
  else if(feedback.tipe==='info')tampilNotif('info','Informasi',feedback.pesan,3800);
  else if(feedback.aksi==='reset_password')tampilNotif('aktif','Password berhasil direset',feedback.pesan,4200);
  else tampilNotif('baru','Berhasil!',feedback.pesan,3800);
 }
 var b=document.getElementById('themeToggle');if(b)b.addEventListener('click',function(){var next=document.documentElement.getAttribute('data-theme')==='dark'?'light':'dark';document.documentElement.setAttribute('data-theme',next);document.documentElement.setAttribute('data-bs-theme',next);try{localStorage.setItem('eicv-theme',next);}catch(e){}});
});
</script>

<script src="../assets/js/monika-theme-sync.js?v=2"></script>
</body></html>