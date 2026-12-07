<?php
/** Data lampiran publik. Jika admin belum diaktifkan, tiga kartu bawaan tetap digunakan. */
if (!function_exists('monika_lampiran_publik')) {
    function monika_lampiran_publik($conn, array $bawaan): array
    {
        try {
            $hasil = mysqli_query($conn, "SELECT judul, keterangan, file_path AS file, preview_path AS pratinjau, jenis, nama_asli FROM lampiran_dokumen WHERE aktif = 1 ORDER BY urutan ASC, id ASC");
            if ($hasil === false) return $bawaan; // Untuk PHP versi lama.
            $data = [];
            while ($r = mysqli_fetch_assoc($hasil)) $data[] = $r;
            mysqli_free_result($hasil);
            return $data;
        } catch (Throwable $e) {
            // Sebelum tabel baru dipasang, tetap tampilkan 3 lampiran bawaan.
            return $bawaan;
        }
    }
}
