<?php
// admin/laporan.php
// Halaman Rekap / Laporan: filter harian, bulanan, tahunan, custom + export Excel/PDF + hapus satuan & massal.
session_start();
date_default_timezone_set('Asia/Makassar');
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin', 'petugas', 'arsiparis']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !monika_is_admin()) {
    // Semua aksi POST pada halaman laporan adalah aksi penghapusan; Petugas hanya boleh melihat dan mengekspor.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code(403);
    echo json_encode(['ok' => false, 'pesan' => 'Akses ditolak. Hanya Admin yang dapat menghapus permohonan.'], JSON_UNESCAPED_UNICODE);
    exit();
}

if (!isset($_SESSION['admin_logged_in'])) {
    if (isset($_GET['ajax']) || $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'pesan' => 'Sesi login berakhir. Silakan muat ulang halaman.'], JSON_UNESCAPED_UNICODE);
        exit();
    }
    header("Location: login.php");
    exit();
}
if (empty($_SESSION['csrf_laporan'])) $_SESSION['csrf_laporan'] = bin2hex(random_bytes(32));

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/** Menyamakan label status untuk tampilan laporan dan hasil ekspor. */
function monika_label_status($status) {
    $status = strtolower(trim((string)$status));
    $status = preg_replace('/\s+/', ' ', $status);
    if (in_array($status, ['menunggu', 'pending', 'waiting'], true)) return 'Menunggu';
    if (in_array($status, ['diproses', 'proses', 'processing', 'in progress'], true)) return 'Diproses';
    if (in_array($status, ['ditolak', 'tolak', 'rejected', 'reject'], true)) return 'Ditolak';
    if (in_array($status, ['selesai', 'complete', 'completed', 'done'], true)) return 'Selesai';
    // Status kosong/tidak dikenal jangan dianggap selesai.
    return 'Menunggu';
}
$nama_admin = $_SESSION['nama_lengkap'] ?? 'Admin';

$nama_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April', '05' => 'Mei', '06' => 'Juni',
    '07' => 'Juli', '08' => 'Agustus', '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];
function tgl_indo($tanggal, $nama_bulan) {
    if (!$tanggal || $tanggal === '0000-00-00' || $tanggal === '0000-00-00 00:00:00') return '-';
    $ts = strtotime($tanggal);
    if (!$ts) return '-';
    return date('d', $ts) . ' ' . ($nama_bulan[date('m', $ts)] ?? '') . ' ' . date('Y', $ts);
}

// Menyusun kondisi SQL dari filter (harian / bulanan / tahunan / custom / semua) + klinik
function susun_filter($conn, array $g, array $nama_bulan) {
    $mode = (string)($g['mode'] ?? 'semua');
    if (!in_array($mode, ['semua', 'harian', 'bulanan', 'tahunan', 'custom'], true)) $mode = 'semua';
    $kl = isset($g['klinik']) ? trim((string)$g['klinik']) : '';
    $tgl_ok = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false; };
    $w = ['1=1']; $label = 'SEMUA PERIODE'; $err = null;
    if ($mode === 'harian') {
        $t = (string)($g['tanggal'] ?? '');
        if (!$tgl_ok($t)) $err = 'Tanggal tidak valid.';
        else {
            $w[] = "DATE(tanggal_permohonan) = '" . mysqli_real_escape_string($conn, $t) . "'";
            $label = 'TANGGAL: ' . mb_strtoupper(tgl_indo($t, $nama_bulan), 'UTF-8');
        }
    } elseif ($mode === 'bulanan') {
        $b = (int)($g['bulan'] ?? 0); $y = (int)($g['tahun'] ?? 0);
        if ($b < 1 || $b > 12 || $y < 2000 || $y > 2100) $err = 'Bulan atau tahun tidak valid.';
        else {
            $w[] = "MONTH(tanggal_permohonan) = $b AND YEAR(tanggal_permohonan) = $y";
            $label = 'BULAN: ' . mb_strtoupper($nama_bulan[sprintf('%02d', $b)], 'UTF-8') . ' ' . $y;
        }
    } elseif ($mode === 'tahunan') {
        $y = (int)($g['tahun'] ?? 0);
        if ($y < 2000 || $y > 2100) $err = 'Tahun tidak valid.';
        else { $w[] = "YEAR(tanggal_permohonan) = $y"; $label = 'TAHUN: ' . $y; }
    } elseif ($mode === 'custom') {
        $d1 = (string)($g['dari'] ?? ''); $d2 = (string)($g['sampai'] ?? '');
        if (!$tgl_ok($d1) || !$tgl_ok($d2)) $err = 'Isi tanggal awal dan tanggal akhir dengan benar.';
        else {
            if ($d1 > $d2) { $tmp = $d1; $d1 = $d2; $d2 = $tmp; }
            $w[] = "DATE(tanggal_permohonan) BETWEEN '" . mysqli_real_escape_string($conn, $d1) . "' AND '" . mysqli_real_escape_string($conn, $d2) . "'";
            $label = 'PERIODE: ' . mb_strtoupper(tgl_indo($d1, $nama_bulan), 'UTF-8') . ' - ' . mb_strtoupper(tgl_indo($d2, $nama_bulan), 'UTF-8');
        }
    }
    if ($kl !== '') {
        $w[] = "nama_klinik = '" . mysqli_real_escape_string($conn, $kl) . "'";
        $label .= ' | ' . mb_strtoupper($kl, 'UTF-8');
    } else {
        $label .= ' | SEMUA KLINIK';
    }
    return ['where' => implode(' AND ', $w), 'label' => $label, 'err' => $err];
}

