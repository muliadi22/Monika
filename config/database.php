<?php
// Konfigurasi database MONIKA. Untuk server, isi variabel lingkungan MONIKA_DB_*.
$host = getenv('MONIKA_DB_HOST') ?: 'localhost';
$user = getenv('MONIKA_DB_USER') ?: 'root';
$pass = getenv('MONIKA_DB_PASS');
$pass = $pass === false ? '' : $pass;
$db   = getenv('MONIKA_DB_NAME') ?: 'db_permohonan';
$port = (int)(getenv('MONIKA_DB_PORT') ?: 3306);

$conn = mysqli_init();
mysqli_options($conn, MYSQLI_OPT_CONNECT_TIMEOUT, 5);
if (!@mysqli_real_connect($conn, $host, $user, $pass, $db, $port)) {
    error_log('MONIKA database connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    exit('Koneksi database gagal. Periksa konfigurasi database pada server.');
}
mysqli_set_charset($conn, 'utf8mb4');
?>
