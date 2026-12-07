<?php
// admin/dashboard.php
session_start();
date_default_timezone_set('Asia/Makassar');   
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin','petugas','arsiparis']);
$MONIKA_ROLE = monika_role();
if (empty($_SESSION['csrf_hapus'])) $_SESSION['csrf_hapus'] = bin2hex(random_bytes(32));
function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// Gunakan session_id() sebagai ID unik perangkat
$me = session_id();   

// Cek keberadaan kolom session_lock
function cek_kolom_kunci($conn) {
    if (!empty($_SESSION['kolom_kunci_ok'])) return true;
    $r = mysqli_query($conn, "SHOW COLUMNS FROM permohonan LIKE 'session_lock'");
    $ok = $r && mysqli_num_rows($r) > 0;
    if ($ok) $_SESSION['kolom_kunci_ok'] = true;
    return $ok;
}

// Deteksi kuncian berdasarkan session_id unik perangkat
function kunci_lain($row, $me) {
    $lock_ses    = trim((string)($row['session_lock'] ?? ''));
    $sedang_oleh = trim((string)($row['sedang_diproses_oleh'] ?? 'Admin'));
    $waktu_lock  = $row['waktu_lock'] ?? '';
    
    // Jika ada session_lock dan BUKAN milik perangkat ini
    if ($lock_ses !== '' && $lock_ses !== $me) {
        if (!empty($waktu_lock)) {
            $selisih = time() - strtotime($waktu_lock);
            if ($selisih < 180) { // Masih dalam batas kuncian 3 menit
                return $sedang_oleh;
            }
        }
    }
    return null;
}


// Catatan tampil hanya di bawah tombol Aksi, tanpa menambah kolom tabel.
function catatan_di_bawah_aksi($row, $bolehEdit = false) {
    if (monika_role() === 'arsiparis') return '';
    $catatan = trim((string)($row['catatan_admin'] ?? ''));
    $teks = ($catatan === '') ? '-' : $catatan;
    $judul = $catatan === '' ? 'Klik untuk menambahkan catatan' : 'Klik untuk melihat atau mengedit catatan';
    $tombolEdit = $bolehEdit
        ? '<button type="button" class="catatan-mini-edit" data-id="' . (int)$row['id_permohonan'] .
          '" data-catatan="' . e($catatan) . '" title="' . e($judul) . '" aria-label="Edit catatan">' .
          '<i class="bi bi-pencil-square" aria-hidden="true"></i></button>'
        : '';
    return '<div class="catatan-mini">' . $tombolEdit .
        '<span class="catatan-mini-text">' . e($teks) . '</span></div>';
}

function badge_kunci($nk) {
    return $nk === null ? '' : '<div class="kunci-badge"><i class="bi bi-lock-fill"></i> Sedang diproses oleh <b>' . e($nk) . '</b></div>';
}

// Alasan penolakan (tampil di bawah lencana status "Ditolak")
function alasan_tolak_html($row) {
    if (($row['status_permohonan'] ?? '') !== 'Ditolak') return '';
    $a = trim((string)($row['alasan_ditolak'] ?? ''));
    if ($a === '') return '<div class="alasan-tolak"><i class="bi bi-chat-left-text-fill"></i> Tanpa alasan tercatat</div>';
    return '<div class="alasan-tolak" title="' . e($a) . '"><i class="bi bi-chat-left-text-fill"></i> ' . e($a) . '</div>';
}

// FUNGSI TOMBOL AKSI: MENGUNCI/MENGHILANGKAN PROSES & MENAMPILKAN LIHAT (MODAL)/UNDUH SAAT SELESAI
function tombol_proses($row, $nk) {
    if (monika_role() === 'arsiparis') {
        $id_arsip = (int)($row['id_permohonan'] ?? 0);
        if ($id_arsip > 0) {
            $url_arsip = 'arsip_file.php?id=' . $id_arsip . '&mode=inline';
            $url_unduh_arsip = 'arsip_file.php?id=' . $id_arsip . '&mode=download';
            return '<div class="d-flex align-items-center justify-content-center gap-1">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-2 fw-semibold btn-lihat-pdf" data-pdf-url="' . e($url_arsip) . '" title="Lihat dokumen arsip"><i class="bi bi-eye-fill me-1"></i>Lihat Berkas</button>
                <a href="' . e($url_unduh_arsip) . '" class="btn btn-sm text-white rounded-pill px-3 py-2 fw-semibold" style="background-color:#10b981;border:none;" title="Unduh dokumen arsip"><i class="bi bi-cloud-download-fill me-1"></i>Unduh</a>
            </div>';
        }
        return '<span class="badge bg-light text-muted border rounded-pill px-3 py-2">Arsip tidak tersedia</span>';
    }
    if (($row['status_permohonan'] ?? '') === 'Selesai') {
        $file_terbitan = $row['file_terbitan'] ?? '';
        if (!empty($file_terbitan)) {
            $url_view = '../uploads/dokumen_terbitan/' . e($file_terbitan) . '?v=' . (int)@filemtime(__DIR__ . '/../uploads/dokumen_terbitan/' . basename((string)$file_terbitan));
            $url_download = '../uploads/dokumen_terbitan/' . e($file_terbitan);
            return '<div class="d-flex align-items-center justify-content-center gap-1">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 fw-bold btn-lihat-pdf" data-pdf-url="' . $url_view . '" title="Lihat Dokumen"><i class="bi bi-eye-fill me-1"></i> Lihat</button>
                <a href="' . $url_download . '" download class="btn btn-sm text-white rounded-pill px-3 py-1 fw-bold shadow-sm" style="background-color: #10b981; border: none;" title="Unduh Dokumen"><i class="bi bi-cloud-download-fill me-1"></i> Unduh</a>
            </div>';
        } else {
            return '<span class="badge bg-light text-muted border rounded-pill px-3 py-1 small"><i class="bi bi-exclamation-circle me-1"></i> File Tidak Ada</span>';
        }
    }

    // Ditolak: terkunci, tidak bisa diproses lagi (sama seperti Selesai)
    if (($row['status_permohonan'] ?? '') === 'Ditolak') {
        return '<span class="badge rounded-pill px-3 py-2 fw-semibold" style="background: rgba(220,38,38,.10); color:#b91c1c; border:1px solid rgba(220,38,38,.25);" title="Permohonan ditolak - tidak dapat diproses"><i class="bi bi-lock-fill me-1"></i> Terkunci</span>';
    }

    $href = 'proses_permohonan.php?id=' . (int)$row['id_permohonan'];
    if ($nk !== null) {
        return '<a href="' . $href . '" class="btn btn-sm rounded-pill px-4 py-2 fw-semibold btn-terkunci" title="Sedang diproses oleh ' . e($nk) . ' - klik untuk memantau"><i class="bi bi-eye-fill me-1"></i> Pantau</a>';
    }
    return '<a href="' . $href . '" class="btn btn-sm text-white rounded-pill px-4 py-2 fw-semibold" style="background: var(--grad);">Proses <i class="bi bi-arrow-right ms-1"></i></a>';
}

$nama_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret',
    '04' => 'April', '05' => 'Mei', '06' => 'Juni',
    '07' => 'Juli', '08' => 'Agustus', '09' => 'September',
    '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

function format_tgl_indo($tanggal, $nama_bulan) {
    if (!$tanggal || $tanggal === '0000-00-00') return '-';
    $ts = strtotime($tanggal);
    $d = date('d', $ts);
    $m = date('m', $ts);
    $y = date('Y', $ts);
    return $d . ' ' . ($nama_bulan[$m] ?? '') . ' ' . $y;
}

function no_invoice($row) {
    if (!empty($row['no_invoice'])) return $row['no_invoice'];
    $tgl = !empty($row['tanggal_permohonan']) ? strtotime($row['tanggal_permohonan']) : time();
    return 'INV-' . date('Ymd', $tgl) . '-' . str_pad((string)$row['id_permohonan'], 4, '0', STR_PAD_LEFT);
}

function bangun_query($conn, $search_raw, $bulan_int, $tahun_int, $klinik = "") {
    if ($search_raw !== "") { $bulan_int = 0; $tahun_int = 0; }
    $q = "SELECT *, (session_lock IS NOT NULL AND waktu_lock IS NOT NULL AND waktu_lock > (NOW() - INTERVAL 3 MINUTE)) AS _terkunci FROM permohonan WHERE 1=1";
    if ($search_raw !== "") {
        $indo_date_expr = "CONCAT(DATE_FORMAT(tanggal_permohonan, '%d '),
            CASE MONTH(tanggal_permohonan)
                WHEN 1 THEN 'Januari' WHEN 2 THEN 'Februari' WHEN 3 THEN 'Maret'
                WHEN 4 THEN 'April' WHEN 5 THEN 'Mei' WHEN 6 THEN 'Juni'
                WHEN 7 THEN 'Juli' WHEN 8 THEN 'Agustus' WHEN 9 THEN 'September'
                WHEN 10 THEN 'Oktober' WHEN 11 THEN 'November' WHEN 12 THEN 'Desember'
            END,
            DATE_FORMAT(tanggal_permohonan, ' %Y'))";
        foreach (preg_split('/\s+/', $search_raw) as $kata) {
            if ($kata === '') continue;
            $s = mysqli_real_escape_string($conn, addcslashes($kata, '%_'));
            $q .= " AND (nama_klinik LIKE '%$s%' OR nama_pemohon LIKE '%$s%' OR kode_tracking LIKE '%$s%' OR nama_kabupaten LIKE '%$s%' OR status_permohonan LIKE '%$s%' OR CAST(jumlah_permintaan AS CHAR) LIKE '%$s%' OR $indo_date_expr LIKE '%$s%')";
        }
    }
    if ($bulan_int) $q .= " AND MONTH(tanggal_permohonan) = " . (int)$bulan_int;
    if ($tahun_int) $q .= " AND YEAR(tanggal_permohonan) = " . (int)$tahun_int;
    if ($klinik !== "") {
        $k = mysqli_real_escape_string($conn, $klinik);
        $q .= " AND nama_klinik = '$k'";
    }
    return $q . " ORDER BY tanggal_permohonan DESC, id_permohonan DESC";
}

function data_grafik($conn, $bulan_int, $tahun_int, $klinik = "") {
    $pendek = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $awal = strtotime(date('Y-m-01') . ' -11 months');
    $labels = []; $idx = [];
    for ($i = 0; $i < 12; $i++) {
        $t = strtotime(date('Y-m-01', $awal) . " +$i months");
        $idx[date('Y-m', $t)] = $i;
        $labels[] = $pendek[(int)date('n', $t)] . ' ' . date('y', $t);
    }
    $seri = ['menunggu' => array_fill(0, 12, 0), 'diproses' => array_fill(0, 12, 0), 'selesai' => array_fill(0, 12, 0), 'ditolak' => array_fill(0, 12, 0)];
    $mulai = date('Y-m-01', $awal);
    
    $st_q = "SELECT DATE_FORMAT(tanggal_permohonan, '%Y-%m') AS ym, status_permohonan AS st, COUNT(*) AS c
             FROM permohonan WHERE tanggal_permohonan >= ?";
    if ($klinik !== "") {
        $k = mysqli_real_escape_string($conn, $klinik);
        $st_q .= " AND nama_klinik = '$k'";
    }
    $st_q .= " GROUP BY ym, st";
    
    $st = mysqli_prepare($conn, $st_q);
    mysqli_stmt_bind_param($st, 's', $mulai);
    mysqli_stmt_execute($st);
    $res = mysqli_stmt_get_result($st);
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        if (!isset($idx[$r['ym']])) continue;
        $k = $r['st'] === 'Menunggu' ? 'menunggu' : ($r['st'] === 'Diproses' ? 'diproses' : ($r['st'] === 'Ditolak' ? 'ditolak' : 'selesai'));
        $seri[$k][$idx[$r['ym']]] += (int)$r['c'];
    }
    mysqli_stmt_close($st);

    $rasio = ['menunggu' => 0, 'diproses' => 0, 'selesai' => 0, 'ditolak' => 0];
    $q = "SELECT status_permohonan AS st, COUNT(*) AS c FROM permohonan WHERE 1=1";
    if ($bulan_int) $q .= " AND MONTH(tanggal_permohonan) = " . (int)$bulan_int;
    if ($tahun_int) $q .= " AND YEAR(tanggal_permohonan) = " . (int)$tahun_int;
    if ($klinik !== "") {
        $k = mysqli_real_escape_string($conn, $klinik);
        $q .= " AND nama_klinik = '$k'";
    }
    $q .= " GROUP BY status_permohonan";
    $rs = mysqli_query($conn, $q);
    while ($rs && ($r = mysqli_fetch_assoc($rs))) {
        $k = $r['st'] === 'Menunggu' ? 'menunggu' : ($r['st'] === 'Diproses' ? 'diproses' : ($r['st'] === 'Ditolak' ? 'ditolak' : 'selesai'));
        $rasio[$k] += (int)$r['c'];
    }

    return ['labels' => $labels, 'menunggu' => $seri['menunggu'], 'diproses' => $seri['diproses'], 'selesai' => $seri['selesai'], 'ditolak' => $seri['ditolak'],
            'rasio' => [$rasio['menunggu'], $rasio['diproses'], $rasio['selesai'], $rasio['ditolak']]];
}

// ============ RIWAYAT AKTIVITAS + AKUN (tambahan) ============
function pastikan_riwayat($conn) {
    if (!empty($_SESSION['riwayat_ok2'])) return;
    try {
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS riwayat_aktivitas (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $_SESSION['riwayat_ok2'] = true;
    } catch (Throwable $t) { return; }
    // Pencatatan otomatis proses / tolak / selesai lewat trigger database (tanpa mengubah file proses)
    try {
        $r = mysqli_query($conn, "SELECT COUNT(*) c FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_eicv_riwayat_upd2'");
        $ada = $r ? (int)mysqli_fetch_assoc($r)['c'] : 0;
        if (!$ada && cek_kolom_kunci($conn)) {
            mysqli_query($conn, "DROP TRIGGER IF EXISTS trg_eicv_riwayat_upd");
            mysqli_query($conn, "CREATE TRIGGER trg_eicv_riwayat_upd2 AFTER UPDATE ON permohonan FOR EACH ROW
            BEGIN
                IF NOT (OLD.status_permohonan <=> NEW.status_permohonan) THEN
                    INSERT INTO riwayat_aktivitas (aktor, aksi, id_permohonan, kode_tracking, klinik, detail)
                    VALUES (COALESCE(NULLIF(TRIM(@eicv_aktor), ''), NULLIF(TRIM(OLD.sedang_diproses_oleh), ''), NULLIF(TRIM(NEW.sedang_diproses_oleh), ''), 'Admin'),
                            CASE NEW.status_permohonan WHEN 'Selesai' THEN 'selesai' WHEN 'Ditolak' THEN 'tolak' WHEN 'Diproses' THEN 'diproses' ELSE 'status' END,
                            NEW.id_permohonan, NEW.kode_tracking, NEW.nama_klinik,
                            CONCAT(COALESCE(OLD.status_permohonan, '-'), ' -> ', COALESCE(NEW.status_permohonan, '-')));
                ELSEIF NEW.session_lock IS NOT NULL AND NOT (OLD.session_lock <=> NEW.session_lock) THEN
                    INSERT INTO riwayat_aktivitas (aktor, aksi, id_permohonan, kode_tracking, klinik, detail)
                    VALUES (COALESCE(NULLIF(TRIM(@eicv_aktor), ''), NULLIF(TRIM(NEW.sedang_diproses_oleh), ''), 'Admin'), 'proses',
                            NEW.id_permohonan, NEW.kode_tracking, NEW.nama_klinik, 'Membuka untuk diproses');
                END IF;
            END");
        }
    } catch (Throwable $t) { /* tanpa hak TRIGGER: riwayat proses tidak aktif, fitur lain tetap jalan */ }
}
function riwayat_tambah($conn, $aktor, $akun, $aksi, $id, $kode, $klinik, $detail) {
    try {
        $st = mysqli_prepare($conn, "INSERT INTO riwayat_aktivitas (aktor, akun, aksi, id_permohonan, kode_tracking, klinik, detail) VALUES (?,?,?,?,?,?,?)");
        mysqli_stmt_bind_param($st, 'sssisss', $aktor, $akun, $aksi, $id, $kode, $klinik, $detail);
        mysqli_stmt_execute($st); mysqli_stmt_close($st);
    } catch (Throwable $t) {}
}
function aktor_sekarang() {
    // Identitas Admin selalu ditampilkan sebagai Administrator Utama.
    // Jangan gunakan cookie eicv_petugas untuk Admin karena dapat berisi username/nama sesi lama.
    $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
    if (in_array($role, ['admin', 'superadmin'], true)) {
        return 'Administrator Utama';
    }

    // Petugas menggunakan nama lengkap resmi dari tabel akun.
    $p = '';
    $username = trim((string)($_SESSION['admin_username'] ?? ''));
    if ($username !== '') {
        global $conn;
        if ($conn instanceof mysqli) {
            $st = mysqli_prepare($conn, "SELECT nama_lengkap FROM admin WHERE username = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, 's', $username);
                if (mysqli_stmt_execute($st)) {
                    $rs = mysqli_stmt_get_result($st);
                    if ($rs && ($row = mysqli_fetch_assoc($rs))) {
                        $p = trim((string)($row['nama_lengkap'] ?? ''));
                    }
                }
                mysqli_stmt_close($st);
            }
        }
    }
    if ($p === '') $p = trim((string)($_SESSION['nama_lengkap'] ?? ''));
    if ($p === '' && isset($_COOKIE['eicv_petugas'])) {
        $p = trim(preg_replace('/\s+/u', ' ', (string)$_COOKIE['eicv_petugas']));
    }
    if ($p === '') $p = 'Petugas';
    return mb_substr($p, 0, 100);
}
function trigger_riwayat_aktif($conn) {
    try {
        $r = mysqli_query($conn, "SELECT COUNT(*) c FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_eicv_riwayat_upd2'");
        return $r && (int)mysqli_fetch_assoc($r)['c'] > 0;
    } catch (Throwable $t) { return false; }
}
if (isset($_SESSION['admin_logged_in'])) pastikan_riwayat($conn);
// Kolom catatan khusus admin (dijalankan sekali per sesi, tidak mengubah data lama).
if (!empty($_SESSION['admin_logged_in']) && empty($_SESSION['kolom_catatan_internal_ok'])) {
    try {
        $cek_catatan = mysqli_query($conn, "SHOW COLUMNS FROM permohonan LIKE 'catatan_admin'");
        if ($cek_catatan && mysqli_num_rows($cek_catatan) === 0) {
            mysqli_query($conn, "ALTER TABLE permohonan ADD COLUMN catatan_admin TEXT NULL");
        }
        $cek_catatan = mysqli_query($conn, "SHOW COLUMNS FROM permohonan LIKE 'catatan_admin'");
        if ($cek_catatan && mysqli_num_rows($cek_catatan) > 0) $_SESSION['kolom_catatan_internal_ok'] = true;
    } catch (Throwable $ex) { /* SQL manual tersedia di ZIP jika izin ALTER tidak tersedia */ }
}



// Simpan catatan dari popup Dashboard. Tidak mengeksekusi alur permohonan atau PDF.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'simpan_catatan') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $balas = function ($ok, $pesan) {
        echo json_encode(['ok' => $ok, 'pesan' => $pesan], JSON_UNESCAPED_UNICODE);
        exit();
    };
    if (empty($_SESSION['admin_logged_in'])) { http_response_code(401); $balas(false, 'Silakan login kembali.'); }
    if (!in_array(monika_role(), ['admin', 'petugas'], true)) { http_response_code(403); $balas(false, 'Akun tidak memiliki hak untuk mengubah catatan.'); }
    if (!hash_equals((string)$_SESSION['csrf_hapus'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); $balas(false, 'Sesi formulir tidak valid. Muat ulang halaman.');
    }
    $id_cat = filter_var($_POST['id_permohonan'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $isi_cat = trim((string)($_POST['catatan_admin'] ?? ''));
    if (!$id_cat) $balas(false, 'Permohonan tidak valid.');
    if (mb_strlen($isi_cat, 'UTF-8') > 2000) $balas(false, 'Catatan maksimal 2000 karakter.');
    try {
        $cek_lock = mysqli_prepare($conn, 'SELECT session_lock, waktu_lock FROM permohonan WHERE id_permohonan = ? LIMIT 1');
        if (!$cek_lock) throw new RuntimeException('Database tidak siap.');
        mysqli_stmt_bind_param($cek_lock, 'i', $id_cat);
        mysqli_stmt_execute($cek_lock);
        $rs_lock = mysqli_stmt_get_result($cek_lock);
        $row_lock = $rs_lock ? mysqli_fetch_assoc($rs_lock) : null;
        mysqli_stmt_close($cek_lock);
        if (!$row_lock) $balas(false, 'Permohonan tidak ditemukan.');
        $ses_lain = trim((string)($row_lock['session_lock'] ?? ''));
        $waktu_lain = (string)($row_lock['waktu_lock'] ?? '');
        if ($ses_lain !== '' && $ses_lain !== session_id() && $waktu_lain !== '' && time() - strtotime($waktu_lain) <= 5) {
            $balas(false, 'Permohonan sedang dibuka oleh admin lain. Coba beberapa saat lagi.');
        }
        $st_cat = mysqli_prepare($conn, 'UPDATE permohonan SET catatan_admin = ? WHERE id_permohonan = ?');
        if (!$st_cat) throw new RuntimeException('Kolom catatan belum tersedia.');
        mysqli_stmt_bind_param($st_cat, 'si', $isi_cat, $id_cat);
        if (!mysqli_stmt_execute($st_cat)) throw new RuntimeException('Gagal menyimpan ke database.');
        mysqli_stmt_close($st_cat);
        $balas(true, 'Catatan berhasil disimpan.');
    } catch (Throwable $ex) {
        http_response_code(500);
        $balas(false, 'Gagal menyimpan catatan. Periksa kolom catatan_admin pada database.');
    }
}

// --- POST: catat penghapusan & ganti username / password ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi']) && in_array($_POST['aksi'], ['log_hapus', 'ganti_akun'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!isset($_SESSION['admin_logged_in'])) { http_response_code(401); echo '{"ok":false,"pesan":"Sesi berakhir. Silakan login ulang."}'; exit(); }
    if (!hash_equals((string)$_SESSION['csrf_hapus'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); echo '{"ok":false,"pesan":"Sesi formulir tidak valid. Muat ulang halaman."}'; exit(); }
    $akun_now = (string)($_SESSION['admin_username'] ?? '');

    if ($_POST['aksi'] === 'log_hapus') {
        if (!monika_is_admin()) { http_response_code(403); echo '{"ok":false,"pesan":"Hanya Admin yang dapat mencatat penghapusan permohonan."}'; exit(); }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), function ($v) { return $v > 0; })));
        if ($ids) {
            $in = implode(',', $ids);
            $q = mysqli_query($conn, "SELECT id_permohonan, kode_tracking, nama_klinik, status_permohonan FROM permohonan WHERE id_permohonan IN ($in)");
            $aktor = aktor_sekarang();
            while ($q && ($r = mysqli_fetch_assoc($q))) {
                riwayat_tambah($conn, $aktor, $akun_now, 'hapus', (int)$r['id_permohonan'], $r['kode_tracking'], $r['nama_klinik'], 'Status saat dihapus: ' . $r['status_permohonan']);
            }
        }
        echo '{"ok":true}'; exit();
    }

    // ganti_akun
    $kirim = function ($ok, $pesan, $extra = []) { echo json_encode(array_merge(['ok' => $ok, 'pesan' => $pesan], $extra), JSON_UNESCAPED_UNICODE); exit(); };
    if (!empty($_SESSION['akun_kunci']) && $_SESSION['akun_kunci'] > time()) $kirim(false, 'Terlalu banyak percobaan. Coba lagi dalam ' . ($_SESSION['akun_kunci'] - time()) . ' detik.');
    $pw_lama = (string)($_POST['password_lama'] ?? '');
    $u_baru  = trim((string)($_POST['username_baru'] ?? ''));
    $pw_baru = (string)($_POST['password_baru'] ?? '');
    $pw_konf = (string)($_POST['password_konfirmasi'] ?? '');
    if ($pw_lama === '') $kirim(false, 'Password saat ini wajib diisi.');
    if (!preg_match('/^[A-Za-z0-9_.\-]{4,30}$/', $u_baru)) $kirim(false, 'Username 4-30 karakter: huruf, angka, titik, garis bawah, atau strip.');
    if ($pw_baru !== '') {
        if (strlen($pw_baru) < 6) $kirim(false, 'Password baru minimal 6 karakter.');
        if ($pw_baru !== $pw_konf) $kirim(false, 'Konfirmasi password baru tidak sama.');
    }
    try {
        if ($akun_now === '') {
            $stn = mysqli_prepare($conn, "SELECT username FROM admin WHERE nama_lengkap = ? LIMIT 1");
            $nl = (string)($_SESSION['nama_lengkap'] ?? '');
            mysqli_stmt_bind_param($stn, 's', $nl); mysqli_stmt_execute($stn);
            $rn = mysqli_stmt_get_result($stn); $rw = $rn ? mysqli_fetch_assoc($rn) : null;
            $akun_now = (string)($rw['username'] ?? '');
        }
        if ($akun_now === '') $kirim(false, 'Akun tidak ditemukan. Login ulang lalu coba lagi.');
        $st = mysqli_prepare($conn, "SELECT * FROM admin WHERE username = ? LIMIT 1");
        mysqli_stmt_bind_param($st, 's', $akun_now); mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st); $adm = $res ? mysqli_fetch_assoc($res) : null;
        if (!$adm) $kirim(false, 'Akun tidak ditemukan.');
        $tersimpan = (string)$adm['password'];
        $valid = (strpos($tersimpan, '$2y$') === 0 || strpos($tersimpan, '$argon') === 0)
            ? password_verify($pw_lama, $tersimpan)
            : hash_equals(strtolower($tersimpan), md5($pw_lama));
        if (!$valid) {
            $_SESSION['akun_gagal'] = ($_SESSION['akun_gagal'] ?? 0) + 1;
            if ($_SESSION['akun_gagal'] >= 5) { $_SESSION['akun_kunci'] = time() + 60; $_SESSION['akun_gagal'] = 0; }
            usleep(400000);
            $kirim(false, 'Password saat ini salah.');
        }
        $_SESSION['akun_gagal'] = 0;
        if ($u_baru === $akun_now && $pw_baru === '') $kirim(false, 'Tidak ada perubahan untuk disimpan.');
        if ($u_baru !== $akun_now) {
            $cu = mysqli_prepare($conn, "SELECT 1 FROM admin WHERE username = ? LIMIT 1");
            mysqli_stmt_bind_param($cu, 's', $u_baru); mysqli_stmt_execute($cu);
            $rc = mysqli_stmt_get_result($cu);
            if ($rc && mysqli_num_rows($rc) > 0) $kirim(false, 'Username sudah dipakai akun lain.');
        }
        $hash_baru = $tersimpan;
        if ($pw_baru !== '') {
            // pastikan kolom password cukup panjang untuk hash modern
            $kc = mysqli_query($conn, "SHOW COLUMNS FROM admin LIKE 'password'");
            $kr = $kc ? mysqli_fetch_assoc($kc) : null;
            if ($kr && preg_match('/\((\d+)\)/', (string)$kr['Type'], $mm) && (int)$mm[1] < 100) {
                mysqli_query($conn, "ALTER TABLE admin MODIFY password VARCHAR(255) NOT NULL");
            }
            $hash_baru = password_hash($pw_baru, PASSWORD_DEFAULT);
        }
        $up = mysqli_prepare($conn, "UPDATE admin SET username = ?, password = ? WHERE username = ? LIMIT 1");
        mysqli_stmt_bind_param($up, 'sss', $u_baru, $hash_baru, $akun_now); mysqli_stmt_execute($up);
        if (mysqli_stmt_errno($up)) $kirim(false, 'Gagal menyimpan perubahan.');
        $_SESSION['admin_username'] = $u_baru;
        $_SESSION['csrf_hapus'] = $_SESSION['csrf_hapus'];
        $ket = [];
        if ($u_baru !== $akun_now) $ket[] = 'username ' . $akun_now . ' -> ' . $u_baru;
        if ($pw_baru !== '') $ket[] = 'password diganti';
        riwayat_tambah($conn, aktor_sekarang(), $u_baru, 'akun', null, null, null, implode('; ', $ket));
        $kirim(true, 'Akun berhasil diperbarui.', ['username' => $u_baru]);
    } catch (Throwable $t) {
        $kirim(false, 'Terjadi kesalahan saat menyimpan. Coba lagi.');
    }
}

