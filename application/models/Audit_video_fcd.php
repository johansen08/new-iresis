<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Audit kelengkapan video packing dan peringatan dini (Tahap 4 optimasi webcam,
 * docs/OPTIMASI_PACKER_WEBCAM_TAHAP4.md).
 *
 * Dua pekerjaan, keduanya BACA-SAJA terhadap database dan berkas video:
 *
 *  1. jalankan($tanggal): audit satu hari rekaman.
 *       - Seluruh video hari itu diperiksa dari DATABASE saja (tanpa menyentuh disk): rekaman yang
 *         lebih pendek daripada selisih jam mulai rekam dengan scan kedua di tblpacking berarti
 *         terpotong. durasi_detik baru akurat setelah finalisasi (ffprobe), jadi hanya baris
 *         finalisasi = SELESAI yang dinilai.
 *       - Sampel acak berkas diperiksa ke disk (ada/tidak, terbaca, durasi ffprobe vs database).
 *       - Hasilnya ditulis ke logs/audit_video/audit_YYYY-MM-DD.json.
 *  2. peringatan(): daftar peringatan untuk menu Penyimpanan Video -- sisa SSD, rekaman putus hari
 *     ini, kejadian berbahaya di kejadian_video.log hari ini, hasil audit terakhir, hasil pemindahan
 *     SSD -> HDD terakhir.
 */
class Audit_video_fcd extends CI_Model
{
    /** Video dianggap terpotong bila lebih pendek dari (selisih jam scan + 2 dtk) lebih dari ini. */
    const TOLERANSI_DETIK = 3;

    /** Rekaman yang dinilai: acuan jam scan kedua tidak masuk akal di luar rentang ini (detik). */
    const WALL_MIN = 1;
    const WALL_MAKS = 7200;

    const SAMPEL_BAWAAN = 200;
    const MAKS_RINCIAN = 300;

    /** Ambang sisa ruang SSD (byte). */
    const SSD_BAHAYA_BYTE = 100 * 1073741824;
    const SSD_WASPADA_BYTE = 200 * 1073741824;

    /** Audit dianggap basi (belum jalan) bila berkas terbarunya lebih tua dari ini. */
    const AUDIT_BASI_HARI = 2;

    /** Baca sebanyak ini dari ujung kejadian_video.log (log harian ±1,7 MB per 16 ribu baris). */
    const BACA_LOG_BYTE = 6291456;

    private function dir_audit()
    {
        return FCPATH . 'logs/audit_video/';
    }

    // ------------------------------------------------------------------ audit

