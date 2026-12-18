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
     * @param bool $paksa TRUE = abaikan cache rekap (tombol Muat ulang)
     * @return array|NULL NULL kalau query gagal
     */
    public function snapshot($paksa = FALSE)
    {
        $this->load->model('video_packing_fcd');
        $root = $this->video_packing_fcd->root_upload();

        $pindai = $this->pindai_rekap_cache($paksa);
        if ($pindai === NULL) {
            return NULL;
        }
        $per_jenis = $pindai['per_jenis'];

        $hari = [];
        $kumulatif = 0;
        $total_video = 0;
        $macet_n = 0;
        $macet_byte = 0;
        ksort($pindai['hari']);
        foreach ($pindai['hari'] as $tgl => $r) {
            $kumulatif += $r['webm'] + $r['mp4'];
            $total_video += $r['n'];
            $macet_n += $r['n_macet'];
            $macet_byte += $r['byte_macet'];
            $hari[] = [
                'tanggal'     => $tgl,
                'total_video' => $r['n'],
                'byte_webm'   => $r['webm'],
                'byte_mp4'    => $r['mp4'],
                'byte_total'  => $r['webm'] + $r['mp4'],
                'durasi'      => $r['durasi'],
                'n_macet'     => $r['n_macet'],
                'byte_macet'  => $r['byte_macet'],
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
            'berkas_hilang'  => $pindai['hilang'],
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
     * Daftar nama berkas yang benar-benar ada di sebuah folder (kunci = nama huruf kecil). NULL kalau folder tidak
     * terbaca. Hanya membaca nama (scandir ±0,2 detik per 190 ribu berkas); mengukur ukuran tiap berkas ke disk
     * jauh lebih lambat (±35 detik), jadi ukuran tetap dari database.
     */
    private function nama_berkas_di($folder)
    {
        if ($folder === '' || !is_dir($folder)) {
            return NULL;
        }
        $daftar = @scandir($folder);
        if ($daftar === FALSE) {
            return NULL;
        }
        $set = [];
        foreach ($daftar as $n) {
            $set[strtolower($n)] = TRUE;
        }

        return $set;
    }

    /**
     * Himpunan nama berkas per profil: ['NORMAL'|'RETUR' => ['webm' => [set, ...], 'mp4' => [set, ...], 'dibaca' => bool]].
     * Berkas bisa di folder cepat (C:) atau utama (D:), jadi keduanya digabung. 'dibaca' FALSE bila folder utama
     * tidak terbaca (HDD belum terpasang): jangan menganggap semua video hilang, pakai database apa adanya.
     */
    private function himpunan_berkas()
    {
        $this->load->model('video_packing_fcd');
        $hasil = [];
        foreach (['NORMAL' => FALSE, 'RETUR' => TRUE] as $profil => $retur) {
            $this->video_packing_fcd->profil_retur($retur);
            try {
                $utama = $this->video_packing_fcd->root_upload();
                $cepat = $this->video_packing_fcd->root_cepat();
            } finally {
                $this->video_packing_fcd->profil_retur(FALSE);
            }
            $sub = Video_packing_fcd::SUBFOLDER_MP4 . '/';
            $u_webm = $this->nama_berkas_di($utama);
            $set = ['webm' => [], 'mp4' => [], 'dibaca' => ($u_webm !== NULL || !is_dir($utama) && $retur)];
            foreach ([$u_webm, $cepat !== '' ? $this->nama_berkas_di($cepat) : NULL] as $s) {
                if ($s !== NULL) {
                    $set['webm'][] = $s;
                }
            }
            foreach ([$this->nama_berkas_di($utama . $sub), $cepat !== '' ? $this->nama_berkas_di($cepat . $sub) : NULL] as $s) {
                if ($s !== NULL) {
                    $set['mp4'][] = $s;
                }
            }
            $hasil[$profil] = $set;
        }

        return $hasil;
    }

    private function ada_di(array $himpunan, $nama)
    {
        $k = strtolower((string) $nama);
        foreach ($himpunan as $s) {
            if (isset($s[$k])) {
                return TRUE;
            }
        }

        return FALSE;
    }

    /** Umur maksimum cache rekap (detik): pemindaian disk + 195 ribu baris makan ±1,2 detik. */
    const CACHE_DETIK = 90;

    /** pindai_rekap() dengan cache berkas pendek; $paksa = hitung ulang (tombol Muat ulang). */
    private function pindai_rekap_cache($paksa)
    {
        $path = APPPATH . 'cache/penyimpanan_video_rekap.json';
        if (!$paksa && is_file($path) && (time() - (int) @filemtime($path)) < self::CACHE_DETIK) {
            $j = json_decode((string) @file_get_contents($path), TRUE);
            if (is_array($j) && isset($j['hari'], $j['per_jenis'], $j['hilang'])) {
                return $j;
            }
        }
        $hasil = $this->pindai_rekap();
        if ($hasil !== NULL) {
            @file_put_contents($path, json_encode($hasil), LOCK_EX);
        }

        return $hasil;
    }

    /**
     * Rekap per tanggal dan per jenis, HANYA dari video yang berkasnya masih ada di disk. Baris database yang
     * berkasnya sudah dibuang manual (tanpa ditandai berkas_dihapus) tidak ikut hitungan dan dilaporkan di 'hilang'.
     * Ukuran tetap dari database; keberadaan dari daftar nama berkas di folder (satu scandir per folder).
     *
     * @return array|NULL NULL kalau query gagal
     */
    private function pindai_rekap()
    {
        $ada = $this->himpunan_berkas();
        $batas_macet = date('Y-m-d H:i:s', time() - self::MACET_MENIT * 60);
        $batas14 = date('Y-m-d', strtotime('-' . self::HARI_PERKIRAAN . ' days'));

        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q = $this->db->query(
            "SELECT DATE(mulai_at) AS tgl, mulai_at, jenis, status, nama_file, folder, path_simpan, mp4_nama_file,
                    ukuran_byte, mp4_ukuran_byte, durasi_detik
               FROM tblvideopacking
              WHERE status <> 'DIBATALKAN' AND berkas_dihapus = 0"
        );
        $this->db->db_debug = $db_debug;

        if ($q === FALSE) {
            log_message('error', 'Penyimpanan_video_fcd::snapshot gagal: ' . json_encode($this->db->error()));
            return NULL;
        }

        $hari = [];
        $per_jenis = [];
        foreach (['NORMAL', 'FAKE', 'RETUR'] as $j) {
            $per_jenis[$j] = ['jenis' => $j, 'n' => 0, 'byte' => 0, 'durasi' => 0, 'n_14' => 0, 'byte_14' => 0, 'rata_byte' => 0];
        }
        $hilang = ['n' => 0, 'byte' => 0, 'disk_dibaca' => TRUE];

        while ($r = $q->unbuffered_row('array')) {
            $profil = $r['jenis'] === 'RETUR' ? 'RETUR' : 'NORMAL';
            $h = $ada[$profil];
            $webm = (int) $r['ukuran_byte'];
            $mp4  = (int) $r['mp4_ukuran_byte'];

            if (!$h['dibaca']) {
                $hilang['disk_dibaca'] = FALSE; // folder tidak terbaca: percaya database
                $ada_webm = $webm > 0 || $r['status'] === 'MEREKAM';
                $ada_mp4 = $mp4 > 0;
            } else {
                $ada_webm = $this->ada_di($h['webm'], $r['nama_file']);
                $ada_mp4 = $mp4 > 0 && $this->ada_di($h['mp4'], $r['mp4_nama_file'] !== NULL && $r['mp4_nama_file'] !== ''
                    ? $r['mp4_nama_file'] : preg_replace('/\.webm$/i', '', (string) $r['nama_file']) . '.mp4');
                // Baris yang berkasnya tercatat di path lain (folder bersubfolder / path_simpan): periksa langsung.
                if (!$ada_webm && ((string) $r['folder'] !== '' || (string) $r['path_simpan'] !== '')) {
                    $p = (string) $r['path_simpan'];
                    $ada_webm = ($p !== '' && @is_file($p))
                        || ((string) $r['folder'] !== '' && @is_file($this->video_packing_fcd->path_berkas((object) $r)));
                }
            }

            if (!$ada_webm && !$ada_mp4) {
                $hilang['n']++;
                $hilang['byte'] += $webm + $mp4;
                continue;
            }
            $webm = $ada_webm ? $webm : 0;
            $mp4  = $ada_mp4 ? $mp4 : 0;
            $macet = ($r['status'] === 'MEREKAM' && $r['mulai_at'] < $batas_macet);

            $t = $r['tgl'];
            if (!isset($hari[$t])) {
                $hari[$t] = ['n' => 0, 'webm' => 0, 'mp4' => 0, 'durasi' => 0, 'n_macet' => 0, 'byte_macet' => 0];
            }
            $hari[$t]['n']++;
            $hari[$t]['webm'] += $webm;
            $hari[$t]['mp4'] += $mp4;
            $hari[$t]['durasi'] += (int) $r['durasi_detik'];
            if ($macet) {
                $hari[$t]['n_macet']++;
                $hari[$t]['byte_macet'] += $webm;
            }

            $j = $r['jenis'];
            if (isset($per_jenis[$j])) {
                $per_jenis[$j]['n']++;
                $per_jenis[$j]['byte'] += $webm + $mp4;
                $per_jenis[$j]['durasi'] += (int) $r['durasi_detik'];
                if ($t >= $batas14) {
                    $per_jenis[$j]['n_14']++;
                    $per_jenis[$j]['byte_14'] += $webm + $mp4;
                }
            }
        }
        $q->free_result();

        foreach ($per_jenis as &$pj) {
            $pj['rata_byte'] = $pj['n'] > 0 ? (int) round($pj['byte'] / $pj['n']) : 0;
        }
        unset($pj);

        return ['hari' => $hari, 'per_jenis' => array_values($per_jenis), 'hilang' => $hilang];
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
