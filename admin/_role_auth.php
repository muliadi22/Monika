<?php
/**
 * MONIKA role access control.
 * Admin (including legacy Superadmin) has full access.
 * Petugas may process applications but cannot manage master data/accounts/settings.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

function monika_role_patch(mysqli $conn): void {
    static $done = false;
    if ($done) return;
    $q = mysqli_query($conn, "SHOW COLUMNS FROM admin LIKE 'role'");
    if (!$q || mysqli_num_rows($q) === 0) {
        if (!mysqli_query($conn, "ALTER TABLE admin ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin'")) {
            throw new RuntimeException('Gagal menambahkan kolom role pada tabel admin.');
        }
    } else {
        $c = mysqli_fetch_assoc($q);
        if (stripos((string)($c['Type'] ?? ''), 'enum(') === 0 || stripos((string)($c['Type'] ?? ''), 'varchar') !== 0) {
            if (!mysqli_query($conn, "ALTER TABLE admin MODIFY role VARCHAR(20) NOT NULL DEFAULT 'admin'")) {
                throw new RuntimeException('Gagal memperbarui tipe kolom role.');
            }
        }
    }
    // Preserve legacy Superadmin as Admin; Arsiparis is now a distinct least-privilege role.
    mysqli_query($conn, "UPDATE admin SET role='admin' WHERE LOWER(TRIM(role))='superadmin'");
    // Unknown/empty roles are least-privilege, never silently promoted to Admin.
    mysqli_query($conn, "UPDATE admin SET role='petugas' WHERE role IS NULL OR TRIM(role)='' OR LOWER(TRIM(role)) NOT IN ('admin','petugas','arsiparis')");
    $done = true;
}

function monika_role(): string {
    $r = strtolower(trim((string)($_SESSION['role'] ?? '')));
    if ($r === 'superadmin') return 'admin';
    return in_array($r, ['admin', 'petugas', 'arsiparis'], true) ? $r : 'petugas';
}
function monika_is_admin(): bool { return monika_role() === 'admin'; }
/** Periksa status akun langsung ke database pada setiap request terproteksi. */
function monika_account_is_active(mysqli $conn, int $adminId): bool {
    if ($adminId <= 0) return false;
    $stmt = mysqli_prepare($conn, "SELECT status_akun FROM admin WHERE id_admin = ? LIMIT 1");
    if (!$stmt) return false; // gagal verifikasi = tolak akses
    mysqli_stmt_bind_param($stmt, 'i', $adminId);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        return false;
    }
    $result = mysqli_stmt_get_result($stmt);
    $row = $result ? mysqli_fetch_assoc($result) : null;
    mysqli_stmt_close($stmt);
    return $row && strtolower(trim((string)($row['status_akun'] ?? ''))) === 'aktif';
}

function monika_require_login(): void {
    if (empty($_SESSION['admin_logged_in'])) {
        header('Location: login.php');
        exit;
    }

    global $conn;
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    if (!($conn instanceof mysqli) || !monika_account_is_active($conn, $adminId)) {
        // Akun dihapus/nonaktif atau status tidak dapat diverifikasi: cabut sesi.
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }
        session_destroy();
        header('Location: login.php?nonaktif=1');
        exit;
    }
}
function monika_require_roles(array $allowed): void {
    monika_require_login();
    $allowed = array_map(static function ($r) {
        $r = strtolower(trim((string)$r));
        if ($r === 'superadmin') return 'admin';
        return $r;
    }, $allowed);
    if (!in_array(monika_role(), $allowed, true)) {
        http_response_code(403);
        exit('Akses ditolak. Akun Anda tidak memiliki hak akses untuk halaman ini.');
    }
}
// Compatibility for existing pages that still call the old helper name.
function monika_is_superadmin(): bool { return monika_is_admin(); }
