<?php
// Halaman khusus Arsiparis untuk melihat dan mengunduh dokumen permohonan.
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) {
    http_response_code(500);
    exit('Database role belum siap. Hubungi administrator.');
}
monika_require_roles(['admin', 'petugas', 'arsiparis']);

function arsip_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$cari = trim((string)($_GET['q'] ?? ''));
$periode = strtolower(trim((string)($_GET['periode'] ?? 'semua')));
if (!in_array($periode, ['semua', 'harian', 'mingguan', 'bulanan', 'tahunan'], true)) $periode = 'semua';
$nilai_periode = trim((string)($_GET['nilai_periode'] ?? ''));
$today = new DateTimeImmutable('today');
$range_start = null;
$range_end = null;
$period_desc = 'Semua arsip';
$bulan_nama = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

// Semua filter periode memakai tanggal_permohonan sebagai sumber tanggal.
if ($periode === 'harian' || $periode === 'mingguan') {
    $candidate = DateTimeImmutable::createFromFormat('!Y-m-d', $nilai_periode);
    if (!$candidate || $candidate->format('Y-m-d') !== $nilai_periode) $candidate = $today;
    $nilai_periode = $candidate->format('Y-m-d');
    if ($periode === 'harian') {
        $range_start = $candidate;
        $range_end = $candidate->modify('+1 day');
        $period_desc = 'Harian · ' . $candidate->format('d/m/Y');
    } else {
        $range_start = $candidate->modify('monday this week');
        $range_end = $range_start->modify('+7 days');
        $last_day = $range_end->modify('-1 day');
        $period_desc = 'Mingguan · ' . $range_start->format('d/m') . '–' . $last_day->format('d/m/Y');
    }
} elseif ($periode === 'bulanan') {
    $candidate = DateTimeImmutable::createFromFormat('!Y-m', $nilai_periode);
    if (!$candidate || $candidate->format('Y-m') !== $nilai_periode) $candidate = $today->modify('first day of this month');
    $nilai_periode = $candidate->format('Y-m');
    $range_start = $candidate->modify('first day of this month');
    $range_end = $range_start->modify('+1 month');
    $period_desc = 'Bulanan · ' . $bulan_nama[(int)$candidate->format('n')] . ' ' . $candidate->format('Y');
} elseif ($periode === 'tahunan') {
    if (!preg_match('/^(19|20|21)\d{2}$/', $nilai_periode)) $nilai_periode = $today->format('Y');
    $range_start = new DateTimeImmutable($nilai_periode . '-01-01');
    $range_end = $range_start->modify('+1 year');
    $period_desc = 'Tahunan · ' . $nilai_periode;
}

$sql = "SELECT id_permohonan, kode_tracking, tanggal_permohonan, nama_pemohon, nama_klinik, status_permohonan, file_syarat FROM permohonan WHERE file_syarat IS NOT NULL AND TRIM(file_syarat) <> ''";
if ($range_start && $range_end) {
    $sql .= " AND tanggal_permohonan >= '" . $range_start->format('Y-m-d') . "' AND tanggal_permohonan < '" . $range_end->format('Y-m-d') . "'";
}
$rows = false;
if ($cari !== '') {
    $like = '%' . $cari . '%';
    $stmt = mysqli_prepare($conn, $sql . " AND (kode_tracking LIKE ? OR nama_pemohon LIKE ? OR nama_klinik LIKE ?) ORDER BY tanggal_permohonan DESC, id_permohonan DESC LIMIT 300");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'sss', $like, $like, $like);
        mysqli_stmt_execute($stmt);
        $rows = mysqli_stmt_get_result($stmt);
    }
} else {
    $rows = mysqli_query($conn, $sql . " ORDER BY tanggal_permohonan DESC, id_permohonan DESC LIMIT 300");
}
$total = $rows ? mysqli_num_rows($rows) : 0;
$role = monika_role();

