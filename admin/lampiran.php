<?php
require_once '_lampiran_auth.php';
lampiran_auth_required();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin']);
require_once '../includes/lampiran_schema.php';
try {
    monika_siapkan_lampiran($conn);
} catch (Throwable $e) {
    error_log('MONIKA Lampiran: ' . $e->getMessage());
    http_response_code(500);
    exit('Tidak dapat menyiapkan tabel Lampiran. Periksa koneksi dan izin database.');
}

const MONIKA_MAX_LAMPIRAN = 10485760; // 10 MiB per dokumen/pratinjau.
const MONIKA_DIR_LAMPIRAN = __DIR__ . '/../assets/lampiran/unggahan/';

function lampiran_ekstensi(string $nama): string {
    return strtolower((string)pathinfo($nama, PATHINFO_EXTENSION));
}
function lampiran_validasi_berkas(array $file, bool $hanyaPdf = false): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('Upload gagal. Periksa batas ukuran pada php.ini (upload_max_filesize dan post_max_size).');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > MONIKA_MAX_LAMPIRAN) throw new RuntimeException('Ukuran file harus lebih dari 0 dan maksimal 10 MB.');
    $tmp = (string)($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) throw new RuntimeException('File tidak diterima dengan benar.');
    $ext = lampiran_ekstensi((string)$file['name']);
    $types = $hanyaPdf ? ['pdf'] : ['pdf','docx','jpg','jpeg','png'];
    if (!in_array($ext, $types, true)) throw new RuntimeException($hanyaPdf ? 'Pratinjau harus berupa PDF.' : 'Format dokumen: PDF, DOCX, JPG, atau PNG.');
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    if ($ext === 'pdf') {
        if ($mime !== 'application/pdf' || file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') throw new RuntimeException('File PDF tidak valid.');
    } elseif ($ext === 'docx') {
        if (!in_array($mime, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], true)
            || substr((string)file_get_contents($tmp, false, null, 0, 4), 0, 2) !== 'PK') throw new RuntimeException('File Word DOCX tidak valid.');
        if (!class_exists('ZipArchive')) throw new RuntimeException('Ekstensi PHP ZIP perlu diaktifkan agar file Word dapat diverifikasi.');
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) throw new RuntimeException('Arsip DOCX tidak valid.');
        $valid = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false;
        $zip->close();
        if (!$valid) throw new RuntimeException('Struktur dokumen Word DOCX tidak sesuai.');
    } elseif ($ext === 'jpg' || $ext === 'jpeg' || $ext === 'png') {
        $expected = $ext === 'png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        $info = @getimagesize($tmp);
        if (!$info || ($info[2] ?? null) !== $expected) throw new RuntimeException('Gambar tidak sesuai format JPG/PNG.');
        if ($mime !== ($ext === 'png' ? 'image/png' : 'image/jpeg')) throw new RuntimeException('Tipe gambar tidak sesuai.');
    }
    $jenis = $ext === 'docx' ? 'word' : ($ext === 'pdf' ? 'pdf' : 'gambar');
    return ['tmp' => $tmp, 'ext' => $ext, 'jenis' => $jenis, 'name' => (string)($file['name'] ?? '')];
}
function lampiran_bersihkan_nama_file(string $namaAsli): string {
    $base = (string)pathinfo(basename(str_replace('\\', '/', $namaAsli)), PATHINFO_FILENAME);
    $base = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', ' ', $base);
    $base = trim(preg_replace('/\s+/u', ' ', $base), " .\t\n\r\0\x0B");
    if ($base === '' || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i', $base)) {
        $base = 'dokumen';
    }
    return mb_substr($base, 0, 180, 'UTF-8');
}
function lampiran_simpan_upload(array $validated): string {
    // Gunakan path absolut berdasarkan lokasi file admin/lampiran.php.
    $uploadDir = rtrim(MONIKA_DIR_LAMPIRAN, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    // Pastikan direktori tersedia. PHP harus dijalankan oleh user yang memiliki
    // hak tulis pada direktori ini (misalnya user http pada Synology Web Station).
    if (!is_dir($uploadDir)) {
        if (!@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
            $last = error_get_last();
            error_log('MONIKA Lampiran: gagal membuat direktori ' . $uploadDir . ' | ' . ($last['message'] ?? 'unknown error'));
            throw new RuntimeException('Folder unggahan belum tersedia atau server tidak diizinkan membuat folder. Periksa permission folder assets/lampiran/unggahan.');
        }
    }

    if (!is_dir($uploadDir)) {
        throw new RuntimeException('Lokasi penyimpanan lampiran bukan direktori yang valid.');
    }

    if (!is_writable($uploadDir)) {
        error_log('MONIKA Lampiran: direktori tidak writable: ' . $uploadDir . ' | PHP user: ' . (function_exists('get_current_user') ? get_current_user() : 'unknown'));
        throw new RuntimeException('Server tidak memiliki izin tulis ke folder unggahan. Atur permission folder assets/lampiran/unggahan menjadi Read/Write untuk user Web Station.');
    }

    $tmp = (string)($validated['tmp'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('File upload sementara tidak valid atau sudah tidak tersedia. Silakan pilih ulang file.');
    }

    $ext = strtolower((string)($validated['ext'] ?? ''));
    if (!in_array($ext, ['pdf', 'docx', 'jpg', 'jpeg', 'png'], true)) {
        throw new RuntimeException('Ekstensi file tidak diizinkan.');
    }

    $base = lampiran_bersihkan_nama_file((string)($validated['name'] ?? 'dokumen'));

    // Nama acak menghindari bentrok nama file dan mencegah file lama tertimpa.
    try {
        $suffix = bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        error_log('MONIKA Lampiran: gagal membuat nama file acak: ' . $e->getMessage());
        throw new RuntimeException('Tidak dapat menyiapkan nama file penyimpanan.');
    }

    $name = $base . '_' . $suffix . '.' . $ext;
    $dest = $uploadDir . $name;

    if (!@move_uploaded_file($tmp, $dest)) {
        $last = error_get_last();
        error_log('MONIKA Lampiran: move_uploaded_file gagal | sumber=' . $tmp . ' | tujuan=' . $dest . ' | ' . ($last['message'] ?? 'unknown error'));
        throw new RuntimeException('File gagal disimpan oleh server. Periksa permission folder assets/lampiran/unggahan dan konfigurasi PHP upload_tmp_dir.');
    }

    // Pastikan file benar-benar tersimpan dan dapat dibaca.
    clearstatcache(true, $dest);
    if (!is_file($dest) || filesize($dest) <= 0) {
        @unlink($dest);
        error_log('MONIKA Lampiran: file tidak ditemukan atau kosong setelah upload: ' . $dest);
        throw new RuntimeException('File tidak berhasil tersimpan dengan sempurna. Silakan coba kembali.');
    }

    // Hak baca file untuk web server; tidak mengubah permission direktori.
    @chmod($dest, 0644);

    return 'assets/lampiran/unggahan/' . $name;
}
function lampiran_hapus_upload(string $path): void {
    $prefix = 'assets/lampiran/unggahan/';
    // Hanya hapus file dokumen di dalam folder unggahan, bukan file sistem atau di luar direktori.
    if (strpos($path, $prefix) !== 0) return;
    $basename = substr($path, strlen($prefix));
    if ($basename === '' || $basename === '.' || $basename === '..' || strpos($basename, '/') !== false || strpos($basename, '\\') !== false) return;
    if (!preg_match('/\.(pdf|docx|jpg|jpeg|png)$/i', $basename)) return;
    $full = MONIKA_DIR_LAMPIRAN . $basename;
    if (is_file($full)) @unlink($full);
}
function lampiran_dapatkan($conn, int $id): ?array {
    $s = mysqli_prepare($conn, 'SELECT * FROM lampiran_dokumen WHERE id = ? LIMIT 1');
    mysqli_stmt_bind_param($s, 'i', $id);
    mysqli_stmt_execute($s);
    $r = mysqli_stmt_get_result($s);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    mysqli_stmt_close($s);
    return $row ?: null;
}

$errMsg = ''; $okMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    lampiran_csrf_check();
    $action = (string)($_POST['aksi'] ?? '');
    try {
        if ($action === 'hapus') {
            $id = (int)($_POST['id'] ?? 0);
            $row = $id > 0 ? lampiran_dapatkan($conn, $id) : null;
            if (!$row) throw new RuntimeException('Lampiran tidak ditemukan.');
            $s = mysqli_prepare($conn, 'DELETE FROM lampiran_dokumen WHERE id = ?');
            mysqli_stmt_bind_param($s, 'i', $id);
            if (!mysqli_stmt_execute($s)) throw new RuntimeException('Gagal menghapus data.');
            mysqli_stmt_close($s);
            lampiran_hapus_upload((string)$row['file_path']);
            if ($row['preview_path'] !== $row['file_path']) lampiran_hapus_upload((string)$row['preview_path']);
            $_SESSION['lampiran_flash'] = 'Lampiran berhasil dihapus.';
            header('Location: lampiran.php'); exit;
        } elseif ($action === 'simpan') {
            $id = (int)($_POST['id'] ?? 0);
            $old = $id > 0 ? lampiran_dapatkan($conn, $id) : null;
            if ($id > 0 && !$old) throw new RuntimeException('Lampiran yang hendak diedit tidak ditemukan.');
            $judul = trim((string)($_POST['judul'] ?? ''));
            $ket = trim((string)($_POST['keterangan'] ?? ''));
            $urut = filter_var($_POST['urutan'] ?? 0, FILTER_VALIDATE_INT);
            $urut = $urut === false ? 0 : max(-99999, min(99999, $urut));
            $aktif = isset($_POST['aktif']) ? 1 : 0;
            if ($judul === '' || mb_strlen($judul, 'UTF-8') > 180) throw new RuntimeException('Judul wajib diisi, maksimal 180 karakter.');
            if (mb_strlen($ket, 'UTF-8') > 2000) throw new RuntimeException('Keterangan maksimal 2.000 karakter.');
            $uploaded = !empty($_FILES['dokumen']) && ($_FILES['dokumen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $previewUploaded = !empty($_FILES['pratinjau']) && ($_FILES['pratinjau']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if (!$old && !$uploaded) throw new RuntimeException('Pilih dokumen untuk menambah lampiran.');
            // Validasi dulu sebelum ada file dipindahkan.
            $dok = $uploaded ? lampiran_validasi_berkas($_FILES['dokumen']) : null;
            $preview = $previewUploaded ? lampiran_validasi_berkas($_FILES['pratinjau'], true) : null;
            $jenis = $dok ? $dok['jenis'] : $old['jenis'];
            if ($preview && $jenis !== 'word') throw new RuntimeException('PDF pratinjau hanya diperlukan untuk dokumen Word.');
            if ($jenis === 'word' && $dok && !$preview) throw new RuntimeException('Untuk Word baru, unggah juga PDF pratinjau agar pemohon bisa melihatnya di browser.');
            $filePath = $old['file_path'] ?? '';
            $previewPath = $old['preview_path'] ?? '';
            $namaAsli = $old['nama_asli'] ?? '';
            $newPaths = [];
            try {
                if ($dok) {
                    $filePath = lampiran_simpan_upload($dok);
                    $newPaths[] = $filePath;
                    $namaAsli = basename(str_replace('\\', '/', (string)$_FILES['dokumen']['name']));
                    // Hapus karakter kontrol dan pemisah jalur, pertahankan nama asli untuk unduhan.
                    $namaAsli = mb_substr(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', $namaAsli), 0, 220, 'UTF-8');
                }
                if ($preview) {
                    $previewPath = lampiran_simpan_upload($preview);
                    $newPaths[] = $previewPath;
                } elseif ($jenis !== 'word') {
                    $previewPath = $filePath;
                }
                if ($id > 0) {
                    $s = mysqli_prepare($conn, 'UPDATE lampiran_dokumen SET judul=?, keterangan=?, file_path=?, preview_path=?, nama_asli=?, jenis=?, urutan=?, aktif=? WHERE id=?');
                    mysqli_stmt_bind_param($s, 'ssssssiii', $judul, $ket, $filePath, $previewPath, $namaAsli, $jenis, $urut, $aktif, $id);
                } else {
                    $s = mysqli_prepare($conn, 'INSERT INTO lampiran_dokumen (judul,keterangan,file_path,preview_path,nama_asli,jenis,urutan,aktif) VALUES (?,?,?,?,?,?,?,?)');
                    mysqli_stmt_bind_param($s, 'ssssssii', $judul, $ket, $filePath, $previewPath, $namaAsli, $jenis, $urut, $aktif);
                }
                if (!mysqli_stmt_execute($s)) throw new RuntimeException('Tidak bisa menyimpan data lampiran.');
                mysqli_stmt_close($s);
            } catch (Throwable $e) {
                foreach ($newPaths as $path) lampiran_hapus_upload($path);
                throw $e;
            }
            if ($old) {
                if ($old['file_path'] !== $filePath) lampiran_hapus_upload((string)$old['file_path']);
                if ($old['preview_path'] !== $previewPath && $old['preview_path'] !== $old['file_path']) lampiran_hapus_upload((string)$old['preview_path']);
            }
            $_SESSION['lampiran_flash'] = $id > 0 ? 'Lampiran berhasil diperbarui.' : 'Kartu lampiran baru berhasil ditambahkan.';
            header('Location: lampiran.php'); exit;
        } else {
            throw new RuntimeException('Tindakan tidak dikenali.');
        }
    } catch (Throwable $e) {
        $errMsg = $e instanceof RuntimeException ? $e->getMessage() : 'Terjadi kesalahan server. Periksa log PHP.';
        error_log('Kelola Lampiran MONIKA: ' . $e->getMessage());
    }
}
if (!empty($_SESSION['lampiran_flash'])) { $okMsg = $_SESSION['lampiran_flash']; unset($_SESSION['lampiran_flash']); }
$edit = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) $edit = lampiran_dapatkan($conn, (int)$_GET['edit']);
$rows = [];
$r = mysqli_query($conn, 'SELECT * FROM lampiran_dokumen ORDER BY urutan ASC, id ASC');
while ($r && ($d = mysqli_fetch_assoc($r))) $rows[] = $d;
?>
<!DOCTYPE html>
<html lang="id" data-theme="light" data-bs-theme="light">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Kelola Lampiran - Admin Portal</title>
    <script>
        // Sama dengan Kelola Klinik dan Dashboard Admin MONIKA.
        (function () {
            let t = 'light';
            try { t = localStorage.getItem('eicv-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); }
            catch (e) {}
            document.documentElement.setAttribute('data-theme', t);
            document.documentElement.setAttribute('data-bs-theme', t);
        })();
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* Warna dan komponen disamakan dengan admin/kelola_klinik.php & admin/laporan.php. */
        :root, [data-theme="light"] {
            --bg:#f8fafc;--surface:rgba(255,255,255,.92);--surface-2:#fff;--soft:#f1f5f9;
            --border:#e2e8f0;--text:#1e293b;--muted:#64748b;--primary:#4f46e5;
            --grad:linear-gradient(135deg,#6366f1 0%,#3b82f6 100%);
            --nav:rgba(255,255,255,.9);--shadow:0 20px 40px -15px rgba(0,0,0,.07);
        }
        [data-theme="dark"] {
            --bg:#0b1020;--surface:rgba(21,27,48,.92);--surface-2:#151b30;--soft:#1b2340;
            --border:#29325a;--text:#e6e9f5;--muted:#98a2c3;--primary:#8b93ff;
            --nav:rgba(14,19,38,.9);--shadow:0 20px 40px -15px rgba(0,0,0,.6);
        }
        html { scroll-behavior:smooth; }
        body { font-family:'Plus Jakarta Sans',sans-serif; min-height:100vh; background:var(--bg); color:var(--text); }
        .navbar-admin { background:var(--nav);border-bottom:1px solid var(--border);backdrop-filter:blur(12px); }
        .brand-text { background:var(--grad);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent; }
        .user-chip { background:var(--surface-2);border:1px solid var(--border);color:var(--text); }
        .theme-btn { width:42px;height:42px;border-radius:50%;border:1px solid var(--border);background:var(--surface-2);color:var(--text);display:grid;place-items:center;cursor:pointer; }
        .theme-btn:hover { border-color:var(--primary); }
        [data-theme="light"] .theme-btn .bi-sun-fill,
        [data-theme="dark"] .theme-btn .bi-moon-stars-fill { display:none; }
        .btn-executive { border-radius:50px;padding:.6rem 1.4rem;font-weight:600;font-size:.9rem; }
        .btn-logout-merah { background:#ef4444 !important;color:#fff !important;border:1px solid #dc2626 !important; }
        .btn-back { background:var(--surface-2);color:var(--text);border:1px solid var(--border);text-decoration:none;display:inline-flex;align-items:center; }
        .btn-back:hover { background:var(--primary);color:#fff;border-color:var(--primary); }
        .glass-card { background:var(--surface);border:1px solid var(--border);border-radius:24px;box-shadow:var(--shadow); }
        .ink { color:var(--text); }
        .soft,.desc,.hint { color:var(--muted); }
        .desc { font-size:.83rem;line-height:1.5; }
        .hint { font-size:.78rem; }
        .form-control { background:var(--soft);color:var(--text);border:1px solid var(--border);border-radius:14px;padding:11px 13px; }
        .form-control:focus { background:var(--surface-2);color:var(--text);border-color:var(--primary);box-shadow:0 0 0 3px rgba(99,102,241,.2); }
        .form-control::placeholder { color:var(--muted);opacity:.9; }
        .form-label { font-size:.85rem;color:var(--text);font-weight:700;margin-bottom:.4rem; }
        .form-check-input { border-color:var(--border); }
        .form-check-input:checked { background-color:#6366f1;border-color:#6366f1; }
        .form-check-label { color:var(--text);font-size:.85rem; }
        input[type="file"] { min-width:0; }
        input[type="file"]::file-selector-button { background:var(--surface-2) !important;color:var(--text) !important;border-right:1px solid var(--border) !important; }
        .table { --bs-table-bg:transparent;--bs-table-color:var(--text);--bs-table-border-color:var(--border); }
        .table thead th { color:var(--muted);font-size:.72rem;text-transform:uppercase;letter-spacing:.5px;background:var(--soft);border-bottom:1px solid var(--border);white-space:nowrap; }
        .table td { vertical-align:middle; }
        /* Daftar dokumen mengikuti tinggi konten; scroll cukup pada halaman utama. */
        .scroll-area {
            max-height:none !important;
            height:auto !important;
            overflow:visible !important;
            scrollbar-width:auto;
        }
        .scroll-area thead th {
            position:static;
            top:auto;
            z-index:auto;
        }
        /* Pastikan tabel tidak membuat area scroll tersendiri. */
        .scroll-area .table {
            margin-bottom:0;
            min-width:100%;
        }
        .nama-dokumen { max-width:370px;min-width:205px;overflow-wrap:anywhere; }
        .nama-dokumen .judul { font-size:.91rem;font-weight:700;line-height:1.45; }
        .nama-dokumen .nama-file { overflow-wrap:anywhere; }
        .chip { display:inline-flex;align-items:center;gap:5px;padding:4px 11px;border-radius:30px;font-size:.73rem;font-weight:700;white-space:nowrap; }
        .chip-master { background:rgba(99,102,241,.14);color:var(--primary); }
        .chip-aktif { background:rgba(16,185,129,.13);color:#047857; }
        .chip-nonaktif { background:var(--soft);color:var(--muted); }
        [data-theme="dark"] .chip-aktif { color:#6ee7b7; }
        .btn-main { background:var(--grad);color:#fff;border:0;font-weight:700; }
        .btn-main:hover { color:#fff;filter:brightness(.95); }
        .btn-del { border-radius:50px;font-weight:700;font-size:.77rem;padding:5px 12px;background:rgba(239,68,68,.12);color:#dc2626;border:1px solid rgba(239,68,68,.35); }
        .btn-del:hover { background:#ef4444;color:#fff; }
        .btn-edit { border-radius:50px;font-weight:700;font-size:.77rem;padding:5px 12px;background:rgba(99,102,241,.10);color:var(--primary);border:1px solid rgba(99,102,241,.30);text-decoration:none; }
        .btn-edit:hover { background:var(--primary);color:#fff; }
        .actions { display:flex;flex-wrap:wrap;gap:6px;justify-content:center; }
        .upload-note { background:var(--soft);border:1px dashed var(--border);border-radius:14px;padding:13px;color:var(--muted);font-size:.8rem; }
        .aksi-kartu { min-width:135px; }
        .baris-lampiran[hidden] { display:none !important; }
        .search-empty { display:none; }
        .search-empty.show { display:block; }
        [data-theme="dark"] .text-secondary { color:var(--muted) !important; }
        [data-theme="dark"] .alert-success { background:#0d332d;border-color:#185447;color:#a7f3d0; }
        [data-theme="dark"] .alert-danger { background:#3c1822;border-color:#7f1d1d;color:#fecaca; }
        @media (max-width:767px) {
            .glass-card { border-radius:18px; }
            .container-fluid { overflow-x:hidden; }
            .navbar-brand { font-size:1.13rem !important; }
            .user-chip { display:none !important; }
            .btn-executive { padding:.5rem .9rem;font-size:.82rem; }
            .scroll-area { max-height:none; }
        }
        @media (prefers-reduced-motion:reduce) { html { scroll-behavior:auto; } }

        /* ===== NOTIFIKASI TENGAH ATAS (SERAGAM DENGAN KELOLA KLINIK & REKAP / LAPORAN) ===== */
        .notif-wrap { position: fixed; top: 22px; left: 0; right: 0; z-index: 6000; display: flex; flex-direction: column; align-items: center; gap: 10px; pointer-events: none; padding: 0 12px; }
        .notif { position: relative; overflow: hidden; display: flex; align-items: center; gap: 14px; min-width: min(360px, 100%); max-width: min(520px, 100%); padding: 14px 22px 16px 16px; border-radius: 20px; background: var(--surface-2); color: var(--text); border: 1px solid var(--border); box-shadow: 0 24px 50px -12px rgba(15,23,42,.35); opacity: 0; transform: translateY(-24px) scale(.96); transition: transform .35s cubic-bezier(.2,.8,.2,1), opacity .3s; pointer-events: auto; }
        .notif.tampil { opacity: 1; transform: none; }
        .notif-ico { flex: none; width: 42px; height: 42px; border-radius: 14px; display: grid; place-items: center; font-size: 1.3rem; color: #fff; }
        .notif-hapus .notif-ico { background: linear-gradient(135deg, #f87171, #dc2626); }
        .notif-baru .notif-ico { background: linear-gradient(135deg, #34d399, #059669); }
        .notif-warning .notif-ico { background: linear-gradient(135deg, #fbbf24, #d97706); }
        .notif-info .notif-ico { background: var(--grad); }
        .notif b { display: block; font-size: .95rem; line-height: 1.25; }
        .notif small { color: var(--muted); font-size: .8rem; }
        .notif-bar { position: absolute; left: 0; bottom: 0; height: 3px; width: 100%; transform-origin: left; animation: notifBar var(--dur, 3.6s) linear forwards; }
        .notif-hapus .notif-bar { background: #ef4444; }
        .notif-baru .notif-bar { background: #10b981; }
        .notif-warning .notif-bar { background: #f59e0b; }
        .notif-info .notif-bar { background: var(--primary); }
        @keyframes notifBar { to { transform: scaleX(0); } }

        /* Validasi kolom formulir */
        .input-error { border-color:#ef4444 !important; box-shadow:0 0 0 4px rgba(239,68,68,.13) !important;
            animation:monikaInputShake .32s ease; }
        .field-alert { color:#dc2626; font-size:.76rem; font-weight:600; margin-top:6px; }
        [data-theme="dark"] .field-alert { color:#fca5a5; }
        @keyframes monikaInputShake { 25%,75% { transform:translateX(-3px); } 50% { transform:translateX(3px); } }
        #formLampiran .form-control { scroll-margin-top:110px; }

        /* Popup Hapus Lampiran: gaya konfirmasi Hapus Data Dashboard MONIKA. */
        .monika-confirm {
            width:min(562px,calc(100vw - 32px)); max-width:calc(100vw - 32px);
            max-height:calc(100dvh - 28px); padding:0; overflow:auto;
            border:0; border-radius:19px;
            background:var(--surface-2); color:var(--text);
            box-shadow:0 24px 75px rgba(15,23,42,.22);
        }
        .monika-confirm[open] { animation:monikaDialogIn .28s cubic-bezier(.2,.8,.2,1) both; }
        .monika-confirm::backdrop { background:rgba(0,0,0,.51); }
        .confirm-body { padding:61px 36px 54px; text-align:center; }
        .confirm-symbol {
            display:grid; place-items:center; margin:0 auto 28px;
            width:56px; height:56px;
            background:#dc2626; color:#fff;
            clip-path:polygon(28% 0,72% 0,100% 28%,100% 72%,72% 100%,28% 100%,0 72%,0 28%);
            font-size:35px; font-weight:800; line-height:1;
        }
        .confirm-title {
            color:var(--text); font-size:clamp(1.3rem,3vw,1.45rem);
            font-weight:800; line-height:1.35; margin:0 0 9px;
        }
        .confirm-desc {
            color:var(--muted); font-size:.92rem; line-height:1.75;
            max-width:410px; margin:0 auto 26px; overflow-wrap:anywhere;
        }
        .confirm-desc strong { color:var(--text); font-weight:700; }
        .confirm-buttons { display:flex; flex-wrap:wrap; align-items:center; justify-content:center; gap:10px; }
        .confirm-buttons button {
            border:0; border-radius:999px; padding:10px 24px;
            min-height:40px; font-size:.93rem; font-weight:700;
            transition:background .2s ease,transform .2s ease,box-shadow .2s ease;
        }
        #batalkanHapus { background:#f5f6f8; color:#171717; }
        #batalkanHapus:hover { background:#e8ebf1; transform:translateY(-1px); }
        #konfirmasiHapus { background:#c92d42; color:#fff; }
        #konfirmasiHapus:hover { background:#b91c35; box-shadow:0 6px 18px rgba(201,45,66,.20); transform:translateY(-1px); }
        #konfirmasiHapus:disabled { opacity:.7; cursor:wait; }
        .confirm-buttons button:focus-visible { outline:3px solid #818cf8; outline-offset:3px; }
        [data-theme="dark"] #batalkanHapus { background:#29324c; color:#fff; }
        [data-theme="dark"] #batalkanHapus:hover { background:#374260; }
        @keyframes monikaDialogIn { from { opacity:0; transform:translateY(10px) scale(.95); } to { opacity:1; transform:none; } }
        @media(max-width:576px) { .confirm-body { padding:42px 18px 38px; } }
        @media(prefers-reduced-motion:reduce) { .notif, .notif-bar, .input-error, .monika-confirm[open] { animation:none !important; } }
    
/* MONIKA SHARED VISUAL SYSTEM — visual-only layer */
:root, [data-theme="light"] {
  --bg: #f5f7ff;
  --surface: rgba(255,255,255,.94);
  --surface-2: #ffffff;
  --soft: #eef2ff;
  --border: #e1e7f5;
  --text: #1e2a4a;
  --muted: #71809e;
  --primary: #4f46e5;
  --grad: linear-gradient(135deg,#6366f1 0%,#3b82f6 58%,#06b6d4 100%);
  --nav: rgba(255,255,255,.94);
  --shadow: 0 18px 42px -22px rgba(38,56,112,.24);
}
[data-theme="dark"] {
  --bg: #0b1020;
  --surface: rgba(21,27,48,.94);
  --surface-2: #151b30;
  --soft: #1b2340;
  --border: #2b365d;
  --text: #e8ecff;
  --muted: #a0abc9;
  --primary: #8b93ff;
  --grad: linear-gradient(135deg,#6366f1 0%,#3b82f6 58%,#0891b2 100%);
  --nav: rgba(14,19,38,.96);
  --shadow: 0 18px 42px -22px rgba(0,0,0,.65);
}
@media screen {
  html { scroll-behavior: smooth; }
  body {
    background-color: var(--bg) !important;
    color: var(--text) !important;
    background-image:
      radial-gradient(ellipse at 0% 0%, rgba(99,102,241,.11), transparent 42%),
      radial-gradient(ellipse at 100% 100%, rgba(6,182,212,.09), transparent 43%) !important;
    background-attachment: fixed;
  }
  .navbar-admin {
    background: var(--nav) !important;
    border-bottom: 1px solid var(--border) !important;
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
  }
  .glass-card, .surface, .card, .modal-content {
    background: var(--surface) !important;
    border: 1px solid var(--border) !important;
    border-radius: 22px !important;
    box-shadow: var(--shadow) !important;
    color: var(--text);
  }
  .brand-text {
    background: var(--grad) !important;
    -webkit-background-clip: text !important;
    background-clip: text !important;
    -webkit-text-fill-color: transparent !important;
  }
  .user-chip, .theme-btn {
    background: var(--surface-2) !important;
    border: 1px solid var(--border) !important;
    color: var(--text) !important;
  }
  .btn-main, .btn-executive, .btn-green, .btn-submit-generate {
    background: var(--grad) !important;
    border: 0 !important;
    color: #fff !important;
    box-shadow: 0 9px 20px rgba(79,70,229,.19);
    transition: transform .18s ease, box-shadow .18s ease, filter .18s ease;
  }
  .btn-main:hover, .btn-executive:hover, .btn-green:hover, .btn-submit-generate:hover {
    color: #fff !important;
    filter: brightness(1.04);
    transform: translateY(-1px);
    box-shadow: 0 13px 24px rgba(79,70,229,.24);
  }
  .form-control, .form-select, input.form-control, select.form-select, textarea.form-control {
    background-color: var(--surface-2);
    color: var(--text);
    border-color: var(--border);
    border-radius: 12px;
  }
  .form-control:focus, .form-select:focus {
    border-color: #818cf8;
    box-shadow: 0 0 0 .22rem rgba(99,102,241,.14);
  }
  .table {
    --bs-table-color: var(--text);
    --bs-table-bg: transparent;
    --bs-table-border-color: var(--border);
  }
  .table thead th {
    background: var(--soft) !important;
    color: var(--muted) !important;
    border-color: var(--border) !important;
    font-weight: 800;
    letter-spacing: .045em;
  }
  .table tbody td { border-color: var(--border) !important; }
  .page-title, .h-title, .section-title, .card-heading { color: var(--text); }
  .page-subtitle, .sub, .text-muted { color: var(--muted) !important; }
}
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; animation-duration: .01ms !important; }
}


/* MONIKA — tombol kembali ke Dashboard seragam di seluruh halaman */
.btn-back, .btn-back-dashboard {
    min-height: 44px !important;
    padding: .68rem 1.35rem !important;
    border-radius: 999px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: .15rem !important;
    background: linear-gradient(115deg, #3155e7 0%, #2878ed 55%, #1596e8 100%) !important;
    color: #ffffff !important;
    border: 1px solid #2865e8 !important;
    box-shadow: 0 6px 16px rgba(37, 99, 235, .30), inset 0 1px 0 rgba(255,255,255,.22) !important;
    font-family: inherit !important;
    font-size: .9rem !important;
    font-weight: 700 !important;
    line-height: 1.2 !important;
    text-decoration: none !important;
    transition: background .22s ease, color .22s ease, border-color .22s ease, box-shadow .22s ease, transform .22s ease !important;
}
.btn-back i, .btn-back-dashboard i {
    color: #ffffff !important;
    transition: transform .22s ease, color .22s ease !important;
}
.btn-back:hover, .btn-back:focus-visible,
.btn-back-dashboard:hover, .btn-back-dashboard:focus-visible {
    background: linear-gradient(115deg, #2446c8 0%, #245fd1 55%, #087fca 100%) !important;
    color: #ffffff !important;
    border-color: #1d4ed8 !important;
    box-shadow: 0 9px 22px rgba(29, 78, 216, .40), inset 0 1px 0 rgba(255,255,255,.18) !important;
    transform: translateY(-2px) !important;
    outline: 3px solid rgba(59, 130, 246, .24) !important;
    outline-offset: 2px !important;
}
.btn-back:hover i, .btn-back:focus-visible i,
.btn-back-dashboard:hover i, .btn-back-dashboard:focus-visible i {
    color: #ffffff !important;
    transform: translateX(-3px) !important;
}
.btn-back:active, .btn-back-dashboard:active { transform: translateY(0) !important; }
@media (max-width: 576px) {
    .btn-back, .btn-back-dashboard { min-height: 42px !important; padding: .62rem 1.05rem !important; font-size: .84rem !important; }
}


/* MONIKA: tombol Keluar seragam pada seluruh menu */
a.btn-logout-merah,
button.btn-logout-merah {
  background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%) !important;
  color: #ffffff !important;
  border: 1px solid #b91c1c !important;
  box-shadow: 0 7px 18px rgba(220, 38, 38, .24) !important;
  font-weight: 700 !important;
  transition: background .2s ease, box-shadow .2s ease, transform .2s ease !important;
}
a.btn-logout-merah:hover,
button.btn-logout-merah:hover {
  background: linear-gradient(135deg, #dc2626 0%, #b91c1c 100%) !important;
  color: #ffffff !important;
  border-color: #991b1b !important;
  box-shadow: 0 10px 22px rgba(220, 38, 38, .32) !important;
  transform: translateY(-1px);
}
a.btn-logout-merah:focus-visible,
button.btn-logout-merah:focus-visible {
  outline: 3px solid rgba(248, 113, 113, .45) !important;
  outline-offset: 3px;
}
a.btn-logout-merah:active,
button.btn-logout-merah:active {
  transform: translateY(0);
}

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
<style id="monika-lampiran-table-fix">
/* Perbaikan responsif tabel Lampiran agar tidak terpotong (tanpa mengubah PHP/HTML/JS) */
.scroll-area {
    max-height: none !important;
    height: auto !important;
    overflow-x: auto !important;
    overflow-y: visible !important;
    -webkit-overflow-scrolling: touch;
}

/* Laptop / tablet landscape (col-lg-8 mulai menyempit) */
@media (max-width: 1199.98px) {
    .scroll-area .table {
        width: 100% !important;
        min-width: 0 !important;
        table-layout: fixed;
    }
    .scroll-area .table > thead > tr > th,
    .scroll-area .table > tbody > tr > td {
        padding: .65rem .5rem;
    }
    .scroll-area .table > thead > tr > th:nth-child(1) { width: 41%; }
    .scroll-area .table > thead > tr > th:nth-child(2) { width: 13%; }
    .scroll-area .table > thead > tr > th:nth-child(3) { width: 21%; }
    .scroll-area .table > thead > tr > th:nth-child(4) { width: 25%; }
    .scroll-area .nama-dokumen {
        min-width: 0 !important;
        max-width: none !important;
        overflow-wrap: break-word;
    }
    .scroll-area .aksi-kartu {
        min-width: 0 !important;
    }
    .scroll-area .actions {
        gap: 5px;
    }
    .scroll-area .chip {
        max-width: 100%;
    }
}

/* Tablet portrait & HP landscape (500px - 767px): Edit & Hapus berdampingan */
@media (max-width: 767.98px) {
    .scroll-area .table > thead > tr > th {
        font-size: .64rem;
        letter-spacing: .03em;
        padding: .6rem .35rem;
    }
    .scroll-area .table > thead > tr > th.ps-3,
    .scroll-area .table > tbody > tr > td.ps-3 {
        padding-left: .6rem !important;
    }
    .scroll-area .table > thead > tr > th:last-child,
    .scroll-area .table > tbody > tr > td:last-child {
        padding-right: .55rem !important;
    }
    .scroll-area .table > tbody > tr > td {
        padding: .65rem .35rem;
        font-size: .78rem;
    }
    .scroll-area .table > thead > tr > th:nth-child(1) { width: 40%; }
    .scroll-area .table > thead > tr > th:nth-child(2) { width: 13%; }
    .scroll-area .table > thead > tr > th:nth-child(3) { width: 21%; }
    .scroll-area .table > thead > tr > th:nth-child(4) { width: 26%; }
    .scroll-area .nama-dokumen .judul {
        font-size: .8rem;
        line-height: 1.35;
    }
    .scroll-area .nama-dokumen .desc {
        font-size: .72rem;
        line-height: 1.4;
    }
    .scroll-area .nama-dokumen .nama-file {
        font-size: .68rem;
        overflow-wrap: anywhere;
    }
    .scroll-area .chip {
        padding: 3px 7px;
        font-size: .63rem;
        gap: 3px;
    }
    .scroll-area .btn-edit,
    .scroll-area .btn-del {
        padding: 4px 8px;
        font-size: .68rem;
    }
    .scroll-area .btn-edit i,
    .scroll-area .btn-del i {
        margin-right: 3px !important;
    }
}

/* HP sempit (< 500px): keempat kolom tetap terlihat utuh tanpa terpotong */
@media (max-width: 499.98px) {
    section[aria-labelledby="judulDaftar"] .glass-card {
        padding: 14px 10px !important;
    }
    .scroll-area .table > thead > tr > th {
        font-size: .52rem;
        letter-spacing: .01em;
        padding: .55rem .15rem;
    }
    .scroll-area .table > thead > tr > th:nth-child(1) {
        white-space: normal;
        line-height: 1.25;
    }
    .scroll-area .table > thead > tr > th.ps-3,
    .scroll-area .table > tbody > tr > td.ps-3 {
        padding-left: .45rem !important;
    }
    .scroll-area .table > thead > tr > th:last-child,
    .scroll-area .table > tbody > tr > td:last-child {
        padding-right: .45rem !important;
    }
    .scroll-area .table > tbody > tr > td {
        padding: .6rem .2rem;
        font-size: .7rem;
    }
    .scroll-area .table > tbody > tr > td:nth-child(3) {
        padding-left: .12rem;
        padding-right: .12rem;
    }
    .scroll-area .table > thead > tr > th:nth-child(1) { width: 38%; }
    .scroll-area .table > thead > tr > th:nth-child(2) { width: 15%; }
    .scroll-area .table > thead > tr > th:nth-child(3) { width: 24%; }
    .scroll-area .table > thead > tr > th:nth-child(4) { width: 23%; }
    .scroll-area .nama-dokumen .judul {
        font-size: .74rem;
        line-height: 1.3;
    }
    .scroll-area .nama-dokumen .desc {
        font-size: .65rem;
        line-height: 1.35;
    }
    .scroll-area .nama-dokumen .nama-file {
        font-size: .62rem;
        line-height: 1.3;
    }
    .scroll-area .hint {
        font-size: .62rem;
    }
    .scroll-area .chip {
        padding: 3px 3px;
        font-size: .52rem;
        gap: 2px;
        line-height: 1.2;
        white-space: normal;
        overflow-wrap: break-word;
        text-align: center;
    }
    .scroll-area .actions {
        flex-direction: column;
        align-items: stretch;
        gap: 4px;
    }
    .scroll-area .actions .js-hapus-form {
        width: 100%;
    }
    .scroll-area .actions .btn-edit,
    .scroll-area .actions .btn-del {
        width: 100%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 4px 4px;
        font-size: .62rem;
        line-height: 1.2;
        white-space: nowrap;
    }
    .scroll-area .actions .btn-edit i,
    .scroll-area .actions .btn-del i {
        margin-right: 2px !important;
    }
}
</style>
</head>
<body>
<nav class="navbar navbar-admin sticky-top py-3 mb-4">
    <div class="container-fluid px-3 px-md-5 d-flex justify-content-between align-items-center gap-2">
        <a class="navbar-brand fw-bold fs-4 d-flex align-items-center gap-2 m-0" href="dashboard.php">
            <span class="rounded-3 p-2 text-white d-flex align-items-center justify-content-center shadow-sm"
                  style="background:var(--grad);width:38px;height:38px;flex-shrink:0">
                <i class="bi bi-shield-lock-fill fs-6"></i>
            </span>
            <span class="brand-text">Admin Portal</span>
        </a>
        <div class="d-flex align-items-center gap-2 gap-md-3">
            <button type="button" class="theme-btn" id="themeToggle" aria-label="Ganti tema">
                <i class="bi bi-moon-stars-fill"></i><i class="bi bi-sun-fill"></i>
            </button>
            <div class="user-chip d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill shadow-sm">
                <i class="bi bi-person-circle fs-5" style="color:var(--primary)"></i>
                <span class="fw-semibold small"><?= lampiran_h($_SESSION['nama_lengkap'] ?? 'Admin') ?></span>
            </div>
            <a href="logout.php" class="btn btn-executive btn-logout-merah px-3 py-2 small">
                <i class="bi bi-box-arrow-right me-1"></i> Keluar
            </a>
        </div>
    </div>
</nav>

<main class="container-fluid dashboard-content-inset mb-5">
    <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-3 dashboard-back-area">
        <a href="dashboard.php" class="btn btn-executive btn-back shadow-sm">
            <i class="bi bi-arrow-left-circle-fill me-2" style="color:var(--primary)"></i>
            Kembali ke Dashboard
        </a>
        <a href="../index.php#lampiran" target="_blank" rel="noopener" class="btn btn-executive btn-back shadow-sm">
            <i class="bi bi-box-arrow-up-right me-2" style="color:var(--primary)"></i>
            Lihat Halaman Pemohon
        </a>
    </div>

    <noscript>
        <?php if ($errMsg): ?><div class="alert alert-danger" role="alert"><?= lampiran_h($errMsg) ?></div><?php endif; ?>
        <?php if ($okMsg): ?><div class="alert alert-success" role="status"><?= lampiran_h($okMsg) ?></div><?php endif; ?>
    </noscript>

    <div class="row g-4">
        <!-- Daftar dokumen di sebelah kanan; formulir berada di sebelah kiri. -->
        <section class="col-lg-8 order-2" aria-labelledby="judulDaftar">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h1 id="judulDaftar" class="h4 fw-bold ink mb-1">
                            <i class="bi bi-folder2-open me-2" style="color:var(--primary)"></i>Kelola Dokumen Lampiran
                        </h1>
                        <p class="soft small mb-0">Tambah, edit, urutkan, tampilkan/sembunyikan, dan hapus kartu Lampiran. Setiap tiga kartu otomatis menjadi satu baris di layar besar.</p>
                    </div>
                    <span class="chip chip-master" id="jumlahDokumen"><?= count($rows) ?> dokumen</span>
                </div>

                <div class="mb-3">
                    <label for="cariLampiran" class="visually-hidden">Cari dokumen lampiran</label>
                    <input type="search" id="cariLampiran" class="form-control"
                           placeholder="Cari judul atau nama file lampiran..."
                           style="max-width:420px" autocomplete="off">
                </div>

                <div class="scroll-area rounded-4 border" style="border-color:var(--border)!important">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Dokumen Lampiran</th>
                                <th class="text-center">Urutan</th>
                                <th class="text-center">Status</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="tabelLampiran">
                            <?php foreach ($rows as $d): ?>
                                <tr class="baris-lampiran" data-search="<?= lampiran_h(mb_strtolower(($d['judul'] ?? '').' '.($d['nama_asli'] ?? '').' '.($d['keterangan'] ?? ''), 'UTF-8')) ?>">
                                    <td class="ps-3">
                                        <div class="nama-dokumen">
                                            <div class="judul ink mb-1"><?= lampiran_h($d['judul']) ?></div>
                                            <div class="desc mb-1"><?= lampiran_h($d['keterangan']) ?></div>
                                            <div class="hint nama-file"><i class="bi bi-file-earmark me-1"></i><?= lampiran_h($d['nama_asli'] ?: basename($d['file_path'])) ?></div>
                                        </div>
                                    </td>
                                    <td class="text-center soft fw-semibold">
                                        <?= (int)$d['urutan'] ?>
                                        <div class="hint"><?= strtoupper(lampiran_h($d['jenis'])) ?></div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ((int)$d['aktif']): ?>
                                            <span class="chip chip-aktif"><i class="bi bi-check-circle-fill"></i>Ditampilkan</span>
                                        <?php else: ?>
                                            <span class="chip chip-nonaktif"><i class="bi bi-eye-slash-fill"></i>Disembunyikan</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center aksi-kartu">
                                        <div class="actions">
                                            <a href="lampiran.php?edit=<?= (int)$d['id'] ?>" class="btn btn-edit">
                                                <i class="bi bi-pencil me-1"></i>Edit
                                            </a>
                                            <form method="post" class="m-0 js-hapus-form" data-judul="<?= lampiran_h($d['judul']) ?>">
                                                <input type="hidden" name="csrf" value="<?= lampiran_h($_SESSION['lampiran_csrf']) ?>">
                                                <input type="hidden" name="aksi" value="hapus">
                                                <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                                <button class="btn btn-del js-hapus-trigger" type="button"><i class="bi bi-trash3 me-1"></i>Hapus</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$rows): ?>
                                <tr><td colspan="4" class="soft text-center py-4">Belum ada lampiran. Gunakan formulir di sebelah kiri untuk menambah.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <p id="pesanKosongCari" class="soft text-center py-3 mb-0 search-empty">Tidak ada dokumen yang cocok dengan pencarian.</p>
            </div>
        </section>

        <!-- Form di sebelah kiri; proses PHP tetap sama. -->
        <section class="col-lg-4 order-1" aria-labelledby="judulForm">
            <div class="glass-card p-3 p-md-4 mb-4">
                <h2 id="judulForm" class="h6 fw-bold ink mb-3">
                    <i class="bi bi-<?= $edit ? 'pencil-square' : 'plus-circle-fill' ?> me-2" style="color:var(--primary)"></i>
                    <?= $edit ? 'Edit Lampiran' : 'Tambah Lampiran Baru' ?>
                </h2>
                <form action="lampiran.php" method="post" enctype="multipart/form-data" id="formLampiran" novalidate>
                    <input type="hidden" name="csrf" value="<?= lampiran_h($_SESSION['lampiran_csrf']) ?>">
                    <input type="hidden" name="aksi" value="simpan">
                    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
                    <div class="mb-3">
                        <label for="judul" class="form-label">Judul Lampiran *</label>
                        <input type="text" class="form-control" id="judul" name="judul" maxlength="180" required
                               value="<?= lampiran_h($edit['judul'] ?? '') ?>" placeholder="Contoh: Panduan Permohonan eICV">
                    </div>
                    <div class="mb-3">
                        <label for="keterangan" class="form-label">Keterangan</label>
                        <textarea class="form-control" rows="3" id="keterangan" name="keterangan" maxlength="2000"
                                  placeholder="Penjelasan singkat untuk pemohon"><?= lampiran_h($edit['keterangan'] ?? '') ?></textarea>
                    </div>
                    <div class="row">
                        <div class="col-sm-6 col-lg-12 col-xl-6 mb-3">
                            <label for="urutan" class="form-label">Nomor Urutan</label>
                            <input class="form-control" type="number" name="urutan" id="urutan"
                                   value="<?= (int)($edit['urutan'] ?? (count($rows) + 1)) ?>" min="-99999" max="99999">
                        </div>
                        <div class="col-sm-6 col-lg-12 col-xl-6 mb-3 d-flex align-items-end">
                            <label class="form-check mb-2">
                                <input type="checkbox" class="form-check-input" name="aktif" value="1"
                                       <?= !isset($edit) || (int)$edit['aktif'] ? 'checked' : '' ?>>
                                <span class="form-check-label fw-semibold">Tampilkan di beranda</span>
                            </label>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="dokumen" class="form-label">File Lampiran <?= $edit ? '(opsional jika tidak diganti)' : '*' ?></label>
                        <input class="form-control" type="file" id="dokumen" name="dokumen" accept=".pdf,.docx,.jpg,.jpeg,.png"
                               <?= $edit ? '' : 'required' ?>>
                        <div class="hint mt-1">PDF / Word DOCX / JPG / PNG • maksimal 10 MB per file.</div>
                        <?php if ($edit): ?>
                            <div class="hint mt-1">Saat ini: <?= lampiran_h($edit['nama_asli'] ?: basename($edit['file_path'])) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="mb-3">
                        <label for="pratinjau" class="form-label">PDF Pratinjau untuk Word</label>
                        <input type="file" name="pratinjau" id="pratinjau" class="form-control" accept=".pdf">
                        <div class="hint mt-1">File Word (.docx) memerlukan PDF pratinjau terpisah agar tombol Lihat dapat digunakan.</div>
                    </div>
                    <div class="upload-note mb-3">
                        <i class="bi bi-shield-check me-1"></i> Perubahan hanya berlaku pada Lampiran. Data permohonan tidak diubah.
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-executive btn-main" type="submit">
                            <i class="bi bi-floppy me-1"></i><?= $edit ? 'Simpan Perubahan' : 'Tambah Lampiran' ?>
                        </button>
                        <?php if ($edit): ?>
                            <a href="lampiran.php" class="btn btn-executive btn-back">Batal Edit</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <div class="glass-card p-3 p-md-4">
                <h3 class="h6 fw-bold ink mb-2"><i class="bi bi-info-circle-fill me-2" style="color:var(--primary)"></i>Informasi Lampiran</h3>
                <p class="soft small mb-0">Dokumen yang diaktifkan akan muncul pada halaman pemohon. Mengubah lampiran tidak menghapus riwayat permohonan yang sudah masuk.</p>
            </div>
        </section>
    </div>
</main>

<!-- Container Notifikasi Tengah Atas (Sama dengan Foto 2) -->
<div class="notif-wrap" id="notifWrap" aria-live="polite"></div>

<dialog id="modalHapusLampiran" class="monika-confirm" aria-labelledby="judulHapusLampiran" aria-describedby="pesanHapusLampiran">
    <div class="confirm-body">
        <div class="confirm-symbol" aria-hidden="true">!</div>
        <h2 id="judulHapusLampiran" class="confirm-title">Hapus 1 lampiran?</h2>
        <p class="confirm-desc" id="pesanHapusLampiran"></p>
        <div class="confirm-buttons">
            <button type="button" id="batalkanHapus">Batal</button>
            <button type="button" id="konfirmasiHapus"><i class="bi bi-trash3 me-1" aria-hidden="true"></i> Ya, Hapus</button>
        </div>
    </div>
</dialog>
<script>
    // Hanya UI, tidak mengubah proses unggah atau penyimpanan lampiran.
    document.getElementById('themeToggle').addEventListener('click', function () {
        const root = document.documentElement;
        const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        root.setAttribute('data-bs-theme', next);
        try { localStorage.setItem('eicv-theme', next); } catch (e) {}
    });
    document.getElementById('cariLampiran').addEventListener('input', function () {
        const kw = this.value.trim().toLocaleLowerCase('id');
        let visible = 0;
        document.querySelectorAll('#tabelLampiran .baris-lampiran').forEach(function (row) {
            const match = row.dataset.search.toLocaleLowerCase('id').includes(kw);
            row.hidden = !match;
            if (match) visible++;
        });
        document.getElementById('jumlahDokumen').textContent = visible + ' dokumen';
        document.getElementById('pesanKosongCari').classList.toggle('show', visible === 0 && kw !== '');
    });

    // Notifikasi tengah atas (persis seperti Foto 2 / admin/laporan.php & admin/kelola_klinik.php)
    const feedbackServer = <?= json_encode(['error' => $errMsg, 'success' => $okMsg], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function notif(tipe, judul, sub, ms) {
        ms = ms || 3600;
        const ikon = {
            hapus: 'bi-trash3-fill',
            baru: 'bi-check-lg',
            warning: 'bi-exclamation-triangle-fill',
            info: 'bi-check-lg'
        }[tipe] || 'bi-info-lg';

        const wrap = document.getElementById('notifWrap');
        const n = document.createElement('div');
        n.className = 'notif notif-' + tipe;
        n.style.setProperty('--dur', ms + 'ms');
        n.innerHTML =
            '<div class="notif-ico"><i class="bi ' + ikon + '"></i></div>' +
            '<div><b>' + esc(judul) + '</b>' + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</div>' +
            '<span class="notif-bar"></span>';
        wrap.appendChild(n);
        requestAnimationFrame(() => requestAnimationFrame(() => n.classList.add('tampil')));
        setTimeout(() => {
            n.classList.remove('tampil');
            setTimeout(() => n.remove(), 350);
        }, ms);
    }

    if (feedbackServer.error) {
        notif('hapus', 'Terjadi Kesalahan', feedbackServer.error, 4500);
    } else if (feedbackServer.success) {
        const isHapus = /dihapus/i.test(feedbackServer.success);
        notif(isHapus ? 'hapus' : 'baru', isHapus ? 'Lampiran dihapus' : 'Berhasil!', feedbackServer.success, 3600);
    }

    // Validasi sebelum dikirim: tunjukkan kolom kosong dan gulir otomatis ke sana.
    const formLampiran = document.getElementById('formLampiran');
    function clearInvalid(el) {
        el.classList.remove('input-error');
        const note = el.nextElementSibling;
        if (note && note.classList.contains('field-alert')) note.remove();
    }
    function alertField(el, message) {
        formLampiran.querySelectorAll('.input-error').forEach(clearInvalid);
        el.classList.add('input-error');
        const note = document.createElement('div');
        note.className = 'field-alert'; note.setAttribute('role', 'status'); note.textContent = message;
        el.insertAdjacentElement('afterend', note);
        el.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' });
        try { el.focus({preventScroll:true}); } catch (_) { el.focus(); }
        notif('warning', 'Periksa Isian', message, 4000);
    }
    formLampiran.querySelectorAll('input,textarea').forEach(el => {
        el.addEventListener('input', () => clearInvalid(el));
        el.addEventListener('change', () => clearInvalid(el));
    });
    formLampiran.addEventListener('submit', function (event) {
        const judul = document.getElementById('judul');
        const urutan = document.getElementById('urutan');
        const dokumen = document.getElementById('dokumen');
        const pratinjau = document.getElementById('pratinjau');
        const isEdit = Number(formLampiran.querySelector('[name="id"]').value) > 0;
        const docFile = dokumen.files[0] || null;
        const pdfFile = pratinjau.files[0] || null;
        const max = 10 * 1024 * 1024;
        let invalid = null, message = '';
        const ext = file => file ? (file.name.split('.').pop() || '').toLowerCase() : '';
        if (!judul.value.trim()) { invalid = judul; message = 'Judul Lampiran wajib diisi sebelum menyimpan.'; }
        else if (!urutan.checkValidity()) { invalid = urutan; message = 'Nomor urutan harus berada antara -99999 dan 99999.'; }
        else if (!isEdit && !docFile) { invalid = dokumen; message = 'Silakan pilih file Lampiran terlebih dahulu.'; }
        else if (docFile && !['pdf','docx','jpg','jpeg','png'].includes(ext(docFile))) {
            invalid = dokumen; message = 'Format file harus PDF, Word (.docx), JPG, atau PNG.';
        }
        else if (docFile && (docFile.size === 0 || docFile.size > max)) {
            invalid = dokumen; message = 'Ukuran file Lampiran harus lebih dari 0 dan maksimal 10 MB.';
        }
        else if (pdfFile && ext(pdfFile) !== 'pdf') {
            invalid = pratinjau; message = 'File pratinjau harus berformat PDF.';
        }
        else if (pdfFile && (pdfFile.size === 0 || pdfFile.size > max)) {
            invalid = pratinjau; message = 'Ukuran PDF pratinjau maksimal 10 MB.';
        }
        else if (docFile && ext(docFile) === 'docx' && !pdfFile) {
            invalid = pratinjau; message = 'File Word memerlukan PDF pratinjau terpisah (Tahap 2 dibatalkan).';
        }
        else if (docFile && ext(docFile) !== 'docx' && pdfFile) {
            invalid = pratinjau; message = 'PDF pratinjau hanya digunakan untuk dokumen Word.';
        }
        if (invalid) { event.preventDefault(); alertField(invalid, message); }
    });

    // Popup hapus mengikuti gaya konfirmasi Kelola Klinik; tanpa dialog browser.
    const hapusDialog = document.getElementById('modalHapusLampiran');
    const teksHapus = document.getElementById('pesanHapusLampiran');
    let formYangDihapus = null;
    document.querySelectorAll('.js-hapus-trigger').forEach(btn => btn.addEventListener('click', () => {
        formYangDihapus = btn.closest('.js-hapus-form');
        const judul = formYangDihapus?.dataset.judul || 'lampiran ini';
        teksHapus.replaceChildren();
        const strong = document.createElement('strong'); strong.textContent = judul;
        teksHapus.append(document.createTextNode('Lampiran '), strong, document.createTextNode(' akan dihapus permanen dari daftar lampiran.'));
        teksHapus.append(document.createElement('br'));
        const small = document.createElement('span');
        small.style.fontSize = '.85rem'; small.textContent = 'Data permohonan yang sudah masuk tidak ikut terhapus.';
        teksHapus.append(small);
        if (typeof hapusDialog.showModal === 'function') hapusDialog.showModal();
        else if (confirm('Hapus lampiran: ' + judul + '?')) formYangDihapus?.submit();
    }));
    // Klik pada backdrop (bagian gelap di luar kotak dialog) = Batal.
    hapusDialog.addEventListener('click', (event) => {
        if (event.target !== hapusDialog) return;
        const rect = hapusDialog.getBoundingClientRect();
        const klikDiLuar = event.clientX < rect.left || event.clientX > rect.right
            || event.clientY < rect.top || event.clientY > rect.bottom;
        if (klikDiLuar) hapusDialog.close();
    });
    document.getElementById('batalkanHapus').addEventListener('click', () => { hapusDialog.close(); formYangDihapus = null; });
    document.getElementById('konfirmasiHapus').addEventListener('click', function () {
        if (!formYangDihapus) return;
        this.disabled = true; // hindari permintaan hapus ganda
        formYangDihapus.submit();
    });
    hapusDialog.addEventListener('close', () => { formYangDihapus = null; document.getElementById('konfirmasiHapus').disabled = false; });
</script>

<script src="../assets/js/monika-theme-sync.js?v=2"></script>
</body>
</html>