<?php
/**
 * Inisialisasi tabel lampiran tanpa setup akun khusus.
 * Hanya menambah 3 dokumen awal saat tabel benar-benar belum ada.
 * Tidak pernah menghapus atau menimpa dokumen/data yang sudah disimpan.
 */
function monika_siapkan_lampiran($conn): void {
    $check = mysqli_query($conn, "SHOW TABLES LIKE 'lampiran_dokumen'");
    if ($check === false) throw new RuntimeException('Gagal memeriksa tabel lampiran.');
    $sudahAda = mysqli_num_rows($check) > 0;
    mysqli_free_result($check);
    if ($sudahAda) return;

    $sql = "CREATE TABLE IF NOT EXISTS lampiran_dokumen (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        judul VARCHAR(180) NOT NULL,
        keterangan TEXT NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        preview_path VARCHAR(255) NOT NULL DEFAULT '',
        nama_asli VARCHAR(255) NOT NULL DEFAULT '',
        jenis VARCHAR(12) NOT NULL DEFAULT 'pdf',
        urutan INT NOT NULL DEFAULT 0,
        aktif TINYINT(1) NOT NULL DEFAULT 1,
        dibuat_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        diubah_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_aktif_urut (aktif, urutan)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if (!mysqli_query($conn, $sql)) throw new RuntimeException('Gagal membuat tabel lampiran.');

    // Tabel baru: pasang tiga dokumen asli yang sudah tersedia di assets/lampiran.
    $awal = [
        ['Surat Permintaan Buku eICV', 'Format surat permohonan Buku ICV/Kuota eICV untuk klinik atau rumah sakit, termasuk tabel stok dan laporan pemakaian.', 'assets/lampiran/Surat Permintaan Buku eICV.docx', 'assets/lampiran/Surat Permintaan Buku eICV - Pratinjau.pdf', 'Surat Permintaan Buku eICV.docx', 'word', 1],
        ['Kelengkapan Permohonan eICV', 'Daftar dokumen persyaratan yang perlu disiapkan untuk pengajuan permintaan eICV.', 'assets/lampiran/KELENGKAPAN PERMOHONAN PERMINTAAN EICV.pdf', 'assets/lampiran/KELENGKAPAN PERMOHONAN PERMINTAAN EICV.pdf', 'KELENGKAPAN PERMOHONAN PERMINTAAN EICV.pdf', 'pdf', 2],
        ['SK PIC Terbaru 2026', 'Surat keputusan penetapan petugas PIC pengawasan fasilitas pelayanan vaksinasi internasional wilayah BKK Banjarmasin.', 'assets/lampiran/SK PIC TERBARU 2026.pdf', 'assets/lampiran/SK PIC TERBARU 2026.pdf', 'SK PIC TERBARU 2026.pdf', 'pdf', 3],
    ];
    $stmt = mysqli_prepare($conn, 'INSERT INTO lampiran_dokumen (judul,keterangan,file_path,preview_path,nama_asli,jenis,urutan) VALUES (?,?,?,?,?,?,?)');
    if (!$stmt) throw new RuntimeException('Gagal menyiapkan lampiran awal.');
    foreach ($awal as $d) {
        mysqli_stmt_bind_param($stmt, 'ssssssi', $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6]);
        if (!mysqli_stmt_execute($stmt)) {
            mysqli_stmt_close($stmt);
            throw new RuntimeException('Gagal menyimpan salah satu dokumen awal.');
        }
    }
    mysqli_stmt_close($stmt);
}