// Ringkasan status mengikuti filter periode dan pencarian yang sedang aktif.
$summarySql = "SELECT status_permohonan FROM permohonan WHERE 1=1";
if ($range_start && $range_end) {
    $summarySql .= " AND tanggal_permohonan >= '" . $range_start->format('Y-m-d') . "' AND tanggal_permohonan < '" . $range_end->format('Y-m-d') . "'";
}
$summaryParams = [];
if ($cari !== '') {
    $summarySql .= " AND (kode_tracking LIKE ? OR nama_pemohon LIKE ? OR nama_klinik LIKE ?)";
    $likeSummary = '%' . $cari . '%';
    $summaryParams = [$likeSummary, $likeSummary, $likeSummary];
}
$summarySql .= " LIMIT 5000";
$summaryRows = false;
if ($summaryParams) {
    $summaryStmt = mysqli_prepare($conn, $summarySql);
    if ($summaryStmt) {
        mysqli_stmt_bind_param($summaryStmt, 'sss', $summaryParams[0], $summaryParams[1], $summaryParams[2]);
        mysqli_stmt_execute($summaryStmt);
        $summaryRows = mysqli_stmt_get_result($summaryStmt);
    }
} else {
    $summaryRows = mysqli_query($conn, $summarySql);
}
$statusCounts = ['Menunggu'=>0, 'Diproses'=>0, 'Selesai'=>0, 'Ditolak'=>0];
if ($summaryRows) {
    while ($statusRow = mysqli_fetch_assoc($summaryRows)) {
        $rawStatus = strtolower(trim((string)($statusRow['status_permohonan'] ?? '')));
        if (in_array($rawStatus, ['selesai','complete','completed'], true)) $statusCounts['Selesai']++;
        elseif (in_array($rawStatus, ['ditolak','tolak','rejected'], true)) $statusCounts['Ditolak']++;
        elseif (in_array($rawStatus, ['diproses','proses','processing'], true)) $statusCounts['Diproses']++;
        else $statusCounts['Menunggu']++;
    }
}
$statusClass = function ($status): string {
    $s = strtolower(trim((string)$status));
    if (in_array($s, ['selesai','complete','completed'], true)) return 'status-selesai';
    if (in_array($s, ['ditolak','tolak','rejected'], true)) return 'status-ditolak';
    if (in_array($s, ['diproses','proses','processing'], true)) return 'status-diproses';
    return 'status-menunggu';
};
$statusLabel = function ($status): string {
    $s = strtolower(trim((string)$status));
    if (in_array($s, ['selesai','complete','completed'], true)) return 'Selesai';
    if (in_array($s, ['ditolak','tolak','rejected'], true)) return 'Ditolak';
    if (in_array($s, ['diproses','proses','processing'], true)) return 'Diproses';
    return 'Menunggu';
};
?>
<!doctype html>
<html lang="id" data-theme="light" data-bs-theme="light">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Berkas Permohonan - MONIKA</title>
<script>
(function(){try{var t=localStorage.getItem('eicv-theme')||'light';document.documentElement.dataset.theme=t;document.documentElement.setAttribute('data-bs-theme',t)}catch(e){}})();
</script>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root,[data-theme="light"]{
 --bg:#f4f7ff;--surface:rgba(255,255,255,.94);--surface-2:#fff;--soft:#eef2ff;
 --border:#dfe6f5;--text:#172554;--muted:#71809c;--primary:#4f46e5;
 --grad:linear-gradient(120deg,#5964f7,#3182f6);--shadow:0 16px 36px rgba(37,62,115,.09);
 --nav:#fff;--th:#eef2ff;--row-hover:rgba(79,70,229,.045);--bg-2:#e9edff
}
[data-theme="dark"]{
 --bg:#101827;--surface:rgba(24,36,55,.96);--surface-2:#182437;--soft:#22334c;
 --border:#304158;--text:#e7edf7;--muted:#a7b5c9;--primary:#8b93ff;
 --grad:linear-gradient(120deg,#5964f7,#3182f6);--shadow:0 16px 36px rgba(0,0,0,.28);
 --nav:#111c2d;--th:#1c2b42;--row-hover:rgba(139,147,255,.08);--bg-2:#111936
}
*{box-sizing:border-box}
html,body{min-height:100%;font-family:'Plus Jakarta Sans',sans-serif}
body{margin:0;background:linear-gradient(145deg,var(--bg-2),var(--bg) 55%);background-attachment:fixed;color:var(--text);transition:background-color .25s,color .25s}
.topbar{height:88px;background:var(--nav);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:0 clamp(18px,3vw,50px);gap:16px}
.brand{display:flex;align-items:center;gap:11px;text-decoration:none;color:var(--text);font-size:1.35rem;font-weight:800;letter-spacing:-.03em}
.brand-mark{width:40px;height:40px;border-radius:12px;display:grid;place-items:center;color:#fff;background:var(--grad);box-shadow:0 5px 12px rgba(79,70,229,.2)}
.brand span:last-child{background:var(--grad);-webkit-background-clip:text;background-clip:text;color:transparent}
.top-actions{display:flex;align-items:center;gap:12px}
.top-icon{width:46px;height:46px;border-radius:50%;border:1px solid var(--border);background:var(--surface-2);color:var(--text);display:grid;place-items:center;font-size:1.05rem;box-shadow:0 3px 9px rgba(15,23,42,.05)}
.role-chip{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--border);background:var(--surface-2);color:var(--text);border-radius:50px;padding:11px 17px;font-size:.84rem;font-weight:700;box-shadow:0 3px 9px rgba(15,23,42,.05)}
.logout{display:inline-flex;align-items:center;gap:8px;border:1px solid #dc2626;background:#ef4444;color:#fff;border-radius:50px;padding:11px 20px;font-weight:800;text-decoration:none;box-shadow:0 7px 16px rgba(239,68,68,.2)}
.logout:hover{background:#dc2626;color:#fff}
.page-wrap{max-width:1700px;margin:0 auto;padding:24px clamp(18px,2.5vw,44px) 50px}
.back-row{margin-bottom:28px}
.back-btn{display:inline-flex;align-items:center;gap:8px;border:2px solid rgba(99,102,241,.35);border-radius:50px;padding:11px 21px;background:var(--grad);color:#fff;text-decoration:none;font-size:.88rem;font-weight:800;box-shadow:0 7px 17px rgba(79,70,229,.2)}
.back-btn:hover{color:#fff;transform:translateY(-1px);box-shadow:0 10px 20px rgba(79,70,229,.25)}
.page-head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:0 0 20px}
.page-title{font-size:clamp(1.65rem,2.3vw,2.2rem);font-weight:800;letter-spacing:-.04em;margin:0;color:var(--text)}
.page-sub{color:var(--muted);margin:6px 0 0;font-size:.92rem}
.count-pill,.status-pill,.doc-pill{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:30px;background:var(--soft);color:var(--muted);border:1px solid var(--border);font-size:.76rem;font-weight:800;white-space:nowrap}
.status-pill{padding:7px 13px;border-width:1px}
.status-selesai{background:#dcfce7!important;color:#047857!important;border-color:#bbf7d0!important}
.status-ditolak{background:#fee2e2!important;color:#b91c1c!important;border-color:#fecaca!important}
.status-diproses{background:#dbeafe!important;color:#1d4ed8!important;border-color:#bfdbfe!important}
.status-menunggu{background:#fef3c7!important;color:#b45309!important;border-color:#fde68a!important}
[data-theme="dark"] .status-selesai{background:#064e3b!important;color:#a7f3d0!important;border-color:#065f46!important}
[data-theme="dark"] .status-ditolak{background:#7f1d1d!important;color:#fecaca!important;border-color:#991b1b!important}
[data-theme="dark"] .status-diproses{background:#1e3a8a!important;color:#bfdbfe!important;border-color:#1d4ed8!important}
[data-theme="dark"] .status-menunggu{background:#78350f!important;color:#fde68a!important;border-color:#92400e!important}
.status-summary{display:flex;justify-content:flex-end;align-items:center;gap:8px;flex-wrap:wrap;margin:0 0 16px}
.summary-chip{display:inline-flex;align-items:center;gap:7px;padding:8px 14px;border-radius:30px;font-size:.78rem;font-weight:800;border:1px solid transparent;white-space:nowrap}
.summary-total{background:#e8e7ff;color:#4f46e5}.summary-wait{background:#fff0d8;color:#b45309}.summary-process{background:#d9f0ff;color:#0369a1}.summary-done{background:#d8f5e9;color:#047857}.summary-reject{background:#ffe2e2;color:#b91c1c}
[data-theme="dark"] .summary-total{background:#312e81;color:#c7d2fe}[data-theme="dark"] .summary-wait{background:#78350f;color:#fde68a}[data-theme="dark"] .summary-process{background:#0c4a6e;color:#bae6fd}[data-theme="dark"] .summary-done{background:#064e3b;color:#a7f3d0}[data-theme="dark"] .summary-reject{background:#7f1d1d;color:#fecaca}
.panel{background:var(--surface);border:1px solid var(--border);border-radius:24px;box-shadow:var(--shadow);padding:24px}
.toolbar{display:flex;gap:10px;align-items:stretch;flex-wrap:wrap;margin-bottom:18px}
.search-box{display:flex;align-items:center;gap:11px;flex:1 1 340px;min-width:0;padding:0 16px;border:1.5px solid var(--border);border-radius:35px;background:var(--surface-2);transition:.2s}
.search-box:focus-within{border-color:var(--primary);box-shadow:0 0 0 4px rgba(99,102,241,.13)}
.search-box i{color:var(--muted);font-size:1.05rem}
.search-box input{width:100%;min-width:0;border:0!important;outline:0!important;box-shadow:none!important;background:transparent!important;color:var(--text)!important;padding:13px 0;font-size:.9rem}
.search-box input::placeholder{color:var(--muted)}
/* Hilangkan ikon clear bawaan browser agar hanya satu tombol X yang tampil. */
.search-box input[type="search"]{-webkit-appearance:none;appearance:none}
.search-box input[type="search"]::-webkit-search-cancel-button,
.search-box input[type="search"]::-webkit-search-decoration,
.search-box input[type="search"]::-webkit-search-results-button,
.search-box input[type="search"]::-webkit-search-results-decoration{-webkit-appearance:none;appearance:none;display:none}
.search-hit{display:inline!important;padding:1px 3px;border-radius:5px;background:#ffd98a!important;color:#713f12!important;font-weight:800!important;box-decoration-break:clone;-webkit-box-decoration-break:clone}
[data-theme="dark"] .search-hit{background:#80551b!important;color:#fff1c2!important}
.search-box .spin{animation:arsipSpin .7s linear infinite;color:var(--primary)}
@keyframes arsipSpin{to{transform:rotate(360deg)}}
.search-clear{flex:0 0 28px;width:28px;height:28px;padding:0;border:0;border-radius:50%;display:grid;place-items:center;background:transparent;color:var(--muted);font-size:1.1rem;cursor:pointer}
.search-clear:hover{color:var(--primary);background:var(--soft)}
.search-clear[hidden]{display:none!important}
.result-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:2px 0 14px;padding:0 2px}
.result-title{display:flex;align-items:center;gap:9px;flex-wrap:wrap;color:var(--text);font-size:.95rem}
.result-title>i{color:var(--primary);font-size:1.1rem}
.result-title strong{font-weight:800}
.result-dot{color:var(--muted);font-weight:800}
#resultDescription{font-weight:700}
.result-count{display:inline-flex;align-items:center;border-radius:30px;padding:5px 11px;background:var(--soft);color:var(--primary);border:1px solid var(--border);font-size:.74rem;font-weight:800}

.btn-main{display:inline-flex;align-items:center;justify-content:center;gap:7px;border:0;border-radius:50px;background:var(--grad);color:#fff;padding:11px 21px;font-weight:800;text-decoration:none;transition:.2s}
.btn-main:hover{color:#fff;transform:translateY(-1px);box-shadow:0 7px 18px rgba(79,70,229,.22)}
.btn-reset{display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--border);border-radius:50px;background:var(--surface-2);color:var(--muted);padding:9px 16px;font-weight:700;text-decoration:none}
.btn-reset:hover{color:var(--primary);border-color:var(--primary)}
.table{--bs-table-bg:transparent;--bs-table-color:var(--text);--bs-table-border-color:var(--border);margin:0;color:var(--text)}
.table th{background:var(--th)!important;border-bottom:2px solid var(--border);color:var(--muted)!important;font-size:.73rem;font-weight:800;letter-spacing:.055em;text-transform:uppercase;white-space:nowrap;padding:16px 14px}
.table td{background:transparent!important;border-bottom:1px solid var(--border);vertical-align:middle;padding:16px 14px;color:var(--text);font-size:.87rem}
.table tbody tr:hover td{background:var(--row-hover)!important}
.code-text{font-weight:800;white-space:nowrap}
.doc-actions{display:flex;align-items:center;justify-content:center;gap:8px;min-width:184px;white-space:nowrap}
.btn-action{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-width:82px;min-height:36px;border-radius:50px;padding:8px 13px;font-size:.78rem;font-weight:800;text-decoration:none;line-height:1;transition:background .18s,border-color .18s,transform .18s,box-shadow .18s}
.btn-action i{font-size:.86rem}
.btn-view{border:1px solid #625bff;background:var(--surface-2);color:#5145e5}
.btn-view:hover{background:#625bff;border-color:#625bff;color:#fff;transform:translateY(-1px);box-shadow:0 5px 12px rgba(98,91,255,.18)}
.btn-download{border:1px solid #0ca678;background:linear-gradient(120deg,#10b981,#059669);color:#fff}
.btn-download:hover{color:#fff;background:linear-gradient(120deg,#059669,#047857);border-color:#047857;transform:translateY(-1px);box-shadow:0 5px 12px rgba(5,150,105,.18)}
.period-tools{display:flex;align-items:center;gap:10px;flex:0 0 auto;flex-wrap:wrap}
.period-select,.period-value{min-height:44px;border:1.5px solid var(--border);border-radius:30px;background:var(--surface-2);color:var(--text);padding:9px 14px;font:600 .86rem 'Plus Jakarta Sans',sans-serif;outline:none}
.period-select:focus,.period-value:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(99,102,241,.12)}
.period-value{width:178px}.period-value[hidden]{display:none!important}
.period-label{display:flex;align-items:center;gap:7px;color:var(--muted);font-size:.78rem;font-weight:800;white-space:nowrap}
@media(max-width:700px){.doc-actions{min-width:0;flex-direction:column;gap:6px}.btn-action{width:100%;min-width:88px}.period-tools{width:100%}.period-select{flex:1;min-width:135px}.period-value{flex:1;min-width:130px;width:auto}.toolbar{gap:9px}}
.empty-state{text-align:center;color:var(--muted);padding:48px 12px}
.empty-state i{font-size:2rem;display:block;margin-bottom:10px;opacity:.6}
.modal-content{background:var(--surface-2);color:var(--text);border:1px solid var(--border);border-radius:18px;overflow:hidden}
.modal-header,.modal-footer{border-color:var(--border)!important}
@media(max-width:700px){
 .topbar{height:auto;min-height:76px;padding:12px 14px;flex-wrap:wrap}
 .brand{font-size:1.1rem}.brand-mark{width:36px;height:36px}
 .top-actions{gap:7px}.top-icon{width:39px;height:39px}
 .role-chip{display:none}.logout{padding:9px 13px;font-size:.8rem}
 .page-wrap{padding:20px 12px 32px}.panel{padding:13px;border-radius:18px}
 .table{min-width:900px}.page-title{font-size:1.55rem}
}
</style>
</head>
<body>
<header class="topbar">
 <a class="brand" href="dashboard.php"><span class="brand-mark"><i class="bi bi-shield-lock-fill"></i></span><span>Admin Portal</span></a>
 <div class="top-actions">
  <button type="button" class="top-icon" id="themeBtn" aria-label="Ganti tema"><i class="bi bi-moon-stars-fill" id="themeIcon"></i></button>
  <span class="role-chip"><i class="bi bi-person-circle text-primary fs-5"></i><?=arsip_h($role === 'admin' ? 'Administrator Utama' : ucfirst($role))?></span>
  <a href="logout.php" class="logout"><i class="bi bi-box-arrow-right"></i>Keluar</a>
 </div>
</header>
<main class="page-wrap">
 <div class="back-row"><a href="dashboard.php" class="back-btn"><i class="bi bi-arrow-left-circle-fill"></i>Kembali ke Dashboard</a></div>
 <div class="page-head">
  <div><h1 class="page-title">Berkas Permohonan</h1><p class="page-sub">Lihat dan unduh dokumen PDF yang diunggah pemohon.</p></div>
  <span class="count-pill" id="countArsip" aria-live="polite"><i class="bi bi-file-earmark-pdf"></i> <span><?=$total?> data</span></span>
 </div>
 <section class="panel">
  <form method="get" class="toolbar" id="formCariArsip" role="search">
   <label class="search-box">
    <i class="bi bi-search"></i>
    <input type="search" id="inputCariArsip" name="q" value="<?=arsip_h($cari)?>" placeholder="Cari nama pemohon, klinik, atau kode tracking..." aria-label="Cari arsip" autocomplete="off">
    <button type="button" class="search-clear" id="clearCariArsip" aria-label="Hapus pencarian" title="Hapus pencarian" <?= $cari === '' ? 'hidden' : '' ?>><i class="bi bi-x-circle-fill"></i></button>
   </label>
   <div class="period-tools">
    <label class="period-label" for="filterPeriode"><i class="bi bi-calendar3"></i> Periode</label>
    <select class="period-select" id="filterPeriode" name="periode" aria-label="Pilih periode">
     <option value="semua" <?=$periode==='semua'?'selected':''?>>Semua periode</option>
     <option value="harian" <?=$periode==='harian'?'selected':''?>>Harian</option>
     <option value="mingguan" <?=$periode==='mingguan'?'selected':''?>>Mingguan</option>
     <option value="bulanan" <?=$periode==='bulanan'?'selected':''?>>Bulanan</option>
     <option value="tahunan" <?=$periode==='tahunan'?'selected':''?>>Tahunan</option>
    </select>
    <input class="period-value" id="nilaiPeriode" name="nilai_periode" aria-label="Tanggal periode" value="<?=arsip_h($nilai_periode)?>" <?=$periode==='semua'?'hidden':''?> >
   </div>
  </form>
  <div class="result-heading">
   <div class="result-title"><i class="bi bi-table"></i><strong>Data Pemohon</strong><span class="result-dot">·</span><span id="resultDescription"><?=arsip_h(($cari !== '' ? 'Hasil pencarian · ' : '') . $period_desc)?></span><span class="result-count" id="resultCount"><?=$total?> data</span></div>
  </div>
  <div class="status-summary" id="statusSummary" aria-label="Ringkasan status permohonan">
   <span class="summary-chip summary-total">Total: <b id="summaryTotal"><?=array_sum($statusCounts)?></b> Permohonan</span>
   <span class="summary-chip summary-wait">Menunggu: <b id="summaryMenunggu"><?=$statusCounts['Menunggu']?></b></span>
   <span class="summary-chip summary-process">Diproses: <b id="summaryDiproses"><?=$statusCounts['Diproses']?></b></span>
   <span class="summary-chip summary-done">Selesai: <b id="summarySelesai"><?=$statusCounts['Selesai']?></b></span>
   <span class="summary-chip summary-reject">Ditolak: <b id="summaryDitolak"><?=$statusCounts['Ditolak']?></b></span>
  </div>
  <div class="table-responsive"><table class="table align-middle">
   <thead><tr><th class="text-center">No.</th><th>Kode Tracking</th><th>Tanggal</th><th>Nama Pemohon</th><th>Klinik</th><th>Status</th><th>Dokumen</th><th class="text-center" style="min-width:190px">Aksi</th></tr></thead>
   <tbody id="daftarArsip" aria-live="polite">
   <?php if($rows && $total>0): $no=1; while($r=mysqli_fetch_assoc($rows)): ?>
    <tr>
     <td class="text-center"><?=$no++?></td>
     <td><span class="code-text"><?=arsip_h($r['kode_tracking'] ?? '-')?></span></td>
     <td><?=arsip_h(!empty($r['tanggal_permohonan']) ? date('d/m/Y',strtotime($r['tanggal_permohonan'])) : '-')?></td>
     <td class="fw-semibold"><?=arsip_h($r['nama_pemohon'] ?? '-')?></td>
     <td><?=arsip_h($r['nama_klinik'] ?? '-')?></td>
     <td><span class="status-pill <?=$statusClass($r['status_permohonan'] ?? '')?>"><?=arsip_h($statusLabel($r['status_permohonan'] ?? ''))?></span></td>
     <td><span class="doc-pill"><i class="bi bi-file-earmark-pdf-fill text-danger"></i>PDF</span></td>
     <td class="text-center"><div class="doc-actions">
      <button class="btn-action btn-view" type="button" data-arsip-id="<?=(int)$r['id_permohonan']?>" data-arsip-kode="<?=arsip_h($r['kode_tracking'] ?? 'Dokumen')?>"><i class="bi bi-eye"></i>Lihat</button>
      <a class="btn-action btn-download" href="arsip_file.php?id=<?=(int)$r['id_permohonan']?>&mode=download"><i class="bi bi-download"></i>Unduh</a>
     </div></td>
    </tr>
   <?php endwhile; else: ?>
    <tr><td colspan="8"><div class="empty-state"><i class="bi bi-archive"></i>Belum ada dokumen permohonan yang tersedia.</div></td></tr>
   <?php endif; ?>
   </tbody>
  </table></div>
  <?php if($total>=300): ?><p class="small mt-3 mb-0" style="color:var(--muted)">Menampilkan maksimal 300 dokumen terbaru. Gunakan pencarian untuk menemukan dokumen lainnya.</p><?php endif; ?>
 </section>
</main>
<div class="modal fade" id="previewArsipModal" tabindex="-1" aria-labelledby="previewArsipTitle" aria-hidden="true">
 <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable" style="max-width:min(1100px,96vw)">
  <div class="modal-content">
   <div class="modal-header">
    <div><h5 class="modal-title fw-bold" id="previewArsipTitle">Pratinjau Dokumen</h5><div class="small" style="color:var(--muted)" id="previewArsipKode"></div></div>
    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
   </div>
   <div class="modal-body p-0"><iframe id="previewArsipFrame" title="Pratinjau dokumen PDF" style="display:block;width:100%;height:75vh;border:0;background:#fff"></iframe></div>
   <div class="modal-footer"><a id="previewArsipDownload" class="btn-main" href="#"><i class="bi bi-download me-1"></i>Unduh PDF</a><button type="button" class="btn-reset" data-bs-dismiss="modal">Tutup</button></div>
  </div>
 </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function(){
 const root=document.documentElement,btn=document.getElementById('themeBtn'),icon=document.getElementById('themeIcon');
 function setTheme(t){root.dataset.theme=t;root.setAttribute('data-bs-theme',t);icon.className=t==='dark'?'bi bi-sun-fill':'bi bi-moon-stars-fill';try{localStorage.setItem('eicv-theme',t)}catch(e){}}
 setTheme(root.dataset.theme||'light');
 btn.addEventListener('click',()=>setTheme(root.dataset.theme==='dark'?'light':'dark'));
})();
function lihatArsip(id,kode){
 const url='arsip_file.php?id='+encodeURIComponent(id)+'&mode=inline#toolbar=0&navpanes=0';
 document.getElementById('previewArsipTitle').textContent='Pratinjau Dokumen';
 document.getElementById('previewArsipKode').textContent=kode;
 document.getElementById('previewArsipFrame').src=url;
 document.getElementById('previewArsipDownload').href='arsip_file.php?id='+encodeURIComponent(id)+'&mode=download';
 bootstrap.Modal.getOrCreateInstance(document.getElementById('previewArsipModal')).show();
}
// Pencarian LIVE: hasil diperbarui otomatis dari server tanpa memuat ulang halaman.
(function(){
 const form=document.getElementById('formCariArsip');
 const input=document.getElementById('inputCariArsip');
 const tbody=document.getElementById('daftarArsip');
 const count=document.getElementById('countArsip');
 if(!form||!input||!tbody||!count)return;

 let timer=null, controller=null, lastQuery=input.value.trim(), requestVersion=0;
 const countText=count.querySelector('span');
 const resultCount=document.getElementById('resultCount');
 const resultDescription=document.getElementById('resultDescription');
 const clearButton=document.getElementById('clearCariArsip');
 const searchIcon=form.querySelector('.search-box > i');
 const periodSelect=document.getElementById('filterPeriode');
 const periodValue=document.getElementById('nilaiPeriode');

 function highlightMatches(query){
   const q=(query||'').trim();
   if(!q)return;
   const escapeRegExp=value=>value.replace(/[.*+?^${}()|[\]\\]/g,'\\$&');
   let pattern;
   try{pattern=new RegExp('('+escapeRegExp(q)+')','gi')}catch(e){return;}
   const cells=tbody.querySelectorAll('td');
   cells.forEach(cell=>{
     if(cell.querySelector('a,button,input,svg')) {
       // Highlight text in table cells while leaving controls and icons intact.
     }
     const walker=document.createTreeWalker(cell,NodeFilter.SHOW_TEXT,{
       acceptNode(node){
         if(!node.nodeValue||!node.nodeValue.trim())return NodeFilter.FILTER_REJECT;
         if(node.parentElement&&node.parentElement.closest('.search-hit,button,a,script,style'))return NodeFilter.FILTER_REJECT;
         pattern.lastIndex=0;
         return pattern.test(node.nodeValue)?NodeFilter.FILTER_ACCEPT:NodeFilter.FILTER_REJECT;
       }
     });
     const nodes=[];while(walker.nextNode())nodes.push(walker.currentNode);
     nodes.forEach(node=>{
       const value=node.nodeValue,frag=document.createDocumentFragment();
       let last=0;pattern.lastIndex=0;let match;
       while((match=pattern.exec(value))!==null){
         if(match.index>last)frag.appendChild(document.createTextNode(value.slice(last,match.index)));
         const mark=document.createElement('mark');
         mark.className='search-hit';mark.textContent=match[0];frag.appendChild(mark);
         last=match.index+match[0].length;
         if(!match[0].length)pattern.lastIndex++;
       }
       if(last<value.length)frag.appendChild(document.createTextNode(value.slice(last)));
       node.parentNode.replaceChild(frag,node);
     });
   });
 }

 function syncSearchLabels(query, text){
   if(countText)countText.textContent=text;
   if(resultCount)resultCount.textContent=text;
   if(resultDescription){const active=periodSelect ? periodSelect.options[periodSelect.selectedIndex].text : 'Semua periode';resultDescription.textContent=(query ? 'Hasil pencarian · ' : '')+active;} 
   if(clearButton)clearButton.hidden=!query;
 }

 if(input.value.trim()){
   highlightMatches(input.value.trim());
   if(clearButton)clearButton.hidden=false;
 }

 async function cariLive(query, updateUrl=true, force=false){
   query=query.trim();
   if(query===lastQuery && updateUrl && !force)return;
   lastQuery=query;

   if(controller)controller.abort();
   controller=new AbortController();
   const thisRequest=++requestVersion;

   tbody.style.opacity='.55';
   input.setAttribute('aria-busy','true');
   if(searchIcon){searchIcon.className='bi bi-arrow-repeat';searchIcon.classList.add('spin');}

   try{
     const url=new URL(window.location.href);
     if(query)url.searchParams.set('q',query);else url.searchParams.delete('q');
     if(periodSelect)url.searchParams.set('periode',periodSelect.value);
     if(periodValue && periodSelect && periodSelect.value!=='semua' && periodValue.value)url.searchParams.set('nilai_periode',periodValue.value);else url.searchParams.delete('nilai_periode');
     const response=await fetch(url.toString(),{
       method:'GET',credentials:'same-origin',cache:'no-store',
       headers:{'X-Requested-With':'XMLHttpRequest'},
       signal:controller.signal
     });
     if(!response.ok)throw new Error('Pencarian gagal');
     const html=await response.text();
     if(thisRequest!==requestVersion)return;

     const doc=new DOMParser().parseFromString(html,'text/html');
     const newBody=doc.getElementById('daftarArsip');
     const newCount=doc.querySelector('#countArsip span');
     if(!newBody||!newCount)throw new Error('Hasil pencarian tidak ditemukan');

     tbody.innerHTML=newBody.innerHTML;
     ['summaryTotal','summaryMenunggu','summaryDiproses','summarySelesai','summaryDitolak'].forEach(id=>{
       const source=doc.getElementById(id), target=document.getElementById(id);
       if(source&&target)target.textContent=source.textContent;
     });
     highlightMatches(query);
     syncSearchLabels(query,newCount.textContent.trim());
     if(resultDescription){const desc=doc.getElementById('resultDescription');if(desc)resultDescription.textContent=desc.textContent;}
     if(updateUrl){
       const next=new URL(window.location.href);
       if(query)next.searchParams.set('q',query);else next.searchParams.delete('q');
       if(periodSelect)next.searchParams.set('periode',periodSelect.value);
       if(periodValue && periodSelect && periodSelect.value!=='semua' && periodValue.value)next.searchParams.set('nilai_periode',periodValue.value);else next.searchParams.delete('nilai_periode');
       history.replaceState({},'',next.pathname+next.search+next.hash);
     }
   }catch(err){
     if(err.name!=='AbortError')console.error('MONIKA pencarian arsip:',err);
   }finally{
     if(thisRequest===requestVersion){
       tbody.style.opacity='1';
       input.removeAttribute('aria-busy');
       if(searchIcon)searchIcon.className='bi bi-search';
     }
   }
 }

 input.addEventListener('input',()=>{
   clearTimeout(timer);
   // Batalkan pencarian sebelumnya segera saat pengguna mulai mengetik lagi.
   if(controller)controller.abort();
   const query=input.value.trim();
   if(clearButton)clearButton.hidden=!query;
   timer=setTimeout(()=>cariLive(query),90);
 });
 form.addEventListener('submit',e=>{
   e.preventDefault();
   clearTimeout(timer);
   cariLive(input.value);
 });
 if(clearButton)clearButton.addEventListener('click',()=>{
   input.value='';
   input.focus();
   clearTimeout(timer);
   cariLive('',true,true);
 });
 function configurePeriodInput(){
   if(!periodSelect||!periodValue)return;
   const mode=periodSelect.value;
   const today=new Date();
   const pad=n=>String(n).padStart(2,'0');
   const dateValue=today.getFullYear()+'-'+pad(today.getMonth()+1)+'-'+pad(today.getDate());
   if(mode==='semua'){periodValue.hidden=true;periodValue.value='';return;}
   periodValue.hidden=false;
   if(mode==='harian'||mode==='mingguan'){
     periodValue.type='date';if(!/^\d{4}-\d{2}-\d{2}$/.test(periodValue.value))periodValue.value=dateValue;
     periodValue.setAttribute('aria-label',mode==='harian'?'Pilih tanggal':'Pilih salah satu tanggal dalam minggu');
   }else if(mode==='bulanan'){
     periodValue.type='month';if(!/^\d{4}-\d{2}$/.test(periodValue.value))periodValue.value=today.getFullYear()+'-'+pad(today.getMonth()+1);
     periodValue.setAttribute('aria-label','Pilih bulan');
   }else if(mode==='tahunan'){
     periodValue.type='number';periodValue.min='1900';periodValue.max='2199';periodValue.step='1';
     if(!/^\d{4}$/.test(periodValue.value))periodValue.value=String(today.getFullYear());
     periodValue.setAttribute('aria-label','Pilih tahun');
   }
 }
 if(periodSelect&&periodValue){
   configurePeriodInput();
   periodSelect.addEventListener('change',()=>{configurePeriodInput();cariLive(input.value,true,true);});
   periodValue.addEventListener('change',()=>cariLive(input.value,true,true));
 }
 window.addEventListener('popstate',()=>{
   const params=new URLSearchParams(window.location.search);
   input.value=params.get('q')||'';
   if(periodSelect)periodSelect.value=params.get('periode')||'semua';
   if(periodValue)periodValue.value=params.get('nilai_periode')||'';
   configurePeriodInput();
   lastQuery='\\0';
   if(clearButton)clearButton.hidden=!input.value.trim();
   cariLive(input.value,false);
 });
})();

// Delegasi event agar tombol Lihat tetap aktif setelah hasil LIVE diperbarui.
document.getElementById('daftarArsip').addEventListener('click',event=>{
 const btn=event.target.closest('[data-arsip-id]');
 if(btn)lihatArsip(btn.dataset.arsipId,btn.dataset.arsipKode);
});
document.getElementById('previewArsipModal').addEventListener('hidden.bs.modal',()=>{document.getElementById('previewArsipFrame').src='about:blank';});
</script>
</body></html>
