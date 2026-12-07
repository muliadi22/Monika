<?php
// proses_ajukan.php

session_start();

/*
|--------------------------------------------------------------------------
| 1. Validasi CSRF
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_pengajuan'] ?? '');

    if (
        empty($_SESSION['csrf_pengajuan']) ||
        $csrf === '' ||
        !hash_equals((string)$_SESSION['csrf_pengajuan'], $csrf)
    ) {
        http_response_code(403);
        exit('Sesi formulir tidak valid. Silakan kembali ke halaman pengajuan dan coba lagi.');
    }
}

require_once __DIR__ . '/config/database.php';

/*
|--------------------------------------------------------------------------
| 2. Proses pengajuan
|--------------------------------------------------------------------------
*/
if (isset($_POST['submit_permohonan'])) {

    // Pastikan koneksi database tersedia.
    if (!isset($conn) || !($conn instanceof mysqli)) {
        error_log('MONIKA: Koneksi database tidak tersedia.');
        http_response_code(500);
        exit('Koneksi database bermasalah. Silakan hubungi administrator.');
    }

    // Ambil dan sanitasi data teks.
    $tanggal_permohonan = mysqli_real_escape_string($conn, trim((string)($_POST['tanggal_permohonan'] ?? '')));
    $nama_pemohon       = mysqli_real_escape_string($conn, trim((string)($_POST['nama_pemohon'] ?? '')));
    $nama_klinik        = mysqli_real_escape_string($conn, trim((string)($_POST['nama_klinik'] ?? '')));
    $nama_kabupaten     = mysqli_real_escape_string($conn, preg_replace('/\s+/u', ' ', trim((string)($_POST['nama_kabupaten'] ?? ''))));
    $no_izin_penerbitan = mysqli_real_escape_string($conn, trim((string)($_POST['no_izin_penerbitan'] ?? '')));
    $masa_berlaku_izin  = mysqli_real_escape_string($conn, trim((string)($_POST['masa_berlaku_izin'] ?? '')));

    $jumlah_stock_akhir = (int)($_POST['jumlah_stock_akhir_eicv'] ?? 0);
    $jumlah_pemakaian   = (int)($_POST['jumlah_pemakaian_eicv'] ?? 0);
    $jumlah_permintaan  = (int)($_POST['jumlah_permintaan'] ?? 0);

    $link_dokumentasi   = mysqli_real_escape_string($conn, trim((string)($_POST['link_dokumentasi'] ?? '')));

    $tanggal_faktur     = mysqli_real_escape_string($conn, trim((string)($_POST['tanggal_faktur'] ?? '')));
    $nama_distributor   = mysqli_real_escape_string($conn, trim((string)($_POST['nama_distributor'] ?? '')));
    $no_invoice         = mysqli_real_escape_string($conn, trim((string)($_POST['no_invoice'] ?? '')));
    $jumlah_pembelian   = (int)($_POST['jumlah_pembelian'] ?? 0);
    $merek_vaksin       = mysqli_real_escape_string($conn, trim((string)($_POST['merek_vaksin'] ?? '')));
    $batch_vaksin       = mysqli_real_escape_string($conn, trim((string)($_POST['batch_vaksin'] ?? '')));
    $exp_date           = mysqli_real_escape_string($conn, trim((string)($_POST['exp_date'] ?? '')));
    $jenis_vaksin       = mysqli_real_escape_string($conn, trim((string)($_POST['jenis_vaksin'] ?? '')));
    $jumlah_vaksin_mm   = (int)($_POST['jumlah_vaksin_mm'] ?? 0);
    $jumlah_vaksin_polio= (int)($_POST['jumlah_vaksin_polio'] ?? 0);

    // Validasi dasar jumlah.
    if (
        $jumlah_stock_akhir < 0 ||
        $jumlah_pemakaian < 0 ||
        $jumlah_permintaan <= 0 ||
        $jumlah_pembelian < 0 ||
        $jumlah_vaksin_mm < 0 ||
        $jumlah_vaksin_polio < 0
    ) {
        echo "<script>alert('Jumlah yang dimasukkan tidak valid.'); window.history.back();</script>";
        exit;
    }

    // Buat kode tracking unik.
    $kode_tracking = 'REQ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    /*
    |--------------------------------------------------------------------------
    | 3. Validasi dan simpan file persyaratan PDF (maksimal 5 MB)
    |--------------------------------------------------------------------------
    */
    $nama_file_syarat = '';

    if (!isset($_FILES['file_syarat']) || !is_array($_FILES['file_syarat'])) {
        echo "<script>alert('Berkas PDF wajib diunggah.'); window.history.back();</script>";
        exit;
    }

    if ((int)($_FILES['file_syarat']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        echo "<script>alert('Unggahan gagal. Pastikan file PDF maksimal 5 MB.'); window.history.back();</script>";
        exit;
    }

    $nama_file = (string)($_FILES['file_syarat']['name'] ?? '');
    $ukuran    = (int)($_FILES['file_syarat']['size'] ?? 0);
    $file_tmp  = (string)($_FILES['file_syarat']['tmp_name'] ?? '');
    $ekstensi  = strtolower(pathinfo($nama_file, PATHINFO_EXTENSION));

    $mime = '';
    if ($file_tmp !== '' && is_uploaded_file($file_tmp) && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)finfo_file($finfo, $file_tmp);
            finfo_close($finfo);
        }
    }

    $handlePdf = ($file_tmp !== '' && is_uploaded_file($file_tmp))
        ? @fopen($file_tmp, 'rb')
        : false;

    $signature = $handlePdf ? (string)fread($handlePdf, 5) : '';
    if ($handlePdf) {
        fclose($handlePdf);
    }

    if ($ukuran <= 0 || $ukuran > 5 * 1024 * 1024) {
        echo "<script>alert('Ukuran berkas harus lebih dari 0 dan maksimal 5 MB.'); window.history.back();</script>";
        exit;
    }

    if ($ekstensi !== 'pdf' || $mime !== 'application/pdf' || $signature !== '%PDF-') {
        echo "<script>alert('Berkas harus berupa PDF yang valid.'); window.history.back();</script>";
        exit;
    }

    $nama_file_syarat = $kode_tracking . '_' . bin2hex(random_bytes(6)) . '.pdf';
    $direktori_upload = __DIR__ . '/uploads/dokumen_syarat/';

    if (!is_dir($direktori_upload) && !mkdir($direktori_upload, 0755, true)) {
        echo "<script>alert('Folder penyimpanan dokumen tidak dapat dibuat.'); window.history.back();</script>";
        exit;
    }

    if (!move_uploaded_file($file_tmp, $direktori_upload . $nama_file_syarat)) {
        echo "<script>alert('Berkas gagal disimpan. Silakan coba kembali.'); window.history.back();</script>";
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Pastikan kolom tambahan tersedia (sesuai mekanisme aplikasi saat ini)
    |--------------------------------------------------------------------------
    */
    try {
        $cek_kab = @mysqli_query($conn, "SHOW COLUMNS FROM permohonan LIKE 'nama_kabupaten'");
        if ($cek_kab && mysqli_num_rows($cek_kab) === 0) {
            @mysqli_query($conn, "ALTER TABLE permohonan ADD COLUMN nama_kabupaten VARCHAR(100) NULL AFTER nama_klinik");
        }

        $cek_link = @mysqli_query($conn, "SHOW COLUMNS FROM permohonan LIKE 'link_dokumentasi'");
        if ($cek_link && mysqli_num_rows($cek_link) === 0) {
            @mysqli_query($conn, "ALTER TABLE permohonan ADD COLUMN link_dokumentasi TEXT NULL AFTER jumlah_permintaan");
        }
    } catch (Throwable $ex) {
        error_log('MONIKA pemeriksaan kolom: ' . $ex->getMessage());
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Simpan permohonan ke database
    |--------------------------------------------------------------------------
    */
    $query_insert = "INSERT INTO permohonan (
        kode_tracking, tanggal_permohonan, nama_pemohon, nama_klinik, nama_kabupaten,
        no_izin_penerbitan, masa_berlaku_izin, jumlah_stock_akhir_eicv,
        jumlah_pemakaian_eicv, jumlah_permintaan, link_dokumentasi,
        tanggal_faktur, nama_distributor, no_invoice, jumlah_pembelian,
        merek_vaksin, batch_vaksin, exp_date, jenis_vaksin,
        jumlah_vaksin_mm, jumlah_vaksin_polio, file_syarat, status_permohonan
    ) VALUES (
        '$kode_tracking', '$tanggal_permohonan', '$nama_pemohon', '$nama_klinik', '$nama_kabupaten',
        '$no_izin_penerbitan', '$masa_berlaku_izin', $jumlah_stock_akhir,
        $jumlah_pemakaian, $jumlah_permintaan, '$link_dokumentasi',
        '$tanggal_faktur', '$nama_distributor', '$no_invoice', $jumlah_pembelian,
        '$merek_vaksin', '$batch_vaksin', '$exp_date', '$jenis_vaksin',
        $jumlah_vaksin_mm, $jumlah_vaksin_polio, '$nama_file_syarat', 'Menunggu'
    )";

    if (mysqli_query($conn, $query_insert)) {

        /*
        |--------------------------------------------------------------------------
        | 6. Kirim notifikasi WhatsApp melalui Fonnte
        |--------------------------------------------------------------------------
        | Token dan target harus diatur pada environment server:
        | MONIKA_FONNTE_TOKEN  = token Fonnte
        | MONIKA_FONNTE_TARGET = nomor tujuan atau ID grup sesuai format Fonnte
        |
        | Jangan menaruh token asli di dalam source code.
        */
        $token_fonnte = trim((string)(getenv('MONIKA_FONNTE_TOKEN') ?: ($_SERVER['MONIKA_FONNTE_TOKEN'] ?? '')));
        $target_grup  = trim((string)(getenv('MONIKA_FONNTE_TARGET') ?: ($_SERVER['MONIKA_FONNTE_TARGET'] ?? '')));

        $tgl_format = date('d-m-Y', strtotime($tanggal_permohonan));

        $pesan_wa  = "*✨ MONIKA ✨*\n\n";
        $pesan_wa .= "Halo Admin! ☕ Ada pengajuan permohonan baru yang siap diverifikasi.\n\n";
        $pesan_wa .= "🏢 *Nama Klinik:* $nama_klinik\n";
        $pesan_wa .= "📍 *Kabupaten/Kota:* " . ($nama_kabupaten !== '' ? $nama_kabupaten : '-') . "\n";
        $pesan_wa .= "👤 *Nama Pemohon:* $nama_pemohon\n";
        $pesan_wa .= "📦 *Jumlah Permintaan:* $jumlah_permintaan\n";
        $pesan_wa .= "🔖 *Kode Tracking:* $kode_tracking\n";
        $pesan_wa .= "📅 *Tanggal Pengajuan:* $tgl_format\n\n";
        $pesan_wa .= "Silakan periksa dan proses pengajuan melalui Admin Portal MONIKA.\n";
        $pesan_wa .= "_Terima kasih. Tetap semangat!_ 🚀";

        // Catat konfigurasi yang belum tersedia tanpa membocorkan token.
        if ($token_fonnte === '') {
            error_log('MONIKA FONNTE: MONIKA_FONNTE_TOKEN belum terbaca oleh PHP.');
        } elseif ($target_grup === '') {
            error_log('MONIKA FONNTE: MONIKA_FONNTE_TARGET belum terbaca oleh PHP.');
        } elseif (!function_exists('curl_init')) {
            error_log('MONIKA FONNTE: Ekstensi PHP cURL belum aktif.');
        } else {
            $curl = curl_init();

            curl_setopt_array($curl, [
                CURLOPT_URL => 'https://api.fonnte.com/send',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => [
                    'target'  => $target_grup,
                    'message' => $pesan_wa,
                ],
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $token_fonnte,
                ],
            ]);

            $response  = curl_exec($curl);
            $http_code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($curl);

            if ($response === false) {
                error_log('MONIKA FONNTE CURL ERROR: ' . $curl_error);
            } else {
                $hasil = json_decode($response, true);

                if ($http_code < 200 || $http_code >= 300) {
                    error_log('MONIKA FONNTE HTTP ERROR ' . $http_code . ': ' . substr($response, 0, 1000));
                } elseif (!is_array($hasil)) {
                    error_log('MONIKA FONNTE INVALID RESPONSE HTTP ' . $http_code . ': ' . substr($response, 0, 1000));
                } elseif (isset($hasil['status']) && $hasil['status'] === false) {
                    error_log('MONIKA FONNTE API REJECTED: ' . substr($response, 0, 1000));
                } else {
                    // Respons tercatat untuk memudahkan pemeriksaan pengiriman.
                    error_log('MONIKA FONNTE RESPONSE HTTP ' . $http_code . ': ' . substr($response, 0, 1000));
                }
            }

            curl_close($curl);
        }

        /*
        |--------------------------------------------------------------------------
        | 7. Arahkan pemohon ke halaman sukses
        |--------------------------------------------------------------------------
        */
        header('Location: sukses_pengajuan.php?kode=' . urlencode($kode_tracking));
        exit();

    } else {
        // Jika insert gagal, hapus file yang telanjur diunggah.
        $file_gagal = __DIR__ . '/uploads/dokumen_syarat/' . $nama_file_syarat;
        if ($nama_file_syarat !== '' && is_file($file_gagal)) {
            @unlink($file_gagal);
        }

        error_log('MONIKA DATABASE INSERT ERROR: ' . mysqli_error($conn));
        echo "<script>alert('Gagal menyimpan data permohonan. Silakan coba kembali atau hubungi administrator.'); window.history.back();</script>";
        exit;
    }

} else {
    header('Location: ajukan_permohonan.php');
    exit;
}
?>
