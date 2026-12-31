<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Fake Video Packing (menu TIM CS).
 *
 * Untuk resi yang SUDAH selesai di-packing lewat Scan Resi Packer (Webcam)
 * tetapi videonya hilang (mis. terhapus tanpa sengaja): packing-nya diperagakan
 * ulang di depan kamera dan hasilnya disimpan sebagai berkas
 * "<noresi>-F.webm" (lalu -F2, -F3 kalau direkam ulang lagi).
 *
 * Alurnya sama dengan Scan Resi Packer (Webcam) -- scan pertama membuka
 * rekaman, scan kedua menutupnya -- dengan tiga perbedaan yang disengaja:
 *   1. Resi harus SUDAH pernah di-packing. Resi yang belum di-packing ditolak
 *      dan diarahkan ke menu packing biasa.
 *   2. TIDAK ADA tulisan ke tblpacking, tblresiambilbarang, KPI, monitoring
 *      packer, atau tabel apa pun selain tblvideopacking (lewat
 *      Packer::upload_video_packing dengan jenis=F). Data packing yang sudah
 *      ada tidak berubah sedikit pun.
 *   3. Siklus scan disimpan di kunci session sendiri (fake_video_scan), jadi
 *      tidak mengganggu siklus Scan Resi Packer (Webcam) milik user yang sama.
 *
 * SENGAJA tidak berbagi method dengan Packer (lihat catatan di
 * Packer::scan_packer_webcam): menu packing yang berjalan tidak boleh ikut
 * berubah gara-gara menu ini. Unggah potongan video, izin antrean unggah, dan
 * pembatalan rekaman memakai endpoint Packer yang sama karena logikanya
 * identik dan hanya menyentuh tblvideopacking.
 */
class Fake_video_packing extends MY_Controller
{
    /**
     * Role yang boleh memakai menu ini: webmaster (1), admin (2), client packer (4).
     * Harus sejalan dengan Packer::ROLE_BOLEH_FAKE_VIDEO dan hak akses menu di
     * MY_Controller::run_fake_video_packing_migration().
     */
    const ROLE_BOLEH = [1, 2, 4];

    /** Kunci session siklus double-scan menu ini (terpisah dari packer_double_scan_webcam). */
    const KUNCI_SESSION = 'fake_video_scan';

    /** Sama dengan Packer::MIN_JEDA_SCAN_DETIK -- jeda minimum scan pertama ke kedua. */
    const MIN_JEDA_SCAN_DETIK = 5;

    /** Sama dengan Packer::BATAS_LANJUT_REKAM_DETIK -- umur siklus sebelum dianggap ditinggalkan. */
    const BATAS_LANJUT_REKAM_DETIK = 6000;

    /** Sama dengan Packer::BATAS_TUTUP_OTOMATIS_DETIK dan MAKS_DURASI_DTK di packer_video.js. */
    const BATAS_TUTUP_OTOMATIS_DETIK = 5400;

    /** Sama dengan Packer::TOLERANSI_TUTUP_DETIK. */
    const TOLERANSI_TUTUP_DETIK = 60;

    public function __construct()
    {
        parent::__construct();

        $this->load->model('packer_fcd');
        $this->load->model('receipt_fcd');
        $this->load->model('video_packing_fcd');
    }

    private function role_boleh()
    {
        return !empty($this->data['user']['hakakses'])
            && in_array((int) $this->data['user']['hakakses'], self::ROLE_BOLEH, TRUE);
    }

