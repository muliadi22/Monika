
<?php
// proses_ajukan.php

session_start();

/*
|--------------------------------------------------------------------------
| 1. VALIDASI CSRF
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
| 2. PROSES PENGAJUAN
|--------------------------------------------------------------------------
*/

if (isset($_POST['submit_permohonan'])) {

    if (!isset($conn) || !($conn instanceof mysqli)) {
        error_log('MONIKA: Koneksi database tidak tersedia.');
        http_response_code(500);
        exit('Koneksi database bermasalah. Silakan hubungi administrator.');
    }

    // Data permohonan
    $tanggal_permohonan = mysqli_real_escape_string($conn, trim((string)($_POST['tanggal_permohonan'] ?? '')));
    $nama_pemohon = mysqli_real_escape_string($conn, trim((string)($_POST['nama_pemohon'] ?? '')));
    $nama_klinik = mysqli_real_escape_string($conn, trim((string)($_POST['nama_klinik'] ?? '')));
    $nama_kabupaten = mysqli_real_escape_string($conn, preg_replace('/\s+/u', ' ', trim((string)($_POST['nama_kabupaten'] ?? ''))));
    $no_izin_penerbitan = mysqli_real_escape_string($conn, trim((string)($_POST['no_izin_penerbitan'] ?? '')));
    $masa_berlaku_izin = mysqli_real_escape_string($conn, trim((string)($_POST['masa_berlaku_izin'] ?? '')));

    $jumlah_stock_akhir = (int)($_POST['jumlah_stock_akhir_eicv'] ?? 0);
    $jumlah_pemakaian = (int)($_POST['jumlah_pemakaian_eicv'] ?? 0);
    $jumlah_permintaan = (int)($_POST['jumlah_permintaan'] ?? 0);

    $link_dokumentasi = mysqli_real_escape_string($conn, trim((string)($_POST['link_dokumentasi'] ?? '')));

    $tanggal_faktur = mysqli_real_escape_string($conn, trim((string)($_POST['tanggal_faktur'] ?? '')));
    $nama_distributor = mysqli_real_escape_string($conn, trim((string)($_POST['nama_distributor'] ?? '')));
    $no_invoice = mysqli_real_escape_string($conn, trim((string)($_POST['no_invoice'] ?? '')));
    $jumlah_pembelian = (int)($_POST['jumlah_pembelian'] ?? 0);
    $merek_vaksin = mysqli_real_escape_string($conn, trim((string)($_POST['merek_vaksin'] ?? '')));
    $batch_vaksin = mysqli_real_escape_string($conn, trim((string)($_POST['batch_vaksin'] ?? '')));
    $exp_date = mysqli_real_escape_string($conn, trim((string)($_POST['exp_date'] ?? '')));
    $jenis_vaksin = mysqli_real_escape_string($conn, trim((string)($_POST['jenis_vaksin'] ?? '')));
    $jumlah_vaksin_mm = (int)($_POST['jumlah_vaksin_mm'] ?? 0);
    $jumlah_vaksin_polio = (int)($_POST['jumlah_vaksin_polio'] ?? 0);

    /*
    |--------------------------------------------------------------------------
    | 3. VALIDASI JUMLAH
    |--------------------------------------------------------------------------
    */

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

    // Kode tracking unik
    $kode_tracking = 'REQ-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    /*
    |--------------------------------------------------------------------------
    | 4. VALIDASI FILE PDF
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
    $ukuran = (int)($_FILES['file_syarat']['size'] ?? 0);
    $file_tmp = (string)($_FILES['file_syarat']['tmp_name'] ?? '');
    $ekstensi = strtolower(pathinfo($nama_file, PATHINFO_EXTENSION));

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
    | 5. CEK KOLOM TAMBAHAN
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
    | 6. SIMPAN DATA PERMOHONAN
    |--------------------------------------------------------------------------
    */

    $query_insert = "INSERT INTO permohonan (
        kode_tracking, tanggal_permohonan, nama_pemohon, nama_klinik,
        nama_kabupaten, no_izin_penerbitan, masa_berlaku_izin,
        jumlah_stock_akhir_eicv, jumlah_pemakaian_eicv, jumlah_permintaan,
        link_dokumentasi, tanggal_faktur, nama_distributor, no_invoice,
        jumlah_pembelian, merek_vaksin, batch_vaksin, exp_date,
        jenis_vaksin, jumlah_vaksin_mm, jumlah_vaksin_polio,
        file_syarat, status_permohonan
    ) VALUES (
        '$kode_tracking', '$tanggal_permohonan', '$nama_pemohon',
        '$nama_klinik', '$nama_kabupaten', '$no_izin_penerbitan',
        '$masa_berlaku_izin', $jumlah_stock_akhir, $jumlah_pemakaian,
        $jumlah_permintaan, '$link_dokumentasi', '$tanggal_faktur',
        '$nama_distributor', '$no_invoice', $jumlah_pembelian,
        '$merek_vaksin', '$batch_vaksin', '$exp_date', '$jenis_vaksin',
        $jumlah_vaksin_mm, $jumlah_vaksin_polio,
        '$nama_file_syarat', 'Menunggu'
    )";

    if (mysqli_query($conn, $query_insert)) {

        /*
        |--------------------------------------------------------------------------
        | 7. KONFIGURASI FONNTE
        |--------------------------------------------------------------------------
        */

        $token_fonnte = 'Bw19G4vnK4NzoydAn9cy';
        $target_grup = '120363411378490371@g.us';

        $tgl_format = date('d-m-Y', strtotime($tanggal_permohonan));
        $format_jumlah = number_format($jumlah_permintaan, 0, ',', '.');

        /*
        |--------------------------------------------------------------------------
        | 8. FORMAT NOTIFIKASI WHATSAPP PROFESIONAL
        |--------------------------------------------------------------------------
        */

        $pesan_wa  = "*MONIKA | BKK KELAS I BANJARMASIN*\n";
        $pesan_wa .= "━━━━━━━━━━━━━━━━━━━━\n\n";

        $pesan_wa .= "🔔 *PEMBERITAHUAN PENGAJUAN BARU*\n";
        $pesan_wa .= "_Notifikasi otomatis dari Sistem MONIKA_\n\n";

        $pesan_wa .= "Yth. Admin MONIKA,\n\n";

        $pesan_wa .= "Terdapat permohonan kuota *Sertifikat Vaksinasi Internasional (eICV)* baru yang telah berhasil diajukan melalui sistem MONIKA.\n\n";

        $pesan_wa .= "Mohon dilakukan pemeriksaan dan verifikasi terhadap informasi berikut:\n\n";

        $pesan_wa .= "📋 *INFORMASI PERMOHONAN*\n";
        $pesan_wa .= "━━━━━━━━━━━━━━━━━━━━\n";

        $pesan_wa .= "🏢 *Nama Klinik*\n";
        $pesan_wa .= "{$nama_klinik}\n\n";

        $pesan_wa .= "📍 *Kabupaten/Kota*\n";
        $pesan_wa .= ($nama_kabupaten !== '' ? $nama_kabupaten : '-') . "\n\n";

        $pesan_wa .= "👤 *Nama Pemohon*\n";
        $pesan_wa .= "{$nama_pemohon}\n\n";

        $pesan_wa .= "📦 *Jumlah Permintaan*\n";
        $pesan_wa .= "{$format_jumlah}\n\n";

        $pesan_wa .= "📅 *Tanggal Pengajuan*\n";
        $pesan_wa .= "{$tgl_format}\n\n";

        $pesan_wa .= "🔖 *KODE TRACKING*\n";
        $pesan_wa .= "{$kode_tracking}\n";

        $pesan_wa .= "━━━━━━━━━━━━━━━━━━━━\n\n";

        $pesan_wa .= "⏳ *STATUS: MENUNGGU VERIFIKASI*\n\n";

        $pesan_wa .= "📝 *TINDAKAN ADMIN*\n";
        $pesan_wa .= "Silakan masuk ke Portal Admin MONIKA untuk memeriksa kelengkapan dokumen dan menindaklanjuti permohonan sesuai prosedur yang berlaku.\n\n";

        $pesan_wa .= "━━━━━━━━━━━━━━━━━━━━\n";

        $pesan_wa .= "✨ *MONIKA – Monitoring dan Informasi Kuota Sertifikat Vaksinasi Internasional*\n";

        $pesan_wa .= "Balai Kekarantinaan Kesehatan Kelas I Banjarmasin\n\n";

        $pesan_wa .= "_Pesan ini dikirim secara otomatis oleh sistem MONIKA. Mohon tidak membalas pesan ini._";

        /*
        |--------------------------------------------------------------------------
        | 9. KIRIM WHATSAPP MELALUI FONNTE
        |--------------------------------------------------------------------------
        */

        if ($token_fonnte === '' || $target_grup === '') {

            error_log('MONIKA FONNTE: Token atau target grup belum tersedia.');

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
                    'target' => $target_grup,
                    'message' => $pesan_wa,
                ],

                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $token_fonnte,
                ],
            ]);

            $response = curl_exec($curl);
            $http_code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($curl);

            if ($response === false) {

                error_log('MONIKA FONNTE CURL ERROR: ' . $curl_error);

            } else {

                $hasil = json_decode($response, true);

                if ($http_code < 200 || $http_code >= 300) {

                    error_log('MONIKA FONNTE HTTP ERROR ' . $http_code . ': ' . substr($response, 0, 1000));

                } elseif (!is_array($hasil)) {

                    error_log('MONIKA FONNTE INVALID RESPONSE: ' . substr($response, 0, 1000));

                } elseif (isset($hasil['status']) && $hasil['status'] === false) {

                    error_log('MONIKA FONNTE API REJECTED: ' . substr($response, 0, 1000));

                } else {

                    error_log('MONIKA FONNTE RESPONSE HTTP ' . $http_code . ': ' . substr($response, 0, 1000));
                }
            }

            curl_close($curl);
        }

        /*
        |--------------------------------------------------------------------------
        | 10. REDIRECT HALAMAN SUKSES
        |--------------------------------------------------------------------------
        */

        header('Location: sukses_pengajuan.php?kode=' . urlencode($kode_tracking));
        exit();

    } else {

        // Hapus file jika penyimpanan database gagal
        $file_gagal = __DIR__ . '/uploads/dokumen_syarat/' . $nama_file_syarat;

        if ($nama_file_syarat !== '' && is_file($file_gagal)) {
            @unlink($file_gagal);
        }

        error_log('MONIKA DATABASE INSERT ERROR: ' . mysqli_error($conn));

        echo "<script>
            alert('Gagal menyimpan data permohonan. Silakan coba kembali atau hubungi administrator.');
            window.history.back();
        </script>";

        exit;
    }

} else {

    header('Location: ajukan_permohonan.php');
    exit;
}

?>