// --- ENDPOINT AJAX (real-time & live search) ---
if (isset($_GET['ajax'])) {
    if (!isset($_SESSION['admin_logged_in'])) {
        http_response_code(401); header('Content-Type: application/json; charset=utf-8'); echo '{"error":"auth"}'; exit();
    }
    $GLOBALS['ada_kunci'] = cek_kolom_kunci($conn);
    session_write_close();
    header('Cache-Control: no-store');
    if ($_GET['ajax'] === 'riwayat') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $mx = mysqli_query($conn, "SELECT COALESCE(MAX(id),0) m FROM riwayat_aktivitas WHERE aksi IN ('selesai','tolak','hapus')");
            $max = $mx ? (int)mysqli_fetch_assoc($mx)['m'] : 0;
            if (isset($_GET['ringkas'])) {
                $since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
                $cq = mysqli_query($conn, "SELECT COUNT(*) c FROM riwayat_aktivitas WHERE id > $since AND aksi IN ('selesai','tolak','hapus')");
                echo json_encode(['max' => $max, 'baru' => $cq ? (int)mysqli_fetch_assoc($cq)['c'] : 0]); exit();
            }
            $rows = [];
            $q = mysqli_query($conn, "SELECT id, waktu, aktor, akun, aksi, id_permohonan, kode_tracking, klinik, detail FROM riwayat_aktivitas WHERE aksi IN ('selesai','tolak','hapus') ORDER BY id DESC LIMIT 300");
            while ($q && ($r = mysqli_fetch_assoc($q))) $rows[] = $r;
            echo json_encode(['max' => $max, 'rows' => $rows, 'trigger' => trigger_riwayat_aktif($conn)], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $t) { echo json_encode(['max' => 0, 'rows' => [], 'trigger' => false]); }
        exit();
    }
    $search_raw = isset($_GET['search']) ? trim($_GET['search']) : "";
    $bulan_int  = isset($_GET['bulan']) && ctype_digit($_GET['bulan']) ? (int)$_GET['bulan'] : 0;
    $tahun_int  = isset($_GET['tahun']) && ctype_digit($_GET['tahun']) ? (int)$_GET['tahun'] : 0;
    $filter_klinik = isset($_GET['klinik']) ? trim($_GET['klinik']) : "";
    if ($bulan_int < 1 || $bulan_int > 12) $bulan_int = 0;
    $result = mysqli_query($conn, bangun_query($conn, $search_raw, $bulan_int, $tahun_int, $filter_klinik));

    if ($_GET['ajax'] === 'sig') {
        $ctx = hash_init('md5'); $total = 0;
        while ($result && ($r = mysqli_fetch_assoc($result))) {
            $total++;
            unset($r['waktu_lock']);
            hash_update($ctx, json_encode($r, JSON_UNESCAPED_UNICODE) . "\n");
        }
        $per = []; 
        $rp = mysqli_query($conn, "SELECT YEAR(tanggal_permohonan) AS y, MONTH(tanggal_permohonan) AS m, COUNT(*) AS c FROM permohonan WHERE tanggal_permohonan IS NOT NULL GROUP BY y, m ORDER BY y DESC, m DESC");
        while ($rp && ($r = mysqli_fetch_assoc($rp))) { if ($r['y'] !== null) $per[(int)$r['y']][] = [(int)$r['m'], (int)$r['c']]; }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['sig' => hash_final($ctx), 'total' => $total, 'periode' => (object)$per, 'grafik' => data_grafik($conn, $bulan_int, $tahun_int, $filter_klinik), 'now' => ['bulan' => date('m'), 'tahun' => date('Y')]]);
        exit();
    }

    $html = '';
    if ($result && mysqli_num_rows($result) > 0) {
        $no = 0; 
        while ($row = mysqli_fetch_assoc($result)) {
            $no++;
            $st = $row['status_permohonan'];
            $cls = $st === 'Menunggu' ? 'st-menunggu' : ($st === 'Diproses' ? 'st-diproses' : ($st === 'Ditolak' ? 'st-ditolak' : 'st-selesai'));
            $lbl = in_array($st, ['Menunggu', 'Diproses', 'Ditolak'], true) ? $st : 'Selesai';
            $tgl_indo = format_tgl_indo($row['tanggal_permohonan'], $nama_bulan);
            $inv = no_invoice($row);
            $nk = kunci_lain($row, $me);

            $html .= '<tr class="data-row" data-status="'.e($lbl).'" data-tgl="'.e(substr((string)$row['tanggal_permohonan'], 0, 10)).'" data-kunci="'.e($nk ?? '').'">
                '.(monika_is_admin() ? '<td class="ps-4 text-center"><input type="checkbox" class="form-check-input cek cek-row" value="'.(int)$row['id_permohonan'].'"></td>' : '').'
                <td class="text-center fw-bold soft small row-no">'.$no.'</td>
                <td class="fw-semibold soft small">'.e($tgl_indo).'</td>
                <td><span class="code-pill">'.e($row['kode_tracking']).'</span></td>
                <td>
                    <div class="fw-bold ink">'.e($row['nama_klinik']).'</div>
                    <div class="soft small">'.e($row['nama_pemohon']).'</div>'.badge_kunci($nk).'
                </td>
                <td><span class="fw-semibold ink">'.(!empty($row['nama_kabupaten']) ? e($row['nama_kabupaten']) : '-').'</span></td>
                <td class="text-center"><span class="num">'.e($row['jumlah_permintaan']).'</span></td>
                <td><span class="badge badge-status '.$cls.'">'.e($lbl).'</span>'.alasan_tolak_html($row).'</td>
                <td class="text-center pe-4"><div class="aksi-cell"><div class="aksi-main">'.tombol_proses($row, $nk).'</div>'.catatan_di_bawah_aksi($row, true).'</div></td>
            </tr>';
        }
    } else {
        $html = '<tr id="empty-state">
            <td colspan="9" class="text-center py-5 soft fw-semibold">
                <div class="py-4">
                    <i class="bi bi-inbox fs-1 d-block mb-3 opacity-50"></i>
                    Belum ada data pengajuan pada periode ini atau hasil pencarian tidak ditemukan.
                </div>
            </td>
        </tr>';
    }
    echo $html;
    exit();
}

if (!isset($_SESSION['admin_logged_in'])) { header("Location: login.php"); exit(); }
$GLOBALS['ada_kunci'] = cek_kolom_kunci($conn);

$search_raw    = isset($_GET['search']) ? trim($_GET['search']) : "";
$search_query  = mysqli_real_escape_string($conn, $search_raw);
$bulan_int     = isset($_GET['bulan']) && ctype_digit($_GET['bulan']) ? (int)$_GET['bulan'] : 0;
$tahun_int     = isset($_GET['tahun']) && ctype_digit($_GET['tahun']) ? (int)$_GET['tahun'] : 0;
$filter_klinik = isset($_GET['klinik']) ? trim($_GET['klinik']) : "";
if ($bulan_int < 1 || $bulan_int > 12) $bulan_int = 0;

