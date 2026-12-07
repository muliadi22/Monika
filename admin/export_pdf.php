<?php
// admin/export_pdf.php
session_start();
require_once '../config/database.php';
require_once '_role_auth.php';
try { monika_role_patch($conn); } catch (Throwable $e) { http_response_code(500); exit('Database role belum siap.'); }
monika_require_roles(['admin', 'petugas']);

if (!isset($_SESSION['admin_logged_in'])) {
    header("Location: login.php");
    exit();
}

/*
 * Tampilan pembungkus pratinjau PDF.
 * Favicon ditampilkan pada tab browser, sedangkan isi PDF tetap dibuat
 * oleh FPDF melalui parameter pdf=1 dengan filter yang sama.
 */
if (!isset($_GET['pdf']) || $_GET['pdf'] !== '1') {
    $pdfParams = $_GET;
    $pdfParams['pdf'] = '1';
    $pdfUrl = basename($_SERVER['PHP_SELF']) . '?' . http_build_query($pdfParams);
    $faviconUrl = '../favicon.ico?v=20261203';

    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Pratinjau Laporan - MONIKA</title>
        <link rel="icon" type="image/x-icon" href="<?php echo htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8'); ?>">
        <style>
            * { box-sizing: border-box; }
            html, body { width: 100%; height: 100%; margin: 0; }
            body { background: #e9eef7; overflow: hidden; }
            .pdf-frame { display: block; width: 100%; height: 100%; border: 0; background: #fff; }
        </style>
    </head>
    <body>
        <iframe class="pdf-frame" title="Pratinjau Laporan PDF"
            src="<?php echo htmlspecialchars($pdfUrl, ENT_QUOTES, 'UTF-8'); ?>"></iframe>
    </body>
    </html>
    <?php
    exit();
}

require('../fpdf/fpdf.php');

function normalisasi_status_pdf($raw) {
    $s = strtolower(trim((string)$raw));
    if ($s === 'diproses') return 'Diproses';
    if ($s === 'selesai')  return 'Selesai';
    if ($s === 'ditolak')  return 'Ditolak';
    return 'Menunggu';
}

// --- MENANGKAP FILTER DARI URL ---
$search_query  = isset($_GET['search']) ? mysqli_real_escape_string($conn, $_GET['search']) : "";
$filter_bulan  = (isset($_GET['bulan']) && $_GET['bulan'] != "") ? mysqli_real_escape_string($conn, $_GET['bulan']) : "";
$filter_tahun  = (isset($_GET['tahun']) && $_GET['tahun'] != "") ? mysqli_real_escape_string($conn, $_GET['tahun']) : "";
$filter_klinik = (isset($_GET['klinik']) && $_GET['klinik'] != "") ? mysqli_real_escape_string($conn, $_GET['klinik']) : "";

$query = "SELECT * FROM permohonan WHERE 1=1";

if (!empty($search_query)) {
    $query .= " AND (nama_klinik LIKE '%$search_query%' OR nama_pemohon LIKE '%$search_query%' OR kode_tracking LIKE '%$search_query%')";
}
if (!empty($filter_bulan)) {
    $query .= " AND MONTH(tanggal_permohonan) = '$filter_bulan'";
}
if (!empty($filter_tahun)) {
    $query .= " AND YEAR(tanggal_permohonan) = '$filter_tahun'";
}
if (!empty($filter_klinik)) {
    $query .= " AND nama_klinik = '$filter_klinik'";
}
$query .= " ORDER BY tanggal_permohonan DESC, id_permohonan DESC";
$result = mysqli_query($conn, $query);

$arr_bulan = ['01'=>'Januari', '02'=>'Februari', '03'=>'Maret', '04'=>'April', '05'=>'Mei', '06'=>'Juni', '07'=>'Juli', '08'=>'Agustus', '09'=>'September', '10'=>'Oktober', '11'=>'November', '12'=>'Desember'];

$teks_subtitle = "Rekap Laporan Keseluruhan";
if (!empty($filter_bulan)) {
    $teks_subtitle = "Rekap Laporan Bulan " . ($arr_bulan[$filter_bulan] ?? $filter_bulan);
    if (!empty($filter_tahun)) $teks_subtitle .= " " . $filter_tahun;
} elseif (!empty($filter_tahun)) {
    $teks_subtitle = "Rekap Laporan Tahun " . $filter_tahun;
}
if (!empty($search_query)) {
    $teks_subtitle .= " (Pencarian: " . $search_query . ")";
}
if (!empty($filter_klinik)) {
    $teks_subtitle .= " (Klinik: " . $_GET['klinik'] . ")";
}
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
            if (file_exists('../assets/images/kop_surat.jpg')) {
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
                $this->Cell(0, 4, 'Jl. Belitung Darat Nomor 118 A, Banjarmasin, Kalimantan Selatan', 0, 1, 'C');
                $this->SetLineWidth(0.4);
                $this->Line(10, 24, 287, 24);
                $this->SetY(28);
            }

            $this->SetFont('Arial','B',11);
            $this->Cell(0, 6, 'LAPORAN REKAPITULASI PERMOHONAN DAN PEMBERIAN EICV', 0, 1, 'C');

            if (!empty($this->teks_subtitle)) {
                $this->SetFont('Arial','I',9);
                $this->Cell(0, 5, $this->teks_subtitle, 0, 1, 'C');
            }
            $this->Ln(5);
        } else {
            $this->SetY(15);
        }

        $this->SetFont('Arial','B',6.8);
        $this->SetFillColor(0, 166, 81);
        $this->SetDrawColor(0, 0, 0);
        $this->SetTextColor(255, 255, 255);

        $judul = array(
            "No",
            "Tgl\nPengajuan",
            "Nama\nKlinik",
            "Kabupaten",
            "No Faktur",
            "Jumlah\nStock Akhir",
            "Jumlah\nPemakaian",
            "Jumlah\nPermintaan",
            "Jumlah\nDiberikan",
            "Sisa Kuota\nFaktur",
            "Nama PIC",
            "Status"
        );
        $lebar = $this->colw;
        $x0 = $this->GetX();
        $y0 = $this->GetY();
        $tinggi_header = 10;

        for ($i = 0; $i < count($judul); $i++) {
            $x = $this->GetX();
            $this->Rect($x, $y0, $lebar[$i], $tinggi_header, 'DF');
            $dua_baris = strpos($judul[$i], "\n") !== false;
            $this->SetXY($x, $dua_baris ? $y0 : ($y0 + 2.5));
            $this->MultiCell($lebar[$i], 5, $judul[$i], 0, 'C');
            $this->SetXY($x + $lebar[$i], $y0);
        }
        $this->SetXY($x0, $y0 + $tinggi_header);

        $this->SetFont('Arial','',7.5);
        $this->SetTextColor(0, 0, 0);
    }

    function Row($data) {
        $nb = 0;
        for ($i = 0; $i < count($data); $i++) {
            $nb = max($nb, $this->NbLines($this->widths[$i], $data[$i]));
        }
        $h = 5 * $nb;

        $this->CheckPageBreak($h);

        for ($i = 0; $i < count($data); $i++) {
            $w = $this->widths[$i];
            $a = isset($this->aligns[$i]) ? $this->aligns[$i] : 'C';
            if ($i == 2 || $i == 3 || $i == 10) $a = 'L';

            $x = $this->GetX();
            $y = $this->GetY();

            $this->Rect($x, $y, $w, $h);
            $this->MultiCell($w, 5, $data[$i], 0, $a);
            $this->SetXY($x + $w, $y);
        }
        $this->Ln($h);
    }

    function CheckPageBreak($h) {
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage($this->CurOrientation);
        }
    }

    function NbLines($w, $txt) {
        $cw = &$this->CurrentFont['cw'];
        if ($w == 0) $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string)$txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c == ' ') $sep = $i;
            $l += isset($cw[$c]) ? $cw[$c] : 500;
            if ($l > $wmax) {
                if ($sep == -1) { if ($i == $j) $i++; }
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
while ($result && ($row = mysqli_fetch_assoc($result))) {
    $tgl              = !empty($row['tanggal_permohonan']) ? date('d/m/y', strtotime($row['tanggal_permohonan'])) : '-';
    $nama_klinik      = $row['nama_klinik'] ?? '-';
    $nama_kabupaten   = !empty($row['nama_kabupaten']) ? $row['nama_kabupaten'] : '-';
    $no_invoice       = !empty($row['no_invoice']) ? $row['no_invoice'] : '-';
    $jumlah_stock     = isset($row['jumlah_stock_akhir_eicv']) ? $row['jumlah_stock_akhir_eicv'] : (isset($row['jumlah_stock']) ? $row['jumlah_stock'] : '0');
    $jumlah_pemakaian = isset($row['jumlah_pemakaian_eicv']) ? $row['jumlah_pemakaian_eicv'] : (isset($row['jumlah_pemakaian']) ? $row['jumlah_pemakaian'] : '0');
    $jumlah_permintaan= isset($row['jumlah_permintaan']) ? $row['jumlah_permintaan'] : '0';
    $jumlah_diberikan = isset($row['kuota_disetujui']) ? $row['kuota_disetujui'] : '0';
    $sisa_kuota       = isset($row['sisa_kuota_faktur']) ? $row['sisa_kuota_faktur'] : '0';
    $nama_pic         = !empty($row['nama_pic']) ? $row['nama_pic'] : '-';
    $status           = normalisasi_status_pdf($row['status_permohonan'] ?? '');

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
$proporsi = array(8, 16, 30, 22, 20, 17, 19, 19, 19, 18, 19, 17, 17);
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

$pdf->Output('I', 'Laporan_Rekap_EICV.pdf');
exit();
?>