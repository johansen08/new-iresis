<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Monitoring penyimpanan video packing di HDD backup (menu Tim Monitoring).
 *
 * Rekap per tanggal dihitung dari tblvideopacking (ukuran_byte + mp4_ukuran_byte),
 * jadi tidak perlu memindai ratusan ribu berkas di disk. Kapasitas dan sisa
 * ruang dibaca dari drive tempat folder video berada (Video_packing_fcd::root_upload).
 * Model ini hanya membaca; tidak mengubah data apa pun.
 */
class Penyimpanan_video_fcd extends CI_Model
{
    /** Rata-rata pertumbuhan dihitung dari sekian hari penuh terakhir (hari ini tidak ikut: belum selesai). */
    const HARI_PERKIRAAN = 14;

    /** Ambang alert (hari tersisa sebelum penuh). */
    const HARI_BAHAYA = 30;
    const HARI_WASPADA = 90;

    /** Sisa ruang drive di titik ini atau kurang = video lama wajib dihapus (200 GB satuan Windows). */
    const BATAS_WAJIB_HAPUS_BYTE = 200 * 1024 * 1024 * 1024;

    /**
     * Rekaman berstatus MEREKAM lebih lama dari ini dianggap macet. Browser membatasi
     * rekaman 90 menit (packer_video.js) dan Cron::tutup_video_menggantung memakai
     * ambang 120 menit, jadi di atas itu hampir pasti sesi yang tidak pernah ditutup.
     */
    const MACET_MENIT = 120;