    /**
     * @param string $tanggal Y-m-d
     * @param int    $sampel  banyak berkas yang dicek ke disk
     * @return array ringkasan (juga ditulis ke berkas)
     */
    public function jalankan($tanggal, $sampel = self::SAMPEL_BAWAAN)
    {
        $this->load->model('video_packing_fcd');
        $this->load->library('video_ffmpeg');

        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q = $this->db->query(
            "SELECT v.id_videopacking, v.noresi, v.nama_komputer, v.status, v.finalisasi, v.durasi_detik,
                    v.ukuran_byte, v.path_simpan, v.folder, v.nama_file, v.jenis,
                    (SELECT TIMESTAMPDIFF(SECOND, v.mulai_at, MIN(pk.tanggal_packing))
                       FROM tblprintresi pr JOIN tblpacking pk ON pk.id_resi = pr.id_printresi
                      WHERE pr.noresi = CONVERT(v.noresi USING latin1)) AS wall,
                    (SELECT COUNT(*) FROM tblvideopacking v2
                      WHERE v2.noresi = v.noresi AND v2.status <> 'DIBATALKAN' AND v2.jenis <> 'RETUR') AS n_video
               FROM tblvideopacking v
              WHERE v.mulai_at >= ? AND v.mulai_at < ? + INTERVAL 1 DAY
                AND v.status IN ('SELESAI','TERPUTUS') AND v.berkas_dihapus = 0
                AND v.jenis = 'NORMAL'",
            [$tanggal, $tanggal]
        );
        $this->db->db_debug = $db_debug;

        if ($q === FALSE) {
            return ['success' => FALSE, 'pesan' => 'query audit gagal: ' . json_encode($this->db->error())];
        }

        $baris = $q->result_array();

        $ring = [
            'tanggal' => $tanggal, 'dibuat' => date('Y-m-d H:i:s'),
            'total' => count($baris), 'selesai' => 0, 'terputus' => 0,
            'dinilai' => 0, 'utuh' => 0, 'terpotong' => 0, 'belum_final' => 0, 'tanpa_acuan' => 0,
            'selisih_maks' => 0, 'terpotong_per_pc' => [],
        ];
        $rincian = [];

        foreach ($baris as $r) {
            $r['status'] === 'SELESAI' ? $ring['selesai']++ : $ring['terputus']++;

            if ($r['status'] === 'TERPUTUS') {
                $rincian[] = ['noresi' => $r['noresi'], 'pc' => $r['nama_komputer'], 'hasil' => 'TERPUTUS',
                    'dur_db' => (int) $r['durasi_detik'], 'selisih' => NULL];
                continue;
            }

            if ($r['finalisasi'] !== 'SELESAI') {
                $ring['belum_final']++;
                continue;
            }

            // Resi yang punya lebih dari satu rekaman (packing diulang) tidak punya acuan tunggal.
            $wall = ($r['wall'] === NULL || (int) $r['n_video'] !== 1) ? NULL : (int) $r['wall'];
            if ($wall === NULL || $wall < self::WALL_MIN || $wall > self::WALL_MAKS) {
                $ring['tanpa_acuan']++;
                continue;
            }

            $ring['dinilai']++;
            // +2: potongan pertama baru keluar 2 dtk setelah rekaman mulai dan scan-2 dicatat sesudahnya.
            $selisih = $wall + 2 - (int) $r['durasi_detik'];
            if ($selisih > $ring['selisih_maks']) {
                $ring['selisih_maks'] = $selisih;
            }

            if ($selisih > self::TOLERANSI_DETIK) {
                $ring['terpotong']++;
                $ring['terpotong_per_pc'][$r['nama_komputer']] = ($ring['terpotong_per_pc'][$r['nama_komputer']] ?? 0) + 1;
                $rincian[] = ['noresi' => $r['noresi'], 'pc' => $r['nama_komputer'], 'hasil' => 'TERPOTONG',
                    'dur_db' => (int) $r['durasi_detik'], 'selisih' => $selisih];
            } else {
                $ring['utuh']++;
            }
        }
        arsort($ring['terpotong_per_pc']);

        // ---- sampel berkas di disk (hanya yang sudah difinalisasi: durasinya baru terbaca setelah remux)
        $disk = ['sampel' => 0, 'hilang' => 0, 'tak_terbaca' => 0, 'durasi_beda' => 0, 'ffprobe' => $this->video_ffmpeg->tersedia()];
        $selesai = array_values(array_filter($baris, function ($r) { return $r['status'] === 'SELESAI' && $r['finalisasi'] === 'SELESAI'; }));
        mt_srand((int) strtotime($tanggal));
        shuffle($selesai);

        foreach (array_slice($selesai, 0, max(0, (int) $sampel)) as $r) {
            $disk['sampel']++;
            $path = $this->video_packing_fcd->path_berkas((object) $r);

            if (!is_file($path)) {
                $disk['hilang']++;
                $rincian[] = ['noresi' => $r['noresi'], 'pc' => $r['nama_komputer'], 'hasil' => 'HILANG',
                    'dur_db' => (int) $r['durasi_detik'], 'selisih' => NULL];
                continue;
            }
            if (!$disk['ffprobe']) {
                continue;
            }

            $dur = (float) $this->video_ffmpeg->durasi_detik($path);
            if ($dur <= 0) {
                $disk['tak_terbaca']++;
                $rincian[] = ['noresi' => $r['noresi'], 'pc' => $r['nama_komputer'], 'hasil' => 'TAK_TERBACA',
                    'dur_db' => (int) $r['durasi_detik'], 'selisih' => NULL];
            } elseif (abs($dur - (float) $r['durasi_detik']) > 5) {
                $disk['durasi_beda']++;
                $rincian[] = ['noresi' => $r['noresi'], 'pc' => $r['nama_komputer'], 'hasil' => 'DURASI_BEDA',
                    'dur_db' => (int) $r['durasi_detik'], 'selisih' => round($dur - (float) $r['durasi_detik'], 1)];
            }
        }

        $hasil = ['success' => TRUE, 'ringkasan' => $ring, 'disk' => $disk,
            'rincian' => array_slice($rincian, 0, self::MAKS_RINCIAN), 'rincian_total' => count($rincian)];

        $dir = $this->dir_audit();
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, TRUE);
        }
        $ok = @file_put_contents($dir . 'audit_' . $tanggal . '.json', json_encode($hasil, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if ($ok === FALSE) {
            $hasil['success'] = FALSE;
            $hasil['pesan'] = 'hasil audit tidak bisa ditulis ke ' . $dir;
        }

        return $hasil;
    }

    /** Audit terbaru yang tersimpan, atau NULL. */
    public function audit_terakhir()
    {
        $berkas = glob($this->dir_audit() . 'audit_*.json');
        if (!$berkas) {
            return NULL;
        }
        sort($berkas);
        $isi = json_decode((string) @file_get_contents(end($berkas)), TRUE);

        return is_array($isi) ? $isi : NULL;
    }

    // -------------------------------------------------------------- peringatan

    /**
     * @return array daftar [level (bahaya|waspada|info), judul, detail]; kosong = tidak ada peringatan
     */
    public function peringatan()
    {
        $this->load->model('video_packing_fcd');
        $p = [];
        $tambah = function ($level, $judul, $detail) use (&$p) {
            $p[] = ['level' => $level, 'judul' => $judul, 'detail' => $detail];
        };

        // 1. Sisa SSD.
        $cepat = $this->video_packing_fcd->root_cepat();
        if ($cepat !== '') {
            $sisa = @disk_free_space($cepat);
            if ($sisa === FALSE) {
                $tambah('bahaya', 'SSD tidak terbaca', 'Folder rekaman cepat tidak bisa dibaca: ' . $cepat);
            } else {
                $gb = $sisa / 1073741824;
                if ($sisa < self::SSD_BAHAYA_BYTE) {
                    $tambah('bahaya', 'Sisa SSD sangat sedikit', sprintf('%.0f GB tersisa (batas aman 100 GB). Rekaman bisa gagal ditulis; jalankan "cron pindah_video paksa" di luar jam ramai.', $gb));
                } elseif ($sisa < self::SSD_WASPADA_BYTE) {
                    $tambah('waspada', 'Sisa SSD menipis', sprintf('%.0f GB tersisa (waspada di bawah 200 GB). Pemindahan malam harus sempat selesai.', $gb));
                }
            }
        }

        // 2. Rekaman putus / macet hari ini.
        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q = $this->db->query(
            "SELECT SUM(status = 'TERPUTUS') AS putus, SUM(status IN ('SELESAI','TERPUTUS')) AS total,
                    SUM(status = 'MEREKAM' AND mulai_at < NOW() - INTERVAL 120 MINUTE) AS macet
               FROM tblvideopacking WHERE mulai_at >= CURDATE() AND jenis = 'NORMAL'"
        );
        $this->db->db_debug = $db_debug;
        if ($q) {
            $r = $q->row_array();
            $putus = (int) $r['putus'];
            $total = (int) $r['total'];
            // Beberapa putus per hari itu normal (tab ditutup, listrik padam): peringatan hanya bila >= 1%.
            if ($putus >= 3 && $total > 0 && 100 * $putus / $total >= 1) {
                $pct = 100 * $putus / $total;
                $tambah($pct >= 3 ? 'bahaya' : 'waspada', 'Rekaman putus hari ini',
                    sprintf('%d dari %d rekaman berstatus TERPUTUS (%.1f%%).', $putus, $total, $pct));
            }
            if ((int) $r['macet'] > 0) {
                $tambah('waspada', 'Rekaman macet', (int) $r['macet'] . ' rekaman berstatus MEREKAM lebih dari 120 menit.');
            }
        }

        // 3. Kejadian dari browser packer hari ini.
        $k = $this->hitung_kejadian_hari_ini();
        if ($k !== NULL) {
            if ($k['antrean_penuh'] > 0) {
                $tambah('bahaya', 'Antrean unggah penuh', $k['antrean_penuh'] . ' kali hari ini (video terpotong karena server/jaringan tidak mengejar). ' . $this->pc_teratas($k['pc']['antrean_penuh'] ?? []));
            }
            if ($k['potongan_gagal'] > 0) {
                $tambah('bahaya', 'Potongan video gagal terkirim', $k['potongan_gagal'] . ' kali hari ini. ' . $this->pc_teratas($k['pc']['potongan_gagal'] ?? []));
            }
            if ($k['mati_tak_terduga'] > 0) {
                $tambah('waspada', 'Rekaman berhenti sendiri', $k['mati_tak_terduga'] . ' kali hari ini (kamera lepas / recorder error). ' . $this->pc_teratas($k['pc']['mati_tak_terduga'] ?? []));
            }
            if ($k['potongan_ditahan'] >= 5) {
                $tambah('waspada', 'Unggahan sering tertahan', $k['potongan_ditahan'] . ' potongan ditahan penyangga disk hari ini (jaringan atau server sempat tidak terjangkau). ' . $this->pc_teratas($k['pc']['potongan_ditahan'] ?? []));
            }
        }

        // 4. Audit terakhir.
        $a = $this->audit_terakhir();
        if ($a === NULL) {
            $tambah('info', 'Audit video belum pernah jalan', 'Task terjadwal "cron audit_video" belum menghasilkan berkas.');
        } else {
            $r = $a['ringkasan'];
            $umur = (int) floor((time() - strtotime($r['dibuat'])) / 86400);
            if ($umur >= self::AUDIT_BASI_HARI) {
                $tambah('waspada', 'Audit video tidak jalan', 'Audit terakhir untuk ' . $r['tanggal'] . ' (dibuat ' . $r['dibuat'] . ').');
            }
            if ($r['dinilai'] > 0) {
                $pct = 100 * $r['terpotong'] / $r['dinilai'];
                if ($r['terpotong'] >= 3 && $pct >= 1) {
                    $pc = $r['terpotong_per_pc'] ? ' PC terbanyak: ' . $this->pc_teratas($r['terpotong_per_pc']) : '';
                    $tambah($pct >= 3 ? 'bahaya' : 'waspada', 'Video terpotong pada audit ' . $r['tanggal'],
                        sprintf('%d dari %d video dinilai terpotong (%.1f%%).%s', $r['terpotong'], $r['dinilai'], $pct, $pc));
                }
            }
            if (!empty($a['disk']['hilang'])) {
                $tambah('bahaya', 'Berkas video hilang', $a['disk']['hilang'] . ' dari ' . $a['disk']['sampel'] . ' berkas sampel audit ' . $r['tanggal'] . ' tidak ditemukan di disk.');
            }
            if (!empty($a['disk']['tak_terbaca'])) {
                $tambah('bahaya', 'Berkas video tidak terbaca', $a['disk']['tak_terbaca'] . ' berkas sampel audit ' . $r['tanggal'] . ' rusak.');
            }
        }

        // 5. Pemindahan SSD -> HDD terakhir.
        $m = $this->pindah_terakhir();
        if ($m !== NULL && ($m['gagal'] > 0 || $m['konflik'] > 0 || $m['hasil'] === 'TERHENTI' || $m['hasil'] === 'GAGAL')) {
            $tambah('bahaya', 'Pemindahan video ke HDD bermasalah',
                sprintf('%s: hasil %s, gagal %d, konflik %d. Lihat logs/pindah_video/.', $m['tanggal'], $m['hasil'], $m['gagal'], $m['konflik']));
        }

        $urut = ['bahaya' => 0, 'waspada' => 1, 'info' => 2];
        usort($p, function ($x, $y) use ($urut) { return $urut[$x['level']] <=> $urut[$y['level']]; });

        return $p;
    }

    /**
     * Hitung kejadian_video.log hari ini per jenis dan per PC. Baris:
     * "2026-12-10 09:16:42 GB-08 user=168 NORESI dur=53s JENIS detail"; noresi boleh kosong,
     * jadi jenis dicari tepat setelah token dur=Ns.
     */
    private function hitung_kejadian_hari_ini()
    {
        $berkas = APPPATH . 'logs/kejadian_video.log';
        if (!is_file($berkas)) {
            return NULL;
        }

        $ukuran = filesize($berkas);
        $f = @fopen($berkas, 'rb');
        if (!$f) {
            return NULL;
        }
        if ($ukuran > self::BACA_LOG_BYTE) {
            fseek($f, -self::BACA_LOG_BYTE, SEEK_END);
            fgets($f); // buang baris yang terpotong
        }

        $hari = date('Y-m-d');
        $jenis = ['antrean_penuh', 'potongan_gagal', 'mati_tak_terduga', 'potongan_ditahan'];
        $hasil = array_fill_keys($jenis, 0);
        $hasil['pc'] = [];

        while (($l = fgets($f)) !== FALSE) {
            if (strncmp($l, $hari, 10) !== 0) {
                continue;
            }
            $t = preg_split('/\s+/', trim($l));
            // [0]=tanggal [1]=jam [2]=PC ... cari dur=Ns lalu jenisnya.
            foreach ($t as $i => $kata) {
                if (preg_match('/^dur=\d+s$/', $kata)) {
                    $j = $t[$i + 1] ?? '';
                    if (in_array($j, $jenis, TRUE)) {
                        $hasil[$j]++;
                        $pc = $t[2] ?? '-';
                        $hasil['pc'][$j][$pc] = ($hasil['pc'][$j][$pc] ?? 0) + 1;
                    }
                    break;
                }
            }
        }
        fclose($f);

        return $hasil;
    }

    /** Sebab "dihentikan dini" (teks tampilan) => kode di Video_packing_fcd::katalog_diagnosis(). */
    const KODE_DIAGNOSIS_DINI = [
        'sengaja pindah menu'   => 'pindah_menu_sengaja',
        'pindah menu'           => 'pindah_menu',
        'halaman galat'         => 'pindah_menu',
        'halaman macet memuat'  => 'pindah_menu',
        'tab ditutup'           => 'tab_ditutup',
        'kamera/recorder mati'  => 'kamera_mati',
        'logout'                => 'logout',
    ];

    /** Lonjakan harian: >= 3 terputus dan >= 0,2% dari rekaman selesai+terputus. */
    const LONJAKAN_MIN = 3;
    const LONJAKAN_PCT = 0.2;
    /** Gelombang serempak: >= 3 PC berbeda kena kejadian henti dalam satu menit. */
    const GELOMBANG_MIN_PC = 3;

    /**
     * Laporan video terputus untuk halaman Penyimpanan Video (Tahap 2 analisis terputus):
     * per tanggal (total, terputus, %, PC terbanyak, jejak penyebab), per PC, per jam, dan
     * gelombang serempak. Jumlah dari tblvideopacking; penyebab dari baris `terputus_*` di
     * kejadian_video.log (ditulis Video_packing_fcd::catat_terputus sejak 16 Des 2026, jadi
     * tanggal sebelumnya tanpa penyebab). Baca-saja.
     *
     * @return array|null NULL bila query gagal
     */
    public function laporan_terputus($hari = 14)
    {
        $hari = max(1, min(60, (int) $hari));
        $dari = date('Y-m-d', strtotime('-' . ($hari - 1) . ' day'));

        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $q_hari = $this->db->query(
            "SELECT DATE(mulai_at) AS tgl, SUM(status IN ('SELESAI','TERPUTUS')) AS total, SUM(status = 'TERPUTUS') AS putus
               FROM tblvideopacking WHERE mulai_at >= ? AND jenis = 'NORMAL' GROUP BY DATE(mulai_at)", [$dari]);
        $q_pc = $this->db->query(
            "SELECT DATE(mulai_at) AS tgl, COALESCE(NULLIF(nama_komputer, ''), '-') AS pc, COUNT(*) AS n, HOUR(mulai_at) AS jam
               FROM tblvideopacking WHERE mulai_at >= ? AND jenis = 'NORMAL' AND status = 'TERPUTUS'
              GROUP BY DATE(mulai_at), pc, HOUR(mulai_at)", [$dari]);
        $q_resi = $this->db->query(
            "SELECT DATE(v.mulai_at) AS tgl, v.noresi,
                    EXISTS (SELECT 1 FROM tblvideopacking s WHERE s.noresi = v.noresi AND s.jenis = 'NORMAL'
                            AND s.status = 'SELESAI' AND s.mulai_at > v.mulai_at) AS tersambung
               FROM tblvideopacking v WHERE v.mulai_at >= ? AND v.jenis = 'NORMAL' AND v.status = 'TERPUTUS'", [$dari]);
        $this->db->db_debug = $db_debug;

        if (!$q_hari || !$q_pc || !$q_resi) {
            return NULL;
        }

        $per_hari = [];
        foreach ($q_hari->result_array() as $r) {
            $per_hari[$r['tgl']] = ['total' => (int) $r['total'], 'putus' => (int) $r['putus']];
        }

        $pc_hari = [];   // tgl => pc => n
        $pc_total = [];
        $jam = array_fill(0, 24, 0);
        foreach ($q_pc->result_array() as $r) {
            $n = (int) $r['n'];
            $pc_hari[$r['tgl']][$r['pc']] = ($pc_hari[$r['tgl']][$r['pc']] ?? 0) + $n;
            $pc_total[$r['pc']] = ($pc_total[$r['pc']] ?? 0) + $n;
            $jam[(int) $r['jam']] += $n;
        }
        arsort($pc_total);

        $log = $this->baca_log_terputus($dari);

        // Dihentikan sebelum scan kedua tetapi TIDAK berstatus TERPUTUS (biasanya tercatat SELESAI),
        // supaya tidak terhitung dua kali dengan kolom Terputus.
        $resi_putus = [];
        $tanpa_pengganti = [];   // tgl => [noresi, ...]
        foreach ($q_resi->result_array() as $r) {
            $resi_putus[$r['tgl']][$r['noresi']] = TRUE;
            if (!(int) $r['tersambung']) {
                $tanpa_pengganti[$r['tgl']][] = $r['noresi'];
            }
        }

        // PC yang videonya terputus lebih dari sekali dalam 7 hari terakhir.
        $pc_berulang = [];
        $batas_minggu = date('Y-m-d', strtotime('-6 day'));
        foreach ($pc_hari as $tgl => $per_pc) {
            if ($tgl < $batas_minggu) {
                continue;
            }
            foreach ($per_pc as $pc => $n) {
                $pc_berulang[$pc] = ($pc_berulang[$pc] ?? 0) + $n;
            }
        }
        unset($pc_berulang['-']);
        $pc_berulang = array_filter($pc_berulang, function ($n) { return $n > 1; });
        arsort($pc_berulang);
        $dini_hari = [];
        $dini_daftar = [];
        $this->load->model('video_packing_fcd');
        $katalog_dini = Video_packing_fcd::katalog_diagnosis();
        foreach ($log['dihentikan'] as $tgl => $per_resi) {
            foreach ($per_resi as $resi => $e) {
                if (isset($resi_putus[$tgl][$resi])) {
                    continue;
                }
                $dini_hari[$tgl][$e['sebab']] = ($dini_hari[$tgl][$e['sebab']] ?? 0) + 1;
                $kode_dini = self::KODE_DIAGNOSIS_DINI[$e['sebab']] ?? 'tidak_diketahui';
                $e['solusi'] = $katalog_dini[$kode_dini][2];
                $e['status'] = $katalog_dini[$kode_dini][3];
                $dini_daftar[] = $e;
            }
        }
        usort($dini_daftar, function ($a, $b) { return strcmp($b['waktu'], $a['waktu']); });

        $tv_hari = [];
        $tv_pc = [];
        $tv_daftar = [];
        foreach ($log['tanpa_video'] as $tgl => $per_resi) {
            foreach ($per_resi as $e) {
                $tv_hari[$tgl][$e['pc']] = ($tv_hari[$tgl][$e['pc']] ?? 0) + 1;
                $tv_pc[$e['pc']] = ($tv_pc[$e['pc']] ?? 0) + 1;
                $tv_daftar[] = $e;
            }
        }
        arsort($tv_pc);
        usort($tv_daftar, function ($a, $b) { return strcmp($b['waktu'], $a['waktu']); });

        $baris = [];
        $sum_total = 0;
        $sum_putus = 0;
        for ($i = 0; $i < $hari; $i++) {
            $tgl = date('Y-m-d', strtotime('-' . $i . ' day'));
            $d = $per_hari[$tgl] ?? ['total' => 0, 'putus' => 0];
            $pct = $d['total'] > 0 ? round(100 * $d['putus'] / $d['total'], 2) : 0;
            $pc = $pc_hari[$tgl] ?? [];
            arsort($pc);
            $baris[] = [
                'tanggal'  => $tgl,
                'total'    => $d['total'],
                'putus'    => $d['putus'],
                'tanpa_pengganti'      => count($tanpa_pengganti[$tgl] ?? []),
                'tanpa_pengganti_resi' => array_slice($tanpa_pengganti[$tgl] ?? [], 0, 20),
                'pct'      => $pct,
                'lonjakan' => $d['putus'] >= self::LONJAKAN_MIN && $pct >= self::LONJAKAN_PCT,
                'pc'       => array_slice($pc, 0, 3, TRUE),
                'petunjuk' => $log['petunjuk'][$tgl] ?? [],
                'penyebab' => $log['penyebab'][$tgl] ?? [],
                'tanpa_video'    => array_sum($tv_hari[$tgl] ?? []),
                'tanpa_video_pc' => $tv_hari[$tgl] ?? [],
                'dini'     => array_sum($dini_hari[$tgl] ?? []),
                'dini_sebab' => $dini_hari[$tgl] ?? [],
            ];
            $sum_total += $d['total'];
            $sum_putus += $d['putus'];
        }

        return [
            'hari_jendela' => $hari,
            'total'        => $sum_total,
            'putus'        => $sum_putus,
            'pct'          => $sum_total > 0 ? round(100 * $sum_putus / $sum_total, 2) : 0,
            'hari'         => $baris,
            'per_pc'       => array_slice($pc_total, 0, 8, TRUE),
            'per_jam'      => $jam,
            'pc_berulang'  => $pc_berulang,
            'gelombang'    => $log['gelombang'],
            'diagnosis'    => $this->susun_diagnosis($log['diagnosis']),
            'tanpa_video'      => count($tv_daftar),
            'tanpa_video_pc'   => array_slice($tv_pc, 0, 8, TRUE),
            'tanpa_video_daftar' => array_slice($tv_daftar, 0, 30),
            'dini'         => count($dini_daftar),
            'dini_daftar'  => array_slice($dini_daftar, 0, 30),
            'log_dari'     => $log['log_dari'],
            'lonjakan_min' => self::LONJAKAN_MIN,
            'lonjakan_pct' => self::LONJAKAN_PCT,
        ];
    }

    /**
     * Baca ujung kejadian_video.log: baris `terputus_*` (penyebab + petunjuk per tanggal) dan
     * gelombang serempak (>= GELOMBANG_MIN_PC PC berbeda kena kejadian henti pada menit yang sama).
     */
    private function baca_log_terputus($dari)
    {
        $hasil = ['penyebab' => [], 'petunjuk' => [], 'gelombang' => [], 'dihentikan' => [], 'tanpa_video' => [], 'diagnosis' => [], 'log_dari' => NULL];
        $berkas = APPPATH . 'logs/kejadian_video.log';
        $f = is_file($berkas) ? @fopen($berkas, 'rb') : FALSE;
        if (!$f) {
            return $hasil;
        }
        $ukuran = filesize($berkas);
        if ($ukuran > self::BACA_LOG_BYTE) {
            fseek($f, -self::BACA_LOG_BYTE, SEEK_END);
            fgets($f); // buang baris yang terpotong
        }

        $henti = ['tab_ditutup', 'pindah_menu', 'kamera_ended', 'potongan_gagal', 'antrean_penuh', 'mati_tak_terduga', 'sesi_mati_browser', 'sesi_mati_tab'];
        $menit = []; // "tgl jam:mnt" => ['pc' => [..], 'jenis' => [..]]

        while (($l = fgets($f)) !== FALSE) {
            $tgl = substr($l, 0, 10);
            if ($hasil['log_dari'] === NULL && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
                $hasil['log_dari'] = $tgl;
            }
            if ($tgl < $dari) {
                continue;
            }
            $t = preg_split('/\s+/', trim($l));
            foreach ($t as $i => $kata) {
                if (!preg_match('/^dur=\d+s$/', $kata)) {
                    continue;
                }
                $j = $t[$i + 1] ?? '';
                // Rekaman dihentikan sebelum scan kedua: satu per resi per tanggal (kejadian pertama).
                $resi = $t[$i - 1] ?? '';
                $sebab_dini = $this->sebab_dihentikan($j, $l);
                if ($sebab_dini !== NULL && $resi !== '' && strncmp($resi, 'user=', 5) !== 0 && !isset($hasil['dihentikan'][$tgl][$resi])) {
                    $hasil['dihentikan'][$tgl][$resi] = [
                        'waktu' => $tgl . ' ' . substr($t[1] ?? '', 0, 5),
                        'pc'    => $t[2] ?? '-',
                        'resi'  => $resi,
                        'dtk'   => (int) substr($kata, 4),
                        'sebab' => $sebab_dini,
                    ];
                }
                // Resi tanpa satu pun potongan terekam (kamera beku): jejaknya video_tidak_terekam, atau
                // penutup_kosong seq=0 selama >=5 dtk (log sebelum peringatan video_tidak_terekam ada).
                $lama_kosong = NULL;
                if ($j === 'video_tidak_terekam' && preg_match('/lama=(\d+)s/', $l, $mm)) {
                    $lama_kosong = (int) $mm[1];
                } elseif ($j === 'penutup_kosong' && preg_match('/seq=0 lama=(\d+)s/', $l, $mm) && (int) $mm[1] >= 5) {
                    $lama_kosong = (int) $mm[1];
                }
                if ($lama_kosong !== NULL && $resi !== '' && strncmp($resi, 'user=', 5) !== 0 && !isset($hasil['tanpa_video'][$tgl][$resi])) {
                    $hasil['tanpa_video'][$tgl][$resi] = [
                        'waktu' => $tgl . ' ' . substr($t[1] ?? '', 0, 5), 'pc' => $t[2] ?? '-', 'resi' => $resi, 'dtk' => $lama_kosong,
                    ];
                }
                if (strncmp($j, 'terputus_', 9) === 0) {
                    $sebab = substr($j, 9);
                    $hasil['penyebab'][$tgl][$sebab] = ($hasil['penyebab'][$tgl][$sebab] ?? 0) + 1;
                    $pet = 'tidak_ada_jejak';
                    foreach ($t as $kk) {
                        if (strncmp($kk, 'petunjuk=', 9) === 0) {
                            $pet = substr($kk, 9);
                        }
                    }
                    $hasil['petunjuk'][$tgl][$pet] = ($hasil['petunjuk'][$tgl][$pet] ?? 0) + 1;

                    $dg = 'tidak_diketahui';
                    $bk = '';
                    foreach ($t as $kk) {
                        if (strncmp($kk, 'diagnosis=', 10) === 0) {
                            $dg = substr($kk, 10);
                        } elseif (strncmp($kk, 'bukti=', 6) === 0) {
                            $bk = substr($kk, 6);
                        }
                    }
                    if (strpos($l, ' diagnosis=') !== FALSE) {
                        $hasil['diagnosis'][] = [
                            'waktu' => $tgl . ' ' . substr($t[1] ?? '', 0, 5), 'pc' => $t[2] ?? '-', 'resi' => $resi,
                            'kode' => $dg, 'bukti' => $bk, 'penyebab' => $sebab,
                        ];
                    }
                } elseif (in_array($j, $henti, TRUE)) {
                    $kunci = $tgl . ' ' . substr($t[1] ?? '', 0, 5);
                    $menit[$kunci]['pc'][$t[2] ?? '-'] = TRUE;
                    $menit[$kunci]['jenis'][$j] = ($menit[$kunci]['jenis'][$j] ?? 0) + 1;
                }
                break;
            }
        }
        fclose($f);

        foreach ($menit as $kunci => $m) {
            if (count($m['pc']) >= self::GELOMBANG_MIN_PC) {
                arsort($m['jenis']);
                $hasil['gelombang'][] = ['waktu' => $kunci, 'pc' => count($m['pc']), 'jenis' => array_keys($m['jenis'])];
            }
        }
        usort($hasil['gelombang'], function ($a, $b) { return strcmp($b['waktu'], $a['waktu']); });
        $hasil['gelombang'] = array_slice($hasil['gelombang'], 0, 10);

        return $hasil;
    }

    /**
     * Rincian terputus yang sudah didiagnosis (baris log dengan diagnosis=): 30 terbaru lengkap dengan
     * sebab, penjelasan, solusi, dan status solusi dari Video_packing_fcd::katalog_diagnosis().
     */
    private function susun_diagnosis(array $daftar)
    {
        $this->load->model('video_packing_fcd');
        $katalog = Video_packing_fcd::katalog_diagnosis();

        usort($daftar, function ($a, $b) { return strcmp($b['waktu'], $a['waktu']); });
        $hitung = [];
        $baris  = [];
        foreach ($daftar as $d) {
            $k = isset($katalog[$d['kode']]) ? $d['kode'] : 'tidak_diketahui';
            $hitung[$k] = ($hitung[$k] ?? 0) + 1;
            if (count($baris) < 30) {
                $baris[] = $d + ['sebab' => $katalog[$k][0], 'penjelasan' => $katalog[$k][1], 'solusi' => $katalog[$k][2], 'status' => $katalog[$k][3]];
            }
        }
        arsort($hitung);
        $ringkas = [];
        foreach ($hitung as $k => $n) {
            $ringkas[] = ['kode' => $k, 'n' => $n, 'sebab' => $katalog[$k][0], 'penjelasan' => $katalog[$k][1], 'solusi' => $katalog[$k][2], 'status' => $katalog[$k][3]];
        }

        return ['ringkas' => $ringkas, 'daftar' => $baris];
    }

    /** Sebab yang ditampilkan bila kejadian log berarti rekaman dihentikan sebelum scan kedua; NULL bila bukan. */
    private function sebab_dihentikan($jenis, $baris)
    {
        switch ($jenis) {
            case 'pindah_menu_sengaja':
                return 'sengaja pindah menu';
            case 'pindah_menu':
                if (strpos($baris, 'keadaan=galat') !== FALSE) {
                    return 'halaman galat';
                }
                return strpos($baris, 'keadaan=muat') !== FALSE ? 'halaman macet memuat' : 'pindah menu';
            case 'tab_ditutup':
                return 'tab ditutup';
            case 'logout_saat_merekam':
                return 'logout';
            case 'mati_tak_terduga':
                return 'kamera/recorder mati';
        }

        return NULL;
    }

    private function pc_teratas(array $per_pc)
    {
        if (!$per_pc) {
            return '';
        }
        arsort($per_pc);
        $teks = [];
        foreach (array_slice($per_pc, 0, 3, TRUE) as $pc => $n) {
            $teks[] = $pc . ' (' . $n . ')';
        }

        return 'PC: ' . implode(', ', $teks) . '.';
    }

    /** Baris AKHIR terakhir dari log pemindahan SSD -> HDD. */
    private function pindah_terakhir()
    {
        $berkas = glob(FCPATH . 'logs/pindah_video/pindah_*.csv');
        if (!$berkas) {
            return NULL;
        }
        rsort($berkas);

        foreach (array_slice($berkas, 0, 2) as $b) {
            $akhir = NULL;
            $f = @fopen($b, 'rb');
            if (!$f) {
                continue;
            }
            while (($c = fgetcsv($f)) !== FALSE) {
                if (isset($c[2]) && $c[2] === 'AKHIR') {
                    $akhir = $c;
                }
            }
            fclose($f);

            if ($akhir !== NULL) {
                $json = [];
                if (preg_match('/\{.*\}/', (string) ($akhir[10] ?? ''), $m)) {
                    $json = json_decode($m[0], TRUE) ?: [];
                }

                return ['tanggal' => substr($akhir[0], 0, 10), 'hasil' => $akhir[3] ?? '',
                    'gagal' => (int) ($json['gagal'] ?? 0), 'konflik' => (int) ($json['konflik'] ?? 0)];
            }
        }

        return NULL;
    }
}