    /**
     * Halaman scan. GET = halaman kosong; POST = satu scan resi.
     *
     * Penolakan akses lewat show() supaya balasannya tetap JSON yang valid
     * (show_404() mengirim HTML dan merusak parsing SPA).
     */
    public function index()
    {
        if (!$this->role_boleh()) {
            $this->show(['akses_ditolak' => TRUE], 'fake_video_packing/index');
            return;
        }

        $data = [];
        $data['akses_ditolak']    = FALSE;
        $data['noresi']           = '';
        $data['nama_picker']      = '-';
        $data['komputer_picker']  = '-';
        $data['komputer_packer']  = isset($this->data['nama_pk'])
            ? $this->data['nama_pk']
            : (isset($this->data['user']['nama_komputer']) ? $this->data['user']['nama_komputer'] : '-');
        $data['info_video']       = NULL;

        // Siklus yang menggantung terlalu lama ditutup lebih dulu, alasannya sama
        // dengan Packer::bersihkan_scan_kedaluwarsa().
        $data['resi_kedaluwarsa'] = $this->bersihkan_kedaluwarsa();

        $resi_tampil = null;

        if ($this->input->method() == 'post') {
            $noresi = $this->bersihkan_resi((string) $this->input->post('noresi'));

            $scan = $this->proses_scan($noresi, (string) $this->input->post('kamera_status'));

            $resi_tampil = $scan ? $scan['resi_tampil'] : $noresi;

            if ($scan && $scan['feedback']) {
                $data['scan_feedback'] = $scan['feedback'];
            }

            if ($resi_tampil !== '' && $resi_tampil !== null) {
                $this->isi_detail_resi($data, $resi_tampil);
            }
        }

        // Resi yang dipakai perekam video: resi yang siklusnya sedang terbuka.
        // Dari session, bukan dari $noresi, supaya rekaman lanjut sendiri kalau
        // halaman dibuka lagi setelah tab sempat mati.
        $data['video_noresi'] = $this->resi_untuk_rekaman();
        $data['scan_aktif']   = $this->resi_aktif();

        $this->show($data, 'fake_video_packing/index');
    }

