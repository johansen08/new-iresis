<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Endpoint unggah rekaman video packing yang RINGAN (Tahap 1a optimasi webcam,
 * docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md).
 *
 * Dulu izin/unggah/catat-kejadian ada di Packer, jadi tiap potongan 2 detik menanggung
 * MY_Controller::__construct penuh (bootstrap migrasi, menu, mode arsip) dan lima model --
 * diukur ±41 ms per request, 97% dari waktu request izin. Controller ini hanya memeriksa
 * session lalu melepas kuncinya. Alamat lama (packer/upload-video-packing dst.) tetap
 * dipakai browser lewat routes.php, jadi PC yang belum F5 tidak terpengaruh.
 *
 * Sengaja TIDAK turun dari MY_Controller: tidak menjalankan bootstrap/menu dan tidak
 * mengalihkan ke database arsip (rekaman selalu ditulis ke produksi).
 */
class Video_unggah extends CI_Controller
{
    protected $data = [];

    /**
     * Batas jumlah bagian rekaman untuk satu resi.
     *
     * Bagian baru hanya lahir kalau tab packer mati di tengah packing, jadi dua
     * atau tiga sudah tidak wajar. Angka ini cuma pengaman supaya komputer yang
     * bermasalah tidak mengisi folder dengan ratusan potongan tanpa ada yang
     * menyadarinya.
     */
    const MAKS_BAGIAN_VIDEO = 20;

    /** Baris tblvideopacking diperbarui tiap sekian potongan (Tahap 1b); potongan penutup selalu. */
    const POTONGAN_PER_UPDATE_DB = 10;

    /**
     * Umur maksimum satu sesi rekaman di server (detik). Browser menghentikan rekaman
     * di 90 menit (MAKS_DURASI_DTK di packer_video.js); selisih 15 menit untuk antrean
     * unggah yang tertunda. Potongan dari sesi yang lebih tua ditolak -- pengaman kalau
     * ada recorder yatim di browser yang tidak pernah berhenti (24 Nov 2026: satu resi
     * menumpuk 29 GB dalam 16 jam).
     */
    const MAKS_UMUR_SESI_DTK = 6300;

    /**
     * Nilai mime_type rekaman yang boleh dicatat dari browser. Harus sejalan
     * dengan KANDIDAT_CODEC di assets/js/packer_video.js; nilai lain dicatat
     * sebagai 'video/webm' polos.
     */
    const MIME_VIDEO_BOLEH = [
        'video/webm',
        'video/webm;codecs=vp8',
        'video/webm;codecs=vp9',
        'video/webm;codecs=h264',
    ];

    /**
     * Role yang boleh mengunggah rekaman ulang (jenis=F) dari menu Fake Video
     * Packing. Harus sejalan dengan Fake_video_packing::ROLE_BOLEH dan hak akses
     * menu di MY_Controller::run_fake_video_packing_migration(): endpoint unggah
     * ini bisa dipanggil langsung, jadi penjagaan menu saja tidak cukup.
     */
    const ROLE_BOLEH_FAKE_VIDEO = [1, 2, 4];

    /**
     * Rekaman Buka Retur (menu Scan Retur (Webcam), jenis=R). Harus sejalan dengan
     * Scan_retur_webcam::ROLE_BOLEH. Batas di bawah ini pengaman rekaman tersangkut
     * (docs/RANCANGAN_SCAN_RETUR_WEBCAM.md §2.3): umur sesi 20 menit (browser berhenti di 15),
     * ukuran 250 MB, dan rekaman praktis kosong (< 30 KB) dibuang supaya hak rekamnya kembali.
     */
    const ROLE_BOLEH_RETUR_VIDEO     = [1, 2, 6];
    const MAKS_UMUR_SESI_RETUR_DTK   = 1200;
    const MAKS_UKURAN_RETUR_BYTE     = 262144000;
    const MIN_UKURAN_RETUR_VALID     = 30720;

    public function __construct()
    {
        parent::__construct();

        if (!$this->session->userdata('user')) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/json');
            echo json_encode(['status' => 401, 'message' => 'Session expired. Please login again.']);
            exit;
        }

        $this->data['user']    = $this->session->userdata('user');
        $this->data['nama_pk'] = $this->session->userdata('nama_pk');

        // Semua endpoint di sini hanya MEMBACA session: lepas kuncinya sekarang supaya
        // scan packer dari browser yang sama tidak antre di belakang unggahan.
        $this->lepas_kunci_session();

        $this->load->model('video_packing_fcd');

