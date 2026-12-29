<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Cron extends CI_Controller
{

    function __construct()
    {
        parent::__construct();

        // Bebas token saat CLI (Task Scheduler); lewat HTTP wajib ?token=
        // yang cocok dengan `cron_token` di secrets.php (dipakai scripts/auto_upload_*.py).
        if (!is_cli()) {
            require_once(APPPATH . 'config/secrets_load.php');
            $token    = $this->input->get('token');
            $expected = iresis_secret('cron_token');

            if (empty($expected) || $token !== $expected) {
                show_error('Access denied.', 403);
                exit;
            }
        }

        $this->load->database();
    }

    /** Laporan -> Bonus Tahunan: hitung ulang snapshot (baca-saja ke DB). `cron bonus_tahunan 2026` */
    public function bonus_tahunan($tahun = null)
    {
        $this->load->model('bonus_tahunan_fcd');
        $galat = $this->bonus_tahunan_fcd->proses($tahun ? (int) $tahun : (int) date('Y'));
        echo ($galat === null ? 'selesai' : 'gagal: ' . $galat) . PHP_EOL;
    }

    public function auto_upload_sku()
    {
        ini_set('memory_limit', '3072M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);
        header('Content-Type: application/json');

        try {
            // Terima file xlsx dari script Python (sama seperti auto_upload_resi)
            if (empty($_FILES['skuFile']['tmp_name'])) {
                throw new \Exception('File skuFile tidak ditemukan');
            }

            $file = $_FILES['skuFile'];
            $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['xls', 'xlsx'])) {
                throw new \Exception('Format file harus .xls atau .xlsx');
            }

            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader(
                \PhpOffice\PhpSpreadsheet\IOFactory::identify($file['tmp_name'])
            );
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file['tmp_name']);
            $sheet       = $spreadsheet->getActiveSheet();
            $dataRaw     = $sheet->toArray(null, true, true, true);

            $this->load->model('sku_fcd');
            $result = $this->sku_fcd->insert_sku_upload($dataRaw, 0, 'cron_' . date('YmdHis'));

            $this->_log('auto_upload_sku', ['success' => true, 'message' => $result]);
            echo json_encode(['success' => true, 'message' => $result]);
        } catch (\Throwable $e) {
            $this->_log('auto_upload_sku', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function auto_upload_resi()
    {
        ini_set('memory_limit', '3072M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);
        header('Content-Type: application/json');

        try {
            if (!isset($_FILES['receiptFile']) || $_FILES['receiptFile']['error'] != 0) {
                throw new \Exception('File tidak ditemukan atau error upload');
            }

            // Pembaca streaming (~1-3 dtk per 20rb baris), fallback otomatis ke
            // PhpSpreadsheet untuk .xls -- hasilnya identik dengan toArray() lama.
            $file = $_FILES['receiptFile']['tmp_name'];
            $this->load->library('xlsx_cepat');
            // Sampai AA: kolom "Status" (X) dan "Status WMS" (AA) ada di kanan W.
            $dataRaw = $this->xlsx_cepat->baca_dengan_fallback($file, 'AA');

            $this->load->model('receipt_fcd');
            // admin_pegawai NOT NULL tanpa default: user_id wajib bernilai valid ('0' = sistem), bukan null
            // (sama seperti auto_upload_resi_api). null membuat insert resi baru gagal.
            $result = $this->receipt_fcd->insert_receipt($dataRaw, '0');

            // insert_receipt() mengembalikan pesan "Error ..." (bukan exception) saat transaksi dibatalkan.
            $ok = stripos((string) $result, 'Error') !== 0;
            $this->_log('auto_upload_resi', ['success' => $ok, 'message' => $result]);
            echo json_encode(['success' => $ok, 'message' => $result]);
        } catch (\Throwable $e) {
            $this->_log('auto_upload_resi', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Versi API (pure-JSON) dari auto_upload_resi — dipakai oleh
     * scripts/auto_upload_resi_api.py yang narik data langsung dari
     * Jubelio core-api (tanpa browser/xlsx). Body: JSON array baris,
     * key A..V sama persis seperti hasil parsing xlsx lama, supaya bisa
     * reuse insert_receipt() apa adanya.
     */
    public function auto_upload_resi_api()
    {
        ini_set('memory_limit', '1024M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);
        header('Content-Type: application/json');

        try {
            $raw  = file_get_contents('php://input');
            $rows = json_decode($raw, true);

            if (!is_array($rows) || empty($rows)) {
                throw new \Exception('Data JSON kosong atau tidak valid');
            }

            // admin_pegawai di tblprintresi NOT NULL tanpa default -> user_id
            // WAJIB nilai valid (bukan null), beda dari auto_upload_resi() versi
            // xlsx yang pass null dan diam-diam bergantung ke lenient sql_mode.
            $this->load->model('receipt_fcd');
            $result = $this->receipt_fcd->insert_receipt($rows, '0');

            $this->_log('auto_upload_resi_api', ['success' => true, 'message' => $result]);
            echo json_encode(['success' => true, 'message' => $result]);
        } catch (\Throwable $e) {
            $this->_log('auto_upload_resi_api', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Balikin status_pesanan SAAT INI (di iresis) untuk daftar noresi yang
     * dikirim, supaya scripts/auto_upload_resi_api.py bisa SKIP panggil detail
     * Jubelio untuk resi yang statusnya TIDAK BERUBAH sejak upload terakhir
     * (bukan cuma yang COMPLETED — mayoritas resi di window H-3 sudah SHIPPED,
     * skip status COMPLETED saja tidak banyak membantu).
     * Body: {"noresi": ["AWB1","AWB2",...]}
     * Balas: {"success":true, "status_map": {"AWB1":"SHIPPED", ...}}
     */
    public function check_resi_status()
    {
        header('Content-Type: application/json');

        try {
            $raw  = file_get_contents('php://input');
            $body = json_decode($raw, true);
            $noresi_list = $body['noresi'] ?? [];

            if (!is_array($noresi_list) || empty($noresi_list)) {
                echo json_encode(['success' => true, 'status_map' => []]);
                exit;
            }

            $this->load->model('receipt_fcd');
            $status_map = $this->receipt_fcd->get_status_map($noresi_list);

            echo json_encode(['success' => true, 'status_map' => $status_map]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Refresh status berkala: daftar resi non-final yang jatuh tempo dicek ulang ke Jubelio.
     * Dipanggil scripts/refresh_status_resi.py. GET ?mode=harian|mingguan|backlog&limit=N
     * Balas: {"success":true,"noresi":[...],"dari":"Y-m-d","sampai":"Y-m-d"}. BACA SAJA.
     * Lihat docs/RANCANGAN_REFRESH_STATUS_RESI.md.
     */
    public function kandidat_refresh_status()
    {
        header('Content-Type: application/json');
        try {
            $this->load->model('receipt_fcd');
            $hasil = $this->receipt_fcd->get_kandidat_refresh_status(
                (string) $this->input->get('mode'),
                (int) ($this->input->get('limit') ?: 5000)
            );
            echo json_encode(['success' => true] + $hasil);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Refresh status berkala: tandai resi sudah dicek (isi tblprintresi.status_dicek_at).
     * Body: {"noresi": ["AWB1","AWB2",...]}. Hanya menulis kolom status_dicek_at.
     */
    public function tandai_status_dicek()
    {
        header('Content-Type: application/json');
        try {
            $body = json_decode(file_get_contents('php://input'), true);
            $daftar = is_array($body) && isset($body['noresi']) && is_array($body['noresi']) ? $body['noresi'] : [];
            if (empty($daftar)) {
                echo json_encode(['success' => true, 'ditandai' => 0]);
                exit;
            }
            $this->load->model('receipt_fcd');
            $n = $this->receipt_fcd->tandai_status_dicek($daftar);
            echo json_encode(['success' => true, 'ditandai' => $n]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Pencairan Dana: dari daftar nomor pesanan Jubelio, balikin yang resinya sudah COMPLETED di
     * Iresis tapi nilai_pesanan-nya masih kosong (perlu diambil detailnya).
     * Dipanggil scripts/sinkron_nominal_mp.py. Body: {"no_pesanan": ["TT-...-48087", ...]}
     */
    public function nominal_mp_butuh()
    {
        header('Content-Type: application/json');
        try {
            $body = json_decode(file_get_contents('php://input'), true);
            $daftar = is_array($body) && isset($body['no_pesanan']) && is_array($body['no_pesanan']) ? $body['no_pesanan'] : [];
            $this->load->model('pencairan_dana_fcd');
            echo json_encode(['success' => true, 'butuh' => $this->pencairan_dana_fcd->butuh_nominal_mp($daftar)]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Pencairan Dana: simpan nilai_pesanan + dana_diterima_mp dari Jubelio (hanya mengisi yang kosong).
     * Body: JSON array {no_pesanan, nilai_pesanan, dana_diterima_mp}.
     */
    public function auto_upload_nominal_mp()
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);
        header('Content-Type: application/json');
        try {
            $baris = json_decode(file_get_contents('php://input'), true);
            if (!is_array($baris) || empty($baris)) {
                throw new \Exception('Data JSON kosong atau tidak valid');
            }
            $this->load->model('pencairan_dana_fcd');
            $diisi = $this->pencairan_dana_fcd->simpan_nominal_mp($baris);
            $pesan = $diisi . ' dari ' . count($baris) . ' pesanan terisi nominalnya';
            $this->_log('auto_upload_nominal_mp', ['success' => true, 'message' => $pesan]);
            echo json_encode(['success' => true, 'message' => $pesan]);
        } catch (\Throwable $e) {
            $this->_log('auto_upload_nominal_mp', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * PERBAIKAN SEKALI-JALAN: memperbaiki qty (jumlah) & no_rak pada
     * tbldetailprintresi yang rusak akibat bug run auto_upload_resi_api
     * 2026-07-04. Dipanggil oleh scripts/arsip/fix_resi_detail_20260704.py.
     * NON-DESTRUKTIF: tidak menyentuh header/picklist/status.
     * Body: {"corrections":[{"noresi":..,"items":[{"sku":..,"qty":int},..]},..]}
     */
    public function fix_resi_detail()
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(0);
        header('Content-Type: application/json');

        try {
            $raw  = file_get_contents('php://input');
            $body = json_decode($raw, true);
            $corrections = $body['corrections'] ?? [];

            if (!is_array($corrections) || empty($corrections)) {
                throw new \Exception('Data corrections kosong atau tidak valid');
            }

            $this->load->model('receipt_fcd');
            $result = $this->receipt_fcd->fix_detail_from_jubelio($corrections);

            echo json_encode(array_merge(['success' => true], $result));
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Upload otomatis file "daftar retur penjualan" dari Jubelio (dipanggil oleh
     * scripts/auto_upload_retur_jubelio.py). Menggunakan logika parsing & insert
     * yang sama dengan menu manual Retur::upload_jubelio (retur_fcd).
     *
     * Field file  : jubelioFile
     * Auth        : ?token=<cron_token> (dicek di constructor Cron)
     */
    public function auto_upload_retur_jubelio()
    {
        ini_set('memory_limit', '3072M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);
        header('Content-Type: application/json');

        try {
            if (!isset($_FILES['jubelioFile']) || $_FILES['jubelioFile']['error'] != 0) {
                throw new \Exception('File tidak ditemukan atau error upload');
            }

            $file = $_FILES['jubelioFile']['tmp_name'];

            $this->load->model('retur_fcd');
            $rows = $this->retur_fcd->parse_jubelio_spreadsheet($file);

            if (empty($rows)) {
                throw new \Exception('Tidak ada baris data valid di file (semua baris kosong).');
            }

            $batch_id = date('YmdHis') . '_' . substr(md5(uniqid('', true)), 0, 6);
            $result   = $this->retur_fcd->insert_jubelio_batch($rows, $batch_id, null);

            $msg = "Upload retur Jubelio selesai: {$result['inserted']} baris baru, "
                 . "{$result['updated']} diperbarui, {$result['matched']} cocok dengan scan iresis, "
                 . "{$result['status_diperbarui']} status pesanan dijadikan RETURNED "
                 . "(batch {$batch_id}).";

            $this->daftar_retur_fcd_catat('upload');
            $this->_log('auto_upload_retur_jubelio', ['success' => true, 'message' => $msg]);
            echo json_encode(array_merge(
                ['success' => true, 'message' => $msg, 'batch_id' => $batch_id],
                $result
            ));
        } catch (\Throwable $e) {
            $this->_log('auto_upload_retur_jubelio', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /** Catat waktu jalan terakhir schedule untuk ditampilkan di Daftar Retur Penjualan. */
    private function daftar_retur_fcd_catat($kunci)
    {
        $this->load->model('daftar_retur_fcd');
        $this->daftar_retur_fcd->catat_jadwal($kunci);
    }

    /**
     * Cek status Jubelio (tab Belum Terima & Sudah Verifikasi Daftar Retur Penjualan): daftar pesanan yang perlu dicek.
     * Dipanggil scripts/cek_status_retur_jubelio.py. BACA SAJA. Balas {"success":true,"jumlah":N,"kandidat":[{no_resi,no_pesanan,tab,...}]}.
     */
    public function kandidat_cek_status_retur()
    {
        ini_set('memory_limit', '3072M');
        set_time_limit(0);
        header('Content-Type: application/json');
        try {
            $this->load->model('daftar_retur_fcd');
            $k = $this->daftar_retur_fcd->kandidat_cek_status();
            echo json_encode(['success' => true, 'jumlah' => count($k), 'kandidat' => $k]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Cek status Jubelio: terapkan hasil. Body JSON {"run_id":"...","kering":true|false,"hasil":[{no_resi,no_pesanan,tab,status_jubelio}]}.
     * Hanya pesanan COMPLETED di Jubelio yang diubah (lihat Daftar_retur_fcd::terapkan_cek_status). kering=true tidak menulis apa pun.
     */
    public function terapkan_status_retur()
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(0);
        header('Content-Type: application/json');
        try {
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body) || !isset($body['hasil']) || !is_array($body['hasil'])) {
                throw new \Exception('Body harus JSON dengan kunci "hasil".');
            }
            $run_id = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) (isset($body['run_id']) ? $body['run_id'] : date('YmdHis')));
            $kering = !isset($body['kering']) || $body['kering'] !== false;   // aman: hanya false eksplisit yang menulis
            $this->load->model('daftar_retur_fcd');
            $r = $this->daftar_retur_fcd->terapkan_cek_status($body['hasil'], $run_id, $kering);
            if (!$kering) $this->daftar_retur_fcd->catat_jadwal('cek_status');
            $this->_log('terapkan_status_retur', ['success' => true, 'kering' => $kering, 'diperiksa' => $r['diperiksa'],
                'completed' => $r['completed'], 'diubah' => $r['diubah'], 'printresi' => $r['printresi']]);
            echo json_encode(['success' => true, 'kering' => $kering] + $r);
        } catch (\Throwable $e) {
            $this->_log('terapkan_status_retur', ['success' => false, 'message' => $e->getMessage()]);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    /**
     * Segarkan cache menu Daftar Retur Penjualan di latar belakang supaya user tidak menunggu hitung ulang
     * (daftar dasar ~2 detik, baris tambahan tab Semua ~5-8 detik) dan cache yang sudah lewat umur tetap boleh
     * disajikan selama tugas ini hidup (Daftar_retur_fcd::_cache_layak). Hanya membaca DB dan menulis berkas
     * di application/cache; tidak menulis ke tabel apa pun.
     *
     * Jalankan tiap 2 menit lewat Task Scheduler, mis.:
     *   php index.php cron segarkan_daftar_retur
     *   php index.php cron segarkan_daftar_retur 300   (umur minimal baris tambahan sebelum dibangun ulang, detik)
     */
    public function segarkan_daftar_retur($umur_tambahan = null)
    {
        ini_set('memory_limit', '3072M');
        set_time_limit(0);
        $umur = (int) $umur_tambahan > 0 ? (int) $umur_tambahan : 300;

        try {
            $this->load->model('daftar_retur_fcd');
            $ringkas = $this->daftar_retur_fcd->segarkan_cache($umur);
            $this->_log('segarkan_daftar_retur', array('success' => true) + $ringkas, FALSE);
        } catch (\Throwable $e) {
            $this->_log('segarkan_daftar_retur', array('success' => false, 'message' => $e->getMessage()));
        }
        exit;
    }

    /**
     * Tutup baris video packing yang menggantung di status MEREKAM.
     *
     * Baris ditandai MEREKAM sejak potongan pertama masuk dan baru jadi SELESAI
     * kalau potongan penutup sempat naik. Kalau tab packer mati mendadak --
     * Chrome crash, PC padam, jaringan putus di tengah packing -- potongan
     * penutup itu tidak pernah dikirim, dan barisnya menggantung selamanya.
     *
     * Berkasnya sendiri tetap utuh sampai potongan terakhir yang berhasil naik
     * dan tetap bisa diputar, jadi yang dibereskan di sini murni labelnya:
     * MEREKAM -> TERPUTUS, supaya CS bisa membedakan rekaman yang benar-benar
     * masih berjalan dari rekaman yang mati di tengah jalan.
     *
     * Jalankan berkala, mis. tiap 15 menit:
     *   php index.php cron tutup_video_menggantung
     *   php index.php cron tutup_video_menggantung 45   (ambang khusus)
     *   php index.php cron tutup_video_menggantung 120 10   (ambang umur, ambang tanpa potongan baru: menit)
     */
    public function tutup_video_menggantung($menit = null, $idle = null)
    {
        // Ambang HARUS lebih longgar dari batas durasi rekaman di browser
        // (MAKS_DURASI_DTK di assets/js/packer_video.js = 90 menit). Kalau lebih
        // pendek, rekaman yang masih berjalan ikut ditandai terputus: packing
        // resi berisi ratusan barang memang wajar memakan satu jam, dan selama
        // itu barisnya memang berstatus MEREKAM.
        //
        // Argumen diambil dari parameter CLI kalau ada; $_GET tidak terisi saat
        // dijalankan lewat command line, jadi query string hanya berlaku untuk
        // pemanggilan HTTP ber-token.
        $ambang_menit = (int) ($menit !== null ? $menit : $this->input->get('menit'));
        if ($ambang_menit <= 0) {
            $ambang_menit = 120;
        }

        $batas = date('Y-m-d H:i:s', time() - ($ambang_menit * 60));

        $this->load->model('video_packing_fcd');

        // Daftar yang akan ditandai dibaca dulu hanya untuk dicatat penyebabnya di
        // kejadian_video.log (Video_packing_fcd::catat_terputus); penandaannya sendiri tidak berubah.
        $akan_putus = $this->db->select('id_videopacking, noresi, nama_komputer, id_user, durasi_detik, ukuran_byte, mulai_at')
            ->where('status', 'MEREKAM')
            ->where('mulai_at <', $batas)
            ->limit(500)
            ->get('tblvideopacking')->result();

        $this->db->where('status', 'MEREKAM');
        $this->db->where('mulai_at <', $batas);
        $this->db->update('tblvideopacking', ['status' => 'TERPUTUS']);

        $jumlah = $this->db->affected_rows();

        foreach ($akan_putus as $r) {
            $this->video_packing_fcd->catat_terputus($r, 'cron_menggantung',
                'umur=' . round((time() - strtotime($r->mulai_at)) / 60) . 'mnt ambang=' . $ambang_menit . 'mnt');
        }

        // Rekaman packing yang berhenti menerima potongan (tab/PC mati) ditutup tanpa menunggu umur
        // penuh: umur > idle DAN tanda hidup berkas/spool lebih tua dari idle. Bawaan 10 menit.
        $idle_menit = (int) ($idle !== null ? $idle : $this->input->get('idle'));
        if ($idle_menit <= 0) {
            $idle_menit = (int) (Video_packing_fcd::IDLE_TUTUP_DETIK / 60);
        }
        $idle_ditutup = $this->video_packing_fcd->tutup_macet_tanpa_tanda_hidup($idle_menit * 60);

        // Rekaman yang mati di tengah jalan meninggalkan status urutan dan potongan
        // yatim di folder spool; sesi yang masih berjalan selalu menulis ulang
        // statusnya tiap 2 detik, jadi 6 jam tanpa sentuhan pasti sudah mati.
        $this->load->model('video_packing_fcd');
        $spool_dibuang = $this->video_packing_fcd->bersihkan_spool_lama(6 * 3600);

        // Rekaman Buka Retur (Scan Retur Webcam) punya ambang sendiri yang jauh lebih ketat: umur 30 menit atau
        // berkas tidak bertambah 2 menit (tanda hidup). Lihat Video_packing_fcd::tutup_retur_macet().
        $retur_ditutup = $this->video_packing_fcd->tutup_retur_macet();

        $this->_log('cron_tutup_video_menggantung', [
            'success'       => TRUE,
            'retur_ditutup' => $retur_ditutup,
            'ditandai'      => $jumlah,
            'idle_ditutup'  => $idle_ditutup,
            'idle_menit'    => $idle_menit,
            'ambang_menit'  => $ambang_menit,
            'spool_dibuang' => $spool_dibuang,
        ]);
    }

    /**
     * Sinkron pesanan SPX Instant ber-resi sementara INSTANT- dengan Jubelio (docs/SPX_INSTANT.md): resi asli yang
     * sudah muncul menggantikan resi sementara, data pesanan diperbarui, dan berkas video INSTANT-... diganti nama
     * (disk + tblvideopacking prod/arsip). Tanpa pesanan menunggu dan tanpa berkas INSTANT- tugasnya hanya dua SELECT
     * ringan, nol panggilan ke Jubelio.
     *
     * Jadwal: tiap 5 menit pukul 07.00-22.59 (task "IRESIS - Sinkron resi INSTANT"). 03.00-07.00 dilewati karena
     * pemindahan video ke HDD berjalan; `php index.php cron sinkron_resi_instant paksa` mengabaikan batas jam.
     */
    public function sinkron_resi_instant($paksa = '')
    {
        set_time_limit(0);
        $jam = (int) date('G');
        if ($paksa !== 'paksa' && ($jam >= self::PINDAH_JAM_MULAI && $jam < self::PINDAH_JAM_SELESAI)) {
            $this->_log('cron_sinkron_resi_instant', ['success' => TRUE, 'pesan' => 'jam pemindahan video, dilewati'], FALSE);
            return;
        }

        // Dua sinkron sekaligus akan berebut berkas dan baris yang sama.
        $kunci = fopen(APPPATH . 'cache/sinkron_resi_instant.lock', 'c');
        if (!$kunci || !flock($kunci, LOCK_EX | LOCK_NB)) {
            $this->_log('cron_sinkron_resi_instant', ['success' => TRUE, 'pesan' => 'sinkron lain masih berjalan'], FALSE);
            return;
        }

        $baris = [];
        $this->load->model('Spx_instant_fcd');
        try {
            $hasil = $this->Spx_instant_fcd->sinkron(function ($b) use (&$baris) {
                $baris[] = $b;
            });
            // Log hanya bila ada kegiatan (tiap 5 menit tanpa pesanan menunggu tidak perlu menulis apa pun).
            if ($baris || array_sum($hasil) > 0) {
                $this->_log('cron_sinkron_resi_instant', ['success' => TRUE, 'hasil' => $hasil, 'catatan' => $baris]);
            }
        } catch (\Throwable $e) {
            $this->_log('cron_sinkron_resi_instant', ['success' => FALSE, 'message' => $e->getMessage(), 'catatan' => $baris]);
        }
        flock($kunci, LOCK_UN);
        fclose($kunci);
    }

    /**
     * Audit kelengkapan video packing satu hari (Tahap 4 optimasi webcam). Baca-saja: tidak
     * mengubah database maupun berkas video. Hasil: logs/audit_video/audit_YYYY-MM-DD.json,
     * ditampilkan sebagai peringatan di menu Penyimpanan Video.
     *
     *   php index.php cron audit_video                 (kemarin, 200 berkas sampel)
     *   php index.php cron audit_video 2026-12-09 500  (tanggal dan jumlah sampel)
     */
    public function audit_video($tanggal = '', $sampel = 200)
    {
        set_time_limit(0);
        $this->load->model('audit_video_fcd');

        $t = DateTime::createFromFormat('!Y-m-d', (string) $tanggal);
        if (!$t || $t->format('Y-m-d') !== (string) $tanggal || (string) $tanggal >= date('Y-m-d')) {
            $tanggal = date('Y-m-d', strtotime('-1 day'));
        }

        $mulai = microtime(TRUE);
        $hasil = $this->audit_video_fcd->jalankan($tanggal, max(0, min(2000, (int) $sampel)));
        $ring  = isset($hasil['ringkasan']) ? $hasil['ringkasan'] : [];

        $this->_log('cron_audit_video', [
            'success'   => !empty($hasil['success']),
            'tanggal'   => $tanggal,
            'pesan'     => isset($hasil['pesan']) ? $hasil['pesan'] : 'selesai',
            'total'     => isset($ring['total']) ? $ring['total'] : 0,
            'dinilai'   => isset($ring['dinilai']) ? $ring['dinilai'] : 0,
            'terpotong' => isset($ring['terpotong']) ? $ring['terpotong'] : 0,
            'terputus'  => isset($ring['terputus']) ? $ring['terputus'] : 0,
            'hilang'    => isset($hasil['disk']['hilang']) ? $hasil['disk']['hilang'] : 0,
            'detik'     => round(microtime(TRUE) - $mulai, 1),
        ], FALSE);
    }

    /** Jendela pemindahan video ke HDD: 03.00 sampai 07.00. */
    const PINDAH_JAM_MULAI = 3;
    const PINDAH_JAM_SELESAI = 7;
    /** Tidak mulai menyalin berkas baru setelah 06.45, sisa waktu untuk cek dan hapus. */
    const PINDAH_BATAS_SALIN = '06:45';

    /**
     * Pindahkan rekaman dari SSD (video_packing_dir_cepat) ke HDD
     * (video_packing_dir) di luar jam kerja. Lihat docs/VIDEO_PACKING.md.
     * Log rinci per berkas: logs/pindah_video/pindah_YYYY-MM-DD.csv
     *
     *   php index.php cron pindah_video          (hanya jalan 03.00-07.00)
     *   php index.php cron pindah_video paksa    (kapan saja; membebani HDD)
     */
    public function pindah_video($paksa = '')
    {
        $this->load->model('video_packing_fcd');
        $this->load->library('video_ffmpeg');
        set_time_limit(0);

        if ($this->video_packing_fcd->root_cepat() === '') {
            $this->_log('cron_pindah_video', ['success' => TRUE, 'pesan' => 'video_packing_dir_cepat belum diisi'], FALSE);
            return;
        }

        $jam = (int) date('G');
        if ($paksa !== 'paksa' && ($jam < self::PINDAH_JAM_MULAI || $jam >= self::PINDAH_JAM_SELESAI)) {
            $this->_log('cron_pindah_video', ['success' => TRUE, 'pesan' => 'di luar jam pemindahan 03.00-07.00, dilewati'], FALSE);
            return;
        }

        // Dua pemindah sekaligus akan berebut berkas yang sama.
        $kunci = fopen(APPPATH . 'cache/pindah_video.lock', 'c');
        if (!$kunci || !flock($kunci, LOCK_EX | LOCK_NB)) {
            $this->_log('cron_pindah_video', ['success' => TRUE, 'pesan' => 'pemindahan lain masih berjalan']);
            return;
        }

        $catat = $this->pencatat_pindah();
        $cepat = $this->video_packing_fcd->root_cepat();
        $utama = $this->video_packing_fcd->root_upload();
        $ruang = function () use ($cepat, $utama) {
            return sprintf('sisa SSD %.1f GB, sisa HDD %.1f GB',
                @disk_free_space($cepat) / 1073741824, @disk_free_space($utama) / 1073741824);
        };

        // Fatal error/kehabisan memori pun harus meninggalkan jejak.
        $selesai = FALSE;
        register_shutdown_function(function () use (&$selesai, $catat) {
            if (!$selesai) {
                $e = error_get_last();
                $catat(['tahap' => 'AKHIR', 'hasil' => 'TERHENTI', 'keterangan' => $e
                    ? $e['message'] . ' (' . $e['file'] . ':' . $e['line'] . ')' : 'proses berhenti sebelum selesai']);
            }
        });

        $catat(['tahap' => 'MULAI', 'hasil' => 'OK', 'keterangan' => $cepat . ' -> ' . $utama . '; ' . $ruang()]);

        if (!is_dir($utama) || !$this->video_packing_fcd->punya_kolom_path()) {
            $pesan = !is_dir($utama) ? 'folder HDD tidak terbaca: ' . $utama
                : 'kolom path_simpan belum ada (buka aplikasi sekali supaya migrasi jalan)';
            $selesai = TRUE;
            $catat(['tahap' => 'AKHIR', 'hasil' => 'GAGAL', 'keterangan' => $pesan]);
            $this->_log('cron_pindah_video', ['success' => FALSE, 'pesan' => $pesan]);
            return;
        }

        $lanjut = function () use ($paksa) {
            $kini = date('H:i');

            return $paksa === 'paksa' || ($kini >= sprintf('%02d:00', self::PINDAH_JAM_MULAI) && $kini < self::PINDAH_BATAS_SALIN);
        };
        $ffmpeg = $this->video_ffmpeg->tersedia() ? $this->video_ffmpeg : NULL;
        if (!$ffmpeg) {
            $catat(['tahap' => 'MULAI', 'hasil' => 'PERINGATAN', 'keterangan' => 'ffmpeg tidak tersedia, video tidak diperiksa keterbacaannya']);
        }

        $mulai = time();
        $hasil = $this->video_packing_fcd->pindahkan_ke_utama($lanjut, $catat,
            $ffmpeg ? function ($path) use ($ffmpeg) { return $ffmpeg->terbaca($path); } : null);
        $hasil += $this->video_packing_fcd->rekonsiliasi($catat);

        // Putaran kedua: video retur (Scan Retur Webcam) dengan folder sendiri, cara yang sama:
        // C:/video-retur-cepat/ -> D:/video-retur/ (profil retur di Video_packing_fcd).
        $hasil['retur'] = $this->pindah_video_retur($lanjut, $catat, $ffmpeg);
        foreach (['gagal', 'konflik', 'hilang'] as $k) {
            $hasil[$k] += (int) $hasil['retur'][$k];
        }

        $hasil['spool_dibersihkan'] = $this->video_packing_fcd->bersihkan_spool_lama(6 * 3600);
        $hasil['detik']   = time() - $mulai;
        $hasil['success'] = ($hasil['gagal'] + $hasil['konflik'] + $hasil['hilang']) === 0;

        $selesai = TRUE;
        $catat(['tahap' => 'AKHIR', 'hasil' => $hasil['success'] ? 'OK' : 'ADA_MASALAH',
            'keterangan' => json_encode($hasil) . '; ' . $ruang()]);

        flock($kunci, LOCK_UN);
        $this->_log('cron_pindah_video', $hasil);
    }

    /**
     * Pindahkan video retur dari folder cepat retur ke folder utama retur. Selalu mengembalikan ringkasan
     * (nol semua bila folder cepat retur belum ada = belum ada rekaman retur yang menunggu).
     */
    private function pindah_video_retur($lanjut, $catat, $ffmpeg)
    {
        $kosong = ['ditemukan' => 0, 'dipindah' => 0, 'byte' => 0, 'dilewati' => 0, 'gagal' => 0,
                   'konflik' => 0, 'peringatan' => 0, 'sisa' => 0, 'masih_di_ssd' => 0, 'catatan_dibetulkan' => 0, 'hilang' => 0];

        $this->video_packing_fcd->profil_retur(TRUE);
        try {
            $cepat = $this->video_packing_fcd->root_cepat();
            $utama = $this->video_packing_fcd->root_upload();
            if ($cepat === '' || !is_dir($cepat)) {
                return $kosong;
            }
            if (!is_dir($utama) && !@mkdir($utama, 0777, TRUE) && !is_dir($utama)) {
                $catat(['tahap' => 'RETUR', 'hasil' => 'GAGAL', 'keterangan' => 'folder HDD retur tidak bisa dibuat: ' . $utama]);

                return ['gagal' => 1] + $kosong;
            }

            $catat(['tahap' => 'RETUR', 'hasil' => 'OK', 'keterangan' => $cepat . ' -> ' . $utama]);
            $h = $this->video_packing_fcd->pindahkan_ke_utama($lanjut, $catat,
                $ffmpeg ? function ($path) use ($ffmpeg) { return $ffmpeg->terbaca($path); } : null);
            $h += $this->video_packing_fcd->rekonsiliasi($catat);

            return $h + $kosong;
        } finally {
            $this->video_packing_fcd->profil_retur(FALSE);
        }
    }

    /** Penulis log CSV pemindahan; tiap baris langsung ditulis supaya jejaknya ada walau proses mati. */
    private function pencatat_pindah()
    {
        $dir = FCPATH . 'logs/pindah_video/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, TRUE);
        }
        $berkas = $dir . 'pindah_' . date('Y-m-d') . '.csv';
        $kolom  = ['waktu', 'putaran', 'tahap', 'hasil', 'berkas', 'id_videopacking', 'noresi', 'ukuran_byte', 'sha1', 'detik', 'keterangan'];
        $putaran = date('His') . '-' . getmypid();

        return function (array $baris) use ($berkas, $kolom, $putaran) {
            $baru = !is_file($berkas);
            $f = @fopen($berkas, 'a');
            if (!$f) {
                log_message('error', 'pindah_video: log tidak bisa ditulis: ' . $berkas . ' ' . json_encode($baris));
                return;
            }
            if ($baru) {
                fputcsv($f, $kolom);
            }
            $baris += ['waktu' => date('Y-m-d H:i:s'), 'putaran' => $putaran];
            fputcsv($f, array_map(function ($k) use ($baris) {
                return isset($baris[$k]) ? $baris[$k] : '';
            }, $kolom));
            fclose($f);
        };
    }

    /**
     * Finalisasi rekaman video packing dengan ffmpeg. Dua pekerjaan:
     *
     *  1. Remux WebM yang sudah selesai/terputus supaya punya durasi dan cues
     *     (keluaran MediaRecorder tidak punya keduanya -> player CS tidak tahu
     *     panjang video dan seek-nya meleset). Tanpa encode ulang, hitungan detik.
     *  2. Konversi ke MP4 H.264 untuk baris yang diminta CS lewat tombol
     *     "Siapkan MP4" (WebM tidak bisa diputar di iPhone/WhatsApp). Ini berat
     *     (~13 detik per menit video di CPU server), jadi hanya satu transcode
     *     yang boleh berjalan pada satu waktu -- dijaga kunci bernama MariaDB
     *     (Video_packing_fcd::kunci_transcode_mp4), bukan hitungan baris PROSES.
     *     Pemegang kunci menghabiskan seluruh antrian MP4 dalam satu jalan
     *     (dulu satu berkas per menit, jadi tiga permintaan = tiga menit).
     *
     * Dipanggil dari dua arah: task terjadwal tiap menit (mode 'semua') dan
     * worker latar belakang yang dilepas Cs::minta_video_mp4 begitu CS menekan
     * tombol (mode 'mp4', supaya permintaan tidak menunggu putaran cron dan
     * antrian remux). Aman hidup bersamaan: klaim baris atomik di model dan
     * transcode dipagari kunci. Kalau ffmpeg tidak terpasang, cron hanya
     * mencatat itu dan keluar -- rekaman tetap bisa diputar seperti biasa.
     *
     *   php index.php cron finalisasi_video               (remux + MP4)
     *   php index.php cron finalisasi_video mp4           (hanya antrian MP4)
     *   php index.php cron finalisasi_video remux 5       (maks. 5 remux, tanpa MP4)
     */
    public function finalisasi_video($mode = 'semua', $maks_remux = null)
    {
        $this->load->model('video_packing_fcd');
        $this->load->library('video_ffmpeg');

        set_time_limit(0);

        $mode = in_array($mode, ['semua', 'remux', 'mp4'], TRUE) ? $mode : 'semua';

        if (!$this->video_ffmpeg->tersedia()) {
            $this->_log('cron_finalisasi_video', [
                'success' => FALSE,
                'mode'    => $mode,
                'pesan'   => 'ffmpeg tidak bisa dijalankan: ' . $this->video_ffmpeg->path_ffmpeg()
                    . ' -- pasang ffmpeg atau isi ffmpeg_path di secrets.php',
            ]);
            return;
        }

        $maks_remux = (int) ($maks_remux !== null ? $maks_remux : $this->input->get('maks'));
        if ($maks_remux <= 0) {
            $maks_remux = 20;
        }
        if ($mode === 'mp4') {
            $maks_remux = 0;
        }

        $ringkas = ['remux_ok' => 0, 'remux_gagal' => 0, 'mp4_ok' => 0, 'mp4_gagal' => 0, 'mp4_dilewati' => FALSE];

        // ---- 1. remux ---------------------------------------------------
        for ($i = 0; $i < $maks_remux; $i++) {
            $row = $this->video_packing_fcd->klaim_finalisasi();
            if (!$row) {
                break;
            }

            $path  = $this->video_packing_fcd->path_berkas($row);
            $hasil = $this->video_ffmpeg->remux_webm($path);

            if ($hasil['sukses']) {
                $update = [
                    'finalisasi'       => 'SELESAI',
                    'finalisasi_at'    => date('Y-m-d H:i:s'),
                    'finalisasi_pesan' => NULL,
                    'ukuran_byte'      => (int) @filesize($path),
                ];
                // Durasi dari ffprobe lebih akurat daripada hitungan browser,
                // apalagi untuk rekaman yang terputus di tengah.
                if ($hasil['durasi'] > 0) {
                    $update['durasi_detik'] = (int) round($hasil['durasi']);
                }
                $this->video_packing_fcd->update_by_id($row->id_videopacking, $update);
                $ringkas['remux_ok']++;
            } else {
                // Berkas hilang tidak akan sembuh dengan diulang; selain itu
                // (mis. sedang diputar CS) dicoba lagi sampai lima kali.
                $percobaan = (int) $row->finalisasi_percobaan;
                $menyerah  = !is_file($path) || $percobaan >= 5;

                $this->video_packing_fcd->update_by_id($row->id_videopacking, [
                    'finalisasi'       => $menyerah ? 'GAGAL' : 'BELUM',
                    'finalisasi_pesan' => substr($hasil['pesan'], 0, 255),
                ]);
                $ringkas['remux_gagal']++;
            }
        }

        // ---- 2. MP4 atas permintaan -------------------------------------
        if ($mode !== 'remux') {
            // Tunggu sebentar kalau kunci sedang dipegang: pemegangnya mungkin
            // sedang menutup putarannya (antrian kosong) dan sebentar lagi lepas,
            // sehingga permintaan yang baru masuk tidak harus menunggu cron
            // berikutnya. Kalau ia sedang mentranscode video panjang, menyerah
            // saja -- ia akan mengambil antrian ini sendiri sesudahnya.
            if (!$this->video_packing_fcd->kunci_transcode_mp4(self::TUNGGU_KUNCI_MP4_DETIK)) {
                $ringkas['mp4_dilewati'] = TRUE;
            } else {
                $ringkas['mp4_dipulihkan'] = $this->video_packing_fcd->pulihkan_mp4_terlantar();
                $mulai_antrian = time();

                // Habiskan antrian, tapi berhenti mengambil baris baru setelah
                // anggaran waktu lewat: task terjadwal dibatasi 2 jam, dan satu
                // transcode bisa sampai BATAS_DETIK_TRANSCODE (1 jam) sendiri.
                while ((time() - $mulai_antrian) < self::ANGGARAN_ANTRIAN_MP4_DETIK) {
                    $row = $this->video_packing_fcd->klaim_mp4();
                    if (!$row) {
                        break;
                    }

                    $this->transcode_satu_mp4($row, $ringkas);
                }

                $this->video_packing_fcd->lepas_kunci_transcode_mp4();
            }
        }

        $ringkas['success'] = ($ringkas['remux_gagal'] + $ringkas['mp4_gagal']) === 0;

        // Cron ini jalan tiap menit; kalau tidak ada video yang disentuh, jangan
        // tulis ke file log -- sebelumnya 1.440 baris "OK: {semua 0}" per hari
        // memenuhi application/logs (~13 MB/bulan). Output ke layar tetap ada.
        $ada_kerja = ($ringkas['remux_ok'] + $ringkas['remux_gagal']
            + $ringkas['mp4_ok'] + $ringkas['mp4_gagal']) > 0;
        $ringkas['mode'] = $mode;
        $this->_log('cron_finalisasi_video', $ringkas, $ada_kerja);
    }

    /** Berapa lama menunggu kunci transcode MP4 yang sedang dipegang proses lain. */
    const TUNGGU_KUNCI_MP4_DETIK = 5;

    /**
     * Setelah lewat ini, pemegang kunci tidak mengambil antrian MP4 baru lagi
     * dan menyerahkannya ke putaran cron berikutnya. 50 menit + transcode
     * terakhir maks. 60 menit masih di bawah batas 2 jam task terjadwal.
     */
    const ANGGARAN_ANTRIAN_MP4_DETIK = 50 * 60;

    /**
     * Transcode satu baris yang sudah diklaim (mp4_status = PROSES) dan catat
     * hasilnya. Sumber yang hilang tidak akan sembuh dengan diulang; kegagalan
     * lain dikembalikan ke antrian sampai tiga percobaan.
     */
    /**
     * Sinkron foto produk ke folder lokal (foto_produk_dir, bawaan C:/foto-produk/)
     * dan catat nama berkasnya di tblsku.foto_lokal -- lihat helper foto_sku.
     *
     * tblsku.link_foto menunjuk ke object storage Jubelio, jadi foto di layar
     * packer/retur/QC hilang saat internet putus. Browser tetap mencoba URL asli
     * dulu; salinan lokal hanya cadangan. Method ini, per URL unik:
     *   - berkas sudah ada  -> pastikan foto_lokal semua SKU ber-URL itu = nama berkas
     *   - belum ada         -> unduh (curl_multi), tulis .part lalu rename, set foto_lokal
     *   - 404/410           -> tandai <nama>.tidakada, kosongkan foto_lokal
     *   - gagal lain        -> dicoba lagi di putaran berikutnya
     * Idempoten dan aman dijalankan berulang; nama berkas = md5(url).ext, jadi
     * SKU yang fotonya diganti otomatis mendapat berkas baru. Satu putaran
     * dibatasi $maks_detik; kunci berkas mencegah dua putaran bersamaan.
     *
     *   php index.php cron sinkron_foto_sku            (maks. 25 menit, 6 paralel)
     *   php index.php cron sinkron_foto_sku 3600 8     (maks. 1 jam, 8 paralel)
     */
    public function sinkron_foto_sku($maks_detik = null, $paralel = null)
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $maks_detik = (int) ($maks_detik !== null ? $maks_detik : $this->input->get('maks_detik'));
        $paralel    = (int) ($paralel !== null ? $paralel : $this->input->get('paralel'));
        if ($maks_detik <= 0) {
            $maks_detik = 1500;
        }
        $paralel = max(1, min(16, $paralel ?: 6));

        $dir = foto_sku_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, TRUE)) {
            $this->_log('cron_sinkron_foto_sku', ['success' => FALSE, 'pesan' => "Folder $dir tidak bisa dibuat"]);
            return;
        }

        // Kunci: satu putaran pada satu waktu (task harian vs. jalan manual).
        $kunci = fopen(APPPATH . 'cache/sinkron_foto_sku.lock', 'c');
        if (!$kunci || !flock($kunci, LOCK_EX | LOCK_NB)) {
            $this->_log('cron_sinkron_foto_sku', ['success' => TRUE, 'pesan' => 'Putaran lain masih berjalan, lewati'], FALSE);
            return;
        }

        $mulai   = microtime(true);
        $ringkas = ['total_url' => 0, 'sudah_ada' => 0, 'tidak_ada' => 0, 'diunduh' => 0, 'gagal' => 0,
                    'db_diperbarui' => 0, 'sisa' => 0, 'byte' => 0, 'detik' => 0, 'habis_waktu' => FALSE,
                    'folder' => $dir, 'contoh_gagal' => []];

        // fl = gabungan nilai foto_lokal semua SKU yang memakai URL ini; kalau
        // semuanya sudah = nama berkas, GROUP_CONCAT DISTINCT menghasilkan tepat nama itu.
        $rows = $this->db->query(
            "SELECT link_foto, GROUP_CONCAT(DISTINCT COALESCE(foto_lokal, '')) AS fl
             FROM tblsku WHERE link_foto LIKE 'http%' GROUP BY link_foto"
        )->result();
        $antrian = [];
        foreach ($rows as $r) {
            $url  = trim($r->link_foto);
            $nama = foto_sku_nama_berkas($url);
            if ($nama === '') {
                continue;
            }
            $ringkas['total_url']++;
            if (is_file($dir . $nama)) {
                $ringkas['sudah_ada']++;
                if ($r->fl !== $nama) {
                    $ringkas['db_diperbarui'] += $this->catat_foto_lokal($r->link_foto, $nama);
                }
            } elseif (is_file($dir . $nama . '.tidakada')) {
                $ringkas['tidak_ada']++;
                if ($r->fl !== '') {
                    $ringkas['db_diperbarui'] += $this->catat_foto_lokal($r->link_foto, NULL);
                }
            } else {
                $antrian[$nama] = $r->link_foto;
            }
        }
        unset($rows);

        foreach (array_chunk($antrian, $paralel, TRUE) as $batch) {
            if (microtime(true) - $mulai > $maks_detik) {
                $ringkas['habis_waktu'] = TRUE;
                break;
            }

            $mh = curl_multi_init();
            $ch = [];
            foreach ($batch as $nama => $url) {
                $c = curl_init(trim($url));
                curl_setopt_array($c, [
                    CURLOPT_RETURNTRANSFER => TRUE,
                    CURLOPT_FOLLOWLOCATION => TRUE,
                    CURLOPT_MAXREDIRS      => 3,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT        => 45,
                    CURLOPT_USERAGENT      => 'IRESIS-sinkron-foto-sku/1.0',
                ]);
                curl_multi_add_handle($mh, $c);
                $ch[$nama] = $c;
            }
            do {
                $status = curl_multi_exec($mh, $aktif);
                if ($aktif) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($aktif && $status === CURLM_OK);

            foreach ($ch as $nama => $c) {
                $body = curl_multi_getcontent($c);
                $kode = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
                $tipe = (string) curl_getinfo($c, CURLINFO_CONTENT_TYPE);
                $err  = curl_error($c);
                curl_multi_remove_handle($mh, $c);
                curl_close($c);

                if ($kode === 200 && $body !== '' && $body !== FALSE
                    && (stripos($tipe, 'image/') === 0 || $this->terlihat_gambar($body))) {
                    // Tulis ke .part dulu, lalu rename, supaya pembaca tidak dapat berkas setengah.
                    if (file_put_contents($dir . $nama . '.part', $body) !== FALSE
                        && rename($dir . $nama . '.part', $dir . $nama)) {
                        $ringkas['diunduh']++;
                        $ringkas['byte'] += strlen($body);
                        $ringkas['db_diperbarui'] += $this->catat_foto_lokal($batch[$nama], $nama);
                        continue;
                    }
                    $err = 'gagal menulis berkas';
                } elseif ($kode === 404 || $kode === 410) {
                    @touch($dir . $nama . '.tidakada');
                    $ringkas['tidak_ada']++;
                    $ringkas['db_diperbarui'] += $this->catat_foto_lokal($batch[$nama], NULL);
                    continue;
                }

                $ringkas['gagal']++;
                if (count($ringkas['contoh_gagal']) < 5) {
                    $ringkas['contoh_gagal'][] = "HTTP $kode " . ($err ?: $tipe) . ' <- ' . $batch[$nama];
                }
            }
            curl_multi_close($mh);
        }

        $ringkas['sisa']    = max(0, $ringkas['total_url'] - $ringkas['sudah_ada'] - $ringkas['tidak_ada'] - $ringkas['diunduh']);
        $ringkas['detik']   = round(microtime(true) - $mulai, 1);
        $ringkas['success'] = TRUE;

        flock($kunci, LOCK_UN);
        fclose($kunci);

        $this->_log('cron_sinkron_foto_sku', $ringkas,
            $ringkas['diunduh'] > 0 || $ringkas['gagal'] > 0 || $ringkas['db_diperbarui'] > 0);
    }

    /**
     * Salin data prod ke database arsip (superset) — Task Scheduler
     * "IRESIS - Arsip harian" tiap 01.00 via scripts/arsip_harian_senyap.vbs.
     *   php index.php cron arsip_harian                → cek skema + sinkron + laporan
     *   php index.php cron arsip_harian cek_skema      → hanya samakan struktur
     *   php index.php cron arsip_harian sinkron 600    → sinkron maks 600 detik (muat awal bertahap)
     *   php index.php cron arsip_harian laporan        → hanya hitung resi lewat retensi
     * Tidak ada DELETE di prod pada tahap ini. Setelan: application/config/arsip.php;
     * penjelasan alur & tahapan: docs/ARSIP_DATA.md.
     */
    public function arsip_harian($tahap = 'semua', $maks_detik = null)
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $tahap = $tahap ?: $this->input->get('tahap');
        $tahap = in_array($tahap, array('semua', 'cek_skema', 'sinkron', 'laporan')) ? $tahap : 'semua';
        $maks_detik = (int) ($maks_detik !== null ? $maks_detik : $this->input->get('maks_detik'));

        $this->load->model('Arsip_fcd');
        $hasil = $this->Arsip_fcd->jalankan($tahap, $maks_detik ?: null);

        // Tiap baris sudah membawa jam kejadiannya (dari model); tanggal ditambah di sini.
        foreach ($hasil['log'] as $baris) {
            echo date('Y-m-d') . " $baris\n";
        }

        $ringkas = array(
            'success' => $hasil['success'], 'tahap' => $tahap, 'durasi_detik' => $hasil['durasi_detik'],
            'tabel_selesai' => isset($hasil['sinkron']) ? count($hasil['sinkron']['selesai']) : 0,
            'tabel_gagal'   => isset($hasil['sinkron']) ? array_keys($hasil['sinkron']['gagal']) : array(),
            'skema_beda'    => isset($hasil['skema']) ? array_keys($hasil['skema']['beda']) : array(),
            'terpotong'     => !empty($hasil['sinkron']['terpotong']),
            'resi_lewat_retensi' => isset($hasil['purna_perkiraan']['resi_lewat_retensi']) ? $hasil['purna_perkiraan']['resi_lewat_retensi'] : null,
        );
        if (isset($hasil['pesan'])) {
            $ringkas['pesan'] = $hasil['pesan'];
        }
        $this->_log('cron_arsip_harian', $ringkas);
    }

    /**
     * Purna: pindahkan keluarga resi > retensi (config arsip `retensi_hari`)
     * dari prod ke arsip — satu-satunya tugas yang menjalankan DELETE di prod.
     *   php index.php cron arsip_purna                    → UJI: semua langkah kecuali DELETE, laporkan jumlah
     *   php index.php cron arsip_purna uji 300            → uji maks 300 detik
     *   php index.php cron arsip_purna jalankan 600 2000  → HAPUS sungguhan, maks 600 dtk / 2.000 resi
     *   php index.php cron arsip_purna jalankan           → HAPUS sungguhan sampai habis / batas waktu config
     * Ditolak gerbang keselamatan bila backup arsip atau sinkron terakhir > 36 jam,
     * atau skema prod-arsip beda. Rincian: docs/ARSIP_DATA.md §4c.
     */
    public function arsip_purna($mode = 'uji', $maks_detik = null, $maks_resi = null)
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $mode       = $mode ?: $this->input->get('mode');
        $uji        = ($mode !== 'jalankan');
        $maks_detik = (int) ($maks_detik !== null ? $maks_detik : $this->input->get('maks_detik'));
        $maks_resi  = (int) ($maks_resi !== null ? $maks_resi : $this->input->get('maks_resi'));

        $this->load->model('Arsip_fcd');
        $hasil = $this->Arsip_fcd->purna($maks_detik ?: null, $maks_resi, $uji);

        foreach ($hasil['log'] as $baris) {
            echo date('Y-m-d') . " $baris\n";
        }
        $ringkas = array(
            'success' => $hasil['success'], 'mode' => $uji ? 'uji' : 'jalankan', 'durasi_detik' => $hasil['durasi_detik'],
            'resi' => $hasil['resi'], 'batch' => $hasil['batch'], 'baris' => array_filter($hasil['baris']),
            'khusus' => $hasil['khusus'],
        );
        if (!empty($hasil['pesan'])) {
            $ringkas['pesan'] = $hasil['pesan'];
        }
        $this->_log('cron_arsip_purna', $ringkas);
    }

    /**
     * OPTIMIZE TABLE tabel-tabel besar prod (config arsip `optimasi_tabel`) agar
     * ruang disk yang dilepas purna benar-benar kembali. Task "IRESIS - Optimasi
     * tabel" 22.30 tanggal 1 tiap bulan; manual:
     *   php index.php cron optimasi_tabel            → semua tabel di config (tolak di jam kerja)
     *   php index.php cron optimasi_tabel paksa      → abaikan batas jam kerja
     *   php index.php cron optimasi_tabel "" tblkpi  → satu tabel saja
     * InnoDB menjalankannya sebagai ALTER TABLE ... FORCE (online, tapi metadata
     * lock di awal/akhir) — jangan di jam kerja.
     */
    public function optimasi_tabel($paksa = '', $hanya = '')
    {
        set_time_limit(0);
        ini_set('memory_limit', '256M');

        $this->config->load('arsip', TRUE);
        $cfg   = $this->config->item('arsip');
        $paksa = ($paksa === 'paksa') || $this->input->get('paksa');
        $hanya = $hanya ?: (string) $this->input->get('tabel');
        $jam   = (int) date('G');

        if (!$paksa && $jam >= (int) $cfg['optimasi_jam_mulai'] && $jam < (int) $cfg['optimasi_jam_selesai']) {
            $this->_log('cron_optimasi_tabel', array('success' => FALSE,
                'pesan' => "Ditolak: jam $jam masih jam kerja ({$cfg['optimasi_jam_mulai']}-{$cfg['optimasi_jam_selesai']}); pakai 'paksa' bila yakin"));
            return;
        }

        $daftar = $hanya !== '' ? array($hanya) : $cfg['optimasi_tabel'];
        $db     = $this->db->database;
        $dir    = NULL;
        $r      = $this->db->query("SELECT @@datadir d")->row();
        if ($r && $r->d) {
            $dir = rtrim(str_replace('\\', '/', $r->d), '/') . '/' . $db . '/';
        }

        $debug_lama = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $this->db->query("SET SESSION wait_timeout = 28800");

        $hasil  = array();
        $gagal  = array();
        $t_awal = microtime(TRUE);
        foreach ($daftar as $t) {
            $sebelum = $this->ukuran_tabel($db, $t, $dir);
            if ($sebelum === NULL) {
                $gagal[$t] = 'tabel tidak ada';
                echo date('Y-m-d H:i:s') . "  $t: tabel tidak ada\n";
                continue;
            }
            $t0 = microtime(TRUE);
            try {
                $q = $this->db->query("OPTIMIZE TABLE `$db`.`$t`");
                $baris = $q ? $q->result_array() : array();
            } catch (Throwable $e) {
                $q = FALSE;
                $baris = array(array('Msg_type' => 'error', 'Msg_text' => $e->getMessage()));
            }
            $detik = round(microtime(TRUE) - $t0, 1);
            $pesan = array();
            $error = FALSE;
            foreach ($baris as $b) {
                // InnoDB selalu membalas "Table does not support optimize, doing recreate + analyze instead" — itu normal.
                if (isset($b['Msg_type']) && strtolower($b['Msg_type']) === 'error') {
                    $error = TRUE;
                }
                if (isset($b['Msg_text']) && stripos($b['Msg_text'], 'does not support optimize') === FALSE) {
                    $pesan[] = $b['Msg_type'] . ': ' . $b['Msg_text'];
                }
            }
            $sesudah = $this->ukuran_tabel($db, $t, $dir);
            $hasil[$t] = array('sebelum_mb' => $sebelum, 'sesudah_mb' => $sesudah, 'detik' => $detik, 'pesan' => implode('; ', $pesan));
            if ($q === FALSE || $error) {
                $gagal[$t] = implode('; ', $pesan);
            }
            echo date('Y-m-d H:i:s') . sprintf("  %-28s %8.1f MB -> %8.1f MB  %6.1f dtk  %s\n", $t, $sebelum, $sesudah, $detik,
                ($q === FALSE || $error) ? 'GAGAL ' . implode('; ', $pesan) : 'OK');
        }
        $this->db->db_debug = $debug_lama;

        $total_sebelum = $total_sesudah = 0;
        foreach ($hasil as $h) {
            $total_sebelum += $h['sebelum_mb'];
            $total_sesudah += (float) $h['sesudah_mb'];
        }
        $this->_log('cron_optimasi_tabel', array(
            'success' => empty($gagal), 'tabel' => count($hasil), 'gagal' => $gagal,
            'sebelum_mb' => round($total_sebelum, 1), 'sesudah_mb' => round($total_sesudah, 1),
            'hemat_mb' => round($total_sebelum - $total_sesudah, 1), 'durasi_detik' => round(microtime(TRUE) - $t_awal, 1),
        ));
    }

    /** Ukuran tabel dalam MB: berkas .ibd di disk bila terbaca, kalau tidak data+indeks dari information_schema. NULL bila tabel tidak ada. */
    private function ukuran_tabel($db, $t, $dir)
    {
        $r = $this->db->query("SELECT data_length + index_length b FROM information_schema.tables
            WHERE table_schema = ? AND table_name = ?", array($db, $t))->row();
        if (!$r) {
            return NULL;
        }
        clearstatcache();
        if ($dir && is_file($dir . $t . '.ibd')) {
            $f = @filesize($dir . $t . '.ibd');
            if ($f !== FALSE) {
                return round($f / 1048576, 1);
            }
        }
        return round((int) $r->b / 1048576, 1);
    }

    /**
     * Diagnostik: status satu resi terhadap arsip, dan tarik balik ke prod bila
     * hanya ada di arsip (perilaku sama persis dengan helper pastikan_resi_live()
     * yang dipanggil alur retur/CS).
     *   php index.php cron cek_resi_live JX1234567890
     */
    public function cek_resi_live($noresi = '')
    {
        $noresi = trim((string) ($noresi !== '' ? $noresi : $this->input->get('noresi')));
        if ($noresi === '') {
            echo "Pakai: php index.php cron cek_resi_live <noresi>\n";
            return;
        }
        $this->load->helper('arsip');
        $t0     = microtime(TRUE);
        $status = pastikan_resi_live($noresi);
        $ket    = array(
            'live'      => 'ada di prod (tidak perlu ditarik)',
            'ditarik'   => 'hanya ada di arsip -> keluarga resi DISALIN ke prod',
            'tidak_ada' => 'tidak ada di prod maupun arsip',
            'lewati'    => 'dilewati (noresi kosong / Mode Arsip / arsip tidak diatur)',
            'gagal'     => 'GAGAL -- lihat iresis_arsip._arsip_log tahap tarik_balik',
        );
        printf("%s: %s (%s) %.1f ms\n", $noresi, $status, isset($ket[$status]) ? $ket[$status] : '?', (microtime(TRUE) - $t0) * 1000);
    }

    /**
     * Set tblsku.foto_lokal untuk semua SKU yang memakai URL ini (NULL = tidak ada
     * salinan). Hanya baris yang nilainya berbeda yang disentuh; balik jumlahnya.
     */
    private function catat_foto_lokal($link_foto, $nama)
    {
        $this->db->where('link_foto', $link_foto);
        if ($nama === NULL) {
            $this->db->where('foto_lokal IS NOT NULL', NULL, FALSE);
        } else {
            $this->db->group_start()->where('foto_lokal IS NULL', NULL, FALSE)
                     ->or_where('foto_lokal !=', $nama)->group_end();
        }
        $this->db->update('tblsku', ['foto_lokal' => $nama]);
        return (int) $this->db->affected_rows();
    }

    /** Deteksi gambar dari magic bytes bila server tidak mengirim Content-Type image/*. */
    private function terlihat_gambar($body)
    {
        $awal = substr($body, 0, 12);
        return strpos($awal, "\xFF\xD8\xFF") === 0                                  // JPEG
            || strpos($awal, "\x89PNG") === 0                                      // PNG
            || strpos($awal, 'GIF8') === 0                                         // GIF
            || (strpos($awal, 'RIFF') === 0 && substr($awal, 8, 4) === 'WEBP');    // WebP
    }

    private function transcode_satu_mp4($row, array &$ringkas)
    {
        $sumber = $this->video_packing_fcd->path_berkas($row);
        $nama   = $this->video_packing_fcd->nama_mp4_untuk($row);
        $tujuan = $this->video_packing_fcd->path_tulis_untuk($row, Video_packing_fcd::SUBFOLDER_MP4 . '/' . $nama);

        $hasil = $this->video_ffmpeg->ke_mp4($sumber, $tujuan);

        if ($hasil['sukses']) {
            $this->video_packing_fcd->update_by_id($row->id_videopacking, [
                'mp4_status'      => 'SIAP',
                'mp4_nama_file'   => $nama,
                'mp4_ukuran_byte' => (int) $hasil['ukuran'],
                'mp4_selesai_at'  => date('Y-m-d H:i:s'),
                'mp4_pesan'       => NULL,
            ]);
            $ringkas['mp4_ok']++;
            return;
        }

        $menyerah = !is_file($sumber) || (int) $row->mp4_percobaan >= 3;

        $this->video_packing_fcd->update_by_id($row->id_videopacking, [
            'mp4_status' => $menyerah ? 'GAGAL' : 'ANTRI',
            'mp4_pesan'  => substr($hasil['pesan'], 0, 255),
        ]);
        $ringkas['mp4_gagal']++;
    }

    /**
     * Cetak ringkasan tugas cron ke layar dan (opsional) ke file log.
     * Level 'error' dipakai karena log_threshold = 1 hanya meloloskan level itu.
     * $tulis_file = FALSE untuk tugas yang berjalan sangat sering tanpa hasil.
     */
    private function _log($task, $result, $tulis_file = TRUE)
    {
        $status = (isset($result['success']) && $result['success']) ? 'OK' : 'FAIL';
        $detail = is_array($result) ? json_encode($result) : $result;
        $log_line = date('Y-m-d H:i:s') . " [{$task}] {$status}: {$detail}";

        echo $log_line . "\n";
        if ($tulis_file || $status === 'FAIL') {
            log_message('error', $log_line);
        }
    }
}