    /**
     * Tombol "Selesai Rekam": menutup resi yang sedang dipegang tanpa scan kedua.
     * Aturan jeda minimumnya sama dengan scan kedua. Tidak menulis data apa pun.
     */
    public function selesai()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->role_boleh()) {
            $this->make_ajax_response(403, 'Role Anda tidak punya akses ke menu ini.');
        }

        $noresi = $this->bersihkan_resi((string) $this->input->post('noresi'));

        // Tanpa resi aktif atas nama $noresi tidak ada yang bisa ditutup.
        if ($noresi === '' || $this->resi_aktif() !== $noresi) {
            $this->make_ajax_response(400, 'Tidak ada rekaman resi ' . $noresi . ' yang sedang berjalan.');
        }

        $sisa = $this->sisa_jeda($noresi);
        if ($sisa > 0) {
            $this->make_ajax_response(400, 'Packing dulu, baru selesaikan.', [
                'status'     => 'scan_terlalu_cepat',
                'sisa_detik' => $sisa,
            ]);
        }

        $this->tutup_siklus($noresi);

        $this->make_ajax_response(201, 'Rekaman ulang resi ' . $noresi . ' selesai.');
    }

    /**
     * Batalkan rekaman yang sedang berjalan. Rekamannya dibuang oleh browser
     * lewat Packer::batalkan_video_packing; di sini hanya siklusnya dikosongkan.
     * Tidak ada catatan ke tblbatalscanpacker: tabel itu jejak kerja packer.
     */
    public function batal_scan()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->role_boleh()) {
            $this->make_ajax_response(403, 'Role Anda tidak punya akses ke menu ini.');
        }

        $resi = $this->resi_aktif();
        $this->tutup_siklus(null);

        if ($resi === '') {
            $this->make_ajax_response(200, 'Tidak ada rekaman yang perlu dibatalkan.', ['resi' => null]);
        }

        $this->make_ajax_response(200, 'Rekaman ulang resi ' . $resi . ' dibatalkan.', ['resi' => $resi]);
    }

    /**
     * Rekaman mencapai batas durasi: siklusnya ditutup supaya tidak menggantung.
     * Videonya sendiri sudah tersimpan oleh unggahan; tidak ada data packing yang
     * ditulis. Syarat umur siklus sama dengan Packer::tutup_batas_rekam -- supaya
     * satu permintaan POST tidak bisa dipakai menutup resi yang baru discan.
     */
    public function tutup_batas()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->role_boleh()) {
            $this->make_ajax_response(403, 'Role Anda tidak punya akses ke menu ini.');
        }

        $noresi = $this->bersihkan_resi((string) $this->input->post('noresi'));
        $state  = $this->session->userdata(self::KUNCI_SESSION);

        if ($noresi === '' || $this->resi_aktif() !== $noresi) {
            $this->make_ajax_response(400, 'Tidak ada resi yang sedang dipegang.', [
                'resi' => $noresi, 'tersimpan' => FALSE,
            ]);
        }

        $umur = !empty($state['ts_pertama']) ? (microtime(TRUE) - (float) $state['ts_pertama']) : 0;
        if ($umur < (self::BATAS_TUTUP_OTOMATIS_DETIK - self::TOLERANSI_TUTUP_DETIK)) {
            $this->make_ajax_response(400, 'Rekaman resi ' . $noresi . ' belum mencapai batas durasi.', [
                'resi' => $noresi, 'tersimpan' => FALSE,
            ]);
        }

        $this->tutup_siklus($noresi);

        $this->make_ajax_response(201, 'Rekaman ulang resi ' . $noresi . ' ditutup karena mencapai batas durasi.', [
            'resi' => $noresi, 'tersimpan' => TRUE,
        ]);
    }

    // ------------------------------------------------------------------ inti

    /**
     * Buang spasi, CR/LF sisa scanner, dan karakter zero-width dari hasil tempel
     * (konvensi yang sama dengan pencarian resi di Cs::video_packing_data).
     */
    private function bersihkan_resi($mentah)
    {
        return (string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', $mentah);
    }

    /**
     * Mesin status double-scan versi rekam ulang.
     *
     * @return array|null ['feedback' => [...], 'resi_tampil' => string]; null kalau resi kosong.
     */
    private function proses_scan($noresi, $kamera_status)
    {
        if ($noresi === '') {
            return null;
        }

        $resi_aktif = $this->resi_aktif();

        // (1) Resi lain masih direkam: ditolak, bukan menggantikan yang lama.
        if ($resi_aktif !== '' && $resi_aktif !== $noresi) {
            return [
                'feedback' => [
                    'status'       => 'scan_beda_resi',
                    'type'         => 'warning',
                    'message'      => 'Rekaman resi ' . $resi_aktif . ' belum selesai. Scan resi ' . $resi_aktif
                        . ' sekali lagi untuk menutupnya, atau tekan Batal Scan kalau mau ditinggal dulu.',
                    'resi_aktif'   => $resi_aktif,
                    'resi_ditolak' => $noresi,
                    'auto_saved'   => false,
                ],
                'resi_tampil' => $resi_aktif,
            ];
        }

        if ($resi_aktif === '') {
            // (2) Kamera wajib siap sebelum rekaman dibuka.
            if ($kamera_status !== 'siap') {
                return [
                    'feedback' => [
                        'status'        => 'kamera_belum_siap',
                        'type'          => 'error',
                        'message'       => $this->pesan_kamera($kamera_status),
                        'kamera_status' => $kamera_status,
                        'auto_saved'    => false,
                    ],
                    'resi_tampil' => '',
                ];
            }

            // (3) Resi harus dikenal. get_detail_receipt() sekaligus menarik resi
            // lama dari arsip kalau perlu.
            if (!$this->resi_ada($noresi)) {
                return [
                    'feedback' => [
                        'status'     => 'resi_tidak_dikenal',
                        'type'       => 'error',
                        'message'    => 'Resi ' . $noresi . ' tidak ditemukan. Pastikan yang discan barcode resi, bukan barcode lain.',
                        'auto_saved' => false,
                    ],
                    'resi_tampil' => '',
                ];
            }

            // (4) Resi harus SUDAH pernah di-packing. Status pesanan (selesai,
            // batal, dst.) tidak dipersoalkan: videonya dicari justru setelah
            // ada komplain, ketika pesanannya biasanya sudah COMPLETED.
            $info = $this->packer_fcd->info_packing($noresi);
            if (!$info) {
                return [
                    'feedback' => [
                        'status'     => 'resi_belum_packing',
                        'type'       => 'error',
                        'message'    => 'Resi ' . $noresi . ' belum pernah di-packing, jadi tidak bisa direkam ulang di menu ini. '
                            . 'Packing-kan lewat menu Scan Resi Packer (Webcam).',
                        'auto_saved' => false,
                    ],
                    'resi_tampil' => '',
                ];
            }

            // (5) Scan pertama: siklus dibuka. Tidak ada tulisan ke database.
            $this->session->set_userdata(self::KUNCI_SESSION, [
                'resi'       => $noresi,
                'count'      => 1,
                'ts_pertama' => microtime(TRUE),
                'ts'         => time(),
            ]);

            return [
                'feedback' => [
                    'status'     => 'need_second_scan',
                    'type'       => 'warning',
                    'message'    => 'Scan ulang nomor resi ' . $noresi . ' satu kali lagi untuk menutup rekaman.',
                    'auto_saved' => false,
                ],
                'resi_tampil' => $noresi,
            ];
        }

        // (6) Scan kedua terlalu cepat dianggap belum terjadi.
        $sisa = $this->sisa_jeda($noresi);
        if ($sisa > 0) {
            $state       = $this->session->userdata(self::KUNCI_SESSION);
            $state['ts'] = time();
            $this->session->set_userdata(self::KUNCI_SESSION, $state);

            return [
                'feedback' => [
                    'status'     => 'scan_terlalu_cepat',
                    'type'       => 'warning',
                    'message'    => 'Packing dulu, baru scan lagi. Scan kedua baru diterima minimal '
                        . self::MIN_JEDA_SCAN_DETIK . ' detik setelah scan pertama.',
                    'sisa_detik' => $sisa,
                    'auto_saved' => false,
                ],
                'resi_tampil' => $noresi,
            ];
        }

        // (7) Scan kedua yang sah: siklus ditutup. Status 'auto_save_success'
        // dipakai ulang supaya packer_video.js menutup rekaman dengan ekornya;
        // pesannya menegaskan bahwa data packing tidak disentuh.
        $this->tutup_siklus($noresi);

        return [
            'feedback' => [
                'status'     => 'auto_save_success',
                'type'       => 'success',
                'message'    => 'Rekaman ulang resi ' . $noresi . ' selesai. Data packing tidak diubah.',
                'auto_saved' => true,
            ],
            'resi_tampil' => $noresi,
        ];
    }

    private function pesan_kamera($kamera_status)
    {
        if ($kamera_status === 'membuka') {
            return 'Kamera masih disiapkan. Tunggu sampai panel kamera bertulisan "Kamera siap", lalu scan lagi.';
        }

        if ($kamera_status === 'beku') {
            return 'Kamera tidak menampilkan gambar. Tunggu kamera dibuka ulang atau cabut lalu colok lagi '
                . 'kabelnya, kemudian scan lagi.';
        }

        if ($kamera_status === 'tidak-didukung') {
            return 'Browser di komputer ini tidak bisa merekam video. Buka aplikasi lewat HTTPS atau '
                . 'pakai browser lain, atau laporkan ke IT.';
        }

        return 'Kamera belum siap, jadi rekaman belum bisa dimulai. Periksa panel kamera di pojok kanan bawah '
            . 'dan izinkan akses kamera, atau laporkan ke IT kalau kameranya rusak.';
    }

    /** Resi dianggap ada kalau punya detail SKU ATAU barisnya ada di tblprintresi (resi manual tanpa detail). */
    private function resi_ada($noresi)
    {
        if ($this->receipt_fcd->get_detail_receipt($noresi)->num_rows() > 0) {
            return TRUE;
        }

        return $this->db->where('noresi', $noresi)->count_all_results('tblprintresi') > 0;
    }

    /**
     * Isi $data untuk layar: isi paket, picker, dan daftar video yang sudah ada.
     * Hanya membaca.
     */
    private function isi_detail_resi(array &$data, $noresi)
    {
        $receipts = $this->receipt_fcd->get_detail_receipt($noresi)->result();

        $data['noresi'] = $noresi;

        if (!empty($receipts)) {
            $total_qty = 0;
            foreach ($receipts as $receipt) {
                $total_qty += ($receipt->jumlah ?? 0);
            }
            $data['total_qty']   = $total_qty;
            $data['total_items'] = count($receipts);
        } elseif ($this->db->where('noresi', $noresi)->count_all_results('tblprintresi') < 1) {
            $data['error_message'] = 'No detail records found for this receipt number';
            return;
        }

        $picker = $this->packer_fcd->get_picker_detail_for_packer($noresi);
        if ($picker) {
            $data['nama_picker']     = $picker->nama_pegawai;
            $data['komputer_picker'] = $picker->nama_komputer;
        }

        $info = $this->packer_fcd->info_packing($noresi);
        $data['info_packing'] = $info ? [
            'oleh'  => !empty($info->nama_pegawai) ? $info->nama_pegawai : '-',
            'waktu' => !empty($info->tanggal_packing) ? date('d/m/Y H:i', strtotime($info->tanggal_packing)) : '-',
        ] : NULL;

        // Berapa video yang sudah ada untuk resi ini -- supaya yang merekam tahu
        // apakah memang perlu direkam ulang. Berkas yang sudah tidak ada di disk
        // tidak dihitung (itulah kasus yang ditangani menu ini).
        $asli = 0;
        $ulang = 0;
        foreach ($this->video_packing_fcd->get_by_resi($noresi) as $v) {
            if (!is_file($this->video_packing_fcd->path_berkas($v))) {
                continue;
            }
            if (isset($v->jenis) && $v->jenis === Video_packing_fcd::JENIS_FAKE) {
                $ulang++;
            } else {
                $asli++;
            }
        }
        $data['info_video'] = ['asli' => $asli, 'ulang' => $ulang];
    }

    // ------------------------------------------------------- siklus (session)

    /** Resi yang siklusnya sedang terbuka, atau ''. */
    private function resi_aktif()
    {
        $state = $this->session->userdata(self::KUNCI_SESSION);

        if (!is_array($state) || empty($state['resi']) || empty($state['count'])) {
            return '';
        }

        return (string) $state['resi'];
    }

    /**
     * Resi yang boleh direkam pada request ini: resi yang siklusnya masih segar
     * dan resinya ada. Penyaringan umur sudah dikerjakan bersihkan_kedaluwarsa()
     * di awal index().
     */
    private function resi_untuk_rekaman()
    {
        $resi = $this->resi_aktif();

        return ($resi !== '' && $this->resi_ada($resi)) ? $resi : '';
    }

    private function bersihkan_kedaluwarsa()
    {
        $resi = $this->resi_aktif();
        if ($resi === '') {
            return '';
        }

        $state = $this->session->userdata(self::KUNCI_SESSION);
        $ts    = isset($state['ts']) ? (int) $state['ts'] : 0;

        if ($ts > 0 && (time() - $ts) <= self::BATAS_LANJUT_REKAM_DETIK) {
            return '';
        }

        $this->tutup_siklus(null);

        return $resi;
    }

    /**
     * Kosongkan siklus. $noresi diisi kalau penutupan harus terikat pada resi
     * tertentu; null menutup apa pun yang terbuka.
     */
    private function tutup_siklus($noresi)
    {
        $resi = $this->resi_aktif();

        if ($resi === '' || ($noresi !== null && $resi !== $noresi)) {
            return FALSE;
        }

        $this->session->set_userdata(self::KUNCI_SESSION, ['resi' => null, 'count' => 0]);

        return TRUE;
    }

    /** Sisa detik jeda minimum sejak scan pertama; 0 kalau sudah lewat. */
    private function sisa_jeda($noresi)
    {
        $state = $this->session->userdata(self::KUNCI_SESSION);

        if ($this->resi_aktif() !== $noresi || empty($state['ts_pertama'])) {
            return 0;
        }

        $jeda = microtime(TRUE) - (float) $state['ts_pertama'];

        if ($jeda >= self::MIN_JEDA_SCAN_DETIK) {
            return 0;
        }

        return (int) ceil(self::MIN_JEDA_SCAN_DETIK - $jeda);
    }
}
