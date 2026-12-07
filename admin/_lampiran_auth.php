<?php
/**
 * Pengelola Lampiran menggunakan sesi Admin Utama MONIKA yang sudah ada.
 * Tidak ada login atau password khusus Lampiran.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
if (empty($_SESSION['lampiran_csrf'])) {
    $_SESSION['lampiran_csrf'] = bin2hex(random_bytes(32));
}

function lampiran_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function lampiran_auth_required(): void {
    // Cukup login melalui Portal Admin Utama sekali saja.
    if (empty($_SESSION['admin_logged_in'])) {
        header('Location: login.php');
        exit;
    }
}
function lampiran_csrf_check(): void {
    if (!hash_equals((string)($_SESSION['lampiran_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Permintaan tidak valid. Muat ulang halaman.');
    }
}
