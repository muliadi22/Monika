<?php
// admin/target_kuota_eicv.php — target bulanan dan realisasi otomatis dari kuota yang disetujui.
session_start();
date_default_timezone_set('Asia/Makassar');
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin']);
if (empty($_SESSION['admin_logged_in'])) { header('Location: login.php'); exit(); }
if (empty($_SESSION['csrf_target_eicv'])) $_SESSION['csrf_target_eicv'] = bin2hex(random_bytes(32));
$nama_admin = $_SESSION['nama_lengkap'] ?? 'Administrator Utama';
function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function angka($v) { return number_format((float)$v, 0, ',', '.'); }
$bulanNama = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
// Tabel khusus target. Tidak mengubah tabel permohonan yang sudah ada.
$buat = "CREATE TABLE IF NOT EXISTS target_kuota_eicv (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tahun SMALLINT UNSIGNED NOT NULL,
 bulan TINYINT UNSIGNED NOT NULL,
 target_kuota BIGINT UNSIGNED NOT NULL DEFAULT 0,
 dibuat_oleh VARCHAR(100) NULL,
 dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 diubah_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY unik_periode (tahun, bulan)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
if (!mysqli_query($conn, $buat)) die('Gagal menyiapkan tabel target kuota EICV. Periksa hak akses database.');
$pesan = ''; $jenisPesan = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf_target_eicv'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); die('Sesi tidak valid. Muat ulang halaman.'); }
  $tahunPost = filter_var($_POST['tahun'] ?? null, FILTER_VALIDATE_INT);
  $targetBulananPost = $_POST['target_bulanan'] ?? [];
  $valid = $tahunPost && $tahunPost >= 2000 && $tahunPost <= 65535 && is_array($targetBulananPost);
  $nilaiTarget = [];
  for ($i = 1; $i <= 12; $i++) {
    $nilai = filter_var($targetBulananPost[$i] ?? null, FILTER_VALIDATE_INT);
    if ($nilai === false || $nilai === null || $nilai < 0) { $valid = false; break; }
    $nilaiTarget[$i] = $nilai;
  }
  if (!$valid) {
    $pesan = 'Periksa kembali tahun dan seluruh target bulanan. Isi setiap bulan dengan angka 0 atau lebih.'; $jenisPesan = 'danger';
  } else {
    $admin = (string)($_SESSION['nama_lengkap'] ?? 'Admin');
    $st = mysqli_prepare($conn, 'INSERT INTO target_kuota_eicv (tahun, bulan, target_kuota, dibuat_oleh) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE target_kuota=VALUES(target_kuota), dibuat_oleh=VALUES(dibuat_oleh)');
    if ($st) {
      mysqli_begin_transaction($conn);
      $ok = true;
      foreach ($nilaiTarget as $bulanPost => $targetPost) {
        mysqli_stmt_bind_param($st, 'iiis', $tahunPost, $bulanPost, $targetPost, $admin);
        if (!mysqli_stmt_execute($st)) { $ok = false; break; }
      }
      if ($ok) {
        mysqli_commit($conn);
        $pesan = 'Target kuota EICV Januari–Desember berhasil disimpan.';
      } else {
        mysqli_rollback($conn);
        $pesan = 'Target bulanan gagal disimpan: '.mysqli_stmt_error($st); $jenisPesan = 'danger';
      }
      mysqli_stmt_close($st);
    } else { $pesan = 'Tidak dapat menyiapkan penyimpanan target bulanan.'; $jenisPesan = 'danger'; }
  }
}
$tahun = isset($_REQUEST['tahun']) && preg_match('/^[0-9]{4,5}$/', (string)$_REQUEST['tahun']) && (int)$_REQUEST['tahun'] >= 2000 && (int)$_REQUEST['tahun'] <= 65535 ? (int)$_REQUEST['tahun'] : (int)date('Y');
$bulanDipilih = isset($_REQUEST['bulan']) && filter_var($_REQUEST['bulan'], FILTER_VALIDATE_INT) !== false && (int)$_REQUEST['bulan'] >= 1 && (int)$_REQUEST['bulan'] <= 12 ? (int)$_REQUEST['bulan'] : (int)date('n');
$targetMap = [];
$qT = mysqli_prepare($conn, 'SELECT bulan, target_kuota FROM target_kuota_eicv WHERE tahun=?');
mysqli_stmt_bind_param($qT, 'i', $tahun); mysqli_stmt_execute($qT); $rT = mysqli_stmt_get_result($qT);
while ($rT && $r = mysqli_fetch_assoc($rT)) $targetMap[(int)$r['bulan']] = $r;
mysqli_stmt_close($qT);
// Realisasi berasal dari total kuota_disetujui permohonan yang telah Selesai,
// dikelompokkan berdasarkan tanggal_proses (tanggal kuota dibagikan/diproses admin).
$realMap = array_fill(1, 12, 0);
$qR = mysqli_prepare($conn, "SELECT MONTH(tanggal_proses) AS bulan, SUM(COALESCE(kuota_disetujui,0)) AS total FROM permohonan WHERE YEAR(tanggal_proses)=? AND status_permohonan='Selesai' AND kuota_disetujui IS NOT NULL GROUP BY MONTH(tanggal_proses)");
if ($qR) { mysqli_stmt_bind_param($qR, 'i', $tahun); mysqli_stmt_execute($qR); $rR = mysqli_stmt_get_result($qR); while ($rR && $r = mysqli_fetch_assoc($rR)) $realMap[(int)$r['bulan']] = (int)$r['total']; mysqli_stmt_close($qR); }
$labels=[]; $targetData=[]; $realData=[]; $capaianData=[]; $totalTarget=0; $totalReal=0;
for($i=1;$i<=12;$i++){ $t=(int)($targetMap[$i]['target_kuota'] ?? 0); $r=(int)$realMap[$i]; $c=$t>0?round($r/$t*100,2):0; $labels[]=$bulanNama[$i]; $targetData[]=$t; $realData[]=$r; $capaianData[]=$c; $totalTarget+=$t; $totalReal+=$r; }
$totalCapaian=$totalTarget>0?round($totalReal/$totalTarget*100,2):0;
$targetBulanDipilih=(int)($targetMap[$bulanDipilih]['target_kuota'] ?? 0);
$realisasiBulanDipilih=(int)($realMap[$bulanDipilih] ?? 0);
$capaianBulanDipilih=$targetBulanDipilih>0?round($realisasiBulanDipilih/$targetBulanDipilih*100,2):0;
function statusCapaian($target, $realisasi) {
  if ((float)$target <= 0) return ['class'=>'status-empty','row'=>'row-empty','label'=>'Target belum diisi','color'=>'#94a3b8'];
  if ((float)$realisasi >= (float)$target) return ['class'=>'status-achieved','row'=>'row-achieved','label'=>((float)$realisasi > (float)$target ? 'Melebihi target' : 'Target tercapai'),'color'=>'#10b981'];
  return ['class'=>'status-progress','row'=>'row-progress','label'=>'Belum tercapai','color'=>'#F04438'];
}
$statusBulanDipilih = statusCapaian($targetBulanDipilih, $realisasiBulanDipilih);
$statusTahunan = statusCapaian($totalTarget, $totalReal);