        $this->load->helper('waktu_packer');
        waktu_packer_pasang($this, ['upload_video_packing', 'izin_unggah_video', 'catat_kejadian_video']);
    }

    private function lepas_kunci_session()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /** Versi packer_video.js yang disajikan sekarang; sama dengan ?v= di main.php (Tahap 2d). */
    private function versi_js_perekam()
    {
        return (string) (@filemtime(FCPATH . 'assets/js/packer_video.js') ?: '');
    }

    /** Model packer dimuat hanya bila perlu (jalur Fake Video Packing). */
    private function muat_packer_fcd()
    {
        $this->load->model('packer_fcd');

        return $this->packer_fcd;
    }

    /** Jawaban JSON; sama dengan MY_Controller::make_ajax_response (selalu HTTP 200, status di badan). */
    private function make_ajax_response($status_code, $message, $data = [])
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/json');

        $response = ['code' => $status_code, 'message' => $message];
        if (!empty($data)) {
            $response['data'] = $data;
        }

        echo json_encode($response);
        exit();
    }

    /**
     * Terima potongan rekaman video packing dari browser packer.
     *
     * Rekaman dikirim bertahap (MediaRecorder timeslice) alih-alih sekali kirim
     * di akhir, karena dua hal: batas upload_max_filesize/post_max_size bawaan
     * XAMPP cuma 2M/8M -- satu video utuh pasti ditolak -- dan kalau tab packer
     * ketutup di tengah packing, bagian yang sudah naik tetap tersimpan dan
     * tetap bisa diputar.
     *
     * Potongan WebM dari MediaRecorder valid kalau digabung berurutan apa
     * adanya (potongan pertama membawa header), jadi cukup di-append.
     */
    /**
     * Izin unggah satu potongan video (antrean lintas-PC).
     *
     * Semua PC packer mengirim potongan tiap 2 detik ke satu server, jadi
     * beberapa PC yang merekam bersamaan membuat kartu jaringan server penuh --
     * dan scan ikut tersendat. Sebelum mengirim, browser minta izin di sini.
     * Hanya SLOT_UNGGAH_BAWAAN unggahan (bisa diubah lewat `unggah_slot_maks`
     * di secrets.php) yang boleh berjalan sekaligus; yang lain disuruh menunggu
     * sebentar lalu bertanya lagi. Izin berupa sewa bertenggat, jadi PC yang
     * mati di tengah unggahan tidak menahan slot selamanya.
     *
     * Gagal-buka: kalau berkas slot tidak bisa dipakai, izin selalu diberikan.
     * Antrean ini pengatur lalu lintas, bukan syarat merekam.
     */
    const SLOT_UNGGAH_BAWAAN = 3;
    const SEWA_SLOT_DETIK    = 8;

    public function izin_unggah_video()
    {
        $this->lepas_kunci_session();

        $maks = max(1, (int) iresis_secret('unggah_slot_maks', self::SLOT_UNGGAH_BAWAAN));

        $diberi = $this->ubah_slot_unggah(function (array $slot) use ($maks, &$token) {
            if (count($slot) >= $maks) {
                return $slot;
            }

            $token        = bin2hex(random_bytes(6));
            $slot[$token] = time() + self::SEWA_SLOT_DETIK;

            return $slot;
        });

        if ($diberi === FALSE || !empty($token)) {
            $this->make_ajax_response(200, 'ok', ['izin' => TRUE, 'token' => (string) $token]);
        }

        // Jeda acak supaya PC yang ditolak bersamaan tidak bertanya serempak lagi.
        $this->make_ajax_response(200, 'antre', ['izin' => FALSE, 'tunggu_ms' => mt_rand(250, 700)]);
    }

    /**
     * Baca-ubah-tulis daftar slot unggah di bawah kunci berkas.
     *
     * @param callable $ubah Menerima [token => tenggat] yang sudah dibersihkan
     *                       dari sewa kedaluwarsa, mengembalikan daftar baru.
     * @return bool FALSE kalau berkasnya tidak bisa dipakai.
     */
    private function ubah_slot_unggah(callable $ubah)
    {
        $fp = @fopen(APPPATH . 'cache/slot_unggah_video.json', 'c+');
        if (!$fp) {
            return FALSE;
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            return FALSE;
        }

        $slot = json_decode((string) stream_get_contents($fp), TRUE);
        $slot = is_array($slot) ? $slot : [];
        $kini = time();

        foreach ($slot as $token => $tenggat) {
            if ($tenggat < $kini) {
                unset($slot[$token]);
            }
        }

        $baru = $ubah($slot);

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($baru));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return TRUE;
    }

    /**
     * Satu baris log per rekaman yang selesai: PC mana, kamera memberi apa,
     * fps yang terukur, encoder GPU atau CPU. Dipakai untuk menelusuri PC yang
     * tidak mencapai 1080p 30 fps. Berkas: application/logs/kamera_pc.log.
     * Gagal menulis log tidak boleh mengganggu unggahan.
     */
    private function catat_kamera_pc($noresi, $durasi, $kamera)
    {
        $kamera = preg_replace('/[^A-Za-z0-9 =x\/._?-]/', '', substr($kamera, 0, 160));
        if ($kamera === '') {
            return;
        }

        $pc = isset($this->data['nama_pk']) ? $this->data['nama_pk'] : '-';

        @file_put_contents(
            APPPATH . 'logs/kamera_pc.log',
            date('Y-m-d H:i:s') . ' ' . $pc . ' ' . $noresi . ' dur=' . (int) $durasi . 's ' . $kamera . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * Catat kejadian yang menghentikan rekaman di tengah jalan (kamera
     * terputus, recorder error, potongan gagal terkirim, tab ditutup/pindah
     * menu saat merekam). Dikirim browser lewat sendBeacon/fetch; sebelumnya
     * kejadian ini hanya muncul sebagai popup di PC packer sehingga penyebab
     * video terpotong tidak bisa ditelusuri. Berkas:
     * application/logs/kejadian_video.log. Gagal menulis log tidak boleh
     * mengganggu apa pun.
     */
    public function catat_kejadian_video()
    {
        $this->lepas_kunci_session();

        $bersih = function ($teks, $maks) {
            return preg_replace('/[^A-Za-z0-9 =x:\/._,()\-]/', '', substr((string) $teks, 0, $maks));
        };

        $jenis  = $bersih($this->input->post('jenis'), 30);
        $noresi = $bersih($this->input->post('noresi'), 100);
        // Kejadian lag/jogging (lag_rekaman, lag_ringkas, lag_scan) punya detail lebih panjang dan
        // ditulis ke berkasnya sendiri supaya tidak tenggelam di log kejadian video.
        $kejadian_lag = (strpos($jenis, 'lag_') === 0);
        $detail = $bersih($this->input->post('detail'), $kejadian_lag ? 450 : 200);
        $durasi = (int) $this->input->post('durasi');

        if ($jenis !== '') {
            $this->tulis_log_kejadian($noresi, $durasi, $jenis, $detail, $kejadian_lag ? 'lag_rekaman.log' : 'kejadian_video.log');
        }

        // Halaman perekam mati dan semua potongannya sudah terkirim (sisa=0): tutup sekarang juga.
        // Masih ada sisa atau tidak pasti: biarkan, potongan susulan masih harus disambung.
        if (in_array($jenis, ['sesi_mati_tab', 'sesi_mati_browser', 'sesi_mati_dibuang'], TRUE)
            && preg_match('/^sesi=([A-Za-z0-9]{10,40}) sisa=0 /', $detail, $m)) {
            $this->video_packing_fcd->tutup_sesi_mati($m[1], $noresi, (string) $this->input->ip_address());
        }

        $this->make_ajax_response(200, 'ok');
    }

    /**
     * Satu baris di application/logs/kejadian_video.log:
     *   tanggal jam PC user=ID resi dur=Ns jenis detail ip=ALAMAT
     * IP ditaruh paling belakang supaya kolom-kolom lama tetap di tempatnya.
     * Dipanggil juga oleh server sendiri (potongan_duplikat, potongan_tertunda).
     * Gagal menulis log tidak boleh mengganggu unggahan.
     */
    private function tulis_log_kejadian($noresi, $durasi, $jenis, $detail, $berkas = 'kejadian_video.log')
    {
        $pc   = isset($this->data['nama_pk']) ? $this->data['nama_pk'] : '-';
        $user = isset($this->data['user']['id_user']) ? (int) $this->data['user']['id_user'] : 0;
        $ip   = preg_replace('/[^0-9a-fA-F:.]/', '', (string) $this->input->ip_address());

        @file_put_contents(
            APPPATH . 'logs/' . $berkas,
            date('Y-m-d H:i:s') . ' ' . $pc . ' user=' . $user . ' ' . $noresi
                . ' dur=' . (int) $durasi . 's ' . $jenis . ' ' . $detail . ' ip=' . $ip . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    public function upload_video_packing()
    {
        // Hanya membaca session (user sudah di $this->data); kunci dilepas supaya
        // scan packer tidak antre di belakang penulisan potongan video.
        $this->lepas_kunci_session();

        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $kode_sesi = (string) $this->input->post('kode_sesi');
        $noresi    = trim((string) $this->input->post('noresi'));
        $seq       = (int) $this->input->post('seq');

        // Rekaman ulang dari menu Fake Video Packing: berkasnya bernama
        // <noresi>-F.webm dan tidak pernah menyentuh rekaman packing asli.
        $fake = ((string) $this->input->post('jenis') === 'F');
        if ($fake && (empty($this->data['user']['hakakses'])
            || !in_array((int) $this->data['user']['hakakses'], self::ROLE_BOLEH_FAKE_VIDEO, TRUE))) {
            $this->make_ajax_response(403, 'Role Anda tidak boleh merekam di menu Fake Video Packing.');
        }
        if ($fake && !$this->video_packing_fcd->punya_kolom_jenis()) {
            // Tanpa kolom jenis rekaman ulang akan tercatat sebagai rekaman asli.
            $this->make_ajax_response(500, 'Struktur tabel video belum diperbarui. Laporkan ke IT.');
        }
        // Rekaman Buka Retur: berkas <noresi>-R.webm, jenis RETUR. Tidak menyentuh rekaman packing.
        $retur = ((string) $this->input->post('jenis') === 'R');
        if ($retur && (empty($this->data['user']['hakakses'])
            || !in_array((int) $this->data['user']['hakakses'], self::ROLE_BOLEH_RETUR_VIDEO, TRUE))) {
            $this->make_ajax_response(403, 'Role Anda tidak boleh merekam di menu Scan Retur (Webcam).');
        }
        if ($retur && !$this->video_packing_fcd->punya_jenis_retur()) {
            $this->make_ajax_response(500, 'Struktur tabel video belum diperbarui. Laporkan ke IT.');
        }
        // Rekaman retur memakai folder sendiri (C:/video-retur-cepat/ lalu D:/video-retur/), terpisah dari video packing.
        // Sesi yang jenisnya tidak cocok dengan klaim klien ditolak lebih bawah, sebelum ada yang ditulis.
        $this->video_packing_fcd->profil_retur($retur);
        $terakhir  = (int) $this->input->post('terakhir') === 1;
        $durasi    = (int) $this->input->post('durasi');

        // Codec yang dipilih browser (lihat KANDIDAT_CODEC di packer_video.js),
        // hanya untuk dicatat. Daftar putih, karena nilainya ikut tersimpan dan
        // dikirim balik sebagai Content-Type saat CS memutar videonya.
        $mime = strtolower(trim((string) $this->input->post('mime')));
        if (!in_array($mime, self::MIME_VIDEO_BOLEH, TRUE)) {
            $mime = 'video/webm';
        }

        // Kode sesi ikut jadi nama berkas, jadi harus dikunci ketat supaya tidak
        // bisa dipakai keluar dari folder upload.
        if (!preg_match('/^[A-Za-z0-9]{10,40}$/', $kode_sesi)) {
            $this->make_ajax_response(400, 'Kode sesi rekaman tidak valid.');
        }

        if ($noresi === '') {
            $this->make_ajax_response(400, 'Nomor resi tidak boleh kosong.');
        }

        if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
            $kode_error = isset($_FILES['chunk']) ? $_FILES['chunk']['error'] : 'tidak ada berkas';
            $this->make_ajax_response(400, 'Potongan video gagal diterima (' . $kode_error . ').');
        }

        // Satu sesi, satu penulis: kirim ulang atau potongan paralel dari sesi yang
        // sama tidak boleh saling menimpa status urutan dan berkas. Dilepas di
        // akhir request, atau otomatis saat koneksi ditutup kalau keluar lebih awal.
        if (!$this->video_packing_fcd->kunci_sesi($kode_sesi)) {
            $this->make_ajax_response(500, 'Server masih menyimpan potongan sebelumnya, coba lagi.');
        }

        waktu_packer_fase('kunci');
        $sesi = $this->video_packing_fcd->get_by_kode_sesi($kode_sesi);
        waktu_packer_fase('sesi');

        // Nisan dari batalkan_video_packing(): potongan yang masih di jalan saat
        // pembatalan tidak boleh menghidupkan lagi berkas yang sudah dihapus.
        if ($sesi && $sesi->status === 'DIBATALKAN') {
            $this->video_packing_fcd->hapus_spool($kode_sesi);
            $this->make_ajax_response(200, 'Rekaman sudah dibatalkan, potongan diabaikan.');
        }

        // Sesi yang sudah lengkap tidak menerima apa pun lagi: potongan penutup
        // yang dikirim ulang (jawaban hilang padahal sudah tersimpan) tidak boleh
        // disambung untuk kedua kalinya ke berkas yang sudah final.
        if ($sesi && $sesi->status === 'SELESAI') {
            $this->make_ajax_response(201, SUCCESS_SAVE_DATA, [
                'kode_sesi' => $kode_sesi,
                'seq'       => $seq,
                'ukuran'    => (int) $sesi->ukuran_byte,
                'selesai'   => TRUE,
                'hasil'     => 'duplikat',
                'js_versi'  => $this->versi_js_perekam(),
            ]);
        }

        // Rekaman retur: sesi tidak boleh diteruskan oleh klien yang mengaku jenis lain, dan sebaliknya.
        $sesi_retur = ($sesi && isset($sesi->jenis) && $sesi->jenis === Video_packing_fcd::JENIS_RETUR);
        if ($sesi && $retur !== $sesi_retur) {
            $this->make_ajax_response(409, 'Jenis rekaman tidak cocok dengan sesi ini.');
        }

        // Pengaman recorder yatim: sesi yang sudah lewat batas umur tidak menerima potongan lagi.
        $batas_umur = $sesi_retur ? self::MAKS_UMUR_SESI_RETUR_DTK : self::MAKS_UMUR_SESI_DTK;
        if ($sesi && !empty($sesi->mulai_at) && strtotime($sesi->mulai_at) < time() - $batas_umur) {
            if ($sesi->status === 'MEREKAM') {
                $this->db->update('tblvideopacking', ['status' => 'TERPUTUS'], [
                    'id_videopacking' => (int) $sesi->id_videopacking,
                    'status'          => 'MEREKAM'
                ]);
                if ($this->db->affected_rows() > 0) {
                    $this->video_packing_fcd->catat_terputus($sesi, 'batas_umur',
                        'umur=' . round((time() - strtotime($sesi->mulai_at)) / 60) . 'mnt seq=' . $seq,
                        $this->input->ip_address());
                }
            }
            $this->make_ajax_response(200, 'Rekaman melewati batas durasi, potongan diabaikan.');
        }

        // Sesi yang sempat ditutup cron (TERPUTUS karena lama tanpa potongan) dibuka kembali kalau
        // potongan susulan tiba SEBELUM difinalisasi: UPDATE tunggal, kalah-menang dengan
        // klaim_finalisasi() ditentukan database. Sudah difinalisasi = berkas tidak boleh disambung lagi.
        if ($sesi && !$sesi_retur && $sesi->status === 'TERPUTUS') {
            $this->db->update('tblvideopacking', ['status' => 'MEREKAM', 'selesai_at' => NULL], [
                'id_videopacking' => (int) $sesi->id_videopacking,
                'status'          => 'TERPUTUS',
                'finalisasi'      => 'BELUM',
                'berkas_dihapus'  => 0,
            ]);
            if ($this->db->affected_rows() > 0) {
                $sesi->status = 'MEREKAM';
                $this->tulis_log_kejadian($noresi, $durasi, 'rekaman_dibuka_kembali', 'potongan susulan seq=' . $seq);
            } else {
                $this->tulis_log_kejadian($noresi, $durasi, 'potongan_ditolak_tertutup', 'sudah difinalisasi seq=' . $seq);
                $this->make_ajax_response(200, 'Rekaman sudah ditutup, potongan diabaikan.');
            }
        }

        // Rekaman retur: batas ukuran berkas (pengaman tersangkut). Dicek sebelum potongan ditulis.
        if ($sesi_retur && $sesi->status === 'MEREKAM' && !empty($sesi->path_simpan)
            && is_file($sesi->path_simpan) && @filesize($sesi->path_simpan) > self::MAKS_UKURAN_RETUR_BYTE) {
            $this->db->update('tblvideopacking', ['status' => 'TERPUTUS', 'selesai_at' => date('Y-m-d H:i:s')], [
                'id_videopacking' => (int) $sesi->id_videopacking,
                'status'          => 'MEREKAM'
            ]);
            $this->tulis_log_kejadian($noresi, $durasi, 'retur_batas_ukuran', 'melewati ' . self::MAKS_UKURAN_RETUR_BYTE . ' byte');
            $this->make_ajax_response(200, 'Rekaman melewati batas ukuran, potongan diabaikan.');
        }

        if ($sesi) {
            // Sesi yang sudah berjalan: nama dan folder berkasnya sudah
            // ditetapkan di potongan pertama, jangan dihitung ulang.
            $nama   = $sesi->nama_file;
            $folder = (string) $sesi->folder;
            $bagian = isset($sesi->bagian) ? (int) $sesi->bagian : 1;
        } elseif ($retur) {
            // Rekaman Buka Retur baru. Penjaga di sisi server (bukan hanya di halaman): permintaan unggah
            // yang dirakit di luar halaman pun harus mengikuti aturan hak rekam.
            if ($this->db->where('noresi', $noresi)->count_all_results('tblprintresi') < 1) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' tidak ditemukan.');
            }
            $sudah_terima = $this->db->query(
                'SELECT 1 FROM tblresiretur WHERE noresi = ? AND (is_komplain = 0 OR is_komplain IS NULL) LIMIT 1',
                [$noresi]
            )->row();
            if (!$sudah_terima) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' belum discan Terima Retur, tidak bisa direkam.');
            }

            // Hak rekam: MEREKAM/SELESAI/TERPUTUS sudah memakainya, kecuali ada Buka Kunci Rekam yang lebih baru.
            $hak = $this->video_packing_fcd->status_rekam_retur($noresi);
            if (!$hak['boleh']) {
                $this->make_ajax_response(409, 'Resi ' . $noresi . ' sudah direkam (hak rekam habis).');
            }
            // Satu rekaman aktif per user (cegah dua tab/PC memakai akun yang sama).
            if ($this->video_packing_fcd->rekaman_retur_aktif_user($this->data['user']['id_user'], $noresi)) {
                $this->make_ajax_response(409, 'Anda masih merekam resi lain. Selesaikan dulu.');
            }

            $bagian = $this->video_packing_fcd->urutan_retur_berikutnya($noresi);
            $nama   = $this->video_packing_fcd->nama_file_retur($noresi, $bagian);
            $folder = '';
            if ($nama === '') {
                $this->make_ajax_response(400, 'Nomor resi tidak bisa dipakai sebagai nama berkas.');
            }
            while ($bagian <= self::MAKS_BAGIAN_VIDEO
                && ($this->video_packing_fcd->nama_dipakai_resi_lain($noresi, $nama)
                    || $this->video_packing_fcd->cari_berkas($nama) !== '')) {
                $bagian++;
                $nama = $this->video_packing_fcd->nama_file_retur($noresi, $bagian);
            }
            if ($bagian > self::MAKS_BAGIAN_VIDEO) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' sudah punya terlalu banyak rekaman retur. Laporkan ke IT.');
            }
        } elseif ($fake) {
            // Rekaman ulang. Resinya harus ada dan memang sudah pernah di-packing;
            // di luar itu menu ini tidak punya urusan -- resi yang belum
            // di-packing harus lewat Scan Resi Packer (Webcam).
            if ($this->db->where('noresi', $noresi)->count_all_results('tblprintresi') < 1
                || !$this->muat_packer_fcd()->info_packing($noresi)) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' belum pernah di-packing, tidak bisa direkam ulang.');
            }

            // Urutan -F, -F2, -F3, ... Rekaman ulang sebelumnya tidak boleh
            // tertimpa, jadi nomor dilewati kalau namanya sudah dipegang resi
            // lain (resi bernama "X-F") atau berkasnya sudah ada di disk.
            $bagian = $this->video_packing_fcd->urutan_fake_berikutnya($noresi);
            $nama   = $this->video_packing_fcd->nama_file_fake($noresi, $bagian);
            $folder = '';

            if ($nama === '') {
                $this->make_ajax_response(400, 'Nomor resi tidak bisa dipakai sebagai nama berkas.');
            }

            while ($bagian <= self::MAKS_BAGIAN_VIDEO
                && ($this->video_packing_fcd->nama_dipakai_resi_lain($noresi, $nama)
                    || $this->video_packing_fcd->cari_berkas($nama) !== '')) {
                $bagian++;
                $nama = $this->video_packing_fcd->nama_file_fake($noresi, $bagian);
            }

            if ($bagian > self::MAKS_BAGIAN_VIDEO) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' sudah punya '
                    . self::MAKS_BAGIAN_VIDEO . ' rekaman ulang. Laporkan ke IT.');
            }
        } else {
            // Nama berkas mengikuti nomor resinya, bukan kode sesi, dan semuanya
            // rata di satu folder -- CS bisa menemukan videonya lewat nama
            // berkas saja.
            //
            // Bagian 2 dan seterusnya lahir kalau tab packer mati di tengah
            // packing lalu rekamannya dilanjutkan. Berkas WebM dari dua sesi
            // MediaRecorder tidak bisa disambung jadi satu, dan potongan
            // lanjutannya tetap bukti yang dibutuhkan -- jadi disimpan
            // berdampingan dengan nama yang mirip, bukan saling menimpa.
            $this->config->load('rekam_berulang');
            $berulang = in_array((string) $noresi, $this->config->item('resi_rekam_berulang'), TRUE);
            $maks_bagian = $berulang
                ? (int) $this->config->item('maks_bagian_rekam_berulang')
                : self::MAKS_BAGIAN_VIDEO;

            // Resi rekam berulang direkam beberapa PC sekaligus. Tanpa kunci, dua sesi
            // yang mulai bersamaan mendapat nomor bagian yang sama dan saling menimpa
            // berkas. Kunci dipegang sampai barisnya tercatat (lepas di bawah, atau
            // otomatis saat koneksi ditutup kalau request berhenti lebih awal).
            if ($berulang) {
                $kunci_nama = 'resi_' . md5((string) $noresi);
                if (!$this->video_packing_fcd->kunci_sesi($kunci_nama)) {
                    $this->make_ajax_response(500, 'Server masih menyiapkan rekaman PC lain, coba lagi.');
                }
            }

            $bagian = $this->video_packing_fcd->bagian_berikutnya($noresi);
            $nama   = $this->video_packing_fcd->nama_file_untuk($noresi, $bagian);
            $folder = '';

            if ($nama === '') {
                $this->make_ajax_response(400, 'Nomor resi tidak bisa dipakai sebagai nama berkas.');
            }

            // Nomor bagian dilewati kalau namanya sudah dipegang resi lain --
            // lihat nama_dipakai_resi_lain(). Lebih baik ada lompatan nomor
            // daripada satu video menimpa video resi lain.
            while ($bagian <= $maks_bagian
                && ($this->video_packing_fcd->nama_dipakai_resi_lain($noresi, $nama)
                    || ($berulang && $this->video_packing_fcd->cari_berkas($nama) !== ''))) {
                $bagian++;
                $nama = $this->video_packing_fcd->nama_file_untuk($noresi, $bagian);
            }

            if ($bagian > $maks_bagian) {
                $this->make_ajax_response(400, 'Resi ' . $noresi . ' sudah punya '
                    . $maks_bagian . ' bagian rekaman. Laporkan ke IT.');
            }
        }

        // Sesi yang sudah punya catatan lokasi tetap di sana walau potongan pertama
        // belum jadi berkas (potongan datang tidak urut).
        $sub  = ($folder === '' ? '' : $folder . '/') . $nama;
        $path = ($sesi && !empty($sesi->path_simpan) && $this->video_packing_fcd->cari_berkas($sub) === ''
            && is_dir(dirname($sesi->path_simpan)))
            ? $sesi->path_simpan
            : $this->video_packing_fcd->path_tulis($sub);

        // Potongan disambung menurut nomor urut (seq), bukan menurut urutan tiba:
        // yang sudah pernah masuk dibuang, yang datang lebih awal menunggu
        // gilirannya di spool. Lihat Video_packing_fcd::terapkan_potongan().
        $hasil = $this->video_packing_fcd->terapkan_potongan(
            $path, $kode_sesi, $seq, $_FILES['chunk']['tmp_name'], $terakhir, $durasi, (bool) $sesi
        );
        $tulis_ok = ($hasil['hasil'] !== 'gagal');
        waktu_packer_fase('tulis');

        if ($hasil['hasil'] === 'duplikat' || $hasil['hasil'] === 'ditunda') {
            $this->tulis_log_kejadian($noresi, $durasi, $hasil['hasil'] === 'duplikat' ? 'potongan_duplikat' : 'potongan_tertunda',
                'seq=' . $seq . ' berikut=' . $hasil['berikut']);
        }

        // Slot dikembalikan begitu berkas selesai ditulis, tanpa menunggu
        // sisa pekerjaan basis data; kalau terlewat, sewanya habis sendiri.
        $slot_token = (string) $this->input->post('slot');
        if ($slot_token !== '') {
            $this->ubah_slot_unggah(function (array $slot) use ($slot_token) {
                unset($slot[$slot_token]);
                return $slot;
            });
        }

        waktu_packer_fase('slot');
        if (!$tulis_ok) {
            $this->make_ajax_response(500, 'Gagal menulis berkas video ke server.');
        }

        if ($terakhir && $hasil['hasil'] !== 'duplikat') {
            $this->catat_kamera_pc($noresi, $durasi, (string) $this->input->post('kamera'));
        }

        // Sesi dianggap SELESAI hanya kalau semua potongan sampai penutup sudah
        // tersambung -- bukan sekadar karena potongan penutup tiba.
        $selesai = $hasil['selesai'];
        $now     = date('Y-m-d H:i:s');

        if (!$sesi) {
            // Packing yang selesai sebelum potongan periodik pertama sempat
            // keluar (kurang dari satu jeda chunk) cuma mengirim satu potongan,
            // dan potongan itu sekaligus penutup sesi -- jadi status finalnya
            // harus ikut diputuskan di sini, bukan cuma di cabang update.
            $baris_sesi = [
                'noresi'        => $noresi,
                'kode_sesi'     => $kode_sesi,
                'nama_file'     => $nama,
                'folder'        => $folder,
                'bagian'        => $bagian,
                'mime_type'     => $mime,
                'status'        => $selesai ? 'SELESAI' : 'MEREKAM',
                'durasi_detik'  => $selesai && $hasil['durasi'] > 0 ? $hasil['durasi'] : 0,
                'ukuran_byte'   => (int) @filesize($path),
                'id_user'       => $this->data['user']['id_user'],
                'nama_komputer' => isset($this->data['nama_pk']) ? $this->data['nama_pk'] : null,
                'mulai_at'      => $now,
                'selesai_at'    => $selesai ? $now : null,
            ];

            // Kolom jenis baru ada setelah migrasi bootstrap; baris tanpa kolom
            // ini (database yang belum bermigrasi) tetap tersimpan sebagai NORMAL.
            if ($fake && $this->video_packing_fcd->punya_kolom_jenis()) {
                $baris_sesi['jenis'] = Video_packing_fcd::JENIS_FAKE;
            }
            if ($retur) {
                $baris_sesi['jenis'] = Video_packing_fcd::JENIS_RETUR;
            }

            if ($this->video_packing_fcd->punya_kolom_path()) {
                $baris_sesi['path_simpan'] = $path;
            }

            $this->video_packing_fcd->mulai_sesi($baris_sesi);

            if (isset($kunci_nama)) {
                $this->video_packing_fcd->lepas_kunci_sesi($kunci_nama);
            }
        } else {
            // Tahap 1b: baris tabel TIDAK diperbarui di setiap potongan. Tiap UPDATE adalah
            // commit + fsync di disk yang juga menerima tulisan video; uji 9 Des 2026 mengukur
            // fase ini p50 6 ms tetapi p95 622 ms (maks 1,1 dtk) -- ekor lambat unggahan. Progres
            // per potongan sudah ada di status.json (spool); baris cukup diperbarui tiap
            // POTONGAN_PER_UPDATE_DB potongan dan di potongan penutup. Cron finalisasi menulis
            // ulang ukuran dan durasi sebenarnya (ffprobe) begitu rekaman SELESAI/TERPUTUS, jadi
            // selisih sementara pada baris MEREKAM paling banyak POTONGAN_PER_UPDATE_DB x 2 dtk.
            if ($selesai || $seq % self::POTONGAN_PER_UPDATE_DB === 0) {
                $update = ['ukuran_byte' => (int) @filesize($path)];

                if ($hasil['durasi'] > 0) {
                    $update['durasi_detik'] = $hasil['durasi'];
                }

                if ($selesai) {
                    $update['status']     = 'SELESAI';
                    $update['selesai_at'] = $now;
                }

                $this->video_packing_fcd->update_sesi($kode_sesi, $update);
            }
        }

        waktu_packer_fase('db');
        // Sesi lengkap: status urutan dan sisa spool tidak diperlukan lagi.
        if ($selesai) {
            $this->video_packing_fcd->hapus_spool($kode_sesi);
        }

        // Rekaman retur yang praktis kosong (kamera macet diam-diam) dibuang otomatis: berkas dihapus,
        // baris jadi nisan DIBATALKAN, sehingga hak rekam resinya kembali. Bukan aksi petugas.
        if ($selesai && ($retur || $sesi_retur) && (int) @filesize($path) < self::MIN_UKURAN_RETUR_VALID) {
            $baris = $this->video_packing_fcd->get_by_kode_sesi($kode_sesi);
            if ($baris) {
                $this->video_packing_fcd->hapus_berkas($baris);
                $this->video_packing_fcd->update_sesi($kode_sesi, [
                    'status' => 'DIBATALKAN', 'ukuran_byte' => 0, 'selesai_at' => date('Y-m-d H:i:s'),
                ]);
                $this->tulis_log_kejadian($noresi, $durasi, 'retur_rekaman_kosong', 'dibuang otomatis, hak rekam kembali');
                $this->video_packing_fcd->lepas_kunci_sesi($kode_sesi);
                $this->make_ajax_response(201, SUCCESS_SAVE_DATA, [
                    'kode_sesi' => $kode_sesi, 'seq' => $seq, 'ukuran' => 0, 'selesai' => TRUE,
                    'hasil' => 'kosong_dibuang', 'js_versi' => $this->versi_js_perekam(),
                ]);
            }
        }

        $this->video_packing_fcd->lepas_kunci_sesi($kode_sesi);
        waktu_packer_fase('akhir');

        $this->make_ajax_response(201, SUCCESS_SAVE_DATA, [
            'kode_sesi' => $kode_sesi,
            'seq'       => $seq,
            'ukuran'    => (int) @filesize($path),
            'selesai'   => $selesai,
            'hasil'     => $hasil['hasil'],
            'berikut'   => $hasil['berikut'],
            'js_versi'  => $this->versi_js_perekam(),
        ]);
    }
}