function pastikan_tabel_riwayat($conn) {
    return mysqli_query($conn, "CREATE TABLE IF NOT EXISTS riwayat_aktivitas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        waktu DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        aktor VARCHAR(100) NOT NULL DEFAULT 'Admin',
        akun VARCHAR(100) NULL,
        aksi VARCHAR(20) NOT NULL,
        id_permohonan INT NULL,
        kode_tracking VARCHAR(50) NULL,
        klinik VARCHAR(200) NULL,
        detail VARCHAR(255) NULL,
        INDEX (waktu), INDEX (aksi)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") !== false;
}

function ambil_aktor_admin() {
    // Nama pada riwayat selalu mengikuti identitas akun yang login.
    $aktor = trim(preg_replace('/\s+/u', ' ', (string)($_SESSION['nama_lengkap'] ?? 'Admin')));
    return mb_substr($aktor !== '' ? $aktor : 'Admin', 0, 100);
}

function hapus_lampiran_permohonan(array $row) {
    $hapus_file = function ($folder, $nama) {
        $nama = basename((string)$nama);
        if ($nama === '' || $nama === '.' || $nama === '..') return;
        $path = __DIR__ . '/../uploads/' . $folder . '/' . $nama;
        if (is_file($path)) @unlink($path);
    };
    $hapus_file('dokumen_syarat', $row['file_syarat'] ?? '');
    $hapus_file('dokumen_terbitan', $row['file_terbitan'] ?? '');
    $hapus_file('dokumen_billing', $row['file_billing'] ?? '');
    $hapus_file('dokumen_sbbk', $row['file_sbbk'] ?? '');
}

// ==========================================
// HAPUS SATU LAPORAN (PER BARIS)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'hapus_satu') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $balas = function ($ok, $pesan, $extra = []) {
        echo json_encode(array_merge(['ok' => $ok, 'pesan' => $pesan], $extra), JSON_UNESCAPED_UNICODE);
        exit();
    };

    if (!hash_equals((string)$_SESSION['csrf_laporan'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        $balas(false, 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) $balas(false, 'ID laporan tidak valid.');

    $rs = mysqli_query($conn, "SELECT * FROM permohonan WHERE id_permohonan = $id LIMIT 1");
    if (!$rs || mysqli_num_rows($rs) === 0) {
        $balas(false, 'Data laporan tidak ditemukan atau sudah terhapus.');
    }
    $row = mysqli_fetch_assoc($rs);

    // Cek kunci jika sedang diproses admin lain
    $ses = trim((string)($row['session_lock'] ?? ''));
    $wkt = (string)($row['waktu_lock'] ?? '');
    if ($ses !== '' && $ses !== session_id() && $wkt !== '' && strtotime($wkt) && time() - strtotime($wkt) < 180) {
        $oleh = trim((string)($row['sedang_diproses_oleh'] ?? 'admin lain'));
        $balas(false, "Laporan ini sedang diproses oleh $oleh sehingga belum dapat dihapus.");
    }

    $del = mysqli_prepare($conn, "DELETE FROM permohonan WHERE id_permohonan = ? LIMIT 1");
    if (!$del) $balas(false, 'Gagal menyiapkan proses penghapusan.');

    mysqli_stmt_bind_param($del, 'i', $id);
    if (mysqli_stmt_execute($del) && mysqli_stmt_affected_rows($del) > 0) {
        mysqli_stmt_close($del);
        hapus_lampiran_permohonan($row);

        if (pastikan_tabel_riwayat($conn)) {
            $aktor  = ambil_aktor_admin();
            $akun   = (string)($_SESSION['admin_username'] ?? '');
            $kode   = (string)($row['kode_tracking'] ?? '');
            $klinik = (string)($row['nama_klinik'] ?? '');
            $detail = 'Dihapus satuan dari Rekap / Laporan. Status saat dihapus: ' . (string)($row['status_permohonan'] ?? '-');
            $lg = mysqli_prepare($conn, "INSERT INTO riwayat_aktivitas (aktor, akun, aksi, id_permohonan, kode_tracking, klinik, detail) VALUES (?,?,'hapus',?,?,?,?)");
            if ($lg) {
                mysqli_stmt_bind_param($lg, 'ssisss', $aktor, $akun, $id, $kode, $klinik, $detail);
                @mysqli_stmt_execute($lg);
                mysqli_stmt_close($lg);
            }
        }

        $kodeInfo = (string)($row['kode_tracking'] ?? 'Laporan');
        $balas(true, "$kodeInfo berhasil dihapus permanen.");
    } else {
        mysqli_stmt_close($del);
        $balas(false, 'Gagal menghapus data laporan dari database.');
    }
}

// ==========================================
// HAPUS SEMUA DATA SESUAI FILTER LAPORAN
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'hapus_semua') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $balas = function ($ok, $pesan, $extra = []) {
        echo json_encode(array_merge(['ok' => $ok, 'pesan' => $pesan], $extra), JSON_UNESCAPED_UNICODE);
        exit();
    };
    if (!hash_equals((string)$_SESSION['csrf_laporan'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        $balas(false, 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $f = susun_filter($conn, $_POST, $nama_bulan);
    if ($f['err']) $balas(false, $f['err']);

    $riwayat_ok = pastikan_tabel_riwayat($conn);
    $aktor = ambil_aktor_admin();
    $akun  = (string)($_SESSION['admin_username'] ?? '');

    $rs = mysqli_query($conn, "SELECT * FROM permohonan WHERE " . $f['where'] . " ORDER BY id_permohonan DESC");
    if (!$rs) $balas(false, 'Gagal membaca data yang akan dihapus.');

    $del = mysqli_prepare($conn, "DELETE FROM permohonan WHERE id_permohonan = ?");
    if (!$del) $balas(false, 'Gagal menyiapkan proses penghapusan.');

    $terhapus = 0; $dilewati = 0; $gagal = 0;
    while ($row = mysqli_fetch_assoc($rs)) {
        $id = (int)$row['id_permohonan'];
        $ses = trim((string)($row['session_lock'] ?? ''));
        $wkt = (string)($row['waktu_lock'] ?? '');
        if ($ses !== '' && $ses !== session_id() && $wkt !== '' && strtotime($wkt) && time() - strtotime($wkt) < 180) {
            $dilewati++;
            continue;
        }

        mysqli_stmt_bind_param($del, 'i', $id);
        if (mysqli_stmt_execute($del) && mysqli_stmt_affected_rows($del) > 0) {
            hapus_lampiran_permohonan($row);
            $terhapus++;
            if ($riwayat_ok) {
                $lg = mysqli_prepare($conn, "INSERT INTO riwayat_aktivitas (aktor, akun, aksi, id_permohonan, kode_tracking, klinik, detail) VALUES (?,?,'hapus',?,?,?,?)");
                if ($lg) {
                    $kode   = (string)($row['kode_tracking'] ?? '');
                    $klinik = (string)($row['nama_klinik'] ?? '');
                    $detail = 'Dihapus dari Rekap / Laporan. Status saat dihapus: ' . (string)($row['status_permohonan'] ?? '-');
                    mysqli_stmt_bind_param($lg, 'ssisss', $aktor, $akun, $id, $kode, $klinik, $detail);
                    if (!mysqli_stmt_execute($lg)) $gagal++;
                    mysqli_stmt_close($lg);
                } else $gagal++;
            }
        } else $gagal++;
    }
    mysqli_stmt_close($del);
    $pesan = $terhapus . ' laporan berhasil dihapus.' .
        ($dilewati ? ' ' . $dilewati . ' data dilewati karena sedang diproses admin lain.' : '') .
        ($gagal ? ' ' . $gagal . ' catatan gagal disimpan.' : '');
    $balas($terhapus > 0 || ($dilewati === 0 && $gagal === 0), $pesan, ['terhapus' => $terhapus, 'dilewati' => $dilewati, 'gagal_log' => $gagal]);
}

// ==========================================
// DATA LAPORAN (JSON)
// ==========================================
if (isset($_GET['ajax']) && $_GET['ajax'] === 'data') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $f = susun_filter($conn, $_GET, $nama_bulan);
    if ($f['err']) { echo json_encode(['ok' => false, 'pesan' => $f['err']], JSON_UNESCAPED_UNICODE); exit(); }
    $batas = 5000;
    $rs = mysqli_query($conn, "SELECT * FROM permohonan WHERE " . $f['where'] . " ORDER BY tanggal_permohonan DESC, id_permohonan DESC LIMIT " . ($batas + 1));
    if (!$rs) { echo json_encode(['ok' => false, 'pesan' => 'Gagal membaca data laporan.'], JSON_UNESCAPED_UNICODE); exit(); }
    $rows = []; $ringkas = ['Menunggu' => 0, 'Diproses' => 0, 'Selesai' => 0, 'Ditolak' => 0]; $terpotong = false;
    while ($r = mysqli_fetch_assoc($rs)) {
        if (count($rows) >= $batas) { $terpotong = true; break; }
        $lbl = monika_label_status($r['status_permohonan'] ?? '');

        $ringkas[$lbl]++;
        $rows[] = [
            'id'      => (int)$r['id_permohonan'],
            'kode'    => (string)($r['kode_tracking'] ?? ''),
            'tgl'     => tgl_indo($r['tanggal_permohonan'] ?? '', $nama_bulan),
            'pemohon' => (string)($r['nama_pemohon'] ?? ''),
            'klinik'  => (string)($r['nama_klinik'] ?? ''),
            'kab'     => (string)($r['nama_kabupaten'] ?? ''),
            'minta'   => (string)($r['jumlah_permintaan'] ?? '0'),
            'status'  => $lbl,
            'alasan'  => $lbl === 'Ditolak' ? trim((string)($r['alasan_ditolak'] ?? '')) : '',
            'pic'     => (string)($r['nama_pic'] ?? ''),
            'tproses' => tgl_indo($r['tanggal_proses'] ?? '', $nama_bulan),
        ];
    }
    echo json_encode(['ok' => true, 'label' => $f['label'], 'ringkas' => $ringkas, 'terpotong' => $terpotong, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==========================================
// EXPORT (Excel / PDF) sesuai filter yang sedang dicari
// ==========================================
$export = $_GET['export'] ?? '';
if ($export === 'excel' || $export === 'pdf') {
    $f = susun_filter($conn, $_GET, $nama_bulan);
    if ($f['err']) { echo e($f['err']); exit(); }
    $result = mysqli_query($conn, "SELECT * FROM permohonan WHERE " . $f['where'] . " ORDER BY tanggal_permohonan DESC, id_permohonan DESC");
    $teks_subtitle = $f['label'];
    $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $f['label']), '_');
    $slug = substr($slug, 0, 80);
}

if ($export === 'excel') {
    $nama_file = 'Laporan_Rekap_EICV_' . $slug . '.xls';
    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"{$nama_file}\"");
    header("Cache-Control: max-age=0");
    header("Pragma: no-cache");
    header("Expires: 0");
    function fmtDate($date) {
        if (empty($date) || $date == '0000-00-00') return '-';
        return date('d-m-Y', strtotime($date));
    }
    $bg_umum   = '#f2f2f2';
    $bg_klinik = '#d9e1f2';
    $bg_eicv   = '#e2efda';
    $bg_faktur = '#fff2cc';
    $bg_admin  = '#fce4d6';
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <!--[if gte mso 9]>
    <xml>
        <x:ExcelWorkbook>
            <x:ExcelWorksheets>
                <x:ExcelWorksheet>
                    <x:Name>Rekap Data</x:Name>
                    <x:WorksheetOptions>
                        <x:DisplayGridlines/>
                    </x:WorksheetOptions>
                </x:ExcelWorksheet>
            </x:ExcelWorksheets>
        </x:ExcelWorkbook>
    </xml>
    <![endif]-->
    <style>
        .title { font-size: 16px; font-weight: bold; text-align: center; color: #000000; font-family: Calibri, sans-serif; }
        .subtitle { font-size: 12px; text-align: center; margin-bottom: 20px; color: #000000; font-family: Calibri, sans-serif; }
        table { border-collapse: collapse; font-family: Calibri, sans-serif; font-size: 11pt; }
        th, td { border: 0.5pt solid #000000; padding: 5px; vertical-align: middle; white-space: nowrap; }
        .text-center { text-align: center; }
        .text-left { text-align: left; }
    </style>
</head>
<body>

<table border="0" cellpadding="0" cellspacing="0" width="100%">
    <tr>
        <td colspan="26" class="title">LAPORAN REKAPITULASI PERMOHONAN DAN PEMBERIAN EICV</td>
    </tr>
    <tr>
        <td colspan="26" class="subtitle"><b><?php echo htmlspecialchars($teks_subtitle); ?></b></td>
    </tr>
</table>

<table border="1" cellspacing="0" cellpadding="4">
    <thead>
        <tr style="color: #000000; text-align: center; font-weight: bold; font-size: 11pt;">
            <th rowspan="2" style="background-color: <?php echo $bg_umum; ?>;">No</th>
            <th rowspan="2" style="background-color: <?php echo $bg_umum; ?>;">Kode Tracking</th>
            <th colspan="6" style="background-color: <?php echo $bg_klinik; ?>;">1. DATA PEMOHON &amp; KLINIK</th>
            <th colspan="3" style="background-color: <?php echo $bg_eicv; ?>;">2. DATA EICV &amp; PERMINTAAN</th>
            <th colspan="10" style="background-color: <?php echo $bg_faktur; ?>;">3. DATA FAKTUR &amp; VAKSIN</th>
            <th colspan="5" style="background-color: <?php echo $bg_admin; ?>;">4. KEPUTUSAN ADMIN</th>
        </tr>
        <tr style="color: #000000; text-align: center; font-weight: bold; font-size: 11pt;">
            <th style="background-color: <?php echo $bg_klinik; ?>;">Tgl Permohonan</th>
            <th style="background-color: <?php echo $bg_klinik; ?>;">Nama Pemohon</th>
            <th style="background-color: <?php echo $bg_klinik; ?>;">Nama Klinik</th>
            <th style="background-color: <?php echo $bg_klinik; ?>;">Kabupaten / Kota</th>
            <th style="background-color: <?php echo $bg_klinik; ?>;">No Izin Penerbitan</th>
            <th style="background-color: <?php echo $bg_klinik; ?>;">Masa Berlaku Izin</th>
            <th style="background-color: <?php echo $bg_eicv; ?>;">Jumlah Stock Akhir</th>
            <th style="background-color: <?php echo $bg_eicv; ?>;">Pemakaian EICV</th>
            <th style="background-color: <?php echo $bg_eicv; ?>;">Jml Permintaan</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Tgl Faktur</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Nama Distributor</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">No Faktur</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Jml Pembelian</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Merek Vaksin</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Batch Vaksin</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Exp Date Vaksin</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Jenis Vaksin</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Jml Vaksin MM</th>
            <th style="background-color: <?php echo $bg_faktur; ?>;">Jml Vaksin Polio</th>
            <th style="background-color: <?php echo $bg_admin; ?>;">Status Permohonan</th>
            <th style="background-color: <?php echo $bg_admin; ?>;">Nama PIC Proses</th>
            <th style="background-color: <?php echo $bg_admin; ?>;">Tgl Diproses</th>
            <th style="background-color: <?php echo $bg_admin; ?>;">Kuota Diberikan</th>
            <th style="background-color: <?php echo $bg_admin; ?>;">Sisa Kuota Faktur</th>
        </tr>
    </thead>
    <tbody>
        <?php 
        $no = 1;
        if($result && mysqli_num_rows($result) > 0) {
            while($row = mysqli_fetch_assoc($result)) { 
                $st = monika_label_status($row['status_permohonan'] ?? '');
                $bg_st = '#ffffff'; $color_st = '#000000';
                if ($st === 'Menunggu') { $bg_st = '#fef3c7'; $color_st = '#92400e'; }
                elseif ($st === 'Diproses') { $bg_st = '#e0f2fe'; $color_st = '#0369a1'; }
                elseif ($st === 'Selesai') { $bg_st = '#d1fae5'; $color_st = '#065f46'; }
                elseif ($st === 'Ditolak') { $bg_st = '#fee2e2'; $color_st = '#991b1b'; }
        ?>
        <tr>
            <td class="text-center" style="background-color: <?php echo $bg_umum; ?>; mso-number-format:'\@';"><?php echo $no++; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_umum; ?>; mso-number-format:'\@';"><b><?php echo htmlspecialchars($row['kode_tracking']); ?></b></td>
            <td class="text-center" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo fmtDate($row['tanggal_permohonan']); ?></td>
            <td class="text-left" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['nama_pemohon']); ?></td>
            <td class="text-left" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['nama_klinik']); ?></td>
            <td class="text-left" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo !empty($row['nama_kabupaten']) ? htmlspecialchars($row['nama_kabupaten']) : '-'; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['no_izin_penerbitan']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_klinik; ?>; mso-number-format:'\@';"><?php echo fmtDate($row['masa_berlaku_izin']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_eicv; ?>; mso-number-format:'0';"><?php echo (int)$row['jumlah_stock_akhir_eicv']; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_eicv; ?>; mso-number-format:'0';"><?php echo (int)$row['jumlah_pemakaian_eicv']; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_eicv; ?>; font-weight: bold; mso-number-format:'0'; color: #000000;"><?php echo (int)$row['jumlah_permintaan']; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo fmtDate($row['tanggal_faktur']); ?></td>
            <td class="text-left" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['nama_distributor']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['no_invoice']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'0';"><?php echo (int)$row['jumlah_pembelian']; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['merek_vaksin']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['batch_vaksin']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo fmtDate($row['exp_date']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'\@';"><?php echo htmlspecialchars($row['jenis_vaksin']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'0';"><?php echo (int)($row['jumlah_vaksin_mm'] ?? 0); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_faktur; ?>; mso-number-format:'0';"><?php echo (int)($row['jumlah_vaksin_polio'] ?? 0); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_st; ?>; color: <?php echo $color_st; ?>; mso-number-format:'\@';"><b><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></b></td>
            <td class="text-left" style="background-color: <?php echo $bg_admin; ?>; mso-number-format:'\@';"><?php echo !empty($row['nama_pic']) ? htmlspecialchars($row['nama_pic']) : '-'; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_admin; ?>; mso-number-format:'\@';"><?php echo fmtDate($row['tanggal_proses']); ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_admin; ?>; font-weight: bold; mso-number-format:'0'; color: #000000;"><?php echo !empty($row['kuota_disetujui']) ? (int)$row['kuota_disetujui'] : 0; ?></td>
            <td class="text-center" style="background-color: <?php echo $bg_admin; ?>; mso-number-format:'0';"><?php echo !empty($row['sisa_kuota_faktur']) ? (int)$row['sisa_kuota_faktur'] : 0; ?></td>
        </tr>
        <?php 
            }
        } else {
        ?>
        <tr>
            <td colspan="26" class="text-center" style="padding: 20px; font-style: italic; background-color: #ffffff;">Tidak ada data permohonan yang ditemukan untuk filter ini.</td>
        </tr>
        <?php } ?>
    </tbody>
</table>

</body>
</html>
<?php
    exit();
}

if ($export === 'pdf') {
    // Saat pertama dibuka, tampilkan halaman pembungkus agar tab browser
    // dapat memakai favicon MONIKA. PDF asli tetap dibuat oleh FPDF di iframe.
    if (!isset($_GET['pdf_view']) || $_GET['pdf_view'] !== '1') {
        $pdfViewParams = $_GET;
        $pdfViewParams['pdf_view'] = '1';
        $pdfViewUrl = basename($_SERVER['PHP_SELF']) . '?' . http_build_query($pdfViewParams);
        $faviconUrl = '../favicon.ico?v=20261203';

        header('Content-Type: text/html; charset=utf-8');
        ?>
        <!DOCTYPE html>
        <html lang="id">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Pratinjau Laporan PDF - MONIKA</title>
            <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8'); ?>">
            <style>
                * { box-sizing: border-box; }
                html, body { width: 100%; height: 100%; margin: 0; }
                body { overflow: hidden; background: #e9eef7; }
                iframe { display: block; width: 100%; height: 100%; border: 0; background: #fff; }
            </style>
        </head>
        <body>
            <iframe title="Pratinjau Laporan PDF MONIKA"
                src="<?php echo htmlspecialchars($pdfViewUrl, ENT_QUOTES, 'UTF-8'); ?>"></iframe>
        </body>
        </html>
        <?php
        exit();
    }

    require('../fpdf/fpdf.php');
    $teks_subtitle = (string)@iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $teks_subtitle);
    class PDF_MC_Table extends FPDF {
        var $widths;
        var $aligns;
        var $teks_subtitle = "";
        var $colw = array();

        function SetWidths($w) { $this->widths = $w; }
        function SetAligns($a) { $this->aligns = $a; }

        function Header() {
            if ($this->PageNo() == 1) {
                if(file_exists('../assets/images/kop_surat.jpg')) {
                    $lebar_kop = 220;
                    $posisi_x = (297 - $lebar_kop) / 2;
                    $this->Image('../assets/images/kop_surat.jpg', $posisi_x, 6, $lebar_kop, 0);
                    $this->SetY(60);
                } else {
                    $this->SetFont('Arial','B',11);
                    $this->Cell(0, 5, 'KEMENTERIAN KESEHATAN REPUBLIK INDONESIA', 0, 1, 'C');
                    $this->SetFont('Arial','B',10);
                    $this->Cell(0, 5, 'BALAI KEKARANTINAAN KESEHATAN KELAS I BANJARMASIN', 0, 1, 'C');
                    $this->SetFont('Arial','',8);
                    $this->Cell(0, 4, 'Jl. A. Yani Km. 21, Banjarbaru, Kalimantan Selatan', 0, 1, 'C');
                    $this->SetLineWidth(0.4);
                    $this->Line(10, 24, 287, 24);
                    $this->SetY(28);
                }
                $this->SetFont('Arial','B',11);
                $this->Cell(0, 6, 'LAPORAN REKAPITULASI PERMOHONAN DAN PEMBERIAN EICV', 0, 1, 'C');
                if(!empty($this->teks_subtitle)){
                    $this->SetFont('Arial','I',9);
                    $this->Cell(0, 5, $this->teks_subtitle, 0, 1, 'C');
                }
                $this->Ln(5);
            } else {
                $this->SetY(15);
            }

            // Judul kolom dua baris agar tidak terpotong
            $this->SetFont('Arial','B',8);
            $this->SetFillColor(0, 166, 81);
            $this->SetTextColor(255, 255, 255);

            $judul = array("No", "Tanggal\nPengajuan", "Nama Klinik", "Kabupaten/Kota", "No Faktur", "Stok\nAkhir", "Jumlah\nPemakaian", "Jumlah\nPermintaan", "Jumlah\nDiberikan", "Sisa Kuota\nFaktur", "Nama PIC", "Status");
            $x = $this->lMargin;
            $y = $this->GetY();
            foreach ($judul as $i => $teks) {
                $w = $this->colw[$i];
                $this->Rect($x, $y, $w, 11, 'DF');
                $jumlah_baris = substr_count($teks, "\n") + 1;
                $this->SetXY($x, $y + (11 - $jumlah_baris * 4) / 2);
                $this->MultiCell($w, 4, $teks, 0, 'C');
                $x += $w;
            }
            $this->SetXY($this->lMargin, $y + 11);
            $this->SetFont('Arial','',8);
            $this->SetTextColor(0, 0, 0);
        }

        // Setiap data selalu satu baris: teks panjang dikecilkan hurufnya
        function Row($data) {
            $h = 7;
            $this->CheckPageBreak($h);
            $x = $this->lMargin;
            $y = $this->GetY();
            foreach ($data as $i => $teks) {
                $w = $this->widths[$i];
                $muat = $w - 2 * $this->cMargin;
                $teks = trim(preg_replace('/\s+/', ' ', (string)$teks));
                $a = ($i == 2 || $i == 3 || $i == 10) ? 'L' : 'C';

                $ukuran = 8;
                $this->SetFontSize($ukuran);
                while ($this->GetStringWidth($teks) > $muat && $ukuran > 6) {
                    $ukuran -= 0.25;
                    $this->SetFontSize($ukuran);
                }
                // Jika masih terlalu panjang, dipotong dan diberi "..."
                if ($this->GetStringWidth($teks) > $muat) {
                    while ($teks !== '' && $this->GetStringWidth($teks . '...') > $muat) {
                        $teks = substr($teks, 0, -1);
                    }
                    $teks .= '...';
                }

                $this->SetXY($x, $y);
                $this->Cell($w, $h, $teks, 1, 0, $a);
                $x += $w;
            }
            $this->SetFontSize(8);
            $this->SetXY($this->lMargin, $y + $h);
        }

        function CheckPageBreak($h) {
            if($this->GetY()+$h > $this->PageBreakTrigger)
                $this->AddPage($this->CurOrientation);
        }

        function NbLines($w, $txt) {
            $cw = &$this->CurrentFont['cw'];
            if($w == 0) $w = $this->w - $this->rMargin - $this->x;
            $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
            $s = str_replace("\r", '', (string)$txt);
            $nb = strlen($s);
            if($nb > 0 and $s[$nb-1] == "\n") $nb--;
            $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
            while($i < $nb) {
                $c = $s[$i];
                if($c == "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
                if($c == ' ') $sep = $i;
                $l += $cw[$c];
                if($l > $wmax) {
                    if($sep == -1) { if($i == $j) $i++; }
                    else $i = $sep + 1;
                    $sep = -1; $j = $i; $l = 0; $nl++;
                } else $i++;
            }
            return $nl;
        }
    }

    function latin($v) {
        $v = (string)$v;
        $r = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $v);
        return $r === false ? $v : $r;
    }

    $baris = array();
    $no = 1;
    while($result && ($row = mysqli_fetch_assoc($result))) {
        $tgl              = !empty($row['tanggal_permohonan']) ? date('d/m/Y', strtotime($row['tanggal_permohonan'])) : '-';
        $nama_klinik      = $row['nama_klinik'];
        $nama_kabupaten   = !empty($row['nama_kabupaten']) ? $row['nama_kabupaten'] : '-';
        $no_invoice       = !empty($row['no_invoice']) ? $row['no_invoice'] : '-';
        $jumlah_stock     = isset($row['jumlah_stock_akhir_eicv']) ? $row['jumlah_stock_akhir_eicv'] : (isset($row['jumlah_stock']) ? $row['jumlah_stock'] : '0');
        $jumlah_pemakaian = isset($row['jumlah_pemakaian_eicv']) ? $row['jumlah_pemakaian_eicv'] : (isset($row['jumlah_pemakaian']) ? $row['jumlah_pemakaian'] : '0');
        $jumlah_permintaan= isset($row['jumlah_permintaan']) ? $row['jumlah_permintaan'] : '0';
        $jumlah_diberikan = isset($row['kuota_disetujui']) ? $row['kuota_disetujui'] : '0';
        $sisa_kuota       = isset($row['sisa_kuota_faktur']) ? $row['sisa_kuota_faktur'] : '0';
        $nama_pic         = !empty($row['nama_pic']) ? mb_strtoupper(trim($row['nama_pic']), 'UTF-8') : '-';
        $status           = !empty($row['status_permohonan']) ? $row['status_permohonan'] : '-';

        $baris[] = array(
            $no++, $tgl, latin($nama_klinik), latin($nama_kabupaten), latin($no_invoice), $jumlah_stock, $jumlah_pemakaian,
            $jumlah_permintaan, $jumlah_diberikan, $sisa_kuota, latin($nama_pic), $status
        );
    }

    $pdf = new PDF_MC_Table('L', 'mm', 'A4');
    $pdf->teks_subtitle = $teks_subtitle;
    $pdf->SetLeftMargin(10);
    $pdf->SetRightMargin(10);

    $TOTAL = 277;
    $proporsi = array(9, 20, 36, 28, 25, 17, 20, 21, 19, 20, 44, 18);
    $jumlah_proporsi = array_sum($proporsi);
    $lebar = array();
    foreach ($proporsi as $p) $lebar[] = $TOTAL * $p / $jumlah_proporsi;
    $pdf->colw = $lebar;
    $pdf->SetWidths($lebar);

    $pdf->AddPage();
    $pdf->SetFont('Arial','',7.5);
    $pdf->SetTextColor(0, 0, 0);

    if (count($baris) > 0) {
        foreach ($baris as $b) { $pdf->Row($b); }
    } else {
        $pdf->Cell(277, 10, 'Tidak ada data ditemukan untuk filter ini', 1, 1, 'C');
    }

    $pdf->Output('I', 'Laporan_Rekap_EICV_' . $slug . '.pdf');
    exit();
}

// ==========================================
// DATA DROPDOWN FILTER HALAMAN
// ==========================================
$daftar_tahun = [];
$rt = mysqli_query($conn, "SELECT DISTINCT YEAR(tanggal_permohonan) AS y FROM permohonan WHERE tanggal_permohonan IS NOT NULL ORDER BY y DESC");
while ($rt && ($r = mysqli_fetch_assoc($rt))) { if ($r['y'] !== null) $daftar_tahun[] = (int)$r['y']; }
if (!in_array((int)date('Y'), $daftar_tahun, true)) $daftar_tahun[] = (int)date('Y');
rsort($daftar_tahun);

$daftar_klinik = [];
$rk = mysqli_query($conn, "SELECT DISTINCT nama_klinik FROM permohonan WHERE nama_klinik IS NOT NULL AND nama_klinik != '' ORDER BY nama_klinik ASC");
while ($rk && ($r = mysqli_fetch_assoc($rk))) { $daftar_klinik[] = $r['nama_klinik']; }
?>
<!DOCTYPE html>
<html lang="id" data-theme="light" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/x-icon" href="../favicon.ico?v=3">
    <link rel="icon" type="image/svg+xml" href="../favicon.svg?v=3">
    <link rel="apple-touch-icon" href="../apple-touch-icon.png?v=3">
    <title>Rekap / Laporan - MONIKA</title>
    <script>
        (function () {
            var t = 'light';
            try { t = localStorage.getItem('eicv-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); } catch (e) {}
            document.documentElement.setAttribute('data-theme', t);
            document.documentElement.setAttribute('data-bs-theme', t);
        })();
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        /* Sistem warna & tema disamakan 100% dengan Dashboard, Kelola Klinik, Kelola Lampiran & Proses Permohonan */
        :root, [data-theme="light"] {
            --bg: #f8fafc; --surface: rgba(255,255,255,.92); --surface-2: #ffffff; --soft: #f1f5f9;
            --border: #e2e8f0; --text: #1e293b; --muted: #64748b; --primary: #4f46e5;
            --grad: linear-gradient(135deg, #6366f1 0%, #3b82f6 100%);
            --nav: rgba(255,255,255,.9);
            --shadow: 0 20px 40px -15px rgba(0,0,0,.07), 0 0 15px rgba(0,0,0,.02);
            --aurora1: rgba(99,102,241,.10); --aurora2: rgba(255,126,103,.07);
        }
        [data-theme="dark"] {
            --bg: #0b1020; --surface: rgba(21,27,48,.92); --surface-2: #151b30; --soft: #1b2340;
            --border: #29325a; --text: #e6e9f5; --muted: #98a2c3; --primary: #8b93ff;
            --grad: linear-gradient(135deg, #6366f1 0%, #3b82f6 100%);
            --nav: rgba(14,19,38,.9);
            --shadow: 0 20px 40px -15px rgba(0,0,0,.6);
            --aurora1: rgba(99,102,241,.18); --aurora2: rgba(255,126,103,.08);
        }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            background-color: var(--bg);
            color: var(--text);
            background-image: radial-gradient(at 0% 0%, var(--aurora1) 0, transparent 50%),
                              radial-gradient(at 100% 100%, var(--aurora2) 0, transparent 50%);
            background-attachment: fixed;
            transition: background-color .3s, color .3s;
        }
        .navbar-admin { background: var(--nav); border-bottom: 1px solid var(--border); backdrop-filter: blur(12px); }
        .brand-text { background: var(--grad); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
        .user-chip { background: var(--surface-2); border: 1px solid var(--border); color: var(--text); }
        .theme-btn { width: 42px; height: 42px; border-radius: 50%; border: 1px solid var(--border); background: var(--surface-2); color: var(--text); display: grid; place-items: center; cursor: pointer; transition: .2s; }
        .theme-btn:hover { border-color: var(--primary); }
        [data-theme="light"] .theme-btn .bi-sun-fill, [data-theme="dark"] .theme-btn .bi-moon-stars-fill { display: none; }
        .btn-executive { border-radius: 50px; padding: .6rem 1.4rem; font-weight: 600; font-size: .9rem; transition: all .25s ease; }
        .btn-logout-merah { background: #ef4444 !important; color: #fff !important; border: 1px solid #dc2626 !important; }
        .btn-logout-merah:hover { background: #dc2626 !important; transform: translateY(-1px); }
        .btn-back { background: var(--surface-2); color: var(--text); border: 1px solid var(--border); text-decoration: none; display: inline-flex; align-items: center; }
        .btn-back:hover { background: var(--primary); color: #fff; border-color: var(--primary); }
        .glass-card { background: var(--surface); border: 1px solid var(--border); border-radius: 24px; box-shadow: var(--shadow); }
        .ink { color: var(--text); } .soft { color: var(--muted); }
        .form-control, .form-select { background-color: var(--soft); color: var(--text); border: 1px solid var(--border); border-radius: 14px; }
        .form-control:focus, .form-select:focus { background-color: var(--surface-2); color: var(--text); border-color: var(--primary); box-shadow: 0 0 0 3px rgba(99,102,241,.2); }
        [data-theme="dark"] input[type="date"] { color-scheme: dark; }

        /* Tombol Hapus Pill (Sama Persis dengan Kelola Klinik & Kelola Lampiran) */
        .btn-del {
            border-radius: 50px;
            font-weight: 700;
            font-size: .78rem;
            padding: 5px 14px;
            background: rgba(239,68,68,.12);
            color: #dc2626;
            border: 1px solid rgba(239,68,68,.35);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            white-space: nowrap;
            cursor: pointer;
            transition: all .2s ease;
        }
        .btn-del:hover:not(:disabled) {
            background: #ef4444;
            border-color: #ef4444;
            color: #fff;
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(239,68,68,.25);
        }
        .btn-del:disabled { opacity: .45; cursor: not-allowed; }
        [data-theme="dark"] .btn-del { color: #fca5a5; }
        [data-theme="dark"] .btn-del:hover:not(:disabled) { color: #fff; }

        /* Tombol Hapus Semua di Header (Menggunakan gaya pill merah lembut yang seragam) */
        .lap-hapus-semua {
            border-radius: 50px;
            padding: .56rem 1.3rem;
            font-weight: 700;
            font-size: .86rem;
            background: rgba(239,68,68,.12);
            color: #dc2626;
            border: 1px solid rgba(239,68,68,.38);
            display: inline-flex;
            align-items: center;
            gap: 7px;
            cursor: pointer;
            white-space: nowrap;
            transition: all .2s ease;
        }
        .lap-hapus-semua:hover:not(:disabled) {
            background: #ef4444;
            border-color: #ef4444;
            color: #fff;
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(239,68,68,.28);
        }
        .lap-hapus-semua:disabled { opacity: .45; cursor: not-allowed; }
        [data-theme="dark"] .lap-hapus-semua { color: #fca5a5; }
        [data-theme="dark"] .lap-hapus-semua:hover:not(:disabled) { color: #fff; }

        /* Filter & Action Buttons */
        .lap-filter { background: var(--soft); border: 1px solid var(--border); border-radius: 18px; padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 18px; }
        .lap-f { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
        .lap-f[hidden] { display: none; }
        .lap-f label { font-size: .78rem; font-weight: 700; color: var(--muted); }
        .lap-f-klinik { flex: 1 1 240px; }
        .lap-btn { border: 0; border-radius: 50px; padding: .58rem 1.35rem; font-weight: 700; font-size: .86rem; color: #fff; display: inline-flex; align-items: center; gap: 7px; cursor: pointer; text-decoration: none; white-space: nowrap; box-shadow: 0 4px 12px rgba(0,0,0,.1); transition: transform .2s, opacity .2s; }
        .lap-btn:hover:not(:disabled):not(.disabled) { transform: translateY(-2px); color: #fff; }
        .lap-btn:disabled, .lap-btn.disabled { opacity: .45; cursor: not-allowed; pointer-events: none; }
        .lap-xls { background: linear-gradient(135deg, #10b981, #059669); }
        .lap-pdf { background: linear-gradient(135deg, #f59e0b, #d97706); }
        .lap-cari { background: var(--grad); }
        .lap-reset { background: var(--surface-2); color: var(--text); border: 1px solid var(--border); box-shadow: none; }
        .lap-reset:hover { color: var(--primary) !important; border-color: var(--primary); }

        /* Chips Ringkasan */
        .chip { display: inline-flex; align-items: center; gap: 5px; padding: 4px 12px; border-radius: 30px; font-size: .74rem; font-weight: 700; white-space: nowrap; }
        .chip-master { background: rgba(99,102,241,.14); color: var(--primary); }
        .chip-menunggu { background: rgba(245,158,11,.15); color: #b45309; }
        .chip-diproses { background: rgba(14,165,233,.15); color: #0369a1; }
        .chip-selesai  { background: rgba(16,185,129,.15); color: #047857; }
        .chip-ditolak  { background: rgba(239,68,68,.14); color: #b91c1c; }
        [data-theme="dark"] .chip-menunggu { color: #fcd34d; }
        [data-theme="dark"] .chip-diproses { color: #7dd3fc; }
        [data-theme="dark"] .chip-selesai  { color: #6ee7b7; }
        [data-theme="dark"] .chip-ditolak  { color: #fca5a5; }

        /* =====================================================================
           HASIL REKAP & TABEL PAS DI LAYAR (TIDAK TERPOTONG & TIDAK GESER)
           ===================================================================== */
        .lap-hasil { border: 1px solid var(--border); border-radius: 20px; padding: 16px; background: var(--surface-2); }
        .lap-hasil-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
        .lap-label { font-weight: 800; font-size: .85rem; color: var(--primary); letter-spacing: .02em; text-transform: uppercase; overflow-wrap: anywhere; }
        .lap-chips { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }

        .scroll-area {
            width: 100%;
            max-height: 64vh;
            overflow-y: auto;
            overflow-x: auto;
        }

        .table { --bs-table-bg: transparent; --bs-table-color: var(--text); --bs-table-border-color: var(--border); }
        .lap-tabel {
            width: 100%;
            margin-bottom: 0;
            border-collapse: separate;
            border-spacing: 0;
        }
        .lap-tabel thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            color: var(--muted);
            font-size: .71rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .4px;
            background: var(--soft);
            border-bottom: 1px solid var(--border);
            padding: .75rem .55rem;
            vertical-align: middle;
            white-space: nowrap;
        }
        .lap-tabel tbody td {
            padding: .72rem .55rem;
            font-size: .82rem;
            vertical-align: middle;
            border-bottom: 1px solid var(--border);
            line-height: 1.4;
        }
        .lap-tabel tbody tr:last-child td { border-bottom: none; }
        .lap-tabel tbody tr:hover td { background: rgba(99,102,241,.04); }

        .col-no { width: 42px; text-align: center !important; }
        .col-kode { white-space: nowrap; text-align: left !important; }
        .col-tgl { white-space: nowrap; text-align: left !important; }
        .col-pemohon { min-width: 100px; max-width: 150px; overflow-wrap: break-word; text-align: left !important; }
        .col-klinik { min-width: 140px; max-width: 210px; overflow-wrap: break-word; text-align: left !important; }
        .col-kab { min-width: 110px; max-width: 150px; overflow-wrap: break-word; text-align: left !important; }
        .col-jml { text-align: center !important; white-space: nowrap; }
        .col-status { text-align: center !important; white-space: nowrap; }
        .col-pic { min-width: 90px; max-width: 135px; overflow-wrap: break-word; text-align: left !important; }
        .col-aksi { width: 92px; text-align: center !important; white-space: nowrap; }

        .code-pill {
            background: var(--soft);
            color: var(--text);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 3px 8px;
            font-family: ui-monospace, Consolas, monospace;
            font-size: .75rem;
            font-weight: 700;
            white-space: nowrap;
            display: inline-block;
        }
        .badge-status { padding: .38em .85em; font-weight: 700; font-size: .73rem; border-radius: 30px; border: 1px solid transparent; display: inline-block; white-space: nowrap; }
        .st-menunggu { background: rgba(245,158,11,.15); color: #b45309; border-color: rgba(245,158,11,.4); }
        .st-diproses { background: rgba(14,165,233,.15); color: #0369a1; border-color: rgba(14,165,233,.4); }
        .st-selesai  { background: rgba(16,185,129,.15); color: #047857; border-color: rgba(16,185,129,.4); }
        .st-ditolak  { background: rgba(239,68,68,.14); color: #b91c1c; border-color: rgba(239,68,68,.45); }
        [data-theme="dark"] .st-menunggu { color: #fcd34d; }
        [data-theme="dark"] .st-diproses { color: #7dd3fc; }
        [data-theme="dark"] .st-selesai  { color: #6ee7b7; }
        [data-theme="dark"] .st-ditolak  { color: #fca5a5; }
        .alasan { margin: 4px auto 0; font-size: .7rem; font-weight: 600; color: #b91c1c; max-width: 150px; white-space: normal; text-align: center; }
        [data-theme="dark"] .alasan { color: #fca5a5; }
        .lap-info { font-size: .78rem; font-weight: 600; color: #b45309; margin: 8px 0 0; }

        /* Popup Konfirmasi Hapus Oktagonal Merah (Seragam 100% dengan Kelola Klinik & Dashboard) */
        .swal2-popup.swal-klinik-hapus {
            width: min(562px, calc(100vw - 32px)) !important;
            max-width: calc(100vw - 32px);
            border: 0; border-radius: 19px;
            padding: 56px 36px 48px;
            background: var(--surface-2) !important;
            color: var(--text) !important;
            box-shadow: 0 24px 75px rgba(15,23,42,.22);
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .swal2-popup.swal-klinik-hapus.swal2-show { animation: klinikPopupIn .28s cubic-bezier(.2,.8,.2,1) both; }
        .swal2-popup.swal-klinik-hapus .swal2-icon.swal-klinik-ikon {
            display: flex !important; justify-content: center; align-items: center;
            width: 56px; height: 56px;
            margin: 0 auto 24px !important;
            border: 0 !important; border-radius: 0 !important;
            background: #dc2626 !important; color: #fff !important;
            clip-path: polygon(28% 0,72% 0,100% 28%,100% 72%,72% 100%,28% 100%,0 72%,0 28%);
        }
        .swal2-popup.swal-klinik-hapus .swal2-icon.swal-klinik-ikon .swal2-icon-content {
            display: flex !important; justify-content: center; align-items: center;
            font-size: 35px; font-weight: 800; color: #fff; line-height: 1;
        }
        .swal2-popup.swal-klinik-hapus .swal2-title {
            color: var(--text) !important; font-size: clamp(1.3rem,3vw,1.45rem);
            font-weight: 800; line-height: 1.35; margin: 0 0 9px; padding: 0;
        }
        .swal2-popup.swal-klinik-hapus .swal2-html-container {
            color: var(--muted) !important;
            font-size: .92rem; line-height: 1.7;
            max-width: 420px; margin: 0 auto; padding: 0;
            overflow-wrap: anywhere;
        }
        .swal2-popup.swal-klinik-hapus .swal2-html-container b,
        .swal2-popup.swal-klinik-hapus .swal2-html-container strong { color: var(--text); font-weight: 700; }
        .swal2-popup.swal-klinik-hapus .swal2-actions {
            display: flex !important; justify-content: center; align-items: center;
            flex-wrap: wrap; gap: 10px; margin: 26px 0 0;
        }
        .swal2-popup.swal-klinik-hapus .swal2-actions button {
            border: 0 !important; border-radius: 999px !important;
            padding: 10px 24px; min-height: 40px; margin: 0;
            font-family: inherit; font-size: .92rem; font-weight: 700;
            transition: background .2s ease, transform .2s ease, box-shadow .2s ease;
        }
        .swal2-popup.swal-klinik-hapus .swal-klinik-batal {
            order: 1; background: #f5f6f8 !important; color: #171717 !important;
        }
        .swal2-popup.swal-klinik-hapus .swal-klinik-batal:hover { background: #e8ebf1 !important; transform: translateY(-1px); }
        .swal2-popup.swal-klinik-hapus .swal-klinik-konfirmasi {
            order: 2; background: #c92d42 !important; color: #fff !important;
        }
        .swal2-popup.swal-klinik-hapus .swal-klinik-konfirmasi:hover {
            background: #b91c35 !important; box-shadow: 0 6px 18px rgba(201,45,66,.22); transform: translateY(-1px);
        }
        [data-theme="dark"] .swal2-popup.swal-klinik-hapus .swal-klinik-batal { background: #29324c !important; color: #fff !important; }
        [data-theme="dark"] .swal2-popup.swal-klinik-hapus .swal-klinik-batal:hover { background: #374260 !important; }
        @keyframes klinikPopupIn { from { opacity: 0; transform: translateY(10px) scale(.95); } to { opacity: 1; transform: none; } }

        /* Notifikasi Tengah Atas (Seragam dengan Kelola Klinik) */
        .notif-wrap { position: fixed; top: 22px; left: 0; right: 0; z-index: 6000; display: flex; flex-direction: column; align-items: center; gap: 10px; pointer-events: none; padding: 0 12px; }
        .notif { position: relative; overflow: hidden; display: flex; align-items: center; gap: 14px; min-width: min(360px, 100%); max-width: min(520px, 100%); padding: 14px 22px 16px 16px; border-radius: 20px; background: var(--surface-2); color: var(--text); border: 1px solid var(--border); box-shadow: 0 24px 50px -12px rgba(15,23,42,.35); opacity: 0; transform: translateY(-24px) scale(.96); transition: transform .35s cubic-bezier(.2,.8,.2,1), opacity .3s; pointer-events: auto; }
        .notif.tampil { opacity: 1; transform: none; }
        .notif-ico { flex: none; width: 42px; height: 42px; border-radius: 14px; display: grid; place-items: center; font-size: 1.3rem; color: #fff; }
        .notif-hapus .notif-ico { background: linear-gradient(135deg, #f87171, #dc2626); }
        .notif-info .notif-ico { background: var(--grad); }
        .notif b { display: block; font-size: .95rem; line-height: 1.25; }
        .notif small { color: var(--muted); font-size: .8rem; }
        .notif-bar { position: absolute; left: 0; bottom: 0; height: 3px; width: 100%; transform-origin: left; animation: notifBar var(--dur, 3.2s) linear forwards; }
        .notif-hapus .notif-bar { background: #ef4444; }
        .notif-info .notif-bar { background: var(--primary); }
        @keyframes notifBar { to { transform: scaleX(0); } }
        @media (max-width: 767.98px) { .lap-f { flex: 1 1 45%; } .lap-f-klinik { flex: 1 1 100%; } }
    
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
</head>
<body>

<nav class="navbar navbar-admin sticky-top py-3 mb-4">
    <div class="container-fluid px-3 px-md-5 d-flex justify-content-between align-items-center">
        <a class="navbar-brand fw-bold fs-4 d-flex align-items-center gap-2 m-0" href="dashboard.php">
            <div class="rounded-3 p-2 text-white d-flex align-items-center justify-content-center shadow-sm" style="background: var(--grad); width: 38px; height: 38px;"><i class="bi bi-shield-lock-fill fs-6"></i></div>
            <span class="brand-text">Admin Portal</span>
        </a>
        <div class="d-flex align-items-center gap-2 gap-md-3">
            <button type="button" class="theme-btn" id="themeToggle" aria-label="Ganti tema"><i class="bi bi-moon-stars-fill"></i><i class="bi bi-sun-fill"></i></button>
            <div class="user-chip d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill shadow-sm">
                <i class="bi bi-person-circle fs-5" style="color: var(--primary);"></i><span class="fw-semibold small"><?php echo e($nama_admin); ?></span>
            </div>
            <a href="logout.php" class="btn btn-executive btn-logout-merah px-3 py-2 small"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
        </div>
    </div>
</nav>

<div class="container-fluid dashboard-content-inset mb-5">
    <div class="mb-3 dashboard-back-area"><a href="dashboard.php" class="btn btn-executive btn-back shadow-sm"><i class="bi bi-arrow-left-circle-fill me-2" style="color: var(--primary);"></i> Kembali ke Dashboard</a></div>

    <div class="glass-card p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div>
                <h4 class="fw-bold ink mb-1"><i class="bi bi-file-earmark-bar-graph-fill me-2" style="color: var(--primary);"></i>Rekap / Laporan</h4>
                <p class="soft small mb-0">Semua laporan tampil di sini. Pilih filter lalu klik <b>Cari Data</b> untuk menampilkan laporan tertentu, kemudian ekspor data.</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <?php if (monika_is_admin()): ?>
                <button type="button" class="lap-hapus-semua" id="btnHapusSemua" disabled><i class="bi bi-trash3"></i> Hapus Semua</button>
                <?php endif; ?>
                <a href="laporan.php?export=excel&mode=semua" target="_blank" class="lap-btn lap-xls disabled" id="lapExcel"><i class="bi bi-file-earmark-excel-fill"></i> Export Excel</a>
                <a href="laporan.php?export=pdf&mode=semua" target="_blank" class="lap-btn lap-pdf disabled" id="lapPdf"><i class="bi bi-file-earmark-pdf-fill"></i> Export PDF</a>
            </div>
        </div>

        <form id="lapForm" class="lap-filter" autocomplete="off">
            <div class="lap-f">
                <label for="lapMode">Pilih Waktu:</label>
                <select id="lapMode" class="form-select">
                    <option value="semua">Semua Data</option>
                    <option value="harian">Harian</option>
                    <option value="bulanan">Bulanan</option>
                    <option value="tahunan">Tahunan</option>
                    <option value="custom">Custom</option>
                </select>
            </div>
            <div class="lap-f" data-mode="harian" hidden>
                <label for="lapTanggal">Pilih Tanggal:</label>
                <input type="date" id="lapTanggal" class="form-control" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="lap-f" data-mode="bulanan" hidden>
                <label for="lapBulan">Pilih Bulan:</label>
                <select id="lapBulan" class="form-select">
                    <?php foreach ($nama_bulan as $num => $nama): ?>
                        <option value="<?php echo (int)$num; ?>" <?php if ((int)$num === (int)date('n')) echo 'selected'; ?>><?php echo e($nama); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="lap-f" data-mode="bulanan tahunan" hidden>
                <label for="lapTahun">Pilih Tahun:</label>
                <select id="lapTahun" class="form-select">
                    <?php foreach ($daftar_tahun as $thn): ?>
                        <option value="<?php echo (int)$thn; ?>" <?php if ((int)$thn === (int)date('Y')) echo 'selected'; ?>><?php echo (int)$thn; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="lap-f" data-mode="custom" hidden>
                <label for="lapDari">Dari Tanggal:</label>
                <input type="date" id="lapDari" class="form-control" value="<?php echo date('Y-m-01'); ?>">
            </div>
            <div class="lap-f" data-mode="custom" hidden>
                <label for="lapSampai">Sampai Tanggal:</label>
                <input type="date" id="lapSampai" class="form-control" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="lap-f lap-f-klinik">
                <label for="lapKlinik">Filter Klinik:</label>
                <select id="lapKlinik" class="form-select">
                    <option value="">Semua Klinik (Tampil Semua)</option>
                    <?php foreach ($daftar_klinik as $kl): ?>
                        <option value="<?php echo e($kl); ?>"><?php echo e($kl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <button type="submit" class="lap-btn lap-cari" id="lapCari"><i class="bi bi-search"></i> Cari Data</button>
                <button type="button" class="lap-btn lap-reset" id="lapReset">Reset Semua</button>
            </div>
        </form>

        <div class="lap-hasil">
            <div class="lap-hasil-head">
                <div class="lap-label" id="lapLabel">HASIL REKAP (SEMUA PERIODE | SEMUA KLINIK)</div>
                <div class="lap-chips" id="lapChips"><span class="chip chip-master">Total: 0 Permohonan</span></div>
            </div>
            <div class="scroll-area rounded-4 border" style="border-color: var(--border) !important;">
                <table class="table align-middle mb-0 lap-tabel">
                    <thead>
                        <tr>
                            <th class="col-no">No</th>
                            <th class="col-kode">Kode Tracking</th>
                            <th class="col-tgl">Tgl Permohonan</th>
                            <th class="col-pemohon">Nama Pemohon</th>
                            <th class="col-klinik">Nama Klinik</th>
                            <th class="col-kab">Kabupaten / Kota</th>
                            <th class="col-jml">Jml Permintaan</th>
                            <th class="col-status">Status Permohonan</th>
                            <th class="col-pic">Nama PIC</th>
                            <th class="col-tgl">Tgl Diproses</th>
                            <?php if (monika_is_admin()): ?><th class="col-aksi">Aksi</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="lapBody">
                        <tr><td colspan="11" class="text-center soft py-4">Memuat laporan...</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="lap-info" id="lapInfo" hidden>Menampilkan 5.000 data terbaru. Persempit filter untuk melihat sisanya.</div>
        </div>
    </div>
</div>

<div class="notif-wrap" id="notifWrap" aria-live="polite"></div>

<script>
    document.getElementById('themeToggle').addEventListener('click', () => {
        const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        document.documentElement.setAttribute('data-bs-theme', next);
        try { localStorage.setItem('eicv-theme', next); } catch (e) {}
    });

    (function () {
        const $ = id => document.getElementById(id);
        const esc = t => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const CSRF = <?php echo json_encode($_SESSION['csrf_laporan']); ?>;
        const BOLEH_HAPUS = <?php echo monika_is_admin() ? 'true' : 'false'; ?>;
        const el = {
            mode: $('lapMode'), tanggal: $('lapTanggal'), bulan: $('lapBulan'), tahun: $('lapTahun'), dari: $('lapDari'), sampai: $('lapSampai'),
            klinik: $('lapKlinik'), form: $('lapForm'), cari: $('lapCari'), reset: $('lapReset'), body: $('lapBody'), label: $('lapLabel'),
            chips: $('lapChips'), xls: $('lapExcel'), pdf: $('lapPdf'), info: $('lapInfo'), btnHapusSemua: $('btnHapusSemua')
        };
        const DEF = { tanggal: el.tanggal.value, bulan: el.bulan.value, tahun: el.tahun.value, dari: el.dari.value, sampai: el.sampai.value };
        let DATA = { rows: [], ringkas: {}, label: '' };
        let reqId = 0;

        function notif(tipe, judul, sub, ms) {
            ms = ms || 3200;
            const ikon = { hapus: 'bi-trash3-fill', info: 'bi-check-lg' }[tipe] || 'bi-info-lg';
            const n = document.createElement('div');
            n.className = 'notif notif-' + tipe; n.style.setProperty('--dur', ms + 'ms');
            n.innerHTML = '<div class="notif-ico"><i class="bi ' + ikon + '"></i></div><div><b>' + esc(judul) + '</b>' + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</div><span class="notif-bar"></span>';
            $('notifWrap').appendChild(n);
            requestAnimationFrame(() => requestAnimationFrame(() => n.classList.add('tampil')));
            setTimeout(() => { n.classList.remove('tampil'); setTimeout(() => n.remove(), 350); }, ms);
        }

        function popupKonfirmasiHapus(judul, htmlIsi, teksConfirm) {
            return Swal.fire({
                iconHtml: '!',
                title: judul,
                html: htmlIsi,
                showCancelButton: true,
                confirmButtonText: '<i class="bi bi-trash3 me-1"></i> ' + teksConfirm,
                cancelButtonText: 'Batal',
                reverseButtons: true,
                focusCancel: true,
                customClass: {
                    popup: 'swal-klinik-hapus',
                    icon: 'swal-klinik-ikon',
                    confirmButton: 'swal-klinik-konfirmasi',
                    cancelButton: 'swal-klinik-batal'
                },
                buttonsStyling: false
            });
        }

        function aturKolom() {
            const m = el.mode.value;
            document.querySelectorAll('.lap-f[data-mode]').forEach(f => { f.hidden = f.dataset.mode.split(' ').indexOf(m) === -1; });
        }
        function qs() {
            const p = new URLSearchParams();
            p.set('mode', el.mode.value); p.set('klinik', el.klinik.value);
            p.set('tanggal', el.tanggal.value); p.set('bulan', el.bulan.value); p.set('tahun', el.tahun.value);
            p.set('dari', el.dari.value); p.set('sampai', el.sampai.value);
            return p.toString();
        }
        function pesanKosong(t) { el.body.innerHTML = '<tr><td colspan="11" class="text-center soft py-4">' + esc(t) + '</td></tr>'; }
        const angka = v => (v === '' || v == null) ? '0' : v;

        function render() {
            const r = DATA.rows, rg = DATA.ringkas || {};
            el.label.textContent = 'HASIL REKAP (' + DATA.label + ')';
            el.chips.innerHTML =
                '<span class="chip chip-master">Total: ' + r.length + ' Permohonan</span>' +
                '<span class="chip chip-menunggu">Menunggu: ' + (rg.Menunggu || 0) + '</span>' +
                '<span class="chip chip-diproses">Diproses: ' + (rg.Diproses || 0) + '</span>' +
                '<span class="chip chip-selesai">Selesai: ' + (rg.Selesai || 0) + '</span>' +
                '<span class="chip chip-ditolak">Ditolak: ' + (rg.Ditolak || 0) + '</span>';
            el.xls.classList.toggle('disabled', !r.length);
            el.pdf.classList.toggle('disabled', !r.length);
            el.info.hidden = !DATA.terpotong;

            if (!r.length) {
                pesanKosong('Tidak ada data permohonan pada filter ini.');
                if (el.btnHapusSemua) el.btnHapusSemua.disabled = true;
                return;
            }

            const cls = { Menunggu: 'st-menunggu', Diproses: 'st-diproses', Ditolak: 'st-ditolak', Selesai: 'st-selesai' };
            el.body.innerHTML = r.map((x, i) =>
                '<tr data-id="' + x.id + '">' +
                '<td class="col-no fw-bold soft small">' + (i + 1) + '</td>' +
                '<td class="col-kode"><span class="code-pill">' + esc(x.kode) + '</span></td>' +
                '<td class="col-tgl fw-semibold soft">' + esc(x.tgl) + '</td>' +
                '<td class="col-pemohon ink">' + esc(x.pemohon) + '</td>' +
                '<td class="col-klinik fw-bold ink">' + esc(x.klinik) + '</td>' +
                '<td class="col-kab fw-semibold ink">' + (x.kab ? esc(x.kab) : '-') + '</td>' +
                '<td class="col-jml fw-bold ink">' + esc(angka(x.minta)) + '</td>' +
                '<td class="col-status"><span class="badge-status ' + (cls[x.status] || 'st-menunggu') + '">' + esc(x.status) + '</span>' +
                    (x.alasan ? '<div class="alasan">' + esc(x.alasan) + '</div>' : '') + '</td>' +
                '<td class="col-pic ink">' + (x.pic ? esc(x.pic) : '-') + '</td>' +
                '<td class="col-tgl fw-semibold soft">' + (x.tproses && x.tproses !== '-' ? esc(x.tproses) : '-') + '</td>' +
                (BOLEH_HAPUS ? '<td class="col-aksi">' +
                    '<button type="button" class="btn-del btn-hapus-satu" data-id="' + x.id + '" data-kode="' + esc(x.kode) + '" data-klinik="' + esc(x.klinik) + '">' +
                        '<i class="bi bi-trash3"></i> Hapus' +
                    '</button>' +
                '</td>' : '') +
                '</tr>'
            ).join('');
            if (el.btnHapusSemua) el.btnHapusSemua.disabled = !r.length;
        }

        function cari() {
            const my = ++reqId, q = qs();
            el.cari.disabled = true;
            el.xls.classList.add('disabled'); el.pdf.classList.add('disabled');
            pesanKosong('Memuat laporan...');
            fetch('laporan.php?ajax=data&' + q, { credentials: 'same-origin', cache: 'no-store' })
                .then(r => r.status === 401 ? Promise.reject(new Error('Sesi berakhir. Silakan login ulang.')) : r.json())
                .then(j => {
                    if (my !== reqId) return;
                    if (!j.ok) { DATA = { rows: [], ringkas: {}, label: DATA.label }; render(); pesanKosong(j.pesan || 'Gagal memuat laporan.'); return; }
                    DATA = j;
                    el.xls.href = 'laporan.php?export=excel&' + q;
                    el.pdf.href = 'laporan.php?export=pdf&' + q;
                    render();
                })
                .catch(err => { if (my === reqId) { DATA.rows = []; render(); pesanKosong((err && err.message) || 'Tidak dapat terhubung ke server.'); } })
                .then(() => { if (my === reqId) el.cari.disabled = false; });
        }

        el.mode.addEventListener('change', aturKolom);
        el.form.addEventListener('submit', e => { e.preventDefault(); cari(); });
        el.reset.addEventListener('click', () => {
            el.mode.value = 'semua'; el.klinik.value = '';
            el.tanggal.value = DEF.tanggal; el.bulan.value = DEF.bulan; el.tahun.value = DEF.tahun; el.dari.value = DEF.dari; el.sampai.value = DEF.sampai;
            aturKolom(); cari();
        });

        // Hapus laporan satu per satu
        el.body.addEventListener('click', e => {
            const btn = e.target.closest('.btn-hapus-satu');
            if (!btn || !BOLEH_HAPUS) return;
            const id     = Number(btn.dataset.id);
            const kode   = btn.dataset.kode || 'Laporan';
            const klinik = btn.dataset.klinik || '';

            popupKonfirmasiHapus(
                'Hapus 1 laporan?',
                '<b>' + esc(kode) + '</b>' + (klinik ? ' (' + esc(klinik) + ')' : '') + ' akan dihapus permanen beserta dokumen terkait.<br>Tindakan ini tidak dapat dibatalkan.',
                'Ya, Hapus'
            ).then(result => {
                if (!result.isConfirmed) return;
                btn.disabled = true;
                const fd = new FormData();
                fd.append('aksi', 'hapus_satu');
                fd.append('csrf', CSRF);
                fd.append('id', String(id));

                fetch('laporan.php', { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
                    .then(res => res.json().catch(() => ({ ok: false, pesan: 'Respons server tidak valid.' })))
                    .then(j => {
                        if (!j.ok) {
                            btn.disabled = false;
                            notif('hapus', 'Gagal menghapus', j.pesan || 'Data tidak dapat dihapus.', 4200);
                            return;
                        }
                        const target = DATA.rows.find(item => Number(item.id) === id);
                        if (target && DATA.ringkas && DATA.ringkas[target.status] > 0) {
                            DATA.ringkas[target.status]--;
                        }
                        DATA.rows = DATA.rows.filter(item => Number(item.id) !== id);
                        render();
                        notif('hapus', 'Laporan dihapus', j.pesan || '1 laporan berhasil dihapus.', 3200);
                    })
                    .catch(() => {
                        btn.disabled = false;
                        notif('hapus', 'Gagal', 'Tidak dapat terhubung ke server.', 4000);
                    });
            });
        });

        // Hapus semua laporan pada filter yang sedang aktif (khusus Admin)
        if (el.btnHapusSemua && BOLEH_HAPUS) el.btnHapusSemua.addEventListener('click', () => {
            if (!DATA.rows.length) return;
            popupKonfirmasiHapus(
                'Hapus semua laporan?',
                'Seluruh data (<b>' + DATA.rows.length + ' permohonan</b>) yang sesuai filter laporan saat ini akan dihapus permanen beserta dokumen terkait.<br><b>Tindakan ini tidak dapat dibatalkan.</b>',
                'Ya, Hapus Semua'
            ).then(result => {
                if (!result.isConfirmed) return;
                const fd = new FormData();
                fd.append('aksi', 'hapus_semua');
                fd.append('csrf', CSRF);
                new URLSearchParams(qs()).forEach((v, k) => fd.append(k, v));
                el.btnHapusSemua.disabled = true;
                fetch('laporan.php', { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
                    .then(res => res.json().catch(() => ({ ok: false, pesan: 'Respons server tidak valid.' })))
                    .then(j => {
                        if (!j.ok) {
                            notif('hapus', 'Gagal menghapus', j.pesan || 'Data tidak dapat dihapus.', 4500);
                            el.btnHapusSemua.disabled = !DATA.rows.length;
                            return;
                        }
                        notif('hapus', 'Rekap berhasil dihapus', j.pesan || 'Data laporan berhasil dihapus.', 4500);
                        cari();
                    })
                    .catch(() => {
                        notif('hapus', 'Gagal', 'Tidak dapat terhubung ke server.', 4200);
                        el.btnHapusSemua.disabled = !DATA.rows.length;
                    });
            });
        });

        aturKolom();
        cari();
    })();
</script>

<script src="../assets/js/monika-theme-sync.js?v=2"></script>
</body>
</html>