$chartLabels=json_encode($labels, JSON_UNESCAPED_UNICODE); $chartTarget=json_encode($targetData); $chartReal=json_encode($realData); $chartCapaian=json_encode($capaianData);
?>
<!doctype html><html lang="id" data-theme="light" data-bs-theme="light"><head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<script>(function(){var t='light';try{t=localStorage.getItem('eicv-theme')||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')}catch(e){}document.documentElement.setAttribute('data-theme',t);document.documentElement.setAttribute('data-bs-theme',t)})();</script><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Target Kuota - Admin Portal</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script><script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
:root{--ink:#172b4d;--muted:#718096;--green:#087f5b;--green2:#0f9f75;--gold:#c59b45;--line:#e8edf2;--bg:#f4f7fb}*{box-sizing:border-box}body{font-family:'Plus Jakarta Sans',sans-serif;background:var(--bg);color:var(--ink);margin:0}.layout{display:block;min-height:100vh}.side{display:none!important}.brand{font-size:1.25rem;font-weight:800;letter-spacing:.5px;padding:8px 12px 28px}.brand small{display:block;font-size:.67rem;font-weight:500;opacity:.7;letter-spacing:1px;margin-top:4px}.navlabel{font-size:.66rem;letter-spacing:1.5px;text-transform:uppercase;color:#a9c9bd;padding:12px}.navitem{display:flex;align-items:center;gap:12px;color:#e4f3ec;text-decoration:none;padding:12px 14px;border-radius:14px;font-size:.88rem;margin:3px 0}.navitem:hover,.navitem.active{background:rgba(255,255,255,.14);color:#fff}.navitem.active{box-shadow:inset 3px 0 var(--gold)}.main{width:100%;max-width:1600px;margin:0 auto;padding:0 clamp(16px,3vw,42px) 36px}.top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:26px}.eyebrow{color:var(--green);font-weight:800;font-size:.72rem;letter-spacing:1.4px;text-transform:uppercase}.h-title{font-size:clamp(1.4rem,2.4vw,2rem);font-weight:800;margin:4px 0}.sub{color:var(--muted);font-size:.88rem}.surface{background:#fff;border:1px solid var(--line);border-radius:20px;box-shadow:0 8px 28px rgba(23,43,77,.045)}.kpi{padding:20px;position:relative;overflow:hidden}.kpi:after{content:'';position:absolute;width:90px;height:90px;border-radius:50%;right:-25px;top:-30px;background:rgba(8,127,91,.07)}.kpi-label{color:var(--muted);font-size:.78rem;font-weight:700}.kpi-value{font-size:1.65rem;font-weight:800;margin-top:8px}.kpi-icon{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;background:#e8f5ef;color:var(--green);font-size:1.1rem}.section-title{font-size:1rem;font-weight:800;margin:0}.form-control,.form-select{border-radius:11px;padding:.7rem .85rem;border-color:#dfe7e4}.form-label{font-size:.78rem;font-weight:700;color:#536579}.btn-green{background:var(--green);border:0;color:white;border-radius:12px;padding:.7rem 1.1rem;font-weight:700}.btn-green:hover{background:#066b4d;color:white}.btn-outline-green{border:1px solid var(--green);color:var(--green);border-radius:12px;font-weight:700}.table thead th{font-size:.72rem;color:#617286;text-transform:uppercase;letter-spacing:.5px;background:#f6f9f8;white-space:nowrap}.table td{font-size:.84rem;vertical-align:middle}.pill{background:#e7f5ef;color:#087f5b;border-radius:30px;padding:5px 10px;font-weight:800;font-size:.76rem}.chart-wrap{height:330px;position:relative}.table-responsive{border-radius:14px}.footnote{font-size:.75rem;color:var(--muted)}
/* Penanda capaian yang mudah dibaca, tetap selaras dengan tema MONIKA */
.status-legend{display:flex;flex-wrap:wrap;gap:9px;margin:0 0 14px}
.status-key{display:inline-flex;align-items:center;gap:7px;padding:6px 10px;border-radius:30px;font-size:.72rem;font-weight:800;border:1px solid transparent}
.status-dot{width:9px;height:9px;border-radius:50%;display:inline-block}
.status-achieved{background:rgba(16,185,129,.12)!important;color:#047857!important;border-color:rgba(16,185,129,.28)!important}
.status-progress{background:rgba(240,68,56,.12)!important;color:#c62828!important;border-color:rgba(240,68,56,.32)!important}
.status-empty{background:rgba(148,163,184,.14)!important;color:#64748b!important;border-color:rgba(148,163,184,.28)!important}
.row-achieved td{background:rgba(16,185,129,.055)!important}
.row-progress td{background:rgba(245,158,11,.065)!important}
.row-empty td{background:rgba(148,163,184,.045)!important}
.capaian-cell{min-width:190px}
.capaian-track{height:7px;background:rgba(148,163,184,.18);border-radius:20px;overflow:hidden;margin-top:6px}
.capaian-fill{height:100%;border-radius:20px;transition:width .25s ease}
.kpi-status{display:inline-flex;align-items:center;gap:6px;font-size:.72rem;font-weight:800;border-radius:30px;padding:5px 9px;margin-top:8px}
[data-theme="dark"] .status-achieved{color:#6ee7b7!important}
[data-theme="dark"] .status-progress{background:rgba(248,113,113,.16)!important;color:#fca5a5!important;border-color:rgba(248,113,113,.34)!important}
@media(max-width:600px){.capaian-cell{min-width:150px}.status-legend{gap:6px}}

/* Kartu ringkasan tahunan dan bulanan: warna lembut per jenis indikator */
.surface.kpi.kpi-target{background:linear-gradient(135deg,rgba(99,102,241,.14),rgba(255,255,255,.96) 78%)!important;border-color:rgba(99,102,241,.25)!important}
.surface.kpi.kpi-realisasi{background:linear-gradient(135deg,rgba(14,165,233,.14),rgba(255,255,255,.96) 78%)!important;border-color:rgba(14,165,233,.25)!important}
.surface.kpi.kpi-capaian{background:linear-gradient(135deg,rgba(16,185,129,.14),rgba(255,255,255,.96) 78%)!important;border-color:rgba(16,185,129,.25)!important}
.kpi-target .kpi-icon{background:rgba(99,102,241,.18)!important;color:#4f46e5!important}
.kpi-realisasi .kpi-icon{background:rgba(14,165,233,.18)!important;color:#0284c7!important}
.kpi-capaian .kpi-icon{background:rgba(16,185,129,.18)!important;color:#059669!important}
.kpi-target:after{background:rgba(99,102,241,.12)!important}
.kpi-realisasi:after{background:rgba(14,165,233,.12)!important}
.kpi-capaian:after{background:rgba(16,185,129,.12)!important}
[data-theme="dark"] .surface.kpi.kpi-target{background:linear-gradient(135deg,rgba(99,102,241,.23),rgba(21,27,48,.96) 78%)!important;border-color:rgba(139,147,255,.32)!important}
[data-theme="dark"] .surface.kpi.kpi-realisasi{background:linear-gradient(135deg,rgba(14,165,233,.20),rgba(21,27,48,.96) 78%)!important;border-color:rgba(56,189,248,.30)!important}
[data-theme="dark"] .surface.kpi.kpi-capaian{background:linear-gradient(135deg,rgba(16,185,129,.20),rgba(21,27,48,.96) 78%)!important;border-color:rgba(52,211,153,.30)!important}
[data-theme="dark"] .kpi-target .kpi-icon{background:rgba(139,147,255,.22)!important;color:#a5b4fc!important}
[data-theme="dark"] .kpi-realisasi .kpi-icon{background:rgba(56,189,248,.20)!important;color:#7dd3fc!important}
[data-theme="dark"] .kpi-capaian .kpi-icon{background:rgba(52,211,153,.20)!important;color:#6ee7b7!important}

.month-target-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}.month-target-item{padding:13px 14px;border:1px solid var(--line);border-radius:15px;background:var(--surface-2);min-width:0}.month-target-item .form-label{display:block;margin-bottom:7px}.month-target-item .form-control{font-weight:700;font-variant-numeric:tabular-nums}.target-form-actions{display:flex;justify-content:flex-end;align-items:center;gap:12px;margin-top:18px}@media(max-width:1100px){.month-target-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:700px){.month-target-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.target-form-actions .btn{width:100%}}@media(max-width:420px){.month-target-grid{grid-template-columns:1fr}}@media(max-width:850px){.main{padding:0 14px 24px}}@media print{body{background:#fff}.navbar-admin,.no-print,.top .btn{display:none!important}.main{padding:0}.surface{box-shadow:none;border:1px solid #ddd;break-inside:avoid}.chart-wrap{height:280px}.container-fluid{padding:0!important}.print-title{display:block!important}}

:root,[data-theme="light"]{--bg:#f8fafc;--surface:rgba(255,255,255,.88);--surface-2:#fff;--soft:#f1f5f9;--line:#e2e8f0;--ink:#1e293b;--muted:#64748b;--primary:#4f46e5;--grad:linear-gradient(135deg,#6366f1 0%,#3b82f6 100%);--shadow:0 20px 40px -15px rgba(0,0,0,.07),0 0 15px rgba(0,0,0,.02);--nav:#fff;--th:#f8fafc;--row-hover:rgba(99,102,241,.05)}
[data-theme="dark"]{--bg:#0b1020;--surface:rgba(21,27,48,.88);--surface-2:#151b30;--soft:#1b2340;--line:#29325a;--ink:#e6e9f5;--muted:#98a2c3;--primary:#8b93ff;--grad:linear-gradient(135deg,#6366f1 0%,#3b82f6 100%);--shadow:0 20px 40px -15px rgba(0,0,0,.6);--nav:#0e1326;--th:#19213d;--row-hover:rgba(139,147,255,.08)}
html,body{background:var(--bg)!important;color:var(--ink)!important}body{background-image:radial-gradient(at 0% 0%,rgba(99,102,241,.10) 0,transparent 50%),radial-gradient(at 100% 100%,rgba(255,126,103,.07) 0,transparent 50%)!important;background-attachment:fixed!important}
.navbar-admin{background:var(--nav)!important;border-bottom:1px solid var(--line)!important;backdrop-filter:blur(12px)}.brand-text{background:var(--grad);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}.user-chip{background:var(--surface-2);border:1px solid var(--line);color:var(--ink)}.theme-btn{width:42px;height:42px;border-radius:50%;border:1px solid var(--line);background:var(--surface-2);color:var(--ink);display:grid;place-items:center}.btn-executive{border-radius:50px;padding:.6rem 1.4rem;font-weight:600;font-size:.9rem}.btn-logout-merah{background:#ef4444!important;color:#fff!important;border:1px solid #dc2626!important}.btn-back{background:var(--surface-2);color:var(--ink);border:1px solid var(--line);text-decoration:none;display:inline-flex;align-items:center}.btn-back:hover{background:var(--primary);color:#fff;border-color:var(--primary)}[data-theme=light] .theme-btn .bi-sun-fill,[data-theme=dark] .theme-btn .bi-moon-stars-fill{display:none}
.main{color:var(--ink)!important}.eyebrow{color:var(--primary)!important}.h-title,.section-title,.kpi-value{color:var(--ink)!important}.sub,.footnote,.kpi-label{color:var(--muted)!important}.surface{background:var(--surface)!important;border:1px solid var(--line)!important;border-radius:24px!important;box-shadow:var(--shadow)!important;backdrop-filter:blur(10px)}.kpi:after{background:rgba(99,102,241,.08)!important}.kpi-icon{background:rgba(99,102,241,.12)!important;color:var(--primary)!important}.pill{background:rgba(99,102,241,.12)!important;color:var(--primary)!important;border:1px solid rgba(99,102,241,.22)}
.form-control,.form-select{background:var(--surface-2)!important;color:var(--ink)!important;border-color:var(--line)!important;border-radius:14px!important}.form-control::placeholder{color:var(--muted)!important}.form-label{color:var(--muted)!important}.btn-green{background:var(--grad)!important;border:0!important;border-radius:50px!important;box-shadow:0 4px 12px rgba(79,70,229,.18)}.btn-green:hover{filter:brightness(1.05)}.btn-outline-green{border:1px solid var(--primary)!important;color:var(--primary)!important;background:transparent!important;border-radius:50px!important}.btn-outline-green:hover{background:var(--grad)!important;color:#fff!important}.table{--bs-table-bg:transparent;--bs-table-color:var(--ink);--bs-table-border-color:var(--line);color:var(--ink)!important}.table thead th{background:var(--th)!important;color:var(--muted)!important;border-color:var(--line)!important}.table td,.table tfoot td{background:transparent!important;color:var(--ink)!important;border-color:var(--line)!important}.table-hover tbody tr:hover>*{background:var(--row-hover)!important;color:var(--ink)!important}
.theme-toggle{width:42px;height:42px;border-radius:50%;border:1px solid var(--line);background:var(--surface-2);color:var(--ink);display:inline-grid;place-items:center;margin-right:8px}.theme-toggle:hover{border-color:var(--primary);color:var(--primary)}[data-theme="light"] .theme-toggle .bi-sun-fill{display:none}[data-theme="dark"] .theme-toggle .bi-moon-stars-fill{display:none}
[data-theme="dark"] .alert{background:var(--surface-2);color:var(--ink);border-color:var(--line)}[data-theme="dark"] .form-select option{background:var(--surface-2);color:var(--ink)}
@media(max-width:850px){.main{padding:0 14px 24px}}
@media print{html,body{background:#fff!important;color:#111!important}.navbar-admin,.theme-toggle{display:none!important}.surface{background:#fff!important;color:#111!important;box-shadow:none!important}}

/* Palet indikator lebih terang dan kontras untuk kartu ringkasan */
.surface.kpi.kpi-target{background:linear-gradient(125deg,#e0e7ff 0%,#f5f3ff 72%,#ffffff 100%)!important;border:1px solid #a5b4fc!important;box-shadow:0 9px 24px rgba(79,70,229,.12)!important}
.surface.kpi.kpi-realisasi{background:linear-gradient(125deg,#dbeafe 0%,#eff6ff 72%,#ffffff 100%)!important;border:1px solid #7dd3fc!important;box-shadow:0 9px 24px rgba(2,132,199,.12)!important}
.surface.kpi.kpi-capaian.status-achieved{background:linear-gradient(125deg,#bbf7d0 0%,#dcfce7 72%,#ffffff 100%)!important;border:1px solid #4ade80!important;box-shadow:0 9px 24px rgba(22,163,74,.13)!important}
.surface.kpi.kpi-capaian.status-progress{background:linear-gradient(125deg,#fee2e2 0%,#fff1f2 72%,#ffffff 100%)!important;border:1px solid #fda4af!important;box-shadow:0 9px 24px rgba(225,29,72,.14)!important}
.surface.kpi.kpi-capaian.status-empty{background:linear-gradient(125deg,#e2e8f0 0%,#f1f5f9 72%,#ffffff 100%)!important;border:1px solid #cbd5e1!important}
.surface.kpi.kpi-target .kpi-label,.surface.kpi.kpi-target .kpi-value{color:#3730a3!important}
.surface.kpi.kpi-realisasi .kpi-label,.surface.kpi.kpi-realisasi .kpi-value{color:#075985!important}
.surface.kpi.kpi-capaian.status-achieved .kpi-label,.surface.kpi.kpi-capaian.status-achieved .kpi-value{color:#166534!important}
.surface.kpi.kpi-capaian.status-progress .kpi-label,.surface.kpi.kpi-capaian.status-progress .kpi-value{color:#b91c1c!important}
.surface.kpi.kpi-capaian.status-empty .kpi-label,.surface.kpi.kpi-capaian.status-empty .kpi-value{color:#475569!important}
.kpi-target .kpi-icon{background:#c7d2fe!important;color:#4338ca!important}
.kpi-realisasi .kpi-icon{background:#bae6fd!important;color:#0369a1!important}
.kpi-capaian.status-achieved .kpi-icon{background:#86efac!important;color:#166534!important}
.kpi-capaian.status-progress .kpi-icon{background:#fecaca!important;color:#b91c1c!important}
.kpi-capaian.status-empty .kpi-icon{background:#cbd5e1!important;color:#475569!important}
[data-theme="dark"] .surface.kpi.kpi-target{background:linear-gradient(125deg,#312e81,#1e1b4b)!important;border-color:#6366f1!important}
[data-theme="dark"] .surface.kpi.kpi-realisasi{background:linear-gradient(125deg,#0c4a6e,#082f49)!important;border-color:#0ea5e9!important}
[data-theme="dark"] .surface.kpi.kpi-capaian.status-achieved{background:linear-gradient(125deg,#14532d,#052e16)!important;border-color:#22c55e!important}
[data-theme="dark"] .surface.kpi.kpi-capaian.status-progress{background:linear-gradient(125deg,#7f1d1d,#450a0a)!important;border-color:#f87171!important}
[data-theme="dark"] .surface.kpi.kpi-capaian.status-empty{background:linear-gradient(125deg,#334155,#1e293b)!important;border-color:#64748b!important}
[data-theme="dark"] .surface.kpi.kpi-target .kpi-label,[data-theme="dark"] .surface.kpi.kpi-target .kpi-value,[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-label,[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-value,[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-label,[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-value{color:#f8fafc!important}


/* MONIKA COLOR REFRESH: palet bulan yang berbeda, kontras, dan tetap nyaman dibaca */
.month-target-item{position:relative;overflow:hidden;border-radius:18px!important;padding:15px!important;transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease;background:var(--month-bg,#fff)!important;border:1px solid var(--month-border,#dbe3ef)!important;box-shadow:0 8px 20px rgba(30,41,59,.055)}
.month-target-item:before{content:"";position:absolute;left:0;top:0;bottom:0;width:5px;background:var(--month-accent,#6366f1)}
.month-target-item:after{content:"";position:absolute;width:76px;height:76px;right:-30px;top:-38px;border-radius:50%;background:var(--month-glow,rgba(99,102,241,.10));pointer-events:none}
.month-target-item:hover{transform:translateY(-2px);box-shadow:0 13px 26px rgba(30,41,59,.10);border-color:var(--month-accent)!important}
.month-target-item .form-label{position:relative;z-index:1;color:var(--month-ink,#334155)!important;font-weight:800!important}
.month-target-item .form-control{position:relative;z-index:1;background:rgba(255,255,255,.92)!important;border:1px solid rgba(148,163,184,.35)!important;color:#1e293b!important;border-radius:14px!important;box-shadow:inset 0 1px 2px rgba(15,23,42,.025)}
.month-target-item .form-control:focus{border-color:var(--month-accent)!important;box-shadow:0 0 0 3px var(--month-glow)!important}
.month-target-item:nth-child(12n+1){--month-bg:linear-gradient(135deg,#eef2ff,#f8faff);--month-border:#c7d2fe;--month-accent:#6366f1;--month-ink:#4338ca;--month-glow:rgba(99,102,241,.16)}
.month-target-item:nth-child(12n+2){--month-bg:linear-gradient(135deg,#ecfeff,#f7feff);--month-border:#a5f3fc;--month-accent:#06b6d4;--month-ink:#0e7490;--month-glow:rgba(6,182,212,.16)}
.month-target-item:nth-child(12n+3){--month-bg:linear-gradient(135deg,#fff7ed,#fffdfa);--month-border:#fed7aa;--month-accent:#f97316;--month-ink:#c2410c;--month-glow:rgba(249,115,22,.16)}
.month-target-item:nth-child(12n+4){--month-bg:linear-gradient(135deg,#fdf2f8,#fffafd);--month-border:#fbcfe8;--month-accent:#ec4899;--month-ink:#be185d;--month-glow:rgba(236,72,153,.16)}
.month-target-item:nth-child(12n+5){--month-bg:linear-gradient(135deg,#ecfdf5,#f8fffb);--month-border:#a7f3d0;--month-accent:#10b981;--month-ink:#047857;--month-glow:rgba(16,185,129,.16)}
.month-target-item:nth-child(12n+6){--month-bg:linear-gradient(135deg,#f5f3ff,#fcfbff);--month-border:#ddd6fe;--month-accent:#8b5cf6;--month-ink:#6d28d9;--month-glow:rgba(139,92,246,.16)}
.month-target-item:nth-child(12n+7){--month-bg:linear-gradient(135deg,#eff6ff,#f9fbff);--month-border:#bfdbfe;--month-accent:#3b82f6;--month-ink:#1d4ed8;--month-glow:rgba(59,130,246,.16)}
.month-target-item:nth-child(12n+8){--month-bg:linear-gradient(135deg,#fffbeb,#fffefa);--month-border:#fde68a;--month-accent:#eab308;--month-ink:#a16207;--month-glow:rgba(234,179,8,.17)}
.month-target-item:nth-child(12n+9){--month-bg:linear-gradient(135deg,#f0fdfa,#f8fffe);--month-border:#99f6e4;--month-accent:#14b8a6;--month-ink:#0f766e;--month-glow:rgba(20,184,166,.16)}
.month-target-item:nth-child(12n+10){--month-bg:linear-gradient(135deg,#fff1f2,#fffafa);--month-border:#fecdd3;--month-accent:#f43f5e;--month-ink:#be123c;--month-glow:rgba(244,63,94,.16)}
.month-target-item:nth-child(12n+11){--month-bg:linear-gradient(135deg,#f7fee7,#fcfff7);--month-border:#d9f99d;--month-accent:#84cc16;--month-ink:#4d7c0f;--month-glow:rgba(132,204,22,.16)}
.month-target-item:nth-child(12n+12){--month-bg:linear-gradient(135deg,#f1f5f9,#fbfdff);--month-border:#cbd5e1;--month-accent:#64748b;--month-ink:#475569;--month-glow:rgba(100,116,139,.16)}
.target-form-actions .btn-green{background:linear-gradient(115deg,#6366f1 0%,#4f46e5 48%,#2563eb 100%)!important;box-shadow:0 10px 22px rgba(79,70,229,.24)!important;border-radius:999px!important;padding:.78rem 1.35rem!important}
.target-form-actions .btn-green:hover{transform:translateY(-1px);filter:saturate(1.12);box-shadow:0 14px 26px rgba(79,70,229,.30)!important}
.chart-wrap{border-radius:18px}.chart-wrap canvas{min-height:320px!important}@media(max-width:700px){.chart-wrap canvas{min-height:280px!important}}
.surface:has(.chart-wrap){background:linear-gradient(145deg,var(--surface),rgba(99,102,241,.035))!important}
[data-theme="dark"] .month-target-item{box-shadow:0 10px 24px rgba(0,0,0,.18)}
[data-theme="dark"] .month-target-item .form-control{background:rgba(15,23,42,.78)!important;color:#f8fafc!important;border-color:rgba(148,163,184,.28)!important}
[data-theme="dark"] .month-target-item .form-label{color:var(--month-ink)!important}
[data-theme="dark"] .month-target-item:nth-child(12n+1){--month-bg:linear-gradient(135deg,#24265a,#171b3a);--month-border:#5557b8;--month-ink:#c7d2fe;--month-glow:rgba(129,140,248,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+2){--month-bg:linear-gradient(135deg,#123e4b,#102b3b);--month-border:#0e7490;--month-ink:#a5f3fc;--month-glow:rgba(6,182,212,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+3){--month-bg:linear-gradient(135deg,#542b18,#352017);--month-border:#c2410c;--month-ink:#fed7aa;--month-glow:rgba(249,115,22,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+4){--month-bg:linear-gradient(135deg,#4a1938,#30172b);--month-border:#be185d;--month-ink:#fbcfe8;--month-glow:rgba(236,72,153,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+5){--month-bg:linear-gradient(135deg,#104333,#102d2a);--month-border:#059669;--month-ink:#a7f3d0;--month-glow:rgba(16,185,129,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+6){--month-bg:linear-gradient(135deg,#39246b,#241b49);--month-border:#7c3aed;--month-ink:#ddd6fe;--month-glow:rgba(139,92,246,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+7){--month-bg:linear-gradient(135deg,#173b69,#152b49);--month-border:#2563eb;--month-ink:#bfdbfe;--month-glow:rgba(59,130,246,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+8){--month-bg:linear-gradient(135deg,#4b3b12,#302710);--month-border:#a16207;--month-ink:#fde68a;--month-glow:rgba(234,179,8,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+9){--month-bg:linear-gradient(135deg,#12443f,#102d32);--month-border:#0f766e;--month-ink:#99f6e4;--month-glow:rgba(20,184,166,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+10){--month-bg:linear-gradient(135deg,#4b1d2b,#301824);--month-border:#be123c;--month-ink:#fecdd3;--month-glow:rgba(244,63,94,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+11){--month-bg:linear-gradient(135deg,#354b17,#233018);--month-border:#65a30d;--month-ink:#d9f99d;--month-glow:rgba(132,204,22,.22)}
[data-theme="dark"] .month-target-item:nth-child(12n+12){--month-bg:linear-gradient(135deg,#334155,#1e293b);--month-border:#64748b;--month-ink:#cbd5e1;--month-glow:rgba(100,116,139,.22)}


/* === SINKRONISASI WARNA KARTU RINGKASAN DENGAN DASHBOARD MONIKA === */
.surface.kpi.kpi-target,
.surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%)!important;
  border:1px solid #6366f1!important;
  color:#fff!important;
  border-radius:21px!important;
  box-shadow:0 12px 26px rgba(30,41,59,.10)!important;
}
.surface.kpi.kpi-realisasi,
.surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%)!important;
  border:1px solid #0284c7!important;
  color:#fff!important;
  border-radius:21px!important;
  box-shadow:0 12px 26px rgba(30,41,59,.10)!important;
}
/* Warna kartu Capaian dibuat tetap oranye seperti Dashboard MONIKA.
   Perubahan tahun/bulan/status hanya mengubah angka dan label, bukan warna kartu. */
.surface.kpi.kpi-capaian,
.surface.kpi.kpi-capaian:hover {
  background:linear-gradient(130deg,#f08a00 0%,#ffad1f 48%,#ffd447 100%)!important;
  border:1px solid #f59e0b!important;
  color:#7c2d12!important;
  border-radius:21px!important;
  box-shadow:0 12px 26px rgba(217,119,6,.14)!important;
}
.surface.kpi.kpi-target .kpi-label,
.surface.kpi.kpi-target .kpi-value,
.surface.kpi.kpi-target .footnote,
.surface.kpi.kpi-realisasi .kpi-label,
.surface.kpi.kpi-realisasi .kpi-value,
.surface.kpi.kpi-realisasi .footnote,
.surface.kpi.kpi-capaian .kpi-label,
.surface.kpi.kpi-capaian .kpi-value,
.surface.kpi.kpi-capaian .footnote {
  color:inherit!important;
}
.surface.kpi.kpi-target:after,
.surface.kpi.kpi-realisasi:after,
.surface.kpi.kpi-capaian:after {
  background:rgba(255,255,255,.34)!important;
  width:112px!important;height:112px!important;right:-32px!important;top:-48px!important;
}
.surface.kpi.kpi-target .kpi-icon,
.surface.kpi.kpi-realisasi .kpi-icon,
.surface.kpi.kpi-capaian .kpi-icon {
  color:#fff!important;
  background:rgba(255,255,255,.22)!important;
  border:1px solid rgba(255,255,255,.30)!important;
}
.surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.90)!important;
  color:#334155!important;
  border:0!important;
  box-shadow:0 2px 8px rgba(15,23,42,.08)!important;
}
/* Tema gelap mengikuti palet kartu Dashboard MONIKA. */
[data-theme="dark"] .surface.kpi.kpi-target,
[data-theme="dark"] .surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9)!important;
  border-color:#818cf8!important;color:#eef2ff!important;
}
[data-theme="dark"] .surface.kpi.kpi-realisasi,
[data-theme="dark"] .surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490)!important;
  border-color:#38bdf8!important;color:#e0f2fe!important;
}
/* Tema gelap: kartu Capaian tetap memakai gradasi oranye Dashboard. */
[data-theme="dark"] .surface.kpi.kpi-capaian,
[data-theme="dark"] .surface.kpi.kpi-capaian:hover {
  background:linear-gradient(130deg,#a84b08 0%,#d97706 48%,#fbbf24 100%)!important;
  border-color:#f59e0b!important;
  color:#fff7ed!important;
}
[data-theme="dark"] .surface.kpi.kpi-target .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-target .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-target .footnote,
[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-realisasi .footnote,
[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-capaian .footnote {color:inherit!important}
[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.90)!important;color:#334155!important;
}
@media(max-width:767px){
  .surface.kpi.kpi-target,.surface.kpi.kpi-realisasi,.surface.kpi.kpi-capaian {
    border-radius:18px!important;
  }
}


/* FINAL FIX: light mode harus identik dengan kartu ringkasan Dashboard MONIKA.
   Diletakkan paling akhir agar tidak ditimpa aturan warna lama. */
:root[data-theme="light"] .surface.kpi.kpi-target,
:root[data-theme="light"] .surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%)!important;
  border:1px solid #6366f1!important;color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-realisasi,
:root[data-theme="light"] .surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%)!important;
  border:1px solid #0284c7!important;color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-achieved,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-achieved:hover {
  background:linear-gradient(130deg,#059669 0%,#10b981 48%,#6ee7b7 100%)!important;
  border:1px solid #059669!important;color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-progress,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-progress:hover {
  background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%)!important;
  border:1px solid #d97706!important;color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-empty,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-empty:hover {
  background:linear-gradient(130deg,#475569 0%,#64748b 52%,#cbd5e1 100%)!important;
  border:1px solid #64748b!important;color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-target .kpi-label,
:root[data-theme="light"] .surface.kpi.kpi-target .kpi-value,
:root[data-theme="light"] .surface.kpi.kpi-target .footnote,
:root[data-theme="light"] .surface.kpi.kpi-realisasi .kpi-label,
:root[data-theme="light"] .surface.kpi.kpi-realisasi .kpi-value,
:root[data-theme="light"] .surface.kpi.kpi-realisasi .footnote,
:root[data-theme="light"] .surface.kpi.kpi-capaian .footnote {
  color:#fff!important;
}
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-progress .kpi-label,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-progress .kpi-value,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-achieved .kpi-label,
:root[data-theme="light"] .surface.kpi.kpi-capaian.status-achieved .kpi-value {
  color:#7f1d1d!important;
}
:root[data-theme="light"] .surface.kpi.kpi-target .kpi-icon,
:root[data-theme="light"] .surface.kpi.kpi-realisasi .kpi-icon,
:root[data-theme="light"] .surface.kpi.kpi-capaian .kpi-icon {
  color:#fff!important;background:rgba(255,255,255,.22)!important;
  border:1px solid rgba(255,255,255,.30)!important;
}
:root[data-theme="light"] .surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.92)!important;color:#334155!important;
  border:0!important;
}


/* FIX FINAL: warna kartu ringkasan selalu mengikuti palet Dashboard MONIKA.
   Warna kartu tidak bergantung pada status capaian atau pilihan bulan/tahun. */
.surface.kpi.kpi-target,
.surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%)!important;
  border:1px solid #6366f1!important;
  color:#fff!important;
}
.surface.kpi.kpi-realisasi,
.surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%)!important;
  border:1px solid #0284c7!important;
  color:#fff!important;
}
/* Capaian selalu oranye-kuning seperti kartu Capaian pada Dashboard.
   Kelas status-achieved/status-progress/status-empty hanya mengubah label status,
   bukan warna latar kartu. */
.surface.kpi.kpi-capaian,
.surface.kpi.kpi-capaian:hover,
.surface.kpi.kpi-capaian.status-achieved,
.surface.kpi.kpi-capaian.status-progress,
.surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%)!important;
  border:1px solid #d97706!important;
  color:#fff!important;
}
.surface.kpi.kpi-target .kpi-label,
.surface.kpi.kpi-target .kpi-value,
.surface.kpi.kpi-target .footnote,
.surface.kpi.kpi-realisasi .kpi-label,
.surface.kpi.kpi-realisasi .kpi-value,
.surface.kpi.kpi-realisasi .footnote,
.surface.kpi.kpi-capaian .kpi-label,
.surface.kpi.kpi-capaian .kpi-value,
.surface.kpi.kpi-capaian .footnote {
  color:#fff!important;
}
.surface.kpi.kpi-target .kpi-icon,
.surface.kpi.kpi-realisasi .kpi-icon,
.surface.kpi.kpi-capaian .kpi-icon {
  color:#fff!important;
  background:rgba(255,255,255,.22)!important;
  border:1px solid rgba(255,255,255,.30)!important;
}
.surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.90)!important;
  color:#334155!important;
  border:0!important;
  box-shadow:0 2px 8px rgba(15,23,42,.08)!important;
}
/* Tema gelap memakai gradasi yang sama persis dengan Dashboard. */
[data-theme="dark"] .surface.kpi.kpi-target,
[data-theme="dark"] .surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9)!important;
  border-color:#818cf8!important;
  color:#eef2ff!important;
}
[data-theme="dark"] .surface.kpi.kpi-realisasi,
[data-theme="dark"] .surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490)!important;
  border-color:#38bdf8!important;
  color:#e0f2fe!important;
}
[data-theme="dark"] .surface.kpi.kpi-capaian,
[data-theme="dark"] .surface.kpi.kpi-capaian:hover,
[data-theme="dark"] .surface.kpi.kpi-capaian.status-achieved,
[data-theme="dark"] .surface.kpi.kpi-capaian.status-progress,
[data-theme="dark"] .surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#78350f,#b45309 55%,#d97706)!important;
  border-color:#fbbf24!important;
  color:#fffbeb!important;
}
[data-theme="dark"] .surface.kpi.kpi-target .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-target .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-target .footnote,
[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-realisasi .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-realisasi .footnote,
[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-label,
[data-theme="dark"] .surface.kpi.kpi-capaian .kpi-value,
[data-theme="dark"] .surface.kpi.kpi-capaian .footnote {
  color:inherit!important;
}


/* Perapian kartu: angka Target dan Realisasi berada di tengah area kartu. */
.surface.kpi.kpi-target .kpi-value,
.surface.kpi.kpi-realisasi .kpi-value {
  text-align:center!important;
  width:100%;
}

/* === WARNA KPI SAMA DENGAN DASHBOARD MONIKA; TIDAK BERGANTUNG DATA/PERIODE/STATUS === */
/* Tema terang: menyalin palet tk-purple, tk-blue, dan tk-orange dari dashboard.php. */
html[data-theme="light"] .surface.kpi.kpi-target,
html[data-theme="light"] .surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%)!important;
  border:1px solid #6366f1!important;color:#fff!important;
}
html[data-theme="light"] .surface.kpi.kpi-realisasi,
html[data-theme="light"] .surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%)!important;
  border:1px solid #0284c7!important;color:#fff!important;
}
/* Capaian selalu oranye, meskipun status tercapai/belum tercapai/target kosong. */
html[data-theme="light"] .surface.kpi.kpi-capaian,
html[data-theme="light"] .surface.kpi.kpi-capaian:hover,
html[data-theme="light"] .surface.kpi.kpi-capaian.status-achieved,
html[data-theme="light"] .surface.kpi.kpi-capaian.status-progress,
html[data-theme="light"] .surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%)!important;
  border:1px solid #d97706!important;color:#fff!important;
}

/* Tema gelap: menyalin palet gelap Dashboard MONIKA; Capaian tetap oranye. */
html[data-theme="dark"] .surface.kpi.kpi-target,
html[data-theme="dark"] .surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9)!important;
  border:1px solid #818cf8!important;color:#eef2ff!important;
}
html[data-theme="dark"] .surface.kpi.kpi-realisasi,
html[data-theme="dark"] .surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490)!important;
  border:1px solid #38bdf8!important;color:#e0f2fe!important;
}
html[data-theme="dark"] .surface.kpi.kpi-capaian,
html[data-theme="dark"] .surface.kpi.kpi-capaian:hover,
html[data-theme="dark"] .surface.kpi.kpi-capaian.status-achieved,
html[data-theme="dark"] .surface.kpi.kpi-capaian.status-progress,
html[data-theme="dark"] .surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#78350f,#b45309 55%,#d97706)!important;
  border:1px solid #fbbf24!important;color:#fffbeb!important;
}

/* Isi kartu, ikon, dan ornamen mengikuti warna kartu; kelas status tidak mengubah palet. */
html[data-theme] .surface.kpi.kpi-target .kpi-label,
html[data-theme] .surface.kpi.kpi-target .kpi-value,
html[data-theme] .surface.kpi.kpi-target .footnote,
html[data-theme] .surface.kpi.kpi-realisasi .kpi-label,
html[data-theme] .surface.kpi.kpi-realisasi .kpi-value,
html[data-theme] .surface.kpi.kpi-realisasi .footnote,
html[data-theme] .surface.kpi.kpi-capaian .kpi-label,
html[data-theme] .surface.kpi.kpi-capaian .kpi-value,
html[data-theme] .surface.kpi.kpi-capaian .footnote {
  color:inherit!important;
}
html[data-theme] .surface.kpi.kpi-target .kpi-icon,
html[data-theme] .surface.kpi.kpi-realisasi .kpi-icon,
html[data-theme] .surface.kpi.kpi-capaian .kpi-icon {
  color:#fff!important;background:rgba(255,255,255,.22)!important;
  border:1px solid rgba(255,255,255,.30)!important;
}
html[data-theme] .surface.kpi.kpi-target:after,
html[data-theme] .surface.kpi.kpi-realisasi:after,
html[data-theme] .surface.kpi.kpi-capaian:after {
  background:rgba(255,255,255,.34)!important;
}
html[data-theme] .surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.92)!important;color:#334155!important;border:0!important;
}


/* Tabel rekap: angka Target dan Realisasi tepat di tengah kolom. */
.table-rekap-kuota thead th:nth-child(2),
.table-rekap-kuota thead th:nth-child(3),
.table-rekap-kuota tbody td:nth-child(2),
.table-rekap-kuota tbody td:nth-child(3),
.table-rekap-kuota tfoot td:nth-child(2),
.table-rekap-kuota tfoot td:nth-child(3) {
  text-align:center!important;
  vertical-align:middle!important;
}

/* FINAL FIX: kartu Capaian selalu oranye pada semua status, periode, dan tema. */
html[data-theme] body .surface.kpi.kpi-capaian,
html[data-theme] body .surface.kpi.kpi-capaian:hover {
  background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%)!important;
  border:1px solid #d97706!important;
  color:#fff!important;
}
html[data-theme] body .surface.kpi.kpi-capaian .kpi-label,
html[data-theme] body .surface.kpi.kpi-capaian .kpi-value,
html[data-theme] body .surface.kpi.kpi-capaian .footnote {
  color:#fff!important;
}
html[data-theme] body .surface.kpi.kpi-capaian .kpi-icon {
  color:#fff!important;background:rgba(255,255,255,.22)!important;
  border:1px solid rgba(255,255,255,.30)!important;
}

/* === KUNCI WARNA KARTU RINGKASAN: SAMA PERSIS DENGAN DASHBOARD ===
   Tidak dipengaruhi status-achieved/status-progress/status-empty, isi data,
   tahun, bulan, maupun hover. Status hanya mengubah teks/badge, bukan warna kartu. */
html[data-theme="light"] body div.surface.kpi.kpi-target,
html[data-theme="light"] body div.surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%) !important;
  background-color:#818cf8 !important;
  border:1px solid #6366f1 !important;
  color:#ffffff !important;
}
html[data-theme="light"] body div.surface.kpi.kpi-realisasi,
html[data-theme="light"] body div.surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%) !important;
  background-color:#0ea5e9 !important;
  border:1px solid #0284c7 !important;
  color:#ffffff !important;
}
html[data-theme="light"] body div.surface.kpi.kpi-capaian,
html[data-theme="light"] body div.surface.kpi.kpi-capaian:hover,
html[data-theme="light"] body div.surface.kpi.kpi-capaian.status-achieved,
html[data-theme="light"] body div.surface.kpi.kpi-capaian.status-progress,
html[data-theme="light"] body div.surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%) !important;
  background-color:#f59e0b !important;
  border:1px solid #d97706 !important;
  color:#ffffff !important;
}
html[data-theme="dark"] body div.surface.kpi.kpi-target,
html[data-theme="dark"] body div.surface.kpi.kpi-target:hover {
  background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9) !important;
  background-color:#4338ca !important;
  border:1px solid #818cf8 !important;
  color:#eef2ff !important;
}
html[data-theme="dark"] body div.surface.kpi.kpi-realisasi,
html[data-theme="dark"] body div.surface.kpi.kpi-realisasi:hover {
  background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490) !important;
  background-color:#075985 !important;
  border:1px solid #38bdf8 !important;
  color:#e0f2fe !important;
}
html[data-theme="dark"] body div.surface.kpi.kpi-capaian,
html[data-theme="dark"] body div.surface.kpi.kpi-capaian:hover,
html[data-theme="dark"] body div.surface.kpi.kpi-capaian.status-achieved,
html[data-theme="dark"] body div.surface.kpi.kpi-capaian.status-progress,
html[data-theme="dark"] body div.surface.kpi.kpi-capaian.status-empty {
  background:linear-gradient(130deg,#78350f,#b45309 55%,#d97706) !important;
  background-color:#b45309 !important;
  border:1px solid #fbbf24 !important;
  color:#fffbeb !important;
}
html[data-theme] body div.surface.kpi.kpi-target .kpi-label,
html[data-theme] body div.surface.kpi.kpi-target .kpi-value,
html[data-theme] body div.surface.kpi.kpi-target .footnote,
html[data-theme] body div.surface.kpi.kpi-realisasi .kpi-label,
html[data-theme] body div.surface.kpi.kpi-realisasi .kpi-value,
html[data-theme] body div.surface.kpi.kpi-realisasi .footnote,
html[data-theme] body div.surface.kpi.kpi-capaian .kpi-label,
html[data-theme] body div.surface.kpi.kpi-capaian .kpi-value,
html[data-theme] body div.surface.kpi.kpi-capaian .footnote {
  color:inherit !important;
  opacity:1 !important;
}
html[data-theme] body div.surface.kpi.kpi-target .kpi-icon,
html[data-theme] body div.surface.kpi.kpi-realisasi .kpi-icon,
html[data-theme] body div.surface.kpi.kpi-capaian .kpi-icon {
  color:#ffffff !important;
  background:rgba(255,255,255,.22) !important;
  border:1px solid rgba(255,255,255,.30) !important;
}
html[data-theme] body div.surface.kpi.kpi-target::after,
html[data-theme] body div.surface.kpi.kpi-realisasi::after,
html[data-theme] body div.surface.kpi.kpi-capaian::after {
  background:rgba(255,255,255,.34) !important;
}
html[data-theme] body div.surface.kpi.kpi-capaian .kpi-status {
  background:rgba(255,255,255,.92) !important;
  color:#334155 !important;
  border:0 !important;
}


/* === KARTU RINGKASAN: SALINAN LANGSUNG DARI DASHBOARD MONIKA (.tk-dashboard-*) ===
   Markup dan palet identik dengan dashboard.php, terang & gelap. Capaian selalu oranye,
   status hanya mengubah teks badge. Letakkan paling akhir agar tidak tertimpa aturan lama. */
.tk-dashboard-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.tk-dashboard-card{position:relative;overflow:hidden;border-radius:21px;padding:17px 19px;border:1px solid transparent;min-height:122px;box-shadow:0 12px 26px rgba(30,41,59,.10);transition:transform .18s ease,box-shadow .18s ease}
.tk-dashboard-card:hover{transform:translateY(-2px);box-shadow:0 17px 32px rgba(30,41,59,.15)}
.tk-dashboard-card:after{content:"";position:absolute;width:112px;height:112px;border-radius:50%;right:-32px;top:-48px;background:rgba(255,255,255,.34)}
.tk-dashboard-card .tk-label{font-size:.74rem;font-weight:800;letter-spacing:.02em;display:block;position:relative;z-index:1;color:inherit}
.tk-dashboard-card .tk-value{font-size:1.55rem;font-weight:900;line-height:1.2;margin-top:9px;display:block;position:relative;z-index:1;font-variant-numeric:tabular-nums;color:inherit}
.tk-dashboard-card .tk-note{font-size:.72rem;font-weight:600;margin-top:5px;display:block;position:relative;z-index:1;color:inherit}
.tk-dashboard-card .tk-icon{position:absolute;right:14px;top:13px;font-size:1.25rem;z-index:1;opacity:.95;color:inherit}
.tk-dashboard-card .tk-status{display:inline-flex;align-items:center;gap:5px;border-radius:30px;background:rgba(255,255,255,.88);color:#334155;padding:4px 8px;font-size:.68rem;font-weight:850;margin-top:7px;position:relative;z-index:1;box-shadow:0 2px 8px rgba(15,23,42,.08)}
.tk-dashboard-card.tk-purple{background:linear-gradient(130deg,#6366f1 0%,#818cf8 46%,#c4b5fd 100%);border-color:#6366f1;color:#fff}
.tk-dashboard-card.tk-blue{background:linear-gradient(130deg,#0284c7 0%,#0ea5e9 48%,#67e8f9 100%);border-color:#0284c7;color:#fff}
.tk-dashboard-card.tk-orange{background:linear-gradient(130deg,#d97706 0%,#f59e0b 48%,#fcd34d 100%);border-color:#d97706;color:#fff}
[data-theme="dark"] .tk-dashboard-card{box-shadow:0 7px 18px rgba(0,0,0,.18)}
[data-theme="dark"] .tk-dashboard-card.tk-purple{background:linear-gradient(130deg,#3730a3,#4338ca 55%,#6d28d9);border-color:#818cf8;color:#eef2ff}
[data-theme="dark"] .tk-dashboard-card.tk-blue{background:linear-gradient(130deg,#0c4a6e,#075985 55%,#0e7490);border-color:#38bdf8;color:#e0f2fe}
[data-theme="dark"] .tk-dashboard-card.tk-orange{background:linear-gradient(130deg,#78350f,#b45309 55%,#d97706);border-color:#fbbf24;color:#fffbeb}
@media(max-width:767px){.tk-dashboard-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.tk-dashboard-card{padding:13px;min-height:105px}.tk-dashboard-card .tk-value{font-size:1.35rem}}
@media(max-width:420px){.tk-dashboard-grid{grid-template-columns:1fr}}
@media print{.tk-dashboard-card{box-shadow:none!important;break-inside:avoid;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
/* Angka kartu: lebih besar dan rata tengah, seperti kartu Dashboard yang sedang tampil. */
.tk-dashboard-card .tk-value{font-size:2.5rem;text-align:center;margin-top:8px;line-height:1.1}
@media(max-width:767px){.tk-dashboard-card .tk-value{font-size:2.1rem}}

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


/* =========================================================
   RESPONSIVE FIX TARGET KUOTA MONIKA
   Hanya mengatur tata letak; seluruh PHP, data, dan fitur tetap.
   ========================================================= */
html, body {
    max-width: 100%;
    overflow-x: hidden;
}
.main,
.main > *,
#pdfReport,
#pdfReport > * {
    min-width: 0;
    max-width: 100%;
}
.top {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px 18px;
    width: 100%;
}
.top > div:first-child {
    flex: 1 1 280px;
    min-width: 0;
}
.top > .no-print {
    display: flex;
    flex: 0 1 auto;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    min-width: 0;
}
.top > .no-print .btn {
    white-space: nowrap;
}
#pdfReport {
    width: 100%;
    overflow: hidden;
}
.print-title {
    width: 100%;
    min-width: 0;
}
.report-heading {
    min-width: 0;
    overflow-wrap: anywhere;
}
.table-responsive {
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

@media (max-width: 767.98px) {
    .main {
        width: 100%;
        padding-left: 14px !important;
        padding-right: 14px !important;
    }
    .top {
        display: flex;
        flex-direction: column;
        align-items: stretch;
        gap: 14px;
        margin-bottom: 20px;
    }
    .top > div:first-child {
        flex: 1 1 auto;
        width: 100%;
    }
    .eyebrow {
        font-size: .68rem;
        line-height: 1.45;
        letter-spacing: 1.15px;
        overflow-wrap: anywhere;
    }
    .h-title {
        font-size: clamp(1.55rem, 7vw, 2rem);
        line-height: 1.15;
        margin: 5px 0 7px;
    }
    .sub {
        font-size: .86rem;
        line-height: 1.55;
        max-width: 100%;
        overflow-wrap: break-word;
    }
    .top > .no-print {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
        gap: 9px;
    }
    .top > .no-print .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        min-width: 0;
        min-height: 46px;
        padding: .65rem .55rem;
        font-size: .82rem;
        white-space: normal;
        line-height: 1.25;
        text-align: center;
        border-radius: 14px;
    }
    .print-title {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 10px 8px 13px;
        margin-bottom: 14px;
    }
    .report-logo {
        width: clamp(38px, 12vw, 54px);
        height: clamp(38px, 12vw, 54px);
        flex: 0 0 clamp(38px, 12vw, 54px);
    }
    .report-heading {
        flex: 1 1 auto;
        min-width: 0;
        text-align: center;
    }
    .report-heading h2 {
        font-size: clamp(10px, 2.8vw, 13px);
        line-height: 1.3;
        overflow-wrap: break-word;
    }
    .report-heading p {
        font-size: clamp(7px, 1.8vw, 8px);
        line-height: 1.4;
        overflow-wrap: break-word;
    }
    .tk-dashboard-grid {
        min-width: 0;
    }
    .surface {
        min-width: 0;
    }
    .chart-wrap {
        width: 100%;
        min-width: 0;
    }
    .target-form-actions {
        flex-wrap: wrap;
    }
    .target-form-actions .footnote {
        flex: 1 1 100%;
        margin-right: 0 !important;
    }
    .target-form-actions .btn {
        width: 100%;
    }
}

@media (max-width: 420px) {
    .top > .no-print {
        grid-template-columns: 1fr;
    }
    .top > .no-print .btn {
        min-height: 43px;
    }
    .print-title {
        gap: 5px;
        padding-left: 5px;
        padding-right: 5px;
    }
    .report-logo {
        width: 36px;
        height: 36px;
        flex-basis: 36px;
    }
    .report-heading h2 {
        font-size: 10px;
    }
    .report-heading p {
        font-size: 7px;
    }
}

@media print {
    html, body {
        max-width: none;
        overflow: visible !important;
    }
    .top {
        display: none !important;
    }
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

/* Header laporan resmi dengan dua logo instansi */
.print-title {
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:18px;
  padding:12px 10px 16px;
  border-bottom:2px solid #172b4d;
  margin-bottom:18px;
}
.report-logo {
  width:92px;
  height:92px;
  object-fit:contain;
  flex:0 0 92px;
}
.report-heading { flex:1; text-align:center; }
.report-heading h2 {
  color:#172b4d;
  font-size:19px;
  line-height:1.3;
  font-weight:800;
  margin:0 0 6px;
}
.report-heading p {
  color:#475569;
  font-size:11px;
  font-weight:700;
  letter-spacing:.35px;
  margin:0;
}
@media(max-width:600px) {
  .report-logo { width:58px;height:58px;flex-basis:58px; }
  .report-heading h2 { font-size:13px; }
  .report-heading p { font-size:8px; }
}
/* Tampilan dokumen PDF tidak memuat kontrol pengelolaan target. */
#pdfReport { background:#fff; color:#172b4d; }
#pdfReport .surface { box-shadow:none!important; }
#pdfReport .tk-dashboard-grid { break-inside:avoid; page-break-inside:avoid; }
#pdfReport .surface:has(.chart-wrap), #pdfReport .surface:has(.table-rekap-kuota) {
  break-inside:avoid;
  page-break-inside:avoid;
}


/* Warna area laporan pada mode terang */
html[data-theme="light"] #pdfReport {
  background:#fff !important;
  color:#172b4d !important;
  color-scheme:light !important;
}
html[data-theme="light"] #pdfReport .surface,
html[data-theme="light"] #pdfReport .surface.kpi,
html[data-theme="light"] #pdfReport .month-target-item,
html[data-theme="light"] #pdfReport .tk-dashboard-card,
html[data-theme="light"] #pdfReport .chart-wrap,
html[data-theme="light"] #pdfReport .table-responsive {
  background-color:#fff !important;
  color:#172b4d !important;
  border-color:#e2e8f0 !important;
  box-shadow:none !important;
}
html[data-theme="light"] #pdfReport .section-title,
html[data-theme="light"] #pdfReport h1, html[data-theme="light"] #pdfReport h2, html[data-theme="light"] #pdfReport h3,
html[data-theme="light"] #pdfReport .footnote, html[data-theme="light"] #pdfReport .sub,
html[data-theme="light"] #pdfReport .kpi-label, html[data-theme="light"] #pdfReport .kpi-value,
html[data-theme="light"] #pdfReport .tk-label, html[data-theme="light"] #pdfReport .tk-value,
html[data-theme="light"] #pdfReport .tk-note, html[data-theme="light"] #pdfReport .table,
html[data-theme="light"] #pdfReport .table td, html[data-theme="light"] #pdfReport .table th {
  color:#172b4d !important;
}
html[data-theme="light"] #pdfReport .form-control,
html[data-theme="light"] #pdfReport .form-select {
  background:#fff !important;
  color:#172b4d !important;
  border-color:#dbe3ef !important;
}
html[data-theme="light"] #pdfReport .table thead th {
  background:#f1f5f9 !important;
  color:#475569 !important;
}
html[data-theme="light"] #pdfReport .table tbody td,
html[data-theme="light"] #pdfReport .table tfoot td {
  background:#fff !important;
  color:#172b4d !important;
}
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-purple {
  background:linear-gradient(130deg,#6366f1,#818cf8 55%,#c4b5fd) !important;
  color:#fff !important;
}
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-blue {
  background:linear-gradient(130deg,#0284c7,#0ea5e9 55%,#67e8f9) !important;
  color:#fff !important;
}
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-orange {
  background:linear-gradient(130deg,#d97706,#f59e0b 55%,#fcd34d) !important;
  color:#fff !important;
}
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-purple *,
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-blue *,
html[data-theme="light"] #pdfReport .tk-dashboard-card.tk-orange * {
  color:#fff !important;
}
html[data-theme="light"] #pdfReport .month-target-item {
  background:#fff !important;
}
html[data-theme="light"] #pdfReport .month-target-item .form-label {
  color:#334155 !important;
}
html[data-theme="light"] #pdfReport .month-target-item .form-control {
  color:#1e293b !important;
}


/* Mode gelap: seluruh area halaman gelap dengan teks terang */
@media screen {
html[data-theme="dark"] #pdfReport{background:transparent!important;color:#e8ecff!important;color-scheme:dark}
html[data-theme="dark"] .report-heading h2{color:#f1f5f9!important}
html[data-theme="dark"] .report-heading p{color:#a0abc9!important}
html[data-theme="dark"] .print-title{border-bottom-color:#475569}
html[data-theme="dark"] .report-logo{background:#fff;border-radius:12px;padding:6px}
html[data-theme="dark"] #pdfReport .surface{background:#151b30!important;border-color:#2b365d!important;color:#e8ecff!important}
html[data-theme="dark"] #pdfReport .section-title{color:#f1f5f9!important}
html[data-theme="dark"] #pdfReport .footnote{color:#b6c0dc!important}
html[data-theme="dark"] #pdfReport .pill{background:#312e81!important;color:#e0e7ff!important;border-color:#6366f1!important}
html[data-theme="dark"] #pdfReport .status-key.status-empty,html[data-theme="dark"] #pdfReport small.status-empty{background:#273453!important;color:#dbe2f3!important;border-color:#475569!important}
html[data-theme="dark"] #pdfReport .chart-wrap{background:#0f172a!important;border:1px solid #2b365d;padding:8px}
html[data-theme="dark"] #pdfReport .table{--bs-table-bg:transparent;--bs-table-color:#e8ecff;--bs-table-hover-color:#fff;--bs-table-hover-bg:#1f2947;color:#e8ecff!important}
html[data-theme="dark"] #pdfReport .table th,html[data-theme="dark"] #pdfReport .table td{background-color:transparent!important;color:#e8ecff!important;border-color:#2b365d!important;box-shadow:none!important}
html[data-theme="dark"] #pdfReport .table thead th{background-color:#222c4d!important}
html[data-theme="dark"] #pdfReport .capaian-track{background:#334155!important}
}

#pdfReport .tk-dashboard-card .tk-status{background:#fff!important;color:#7c2d12!important}
html[data-theme] #pdfReport .tk-dashboard-card .tk-status{color:#7c2d12!important}

/* Preview PDF di atas halaman yang sama, tanpa membuka tab baru */
#targetPdfPreviewModal {
  display:none;
  position:fixed;
  inset:0;
  z-index:25000;
  background:rgba(5,10,25,.78);
  padding:clamp(10px,2vw,24px);
  align-items:center;
  justify-content:center;
}
#targetPdfPreviewModal.is-open { display:flex; }
#targetPdfPreviewModal .preview-dialog {
  width:min(1180px,100%);
  height:min(92vh,900px);
  background:#fff;
  color:#172b4d;
  border-radius:16px;
  overflow:hidden;
  display:flex;
  flex-direction:column;
  box-shadow:0 24px 80px rgba(0,0,0,.35);
}
#targetPdfPreviewModal .preview-toolbar {
  min-height:54px;
  padding:8px 14px;
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:12px;
  border-bottom:1px solid #e2e8f0;
  background:#fff;
}
#targetPdfPreviewModal .preview-toolbar strong { font-size:14px; }
#targetPdfPreviewModal .preview-actions { display:flex; gap:8px; align-items:center; }
#targetPdfPreviewModal .preview-actions button,
#targetPdfPreviewModal .preview-actions a {
  border:1px solid #cbd5e1;
  background:#fff;
  color:#172b4d;
  border-radius:9px;
  padding:7px 11px;
  font-size:13px;
  text-decoration:none;
}
#targetPdfPreviewFrame { border:0; width:100%; flex:1; background:#e5e7eb; }
@media(max-width:600px) {
  #targetPdfPreviewModal { padding:0; }
  #targetPdfPreviewModal .preview-dialog { width:100%; height:100%; border-radius:0; }
  #targetPdfPreviewModal .preview-toolbar { padding:8px; }
  #targetPdfPreviewModal .preview-toolbar strong { font-size:12px; }
  #targetPdfPreviewModal .preview-actions button,
  #targetPdfPreviewModal .preview-actions a { padding:6px 8px; font-size:12px; }
}

</style>
</head><body>
<nav class="navbar navbar-admin sticky-top py-3 mb-4 no-print">
 <div class="container-fluid px-3 px-md-5 d-flex justify-content-between align-items-center">
  <a class="navbar-brand fw-bold fs-4 d-flex align-items-center gap-2 m-0 text-decoration-none" href="dashboard.php">
   <div class="rounded-3 p-2 text-white d-flex align-items-center justify-content-center shadow-sm" style="background:var(--grad);width:38px;height:38px"><i class="bi bi-shield-lock-fill fs-6"></i></div><span class="brand-text">Admin Portal</span>
  </a>
  <div class="d-flex align-items-center gap-2 gap-md-3">
   <button type="button" class="theme-btn" id="themeToggle" aria-label="Ganti tema"><i class="bi bi-moon-stars-fill"></i><i class="bi bi-sun-fill"></i></button>
   <div class="user-chip d-none d-md-flex align-items-center gap-2 px-3 py-2 rounded-pill shadow-sm"><i class="bi bi-person-circle fs-5" style="color:var(--primary)"></i><span class="fw-semibold small"><?=e($nama_admin)?></span></div>
   <a href="logout.php" class="btn btn-executive btn-logout-merah px-3 py-2 small"><i class="bi bi-box-arrow-right me-1"></i> Keluar</a>
  </div>
 </div>
</nav>
<div class="main dashboard-content-inset">
<div class="mb-3 no-print dashboard-back-area"><a href="dashboard.php" class="btn btn-executive btn-back shadow-sm"><i class="bi bi-arrow-left-circle-fill me-2" style="color:var(--primary)"></i>Kembali ke Dashboard</a></div>
<div class="top"><div><div class="eyebrow">Monitoring Target Kuota</div><h1 class="h-title">Target Kuota</h1><div class="sub">Pengelolaan target, realisasi, dan capaian kuota setiap bulan.</div></div><div class="d-flex align-items-center gap-2 no-print">
<button class="btn btn-outline-green" type="button" onclick="previewTargetKuotaPDF()"><i class="bi bi-eye me-2"></i>Preview</button>
<button class="btn btn-outline-green" type="button" onclick="downloadTargetKuotaPDF()"><i class="bi bi-printer me-2"></i>Cetak Laporan</button>
</div></div>
<div id="pdfReport">
<div class="print-title mb-3">
  <img class="report-logo report-logo-left" src="data:image/webp;base64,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" alt="Logo Kementerian Kesehatan">
  <div class="report-heading">
    <h2>LAPORAN TARGET KUOTA EICV TAHUN <?=e($tahun)?></h2>
    <p>BALAI KEKARANTINAAN KESEHATAN KELAS I BANJARMASIN</p>
  </div>
  <img class="report-logo report-logo-right" src="data:image/webp;base64,UklGRgbgAABXRUJQVlA4WAoAAAAQAAAANwQACgQAQUxQSHMiAAANHMVt2zi29t86uV6fETEB/pikEpUdVJs165DOLMl2H7KhpCV6q7YbM8SEgSpOwDjGBlZ0fcFfk5Zt23Hb6BxQTs1/vBFxP9RRINghqaqImACGbSMpOr7+C+cHR0R617a9bSNp264LAJNERVuO5SpX6vDE9V+JydPVLkflHCmJCcD1o3ru9j1lUxI4M3dETEDgP//5z3/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///Oc///nPf/7zn//85z//+c//24mACAgMEQGR/fbtdpumW5mKpdxut1K0lFJ+fkpRn4hAIKm1zvd7nefM9/u9kpDWUmsgIq2UlFqRJqXpN4GIgHJaCIDfMsY5E1wIbolvGWeccy6sh4JRCEkQMAHIkxjAgALFYFCNAGkgIgCttFQqVVIrpWQqpUylVFp9q+lbICCgPBRD5Mg5F7bj2JbluK5lCcEZImMMADRpLe+/77/nmtQkda4hNTV1rjUJz8OjCKVYnCYtUymIwBhDDoDIhRBcCERA0lprpZWWMpFJkiZplKSp1FJJ0prySQw551xYwrIt27Yd2xZCcMaQtE5VqpRUSkqttFZaaaXn+U5NDUlCCIQkLCxIARUFQGCMESIwRM44R46cC25xbvFvLcY5ogZSSsZJksZREqcqlWkitaL8DzLGmWVZwhaO49mW4IJxxhCBCEhKqVSaJmmaSiWV/pb+MYRAAELjAoAAgAAACIAIiAwZ41xwZnEuuLCEsLgQXDBEhgiktZIqjeNtGMVpKpVWWhPlaxCRMWQohLAsy7Zd27YsxxaCA2mttEzjJIkTqYgIXk7f+SYCIAIiIiBjTHDLErbt2K7tOBZniEAyiZMoStJEJnEipSIiRZpyLYjIGBecC8txHcdyLMfxXFuAVpSm2806jJI0lWkqtdKagIggCyIiMmQohC0s2/GKFb/oMCCSSRyGiUyTJNpEUaI1Eeg8CmPcctyC53iFQqFgc8ZJpXEUbpMoShIppdaavoVMifAtAgACfsu4LSzhuq5t255XcAVoncbb2WK5SaVMVarzI8i45biu4xXK5aItGKk0ScJtkiSplDKVSmkigmyMAICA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" alt="Logo Karantina Kesehatan">
</div>
<?php if($pesan): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  Swal.fire({
    icon: <?=json_encode($jenisPesan === 'success' ? 'success' : ($jenisPesan === 'danger' ? 'error' : 'warning'))?>,
    title: <?=json_encode($jenisPesan === 'success' ? 'Berhasil!' : ($jenisPesan === 'danger' ? 'Gagal!' : 'Periksa Kembali'))?>,
    html: <?=json_encode($pesan, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)?>,
    showConfirmButton: false,
    timer: 3000,
    timerProgressBar: true,
    position: 'center',
    width: '420px',
    padding: '2rem',
    background: getComputedStyle(document.documentElement).getPropertyValue('--surface-2').trim() || '#fff',
    color: getComputedStyle(document.documentElement).getPropertyValue('--ink').trim() || '#1e293b',
    backdrop: 'rgba(15, 23, 42, 0.45)',
    customClass: { popup: 'rounded-4 shadow-lg' }
  });
});
</script>
<?php endif; ?>
<div class="surface p-3 p-lg-4 mb-4 no-print">
 <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h2 class="section-title"><i class="bi bi-sliders me-2 text-success"></i>Target Kuota per Bulan</h2>
  <span class="footnote">Admin dapat mengatur target setiap bulan secara terpisah</span>
 </div>
 <form method="get" class="row g-3 align-items-end mb-4">
  <div class="col-sm-6 col-lg-3"><label class="form-label">Tahun Laporan</label><input class="form-control" type="number" name="tahun" min="2000" max="65535" step="1" value="<?=$tahun?>" onchange="this.form.submit()" required></div>
  <div class="col-sm-6 col-lg-3"><label class="form-label">Bulan yang Dilihat</label><select class="form-select" name="bulan" onchange="this.form.submit()"><?php for($m=1;$m<=12;$m++): ?><option value="<?=$m?>" <?=$bulanDipilih===$m?'selected':''?>><?=e($bulanNama[$m])?></option><?php endfor;?></select></div>
  <div class="col-sm-6 col-lg-3"><a href="target_kuota_eicv.php?tahun=<?=date('Y')?>&bulan=<?=date('n')?>" class="btn btn-outline-green w-100">Periode Saat Ini</a></div>
 </form>
 <form method="post">
  <input type="hidden" name="csrf" value="<?=e($_SESSION['csrf_target_eicv'])?>"><input type="hidden" name="tahun" value="<?=$tahun?>"><input type="hidden" name="bulan" value="<?=$bulanDipilih?>">
  <div class="month-target-grid">
   <?php for($i=1;$i<=12;$i++): ?>
    <div class="month-target-item"><label class="form-label" for="target-bulan-<?=$i?>"><?=e($bulanNama[$i])?></label><input id="target-bulan-<?=$i?>" type="number" min="0" step="1" inputmode="numeric" name="target_bulanan[<?=$i?>]" class="form-control" value="<?=e($targetMap[$i]['target_kuota'] ?? 0)?>" aria-label="Target kuota bulan <?=e($bulanNama[$i])?>" required></div>
   <?php endfor; ?>
  </div>
  <div class="target-form-actions"><span class="footnote me-auto">Isi target tiap bulan. Gunakan 0 jika tidak ada target pada bulan tersebut.</span><button class="btn btn-green px-4" type="submit"><i class="bi bi-save2 me-2"></i>Simpan Semua Target</button></div>
 </form>
</div>
<div class="mb-2"><h2 class="section-title">Ringkasan Tahunan <?=$tahun?></h2><div class="footnote mt-1">Akumulasi target, realisasi, dan capaian selama Januari–Desember.</div></div>
<div class="tk-dashboard-grid mb-4">
<div class="tk-dashboard-card tk-purple"><i class="bi bi-bullseye tk-icon"></i><span class="tk-label">Target Tahun <?=$tahun?></span><strong class="tk-value"><?=angka($totalTarget)?></strong><span class="tk-note">Akumulasi target Januari–Desember</span></div>
<div class="tk-dashboard-card tk-blue"><i class="bi bi-box-arrow-in-down tk-icon"></i><span class="tk-label">Realisasi Tahun <?=$tahun?></span><strong class="tk-value"><?=angka($totalReal)?></strong><span class="tk-note">Total kuota fasyankes berstatus Selesai</span></div>
<div class="tk-dashboard-card tk-orange"><i class="bi bi-graph-up-arrow tk-icon"></i><span class="tk-label">Capaian Tahun <?=$tahun?></span><strong class="tk-value"><?=number_format((float)$totalCapaian,2,',','.')?>%</strong><span class="tk-status"><?php $__c=$statusTahunan['class']; echo $__c==='status-achieved'?'✓ Target tercapai':($__c==='status-progress'?'! Belum tercapai':'• Target belum diisi'); ?></span></div>
</div>
<div class="mb-2"><h2 class="section-title">Ringkasan Bulanan — <?=e($bulanNama[$bulanDipilih])?> <?=$tahun?></h2><div class="footnote mt-1">Nilai di bawah mengikuti pilihan tahun dan bulan pada filter.</div></div>
<div class="tk-dashboard-grid mb-4">
<div class="tk-dashboard-card tk-purple"><i class="bi bi-calendar-check tk-icon"></i><span class="tk-label">Target <?=e($bulanNama[$bulanDipilih])?> <?=$tahun?></span><strong class="tk-value"><?=angka($targetBulanDipilih)?></strong><span class="tk-note">Target khusus bulan berjalan</span></div>
<div class="tk-dashboard-card tk-blue"><i class="bi bi-box-arrow-in-down tk-icon"></i><span class="tk-label">Realisasi <?=e($bulanNama[$bulanDipilih])?></span><strong class="tk-value"><?=angka($realisasiBulanDipilih)?></strong><span class="tk-note">Total kuota selesai bulan ini</span></div>
<div class="tk-dashboard-card tk-orange"><i class="bi bi-graph-up-arrow tk-icon"></i><span class="tk-label">Capaian <?=e($bulanNama[$bulanDipilih])?></span><strong class="tk-value"><?=number_format((float)$capaianBulanDipilih,2,',','.')?>%</strong><span class="tk-status"><?php $__c=$statusBulanDipilih['class']; echo $__c==='status-achieved'?'✓ Target tercapai':($__c==='status-progress'?'! Belum tercapai':'• Target belum diisi'); ?></span></div>
</div>
<div class="surface p-3 p-lg-4 mb-4"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><h2 class="section-title">Diagram Perbandingan Bulanan</h2><div class="footnote mt-1">Tahun <?=$tahun?> · Target dan realisasi dalam jumlah kuota</div></div><span class="pill">Capaian Tahunan <?=angka($totalCapaian)?>%</span></div><div class="status-legend"><span class="status-key status-achieved"><i class="status-dot" style="background:#10b981"></i>Tercapai (≥100%)</span><span class="status-key status-progress"><i class="status-dot" style="background:#F04438"></i>Belum tercapai (&lt;100%)</span><span class="status-key status-empty"><i class="status-dot" style="background:#94a3b8"></i>Target belum diisi</span></div><div class="chart-wrap"><canvas id="kuotaChart" aria-label="Diagram target dan realisasi kuota EICV"></canvas></div><div class="footnote mt-2">Capaian setiap bulan dihitung dari realisasi ÷ target × 100%. Jika target belum diisi, capaian ditampilkan 0%.</div></div>
<div class="surface p-3 p-lg-4"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h2 class="section-title">Rekap Target, Realisasi, dan Capaian</h2><span class="footnote">Periode Januari–Desember <?=$tahun?></span></div><div class="table-responsive"><table class="table table-hover align-middle mb-0 table-rekap-kuota"><thead><tr><th>Bulan</th><th class="text-center">Target</th><th class="text-center">Realisasi</th><th class="text-end">Capaian</th></tr></thead><tbody><?php for($i=1;$i<=12;$i++): $t=$targetData[$i-1];$r=$realData[$i-1];$c=$capaianData[$i-1];$st=statusCapaian($t,$r);$barWidth=min(100,max(0,$c));?><tr class="<?=e($st['row'])?>"><td class="fw-semibold"><?=e($bulanNama[$i])?></td><td class="text-center"><?=angka($t)?></td><td class="text-center"><?=angka($r)?></td><td class="capaian-cell"><div class="d-flex align-items-center justify-content-between gap-2"><span class="status-key <?=e($st['class'])?>"><?=angka($c)?>%</span><small class="fw-bold <?=e($st['class'])?> px-2 py-1 rounded-pill"><?=e($st['label'])?></small></div><div class="capaian-track"><div class="capaian-fill" style="width:<?=$barWidth?>%;background:<?=e($st['color'])?>"></div></div></td></tr><?php endfor;?></tbody><tfoot><tr class="fw-bold"><td>Total</td><td class="text-center"><?=angka($totalTarget)?></td><td class="text-center"><?=angka($totalReal)?></td><td class="text-end"><?=angka($totalCapaian)?>%</td></tr></tfoot></table></div><div class="footnote mt-3">Sumber realisasi: penjumlahan kolom <b>kuota_disetujui</b> dari permohonan berstatus <b>Selesai</b>, dikelompokkan berdasarkan bulan <b>tanggal_proses</b>. Data realisasi dihitung otomatis dan tidak diinput ulang.</div></div>
</div><!-- /#pdfReport -->
<div id="targetPdfPreviewModal" aria-hidden="true">
  <div class="preview-dialog" role="dialog" aria-modal="true" aria-label="Preview Laporan Target Kuota">
    <div class="preview-toolbar">
      <strong><i class="bi bi-file-earmark-pdf me-2"></i>Preview Laporan Target Kuota EICV</strong>
      <div class="preview-actions">
        <a id="targetPdfPreviewDownload" href="#" download="Laporan_Target_Kuota_EICV.pdf"><i class="bi bi-download me-1"></i>Unduh</a>
        <button type="button" onclick="closeTargetKuotaPreview()"><i class="bi bi-x-lg me-1"></i>Tutup</button>
      </div>
    </div>
    <iframe id="targetPdfPreviewFrame" title="Pratinjau Laporan"></iframe>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script>
document.getElementById('themeToggle')?.addEventListener('click',function(){const root=document.documentElement;const next=root.getAttribute('data-theme')==='dark'?'light':'dark';root.setAttribute('data-theme',next);root.setAttribute('data-bs-theme',next);try{localStorage.setItem('eicv-theme',next)}catch(e){}});
const labels=<?=$chartLabels?>, target=<?=$chartTarget?>, realisasi=<?=$chartReal?>, capaian=<?=$chartCapaian?>;
// Palet dibuat sengaja berbeda dan cerah agar target, realisasi, dan status mudah dibedakan.
const statusColors=target.map((t,i)=>t<=0?'#CBD5E1':(realisasi[i]>=t?'#10B981':'#FB7185'));
const targetBlue='#3B82F6';
const realisasiAmber='#F59E0B';
const capaianMax=Math.max(100,Math.ceil(Math.max(0,...capaian)/20)*20);
new Chart(document.getElementById('kuotaChart'),{
 type:'bar',
 data:{labels,datasets:[
  {label:'Target',data:target,backgroundColor:'rgba(59,130,246,.30)',borderColor:targetBlue,borderWidth:2,borderRadius:8,borderSkipped:false,yAxisID:'y',order:3},
  {label:'Realisasi',data:realisasi,backgroundColor:'rgba(245,158,11,.72)',borderColor:realisasiAmber,borderWidth:2,borderRadius:8,borderSkipped:false,yAxisID:'y',order:2},
  {type:'line',label:'Capaian (%)',data:capaian,borderColor:'#10B981',segment:{borderColor:(ctx)=>statusColors[ctx.p1DataIndex]||'#CBD5E1'},backgroundColor:'rgba(16,185,129,.10)',pointBackgroundColor:statusColors,pointBorderColor:'#FFFFFF',pointBorderWidth:2,pointRadius:6,pointHoverRadius:9,borderWidth:3,tension:.28,fill:false,yAxisID:'y1',order:1}
 ]},
 options:{
  responsive:true,maintainAspectRatio:false,
  interaction:{mode:'index',intersect:false},
  plugins:{
   legend:{position:'bottom',labels:{usePointStyle:true,boxWidth:10,padding:18,font:{family:'Plus Jakarta Sans',weight:'600'}}},
   tooltip:{backgroundColor:'#FFFFFF',titleColor:'#0F172A',bodyColor:'#334155',borderColor:'#CBD5E1',borderWidth:1,padding:12,cornerRadius:10,displayColors:true,
    callbacks:{label:(ctx)=>ctx.dataset.label+': '+new Intl.NumberFormat('id-ID').format(ctx.raw)+(ctx.dataset.label==='Capaian (%)'?'%':'')}}
  },
  scales:{
   x:{grid:{display:false},ticks:{font:{family:'Plus Jakarta Sans',weight:'600'}}},
   y:{beginAtZero:true,title:{display:true,text:'Jumlah Kuota',font:{weight:'600'}},grid:{color:'rgba(148,163,184,.18)'},ticks:{callback:v=>new Intl.NumberFormat('id-ID').format(v)}},
   y1:{beginAtZero:true,min:0,max:capaianMax,position:'right',grid:{drawOnChartArea:false},title:{display:true,text:'Capaian (%)',font:{weight:'600'}},ticks:{stepSize:20,callback:v=>v+'%'}}
  }
 }
});
</script>

<script>
(function () {
  var chart = Chart.getChart('kuotaChart');
  if (!chart) return;
  function warnaiDiagram() {
    var gelap = document.documentElement.getAttribute('data-theme') === 'dark';
    var teks = gelap ? '#dbe2f3' : '#475569';
    var grid = gelap ? 'rgba(148,163,184,.22)' : 'rgba(148,163,184,.18)';
    var o = chart.options;
    o.plugins.legend.labels.color = teks;
    ['x', 'y', 'y1'].forEach(function (k) {
      o.scales[k].ticks.color = teks;
      if (o.scales[k].title) o.scales[k].title.color = teks;
    });
    o.scales.y.grid.color = grid;
    chart.update('none');
  }
  warnaiDiagram();
  new MutationObserver(warnaiDiagram).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
})();
</script>

<script>
/* MONIKA - Preview & Cetak Laporan Target Kuota EICV
 * Laporan dibuat sebagai dokumen terpisah (A4 landscape), sehingga tidak
 * terpengaruh mode gelap atau CSS halaman admin.
 * Menggantikan fungsi lama berbasis html2pdf.
 */
(function () {
  'use strict';

  var BULAN = labels; // data dari halaman PHP
  var T = target.map(Number), R = realisasi.map(Number), C = capaian.map(Number);
  var fmt = function (n, d) {
    return new Intl.NumberFormat('id-ID', { minimumFractionDigits: d || 0, maximumFractionDigits: d || 0 }).format(n);
  };
  var esc = function (s) {
    return String(s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  };
  var jumlah = function (a) { return a.reduce(function (x, y) { return x + Number(y); }, 0); };
  var persen = function (t, r) { return t > 0 ? r / t * 100 : 0; };
  var status = function (t, r) {
    if (t <= 0) return { k: 'kosong', l: 'Target belum diisi' };
    if (r >= t) return { k: 'ok', l: r > t ? 'Melebihi target' : 'Target tercapai' };
    return { k: 'belum', l: 'Belum tercapai' };
  };

  function periode() {
    var th = document.querySelector('input[name="tahun"]');
    var bl = document.querySelector('select[name="bulan"]');
    return {
      tahun: th ? th.defaultValue || th.value : new Date().getFullYear(),
      bulan: bl ? Number(bl.value) - 1 : new Date().getMonth()
    };
  }

  function diagram() {
    var W = 1000, H = 270, kiri = 55, kanan = 55, atas = 18, bawah = 28;
    var pw = W - kiri - kanan, ph = H - atas - bawah, dasar = atas + ph;
    var puncak = Math.max.apply(null, T.concat(realisasi, [4]));
    var pangkat = Math.pow(10, Math.floor(Math.log10(puncak / 4)));
    var langkah = [1, 2, 5, 10].map(function (m) { return m * pangkat; })
      .filter(function (s) { return s * 4 >= puncak * 1.08; })[0] || pangkat * 20;
    langkah = Math.max(1, Math.ceil(langkah));
    var maksY = langkah * 4;
    var maksP = Math.max(100, Math.ceil(Math.max.apply(null, C.concat([0])) / 20) * 20);
    var s = '<svg viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">';
    var teks = function (x, y, isi, anchor, warna, ukuran) {
      return '<text x="' + x + '" y="' + y + '" text-anchor="' + (anchor || 'middle') + '" font-size="' + (ukuran || 11) + '" fill="' + (warna || '#475569') + '">' + isi + '</text>';
    };

    for (var g = 0; g <= 4; g++) {
      var y = dasar - ph * g / 4;
      s += '<line x1="' + kiri + '" x2="' + (W - kanan) + '" y1="' + y + '" y2="' + y + '" stroke="#e2e8f0"/>';
      s += teks(kiri - 8, y + 4, fmt(langkah * g), 'end');
      s += teks(W - kanan + 8, y + 4, fmt(maksP * g / 4) + '%', 'start');
    }

    var slot = pw / 12, lebar = slot * 0.3, titik = [];
    BULAN.forEach(function (nama, i) {
      var tengah = kiri + slot * i + slot / 2;
      [[T[i], '#3b82f6', -lebar - 1, '#1d4ed8'], [R[i], '#f59e0b', 1, '#b45309']].forEach(function (b) {
        var h = ph * b[0] / maksY;
        if (b[0] > 0) {
          s += '<rect x="' + (tengah + b[2]) + '" y="' + (dasar - h) + '" width="' + lebar + '" height="' + h + '" rx="3" fill="' + b[1] + '"/>';
          s += teks(tengah + b[2] + lebar / 2, dasar - h - 4, fmt(b[0]), 'middle', b[3], 10);
        }
      });
      titik.push([tengah, dasar - ph * C[i] / maksP]);
      s += teks(tengah, H - 8, esc(nama));
    });

    s += '<polyline fill="none" stroke="#7c3aed" stroke-width="2" points="' + titik.map(function (p) { return p.join(','); }).join(' ') + '"/>';
    titik.forEach(function (p, i) {
      var warna = { ok: '#10b981', belum: '#ef4444', kosong: '#94a3b8' }[status(T[i], R[i]).k];
      s += '<circle cx="' + p[0] + '" cy="' + p[1] + '" r="4" fill="' + warna + '" stroke="#fff" stroke-width="1.5"/>';
    });
    return s + '</svg>';
  }

  function kartu(judul, nilai, ket, warna) {
    return '<div class="kartu ' + warna + '"><span>' + esc(judul) + '</span><b>' + nilai + '</b><small>' + esc(ket) + '</small></div>';
  }

  function buatHTML() {
    var p = periode(), tahun = esc(p.tahun), nm = BULAN[p.bulan];
    var kiri = document.querySelector('.report-logo-left');
    var kanan = document.querySelector('.report-logo-right');
    var logo = function (el) { return el ? '<img src="' + el.src + '" alt="">' : '<i></i>'; };
    var kop = '<header>' + logo(kiri) + '<div><h1>LAPORAN TARGET KUOTA EICV TAHUN ' + tahun +
      '</h1><p>BALAI KEKARANTINAAN KESEHATAN KELAS I BANJARMASIN</p></div>' + logo(kanan) + '</header>';

    var tt = jumlah(T), tr = jumlah(R);
    var bt = Number(T[p.bulan]), br = Number(R[p.bulan]);

    var baris = BULAN.map(function (nama, i) {
      var st = status(T[i], R[i]), c = persen(T[i], R[i]);
      return '<tr><td>' + esc(nama) + '</td><td>' + fmt(T[i]) + '</td><td>' + fmt(R[i]) + '</td><td>' +
        fmt(c, 2) + '%</td><td><em class="' + st.k + '">' + st.l + '</em></td></tr>';
    }).join('');

    var css =
      '@page{size:A4 landscape;margin:10mm}' +
      ':root{color-scheme:light}' +
      '*{box-sizing:border-box;margin:0;padding:0;-webkit-print-color-adjust:exact;print-color-adjust:exact}' +
      'html,body{background:#fff;color:#172b4d;font-family:"Plus Jakarta Sans",Arial,sans-serif}' +
      '.page{width:277mm;height:188mm;overflow:hidden;background:#fff;break-after:page}' +
      '.page:last-child{break-after:auto}' +
      'header{display:flex;align-items:center;justify-content:space-between;gap:6mm;height:23mm;padding-bottom:3mm;border-bottom:.6mm solid #172b4d;margin-bottom:3mm;text-align:center}' +
      'header img,header i{width:38mm;height:18mm;object-fit:contain}' +
      'h1{font-size:15pt}header p{font-size:9pt;font-weight:700;color:#475569;margin-top:1mm}' +
      'h2{font-size:10.5pt;margin:2mm 0 1.5mm}' +
      '.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:4mm}' +
      '.kartu{border-radius:3mm;padding:2.5mm 4mm;height:25mm;border:.3mm solid;text-align:center}' +
      '.kartu span,.kartu b,.kartu small{display:block}' +
      '.kartu span{font-size:9pt;font-weight:700}.kartu b{font-size:21pt;line-height:1.25}.kartu small{font-size:7.5pt}' +
      '.ungu{background:#eef2ff;border-color:#6366f1;color:#312e81}' +
      '.biru{background:#e0f2fe;border-color:#0284c7;color:#0c4a6e}' +
      '.oranye{background:#fef3c7;border-color:#d97706;color:#78350f}' +
      '.legenda{display:flex;justify-content:center;gap:6mm;font-size:8pt;height:5mm}' +
      '.legenda i{display:inline-block;width:3mm;height:3mm;border-radius:1mm;margin-right:1.5mm}' +
      'svg{display:block;width:100%;height:auto;max-height:72mm}' +
      'table{width:100%;border-collapse:collapse;font-size:9.5pt}' +
      'th,td{border:.25mm solid #cbd5e1;padding:0 3mm;height:8.6mm;text-align:center}' +
      'th{background:#e2e8f0;font-size:8.5pt;text-transform:uppercase}' +
      'td:first-child,th:first-child{text-align:left}tfoot td{font-weight:800;background:#f1f5f9}' +
      'em{font-style:normal;font-weight:700;font-size:8.5pt;padding:.8mm 3mm;border-radius:5mm}' +
      '.ok{background:#d1fae5;color:#065f46}.belum{background:#fee2e2;color:#991b1b}.kosong{background:#f1f5f9;color:#475569}' +
      '.catatan{font-size:8pt;color:#475569;margin-top:3mm}' +
      '@media screen{html,body{background:#64748b}body{padding:12px 0}.page{height:208mm;width:297mm;padding:10mm;margin:0 auto 12px;box-shadow:0 4px 18px rgba(0,0,0,.3)}}' +
      '@media print{body{zoom:1!important}}';

    return '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>Laporan_Target_Kuota_EICV_' + tahun +
      '</title><style>' + css + '</style></head><body>' +
      '<section class="page">' + kop +
      '<h2>Ringkasan Tahunan ' + tahun + '</h2><div class="grid">' +
      kartu('Target Tahun ' + p.tahun, fmt(tt), 'Akumulasi target Januari–Desember', 'ungu') +
      kartu('Realisasi Tahun ' + p.tahun, fmt(tr), 'Total kuota berstatus Selesai', 'biru') +
      kartu('Capaian Tahun ' + p.tahun, fmt(persen(tt, tr), 2) + '%', status(tt, tr).l, 'oranye') +
      '</div><h2>Ringkasan Bulanan — ' + esc(nm) + ' ' + tahun + '</h2><div class="grid">' +
      kartu('Target ' + nm, fmt(bt), 'Target bulan terpilih', 'ungu') +
      kartu('Realisasi ' + nm, fmt(br), 'Total kuota selesai bulan ini', 'biru') +
      kartu('Capaian ' + nm, fmt(persen(bt, br), 2) + '%', status(bt, br).l, 'oranye') +
      '</div><h2>Diagram Perbandingan Bulanan</h2><div class="legenda">' +
      '<span><i style="background:#3b82f6"></i>Target</span><span><i style="background:#f59e0b"></i>Realisasi</span>' +
      '<span><i style="background:#7c3aed"></i>Garis capaian (%)</span><span><i style="background:#10b981"></i>Capaian tercapai</span><span><i style="background:#ef4444"></i>Belum tercapai</span>' +
      '<span><i style="background:#94a3b8"></i>Target belum diisi</span></div>' + diagram() + '</section>' +
      '<section class="page">' + kop + '<h2>Rekap Target, Realisasi, dan Capaian — Januari–Desember ' + tahun + '</h2>' +
      '<table><thead><tr><th>Bulan</th><th>Target</th><th>Realisasi</th><th>Capaian</th><th>Status</th></tr></thead><tbody>' + baris +
      '</tbody><tfoot><tr><td>Total</td><td>' + fmt(tt) + '</td><td>' + fmt(tr) + '</td><td>' + fmt(persen(tt, tr), 2) +
      '%</td><td>' + status(tt, tr).l + '</td></tr></tfoot></table>' +
      '<p class="catatan">Sumber realisasi: jumlah kuota_disetujui dari permohonan berstatus Selesai, dikelompokkan menurut bulan tanggal_proses.</p>' +
      '</section></body></html>';
  }

  function cetak(frame) {
    var judulLama = document.title;
    document.title = 'Laporan_Target_Kuota_EICV_' + periode().tahun; // nama file saat "Simpan sebagai PDF"
    frame.contentWindow.focus();
    frame.contentWindow.print();
    setTimeout(function () { document.title = judulLama; }, 1000);
  }

  var modal = document.getElementById('targetPdfPreviewModal');
  var pratinjau = document.getElementById('targetPdfPreviewFrame');
  var tombol = document.getElementById('targetPdfPreviewDownload');

  function paskan() {
    var d = pratinjau.contentDocument;
    if (d && d.body && modal.classList.contains('is-open')) {
      d.body.style.zoom = Math.min(1, (pratinjau.clientWidth - 24) / 1123); // 297mm = 1123px
    }
  }

  window.previewTargetKuotaPDF = function () {
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    pratinjau.onload = paskan;
    pratinjau.srcdoc = buatHTML();
  };

  window.closeTargetKuotaPreview = function () {
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    pratinjau.onload = null;
    pratinjau.removeAttribute('srcdoc');
  };

  window.downloadTargetKuotaPDF = function () {
    var lama = document.getElementById('targetPrintFrame');
    if (lama) lama.remove();
    var f = document.createElement('iframe');
    f.id = 'targetPrintFrame';
    f.setAttribute('aria-hidden', 'true');
    f.style.cssText = 'position:fixed;left:-10000px;top:0;width:1123px;height:794px;border:0';
    f.onload = function () { cetak(f); };
    f.srcdoc = buatHTML();
    document.body.appendChild(f);
  };

  tombol.removeAttribute('download');
  tombol.innerHTML = '<i class="bi bi-printer me-1"></i>Cetak / Simpan PDF';
  tombol.addEventListener('click', function (e) { e.preventDefault(); cetak(pratinjau); });
  window.addEventListener('resize', paskan);
})();

window.addEventListener('keydown', function (event) {
  if (event.key === 'Escape') closeTargetKuotaPreview();
});
</script>

<script src="../assets/js/monika-theme-sync.js?v=2"></script>
</body></html>