    /**
     * @return array|NULL NULL kalau query gagal
     */
    public function snapshot()
    {
        $this->load->model('video_packing_fcd');
        $root = $this->video_packing_fcd->root_upload();

        $batas_macet = date('Y-m-d H:i:s', time() - self::MACET_MENIT * 60);
        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q = $this->db->query(
            "SELECT DATE(mulai_at) AS tgl, COUNT(*) AS total_video,
                    SUM(ukuran_byte) AS byte_webm, SUM(mp4_ukuran_byte) AS byte_mp4,
                    SUM(durasi_detik) AS durasi,
                    SUM(status = 'MEREKAM' AND mulai_at < ?) AS n_macet,
                    SUM(CASE WHEN status = 'MEREKAM' AND mulai_at < ? THEN ukuran_byte ELSE 0 END) AS byte_macet
               FROM tblvideopacking
              WHERE status <> 'DIBATALKAN' AND berkas_dihapus = 0
              GROUP BY DATE(mulai_at)
              ORDER BY tgl ASC",
            [$batas_macet, $batas_macet]
        );
        $this->db->db_debug = $db_debug;

        if ($q === FALSE) {
            log_message('error', 'Penyimpanan_video_fcd::snapshot gagal: ' . json_encode($this->db->error()));
            return NULL;
        }

        $per_jenis = $this->rekap_per_jenis();

        $hari = [];
        $kumulatif = 0;
        $total_video = 0;
        $macet_n = 0;
        $macet_byte = 0;
        foreach ($q->result_array() as $r) {
            $webm = (int) $r['byte_webm'];
            $mp4  = (int) $r['byte_mp4'];
            $kumulatif += $webm + $mp4;
            $total_video += (int) $r['total_video'];
            $macet_n += (int) $r['n_macet'];
            $macet_byte += (int) $r['byte_macet'];
            $hari[] = [
                'tanggal'     => $r['tgl'],
                'total_video' => (int) $r['total_video'],
                'byte_webm'   => $webm,
                'byte_mp4'    => $mp4,
                'byte_total'  => $webm + $mp4,
                'durasi'      => (int) $r['durasi'],
                'n_macet'     => (int) $r['n_macet'],
                'byte_macet'  => (int) $r['byte_macet'],
                'kumulatif'   => $kumulatif,
            ];
        }

        // Kapasitas drive (null kalau drive tidak terbaca, misal HDD belum terpasang).
        $kapasitas = @disk_total_space($root);
        $sisa      = @disk_free_space($root);
        $drive_ok  = ($kapasitas !== FALSE && $sisa !== FALSE && $kapasitas > 0);

        $terpakai_video = $kumulatif;
        $terpakai_disk  = $drive_ok ? ($kapasitas - $sisa) : NULL;

        // Perkiraan penuh: rata-rata byte/hari dari HARI_PERKIRAAN hari penuh terakhir.
        $per_hari = $this->rata_harian($hari);
        $perkiraan = ['rata_harian_byte' => $per_hari, 'sisa_hari' => NULL, 'tanggal_penuh' => NULL, 'level' => 'tidak_tahu'];
        if ($drive_ok && $per_hari > 0) {
            $sisa_hari = (int) floor($sisa / $per_hari);
            $perkiraan['sisa_hari'] = $sisa_hari;
            $perkiraan['tanggal_penuh'] = date('Y-m-d', strtotime('+' . $sisa_hari . ' days'));
            $perkiraan['level'] = $sisa_hari <= self::HARI_BAHAYA ? 'bahaya'
                : ($sisa_hari <= self::HARI_WASPADA ? 'waspada' : 'aman');
        }

        return [
            'folder'         => $root,
            'drive_ok'       => $drive_ok,
            'kapasitas'      => $drive_ok ? (int) $kapasitas : NULL,
            'sisa'           => $drive_ok ? (int) $sisa : NULL,
            'terpakai_disk'  => $terpakai_disk !== NULL ? (int) $terpakai_disk : NULL,
            'terpakai_video' => (int) $terpakai_video,
            'total_video'    => $total_video,
            'perkiraan'      => $perkiraan,
            'wajib_hapus'    => $drive_ok && $sisa <= self::BATAS_WAJIB_HAPUS_BYTE,
            'batas_wajib_hapus' => self::BATAS_WAJIB_HAPUS_BYTE,
            'macet'          => ['jumlah' => $macet_n, 'byte' => $macet_byte, 'menit' => self::MACET_MENIT],
            'per_jenis'      => $per_jenis,
            'folder_retur'   => $this->folder_retur(),
            'kejadian_retur' => $this->kejadian_retur_hari_ini(),
            'peringatan'     => $this->peringatan_dini(),
            'terputus'       => $this->laporan_terputus(),
            'hari_perkiraan' => self::HARI_PERKIRAAN,
            'hari'           => array_reverse($hari), // terbaru di atas
            'dihitung_pada'  => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Folder video retur (profil retur di Video_packing_fcd): folder cepat (C:) tempat rekaman menunggu dipindah,
     * folder utama (D:), sisa ruangnya, dan berkas yang masih menunggu di folder cepat.
     */
    private function folder_retur()
    {
        $this->load->model('video_packing_fcd');
        $this->video_packing_fcd->profil_retur(TRUE);
        try {
            $cepat = $this->video_packing_fcd->root_cepat();
            $utama = $this->video_packing_fcd->root_upload();
        } finally {
            $this->video_packing_fcd->profil_retur(FALSE);
        }

        $menunggu_n = 0;
        $menunggu_byte = 0;
        if ($cepat !== '' && is_dir($cepat)) {
            $daftar = array_merge(
                (array) glob($cepat . '*.{webm,mp4}', GLOB_BRACE),
                (array) glob($cepat . Video_packing_fcd::SUBFOLDER_MP4 . '/*.mp4')
            );
            foreach ($daftar as $f) {
                $menunggu_n++;
                $menunggu_byte += (int) @filesize($f);
            }
        }

        $sisa = @disk_free_space(is_dir($utama) ? $utama : dirname(rtrim($utama, '/')));
        $sisa_cepat = ($cepat !== '' && is_dir($cepat)) ? @disk_free_space($cepat) : FALSE;

        return [
            'utama'         => $utama,
            'cepat'         => $cepat,
            'utama_ada'     => is_dir($utama),
            'sisa_utama'    => $sisa === FALSE ? NULL : (int) $sisa,
            'sisa_cepat'    => $sisa_cepat === FALSE ? NULL : (int) $sisa_cepat,
            'menunggu_n'    => $menunggu_n,
            'menunggu_byte' => $menunggu_byte,
        ];
    }

    /**
     * Rekap video per jenis (NORMAL = packing, FAKE = rekam ulang, RETUR = Buka Retur): jumlah, byte, rata-rata, dan
     * jumlah/byte 14 hari terakhir. Memudahkan melihat seberapa besar Scan Retur (Webcam) menambah beban disk.
     */
    private function rekap_per_jenis()
    {
        $batas = date('Y-m-d', strtotime('-' . self::HARI_PERKIRAAN . ' days'));
        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q = $this->db->query(
            "SELECT jenis, COUNT(*) AS n, SUM(ukuran_byte + COALESCE(mp4_ukuran_byte, 0)) AS byte_total,
                    SUM(durasi_detik) AS durasi,
                    SUM(mulai_at >= ?) AS n_14, SUM(CASE WHEN mulai_at >= ? THEN ukuran_byte + COALESCE(mp4_ukuran_byte, 0) ELSE 0 END) AS byte_14
               FROM tblvideopacking
              WHERE status <> 'DIBATALKAN' AND berkas_dihapus = 0
              GROUP BY jenis",
            [$batas, $batas]
        );
        $this->db->db_debug = $db_debug;

        $hasil = [];
        foreach (['NORMAL', 'FAKE', 'RETUR'] as $j) {
            $hasil[$j] = ['jenis' => $j, 'n' => 0, 'byte' => 0, 'durasi' => 0, 'n_14' => 0, 'byte_14' => 0, 'rata_byte' => 0];
        }
        if ($q === FALSE) {
            return array_values($hasil);
        }
        foreach ($q->result_array() as $r) {
            $j = $r['jenis'];
            if (!isset($hasil[$j])) {
                continue;
            }
            $hasil[$j] = [
                'jenis' => $j, 'n' => (int) $r['n'], 'byte' => (int) $r['byte_total'], 'durasi' => (int) $r['durasi'],
                'n_14' => (int) $r['n_14'], 'byte_14' => (int) $r['byte_14'],
                'rata_byte' => $r['n'] > 0 ? (int) round($r['byte_total'] / $r['n']) : 0,
            ];
        }

        return array_values($hasil);
    }

    /**
     * Kejadian Scan Retur (Webcam) hari ini dari kejadian_video.log (baris bertanda "retur_webcam <jenis>"):
     * kamera_tidak_siap, selesai_tanpa_rekaman, siklus_kedaluwarsa, ditutup_batas_durasi, ditutup_jaring_sku_selesai,
     * buka_kunci, dst. Hanya membaca ujung berkas.
     */
    private function kejadian_retur_hari_ini()
    {
        $hasil = ['jumlah' => [], 'total' => 0];
        $path = APPPATH . 'logs/kejadian_video.log';
        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return $hasil;
        }
        $ukuran = (int) @filesize($path);
        $baca = min($ukuran, 4 * 1024 * 1024);
        $isi = '';
        if ($baca > 0) {
            fseek($fp, $ukuran - $baca);
            $isi = (string) fread($fp, $baca);
        }
        fclose($fp);

        $hari = date('Y-m-d');
        foreach (explode("\n", $isi) as $baris) {
            if (strncmp($baris, $hari, 10) !== 0) {
                continue;
            }
            $p = strpos($baris, ' retur_webcam ');
            if ($p === FALSE) {
                continue;
            }
            $j = strtok(substr($baris, $p + 14), ' ');
            if ($j === FALSE || $j === '') {
                continue;
            }
            $hasil['jumlah'][$j] = (isset($hasil['jumlah'][$j]) ? $hasil['jumlah'][$j] : 0) + 1;
            $hasil['total']++;
        }
        arsort($hasil['jumlah']);

        return $hasil;
    }

    /** Rata-rata byte per hari dari hari-hari penuh terakhir (hari ini dikecualikan). */
    private function rata_harian(array $hari)
    {
        $hari_ini = date('Y-m-d');
        $awal = date('Y-m-d', strtotime('-' . self::HARI_PERKIRAAN . ' days'));

        $jumlah = 0;
        $pertama = NULL;
        foreach ($hari as $h) {
            if ($h['tanggal'] >= $hari_ini || $h['tanggal'] < $awal) {
                continue;
            }
            $jumlah += $h['byte_total'];
            if ($pertama === NULL) {
                $pertama = $h['tanggal'];
            }
        }
        if ($pertama === NULL) {
            return 0;
        }

        // Pembagi = hari kalender dari data pertama di jendela sampai kemarin (hari tanpa rekaman ikut dihitung).
        $pembagi = (int) round((strtotime(date('Y-m-d', strtotime('-1 day'))) - strtotime($pertama)) / 86400) + 1;
        return (int) floor($jumlah / max(1, $pembagi));
    }

    /** Peringatan dini Tahap 4 (Audit_video_fcd); kegagalan membacanya tidak boleh merusak halaman. */
    private function peringatan_dini()
    {
        try {
            $this->load->model('audit_video_fcd');

            return $this->audit_video_fcd->peringatan();
        } catch (Throwable $e) {
            log_message('error', 'peringatan video gagal: ' . $e->getMessage());

            return [];
        }
    }

    /** Laporan video terputus 14 hari (Audit_video_fcd::laporan_terputus); kegagalan membacanya tidak boleh merusak halaman. */
    private function laporan_terputus()
    {
        try {
            $this->load->model('audit_video_fcd');

            return $this->audit_video_fcd->laporan_terputus(14);
        } catch (Throwable $e) {
            log_message('error', 'laporan terputus gagal: ' . $e->getMessage());

            return NULL;
        }
    }
}