$daftar_tahun = [];
$periode = []; 
$rp = mysqli_query($conn, "SELECT YEAR(tanggal_permohonan) AS y, MONTH(tanggal_permohonan) AS m, COUNT(*) AS c
                           FROM permohonan WHERE tanggal_permohonan IS NOT NULL
                           GROUP BY y, m ORDER BY y DESC, m DESC");
while ($rp && ($r = mysqli_fetch_assoc($rp))) {
    if ($r['y'] === null) continue;
    $periode[(int)$r['y']][] = [(int)$r['m'], (int)$r['c']];
    if (!in_array((int)$r['y'], $daftar_tahun, true)) $daftar_tahun[] = (int)$r['y'];
}

// Ambil daftar nama klinik unik untuk dropdown filter
$daftar_klinik = [];
$rk = mysqli_query($conn, "SELECT DISTINCT nama_klinik FROM permohonan WHERE nama_klinik IS NOT NULL AND nama_klinik != '' ORDER BY nama_klinik ASC");
while ($rk && ($r = mysqli_fetch_assoc($rk))) {
    $daftar_klinik[] = $r['nama_klinik'];
}

if (!$bulan_int && !$tahun_int && $search_raw === '') {
    $bulan_int = (int)date('n');
    $tahun_int = (int)date('Y');
}
$filter_bulan = $bulan_int ? sprintf('%02d', $bulan_int) : "";
$filter_tahun = $tahun_int ? (string)$tahun_int : "";

$result = mysqli_query($conn, bangun_query($conn, $search_raw, $bulan_int, $tahun_int, $filter_klinik));
$jumlah_data = $result ? mysqli_num_rows($result) : 0;

$periode_aktif = 'Semua Periode';
if ($bulan_int && $tahun_int)      $periode_aktif = $nama_bulan[$filter_bulan] . ' ' . $filter_tahun;
elseif ($bulan_int)                $periode_aktif = 'Bulan ' . $nama_bulan[$filter_bulan];
elseif ($tahun_int)                $periode_aktif = 'Tahun ' . $filter_tahun;

$export_qs = 'search=' . urlencode($search_raw) . '&bulan=' . $filter_bulan . '&tahun=' . $filter_tahun . '&klinik=' . urlencode($filter_klinik);
$label_tabel = $search_raw !== '' ? 'Hasil pencarian · semua periode' : $periode_aktif;
if ($filter_klinik !== '') $label_tabel .= ' · ' . e($filter_klinik);

$bln_ini = (int)date('n'); $thn_ini = (int)date('Y');
$tahun_tampil = $tahun_int ?: $thn_ini;
$bulan_nav    = $bulan_int ?: $bln_ini;
$tahun_min    = 2000; // Batas navigasi agar tahun-tahun sebelumnya tetap dapat dibuka meskipun belum ada data.
$cnt_bulan = [];
foreach (($periode[$tahun_tampil] ?? []) as [$m, $c]) { $cnt_bulan[$m] = $c; }
$bln_pendek = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$url_thn = function ($t) use ($bulan_nav, $filter_klinik) { return 'dashboard.php?bulan=' . sprintf('%02d', $bulan_nav) . '&tahun=' . (int)$t . '&klinik=' . urlencode($filter_klinik); };

$grafik = data_grafik($conn, $bulan_int, $tahun_int, $filter_klinik);
?>
<!DOCTYPE html>
<html lang="id" data-theme="light" data-bs-theme="light">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - MONIKA</title>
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
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <style>
        :root, [data-theme="light"] {
            --bg: #f8fafc; --surface: rgba(255,255,255,.88); --surface-2: #ffffff; --soft: #f1f5f9;
            --border: #e2e8f0; --text: #1e293b; --muted: #64748b; --primary: #4f46e5;
            --grad: linear-gradient(135deg, #6366f1 0%, #3b82f6 100%);
            --shadow: 0 20px 40px -15px rgba(0,0,0,.07), 0 0 15px rgba(0,0,0,.02);
            --nav: #ffffff; --th: #f8fafc; --row-hover: rgba(99,102,241,.05);
            --aurora1: rgba(99,102,241,.10); --aurora2: rgba(255,126,103,.07);
        }
        [data-theme="dark"] {
            --bg: #0b1020; --surface: rgba(21,27,48,.85); --surface-2: #151b30; --soft: #1b2340;
            --border: #29325a; --text: #e6e9f5; --muted: #98a2c3; --primary: #8b93ff;
            --grad: linear-gradient(135deg, #6366f1 0%, #3b82f6 100%);
            --shadow: 0 20px 40px -15px rgba(0,0,0,.6);
            --nav: #0e1326; --th: #19213d; --row-hover: rgba(139,147,255,.08);
            --aurora1: rgba(99,102,241,.18); --aurora2: rgba(255,126,103,.08);
        }
        html body {
            font-family: 'Plus Jakarta Sans', sans-serif; min-height: 100vh;
            background-color: var(--bg); color: var(--text);
            background-image: radial-gradient(at 0% 0%, var(--aurora1) 0, transparent 50%),
                              radial-gradient(at 100% 100%, var(--aurora2) 0, transparent 50%);
            background-attachment: fixed; transition: background-color .3s, color .3s;
        }
        html body .soft { color: var(--muted) !important; }
        html body .ink  { color: var(--text) !important; }

        .navbar-admin { background: var(--nav);  border-bottom: 1px solid var(--border); }
        .brand-text { background: var(--grad); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
        .user-chip { background: var(--surface-2); border: 1px solid var(--border); }

        .glass-card { background: var(--surface);  border-radius: 24px; border: 1px solid var(--border); box-shadow: var(--shadow); }

        .btn-executive { border-radius: 50px; padding: .65rem 1.5rem; font-weight: 600; font-size: .9rem; transition: all .25s ease; box-shadow: 0 4px 12px rgba(0,0,0,.06); }
        .btn-executive:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(0,0,0,.14); }
        .btn-logout-merah { background-color: #ef4444 !important; color: #ffffff !important; border: 1px solid #dc2626 !important; box-shadow: 0 4px 12px rgba(239, 68, 68, 0.25); }
        .btn-logout-merah:hover { background-color: #dc2626 !important; color: #ffffff !important; transform: translateY(-2px); box-shadow: 0 6px 15px rgba(239, 68, 68, 0.4); }
        .theme-btn { width: 42px; height: 42px; border-radius: 50%; border: 1px solid var(--border); background: var(--surface-2); color: var(--text); display: grid; place-items: center; transition: .25s; }
        .theme-btn:hover { transform: rotate(18deg) scale(1.06); }

        .toolbar { display: flex; gap: 12px; align-items: stretch; flex-wrap: wrap; margin-bottom: 1.5rem; }
        .search-wrapper { flex: 1 1 360px; background: var(--surface-2); border: 1.5px solid var(--border); border-radius: 35px; transition: all .3s; display: flex; align-items: center; padding: 0 14px; }
        .search-wrapper:focus-within { border-color: var(--primary); box-shadow: 0 0 0 4px rgba(99,102,241,.15); }
        .search-wrapper input { border: none !important; background: transparent !important; box-shadow: none !important; padding: .8rem 1rem; font-size: .95rem; color: var(--text); }
        .search-wrapper input::placeholder { color: var(--muted); }

        .table { --bs-table-bg: transparent; --bs-table-color: var(--text); --bs-table-border-color: var(--border); background: transparent; }
        .table th { background: var(--th) !important; border-bottom: 2px solid var(--border); color: var(--muted) !important; font-weight: 700; text-transform: uppercase; font-size: .75rem; letter-spacing: .05em; padding: 1rem; white-space: nowrap; }
        .table td { background: transparent !important; border-bottom: 1px solid var(--border); vertical-align: middle; padding: 1.1rem 1rem; color: var(--text); }
        .cek { width: 18px; height: 18px; cursor: pointer; accent-color: #dc2626; }
        .btn-hapus {
            display:none;
            background: linear-gradient(135deg,#ef4444 0%,#dc2626 55%,#b91c1c 100%) !important;
            background-color:#dc2626 !important;
            background-image:linear-gradient(135deg,#ef4444 0%,#dc2626 55%,#b91c1c 100%) !important;
            color:#fff !important;
            border:1px solid #b91c1c !important;
        }
        .btn-hapus:hover,
        .btn-hapus:focus,
        .btn-hapus:active,
        .btn-hapus.show {
            background:linear-gradient(135deg,#dc2626 0%,#b91c1c 100%) !important;
            background-color:#b91c1c !important;
            background-image:linear-gradient(135deg,#dc2626 0%,#b91c1c 100%) !important;
            color:#fff !important;
            border-color:#991b1b !important;
        }
        .btn-hapus.show { display:inline-flex !important; }
        /* Tombol hapus: melayang di tengah layar, ukuran sama dengan tombol "Ya, Hapus" */
        .btn-hapus.show { position: fixed; left: 0; right: 0; bottom: 36px; margin: 0 auto; width: max-content; z-index: 1045;
            padding: .375rem 1.5rem !important; font-size: 1rem !important; box-shadow: 0 14px 34px -8px rgba(185,28,28,.55) !important;
            animation: hapusMuncul .22s cubic-bezier(.2,.8,.2,1); }
        @keyframes hapusMuncul { from { opacity: 0; transform: translateY(14px) scale(.96); } }
        .data-row.dipilih td { background: rgba(239,68,68,.08) !important; }
        .data-row { transition: background .2s; }
        .data-row:hover td { background: var(--row-hover) !important; }
        .code-pill { background: var(--surface-2); color: var(--text); border: 1px solid var(--border); border-radius: 8px; padding: 5px 10px; font-family: ui-monospace, Consolas, monospace; font-size: .78rem; font-weight: 600; white-space: nowrap; }

/* Kolom Aksi: tombol dan identitas/catatan tersusun rapi dalam satu blok. */
.data-row > td:last-child {
    min-width: 150px;
    text-align: center;
    vertical-align: middle;
}
.aksi-cell {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 5px;
    width: 100%;
    min-width: 0;
}
.aksi-main {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: nowrap;
    gap: 6px;
    width: 100%;
}
.aksi-main > .btn,
.aksi-main > a,
.aksi-main > span {
    flex: 0 0 auto;
    white-space: nowrap;
}
.aksi-main > .d-flex {
    display: flex !important;
    align-items: center;
    justify-content: center;
    flex-wrap: nowrap;
    gap: 6px !important;
    width: 100%;
}
.catatan-mini {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-wrap: nowrap;
    gap: 6px;
    width: auto;
    max-width: 100%;
    min-width: 0;
    margin: 1px auto 0;
    padding: 2px 7px;
    border-radius: 8px;
    color: var(--muted);
    text-align: center;
    font-size: .72rem;
    line-height: 1.35;
}
.catatan-mini-edit {
    flex: 0 0 22px;
    width: 22px;
    height: 22px;
    display: inline-grid;
    place-items: center;
    padding: 0;
    border: 0;
    border-radius: 7px;
    cursor: pointer;
    background: transparent;
    color: var(--primary);
    transition: background .2s, transform .2s;
}
.catatan-mini-edit:hover,
.catatan-mini-edit:focus-visible {
    background: var(--soft);
    transform: scale(1.06);
    outline-offset: 2px;
}
.catatan-mini-edit .bi { font-size: .82rem; }
.catatan-mini-text {
    display: block;
    flex: 0 1 auto;
    min-width: 0;
    max-width: 135px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    overflow-wrap: normal;
    word-break: normal;
}
@media (max-width: 767.98px) {
    .data-row > td:last-child { min-width: 135px; }
    .catatan-mini-text { max-width: 105px; }
    .aksi-main > .btn, .aksi-main > a { padding-left: .8rem !important; padding-right: .8rem !important; }
}
#formCatatanMini textarea { min-height:115px; resize:vertical; background:var(--surface-2); color:var(--text); border-color:var(--border); }
#formCatatanMini textarea:focus { border-color:var(--primary); box-shadow:0 0 0 3px rgba(99,102,241,.15); }
#modalCatatanMini .modal-content { background:var(--surface-2); color:var(--text); border:1px solid var(--border); }
#catatanMiniError { display:none; color:#dc2626; font-weight:600; font-size:.82rem; }
[data-theme="dark"] #catatanMiniError { color:#fca5a5; }
@media (max-width:767.98px) { .catatan-mini { max-width:100%; } }
        .inv-pill { display: inline-flex; align-items: center; gap: 6px; color: var(--primary); background: rgba(99,102,241,.1); border: 1px solid rgba(99,102,241,.25); border-radius: 8px; padding: 5px 10px; font-family: ui-monospace, Consolas, monospace; font-size: .78rem; font-weight: 700; white-space: nowrap; }
        .num { font-weight: 800; color: var(--primary); }

        .badge-status { padding: .5em 1em; font-weight: 700; font-size: .75rem; border-radius: 30px; border: 1px solid transparent; }
        .st-menunggu { background: rgba(245,158,11,.15); color: #b45309; border-color: rgba(245,158,11,.4); }
        .st-diproses { background: rgba(14,165,233,.15); color: #0369a1; border-color: rgba(14,165,233,.4); }
        .st-selesai  { background: rgba(16,185,129,.15); color: #047857; border-color: rgba(16,185,129,.4); }
        .st-ditolak  { background: rgba(239,68,68,.14); color: #b91c1c; border-color: rgba(239,68,68,.45); }
        [data-theme="dark"] .st-ditolak { color: #fca5a5; }
        .alasan-tolak { margin-top: 6px; max-width: 220px; font-size: .72rem; font-weight: 600; color: #b91c1c; display: flex; gap: 5px; align-items: flex-start; line-height: 1.35; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
        .alasan-tolak i { margin-right: 4px; }
        [data-theme="dark"] .alasan-tolak { color: #fca5a5; }

        .live-dot { display:inline-flex; align-items:center; gap:6px; font-size:.7rem; font-weight:700; letter-spacing:.4px; padding:3px 10px; border-radius:50px; margin-left:10px; vertical-align:middle; background:rgba(16,185,129,.14); color:#10b981; }
        .live-dot.off { background:rgba(245,158,11,.15); color:#f59e0b; }
        .data-row.row-baru td { animation: rowBaru 2.6s ease-out; }
        @keyframes rowBaru { 0%{background:rgba(99,102,241,.32)} 100%{background:transparent} }
        .data-row.row-ubah td { animation: rowUbah 1.8s ease-out; }
        @keyframes rowUbah { 0%{background:rgba(245,158,11,.28)} 100%{background:transparent} }
        .live-toast { position:fixed; bottom:24px; right:22px; max-width:min(380px, calc(100vw - 44px)); z-index:4000; display:flex; align-items:center; gap:10px; padding:10px 16px; border-radius:16px; font-weight:700; font-size:.9rem; color:#fff; cursor:pointer; background:linear-gradient(135deg,#6366f1,#06b6d4); box-shadow:0 18px 36px -12px rgba(79,70,229,.6); transform:translateX(130%); visibility:hidden; opacity:0; pointer-events:none; transition:transform .35s cubic-bezier(.2,.8,.2,1), opacity .35s, visibility 0s .35s; }
        .live-toast.show { transform:none; visibility:visible; opacity:1; pointer-events:auto; transition:transform .35s cubic-bezier(.2,.8,.2,1), opacity .35s, visibility 0s; }
    /* Override final untuk tombol Hapus Terpilih agar tidak mewarisi gradien biru tema. */
    #btnHapus,
    #btnHapus.show,
    #btnHapus:hover,
    #btnHapus:focus,
    #btnHapus:active,
    #btnHapus:focus-visible {
        background: linear-gradient(135deg, #ef4444 0%, #dc2626 55%, #b91c1c 100%) !important;
        background-color: #dc2626 !important;
        background-image: linear-gradient(135deg, #ef4444 0%, #dc2626 55%, #b91c1c 100%) !important;
        border: 1px solid #b91c1c !important;
        color: #fff !important;
    }
    #btnHapus:hover { filter: brightness(.94); }
    </style>
<style id="efek">
:root { --bg-2: #eaf0ff; }
[data-theme="dark"] { --bg-2: #111936; }
html body { background-image: none; }
.bg-aurora { position: fixed; inset: 0; z-index: -3; pointer-events: none;
    background:
        radial-gradient(60% 55% at 12% 8%,  rgba(99,102,241,.30) 0%, transparent 60%),
        radial-gradient(55% 50% at 92% 22%, rgba(6,182,212,.26) 0%, transparent 62%),
        radial-gradient(55% 50% at 78% 95%, rgba(52,211,153,.20) 0%, transparent 60%),
        radial-gradient(50% 45% at 8% 88%,  rgba(244,114,182,.16) 0%, transparent 60%),
        linear-gradient(160deg, var(--bg-2), var(--bg) 55%); }
.bg-fade { position: fixed; inset: 0; z-index: -1; pointer-events: none; contain: strict;
    background: radial-gradient(ellipse at 50% 38%, transparent 35%, var(--bg) 110%); opacity: .45; }
.bg-waves { position: fixed; left: 0; right: 0; bottom: 0; height: 30vh; z-index: -2; pointer-events: none; overflow: hidden; contain: strict; }
.bg-waves svg { position: absolute; left: 0; bottom: 0; width: 200%; height: 100%; will-change: transform; }
.bg-waves .w1 { animation: waveX 26s linear infinite; }
.bg-waves .w2 { animation: waveX 38s linear infinite reverse; opacity: .8; }
@keyframes waveX { to { transform: translateX(-50%); } }
</style>
<style id="grafik">
.chart-card { padding: 1.4rem 1.5rem; height: 100%; }
.chart-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 1rem; }
.chart-title { font-weight: 800; font-size: 1rem; color: var(--text); margin: 0; display: flex; align-items: center; gap: 8px; }
.chart-title i { color: var(--primary); }
.chart-sub { font-size: .78rem; color: var(--muted); margin: 2px 0 0; }
.chart-total { font-size: .75rem; font-weight: 800; color: var(--primary); background: var(--soft); border: 1px solid var(--border); border-radius: 30px; padding: 4px 12px; white-space: nowrap; }
/* Grafik: tinggi stabil sejak halaman dibuka, juga ketika sidebar diubah. */
#grafikRow > div { min-width: 0; }
.chart-body { position: relative; width: 100%; min-width: 0; height: 270px; overflow: hidden; }
.donut-wrap { position: relative; width: 100%; min-width: 0; height: 190px; overflow: hidden; }
.chart-body > canvas, .donut-wrap > canvas {
    display: block;
    position: absolute;
    inset: 0;
    width: 100% !important;
    height: 100% !important;
    max-width: 100%;
}
/* Animasi tiap batang dan putaran donat ditangani langsung oleh Chart.js.
   Kanvas memakai dimensi stabil agar tidak tersisa potongan grafik. */
.donut-center { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; pointer-events: none; }
.donut-center b { font-size: 1.9rem; font-weight: 800; color: var(--text); line-height: 1; }
.donut-center span { font-size: .7rem; color: var(--muted); font-weight: 700; text-transform: uppercase; letter-spacing: .06em; margin-top: 4px; }
.legend-status { list-style: none; margin: 1.1rem 0 0; padding: 0; display: grid; gap: 9px; }
.legend-status li { display: flex; align-items: center; gap: 10px; font-size: .86rem; font-weight: 600; color: var(--text); }
.legend-status .dot { width: 10px; height: 10px; border-radius: 50%; flex: none; }
.legend-status .n { margin-left: auto; font-weight: 800; }
.legend-status .p { width: 46px; text-align: right; color: var(--muted); font-weight: 600; }
.chart-msg { height: 100%; display: grid; place-items: center; text-align: center; color: var(--muted); font-size: .85rem; font-weight: 600; }

.nav-bln { display: grid; place-items: center; width: 52px; min-height: 52px; border-radius: 50%; background: var(--surface-2); color: var(--text); border: 1.5px solid var(--border); text-decoration: none; transition: .25s; }
.nav-bln:hover { border-color: var(--primary); color: var(--primary); box-shadow: 0 0 0 4px rgba(99,102,241,.12); transform: translateY(-1px); }
.nav-bln.disabled { opacity: .4; pointer-events: none; }
.table-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 1rem; }
.table-head-title { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; font-weight: 800; font-size: 1.05rem; color: var(--text); }
.table-head-title > i { color: var(--primary); }
.table-head-sep { color: var(--muted); }

.kpi { width: 100%; display: flex; align-items: center; gap: 14px; text-align: left; padding: 16px 18px; background: var(--surface); border: 1.5px solid var(--border); border-radius: 20px; color: var(--text); box-shadow: var(--shadow); cursor: pointer; transition: transform .2s, border-color .2s, box-shadow .2s; }
.kpi:hover { transform: translateY(-2px); border-color: var(--primary); }
.kpi.active { border-color: var(--primary); box-shadow: 0 0 0 4px rgba(99,102,241,.16), var(--shadow); }
.kpi-ico { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; font-size: 1.3rem; flex: none; color: #fff; background: var(--grad); }
.kpi-warn .kpi-ico { background: linear-gradient(135deg, #f59e0b, #f97316); }
.kpi-info .kpi-ico { background: linear-gradient(135deg, #0ea5e9, #3b82f6); }
.kpi-ok   .kpi-ico { background: linear-gradient(135deg, #10b981, #059669); }
.kpi-bad  .kpi-ico { background: linear-gradient(135deg, #f87171, #dc2626); }
.kpi-body { display: flex; flex-direction: column; align-items: center; justify-content: center; flex: 1; min-width: 0; text-align: center; }
.kpi-body .kpi-label, .kpi-body .kpi-num, .kpi-body .kpi-sub { display: block; width: 100%; text-align: center; }
.kpi-total-body { flex: 1; align-items: center; justify-content: center; text-align: center; }
.kpi-total-body .kpi-num, .kpi-total-body .kpi-sub { width: 100%; text-align: center; }
.kpi-label { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); }
.kpi-num { font-size: 1.7rem; line-height: 1.15; font-weight: 800; color: var(--text); }
.kpi-sub { font-size: .74rem; font-weight: 600; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kpi-sub.merah { color: #dc2626; font-weight: 700; }
[data-theme="dark"] .kpi-sub.merah { color: #fca5a5; }
.data-row[data-telat="1"] .st-menunggu { background: rgba(239,68,68,.14); color: #b91c1c; border-color: rgba(239,68,68,.45); }
.data-row[data-telat="1"] .st-menunggu::after { content: " · Terlambat"; }

.bulan-bar { display: flex; align-items: center; gap: 14px; margin-bottom: 1.4rem; flex-wrap: wrap; }
.year-switch { display: flex; align-items: center; gap: 6px; flex: none; }
.year-label { min-width: 64px; text-align: center; font-weight: 800; font-size: 1.05rem; color: var(--text); }
.nav-bln.sm { width: 38px; min-height: 38px; }
.bulan-strip { flex: 1 1 560px; display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 6px; }
.bln-btn { position: relative; display: flex; flex-direction: column; align-items: center; gap: 3px; padding: 9px 4px; border-radius: 14px; background: var(--surface-2); border: 1.5px solid var(--border); color: var(--text); text-decoration: none; font-weight: 700; font-size: .84rem; transition: border-color .2s, transform .2s; }
.bln-btn:hover { border-color: var(--primary); transform: translateY(-1px); color: var(--text); }
.bln-btn .bln-count { font-size: .68rem; font-weight: 700; padding: 1px 8px; border-radius: 20px; background: var(--soft); color: var(--muted); }
.bln-btn.kosong { color: var(--muted); font-weight: 600; }
.bln-btn.depan { opacity: .45; pointer-events: none; cursor: not-allowed; }
.bln-btn.depan:not(.active) { filter: grayscale(.4); }
.bln-btn.kini::after { content: ""; position: absolute; top: 6px; right: 7px; width: 6px; height: 6px; border-radius: 50%; background: #10b981; }
.bln-btn.active { background: var(--grad); border-color: transparent; color: #fff; box-shadow: 0 8px 18px -8px rgba(79,70,229,.6); opacity: 1; }
.bln-btn.active .bln-count { background: rgba(255,255,255,.25); color: #fff; }

.kunci-badge { display: inline-flex; align-items: center; gap: 6px; margin-top: 5px; font-size: .72rem; font-weight: 700; color: #b45309; background: rgba(245,158,11,.15); border: 1px solid rgba(245,158,11,.4); border-radius: 30px; padding: 2px 10px; }
[data-theme="dark"] .kunci-badge { color: #fcd34d; }
.btn-terkunci { background: var(--soft); color: var(--muted); border: 1px solid var(--border); }

.petugas-chip { display: inline-flex; align-items: center; gap: 8px; height: 42px; padding: 0 14px; border-radius: 50px; border: 1px solid var(--border); background: var(--surface-2); color: var(--text); font-weight: 600; font-size: .85rem; cursor: pointer; transition: border-color .2s; }
.petugas-chip:hover { border-color: var(--primary); }
#namaPetugas { max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.petugas-overlay { position: fixed; inset: 0; z-index: 5000; display: grid; place-items: center; padding: 16px; background: rgba(15,23,42,.55); }
.petugas-overlay[hidden] { display: none; }
.petugas-box { width: min(440px, 100%); background: var(--surface-2); color: var(--text); border: 1px solid var(--border); border-radius: 24px; padding: 28px; box-shadow: 0 25px 50px -12px rgba(0,0,0,.4); }
.petugas-ico { width: 52px; height: 52px; border-radius: 16px; display: grid; place-items: center; font-size: 1.5rem; color: #fff; background: var(--grad); margin-bottom: 14px; }
.petugas-box .form-control { background: var(--soft); color: var(--text); border-color: var(--border); border-radius: 14px; padding: .7rem 1rem; }

.cari-bersih { border: 0; background: transparent; color: var(--muted); font-size: 1.15rem; padding: 6px 8px; border-radius: 50%; display: grid; place-items: center; cursor: pointer; }
.cari-bersih:hover { color: #dc2626; }
.cari-bersih[hidden] { display: none; }
.search-wrapper.memuat .bi-search { animation: cariDenyut .55s ease-in-out infinite alternate; }
@keyframes cariDenyut { from { opacity: 1; } to { opacity: .3; } }
mark.cari { background: linear-gradient(120deg, rgba(250,204,21,.65), rgba(251,146,60,.5)); color: #713f12; font-weight: 800; padding: 0 3px; border-radius: 5px; box-shadow: 0 0 0 1px rgba(245,158,11,.35); }
[data-theme="dark"] mark.cari { background: linear-gradient(120deg, rgba(250,204,21,.32), rgba(251,146,60,.28)); color: #fde68a; box-shadow: 0 0 0 1px rgba(250,204,21,.4); }
.data-row.sembunyi-cari { display: none; }

/* Pratinjau dokumen */
#modalLihatPDF .modal-content { display: flex; flex-direction: column; height: 90vh; box-shadow: none; }
#modalLihatPDF .modal-body { flex: 1 1 auto; min-height: 0; height: auto !important; padding: 8px 12px 12px; position: relative; overflow: hidden; }
#frameLihatPDF { display: block; width: 100%; height: 100%; border: 0; border-radius: 0 !important; background: #f8fafc; }
.pdf-memuat { position: absolute; inset: 8px 12px 12px; display: grid; place-items: center; color: var(--muted); font-weight: 700; pointer-events: none; }
.pdf-memuat[hidden] { display: none; }
body.pdf-aktif .bg-waves, body.pdf-aktif .bg-fade { display: none; }
body.pdf-aktif .navbar-brand > div { animation: none; }
.notif-badge { position: absolute; top: -4px; right: -4px; background: #ef4444; color: white; font-size: 0.65rem; font-weight: 800; padding: 2px 5px; border-radius: 10px; border: 2px solid var(--nav); line-height: 1; }
.notif-dropdown { width: 340px; max-height: 420px; overflow-y: auto; box-shadow: var(--shadow); border-radius: 16px; border: 1px solid var(--border); background: var(--surface-2); padding: 0; z-index: 1050; }
.notif-header { padding: 14px 18px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; background: var(--surface-2); z-index: 10; }
.notif-header h6 { margin: 0; font-weight: 800; font-size: 1rem; color: var(--text); }
.notif-header span { font-size: 0.78rem; color: var(--muted); font-weight: 700; }
.notif-item { padding: 14px 18px; border-bottom: 1px solid var(--border); display: flex; gap: 14px; align-items: flex-start; text-decoration: none; transition: background 0.2s; }
.notif-item:hover { background: var(--row-hover); }
.notif-item:last-child { border-bottom: none; }
.notif-icon { width: 36px; height: 36px; border-radius: 50%; background: rgba(245,158,11,.15); color: #d97706; display: grid; place-items: center; flex: none; font-size: 1rem; margin-top: 2px; }
.notif-text { font-size: 0.85rem; color: var(--text); line-height: 1.4; margin-bottom: 6px; }
.notif-text b { font-weight: 700; }
.notif-time { font-size: 0.75rem; color: var(--muted); font-weight: 600; }
.notif-empty { padding: 40px 20px; text-align: center; color: var(--muted); font-size: 0.9rem; font-weight: 600; }
.marker-baru { font-size: 0.65rem; padding: 3px 8px; border-radius: 20px; margin-left: 8px; vertical-align: middle; animation: pulseBaru 2s infinite; }
@keyframes pulseBaru { 0% { box-shadow: 0 0 0 0 rgba(239,68,68,0.4); } 70% { box-shadow: 0 0 0 4px rgba(239,68,68,0); } 100% { box-shadow: 0 0 0 0 rgba(239,68,68,0); } }
</style>

<link rel="stylesheet" href="../assets/css/monika-ui-standard.css?v=4">
</head>
<body>
<div class="bg-aurora"></div>
<div class="bg-waves" aria-hidden="true">
    <svg class="w2" viewBox="0 0 2400 200" preserveAspectRatio="none"><defs><linearGradient id="wg2" x1="0" x2="1"><stop offset="0" stop-color="#6366f1" stop-opacity=".16"/><stop offset=".5" stop-color="#06b6d4" stop-opacity=".16"/><stop offset="1" stop-color="#34d399" stop-opacity=".14"/></linearGradient></defs>
        <path fill="url(#wg2)" d="M0 110 C 200 60 400 160 600 110 S 1000 60 1200 110 S 1600 160 1800 110 S 2200 60 2400 110 V200 H0Z"/></svg>
    <svg class="w1" viewBox="0 0 2400 200" preserveAspectRatio="none"><defs><linearGradient id="wg1" x1="0" x2="1"><stop offset="0" stop-color="#6366f1" stop-opacity=".22"/><stop offset=".5" stop-color="#06b6d4" stop-opacity=".2"/><stop offset="1" stop-color="#f472b6" stop-opacity=".16"/></linearGradient></defs>
        <path fill="url(#wg1)" d="M0 140 C 150 100 350 190 600 140 S 1050 90 1200 140 S 1550 190 1800 140 S 2250 90 2400 140 V200 H0Z"/></svg>
</div>
<div class="bg-fade"></div>

<button type="button" class="side-hamburger" id="sideToggle" aria-label="Buka menu" aria-controls="sideAdmin"><i class="bi bi-list"></i></button>
<div class="side-backdrop" id="sideBackdrop"></div>

<nav class="navbar-admin side-admin" id="sideAdmin" aria-label="Menu utama">
    <div class="side-head">
        <a class="navbar-brand side-brand" href="dashboard.php">
            <svg class="monika-logo" viewBox="0 0 56 56" width="48" height="48" role="img" aria-label="Logo MONIKA">
                <defs>
                    <linearGradient id="mkFace" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#8b7bff"/><stop offset=".45" stop-color="#3b6cf6"/><stop offset="1" stop-color="#06b6d4"/></linearGradient>
                    <linearGradient id="mkSide" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3730a3"/><stop offset="1" stop-color="#1e1b6e"/></linearGradient>
                    <linearGradient id="mkGloss" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".55"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>
                    <linearGradient id="mkM" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#c7d2fe"/></linearGradient>
                    <linearGradient id="mkShine" x1="0" x2="1"><stop offset="0" stop-color="#fff" stop-opacity="0"/><stop offset=".5" stop-color="#fff" stop-opacity=".55"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>
                    <linearGradient id="mkPulse" x1="0" x2="1"><stop offset="0" stop-color="#a5f3fc"/><stop offset="1" stop-color="#6ee7b7"/></linearGradient>
                    <clipPath id="mkClip"><rect x="3" y="2" width="46" height="46" rx="15"/></clipPath>
                </defs>
                <ellipse class="mk-ground" cx="27" cy="53" rx="17" ry="2.4" fill="#1e1b6e" opacity=".35"/>
                <g class="mk-float">
                    <rect x="3" y="8.5" width="46" height="46" rx="15" fill="#1a1760"/>
                    <rect x="3" y="6" width="46" height="46" rx="15" fill="url(#mkSide)"/>
                    <rect x="3" y="2" width="46" height="46" rx="15" fill="url(#mkFace)"/>
                    <g clip-path="url(#mkClip)">
                        <rect x="3" y="2" width="46" height="23" fill="url(#mkGloss)" opacity=".7"/>
                        <rect class="mk-shine" x="-24" y="-4" width="16" height="64" fill="url(#mkShine)" transform="skewX(-18)"/>
                    </g>
                    <rect x="3.8" y="2.8" width="44.4" height="44.4" rx="14.3" fill="none" stroke="#fff" stroke-opacity=".35" stroke-width="1.2"/>
                    <path d="M12.5 29.5 V14 L26 26 L39.5 14 V29.5" fill="none" stroke="#1e1b6e" stroke-opacity=".38" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" transform="translate(0 2.2)"/>
                    <path d="M12.5 29.5 V14 L26 26 L39.5 14 V29.5" fill="none" stroke="url(#mkM)" stroke-width="4.6" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M6 37 H18 L21 32.5 L24.5 41 L28 34 L30.5 37 H46" fill="none" stroke="#fff" stroke-opacity=".22" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                    <path class="mk-pulse" pathLength="100" d="M6 37 H18 L21 32.5 L24.5 41 L28 34 L30.5 37 H46" fill="none" stroke="url(#mkPulse)" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>
                    <circle class="mk-ring" cx="41" cy="11" r="3" fill="#34d399"/>
                    <circle cx="41" cy="11" r="3" fill="#34d399" stroke="#fff" stroke-width="1.2"/>
                </g>
            </svg>
            <span class="brand-text"><b>MONIKA</b></span>
        </a>
        <button type="button" class="side-collapse" id="sideCollapse" title="Perkecil sidebar" aria-label="Perkecil sidebar"><i class="bi bi-list"></i></button>
    </div>

    <div class="side-scroll">
        <div class="side-sec">Menu</div>
        <a href="dashboard.php" class="side-link active" title="Dashboard"><i class="bi bi-grid-1x2-fill"></i><span>Dashboard</span></a>
        <?php if ($MONIKA_ROLE === 'admin'): ?>
        <a href="kelola_klinik.php" class="side-link" title="Kelola Klinik"><i class="bi bi-hospital-fill"></i><span>Kelola Klinik</span></a>
        <?php endif; ?>
        <?php if ($MONIKA_ROLE === 'admin'): ?>
        <a href="lampiran.php" class="side-link" title="Kelola Lampiran"><i class="bi bi-folder2-open"></i><span>Kelola Lampiran</span></a>
        <?php endif; ?>
        <button type="button" class="side-link" id="btnRiwayat" title="Riwayat aktivitas" aria-label="Riwayat aktivitas">
            <i class="bi bi-clock-history"></i><span>Riwayat Aktivitas</span><span class="notif-badge" id="riwayatBadge" hidden>0</span>
        </button>
        <a href="laporan.php" class="side-link" title="Laporan"><i class="bi bi-file-earmark-bar-graph-fill"></i><span>Laporan</span></a>
        <?php if (in_array($MONIKA_ROLE, ['admin', 'petugas', 'arsiparis'], true)): ?>
        <a href="arsip_permohonan.php" class="side-link" title="Berkas Permohonan"><i class="bi bi-archive-fill"></i><span>Berkas Permohonan</span></a>
        <?php endif; ?>
        <?php if ($MONIKA_ROLE === 'admin'): ?>
        <a href="target_kuota_eicv.php" class="side-link" title="Target Kuota EICV"><i class="bi bi-bullseye"></i><span>Target Kuota EICV</span></a>
        <?php endif; ?>
        <?php if ($MONIKA_ROLE === 'admin'): ?>
        <a href="kelola_akun.php" class="side-link" title="Manajemen Akun"><i class="bi bi-people-fill"></i><span>Manajemen Akun</span></a>
        <?php endif; ?>

        <div class="side-sec">Pengaturan</div>
        <button type="button" class="side-link user-chip" id="btnAkun" title="Ganti username &amp; password">
            <i class="bi bi-person-circle"></i>
            <span><?php echo e($_SESSION['nama_lengkap'] ?? 'Admin'); ?></span>
            <i class="bi bi-gear-fill"></i>
        </button>
        <button type="button" id="btnAkunM" hidden aria-hidden="true" tabindex="-1"></button>
        <button type="button" class="side-link theme-btn" id="themeToggle" aria-label="Ganti tema" title="Ganti tema">
            <i id="themeToggleIcon" class="bi bi-moon-stars-fill" aria-hidden="true"></i><span>Ganti Tema</span>
        </button>
    </div>

    <div class="side-foot">
        <a href="logout.php" class="btn btn-executive btn-logout-merah px-4 py-2 small" title="Keluar">
            <i class="bi bi-box-arrow-right me-1"></i><span class="lbl">Keluar</span>
        </a>
    </div>
</nav>

<style>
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
/* ===== TAMPILAN HP / TABLET: rapi, tanpa elemen berantakan ===== */
@media (max-width: 991.98px) {
    .side-admin .notif-dropdown { position: fixed !important; left: 12px !important; right: 12px !important; top: 74px !important; bottom: auto !important;
        width: auto !important; max-width: none; transform: none !important; max-height: 70vh; margin: 0 !important; }
    .side-admin { width: min(300px, 86vw); }
}
@media (max-width: 767.98px) {
    body > .container-fluid { padding-left: 12px !important; padding-right: 12px !important; }
    body > .container-fluid h3 { font-size: 1.25rem; }
    #areaTabelData { padding: 1rem !important; border-radius: 20px; }
    .chart-card { padding: 1rem; }
    .kpi { padding: 12px 14px; gap: 10px; border-radius: 16px; }
    .kpi-num { font-size: 1.35rem; }
    .kpi-sub { font-size: .66rem; }
    .bulan-bar { gap: 10px; }
    .year-switch { width: 100%; justify-content: center; }
    .bulan-strip { flex: 1 1 100%; grid-template-columns: repeat(6, minmax(0, 1fr)); }
    .search-wrapper { flex: 1 1 100%; }
    .btn-hapus.show { bottom: 20px; max-width: calc(100vw - 24px); }
    .live-toast { left: 12px; right: 12px; bottom: 16px; max-width: none; }

    /* Kartu permohonan mobile: posisi kolom stabil untuk Admin dan Petugas. */
    .table-responsive { overflow: visible; }
    .table, .table tbody { display: block; width: 100%; }
    .table thead { display: none; }

    .table tr.data-row {
        display: grid !important;
        grid-template-columns: 24px minmax(0, 1fr) auto;
        grid-template-areas:
            "cek no aksi"
            "tgl tgl tgl"
            "kode kode kode"
            "kl kl kl"
            "kab kab jml"
            "sts sts sts";
        gap: 12px 10px;
        align-items: center;
        padding: 16px !important;
        margin: 0 0 14px !important;
        border: 1px solid var(--border) !important;
        border-radius: 20px !important;
        background: var(--surface-2) !important;
        min-width: 0;
    }
    .table tr.data-row > td {
        display: block !important;
        position: static !important;
        float: none !important;
        width: auto !important;
        min-width: 0 !important;
        max-width: 100% !important;
        padding: 0 !important;
        margin: 0 !important;
        border: 0 !important;
        background: transparent !important;
        text-align: left !important;
        justify-self: stretch;
        align-self: center;
        overflow-wrap: anywhere;
    }
    .table tr.data-row.dipilih { background: rgba(239,68,68,.08) !important; border-color: rgba(239,68,68,.35) !important; }

    /* Admin memiliki checkbox sehingga urutan kolomnya satu posisi lebih maju. */
    .table tr.data-row > td:nth-child(1) { grid-area: cek; }
    .table tr.data-row > td:nth-child(2) { grid-area: no; display: block !important; font-weight: 800; color: var(--muted) !important; }
    .table tr.data-row > td:nth-child(3) { grid-area: tgl; font-size: .78rem; color: var(--muted) !important; }
    .table tr.data-row > td:nth-child(4) { grid-area: kode; }
    .table tr.data-row > td:nth-child(5) { grid-area: kl; }
    .table tr.data-row > td:nth-child(6) { grid-area: kab; }
    .table tr.data-row > td:nth-child(6)::before { content: "Kab/Kota: "; font-size: .75rem; font-weight: 700; color: var(--muted); }
    .table tr.data-row > td:nth-child(7) { grid-area: jml; justify-self: end; text-align: right !important; white-space: nowrap; }
    .table tr.data-row > td:nth-child(7)::before { content: "Jumlah: "; font-size: .75rem; font-weight: 700; color: var(--muted); }
    .table tr.data-row > td:nth-child(8) { grid-area: sts; justify-self: stretch; text-align: left !important; }
    .table tr.data-row > td:nth-child(9) {
        grid-area: aksi;
        justify-self: end;
        align-self: center;
        width: auto !important;
        min-width: 0 !important;
        padding: 0 !important;
        border: 0 !important;
        text-align: right !important;
    }

    /* Petugas/Arsiparis tidak memiliki checkbox: petakan ulang semua kolom. */
    .table tr.data-row:not(:has(> td input.cek-row)) {
        grid-template-columns: 28px minmax(0, 1fr) auto;
    }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(1) { grid-area: no; display: block !important; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(2) { grid-area: tgl; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(3) { grid-area: kode; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(4) { grid-area: kl; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(5) { grid-area: kab; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(5)::before { content: "Kab/Kota: "; font-size: .75rem; font-weight: 700; color: var(--muted); }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(6) { grid-area: jml; justify-self: end; text-align: right !important; white-space: nowrap; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(6)::before { content: "Jumlah: "; font-size: .75rem; font-weight: 700; color: var(--muted); }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(7) { grid-area: sts; }
    .table tr.data-row:not(:has(> td input.cek-row)) > td:nth-child(8) { grid-area: aksi; justify-self: end; }

    .table tr.data-row > td:last-child .aksi-cell {
        display: flex !important;
        flex-direction: column !important;
        align-items: flex-end !important;
        justify-content: flex-start !important;
        gap: 5px !important;
        width: auto !important;
        max-width: min(100%, 240px);
        min-width: 0 !important;
    }
    .table tr.data-row > td:last-child .aksi-main {
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: wrap !important;
        align-items: center !important;
        justify-content: flex-end !important;
        gap: 6px !important;
        width: auto !important;
        max-width: 100%;
    }
    .table tr.data-row > td:last-child .aksi-main > .d-flex {
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: wrap !important;
        justify-content: flex-end !important;
        align-items: center !important;
        gap: 6px !important;
        width: auto !important;
    }
    .table tr.data-row > td:last-child .btn {
        white-space: nowrap;
        margin: 0 !important;
    }
    .table tr.data-row > td:last-child .catatan-mini {
        justify-content: flex-end !important;
        text-align: right !important;
        max-width: 100%;
        margin: 0 !important;
    }
    .table tr.data-row .catatan-mini-text {
        max-width: 145px;
        white-space: normal;
        overflow-wrap: anywhere;
        text-align: right;
    }
    .table tr.data-row .alasan-tolak { max-width: none; }
    .table tr.data-row .kunci-aksi { max-width: none; }
    .table tr.data-row.sembunyi-cari { display: none !important; }
    .table tbody tr:not(.data-row) { display: block; }
    .table tbody tr:not(.data-row) > td { display: block; width: 100%; }
}
@media (max-width: 400px) {
    .bulan-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}

/* Tombol Ganti Tema: satu baris, selebar menu sidebar, konsisten untuk semua role. */
.side-admin .side-link.theme-btn {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    gap: 12px !important;
    width: 100% !important;
    min-width: 0 !important;
    min-height: 42px !important;
    height: auto !important;
    padding: 9px 12px !important;
    margin: 1px 0 !important;
    border: 1px solid var(--border) !important;
    border-radius: 12px !important;
    background: var(--surface-2) !important;
    color: var(--muted) !important;
    box-shadow: none !important;
    transform: none !important;
    text-align: left !important;
}
.side-admin .side-link.theme-btn > i {
    display: block;
    flex: 0 0 22px !important;
    width: 22px !important;
    margin: 0 !important;
    text-align: center !important;
    font-size: 1.1rem !important;
    opacity: 1 !important;
}
.side-admin .side-link.theme-btn > span {
    display: block;
    flex: 1 1 auto !important;
    min-width: 0 !important;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: inherit !important;
}
.side-admin .side-link.theme-btn:hover {
    background: var(--row-hover) !important;
    color: var(--text) !important;
    transform: none !important;
}
.side-admin .side-link.theme-btn:focus-visible {
    outline: 2px solid var(--primary) !important;
    outline-offset: 2px !important;
}
@media (min-width: 992px) {
    html.side-mini .side-admin .side-link.theme-btn {
        justify-content: center !important;
        gap: 0 !important;
        padding: 12px 0 !important;
    }
    html.side-mini .side-admin .side-link.theme-btn > i {
        flex: 0 0 1.4rem !important;
        width: 1.4rem !important;
    }
}


    @media (max-width: 400px) {
        .table tr.data-row { grid-template-columns: 22px minmax(0, 1fr) auto; gap: 10px 8px; padding: 13px !important; }
        .table tr.data-row > td:last-child .aksi-main > .btn,
        .table tr.data-row > td:last-child .aksi-main > a { padding: .45rem .7rem !important; font-size: .78rem !important; }
        .table tr.data-row .code-pill { white-space: normal; overflow-wrap: anywhere; }
    }
</style>

<script>
(function () {
    const body = document.body, tg = document.getElementById('sideToggle'), bd = document.getElementById('sideBackdrop'), side = document.getElementById('sideAdmin');
    const tutup = () => { body.classList.remove('side-open'); tg.setAttribute('aria-expanded', 'false'); };
    tg.addEventListener('click', () => { const o = body.classList.toggle('side-open'); tg.setAttribute('aria-expanded', o ? 'true' : 'false'); });
    bd.addEventListener('click', tutup);
    document.addEventListener('keydown', e => { if (e.key === 'Escape') tutup(); });
    side.addEventListener('click', e => { if (e.target.closest('a.side-link, #btnRiwayat, #btnAkun, #notifToggle')) tutup(); });
    // Perbesar / perkecil sidebar (tersimpan di browser)
    const root = document.documentElement, cb = document.getElementById('sideCollapse');
    const atur = mini => {
        root.classList.toggle('side-mini', mini);
        const t = mini ? 'Perbesar sidebar' : 'Perkecil sidebar'; cb.title = t; cb.setAttribute('aria-label', t);
        try { localStorage.setItem('eicv-side-mini', mini ? '1' : '0'); } catch (e) {}
    };
    let awal = false; try { awal = localStorage.getItem('eicv-side-mini') === '1'; } catch (e) {}
    atur(awal);
    cb.addEventListener('click', () => atur(!root.classList.contains('side-mini')));
})();
</script>


<?php
// Ringkasan Target Kuota EICV: default mengikuti periode kalender Asia/Makassar.
// Admin dapat memilih periode lain hanya untuk pratinjau; role lain selalu melihat periode berjalan.
$tkDashTahunSekarang = (int)date('Y');
$tkDashBulanSekarang = (int)date('n');
$tkDashNamaBulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$tkDashPratinjau = false;
$tkDashTahun = $tkDashTahunSekarang;
$tkDashBulan = $tkDashBulanSekarang;
if (monika_is_admin() && isset($_GET['tk_preview']) && (string)$_GET['tk_preview'] === '1') {
    $tkDashTahunDiminta = filter_var($_GET['tk_tahun'] ?? null, FILTER_VALIDATE_INT);
    $tkDashBulanDiminta = filter_var($_GET['tk_bulan'] ?? null, FILTER_VALIDATE_INT);
    if ($tkDashTahunDiminta !== false && $tkDashTahunDiminta !== null && $tkDashTahunDiminta >= 2000 && $tkDashTahunDiminta <= 65535
        && $tkDashBulanDiminta !== false && $tkDashBulanDiminta !== null && $tkDashBulanDiminta >= 1 && $tkDashBulanDiminta <= 12) {
        $tkDashTahun = (int)$tkDashTahunDiminta;
        $tkDashBulan = (int)$tkDashBulanDiminta;
        $tkDashPratinjau = ($tkDashTahun !== $tkDashTahunSekarang || $tkDashBulan !== $tkDashBulanSekarang);
    }
}
$tkDashTargetTahun = 0; $tkDashTargetBulan = 0;
$tkDashRealisasiTahun = 0; $tkDashRealisasiBulan = 0;
$tkDashCekTabel = mysqli_query($conn, "SHOW TABLES LIKE 'target_kuota_eicv'");
if ($tkDashCekTabel && mysqli_num_rows($tkDashCekTabel) > 0) {
    $tkDashStmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(target_kuota),0) AS target_tahun, COALESCE(SUM(CASE WHEN bulan=? THEN target_kuota ELSE 0 END),0) AS target_bulan FROM target_kuota_eicv WHERE tahun=?");
    if ($tkDashStmt) {
        mysqli_stmt_bind_param($tkDashStmt, 'ii', $tkDashBulan, $tkDashTahun);
        mysqli_stmt_execute($tkDashStmt);
        $tkDashRes = mysqli_stmt_get_result($tkDashStmt);
        if ($tkDashRes && ($tkDashRow = mysqli_fetch_assoc($tkDashRes))) {
            $tkDashTargetTahun = (int)$tkDashRow['target_tahun'];
            $tkDashTargetBulan = (int)$tkDashRow['target_bulan'];
        }
        mysqli_stmt_close($tkDashStmt);
    }
}
$tkDashStmtR = mysqli_prepare($conn, "SELECT COALESCE(SUM(COALESCE(kuota_disetujui,0)),0) AS real_tahun, COALESCE(SUM(CASE WHEN MONTH(tanggal_proses)=? THEN COALESCE(kuota_disetujui,0) ELSE 0 END),0) AS real_bulan FROM permohonan WHERE YEAR(tanggal_proses)=? AND status_permohonan='Selesai' AND kuota_disetujui IS NOT NULL");
if ($tkDashStmtR) {
    mysqli_stmt_bind_param($tkDashStmtR, 'ii', $tkDashBulan, $tkDashTahun);
    mysqli_stmt_execute($tkDashStmtR);
    $tkDashResR = mysqli_stmt_get_result($tkDashStmtR);
    if ($tkDashResR && ($tkDashRowR = mysqli_fetch_assoc($tkDashResR))) {
        $tkDashRealisasiTahun = (int)$tkDashRowR['real_tahun'];
        $tkDashRealisasiBulan = (int)$tkDashRowR['real_bulan'];
    }
    mysqli_stmt_close($tkDashStmtR);
}
$tkDashCapaianTahun = $tkDashTargetTahun > 0 ? round($tkDashRealisasiTahun / $tkDashTargetTahun * 100, 2) : 0;
$tkDashCapaianBulan = $tkDashTargetBulan > 0 ? round($tkDashRealisasiBulan / $tkDashTargetBulan * 100, 2) : 0;
$tkDashStatusTahun = $tkDashTargetTahun <= 0 ? 'empty' : ($tkDashRealisasiTahun >= $tkDashTargetTahun ? 'done' : 'pending');
$tkDashStatusBulan = $tkDashTargetBulan <= 0 ? 'empty' : ($tkDashRealisasiBulan >= $tkDashTargetBulan ? 'done' : 'pending');
$tkDashFmt = function($n) { return number_format((float)$n, 0, ',', '.'); };
?>

<div class="container-fluid px-4 px-md-5 mb-5">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold ink mb-1">Data Pengajuan Masuk<span class="live-dot" id="liveDot">LIVE</span></h3>
            <p class="soft small mb-0">Kelola verifikasi, rekapitulasi, dan monitoring secara terpusat.</p>
        </div>
    </div>

    <!-- KARTU RINGKASAN -->
    <div class="row g-3 mb-4" id="kpiRow">
        <div class="col-6 col-xl">
            <button type="button" class="kpi kpi-total active" data-filter="semua">
                <span class="kpi-ico"><i class="bi bi-inboxes-fill"></i></span>
                <span class="kpi-body"><span class="kpi-label">Total Permohonan</span><b class="kpi-num" id="kpiTotal">–</b><span class="kpi-sub" id="kpiDelta">Total permohonan yang masuk</span></span>
            </button>
        </div>
        <div class="col-6 col-xl">
            <button type="button" class="kpi kpi-warn" data-filter="Menunggu">
                <span class="kpi-ico"><i class="bi bi-hourglass-split"></i></span>
                <span class="kpi-body"><span class="kpi-label">Menunggu</span><b class="kpi-num" id="kpiMenunggu">–</b><span class="kpi-sub" id="kpiTelat">&nbsp;</span></span>
            </button>
        </div>
        <div class="col-6 col-xl">
            <button type="button" class="kpi kpi-info" data-filter="Diproses">
                <span class="kpi-ico"><i class="bi bi-arrow-repeat"></i></span>
                <span class="kpi-body"><span class="kpi-label">Diproses</span><b class="kpi-num" id="kpiDiproses">–</b><span class="kpi-sub">sedang dikerjakan</span></span>
            </button>
        </div>
        <div class="col-6 col-xl">
            <button type="button" class="kpi kpi-ok" data-filter="Selesai">
                <span class="kpi-ico"><i class="bi bi-check2-circle"></i></span>
                <span class="kpi-body"><span class="kpi-label">Selesai</span><b class="kpi-num" id="kpiSelesai">–</b><span class="kpi-sub" id="kpiPersen">&nbsp;</span></span>
            </button>
        </div>
        <div class="col-6 col-xl">
            <button type="button" class="kpi kpi-bad" data-filter="Ditolak">
                <span class="kpi-ico"><i class="bi bi-x-octagon-fill"></i></span>
                <span class="kpi-body"><span class="kpi-label">Ditolak</span><b class="kpi-num" id="kpiDitolak">–</b><span class="kpi-sub" id="kpiTolakSub">&nbsp;</span></span>
            </button>
        </div>
    </div>


    <!-- MONITORING TARGET KUOTA EICV: ringkasan otomatis tahun dan bulan berjalan -->
    <style>
      .tk-dashboard-wrap{margin:0 0 24px}
      .tk-dashboard-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px}
      .tk-dashboard-title{font-size:1.02rem;font-weight:850;color:#1e293b;margin:0}
      .tk-dashboard-period{display:inline-flex;align-items:center;gap:6px;border-radius:30px;padding:7px 12px;background:#dbeafe;color:#1d4ed8;font-weight:800;font-size:.76rem}
      .tk-dashboard-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
      .tk-dashboard-card{position:relative;overflow:hidden;border-radius:17px;padding:15px 17px;border:1px solid transparent;min-height:112px;box-shadow:0 7px 18px rgba(15,23,42,.055)}
      .tk-dashboard-card:after{content:"";position:absolute;width:86px;height:86px;border-radius:50%;right:-28px;top:-34px;background:rgba(255,255,255,.45)}
      .tk-dashboard-card .tk-label{font-size:.74rem;font-weight:800;letter-spacing:.02em;display:block;position:relative;z-index:1}
      .tk-dashboard-card .tk-value{font-size:1.55rem;font-weight:900;line-height:1.2;margin-top:9px;display:block;position:relative;z-index:1;font-variant-numeric:tabular-nums}
      .tk-dashboard-card .tk-note{font-size:.72rem;font-weight:600;margin-top:5px;display:block;position:relative;z-index:1}
      .tk-dashboard-card .tk-icon{position:absolute;right:14px;top:13px;font-size:1.15rem;z-index:1}
      .tk-dashboard-card.tk-purple{background:linear-gradient(125deg,#c7d2fe,#eef2ff);border-color:#818cf8;color:#3730a3}
      .tk-dashboard-card.tk-blue{background:linear-gradient(125deg,#bae6fd,#e0f2fe);border-color:#38bdf8;color:#075985}
      .tk-dashboard-card.tk-green{background:linear-gradient(125deg,#86efac,#dcfce7);border-color:#22c55e;color:#166534}
      .tk-dashboard-card.tk-orange{background:linear-gradient(125deg,#fcd34d,#fef3c7);border-color:#f59e0b;color:#92400e}
      .tk-dashboard-card.tk-gray{background:linear-gradient(125deg,#cbd5e1,#f1f5f9);border-color:#94a3b8;color:#334155}
      .tk-dashboard-card .tk-status{display:inline-flex;align-items:center;gap:5px;border-radius:30px;background:rgba(255,255,255,.72);padding:4px 8px;font-size:.68rem;font-weight:850;margin-top:7px;position:relative;z-index:1}
      .tk-dashboard-actions{margin-top:10px;display:flex;justify-content:flex-end}
      .tk-dashboard-link{font-size:.78rem;font-weight:800;text-decoration:none;border:1px solid #6366f1;color:#4338ca;border-radius:30px;padding:7px 12px;background:#fff}
      .tk-dashboard-link:hover{background:#eef2ff;color:#3730a3}
      @media(max-width:767px){.tk-dashboard-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.tk-dashboard-card{padding:13px;min-height:105px}.tk-dashboard-card .tk-value{font-size:1.35rem}}
      @media(max-width:420px){.tk-dashboard-grid{grid-template-columns:1fr}}
      [data-theme="dark"] .tk-dashboard-title{color:#e5e7eb}
      [data-theme="dark"] .tk-dashboard-card{box-shadow:0 7px 18px rgba(0,0,0,.18)}

      /* MONIKA COLOR REFRESH: kartu monitoring lebih hidup dan punya identitas warna jelas */
      .tk-dashboard-card{border-radius:21px;min-height:122px;padding:17px 19px;box-shadow:0 12px 26px rgba(30,41,59,.10);transition:transform .18s ease,box-shadow .18s ease}
      .tk-dashboard-card:hover{transform:translateY(-2px);box-shadow:0 17px 32px rgba(30,41,59,.15)}
      .tk-dashboard-card:after{width:112px;height:112px;right:-32px;top:-48px;background:rgba(255,255,255,.34)}
      .tk-dashboard-card.tk-purple{background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%);border-color:#6366f1;color:#fff}
      .tk-dashboard-card.tk-blue{background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%);border-color:#0284c7;color:#fff}
      .tk-dashboard-card.tk-green{background:linear-gradient(130deg,#059669 0%,#10b981 48%,#6ee7b7 100%);border-color:#059669;color:#fff}
      .tk-dashboard-card.tk-orange{background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%);border-color:#d97706;color:#fff}
      .tk-dashboard-card.tk-gray{background:linear-gradient(130deg,#475569 0%,#64748b 52%,#cbd5e1 100%);border-color:#64748b;color:#fff}
      .tk-dashboard-card .tk-label,.tk-dashboard-card .tk-value,.tk-dashboard-card .tk-note,.tk-dashboard-card .tk-icon{color:inherit}
      .tk-dashboard-card .tk-icon{font-size:1.25rem;opacity:.95}
      .tk-dashboard-card .tk-status{background:rgba(255,255,255,.88);color:#334155;box-shadow:0 2px 8px rgba(15,23,42,.08)}
      .tk-dashboard-period{background:linear-gradient(110deg,#dbeafe,#ede9fe);color:#4338ca;border:1px solid #c4b5fd;box-shadow:0 5px 14px rgba(99,102,241,.10)}
      .tk-dashboard-link{background:linear-gradient(110deg,#fff,#eef2ff);border-color:#818cf8;color:#4338ca;box-shadow:0 5px 14px rgba(79,70,229,.10)}
      .tk-dashboard-link:hover{background:linear-gradient(110deg,#6366f1,#3b82f6);color:#fff;border-color:transparent}
      [data-theme="dark"] .tk-dashboard-card.tk-purple{background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9);border-color:#818cf8;color:#eef2ff}
      [data-theme="dark"] .tk-dashboard-card.tk-blue{background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490);border-color:#38bdf8;color:#e0f2fe}
      [data-theme="dark"] .tk-dashboard-card.tk-green{background:linear-gradient(130deg,#14532d,#047857 55%,#059669);border-color:#34d399;color:#dcfce7}
      [data-theme="dark"] .tk-dashboard-card.tk-orange{background:linear-gradient(130deg,#78350f,#b45309 55%,#d97706);border-color:#fbbf24;color:#fffbeb}
      [data-theme="dark"] .tk-dashboard-card.tk-gray{background:linear-gradient(130deg,#1e293b,#334155 55%,#475569);border-color:#64748b;color:#f1f5f9}
      [data-theme="dark"] .tk-dashboard-period{background:linear-gradient(110deg,#312e81,#1e3a8a);color:#e0e7ff;border-color:#6366f1}
      [data-theme="dark"] .tk-dashboard-link{background:linear-gradient(110deg,#312e81,#1e3a8a);color:#e0e7ff;border-color:#6366f1}
      /* Angka kartu besar dan rata tengah (sama dengan halaman Target Kuota) */
      .tk-dashboard-card .tk-value{font-size:2.5rem;text-align:center;margin-top:8px;line-height:1.1}
      @media(max-width:767px){.tk-dashboard-card .tk-value{font-size:2.1rem}}
    </style>
    <section class="tk-dashboard-wrap" aria-label="Monitoring Target Kuota EICV">
      <div class="tk-dashboard-head">
        <div>
          <h4 class="tk-dashboard-title"><i class="bi bi-bullseye me-2" style="color:#4f46e5"></i>Monitoring Target Kuota EICV</h4>
          <div class="small soft"><?= $tkDashPratinjau ? 'Pratinjau target dan realisasi periode yang dipilih.' : 'Ringkasan target dan realisasi otomatis berdasarkan periode berjalan.' ?></div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="tk-dashboard-period"><i class="bi bi-calendar3"></i><?=e($tkDashNamaBulan[$tkDashBulan])?> <?=$tkDashTahun?><?= $tkDashPratinjau ? ' • Pratinjau' : '' ?></span>
          <?php if (monika_is_admin()): ?>
          <form method="get" action="dashboard.php" class="d-flex flex-wrap align-items-center gap-2" aria-label="Pratinjau periode monitoring target">
            <input type="hidden" name="tk_preview" value="1">
            <label class="visually-hidden" for="tkDashTahun">Tahun pratinjau</label>
            <input class="form-control form-control-sm" id="tkDashTahun" name="tk_tahun" type="number" min="2000" max="65535" step="1" value="<?=$tkDashTahun?>" style="width:105px" required>
            <label class="visually-hidden" for="tkDashBulan">Bulan pratinjau</label>
            <select class="form-select form-select-sm" id="tkDashBulan" name="tk_bulan" style="width:135px">
              <?php foreach ($tkDashNamaBulan as $nomorBulan => $namaBulan): ?>
              <option value="<?=$nomorBulan?>" <?=$nomorBulan===$tkDashBulan?'selected':''?>><?=e($namaBulan)?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="tk-dashboard-link">Tampilkan</button>
            <?php if ($tkDashPratinjau): ?><a class="tk-dashboard-link" href="dashboard.php">Periode Saat Ini</a><?php endif; ?>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <div class="mb-2 fw-bold small ink">Ringkasan Tahunan <?=$tkDashTahun?></div>
      <div class="tk-dashboard-grid mb-3">
        <div class="tk-dashboard-card tk-purple"><i class="bi bi-bullseye tk-icon"></i><span class="tk-label">Target Tahun <?=$tkDashTahun?></span><strong class="tk-value"><?=$tkDashFmt($tkDashTargetTahun)?></strong><span class="tk-note">Akumulasi target Januari–Desember</span></div>
        <div class="tk-dashboard-card tk-blue"><i class="bi bi-box-arrow-in-down tk-icon"></i><span class="tk-label">Realisasi Tahun <?=$tkDashTahun?></span><strong class="tk-value"><?=$tkDashFmt($tkDashRealisasiTahun)?></strong><span class="tk-note">Total kuota fasyankes berstatus Selesai</span></div>
        <div class="tk-dashboard-card tk-orange"><i class="bi bi-graph-up-arrow tk-icon"></i><span class="tk-label">Capaian Tahun <?=$tkDashTahun?></span><strong class="tk-value"><?=number_format($tkDashCapaianTahun,2,',','.')?>%</strong><span class="tk-status"><?=$tkDashStatusTahun==='done'?'✓ Target tercapai':($tkDashStatusTahun==='pending'?'! Belum tercapai':'• Target belum diisi')?></span></div>
      </div>
      <div class="mb-2 fw-bold small ink">Ringkasan Bulanan — <?=e($tkDashNamaBulan[$tkDashBulan])?> <?=$tkDashTahun?></div>
      <div class="tk-dashboard-grid">
        <div class="tk-dashboard-card tk-purple"><i class="bi bi-calendar-check tk-icon"></i><span class="tk-label">Target <?=e($tkDashNamaBulan[$tkDashBulan])?> <?=$tkDashTahun?></span><strong class="tk-value"><?=$tkDashFmt($tkDashTargetBulan)?></strong><span class="tk-note">Target khusus bulan berjalan</span></div>
        <div class="tk-dashboard-card tk-blue"><i class="bi bi-box-arrow-in-down tk-icon"></i><span class="tk-label">Realisasi <?=e($tkDashNamaBulan[$tkDashBulan])?></span><strong class="tk-value"><?=$tkDashFmt($tkDashRealisasiBulan)?></strong><span class="tk-note">Total kuota selesai bulan ini</span></div>
        <div class="tk-dashboard-card tk-orange"><i class="bi bi-graph-up-arrow tk-icon"></i><span class="tk-label">Capaian <?=e($tkDashNamaBulan[$tkDashBulan])?></span><strong class="tk-value"><?=number_format($tkDashCapaianBulan,2,',','.')?>%</strong><span class="tk-status"><?=$tkDashStatusBulan==='done'?'✓ Target tercapai':($tkDashStatusBulan==='pending'?'! Belum tercapai':'• Target belum diisi')?></span></div>
      </div>
      <?php if (monika_is_admin()): ?>
      <div class="tk-dashboard-actions"><a class="tk-dashboard-link" href="target_kuota_eicv.php"><i class="bi bi-arrow-up-right-square me-1"></i>Kelola Target Kuota EICV</a></div>
      <?php endif; ?>
    </section>

    <!-- GRAFIK -->
    <div class="row g-4 mb-4" id="grafikRow">
        <div class="col-lg-8">
            <div class="glass-card chart-card">
                <div class="chart-head">
                    <div>
                        <h5 class="chart-title"><i class="bi bi-bar-chart-line-fill"></i> Permohonan per Bulan</h5>
                        <p class="chart-sub">12 bulan terakhir, dipisah per status</p>
                    </div>
                    <span class="chart-total" id="totalBulan">Total: 0</span>
                </div>
                <div class="chart-body"><canvas id="chartBulan" role="img"></canvas></div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="glass-card chart-card">
                <div class="chart-head">
                    <div>
                        <h5 class="chart-title"><i class="bi bi-pie-chart-fill"></i> Rasio Status</h5>
                        <p class="chart-sub" id="subRasio"><?php echo e($periode_aktif); ?></p>
                    </div>
                </div>
                <div class="donut-wrap">
                    <canvas id="chartStatus" role="img"></canvas>
                    <div class="donut-center"><b id="donutTotal">0</b><span>Permohonan</span></div>
                </div>
                <ul class="legend-status" id="legendStatus"></ul>
            </div>
        </div>
    </div>

    <!-- AREA TABEL DENGAN ID -->
    <div class="glass-card p-4 p-md-5" id="areaTabelData">
        <!-- NAVIGASI BULAN -->
        <div class="bulan-bar">
            <div class="year-switch">
                <a class="nav-bln sm <?php echo $tahun_tampil > $tahun_min ? '' : 'disabled'; ?>" href="<?php echo $tahun_tampil > $tahun_min ? e($url_thn($tahun_tampil - 1)) : '#'; ?>"><i class="bi bi-chevron-left"></i></a>
                <span class="year-label"><?php echo (int)$tahun_tampil; ?></span>
                <a class="nav-bln sm <?php echo $tahun_tampil < $thn_ini ? '' : 'disabled'; ?>" href="<?php echo $tahun_tampil < $thn_ini ? e($url_thn($tahun_tampil + 1)) : '#'; ?>"><i class="bi bi-chevron-right"></i></a>
            </div>
            <div class="bulan-strip" id="bulanStrip">
                <?php for ($m = 1; $m <= 12; $m++):
                    $bk = sprintf('%02d', $m); $n = $cnt_bulan[$m] ?? 0;
                    $aktif = ($bulan_int === $m && $tahun_int === $tahun_tampil);
                    $depan = ($tahun_tampil > $thn_ini || ($tahun_tampil === $thn_ini && $m > $bln_ini));
                    $kini  = ($tahun_tampil === $thn_ini && $m === $bln_ini);
                ?>
                <a class="bln-btn<?php echo $aktif ? ' active' : ''; ?><?php echo $n ? '' : ' kosong'; ?><?php echo $depan ? ' depan' : ''; ?><?php echo $kini ? ' kini' : ''; ?>"<?php echo $depan ? ' aria-disabled="true" tabindex="-1" title="Bulan ini belum tiba"' : ''; ?>
                   href="<?php echo $depan ? '#' : 'dashboard.php?bulan=' . $bk . '&amp;tahun=' . (int)$tahun_tampil . '&amp;klinik=' . urlencode($filter_klinik); ?>" data-bulan="<?php echo $bk; ?>" data-tahun="<?php echo (int)$tahun_tampil; ?>">
                    <span class="bln-nama"><?php echo e($bln_pendek[$m]); ?></span>
                    <span class="bln-count"><?php echo (int)$n; ?></span>
                </a>
                <?php endfor; ?>
            </div>
        </div>

        <div class="toolbar">
            <?php if (monika_is_admin()): ?>
            <button type="button" id="btnHapus" class="btn btn-executive btn-hapus text-white fw-bold align-items-center gap-2" style="background:linear-gradient(135deg,#ef4444 0%,#dc2626 55%,#b91c1c 100%) !important;background-color:#dc2626 !important;background-image:linear-gradient(135deg,#ef4444 0%,#dc2626 55%,#b91c1c 100%) !important;border:1px solid #b91c1c !important;color:#fff !important;" data-bs-toggle="modal" data-bs-target="#modalHapus">
                <i class="bi bi-trash3-fill"></i> Hapus Terpilih (<span id="jmlPilih">0</span>)
            </button>
            <?php endif; ?>
            <div class="search-wrapper">
                <i class="bi bi-search soft fs-5 ms-2"></i>
                <input type="text" id="liveSearchInput" class="form-control" placeholder="Cari berdasarkan klinik, pemohon, kode tracking, tanggal, bulan, atau tahun..." value="<?php echo e($search_raw); ?>" autocomplete="off">
                <button type="button" id="btnBersih" class="cari-bersih" hidden><i class="bi bi-x-circle-fill"></i></button>
            </div>
        </div>

        <div class="table-head">
            <div class="table-head-title">
                <i class="bi bi-table"></i>
                <span>Data Pemohon</span>
                <span class="table-head-sep">·</span>
                <span id="labelTabel"><?php echo e($label_tabel); ?></span>
                <span class="chart-total"><b id="jmlData"><?php echo (int)$jumlah_data; ?></b> data</span>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <?php if (monika_is_admin()): ?>
                        <th class="ps-4 text-center" style="width:46px"><input type="checkbox" class="form-check-input cek" id="cekSemua"></th>
                        <?php endif; ?>
                        <th class="text-center" style="width:60px">No</th>
                        <th class="text-nowrap">Tgl Permohonan</th>
                        <th>Kode Tracking</th>
                        <th>Klinik / Pemohon</th>
                        <th class="text-nowrap">Kabupaten/Kota</th>
                        <th class="text-center text-nowrap">Jml Permintaan</th>
                        <th>Status</th>
                        <th class="text-center pe-4" style="min-width:170px">Aksi</th>
                    </tr>
                </thead>
                <tbody id="tableBody">
                    <?php if ($result && mysqli_num_rows($result) > 0): ?>
                        <?php $no = 0; while ($row = mysqli_fetch_assoc($result)): $no++; ?>
                        <?php
                            $st = $row['status_permohonan'];
                            $cls = $st === 'Menunggu' ? 'st-menunggu' : ($st === 'Diproses' ? 'st-diproses' : ($st === 'Ditolak' ? 'st-ditolak' : 'st-selesai'));
                            $lbl = in_array($st, ['Menunggu', 'Diproses', 'Ditolak'], true) ? $st : 'Selesai';
                            $tgl_indo = format_tgl_indo($row['tanggal_permohonan'], $nama_bulan);
                            $nk = kunci_lain($row, $me);
                        ?>
                        <tr class="data-row" data-status="<?php echo e($lbl); ?>" data-tgl="<?php echo e(substr((string)$row['tanggal_permohonan'], 0, 10)); ?>" data-kunci="<?php echo e($nk ?? ''); ?>">
                            <?php if (monika_is_admin()): ?>
                            <td class="ps-4 text-center"><input type="checkbox" class="form-check-input cek cek-row" value="<?php echo (int)$row['id_permohonan']; ?>"></td>
                            <?php endif; ?>
                            <td class="text-center fw-bold soft small row-no"><?php echo $no; ?></td>
                            <td class="fw-semibold soft small"><?php echo e($tgl_indo); ?></td>
                            <td><span class="code-pill"><?php echo e($row['kode_tracking']); ?></span></td>
                            <td>
                                <div class="fw-bold ink"><?php echo e($row['nama_klinik']); ?></div>
                                <div class="soft small"><?php echo e($row['nama_pemohon']); ?></div>
                                <?php echo badge_kunci($nk); ?>
                            </td>
                            <td><span class="fw-semibold ink"><?php echo !empty($row['nama_kabupaten']) ? e($row['nama_kabupaten']) : '-'; ?></span></td>
                            <td class="text-center"><span class="num"><?php echo e($row['jumlah_permintaan']); ?></span></td>
                            <td><span class="badge badge-status <?php echo $cls; ?>"><?php echo e($lbl); ?></span><?php echo alasan_tolak_html($row); ?></td>
                            <td class="text-center pe-4">
                                <div class="aksi-cell">
                                    <div class="aksi-main"><?php echo tombol_proses($row, $nk); ?></div>
                                    <?php echo catatan_di_bawah_aksi($row, true); ?>
                                </div>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr id="empty-state">
                            <td colspan="9" class="text-center py-5 soft fw-semibold">
                                <div class="py-4">
                                    <i class="bi bi-inbox fs-1 d-block mb-3 opacity-50"></i>
                                    Belum ada data pengajuan pada periode ini atau hasil pencarian tidak ditemukan.
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>


<!-- EDIT CATATAN ADMIN: popup kecil, khusus admin, tanpa mengubah status permohonan. -->
<div class="modal fade" id="modalCatatanMini" tabindex="-1" aria-labelledby="catatanMiniTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form id="formCatatanMini" class="modal-content rounded-4 shadow-lg" autocomplete="off">
            <input type="hidden" name="aksi" value="simpan_catatan">
            <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf_hapus']); ?>">
            <input type="hidden" name="id_permohonan" id="catatanMiniId" value="">
            <div class="modal-header border-0 pb-0 px-4 pt-4">
                <h5 class="modal-title fw-bold" id="catatanMiniTitle"><i class="bi bi-journal-text me-2" style="color:var(--primary)"></i>Catatan Internal MONIKA</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body px-4">
                <p class="soft small mb-3">Catatan ini dapat dilihat oleh Admin dan Petugas MONIKA, bukan pemohon.</p>
                <label for="catatanMiniInput" class="form-label fw-semibold small">Isi Catatan (opsional)</label>
                <textarea id="catatanMiniInput" name="catatan_admin" class="form-control rounded-3" maxlength="2000" rows="4" placeholder="Contoh: Faktur belum lengkap, perlu konfirmasi klinik."></textarea>
                <div class="small soft mt-2">Kosongkan untuk menghapus catatan.</div>
                <div id="catatanMiniError" class="mt-2" role="alert"></div>
            </div>
            <div class="modal-footer border-0 px-4 pb-4">
                <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Batal</button>
                <button type="submit" id="catatanMiniSimpan" class="btn text-white rounded-pill px-4 fw-bold" style="background:var(--grad)"><i class="bi bi-floppy-fill me-1"></i> Simpan Catatan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL HAPUS -->
<div class="modal fade" id="modalHapus" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="hapus_permohonan.php" class="modal-content rounded-4 border-0 shadow-lg">
            <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf_hapus']); ?>">
            <input type="hidden" name="search" id="hapusSearch" value="">
            <input type="hidden" name="bulan" value="<?php echo e($filter_bulan); ?>">
            <input type="hidden" name="tahun" value="<?php echo e($filter_tahun); ?>">
            <input type="hidden" name="klinik" value="<?php echo e($filter_klinik); ?>">
            <div id="hapusIds"></div>
            <div class="modal-body text-center p-4 p-md-5">
                <div class="mb-3" style="font-size:3rem;color:#dc2626"><i class="bi bi-exclamation-octagon-fill"></i></div>
                <h5 class="fw-bold mb-2">Hapus <span id="hapusJumlah">0</span> data?</h5>
                <p class="soft small mb-4">Data permohonan beserta dokumen terpilih akan dihapus permanen.</p>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-light rounded-pill px-4 fw-semibold" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold"><i class="bi bi-trash3-fill me-1"></i> Ya, Hapus</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- MODAL LIHAT PDF -->
<div class="modal fade" id="modalLihatPDF" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content rounded-4 border-0" style="height: 90vh;">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-pdf-fill text-danger me-2"></i>Pratinjau Dokumen</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="pdf-memuat" id="pdfMemuat" hidden><span><i class="bi bi-arrow-repeat me-2"></i>Memuat dokumen...</span></div>
                <iframe id="frameLihatPDF" src="" title="Pratinjau dokumen"></iframe>
            </div>
        </div>
    </div>
</div>

<style>
.rw-box { width: min(760px, 100%); max-height: min(86vh, 760px); display: flex; flex-direction: column; padding: 0; overflow: hidden; }
.rw-head { display: flex; align-items: center; gap: 12px; padding: 20px 24px 14px; }
.rw-head .petugas-ico { margin: 0; width: 46px; height: 46px; font-size: 1.3rem; flex: none; }
.rw-head h5 { margin: 0; }
.rw-live { display: inline-flex; align-items: center; gap: 6px; font-size: .74rem; color: var(--muted); font-weight: 600; }
.rw-live i { width: 8px; height: 8px; border-radius: 50%; background: #22c55e; display: inline-block; animation: cariDenyut 1s ease-in-out infinite alternate; }
.rw-x { margin-left: auto; border: 0; background: transparent; color: var(--muted); font-size: 1.3rem; width: 38px; height: 38px; border-radius: 50%; cursor: pointer; }
.rw-x:hover { background: var(--soft); color: var(--text); }
.rw-filter { display: flex; gap: 6px; flex-wrap: wrap; padding: 0 24px 12px; }
.rw-chip { border: 1px solid var(--border); background: transparent; color: var(--muted); border-radius: 50px; padding: 5px 14px; font-size: .78rem; font-weight: 700; cursor: pointer; }
.rw-chip.on { background: var(--primary); border-color: var(--primary); color: #fff; }
.rw-warn { margin: 0 24px 10px; padding: 10px 14px; border-radius: 12px; font-size: .8rem; background: rgba(245,158,11,.12); color: #b45309; border: 1px solid rgba(245,158,11,.3); }
.rw-list { overflow-y: auto; padding: 0 24px 8px; flex: 1; overscroll-behavior: contain; }
.rw-item { display: flex; gap: 12px; padding: 12px 0; border-top: 1px solid var(--border); }
.rw-ico { width: 36px; height: 36px; border-radius: 11px; display: grid; place-items: center; flex: none; color: #fff; font-size: 1rem; }
.rw-ico.proses { background: #6366f1; } .rw-ico.diproses { background: #0ea5e9; } .rw-ico.selesai { background: #10b981; }
.rw-ico.tolak { background: #ef4444; } .rw-ico.hapus { background: #b91c1c; } .rw-ico.akun { background: #64748b; } .rw-ico.status { background: #f59e0b; }
.rw-main { min-width: 0; flex: 1; font-size: .88rem; line-height: 1.45; }
.rw-main code { background: var(--soft); color: var(--text); padding: 1px 7px; border-radius: 6px; font-size: .76rem; }
.rw-sub { color: var(--muted); font-size: .78rem; }
.rw-time { color: var(--muted); font-size: .74rem; white-space: nowrap; text-align: right; flex: none; }
.rw-list { contain: layout paint; transform: translateZ(0); -webkit-overflow-scrolling: touch; }
.rw-item { content-visibility: auto; contain-intrinsic-size: auto 68px; }
.rw-ico.notif { background: #f59e0b; }
a.rw-item { text-decoration: none; color: inherit; }
a.rw-item:hover { background: var(--row-hover); }
body.modal-ringan .bg-waves, body.modal-ringan .bg-fade { display: none; }
body.modal-ringan .bg-waves svg { animation: none; }
.rw-kosong { text-align: center; color: var(--muted); padding: 40px 0; font-size: .9rem; }
.rw-foot { padding: 10px 24px 14px; font-size: .74rem; color: var(--muted); border-top: 1px solid var(--border); }
.ak-box .form-label { font-size: .78rem; font-weight: 700; color: var(--muted); margin-bottom: 4px; }
.ak-pw { position: relative; }
.ak-pw .form-control { padding-right: 44px; }
.ak-eye { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); border: 0; background: transparent; color: var(--muted); width: 34px; height: 34px; border-radius: 50%; cursor: pointer; }
.ak-pesan { font-size: .82rem; font-weight: 600; border-radius: 12px; padding: 9px 12px; margin-bottom: 12px; }
.ak-pesan.err { background: rgba(239,68,68,.12); color: #dc2626; }
.ak-pesan.ok { background: rgba(16,185,129,.14); color: #059669; }
.ak-pesan[hidden] { display: none; }
@media (max-width: 576px) { .rw-item { flex-wrap: wrap; } .rw-time { width: 100%; text-align: left; padding-left: 48px; } }
/* ===== Ukuran seragam: Riwayat (Semua/Selesai/Ditolak/Dihapus) & Notifikasi =====
   Kotak tinggi tetap, tiap baris tinggi tetap (64px) -> tampil 10 baris, sisanya digulir. */
.rw-box { height: min(94vh, 830px); max-height: none; }
.rw-list { flex: 1 1 0; min-height: 0; }
.rw-item { box-sizing: border-box; height: 64px; align-items: center; padding: 0; overflow: hidden; content-visibility: visible; contain-intrinsic-size: auto 64px; }
.rw-main { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.rw-main .rw-sub { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.rw-list > .rw-kosong { height: 100%; display: grid; place-items: center; padding: 0; }
@media (max-width: 576px) {
    .rw-box { height: 92vh; }
    .rw-item { height: 84px; flex-wrap: wrap; align-content: center; gap: 2px 12px; }
    .rw-time { padding-left: 48px; }
}
</style>

<!-- RIWAYAT AKTIVITAS -->
<div class="petugas-overlay" id="dlgRiwayat" hidden>
    <div class="petugas-box rw-box" role="dialog" aria-label="Riwayat aktivitas">
        <div class="rw-head">
            <div class="petugas-ico"><i class="bi bi-clock-history"></i></div>
            <div>
                <h5 class="fw-bold">Riwayat Aktivitas</h5>
                <span class="rw-live"><i></i> Selesai, ditolak &amp; dihapus &middot; diperbarui otomatis</span>
            </div>
            <button type="button" class="rw-x" id="rwTutup" aria-label="Tutup"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="rw-filter" id="rwFilter">
            <button type="button" class="rw-chip on" data-f="all">Semua</button>
            <button type="button" class="rw-chip" data-f="selesai">Selesai</button>
            <button type="button" class="rw-chip" data-f="tolak">Ditolak</button>
            <button type="button" class="rw-chip" data-f="hapus">Dihapus</button>
        </div>
        <div class="rw-warn" id="rwWarn" hidden>Pencatatan otomatis proses/tolak/selesai belum aktif karena akun database tidak punya hak TRIGGER. Penghapusan dan penggantian akun tetap tercatat.</div>
        <div class="rw-list" id="rwList"><div class="rw-kosong">Memuat riwayat...</div></div>
        <div class="rw-foot" id="rwFoot">&nbsp;</div>
    </div>
</div>

<!-- NOTIFIKASI (tampilan sama dengan Riwayat) -->
<div class="petugas-overlay" id="dlgNotif" hidden>
    <div class="petugas-box rw-box" role="dialog" aria-label="Notifikasi">
        <div class="rw-head">
            <div class="petugas-ico"><i class="bi bi-bell-fill"></i></div>
            <div>
                <h5 class="fw-bold">Notifikasi</h5>
                <span class="rw-live"><i></i> <span id="notifSub">Terbaru &middot; diperbarui otomatis</span></span>
            </div>
            <button type="button" class="rw-x" id="ntTutup" aria-label="Tutup"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="rw-list" id="notifList">
            <div class="rw-kosong" id="notifEmpty">Belum ada notifikasi baru</div>
        </div>
        <div class="rw-foot">Pendaftaran baru yang masuk akan tampil di sini secara otomatis</div>
    </div>
</div>

<!-- Listener notifikasi tunggal: delegasi capture agar tidak bentrok dengan sidebar / LIVE dashboard. -->
<script>
(function () {
    const dialog = document.getElementById('dlgNotif');
    if (!dialog) return;

    function buka() {
        dialog.hidden = false;
        dialog.removeAttribute('hidden');
        dialog.setAttribute('aria-modal', 'true');
        document.body.classList.add('modal-ringan');
        document.body.style.overflow = 'hidden';
        const badge = document.getElementById('notifCount');
        if (badge) badge.hidden = true;
    }
    function tutup() {
        dialog.hidden = true;
        dialog.setAttribute('hidden', '');
        dialog.removeAttribute('aria-modal');
        document.body.classList.remove('modal-ringan');
        document.body.style.overflow = '';
    }

    document.addEventListener('click', function (event) {
        const trigger = event.target.closest && event.target.closest('#notifToggle');
        if (trigger) {
            event.preventDefault();
            buka();
            return;
        }
        if (event.target.closest && event.target.closest('#ntTutup')) {
            event.preventDefault();
            tutup();
            return;
        }
        if (event.target === dialog) tutup();
        if (event.target.closest && event.target.closest('#notifList a.rw-item')) tutup();
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !dialog.hidden) tutup();
    });
})();
</script>

<!-- Inisialisasi KPI mandiri dari baris permohonan yang sudah dirender server. -->
<script>
(function () {
    function isiKpiAwal() {
        const rows = Array.from(document.querySelectorAll('#tableBody tr.data-row'));
        const c = { Menunggu: 0, Diproses: 0, Selesai: 0, Ditolak: 0 };
        rows.forEach(row => {
            const status = row.dataset.status || '';
            if (Object.prototype.hasOwnProperty.call(c, status)) c[status]++;
        });
        const total = rows.length;
        const set = (id, value) => {
            const el = document.getElementById(id);
            if (el) el.textContent = String(value);
        };
        set('kpiTotal', total);
        set('kpiMenunggu', c.Menunggu);
        set('kpiDiproses', c.Diproses);
        set('kpiSelesai', c.Selesai);
        set('kpiDitolak', c.Ditolak);
        set('kpiTolakSub', total ? (c.Ditolak ? Math.round(c.Ditolak * 100 / total) + '% dari total' : 'tidak ada yang ditolak') : 'belum ada data');
        set('kpiPersen', total ? Math.round(c.Selesai * 100 / total) + '% dari total' : 'belum ada data');
        const telat = rows.filter(row => row.dataset.telat === '1').length;
        set('kpiTelat', telat ? telat + ' terlambat (>3 hari)' : 'tidak ada yang terlambat');
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', isiKpiAwal, { once: true });
    } else {
        isiKpiAwal();
    }
})();
</script>

<!-- GANTI USERNAME & PASSWORD -->
<div class="petugas-overlay" id="dlgAkun" hidden>
    <form class="petugas-box ak-box" id="formAkun" autocomplete="off">
        <input type="hidden" name="aksi" value="ganti_akun">
        <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf_hapus']); ?>">
        <div class="petugas-ico"><i class="bi bi-shield-lock-fill"></i></div>
        <h5 class="fw-bold mb-1">Ganti Username &amp; Password</h5>
        <p class="soft small mb-3">Kosongkan password baru jika hanya ingin mengganti username.</p>
        <div class="ak-pesan" id="akPesan" hidden></div>
        <div class="mb-3">
            <label class="form-label" for="akUser">Username</label>
            <input type="text" class="form-control" id="akUser" name="username_baru" maxlength="30" value="<?php echo e($_SESSION['admin_username'] ?? ''); ?>" autocomplete="off" required>
        </div>
        <div class="mb-3">
            <label class="form-label" for="akLama">Password saat ini</label>
            <div class="ak-pw"><input type="password" class="form-control" id="akLama" name="password_lama" autocomplete="current-password" required><button type="button" class="ak-eye" tabindex="-1" aria-label="Tampilkan"><i class="bi bi-eye-fill"></i></button></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="akBaru">Password baru (opsional)</label>
            <div class="ak-pw"><input type="password" class="form-control" id="akBaru" name="password_baru" minlength="6" autocomplete="new-password"><button type="button" class="ak-eye" tabindex="-1" aria-label="Tampilkan"><i class="bi bi-eye-fill"></i></button></div>
        </div>
        <div class="mb-4">
            <label class="form-label" for="akKonf">Ulangi password baru</label>
            <div class="ak-pw"><input type="password" class="form-control" id="akKonf" name="password_konfirmasi" autocomplete="new-password"><button type="button" class="ak-eye" tabindex="-1" aria-label="Tampilkan"><i class="bi bi-eye-fill"></i></button></div>
        </div>
        <div class="d-flex gap-2 justify-content-end">
            <button type="button" class="btn btn-light rounded-pill px-4 fw-semibold" id="akBatal">Batal</button>
            <button type="submit" class="btn text-white rounded-pill px-4 fw-bold" id="akSimpan" style="background: var(--grad);">Simpan</button>
        </div>
    </form>
</div>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /* ---------- Hapus: catat riwayat lalu kirim ---------- */
    const fh = document.querySelector('#modalHapus form');
    if (fh) fh.addEventListener('submit', function (ev) {
        if (fh.dataset.logged === '1') return;
        ev.preventDefault();
        const fd = new FormData();
        fd.append('aksi', 'log_hapus'); fd.append('csrf', fh.querySelector('[name="csrf"]').value);
        fh.querySelectorAll('input[name="ids[]"]').forEach(i => fd.append('ids[]', i.value));
        const kirim = fetch('dashboard.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
        const batas = new Promise(r => setTimeout(r, 2500));
        Promise.race([kirim, batas]).then(() => { fh.dataset.logged = '1'; fh.submit(); });
    });

    /* ---------- Riwayat ---------- */
    const dlg = $('dlgRiwayat'), list = $('rwList'), badge = $('riwayatBadge'), foot = $('rwFoot');
    const LABEL = { proses: ['bi-hourglass-split', 'membuka untuk diproses'], diproses: ['bi-arrow-repeat', 'mengubah status ke Diproses'],
        selesai: ['bi-check2-circle', 'menyelesaikan'], tolak: ['bi-x-circle', 'menolak'], hapus: ['bi-trash3-fill', 'menghapus'],
        akun: ['bi-person-gear', 'mengganti akun'], status: ['bi-pencil', 'mengubah status'] };
    const BLN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    let data = [], maxId = 0, filter = 'all', terbuka = false, timer = null, ctl = null;
    const kunciSeen = 'eicv-riwayat-seen';
    const baca = () => { try { return parseInt(localStorage.getItem(kunciSeen) || '-1', 10); } catch (e) { return -1; } };
    const tulis = v => { try { localStorage.setItem(kunciSeen, String(v)); } catch (e) {} };
    const wkt = s => { const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || ''); return m ? (+m[3]) + ' ' + BLN[+m[2] - 1] + ' ' + m[1] + ', ' + m[4] + ':' + m[5] : esc(s); };
    const cocok = r => filter === 'all' || (filter === 'proses' ? (r.aksi === 'proses' || r.aksi === 'diproses') : r.aksi === filter);

    const BATCH = 40; let tampil = BATCH;
    function itemHtml(r) {
        const L = LABEL[r.aksi] || LABEL.status;
        let apa = '';
        if (r.aksi === 'akun') apa = ' <span class="rw-sub">' + esc(r.detail || '') + '</span>';
        else apa = ' permohonan <code>' + esc(r.kode_tracking || '-') + '</code>' + (r.klinik ? '<div class="rw-sub" title="' + esc(r.klinik + (r.detail && r.aksi === 'hapus' ? ' \u00b7 ' + r.detail : '')) + '">' + esc(r.klinik) + (r.detail && r.aksi === 'hapus' ? ' &middot; ' + esc(r.detail) : '') + '</div>' : '');
        const akun = '';
        return '<div class="rw-item"><div class="rw-ico ' + esc(r.aksi) + '"><i class="bi ' + L[0] + '"></i></div>' +
            '<div class="rw-main"><b>' + esc(r.aktor) + '</b>' + akun + ' ' + L[1] + apa + '</div>' +
            '<div class="rw-time">' + wkt(r.waktu) + '</div></div>';
    }
    let sigDraw = '';
    function gambar(paksa) {
        const rows = data.filter(cocok);
        const sg = filter + '|' + rows.length + '|' + (rows[0] ? rows[0].id : 0) + '|' + tampil;
        if (!paksa && sg === sigDraw) return;           // tidak ada perubahan: jangan gambar ulang
        sigDraw = sg;
        const top = list.scrollTop;
        if (!rows.length) list.innerHTML = '<div class="rw-kosong">Belum ada aktivitas' + (filter === 'all' ? '' : ' untuk kategori ini') + '.</div>';
        else list.innerHTML = rows.slice(0, tampil).map(itemHtml).join('');
        list.scrollTop = top;
        foot.textContent = data.length + ' catatan terbaru (maks. 300) \u00b7 urut dari yang terbaru';
    }
    list.addEventListener('scroll', () => {
        if (list.scrollTop + list.clientHeight < list.scrollHeight - 240) return;
        const rows = data.filter(cocok);
        if (tampil >= rows.length) return;
        const dari = tampil; tampil = Math.min(rows.length, tampil + BATCH);
        list.insertAdjacentHTML('beforeend', rows.slice(dari, tampil).map(itemHtml).join(''));
        sigDraw = filter + '|' + rows.length + '|' + (rows[0] ? rows[0].id : 0) + '|' + tampil;
    }, { passive: true });

    function tampilBadge(n) { if (n > 0) { badge.textContent = n > 99 ? '99+' : n; badge.hidden = false; } else badge.hidden = true; }

    function muatPenuh() {
        if (ctl) ctl.abort(); ctl = new AbortController();
        return fetch('dashboard.php?ajax=riwayat', { credentials: 'same-origin', cache: 'no-store', signal: ctl.signal })
            .then(r => r.ok ? r.json() : Promise.reject()).then(j => {
                data = j.rows || []; maxId = j.max || 0; $('rwWarn').hidden = j.trigger !== false;
                if (terbuka) { tulis(maxId); tampilBadge(0); gambar(); }
            }).catch(() => {});
    }
    function cekRingkas() {
        if (document.hidden) return;
        let seen = baca();
        fetch('dashboard.php?ajax=riwayat&ringkas=1&since=' + (seen < 0 ? 0 : seen), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.ok ? r.json() : Promise.reject()).then(j => {
                if (seen < 0) { tulis(j.max); seen = j.max; tampilBadge(0); return; }
                if (j.max !== maxId) { maxId = j.max; if (terbuka) muatPenuh(); }
                if (!terbuka) tampilBadge(j.baru);
            }).catch(() => {});
    }
    function jadwal() { clearInterval(timer); timer = setInterval(cekRingkas, terbuka ? 2500 : 6000); }

   const btnRiwayat = $('btnRiwayat');

if (btnRiwayat) {
    btnRiwayat.addEventListener('click', () => {
        terbuka = true;
        dlg.hidden = false;
        document.body.style.overflow = 'hidden';
        document.body.classList.add('modal-ringan');
        tampil = BATCH;
        sigDraw = '';
        muatPenuh();
        jadwal();
    });
}
    function tutup() { terbuka = false; dlg.hidden = true; document.body.style.overflow = ''; document.body.classList.remove('modal-ringan'); if (maxId) tulis(maxId); tampilBadge(0); jadwal(); }
    $('rwTutup').addEventListener('click', tutup);
    dlg.addEventListener('mousedown', e => { if (e.target === dlg) tutup(); });
    $('rwFilter').addEventListener('click', e => {
        const b = e.target.closest('.rw-chip'); if (!b) return;
        filter = b.dataset.f; tampil = BATCH; list.scrollTop = 0; document.querySelectorAll('#rwFilter .rw-chip').forEach(x => x.classList.toggle('on', x === b)); gambar(true);
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { cekRingkas(); if (terbuka) muatPenuh(); } });
    jadwal(); cekRingkas();

    /* ---------- Ganti username & password ---------- */
    const da = $('dlgAkun'), fa = $('formAkun'), pesan = $('akPesan');
    const bukaAkun = () => { pesan.hidden = true; ['akLama', 'akBaru', 'akKonf'].forEach(i => $(i).value = ''); da.hidden = false; setTimeout(() => $('akLama').focus(), 50); };
    const tutupAkun = () => { da.hidden = true; };
    $('btnAkun').addEventListener('click', bukaAkun); $('btnAkunM').addEventListener('click', bukaAkun);
    $('akBatal').addEventListener('click', tutupAkun);
    da.addEventListener('mousedown', e => { if (e.target === da) tutupAkun(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { if (!da.hidden) tutupAkun(); if (!dlg.hidden) tutup(); } });
    fa.querySelectorAll('.ak-eye').forEach(b => b.addEventListener('click', () => {
        const i = b.parentNode.querySelector('input'); const t = i.type === 'password';
        i.type = t ? 'text' : 'password'; b.innerHTML = '<i class="bi ' + (t ? 'bi-eye-slash-fill' : 'bi-eye-fill') + '"></i>';
    }));
    fa.addEventListener('submit', e => {
        e.preventDefault();
        const tampil = (ok, t) => { pesan.className = 'ak-pesan ' + (ok ? 'ok' : 'err'); pesan.textContent = t; pesan.hidden = false; };
        if ($('akBaru').value !== $('akKonf').value) { tampil(false, 'Konfirmasi password baru tidak sama.'); return; }
        const btn = $('akSimpan'); btn.disabled = true;
        fetch('dashboard.php', { method: 'POST', body: new FormData(fa), credentials: 'same-origin' })
            .then(r => r.json().catch(() => ({ ok: false, pesan: 'Respons server tidak valid.' })))
            .then(j => {
                tampil(!!j.ok, j.pesan || '');
                if (j.ok) { ['akLama', 'akBaru', 'akKonf'].forEach(i => $(i).value = ''); if (j.username) $('akUser').value = j.username; setTimeout(tutupAkun, 1400); }
            }).catch(() => tampil(false, 'Tidak dapat terhubung ke server.'))
            .finally(() => { btn.disabled = false; });
    });
})();
</script>

<script>
    const themeToggle = document.getElementById('themeToggle');
    const themeToggleIcon = document.getElementById('themeToggleIcon');
    const syncThemeToggleIcon = () => {
        if (!themeToggleIcon) return;
        const temaAktif = document.documentElement.getAttribute('data-theme') || 'light';
        // Satu ikon saja: tampilkan ikon aksi untuk tema yang akan dipilih.
        themeToggleIcon.className = temaAktif === 'dark' ? 'bi bi-sun-fill' : 'bi bi-moon-stars-fill';
    };
    syncThemeToggleIcon();
    if (themeToggle) themeToggle.addEventListener('click', () => {
        const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        document.documentElement.setAttribute('data-bs-theme', next);
        try { localStorage.setItem('eicv-theme', next); } catch (e) {}
        syncThemeToggleIcon();
    });

    const liveSearchInput = document.getElementById('liveSearchInput');
    const tableBody = document.getElementById('tableBody');
    const btnPdf = document.getElementById('btnExportPdf');
    const btnExcel = document.getElementById('btnExportExcel');
    let BULAN = <?php echo json_encode($filter_bulan); ?>;
    let TAHUN = <?php echo json_encode($filter_tahun); ?>;
    let KLINIK = <?php echo json_encode($filter_klinik); ?>;
    let LABEL_PERIODE = <?php echo json_encode($periode_aktif); ?>;

    // Sinkronisasi URL tombol export agar sesuai dengan pencarian & filter aktif
    function syncLinks() {
        const kw = liveSearchInput.value.trim();
        const q = 'search=' + encodeURIComponent(kw) + '&bulan=' + encodeURIComponent(BULAN) + '&tahun=' + encodeURIComponent(TAHUN) + '&klinik=' + encodeURIComponent(KLINIK);
        if (btnPdf) btnPdf.href = 'export_pdf.php?' + q;
        if (btnExcel) btnExcel.href = 'export_excel.php?' + q;
    }
    syncLinks();

    const NAMA_BULAN = <?php echo json_encode($nama_bulan); ?>;
    const liveDot = document.getElementById('liveDot'), liveToast = document.getElementById('liveToast');
    const setDot = ok => { if (!liveDot) return; liveDot.classList.toggle('off', !ok); liveDot.textContent = ok ? 'LIVE' : 'OFFLINE'; };
    let toastT; function toast(html) { if (!liveToast) return; liveToast.innerHTML = html; liveToast.classList.add('show'); clearTimeout(toastT); toastT = setTimeout(() => liveToast.classList.remove('show'), 5000); }
    if (liveToast) liveToast.addEventListener('click', () => { window.scrollTo({ top: 0, behavior: 'smooth' }); liveToast.classList.remove('show'); });

    const qsBase = () => 'search=' + encodeURIComponent(liveSearchInput.value.trim()) + '&bulan=' + BULAN + '&tahun=' + TAHUN + '&klinik=' + encodeURIComponent(KLINIK);
    const rowsOf = root => Array.from(root.querySelectorAll('.data-row'));
    const keyOf = tr => { const c = tr.querySelector('.cek-row'); if (c) return c.value; const n = tr.querySelector('.catatan-mini-edit'); return n ? (n.dataset.id || null) : (tr.dataset.id || null); };
    const sigOf = tr => { const c = tr.cloneNode(true); const note = c.querySelector('.catatan-mini-edit')?.getAttribute('data-catatan') || ''; c.querySelectorAll('.row-no, input, .kunci-badge').forEach(n => n.remove()); if (c.cells.length) c.cells[c.cells.length - 1].remove(); return c.textContent.replace(/\s+/g, ' ').trim() + '|catatan:' + note; };
    function renumber() { let n = 0; rowsOf(tableBody).forEach(r => { if (r.style.display === 'none' || r.classList.contains('sembunyi-cari')) return; const no = r.querySelector('.row-no'); if (no) no.textContent = ++n; }); }

    const BATAS_TELAT_HARI = 3;
    let PERIODE = <?php echo json_encode((object)$periode); ?>;
    function prevInfo() {
        if (!BULAN || !TAHUN) return null;
        let m = +BULAN - 1, y = +TAHUN; if (m < 1) { m = 12; y--; }
        let t = 0; (PERIODE[y] || []).forEach(([mm, c]) => { if (mm === m) t = c; });
        return { label: NAMA_BULAN[String(m).padStart(2, '0')] + ' ' + y, total: t };
    }
    let filterStatus = 'semua';
    const kartu = Array.from(document.querySelectorAll('#kpiRow .kpi'));
    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };

    function tandaiTelat() {
        const batas = Date.now() - BATAS_TELAT_HARI * 86400000;
        rowsOf(tableBody).forEach(r => {
            const t = Date.parse((r.dataset.tgl || '') + 'T00:00:00');
            r.dataset.telat = (r.dataset.status === 'Menunggu' && t && t < batas) ? '1' : '';
        });
    }
    function perbaruiKpi() {
        const rows = rowsOf(tableBody), c = { Menunggu: 0, Diproses: 0, Selesai: 0, Ditolak: 0 };
        let telat = 0;
        rows.forEach(r => { if (c[r.dataset.status] !== undefined) c[r.dataset.status]++; if (r.dataset.telat === '1') telat++; });
        const total = rows.length;
        setTxt('kpiTotal', total); setTxt('kpiMenunggu', c.Menunggu); setTxt('kpiDiproses', c.Diproses); setTxt('kpiSelesai', c.Selesai); setTxt('kpiDitolak', c.Ditolak);
        setTxt('kpiTolakSub', total ? (c.Ditolak ? Math.round(c.Ditolak * 100 / total) + '% dari total' : 'tidak ada yang ditolak') : 'belum ada data');
        const tl = document.getElementById('kpiTelat');
        tl.textContent = telat ? telat + ' terlambat (>' + BATAS_TELAT_HARI + ' hari)' : 'tidak ada yang terlambat';
        tl.classList.toggle('merah', telat > 0);
        setTxt('kpiPersen', total ? Math.round(c.Selesai * 100 / total) + '% dari total' : 'belum ada data');
        let d = 'Semua periode';
        if (liveSearchInput.value.trim()) d = 'Hasil pencarian';
        else if (prevInfo()) {
            const PV = prevInfo(), sel = total - PV.total;
            d = sel > 0 ? '▲ +' + sel + ' dari ' + PV.label : sel < 0 ? '▼ ' + sel + ' dari ' + PV.label : 'Sama dengan ' + PV.label;
        }
        // Keterangan total dibuat tetap agar selalu tampil di kartu.
    }
    function terapkanFilter() {
        let tampil = 0;
        const rows = rowsOf(tableBody);
        rows.forEach(r => {
            const ok = filterStatus === 'semua' || r.dataset.status === filterStatus;
            r.style.display = ok ? '' : 'none'; if (ok) tampil++;
        });
        let k = document.getElementById('kosong-filter');
        if (rows.length && !tampil) {
            if (!k) {
                k = document.createElement('tr'); k.id = 'kosong-filter';
                k.innerHTML = '<td colspan="9" class="text-center py-5 soft fw-semibold">Tidak ada permohonan berstatus ' + filterStatus + ' pada tampilan ini.</td>';
                tableBody.appendChild(k);
            }
        } else if (k) k.remove();
        kartu.forEach(el => el.classList.toggle('active', el.dataset.filter === filterStatus));
        renumber();
    }
    
    kartu.forEach(el => el.addEventListener('click', () => {
        const f = el.dataset.filter;
        filterStatus = (f !== 'semua' && filterStatus === f) ? 'semua' : f;
        terapkanFilter(); updatePilihan();
        document.getElementById('areaTabelData').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }));
    
    tandaiTelat(); perbaruiKpi(); terapkanFilter();

    const modalLihatPDF = new bootstrap.Modal(document.getElementById('modalLihatPDF'));
    const frameLihatPDF = document.getElementById('frameLihatPDF');

    document.addEventListener('click', function(e) {
        const btnLihat = e.target.closest('.btn-lihat-pdf');
        if (btnLihat) {
            e.preventDefault();
            const pdfUrl = btnLihat.getAttribute('data-pdf-url');
            const urlPdf = pdfUrl + (pdfUrl.indexOf('#') < 0 ? '#navpanes=0&view=FitH' : '');
            document.getElementById('pdfMemuat').hidden = false;
            document.body.classList.add('pdf-aktif');          
            frameLihatPDF.src = urlPdf;
            modalLihatPDF.show();
        }
    });

    frameLihatPDF.addEventListener('load', function () { document.getElementById('pdfMemuat').hidden = true; });
    document.getElementById('modalLihatPDF').addEventListener('hidden.bs.modal', function () {
        frameLihatPDF.src = '';
        document.getElementById('pdfMemuat').hidden = true;
        document.body.classList.remove('pdf-aktif');
        clearTimeout(pollT); tick();                            
    });

    function syncRows(html) {
        const doc = new DOMParser().parseFromString('<table><tbody>' + html + '</tbody></table>', 'text/html');
        const nb = doc.querySelector('tbody'), fresh = rowsOf(nb), have = {};
        let baru = 0, ubah = 0; const namaBaru = [];
        rowsOf(tableBody).forEach(r => { const k = keyOf(r); if (k) have[k] = r; });
        const seen = {}; let prev = null;
        fresh.forEach(fr => {
            const k = keyOf(fr); if (!k) return; seen[k] = true;
            let cur = have[k];
            if (cur) {
                if (cur.__sig === undefined) cur.__sig = sigOf(cur);
                const fs = sigOf(fr);
                if (fs !== cur.__sig) {
                    const old = cur.querySelector('.cek-row'), was = old && old.checked;
                    cur.innerHTML = fr.innerHTML; cur.__sig = fs; cur.dataset.status = fr.dataset.status; cur.dataset.tgl = fr.dataset.tgl; cur.dataset.kunci = fr.dataset.kunci || '';
                    const cb = cur.querySelector('.cek-row'); if (cb && was) cb.checked = true;
                    cur.classList.remove('row-ubah'); void cur.offsetWidth; cur.classList.add('row-ubah'); ubah++;
                }
                if ((cur.dataset.kunci || '') !== (fr.dataset.kunci || '')) {
                    cur.cells[4].innerHTML = fr.cells[4].innerHTML;
                    cur.cells[8].innerHTML = fr.cells[8].innerHTML;
                    cur.dataset.kunci = fr.dataset.kunci || '';
                }
            } else {
                cur = document.importNode(fr, true); cur.__sig = sigOf(fr); cur.classList.add('row-baru'); baru++;
                { const nm = fr.querySelector('.fw-bold.ink'); if (nm) namaBaru.push(nm.textContent.trim()); }
                
                const tdStatus = cur.querySelector('td:nth-child(8)');
                if (tdStatus) {
                    const b = document.createElement('span');
                    b.className = 'badge bg-danger marker-baru';
                    b.textContent = 'Baru';
                    tdStatus.insertBefore(b, tdStatus.childNodes[1] || null);
                }
                
                tableBody.insertBefore(cur, prev ? prev.nextSibling : tableBody.firstChild);
                have[k] = cur;
            }
            const want = prev ? prev.nextSibling : tableBody.firstChild;
            if (want !== cur) tableBody.insertBefore(cur, want);
            prev = cur;
        });
        Object.keys(have).forEach(k => { if (!seen[k]) have[k].remove(); });
        const empty = document.getElementById('empty-state');
        if (fresh.length && empty) empty.remove();
        if (!fresh.length && !empty) { const e = nb.querySelector('#empty-state'); if (e) tableBody.appendChild(document.importNode(e, true)); }
        rowsOf(tableBody).forEach(r => r.classList.remove('sembunyi-cari'));
        tandaiTelat(); perbaruiKpi(); terapkanFilter(); updatePilihan();
        const jd = document.getElementById('jmlData'); if (jd) jd.textContent = fresh.length;
        return { baru, ubah, namaBaru };
    }

    function renderPeriode(per) {
        PERIODE = per;
        document.querySelectorAll('#bulanStrip a[data-bulan]').forEach(a => {
            let c = 0;
            (per[a.dataset.tahun] || []).forEach(([m, n]) => { if (String(m).padStart(2, '0') === a.dataset.bulan) c = n; });
            const el = a.querySelector('.bln-count'); if (el) el.textContent = c;
            a.classList.toggle('kosong', !c);
        });
    }

    const JUDUL_ASLI = document.title;
    let belumDilihat = 0;
    function setBadge() { document.title = (belumDilihat > 0 ? '(' + belumDilihat + ') ' : '') + JUDUL_ASLI; }
    function resetBadge() { if (belumDilihat) { belumDilihat = 0; setBadge(); } }

    const notifList = document.getElementById('notifList');
    const notifEmpty = document.getElementById('notifEmpty');
    const notifCountBadge = document.getElementById('notifCount');
    let unreadNotif = 0;

    function addNotifItem(text) {
        if (notifEmpty) notifEmpty.style.display = 'none';
        const div = document.createElement('a');
        div.href = "#areaTabelData"; 
        div.className = "rw-item";
        const sk = new Date(), jam = String(sk.getHours()).padStart(2, '0') + ':' + String(sk.getMinutes()).padStart(2, '0');
        div.innerHTML = `
            <div class="rw-ico notif"><i class="bi bi-bell-fill"></i></div>
            <div class="rw-main">${text}</div>
            <div class="rw-time">${sk.getDate()} ${['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'][sk.getMonth()]} ${sk.getFullYear()}, ${jam}</div>
        `;
        notifList.insertBefore(div, notifList.firstChild);
        if (notifList.children.length > 21) notifList.lastChild.remove();
        
        unreadNotif++;
        notifCountBadge.textContent = unreadNotif;
        notifCountBadge.hidden = false;
    }

    // Notifikasi ditangani oleh listener tunggal di atas agar tidak ada handler ganda.

    function notifBaru(n, daftar) {
        belumDilihat += n; setBadge();
        if (daftar && daftar.length > 0) {
            daftar.forEach(nama => {
                addNotifItem(`Pendaftaran baru dari <b>${escHtml(nama)}</b> menunggu persetujuan.`);
            });
        } else {
            addNotifItem(`<b>${n}</b> pendaftaran baru masuk menunggu persetujuan.`);
        }
    }
    const escHtml = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Bulan/tahun berjalan menurut server. Saat berganti (mis. 31 Des -> 1 Jan), halaman yang
    // sedang mengikuti periode berjalan dimuat ulang ke periode baru. Pilihan manual pengguna tidak diganggu.
    let NOW = { bulan: <?php echo json_encode(date('m')); ?>, tahun: <?php echo json_encode(date('Y')); ?> };
    function cekGantiBulan(now) {
        if (now.bulan === NOW.bulan && now.tahun === NOW.tahun) return;
        const mengikuti = String(BULAN) === NOW.bulan && String(TAHUN) === NOW.tahun && !liveSearchInput.value.trim();
        if (!mengikuti) { NOW = now; return; }                       // pengguna sedang melihat periode lain
        if (document.querySelector('.cek-row:checked') || document.querySelector('.modal.show')) return;   // tunda, jangan hilangkan pilihan
        NOW = now;
        location.href = 'dashboard.php?bulan=' + now.bulan + '&tahun=' + now.tahun + '&klinik=' + encodeURIComponent(KLINIK);
    }
    let lastSig = null, lastPer = null, busy = false, fails = 0, pollT, searchCtl = null;
    function refreshTable(silent) {
        return fetch('dashboard.php?ajax=1&' + qsBase(), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.text()).then(html => {
                const res = syncRows(html);
                if (liveSearchInput.value.trim()) saringLokal(liveSearchInput.value.trim());   
                if (!silent) {
                    if (res.baru) notifBaru(res.baru, res.namaBaru);
                    if (res.baru) toast('<i class="bi bi-bell-fill"></i> <span>' + res.baru + ' permohonan baru masuk' +
                        (res.namaBaru && res.namaBaru.length ? ' · ' + escHtml(res.namaBaru[0]) + (res.baru > 1 ? ' +' + (res.baru - 1) + ' lainnya' : '') : '') + '</span>');
                    else if (res.ubah) toast('<i class="bi bi-arrow-repeat"></i> ' + res.ubah + ' data diperbarui');
                }
            });
    }
    function tick() {
        if (busy || document.body.classList.contains('pdf-aktif')) return schedule();
        busy = true;
        fetch('dashboard.php?ajax=sig&' + qsBase(), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => { if (r.status === 401) { setDot(false); fails = 99; throw new Error('auth'); } return r.json(); })
            .then(d => {
                setDot(true); fails = 0;
                if (d.now) cekGantiBulan(d.now);
                const per = JSON.stringify(d.periode);
                if (lastPer !== null && per !== lastPer) renderPeriode(d.periode);
                lastPer = per;
                if (d.grafik && window.renderGrafik && !document.hidden) window.renderGrafik(d.grafik);
                if (lastSig === null) { lastSig = d.sig; return; }
                if (d.sig !== lastSig) { lastSig = d.sig; return refreshTable(false); }
            })
            .catch(() => { if (fails < 99) fails++; setDot(false); })
            .then(() => { busy = false; schedule(); });
    }
    function schedule() { clearTimeout(pollT); if (fails >= 99) return; pollT = setTimeout(tick, Math.min((document.hidden ? 6000 : 2500) * (1 + fails), 30000)); }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { resetBadge(); clearTimeout(pollT); tick(); } });
    addEventListener('focus', resetBadge);
    tick();

    // ===== Ganti bulan tanpa memuat ulang halaman (posisi gulir tetap) =====
    function pindahBulan(bln, thn) {
        if (String(BULAN) === bln && String(TAHUN) === thn) return;
        const area = document.getElementById('areaTabelData'), y = window.scrollY;
        if (searchCtl) searchCtl.abort();
        BULAN = bln; TAHUN = thn;
        LABEL_PERIODE = (NAMA_BULAN[bln] || bln) + ' ' + thn;
        document.querySelectorAll('#bulanStrip a[data-bulan]').forEach(a => a.classList.toggle('active', a.dataset.bulan === bln && a.dataset.tahun === thn));
        try { history.replaceState(null, '', 'dashboard.php?bulan=' + bln + '&tahun=' + thn + '&klinik=' + encodeURIComponent(KLINIK)); } catch (e) {}
        document.querySelectorAll('form input[name="bulan"][type="hidden"]').forEach(i => { i.value = bln; });
        document.querySelectorAll('form input[name="tahun"][type="hidden"]').forEach(i => { i.value = thn; });
        syncLinks();
        setTxt('labelTabel', liveSearchInput.value.trim() ? 'Hasil pencarian \u00b7 semua periode' : LABEL_PERIODE);
        area.style.minHeight = area.offsetHeight + 'px';          // cegah halaman menyusut & melompat
        cariBox.classList.add('memuat');
        fetch('dashboard.php?ajax=1&' + qsBase(), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.text()).then(html => {
                if (String(BULAN) !== bln || String(TAHUN) !== thn) return;   // sudah pindah lagi
                tableBody.innerHTML = '';
                syncRows(html);
                tableBody.querySelectorAll('.marker-baru').forEach(n => n.remove());
                tableBody.querySelectorAll('.row-baru').forEach(n => n.classList.remove('row-baru'));
                if (liveSearchInput.value.trim()) saringLokal(liveSearchInput.value.trim());
                const cek = document.getElementById('cekSemua'); if (cek) cek.checked = false;
                updatePilihan();
            })
            .catch(() => {})
            .then(() => {
                cariBox.classList.remove('memuat');
                requestAnimationFrame(() => { area.style.minHeight = ''; window.scrollTo({ top: y, left: 0, behavior: 'instant' }); });
            });
        lastSig = null; clearTimeout(pollT); tick();                // perbarui grafik & ringkasan
    }
    document.getElementById('bulanStrip').addEventListener('click', e => {
        const a = e.target.closest('a[data-bulan]');
        if (!a) return;
        if (a.classList.contains('depan')) { e.preventDefault(); return; }
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button === 1) return;
        e.preventDefault();
        pindahBulan(a.dataset.bulan, a.dataset.tahun);
        a.blur();
    });

    let searchT;
    const btnBersih = document.getElementById('btnBersih'), cariBox = document.querySelector('.search-wrapper');
    const kataKunci = kw => kw.toLowerCase().split(/\s+/).filter(Boolean);

    // Pencarian lokal memakai seluruh kolom informasi, bukan indeks kolom tetap.
    // Ini menjaga hasil tetap benar untuk Admin (ada checkbox) dan Petugas (tanpa checkbox).
    function kolomCari(r) {
        const cells = Array.from(r.cells);
        return cells.slice(1, -1); // abaikan checkbox/nomor paling kiri dan kolom Aksi paling kanan
    }
    function saringLokal(kw) {
        const kata = kataKunci(kw); let n = 0;
        rowsOf(tableBody).forEach(r => {
            const teks = kolomCari(r).map(c => c.textContent).join(' ').toLowerCase();
            const ok = kata.every(k => teks.includes(k));
            r.classList.toggle('sembunyi-cari', !ok); if (ok) n++;
        });
        setTxt('jmlData', n);
        renumber(); updatePilihan();
        sorot(kw);
    }
    function sorot(kw) {
        const kata = kataKunci(kw).sort((a, b) => b.length - a.length).map(k => k.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        rowsOf(tableBody).forEach(r => {
            kolomCari(r).forEach(c => {
                c.querySelectorAll('mark.cari').forEach(m => m.replaceWith(document.createTextNode(m.textContent)));
                c.normalize();
                if (!kata.length || r.classList.contains('sembunyi-cari')) return;
                const re = new RegExp('(' + kata.join('|') + ')', 'gi');
                const w = document.createTreeWalker(c, NodeFilter.SHOW_TEXT), list = [];
                while (w.nextNode()) list.push(w.currentNode);
                list.forEach(t => {
                    if (!re.test(t.nodeValue)) return; re.lastIndex = 0;
                    const f = document.createDocumentFragment(); let last = 0, m;
                    while ((m = re.exec(t.nodeValue))) {
                        if (!m[0]) { re.lastIndex++; continue; }
                        f.appendChild(document.createTextNode(t.nodeValue.slice(last, m.index)));
                        const mk = document.createElement('mark'); mk.className = 'cari'; mk.textContent = m[0]; f.appendChild(mk);
                        last = m.index + m[0].length;
                    }
                    f.appendChild(document.createTextNode(t.nodeValue.slice(last)));
                    t.parentNode.replaceChild(f, t);
                });
            });
        });
    }
    function jalankanCari() {
        if (searchCtl) searchCtl.abort();
        searchCtl = new AbortController();
        lastSig = null;
        cariBox.classList.add('memuat');
        fetch('dashboard.php?ajax=1&' + qsBase(), { credentials: 'same-origin', cache: 'no-store', signal: searchCtl.signal })
            .then(r => r.text()).then(html => { syncRows(html); saringLokal(liveSearchInput.value.trim()); cariBox.classList.remove('memuat'); })
            .catch(err => { if (!err || err.name !== 'AbortError') cariBox.classList.remove('memuat'); });
    }
    liveSearchInput.addEventListener('input', function () {
        const kw = liveSearchInput.value.trim();
        if (searchCtl) searchCtl.abort();
        btnBersih.hidden = !kw;
        syncLinks(); perbaruiKpi();
        setTxt('labelTabel', kw ? 'Hasil pencarian · semua periode' : LABEL_PERIODE);
        saringLokal(kw);
        clearTimeout(searchT);
        searchT = setTimeout(jalankanCari, 90);
    });
    btnBersih.addEventListener('click', () => { liveSearchInput.value = ''; liveSearchInput.dispatchEvent(new Event('input')); liveSearchInput.focus(); });
    btnBersih.hidden = !liveSearchInput.value.trim();

    const cekSemua = document.getElementById('cekSemua');
    const btnHapus = document.getElementById('btnHapus');
    const rowsCek = () => Array.from(document.querySelectorAll('.cek-row'));
    const terlihat = c => { const tr = c.closest('tr'); return tr && tr.style.display !== 'none' && !tr.classList.contains('sembunyi-cari'); };
    
    function updatePilihan() {
        const dipilih = rowsCek().filter(c => c.checked && terlihat(c));
        rowsCek().forEach(c => {
            if (c.closest('tr')) c.closest('tr').classList.toggle('dipilih', c.checked);
        });
        const jumlahPilih = document.getElementById('jmlPilih');
        if (jumlahPilih) jumlahPilih.textContent = dipilih.length;
        if (btnHapus) btnHapus.classList.toggle('show', dipilih.length > 0);
        const vis = rowsCek().filter(terlihat);
        if (cekSemua) {
            // Checkbox header hanya tercentang jika SEMUA baris yang terlihat dipilih.
            // Saat hanya satu/beberapa baris dipilih, checkbox header tetap kosong
            // (tidak menampilkan tanda minus/indeterminate).
            cekSemua.checked = vis.length > 0 && vis.every(c => c.checked);
            cekSemua.indeterminate = false;
        }
    }

    // Listener pilihan dipasang terpisah dari checkbox "pilih semua",
    // sehingga checkbox per baris tetap bekerja pada tabel awal maupun hasil AJAX.
    document.addEventListener('change', e => {
        if (e.target && e.target.matches('.cek-row')) updatePilihan();
    });

    if (cekSemua) {
        cekSemua.addEventListener('change', () => {
            rowsCek().filter(terlihat).forEach(c => c.checked = cekSemua.checked);
            updatePilihan();
        });
    }

    const modalHapus = document.getElementById('modalHapus');
    if (modalHapus) {
        modalHapus.addEventListener('show.bs.modal', () => {
            const dipilih = rowsCek().filter(c => c.checked && terlihat(c));
            const jumlah = document.getElementById('hapusJumlah');
            const inputSearch = document.getElementById('hapusSearch');
            const wadahIds = document.getElementById('hapusIds');
            if (jumlah) jumlah.textContent = dipilih.length;
            if (inputSearch) inputSearch.value = liveSearchInput.value.trim();
            if (wadahIds) {
                wadahIds.innerHTML = dipilih.map(c => '<input type="hidden" name="ids[]" value="' + c.value + '">').join('');
            }
        });
    }

    // Sinkronkan keadaan tombol saat halaman pertama kali dibuka.
    updatePilihan();
</script>

<!-- Handler mandiri tombol hapus Admin: tidak bergantung pada script LIVE dashboard -->
<script>
(function () {
    function pasangAksiHapus() {
        const tombol = document.getElementById('btnHapus');
        if (!tombol) return; // bukan Admin
        const jumlah = document.getElementById('jmlPilih');
        const modal = document.getElementById('modalHapus');
        const kotakPilihSemua = document.getElementById('cekSemua');

        function daftarTerpilih() {
            return Array.from(document.querySelectorAll('.cek-row'))
                .filter(c => c.checked && c.closest('tr') &&
                    c.closest('tr').style.display !== 'none' &&
                    !c.closest('tr').classList.contains('sembunyi-cari'));
        }
        function perbaruiTombol() {
            const terpilih = daftarTerpilih();
            if (jumlah) jumlah.textContent = String(terpilih.length);
            tombol.classList.toggle('show', terpilih.length > 0);
            tombol.style.setProperty('display', terpilih.length ? 'inline-flex' : 'none', 'important');
            document.querySelectorAll('.cek-row').forEach(c => {
                const tr = c.closest('tr');
                if (tr) tr.classList.toggle('dipilih', c.checked);
            });
        }

        document.addEventListener('change', function (event) {
            if (event.target && event.target.matches('.cek-row')) perbaruiTombol();
        }, true);

        if (kotakPilihSemua) {
            kotakPilihSemua.addEventListener('change', function () {
                document.querySelectorAll('.cek-row').forEach(c => {
                    const tr = c.closest('tr');
                    if (tr && tr.style.display !== 'none' && !tr.classList.contains('sembunyi-cari')) {
                        c.checked = kotakPilihSemua.checked;
                    }
                });
                perbaruiTombol();
            });
        }

        if (modal) {
            modal.addEventListener('show.bs.modal', function () {
                const terpilih = daftarTerpilih();
                const jml = document.getElementById('hapusJumlah');
                const cari = document.getElementById('hapusSearch');
                const wadah = document.getElementById('hapusIds');
                if (jml) jml.textContent = String(terpilih.length);
                const inputCari = document.getElementById('liveSearchInput');
                if (cari && inputCari) cari.value = inputCari.value.trim();
                if (wadah) wadah.innerHTML = terpilih.map(c =>
                    '<input type="hidden" name="ids[]" value="' + c.value + '">'
                ).join('');
            });
        }
        perbaruiTombol();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', pasangAksiHapus, { once: true });
    } else {
        pasangAksiHapus();
    }
})();
</script>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    // MONIKA: Grafik selalu DIGAMBAR UTUH dahulu, baru dianimasikan pada kanvas.
    // Animasi kanvas tidak tergantung pada animasi internal Chart.js sehingga
    // tidak terhenti oleh pembaruan LIVE, preferensi OS, atau resize sidebar.
    const G0 = <?php echo json_encode($grafik); ?>;
    const NAMA = ['Menunggu', 'Diproses', 'Selesai', 'Ditolak'];
    const WARNA = ['#f59e0b', '#0ea5e9', '#10b981', '#ef4444'];
    if (typeof Chart === 'undefined') {
        console.warn('MONIKA: Chart.js belum termuat. Periksa koneksi/CDN grafik.');
        return;
    }

    const elBar = document.getElementById('chartBulan');
    const elDonut = document.getElementById('chartStatus');
    if (!elBar || !elDonut) return;
    const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
    Chart.defaults.font.family = "'Plus Jakarta Sans', sans-serif";
    Chart.defaults.font.weight = '600';
    Chart.defaults.animation = false;

    let bar, donut;
    let tandaData = '';
    let mulai = false;
    let sudahSelesai = false;
    let frameAnimasi = 0;
    let frameResize = 0;
    const DURASI_BATANG = 1250;
    const DURASI_DONAT = 1500;
    const easeOut = p => 1 - Math.pow(1 - p, 3);

    const valid = g => g && Array.isArray(g.labels) && Array.isArray(g.rasio) &&
        ['menunggu', 'diproses', 'selesai', 'ditolak'].every(k => Array.isArray(g[k]));

    function rapikanRingkasan(g) {
        let totalBulan = 0;
        [g.menunggu, g.diproses, g.selesai, g.ditolak].forEach(a =>
            a.forEach(v => { totalBulan += Number(v) || 0; }));
        document.getElementById('totalBulan').textContent = 'Total: ' + totalBulan;
        const total = g.rasio.reduce((a, b) => a + (Number(b) || 0), 0);
        document.getElementById('donutTotal').textContent = total;
        document.getElementById('legendStatus').innerHTML = NAMA.map((n, i) => {
            const jumlah = Number(g.rasio[i]) || 0;
            const persen = total ? Math.round(jumlah * 100 / total) : 0;
            return '<li><span class="dot" style="background:' + WARNA[i] + '"></span>' + n +
                   '<span class="n">' + jumlah + '</span><span class="p">' + persen + '%</span></li>';
        }).join('');
    }

    // Pemanggilan lama dari fungsi LIVE Dashboard tetap menggunakan nama ini.
    function renderGrafik(g) {
        if (!bar || !donut || !valid(g)) return;
        const tandaBaru = JSON.stringify(g);
        if (tandaBaru === tandaData) return;
        tandaData = tandaBaru;
        bar.data.labels = g.labels;
        bar.data.datasets[0].data = g.menunggu;
        bar.data.datasets[1].data = g.diproses;
        bar.data.datasets[2].data = g.selesai;
        bar.data.datasets[3].data = g.ditolak;
        bar.update('none');
        const jumlah = g.rasio.reduce((a, b) => a + (Number(b) || 0), 0);
        donut.data.datasets[0].data = jumlah ? g.rasio : [1];
        donut.data.datasets[0].backgroundColor = jumlah ? WARNA : [css('--border')];
        donut.update('none');
        rapikanRingkasan(g);
    }
    window.renderGrafik = renderGrafik;

    function bersihkanEfek() {
        elBar.style.removeProperty('clip-path');
        elBar.style.removeProperty('will-change');
        elDonut.style.removeProperty('mask-image');
        elDonut.style.removeProperty('-webkit-mask-image');
        elDonut.style.removeProperty('will-change');
    }
    function selesaikanAnimasi() {
        if (sudahSelesai) return;
        sudahSelesai = true;
        if (frameAnimasi) cancelAnimationFrame(frameAnimasi);
        bersihkanEfek();
        // Jangan pernah meninggalkan grafik terpotong di akhir/ketika pindah tab.
    }

    function mulaiAnimasi() {
        if (mulai || sudahSelesai || document.hidden || !bar || !donut) return;
        if (!elBar.parentElement.clientWidth || !elDonut.parentElement.clientWidth) return;
        mulai = true;
        const mulaiPada = performance.now();
        elBar.style.willChange = 'clip-path';
        elDonut.style.willChange = 'mask-image';

        function putarMask(sudut) {
            // Sudut bertambah searah jarum jam dari posisi pukul 12.
            // Karena grafik sudah utuh, mask hanya membuka bagian yang ditampilkan.
            const a = Math.max(0, Math.min(360, sudut));
            const gradasi = 'conic-gradient(from 0deg, #000 0deg ' + a.toFixed(2) +
                            'deg, transparent ' + a.toFixed(2) + 'deg 360deg)';
            elDonut.style.setProperty('mask-image', gradasi);
            elDonut.style.setProperty('-webkit-mask-image', gradasi);
        }
        // Atur kondisi awal sebelum frame pertama agar pergerakan benar-benar terlihat.
        elBar.style.clipPath = 'inset(100% 0 0 0)';
        putarMask(0);

        function gambarFrame(t) {
            if (document.hidden) { selesaikanAnimasi(); return; }
            const durasi = Math.max(0, t - mulaiPada);
            const pBar = Math.min(1, durasi / DURASI_BATANG);
            const pDonat = Math.min(1, durasi / DURASI_DONAT);
            // Batang naik dari dasar; donat disapu memutar membentuk lingkaran.
            elBar.style.clipPath = 'inset(' + (100 * (1 - easeOut(pBar))).toFixed(3) + '% 0 0 0)';
            putarMask(360 * easeOut(pDonat));
            if (pBar < 1 || pDonat < 1) frameAnimasi = requestAnimationFrame(gambarFrame);
            else selesaikanAnimasi();
        }
        frameAnimasi = requestAnimationFrame(gambarFrame);
    }

    // Buat grafik sekali dengan ukuran tetap. Semua pembaruan berikutnya tetap statis.
    function buatGrafik() {
        if (bar || donut || !valid(G0)) return;
        if (!elBar.parentElement.clientWidth || !elDonut.parentElement.clientWidth) return;
        const jumlah = G0.rasio.reduce((a, b) => a + (Number(b) || 0), 0);
        bar = new Chart(elBar, {
            type: 'bar',
            data: {
                labels: G0.labels,
                datasets: [
                    {label:NAMA[0],data:G0.menunggu,backgroundColor:WARNA[0],borderRadius:4,maxBarThickness:34},
                    {label:NAMA[1],data:G0.diproses,backgroundColor:WARNA[1],borderRadius:4,maxBarThickness:34},
                    {label:NAMA[2],data:G0.selesai, backgroundColor:WARNA[2],borderRadius:4,maxBarThickness:34},
                    {label:NAMA[3],data:G0.ditolak, backgroundColor:WARNA[3],borderRadius:4,maxBarThickness:34}
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false, animation: false,
                interaction: {mode:'index', intersect:false},
                plugins: {legend:{position:'bottom',labels:{usePointStyle:true,boxWidth:8,padding:16}}},
                scales: {x:{stacked:true,grid:{display:false}},y:{stacked:true,beginAtZero:true,ticks:{precision:0}}}
            }
        });
        donut = new Chart(elDonut, {
            type: 'doughnut',
            data: {labels:NAMA,datasets:[{data:jumlah ? G0.rasio : [1],
                   backgroundColor:jumlah ? WARNA : [css('--border')],borderWidth:3}]},
            options: {responsive:true, maintainAspectRatio:false, animation:false, cutout:'70%',
                      plugins:{legend:{display:false}}}
        });
        tandaData = JSON.stringify(G0);
        rapikanRingkasan(G0);
        // Tunggu dua frame setelah kanvas ada dan ukurannya stabil.
        requestAnimationFrame(() => requestAnimationFrame(mulaiAnimasi));
    }

    // Waktu masuk / refresh: tunggu kanvas terukur (tanpa memaksa reload).
    let percobaan = 0;
    function siap() {
        if (bar || donut) return;
        if (elBar.parentElement.clientWidth && elDonut.parentElement.clientWidth) {
            buatGrafik();
        } else if (++percobaan < 35) {
            setTimeout(siap, 70);
        }
    }
    siap();
    window.addEventListener('load', siap, {once:true});

    function ukuranBaru() {
        if (!bar || !donut || document.hidden) return;
        if (frameResize) cancelAnimationFrame(frameResize);
        frameResize = requestAnimationFrame(() => {
            if (elBar.parentElement.clientWidth > 0) bar.resize();
            if (elDonut.parentElement.clientWidth > 0) donut.resize();
            frameResize = 0;
        });
    }
    window.addEventListener('resize', ukuranBaru, {passive:true});
    document.addEventListener('transitionend', e => {
        if (e.propertyName === 'width' || e.propertyName === 'padding-left') ukuranBaru();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            if (!bar || !donut) siap();
            else if (!mulai && !sudahSelesai) mulaiAnimasi();
            else ukuranBaru();
        } else if (mulai) selesaikanAnimasi();
    });
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(ukuranBaru).catch(() => {});
    }
})();
</script>


<!-- Handler mandiri catatan internal: tetap bekerja pada baris awal maupun hasil LIVE/AJAX. -->
<script>
(function () {
    'use strict';
    const modalEl = document.getElementById('modalCatatanMini');
    const form = document.getElementById('formCatatanMini');
    const input = document.getElementById('catatanMiniInput');
    const error = document.getElementById('catatanMiniError');
    const idField = document.getElementById('catatanMiniId');
    const saveButton = document.getElementById('catatanMiniSimpan');

    if (!modalEl || !form || !input || !error || !idField || !saveButton) {
        console.error('MONIKA: elemen editor catatan tidak lengkap.');
        return;
    }
    if (!window.bootstrap || !bootstrap.Modal) {
        console.error('MONIKA: Bootstrap Modal belum termuat.');
        return;
    }
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);

    document.addEventListener('click', function (event) {
        const button = event.target.closest('.catatan-mini-edit');
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        idField.value = button.dataset.id || '';
        input.value = button.dataset.catatan || '';
        error.textContent = '';
        error.style.display = 'none';
        modal.show();
    }, true);

    modalEl.addEventListener('shown.bs.modal', function () {
        input.focus();
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (saveButton.disabled) return;
        saveButton.disabled = true;
        error.textContent = '';
        error.style.display = 'none';

        try {
            const response = await fetch(window.location.pathname + window.location.search, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const result = await response.json();
            if (!response.ok || !result.ok) {
                throw new Error(result.pesan || 'Catatan gagal disimpan.');
            }

            // Perbarui tampilan lokal segera; polling LIVE tetap akan menyelaraskan baris.
            const id = idField.value;
            document.querySelectorAll('.catatan-mini-edit').forEach(function (button) {
                if (button.dataset.id !== id) return;
                button.dataset.catatan = input.value;
                button.title = input.value.trim()
                    ? 'Klik untuk melihat atau mengedit catatan'
                    : 'Klik untuk menambahkan catatan';
                const text = button.parentElement.querySelector('.catatan-mini-text');
                if (text) text.textContent = input.value.trim() || '-';
            });

            modal.hide();
            const toast = document.getElementById('liveToast');
            if (toast) {
                toast.innerHTML = '<i class="bi bi-check-circle-fill"></i> Catatan berhasil disimpan';
                toast.classList.add('show');
                window.setTimeout(() => toast.classList.remove('show'), 4000);
            }
        } catch (err) {
            error.textContent = err.message || 'Terjadi kesalahan saat menyimpan catatan.';
            error.style.display = 'block';
        } finally {
            saveButton.disabled = false;
        }
    });
})();
</script>


<!-- MONIKA_PDF_HANDLER_INDEPENDENT_V2: handler pratinjau PDF terpisah dari script dashboard utama. -->
<style>
#modalLihatPDF.monika-pdf-fallback { display:none; position:fixed; inset:0; z-index:20000; padding:24px; background:rgba(15,23,42,.55); overflow:auto; }
#modalLihatPDF.monika-pdf-fallback.monika-pdf-open { display:block; }
#modalLihatPDF.monika-pdf-fallback .modal-dialog { width:min(1180px, calc(100vw - 32px)); max-width:none; margin:0 auto; }
#modalLihatPDF.monika-pdf-fallback .modal-content { height:90vh; min-height:420px; display:flex; flex-direction:column; overflow:hidden; background:#fff; border-radius:16px; }
#modalLihatPDF.monika-pdf-fallback .modal-body { flex:1; min-height:0; overflow:hidden; background:#343434; }
#modalLihatPDF.monika-pdf-fallback #frameLihatPDF { display:block; width:100%; height:100%; border:0; background:#fff; }
body.monika-pdf-no-scroll { overflow:hidden !important; }
</style>
<script>
(function () {
    'use strict';

    var modalEl = document.getElementById('modalLihatPDF');
    var frame = document.getElementById('frameLihatPDF');
    var loading = document.getElementById('pdfMemuat');
    if (!modalEl || !frame) {
        console.error('MONIKA PDF: elemen modal atau iframe tidak ditemukan.');
        return;
    }

    var bootstrapModal = null;
    if (window.bootstrap && window.bootstrap.Modal) {
        try {
            bootstrapModal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
        } catch (err) {
            console.error('MONIKA PDF: gagal menyiapkan Bootstrap Modal.', err);
        }
    }

    function openPreview(url) {
        if (!url) {
            window.alert('Alamat dokumen PDF tidak ditemukan pada data permohonan.');
            return;
        }
        if (loading) loading.hidden = false;
        document.body.classList.add('pdf-aktif', 'monika-pdf-no-scroll');

        // Atur alamat lebih dahulu, lalu tampilkan modal.
        frame.src = url + (url.indexOf('#') === -1 ? '#toolbar=1&navpanes=0&view=FitH' : '');

        if (bootstrapModal) {
            bootstrapModal.show();
        } else {
            // Fallback jika Bootstrap JS gagal dimuat.
            modalEl.classList.add('monika-pdf-fallback', 'monika-pdf-open');
            modalEl.style.display = 'block';
            modalEl.removeAttribute('aria-hidden');
            modalEl.setAttribute('aria-modal', 'true');
            modalEl.setAttribute('role', 'dialog');
        }
    }

    function closePreview() {
        if (bootstrapModal) {
            bootstrapModal.hide();
        } else {
            modalEl.classList.remove('monika-pdf-open');
            modalEl.setAttribute('aria-hidden', 'true');
            modalEl.removeAttribute('aria-modal');
            modalEl.style.display = '';
        }
        frame.src = 'about:blank';
        if (loading) loading.hidden = true;
        document.body.classList.remove('pdf-aktif', 'monika-pdf-no-scroll');
    }

    // Capture phase: tetap menangkap klik meskipun script dashboard utama bermasalah.
    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest
            ? event.target
            : (event.target && event.target.parentElement);
        var button = target && target.closest ? target.closest('.btn-lihat-pdf') : null;

        if (button) {
            event.preventDefault();
            event.stopPropagation();
            if (event.stopImmediatePropagation) event.stopImmediatePropagation();
            openPreview(button.getAttribute('data-pdf-url') || '');
            return;
        }

        if (event.target === modalEl || (target && target.closest('[data-bs-dismiss="modal"]') && modalEl.contains(target))) {
            if (modalEl.classList.contains('monika-pdf-open') || modalEl.classList.contains('show')) {
                closePreview();
            }
        }
    }, true);

    frame.addEventListener('load', function () {
        if (loading) loading.hidden = true;
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        frame.src = 'about:blank';
        if (loading) loading.hidden = true;
        document.body.classList.remove('pdf-aktif', 'monika-pdf-no-scroll');
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modalEl.classList.contains('monika-pdf-open')) {
            closePreview();
        }
    });
})();
</script>


<div class="live-toast" id="liveToast" role="status" aria-live="polite"></div>
<script src="../assets/js/monika-theme-sync.js?v=2"></script>
</body>
</html>