<?php

use PhpOffice\PhpSpreadsheet\IOFactory;

class Picker extends MY_Controller
{
    private static $status_cache = array(); // Simple static cache for status IDs
    
    // Clear cache method for debugging
    public function clear_status_cache() {
        self::$status_cache = array();
        echo "Status cache cleared";
    }
    
    function __construct()
    {
        // Diagnosa scan lambat harus mulai SEBELUM parent, supaya lama membuka
        // sesi/koneksi ikut terukur. Lihat helpers/diagnosa_scan_helper.php.
        $diagnosa = isset($GLOBALS['RTR']) && $GLOBALS['RTR']->method === 'save_scan_picker';
        if ($diagnosa) {
            require_once APPPATH . 'helpers/diagnosa_scan_helper.php';
            diag_scan_mulai(function () { return get_instance(); });
        }

        parent::__construct();

        if ($diagnosa) {
            $this->db->save_queries = TRUE;
        }

        $this->load->model('picking_fcd');
        $this->load->model('employee_fcd');
        $this->load->model('Notification');

        // Waktu respons scan picker ikut dicatat ke logs/waktu_packer.log
        // (mati bawaan, ikut saklar 'waktu_packer_aktif' di secrets.php).
        $this->load->helper('waktu_packer');
        waktu_packer_pasang($this, ['save_scan_picker']);

        if ($diagnosa) {
            diag_tahap('konstruktor', $this->db);
        }
    }

    public function scan_picker()
    {
        $this->load->model('kpi_fcd');
        
        // Optimize: Load data in parallel
        $data['list_picker'] = $this->picking_fcd->get_picker('AKTIF')->result_array();
        
        // Get total scan with fallback
        $total_scan_result = $this->picking_fcd->get_total_scan_user($this->data['user']['id_user'])->row();
        $data['total_scan'] = $total_scan_result ? $total_scan_result->total_scan : 0;
        
        // Ambil data status performa untuk PICKER
        $list_status_performa_raw = $this->kpi_fcd->get_status_performa_by_kategori('PICKER')->result_array();
        $data['list_status_performa'] = $list_status_performa_raw;

        $this->show($data);
    }

    public function save_scan_picker()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        // Barcode yang discan boleh no resi atau no pesanan.
        $this->load->model('receipt_fcd');
        $scan = $this->receipt_fcd->resi_dari_scan($this->input->post('noresi'));
        if ($scan['ganda']) {
            $this->make_ajax_response(400, $this->receipt_fcd->pesan_pesanan_ganda($scan['noresi'], $scan['ganda']), ['EXCEPTION_CODE' => 'ORDER_AMBIGUOUS']);
        }
        $noresi = $scan['noresi'];
        if (function_exists('diag_tahap')) diag_tahap('cari_resi', $this->db);

        $picking['noresi'] = $noresi;
        $picking['yangambil_pegawai'] = $this->input->post('id_pegawaipicker');
        $picking['pending'] = '';
        
        $status_performa_code = $this->input->post('status_performa');

        /*
         * Status performa hanya diurus ke DB kalau BERUBAH dari yang tersimpan
         * di session.
         *
         * Dulu tiap scan menjalankan get_status_id_by_name() lalu
         * log_status_performa() -- padahal dropdown status di layar praktis
         * tidak pernah diubah di tengah sesi picking, jadi yang ditulis selalu
         * sama dengan yang sudah ada. Ongkosnya 4 query per scan, 2 di antaranya
         * UPDATE, cuma untuk menegaskan ulang nilai yang tidak berubah.
         *
         * Static cache self::$status_cache tidak pernah menolong: dengan mod_php
         * state PHP dimulai ulang tiap request, jadi cache-nya selalu kosong
         * saat dibaca.
         *
         * Datanya tidak hilang. Kalau picker benar-benar mengganti mode, cabang
         * else di bawah tetap jalan pada scan pertama setelah perubahan itu.
         * Satu-satunya kolom yang berhenti di-refresh tiap scan adalah
         * jam_login, dan tidak ada kode di aplikasi ini yang membacanya --
         * hanya ditulis, tidak pernah dibaca.
         */
        $status_sesi = $this->session->userdata('user_status_performa');
        $kode_sesi   = NULL;
        $id_sesi     = NULL;

        if (is_array($status_sesi)) {
            $kode_sesi = $status_sesi['kode_status'] ?? NULL;
            $id_sesi   = $status_sesi['id_statusperforma'] ?? NULL;
        } elseif (is_object($status_sesi)) {
            $kode_sesi = $status_sesi->kode_status ?? NULL;
            $id_sesi   = $status_sesi->id_statusperforma ?? NULL;
        }

        if (!empty($status_performa_code)) {
            if ($kode_sesi === $status_performa_code && !empty($id_sesi)) {
                // Tidak berubah -- pakai nilai session, tanpa query sama sekali.
                $picking['status_performa_id'] = $id_sesi;
            } else {
                $this->load->model('kpi_fcd');
                $status_id = $this->kpi_fcd->get_status_id_by_name($status_performa_code);

                // Fallback for 1_sku variations
                if (!$status_id && (strtoupper($status_performa_code) == '1_SKU' || strtoupper($status_performa_code) == '1_SKU_PICKER')) {
                    $status_id = $this->kpi_fcd->get_status_id_by_name('1_SKU_PICKER');
                }

                if ($status_id) {
                    $picking['status_performa_id'] = $status_id;

                    // CRITICAL FIX: Update active status in tblstatusperforma so reports show correct mode
                    $this->kpi_fcd->log_status_performa($this->data['user']['id_user'], $status_id);

                    // Sync to session
                    $this->session->set_userdata('user_status_performa', [
                        'id_statusperforma' => $status_id,
                        'kode_status' => $status_performa_code
                    ]);
                }
            }
        }

        // Fallback to session if still no status_id
        if (empty($picking['status_performa_id'])) {
            if (!empty($id_sesi)) {
                $picking['status_performa_id'] = $id_sesi;
            }

            if (empty($picking['status_performa_id'])) {
                $this->load->model('kpi_fcd');
                $db_status = $this->kpi_fcd->get_user_status_performa($this->data['user']['id_user']);
                if ($db_status) {
                    $picking['status_performa_id'] = $db_status->id_statusperforma;
                } else {
                    $normal_status_id = $this->kpi_fcd->get_status_id_by_name('NORMAL_PICKER');
                    if ($normal_status_id) {
                        $picking['status_performa_id'] = $normal_status_id;
                    }
                }
            }
        }

        if (function_exists('diag_tahap')) diag_tahap('status', $this->db);

        $save = $this->picking_fcd->save($picking, $this->data['user']);

        if (isset($save['error'])) {
            // EXCEPTION_CODE dari Picking_fcd::save() ikut dikirim supaya halaman
            // scan bisa memilih suara sesuai penyebabnya (resi tidak ditemukan vs
            // double scan vs pesanan batal). Sebelumnya data ini dibuang di sini dan
            // JS terpaksa menebak dari teks pesan -- tebakannya meleset karena pesan
            // double berbunyi "sudah di-picker", tidak cocok dengan kata kunci yang
            // dicari, jadi double dan resi tidak ditemukan berbunyi sama.
            $this->make_ajax_response($save['code'], $save['message'], ($save['data'] ?? []) + ['noresi' => $noresi]);
        }

        if ($save['affected_rows'] > 0) {
            // Rincian item sudah ikut dibawa Picking_fcd::save(), yang memang
            // harus membaca isi resi untuk menentukan tipe_resi. Dulu di sini
            // ada query join sendiri untuk resi yang sama persis -- isi resi
            // yang sama dibaca dua kali dalam satu request.
            header('Content-Type: application/json');
            echo json_encode([
                'code' => 201,
                'message' => SUCCESS_SAVE_DATA,
                'noresi' => $noresi,
                'items' => $save['items'] ?? []
            ]);
            exit;
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    public function get_summary_by_picker()
    {
        $id_picker = $this->input->post('id_picker');
        if (empty($id_picker)) {
            $this->make_ajax_response(400, 'ID Picker tidak boleh kosong');
        }

        $this->db->select('dr.sku, SUM(dr.jumlah) as total_qty, dr.no_rak, s.nama_sku');
        $this->db->from('tblresiambilbarang rab');
        $this->db->join('tblprintresi pr', 'pr.id_printresi = rab.id_resi');
        $this->db->join('tbldetailprintresi dr', 'dr.id_resi = pr.id_printresi');
        $this->db->join('tblsku s', 's.id_sku = dr.sku', 'left');
        $this->db->where('rab.yangambil_pegawai', $id_picker);
        $this->db->where('DATE(rab.tanggal_resiambilbarang)', date('Y-m-d'));
        $this->db->group_by('dr.sku, dr.no_rak');
        $this->db->order_by('dr.no_rak', 'ASC');
        $this->db->order_by('total_qty', 'DESC');
        
        $query = $this->db->get();
        $items = $query->result_array();

        // Get total resi count for this picker today
        $this->db->select('COUNT(DISTINCT rab.id_resi) as total_resi');
        $this->db->from('tblresiambilbarang rab');
        $this->db->where('rab.yangambil_pegawai', $id_picker);
        $this->db->where('DATE(rab.tanggal_resiambilbarang)', date('Y-m-d'));
        $resi_count = $this->db->get()->row()->total_resi;

        header('Content-Type: application/json');
        echo json_encode([
            'code' => 200,
            'items' => $items,
            'total_resi' => $resi_count
        ]);
        exit;
    }

    public function save_summary_log()
    {
        $picker_id = $this->input->post('picker_id');
        $total_resi = $this->input->post('total_resi');
        $total_qty = $this->input->post('total_qty');
        $sku_count = $this->input->post('sku_count');
        $summary_data = $this->input->post('summary_data');

        if (empty($summary_data)) {
            $this->make_ajax_response(400, 'Data summary kosong');
        }

        // Create table if not exists (Lazy migration)
        $this->db->query("CREATE TABLE IF NOT EXISTS tblpickingsummarylog (
            id INT AUTO_INCREMENT PRIMARY KEY, 
            picker_id VARCHAR(50), 
            admin_id INT, 
            timestamp DATETIME, 
            total_resi INT, 
            total_qty INT, 
            sku_count INT, 
            summary_data LONGTEXT, 
            INDEX (timestamp)
        )");

        // Admin name for display
        $admin_name = $this->data['user']['name'];

        $data = [
            'picker_id' => $picker_id,
            'admin_id' => $this->data['user']['id_user'],
            'timestamp' => date('Y-m-d H:i:s'),
            'total_resi' => $total_resi,
            'total_qty' => $total_qty,
            'sku_count' => $sku_count,
            'summary_data' => $summary_data // JSON string from JS
        ];

        $this->db->insert('tblpickingsummarylog', $data);

        // Bersihkan log lama di setiap simpan, bukan hanya saat tombol riwayat diklik.
        // Sebelumnya pembersihan hanya ada di get_summary_logs() yang jarang dipanggil,
        // sehingga tabel membengkak ~5 MB/hari (summary_data = JSON besar).
        $this->bersihkan_summary_log_lama();

        $this->make_ajax_response(201, 'Log berhasil disimpan secara terpusat');
    }

    /**
     * Hapus log summary picker yang lebih tua dari 24 jam (hanya itu yang pernah ditampilkan).
     * Dibatasi LIMIT per panggilan supaya tidak pernah ada satu DELETE raksasa di jalur scan
     * picker — kalau ada tumpukan lama, tabel terkuras bertahap di beberapa simpan berikutnya.
     */
    private function bersihkan_summary_log_lama($batas_baris = 100)
    {
        $this->db->where('timestamp <', date('Y-m-d H:i:s', strtotime('-24 hours')));
        $this->db->delete('tblpickingsummarylog', '', $batas_baris);
    }

    public function get_summary_logs()
    {
        $this->bersihkan_summary_log_lama();

        $this->db->select('t.*, p.nama_pegawai as picker_name, u.name as admin_name');
        $this->db->from('tblpickingsummarylog t');
        $this->db->join('tblpegawai p', 'p.id_pegawai = t.picker_id', 'left'); // Menggunakan id_pegawai
        $this->db->join('tbluser u', 'u.id_user = t.admin_id', 'left');
        $this->db->where('t.timestamp >=', date('Y-m-d H:i:s', strtotime('-24 hours')));
        $this->db->order_by('t.timestamp', 'DESC');
        $this->db->limit(50);
        
        $logs = $this->db->get()->result_array();

        header('Content-Type: application/json');
        echo json_encode([
            'code' => 200,
            'logs' => $logs
        ]);
        exit;
    }

    public function scan_picker_summary()
    {
        $this->load->model('kpi_fcd');
        
        $data['list_picker'] = $this->picking_fcd->get_picker('AKTIF')->result_array();
        
        $total_scan_result = $this->picking_fcd->get_total_scan_user($this->data['user']['id_user'])->row();
        $data['total_scan'] = $total_scan_result ? $total_scan_result->total_scan : 0;
        
        $list_status_performa_raw = $this->kpi_fcd->get_status_performa_by_kategori('PICKER')->result_array();
        $data['list_status_performa'] = $list_status_performa_raw;

        $this->show($data, 'picker/scan_picker_summary');
    }

    public function save_scan_picker_summary()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $noresi = $this->input->post('noresi');
        $picking['noresi'] = $noresi;
        $picking['yangambil_pegawai'] = $this->input->post('id_pegawaipicker');
        $picking['pending'] = '';
        
        $status_performa_code = $this->input->post('status_performa');
        
        $status_id = null;
        if (!empty($status_performa_code)) {
            if (!isset(self::$status_cache[$status_performa_code])) {
                $this->load->model('kpi_fcd');
                $status_id = $this->kpi_fcd->get_status_id_by_name($status_performa_code);
                
                // Fallback for 1_sku variations
                if (!$status_id && (strtoupper($status_performa_code) == '1_SKU' || strtoupper($status_performa_code) == '1_SKU_PICKER')) {
                    $status_id = $this->kpi_fcd->get_status_id_by_name('1_SKU_PICKER');
                }
                
                self::$status_cache[$status_performa_code] = $status_id;
            }
            $status_id = self::$status_cache[$status_performa_code];
            if ($status_id) {
                $picking['status_performa_id'] = $status_id;
                
                // CRITICAL FIX: Update active status in tblstatusperforma
                $this->load->model('kpi_fcd');
                $this->kpi_fcd->log_status_performa($this->data['user']['id_user'], $status_id);
                
                // Sync to session
                $this->session->set_userdata('user_status_performa', [
                    'id_statusperforma' => $status_id,
                    'kode_status' => $status_performa_code
                ]);
            }
        }

        // Fallback to session if still no status_id
        if (empty($picking['status_performa_id'])) {
            $user_status = $this->session->userdata('user_status_performa');
            if ($user_status) {
                if (is_object($user_status) && isset($user_status->id_statusperforma)) {
                    $picking['status_performa_id'] = $user_status->id_statusperforma;
                } elseif (is_array($user_status) && isset($user_status['id_statusperforma'])) {
                    $picking['status_performa_id'] = $user_status['id_statusperforma'];
                }
            }
            if (empty($picking['status_performa_id'])) {
                $this->load->model('kpi_fcd');
                $db_status = $this->kpi_fcd->get_user_status_performa($this->data['user']['id_user']);
                if ($db_status) {
                    $picking['status_performa_id'] = $db_status->id_statusperforma;
                } else {
                    $normal_status_id = $this->kpi_fcd->get_status_id_by_name('NORMAL_PICKER');
                    if ($normal_status_id) {
                        $picking['status_performa_id'] = $normal_status_id;
                    }
                }
            }
        }

        $save = $this->picking_fcd->save($picking, $this->data['user']);

        if (isset($save['error'])) {
            // EXCEPTION_CODE ikut dikirim supaya halaman scan bisa memilih suara
            // sesuai penyebabnya (resi tidak ditemukan vs double vs batal), pola
            // sama dengan save_scan_picker().
            $this->make_ajax_response($save['code'], $save['message'], $save['data'] ?? []);
        }

        // Get item details for summary
        $items = [];
        if ($save['affected_rows'] > 0) {
            $this->db->select('dr.sku, dr.jumlah, dr.no_rak, s.nama_sku');
            $this->db->from('tblprintresi pr');
            $this->db->join('tbldetailprintresi dr', 'dr.id_resi = pr.id_printresi');
            $this->db->join('tblsku s', 's.id_sku = dr.sku', 'left');
            $this->db->where('pr.noresi', $noresi);
            $query = $this->db->get();
            $items = $query->result_array();

            echo json_encode(['code' => 201, 'message' => SUCCESS_SAVE_DATA, 'items' => $items, 'noresi' => $noresi]);
            exit;
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    public function scan_picker_preorder()
    {
        $this->load->model('kpi_fcd');
        
        // Optimize: Load data in parallel
        $data['list_picker'] = $this->picking_fcd->get_picker('AKTIF')->result_array();
        
        // Get total scan with fallback
        $total_scan_result = $this->picking_fcd->get_total_scan_preorder_user($this->data['user']['id_user'])->row();
        $data['total_scan'] = $total_scan_result ? $total_scan_result->total_scan : 0;
        
        // Ambil data status performa untuk PICKER
        $list_status_performa_raw = $this->kpi_fcd->get_status_performa_by_kategori('PICKER')->result_array();
        $data['list_status_performa'] = $list_status_performa_raw;

        $this->show($data, 'picker/scan_picker_preorder');
    }

    public function save_scan_picker_preorder()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $picking['noresi'] = $this->input->post('noresi');
        $picking['yangambil_pegawai'] = $this->input->post('id_pegawaipicker');
        $picking['pending'] = '';
        $picking['is_preorder'] = $this->input->post('is_preorder') ?? 0;
        
        // Debug: Tampilkan semua data POST
        $post_data = $this->input->post();
        log_message('debug', 'All POST data: ' . json_encode($post_data));
        
        // Ambil status performa yang dipilih (optimized with static cache)
        $status_performa_code = $this->input->post('status_performa');
        log_message('debug', 'Status performa code dari POST (Preorder): ' . $status_performa_code);
        
        $status_id = null;
        if (!empty($status_performa_code)) {
            // Check static cache first
            if (!isset(self::$status_cache[$status_performa_code])) {
                $this->load->model('kpi_fcd');
                $status_id = $this->kpi_fcd->get_status_id_by_name($status_performa_code);
                
                // Fallback for 1_sku variations
                if (!$status_id && (strtoupper($status_performa_code) == '1_SKU' || strtoupper($status_performa_code) == '1_SKU_PICKER')) {
                    $status_id = $this->kpi_fcd->get_status_id_by_name('1_SKU_PICKER');
                }
                
                self::$status_cache[$status_performa_code] = $status_id;
            }
            
            $status_id = self::$status_cache[$status_performa_code];
            if ($status_id) {
                $picking['status_performa_id'] = $status_id;
                
                // CRITICAL FIX: Update active status in tblstatusperforma
                $this->load->model('kpi_fcd');
                $this->kpi_fcd->log_status_performa($this->data['user']['id_user'], $status_id);
                
                // Sync to session
                $this->session->set_userdata('user_status_performa', [
                    'id_statusperforma' => $status_id,
                    'kode_status' => $status_performa_code
                ]);
            }
        }

        // Fallback to session/database if still no status_id
        if (empty($picking['status_performa_id'])) {
            $user_status = $this->session->userdata('user_status_performa');
            if ($user_status) {
                if (is_object($user_status) && isset($user_status->id_statusperforma)) {
                    $picking['status_performa_id'] = $user_status->id_statusperforma;
                } elseif (is_array($user_status) && isset($user_status['id_statusperforma'])) {
                    $picking['status_performa_id'] = $user_status['id_statusperforma'];
                }
            }
            
            if (empty($picking['status_performa_id'])) {
                $this->load->model('kpi_fcd');
                $db_status = $this->kpi_fcd->get_user_status_performa($this->data['user']['id_user']);
                if ($db_status) {
                    $picking['status_performa_id'] = $db_status->id_statusperforma;
                } else {
                    $normal_status_id = $this->kpi_fcd->get_status_id_by_name('NORMAL_PICKER');
                    if ($normal_status_id) {
                        $picking['status_performa_id'] = $normal_status_id;
                    }
                }
            }
        }

        // Debug: Tampilkan data yang akan disimpan
        log_message('debug', 'Data picking yang akan disimpan: ' . json_encode($picking));
        log_message('debug', 'User data: ' . json_encode($this->data['user']));

        $save = $this->picking_fcd->save($picking, $this->data['user']);

        if (isset($save['error'])) {
            // EXCEPTION_CODE ikut dikirim supaya scan_picker_preorder.php bisa
            // memilih suara sesuai penyebabnya, pola sama dengan save_scan_picker().
            $this->make_ajax_response($save['code'], $save['message'], $save['data'] ?? []);
        }

        if ($save['affected_rows'] > 0) {
            $this->make_ajax_response(201, SUCCESS_SAVE_DATA);
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    public function search_picker()
    {
        $this->show();
    }

    /**
     * Menu TIM RESI -> "Upload Resi Spesial": upload file Excel berisi No
     * Resi sekaligus untuk SATU Nama Picker dengan status performa
     * 1_SKU_PICKER, tanpa scan satu per satu. Dua langkah:
     * validasi_upload_resi_spesial() (baca-saja, tampilkan mana yang
     * valid/tidak) lalu simpan_upload_resi_spesial() (baru menulis, setelah
     * admin konfirmasi).
     */
    public function upload_resi_spesial()
    {
        $data['roster_picker'] = $this->picking_fcd->roster_picker_aktif();
        // Mode Arsip hanya membaca, jadi panel kelola tidak ditampilkan.
        $data['boleh_kelola'] = !$this->session->userdata('mode_arsip') && $this->boleh_kelola_resi_spesial();
        if ($data['boleh_kelola']) {
            $data['daftar']   = $this->picking_fcd->daftar_resi_spesial();
            $data['kandidat'] = $this->picking_fcd->kandidat_resi_spesial();
        }

        $this->show($data);
    }

    /**
     * Panel "Kelola daftar picker" di Upload Resi Spesial: pegawai non-PICKER
     * yang boleh dipilih sebagai Nama Picker.
     */
    public function tambah_resi_spesial_picker()
    {
        $this->ubah_resi_spesial_picker(TRUE);
    }

    public function keluarkan_resi_spesial_picker()
    {
        $this->ubah_resi_spesial_picker(FALSE);
    }

    /** validate() di MY_Controller tidak memeriksa apa pun, jadi dicek di sini. */
    private function boleh_kelola_resi_spesial()
    {
        return $this->boleh_akses_menu('picker/upload-resi-spesial');
    }

    private function boleh_akses_menu($uri)
    {
        $n = $this->db->query("SELECT COUNT(*) n FROM roleaccess r JOIN menu m ON m.id = r.menuid
            WHERE m.uri = ? AND m.isactive = 1 AND r.roleid = ?",
            [$uri, (int) ($this->data['user']['hakakses'] ?? 0)])->row();

        return $n && (int) $n->n > 0;
    }

    private function ubah_resi_spesial_picker($tambah)
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if ($this->session->userdata('mode_arsip')) {
            $this->make_ajax_response(400, 'Mode Arsip hanya untuk membaca. Keluar dari Mode Arsip dulu.');
        }
        if (!$this->boleh_kelola_resi_spesial()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu Upload Resi Spesial');
        }

        $id = $this->input->post('id_pegawai');
        if (!is_string($id) || !ctype_digit($id) || (int) $id <= 0) {
            $this->make_ajax_response(400, 'Pegawai belum dipilih');
        }

        if ($tambah) {
            $status = array_column($this->picking_fcd->kandidat_resi_spesial(), 'status', 'id_pegawai');
            $alasan = [
                'SUDAH'    => 'Pegawai ini sudah ada di daftar',
                'OTOMATIS' => 'Jabatannya PICKER, sudah muncul otomatis',
            ];
            if (!isset($status[$id])) {
                $this->make_ajax_response(400, 'Pegawai tidak ditemukan, tidak aktif, atau namanya tanpa no. absen');
            }
            if ($status[$id] !== 'BISA') {
                $this->make_ajax_response(400, $alasan[$status[$id]]);
            }
        } elseif (!in_array($id, array_column($this->picking_fcd->daftar_resi_spesial(), 'id_pegawai'))) {
            $this->make_ajax_response(400, 'Pegawai ini tidak ada di daftar');
        }

        if (!$this->picking_fcd->set_resi_spesial($id, $tambah, $this->data['user']['id_user'])) {
            $this->make_ajax_response(500, 'Gagal menyimpan ke database');
        }

        $this->make_ajax_response(200, $tambah ? 'Pegawai ditambahkan' : 'Pegawai dikeluarkan dari daftar', [
            'daftar'   => $this->picking_fcd->daftar_resi_spesial(),
            'kandidat' => $this->picking_fcd->kandidat_resi_spesial(),
            'roster'   => $this->picking_fcd->roster_picker_aktif(),
        ]);
    }

    /**
     * Baca file Excel, cocokkan kolom "No Resi", lalu klasifikasikan tiap
     * No Resi TANPA menulis apa pun ke DB -- supaya admin bisa melihat mana
     * yang valid/tidak sebelum menekan Simpan.
     */
    public function validasi_upload_resi_spesial()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        if (!isset($_FILES['resiFile']) || $_FILES['resiFile']['error'] != 0) {
            $this->make_ajax_response(400, 'File tidak ditemukan atau gagal diunggah');
        }

        $ekstensi = strtolower(pathinfo($_FILES['resiFile']['name'], PATHINFO_EXTENSION));
        if (!in_array($ekstensi, ['xlsx', 'xls'], true)) {
            $this->make_ajax_response(400, "Format file .$ekstensi tidak didukung. Unggah file .xlsx atau .xls.");
        }

        ini_set('memory_limit', '3072M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);

        try {
            $reader = IOFactory::createReader(IOFactory::identify($_FILES['resiFile']['tmp_name']));
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($_FILES['resiFile']['tmp_name']);
            $baris = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);
        } catch (Throwable $e) {
            log_message('error', 'Gagal baca file Upload Resi Spesial: ' . $e->getMessage());
            $this->make_ajax_response(400, 'File tidak terbaca sebagai Excel: ' . $e->getMessage());
        }

        if (count($baris) < 2) {
            $this->make_ajax_response(400, 'File kosong atau tidak ada baris data di bawah header');
        }

        // Cari kolom "No Resi" dari baris header (baris pertama), longgar
        // terhadap spasi/huruf besar-kecil -- user boleh menempel apa adanya
        // hasil export Jubelio (kolom No Picklist/SKU/No Pesanan ikut ada
        // tapi tidak dipakai; Picking_fcd::save() sudah menarik sendiri isi
        // resi dari tbldetailprintresi berdasarkan No Resi).
        $header = array_shift($baris);
        $kolom_noresi = null;
        foreach ($header as $kolom => $judul) {
            $judul_bersih = strtolower(trim((string) $judul));
            if ($judul_bersih === 'no resi' || $judul_bersih === 'noresi' || $judul_bersih === 'no. resi') {
                $kolom_noresi = $kolom;
                break;
            }
        }

        if ($kolom_noresi === null) {
            $this->make_ajax_response(400, 'Kolom "No Resi" tidak ditemukan di file. Pastikan baris pertama berisi header kolom, salah satunya "No Resi".');
        }

        // Kumpulkan No Resi per baris file (urutan dipertahankan untuk
        // deteksi duplikat), lalu unik-kan untuk query ke DB.
        $noresi_per_baris = [];
        foreach ($baris as $row) {
            $nilai = trim((string) ($row[$kolom_noresi] ?? ''));
            if ($nilai === '') continue;
            $noresi_per_baris[] = $nilai;
        }

        if (empty($noresi_per_baris)) {
            $this->make_ajax_response(400, 'Tidak ada No Resi terisi di file');
        }

        $hitung = array_count_values($noresi_per_baris);
        $noresi_unik = array_keys($hitung);

        $klasifikasi = $this->picking_fcd->cek_batch_noresi($noresi_unik);

        // Duplikat di dalam file dipisah dari tidak valid DB (NOT_FOUND/
        // ALREADY_PICKED/dll) supaya tampilan validasi bisa membedakan "ini
        // salah tempel 2x" dari "ini memang bermasalah di sistem".
        $valid = [];
        $tidak_valid = [];
        $duplikat = [];
        $sudah_tersimpan = [];
        foreach ($noresi_unik as $noresi) {
            if ($hitung[$noresi] > 1) {
                $duplikat[] = ['noresi' => $noresi, 'alasan' => 'Muncul ' . $hitung[$noresi] . 'x di file'];
                continue;
            }

            $status = $klasifikasi[$noresi]['status'] ?? 'NOT_FOUND';
            if ($status === 'OK') {
                $valid[] = $noresi;
            } else {
                $tidak_valid[] = ['noresi' => $noresi, 'alasan' => $klasifikasi[$noresi]['alasan']];
                if ($status === 'ALREADY_PICKED') {
                    $sudah_tersimpan[] = $noresi;
                }
            }
        }

        $this->make_ajax_response(200, 'Validasi selesai', [
            'total_baris'       => count($noresi_per_baris),
            'total_unik'        => count($noresi_unik),
            'total_valid'       => count($valid),
            'total_tidak_valid' => count($tidak_valid),
            'total_duplikat'    => count($duplikat),
            'valid'             => $valid,
            'tidak_valid'       => $tidak_valid,
            'duplikat'          => $duplikat,
            'sudah_tersimpan'   => $sudah_tersimpan,
        ]);
    }

    /**
     * Simpan resi yang sudah dikonfirmasi admin dari hasil
     * validasi_upload_resi_spesial(). Status performa DIPAKSA ke
     * 1_SKU_PICKER di server -- bukan dipercaya dari client -- sesuai tujuan
     * menu ini (upload batch picking 1 SKU). Setiap baris tetap lewat
     * Picking_fcd::save() yang sama dengan scan manual, jadi aturan
     * double-scan/batal/selesai divalidasi ULANG di sini (bukan cuma
     * mengandalkan pratinjau) untuk menutup celah balapan dengan scan lain
     * yang terjadi di antara validasi dan klik Simpan.
     */
    public function simpan_upload_resi_spesial()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $id_pegawaipicker = $this->input->post('id_pegawaipicker');
        // Daftar resi datang sebagai satu string JSON (bukan array POST) agar
        // tidak terpotong max_input_vars=1000 milik PHP.
        $list_noresi = json_decode((string) $this->input->post('list_noresi'), true);
        $jumlah_dikirim = (int) $this->input->post('jumlah_dikirim');

        if (empty($id_pegawaipicker)) {
            $this->make_ajax_response(400, 'Nama Picker belum dipilih');
        }

        if (empty($list_noresi) || !is_array($list_noresi)) {
            $this->make_ajax_response(400, 'Tidak ada No Resi yang dikonfirmasi untuk disimpan');
        }

        // Pengaman: jumlah yang diterima harus sama dengan yang dikirim klien,
        // supaya tidak ada lagi pemotongan diam-diam.
        if ($jumlah_dikirim !== count($list_noresi)) {
            $this->make_ajax_response(400, 'Jumlah resi yang diterima server (' . count($list_noresi) . ') tidak sama dengan yang dikirim (' . $jumlah_dikirim . '). Tidak ada yang disimpan; coba lagi.');
        }

        $this->load->model('kpi_fcd');
        $status_id = $this->kpi_fcd->get_status_id_by_name('1_SKU_PICKER');
        if (empty($status_id)) {
            $this->make_ajax_response(500, 'Status performa 1_SKU_PICKER tidak ditemukan di master data');
        }

        ini_set('memory_limit', '3072M');
        ini_set('max_execution_time', 0);
        set_time_limit(0);

        $berhasil = [];
        $gagal = [];
        $ringkasan = [];

        // History batch (menu Update Picker Spesial). Header dibuat saat resi
        // pertama berhasil, dan tiap resi dicatat begitu tersimpan, supaya
        // upload yang terputus di tengah tetap punya history.
        $this->load->model('resi_spesial_batch_fcd');
        $nama_file = $this->input->post('nama_file');
        $nama_file = is_string($nama_file) ? mb_substr(trim($nama_file), 0, 200) : '';
        $id_batch = null;
        $tercatat = 0;

        foreach ($list_noresi as $noresi) {
            $noresi = trim((string) $noresi);
            if ($noresi === '') continue;

            $picking = [
                'noresi'             => $noresi,
                'yangambil_pegawai'  => $id_pegawaipicker,
                'pending'            => '',
                'status_performa_id' => $status_id,
            ];

            $save = $this->picking_fcd->save($picking, $this->data['user']);

            if (isset($save['error'])) {
                $gagal[] = ['noresi' => $noresi, 'alasan' => $save['message']];
                continue;
            }

            if ($save['affected_rows'] > 0) {
                $berhasil[] = $noresi;
                if ($id_batch === null) {
                    $id_batch = $this->resi_spesial_batch_fcd->buat_batch($id_pegawaipicker, $status_id, $nama_file,
                        count($list_noresi), $this->data['user']['id_user']);
                }
                if ($id_batch && $this->resi_spesial_batch_fcd->tambah_resi($id_batch, $save['id_resi'], $noresi)) {
                    $tercatat++;
                }
                // Agregat Rak/SKU/Qty untuk cetak thermal (sama dengan summary Scan Resi Picker).
                foreach ($save['items'] ?? [] as $item) {
                    $rak = !empty($item['no_rak']) ? $item['no_rak'] : 'NO_RAK';
                    $sku = $item['sku'];
                    $qty = ((int) $item['jumlah']) ?: 1;
                    $kunci = $rak . '|' . $sku;
                    if (!isset($ringkasan[$kunci])) {
                        $ringkasan[$kunci] = ['rak' => $rak, 'sku' => $sku, 'qty' => 0];
                    }
                    $ringkasan[$kunci]['qty'] += $qty;
                }
            } else {
                $gagal[] = ['noresi' => $noresi, 'alasan' => NOTHING_TO_SAVE];
            }
        }

        $this->make_ajax_response(201, 'Upload Resi Spesial selesai diproses', [
            'id_batch'       => $id_batch ?: null,
            'history_lengkap' => $tercatat === count($berhasil),
            'ringkasan'      => array_values($ringkasan),
            'waktu_upload'   => date('Y-m-d H:i:s'),
            'total_hari_ini' => $this->picking_fcd->total_resi_hari_ini($id_pegawaipicker, $status_id),
            'total_diminta'  => count($list_noresi),
            'total_berhasil' => count($berhasil),
            'total_gagal'    => count($gagal),
            'berhasil'       => $berhasil,
            'gagal'          => $gagal,
        ]);
    }

    /**
     * Cetak ulang ringkasan untuk resi yang SUDAH tersimpan lewat Upload Resi
     * Spesial (mis. admin lupa klik Cetak Ringkasan). Baca-saja: tidak ada
     * resi yang disimpan ulang, jadi aturan anti-duplikat tetap utuh.
     */
    public function ringkasan_resi_spesial()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $id_pegawaipicker = $this->input->post('id_pegawaipicker');
        $list_noresi = json_decode((string) $this->input->post('list_noresi'), true);

        if (empty($id_pegawaipicker)) {
            $this->make_ajax_response(400, 'Nama Picker belum dipilih');
        }
        if (empty($list_noresi) || !is_array($list_noresi)) {
            $this->make_ajax_response(400, 'Tidak ada No Resi untuk dicetak ulang');
        }

        $list_noresi = array_values(array_unique(array_filter(array_map(function ($n) {
            return trim((string) $n);
        }, $list_noresi), 'strlen')));

        $this->load->model('kpi_fcd');
        $status_id = $this->kpi_fcd->get_status_id_by_name('1_SKU_PICKER');
        if (empty($status_id)) {
            $this->make_ajax_response(500, 'Status performa 1_SKU_PICKER tidak ditemukan di master data');
        }

        $hasil = $this->picking_fcd->ringkasan_resi_tersimpan($list_noresi, $id_pegawaipicker, $status_id);

        if (empty($hasil['cocok'])) {
            $this->make_ajax_response(400, 'Tidak ada resi yang cocok untuk dicetak ulang (harus tersimpan atas nama picker yang dipilih, status 1_SKU_PICKER, dalam 24 jam terakhir)');
        }

        $this->make_ajax_response(200, 'Ringkasan cetak ulang siap', [
            'ringkasan'      => $hasil['ringkasan'],
            'waktu_upload'   => $hasil['waktu_upload'],
            'total_hari_ini' => $this->picking_fcd->total_resi_hari_ini($id_pegawaipicker, $status_id),
            'total_berhasil' => count($hasil['cocok']),
            'total_ditolak'  => count($hasil['ditolak']),
            'ditolak'        => $hasil['ditolak'],
        ]);
    }

    /**
     * Menu TIM RESI -> "Update Picker Spesial": history per batch Upload Resi
     * Spesial, dan ganti nama picker satu batch sekaligus.
     */
    public function update_picker_spesial()
    {
        if (!$this->boleh_akses_update_picker_spesial()) {
            $this->show(['boleh' => FALSE]);
            return;
        }

        $this->show([
            'boleh'      => TRUE,
            'boleh_ubah' => !$this->session->userdata('mode_arsip'),
            'roster'     => $this->picking_fcd->roster_picker_aktif(),
        ]);
    }

    private function boleh_akses_update_picker_spesial()
    {
        return $this->boleh_akses_menu('picker/update-picker-spesial');
    }

    /** Pintu bersama endpoint AJAX menu ini. */
    private function wajib_post_update_picker_spesial()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->boleh_akses_update_picker_spesial()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu Update Picker Spesial');
        }
        $this->load->model('resi_spesial_batch_fcd');
    }

    private function post_angka($nama)
    {
        $nilai = $this->input->post($nama);

        return is_string($nilai) && ctype_digit($nilai) ? (int) $nilai : 0;
    }

    public function data_batch_resi_spesial()
    {
        $this->wajib_post_update_picker_spesial();

        $tanggal = function ($nama, $bawaan) {
            $v = $this->input->post($nama);
            return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $bawaan;
        };
        $dari = $tanggal('dari', date('Y-m-d', strtotime('-6 days')));
        $sampai = $tanggal('sampai', date('Y-m-d'));
        $cari = $this->input->post('cari');
        $cari = is_string($cari) ? mb_substr(trim($cari), 0, 100) : '';

        $rows = $this->resi_spesial_batch_fcd->daftar($dari, $sampai, $cari);
        if ($rows === FALSE) {
            $this->make_ajax_response(500, 'History batch tidak terbaca');
        }

        $this->make_ajax_response(200, 'OK', ['batch' => $rows]);
    }

    public function detail_batch_resi_spesial()
    {
        $this->wajib_post_update_picker_spesial();
        $this->kirim_detail_batch($this->post_angka('id_batch'), 200, 'OK');
    }

    private function kirim_detail_batch($id_batch, $code, $pesan, array $tambahan = [])
    {
        $detail = $this->resi_spesial_batch_fcd->detail($id_batch);
        if ($detail === FALSE) {
            $this->make_ajax_response(500, 'History batch tidak terbaca');
        }
        if ($detail === null) {
            $this->make_ajax_response(404, 'Batch tidak ditemukan');
        }

        $pegawai = $this->db->query('SELECT nama_pegawai FROM tblpegawai WHERE kode_pegawai = ?',
            [(int) $detail['batch']['id_pegawaipicker']])->row();
        $detail['batch']['nama_pegawai'] = $pegawai ? $pegawai->nama_pegawai : '-';

        $this->make_ajax_response($code, $pesan, $tambahan + $detail);
    }

    public function ganti_picker_batch_resi_spesial()
    {
        $this->wajib_post_update_picker_spesial();
        if ($this->session->userdata('mode_arsip')) {
            $this->make_ajax_response(400, 'Mode Arsip hanya untuk membaca. Keluar dari Mode Arsip dulu.');
        }

        $id_batch = $this->post_angka('id_batch');
        $picker_lama = $this->post_angka('picker_lama');
        $picker_baru = $this->post_angka('id_pegawaipicker');
        if (!$id_batch || !$picker_lama) {
            $this->make_ajax_response(400, 'Batch belum dipilih');
        }
        if (!$picker_baru) {
            $this->make_ajax_response(400, 'Picker baru belum dipilih');
        }
        // Pilihan yang sah sama dengan menu Upload Resi Spesial.
        if (!in_array($picker_baru, array_map('intval', array_column($this->picking_fcd->roster_picker_aktif(), 'id_pegawai')), TRUE)) {
            $this->make_ajax_response(400, 'Picker tidak ada di daftar picker resi spesial');
        }

        $hasil = $this->resi_spesial_batch_fcd->ganti_picker($id_batch, $picker_lama, $picker_baru, $this->data['user']['id_user']);
        if (!$hasil['ok']) {
            $this->make_ajax_response(400, $hasil['pesan']);
        }

        $pesan = $hasil['diubah'] . ' resi dipindahkan ke picker baru'
            . ($hasil['dilewati'] ? ', ' . $hasil['dilewati'] . ' dilewati' : '');
        $this->kirim_detail_batch($id_batch, 201, $pesan, ['diubah' => $hasil['diubah'], 'dilewati' => $hasil['dilewati']]);
    }

    public function process_kpi_queue()
    {
        // Process KPI queue in background
        $this->picking_fcd->process_kpi_queue();
        $this->make_ajax_response(200, 'KPI queue processed');
    }

    public function get_search_picker_data()
    {
        $draw = intval($this->input->post('draw'));
        $order = $this->input->post('order');

        $data['start'] = intval($this->input->post('start'));
        $data['length'] = intval($this->input->post('length'));
        $data['search'] = $this->input->post('search')['value'];

        $col = 0;
        $dir = '';
        if (!empty($order)) {
            foreach ($order as $o) {
                $col = $o['column'];
                $dir = $o['dir'];
            }
        }

        $data['dir'] = $dir;

        $data['valid_columns'] = array(
            0 => null,
            1 => 't2.noresi',
            2 => 't3.nama_pegawai',
            3 => 't.tanggal_resiambilbarang',
            4 => 't.tanggal_resiambilbarang',
            5 => 't4.name',
            6 => null,
        );

        $data['order'] = !isset($data['valid_columns'][$col]) ? null : $data['valid_columns'][$col];

        $list_resi = $this->picking_fcd->get_data($data);

        $total = $this->picking_fcd->get_total_data($data);

        $i = $data['start'] + 1;
        $data = array();
        foreach ($list_resi->result() as $row) {
            $data[] = array(
                $i++ . '.',
                $row->noresi,
                $row->nama_pegawai,
                date('Y-m-d', strtotime($row->tanggal_resiambilbarang)),
                date('H:i:s', strtotime($row->tanggal_resiambilbarang)),
                $row->name,
                $row->nama_komputer,
            );
        }

        $output = array(
            "draw" => $draw,
            "recordsTotal" => $total,
            "recordsFiltered" => $total,
            "data" => $data
        );
        echo json_encode($output);
        exit();
    }

    public function master_picker()
    {
        $data['message'] = $this->session->flashdata('message');
        $data['list_employee'] = $this->employee_fcd->get_employee()->result_array();
        $data['list_status'] = ['AKTIF', 'TIDAK AKTIF'];
        $data['list_picker'] = $this->picking_fcd->get_picker()->result_array();

        $this->show($data);
    }

    public function save_master_picker()
    {
        if ($this->input->method() == 'get') {
            redirect('404_override');
        }

        $picker['id_pegawai'] =  $this->input->post('id_pegawai');
        $picker['status_aktif'] =  $this->input->post('status_aktif');

        $save = $this->picking_fcd->save_picker($picker);

        if ($save['affected_rows'] > 0) {
            $this->set_message('Success', SUCCESS_SAVE_DATA, 'information');
        } else {
            $this->set_message('Warning', NOTHING_TO_SAVE, 'warning');
        }

        redirect('picker/master_picker');
    }

    public function delete_master_picker($id_namaambilbarang)
    {
        $save = $this->picking_fcd->destroy_picker($id_namaambilbarang);

        if ($save['affected_rows'] > 0) {
            $this->set_message('Success', SUCCESS_REMOVE_DATA, 'information');
        } else {
            $this->set_message('Warning', NOTHING_TO_SAVE, 'warning');
        }

        redirect('picker/master_picker');
    }

    public function pending_picker()
    {
        $data['list_picker'] = $this->picking_fcd->get_picker('AKTIF')->result_array();

        $this->show($data);
    }

    public function save_pending_picker()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $picking['noresi'] = $this->input->post('noresi');
        $picking['yangambil_pegawai'] = $this->input->post('id_pegawaipicker');
        $picking['pending'] = 'ya';

        $save = $this->picking_fcd->save($picking, $this->data['user']);

        if (isset($save['error'])) {
            // EXCEPTION_CODE ikut dikirim supaya pending_picker.php bisa memilih
            // suara sesuai penyebabnya, pola sama dengan save_scan_picker().
            $this->make_ajax_response($save['code'], $save['message'], $save['data'] ?? []);
        }

        if ($save['affected_rows'] > 0) {
            $this->make_ajax_response(201, SUCCESS_SAVE_DATA);
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    public function update_picker()
    {
        $data['list_picker'] = $this->picking_fcd->get_picker('AKTIF')->result_array();

        $this->show($data);
    }

    public function save_update_picker()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $picking['noresi'] = $this->input->post('noresi');
        $picking['yangambil_pegawai'] = $this->input->post('id_pegawaipicker');

        $save = $this->picking_fcd->save($picking, $this->data['user'], PICKING_UPDATE_PACKER);

        if (isset($save['error'])) {
            // EXCEPTION_CODE ikut dikirim supaya update_picker.php bisa memilih suara
            // sesuai penyebabnya (resi belum punya nama picker vs resi tidak
            // ditemukan vs pesanan batal), pola sama dengan save_scan_picker().
            $this->make_ajax_response($save['code'], $save['message'], $save['data'] ?? []);
        }

        if ($save['affected_rows'] > 0) {
            $this->make_ajax_response(201, SUCCESS_SAVE_DATA);
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    public function kurangan_picker()
    {
        $this->load->model('receipt_fcd');
        
        $data = [];
        $data['noresi'] = null;

        if ($this->input->method() == 'post') {
            $noresi = $this->input->post('noresi');
            
            if (!empty($noresi)) {
                // Check if receipt exists
                $receipt = $this->db->get_where('tblprintresi', ['noresi' => $noresi])->row_array();
                
                if (!empty($receipt)) {
                    $data['noresi'] = $noresi;
                    $data['id_printresi'] = $receipt['id_printresi'];
                } else {
                    $data['error_message'] = 'Nomor resi tidak ditemukan';
                }
            }
        }

        $this->show($data);
    }

    public function get_kurangan_picker_data($noresi = null)
    {
        // Get noresi from URL parameter or POST
        if (empty($noresi)) {
            $noresi = $this->input->post('noresi');
        }
        
        if (empty($noresi)) {
            $noresi = $this->uri->segment(3);
        }
        
        $noresi = urldecode($noresi);
        
        if (empty($noresi)) {
            header('Content-Type: application/json');
            echo json_encode(array('code' => 400, 'message' => 'Nomor resi tidak boleh kosong'));
            exit();
        }

        $draw = intval($this->input->post('draw'));
        $order = $this->input->post('order');
        $data['start'] = intval($this->input->post('start'));
        $data['length'] = intval($this->input->post('length'));
        $data['search'] = $this->input->post('search')['value'] ?? '';

        $col = 0;
        $dir = '';
        if (!empty($order)) {
            foreach ($order as $o) {
                $col = $o['column'];
                $dir = $o['dir'];
            }
        }

        $data['dir'] = $dir;
        $data['valid_columns'] = [
            0 => null,
            1 => 's.nama_sku',
            2 => 'dr.sku',
            3 => 'dr.jumlah',
            4 => null
        ];
        $data['order'] = isset($data['valid_columns'][$col]) ? $data['valid_columns'][$col] : null;

        // Build base query for counting total
        $this->db->select('dr.id_detail_resi');
        $this->db->from('tblprintresi pr');
        $this->db->join('tbldetailprintresi dr', 'dr.id_resi = pr.id_printresi', 'inner');
        $this->db->join('tblsku s', 's.id_sku = dr.sku', 'left');
        $this->db->join('tblsku ps', 'ps.id_sku = s.bundle', 'left');
        $this->db->where('pr.noresi', $noresi);
        
        if (!empty($data['search'])) {
            $this->db->group_start();
            $this->db->like('dr.sku', $data['search']);
            $this->db->or_like('s.nama_sku', $data['search']);
            $this->db->group_end();
        }
        
        // Get total count
        $total = $this->db->count_all_results();
        
        // Now build query for data with all columns
        $this->db->select('
            dr.id_detail_resi,
            dr.sku,
            dr.jumlah as qty,
            (CASE 
                WHEN s.nama_sku IS NOT NULL AND TRIM(s.nama_sku) != \'\' AND TRIM(s.nama_sku) != \'False\' THEN s.nama_sku
                WHEN ps.nama_sku IS NOT NULL AND TRIM(ps.nama_sku) != \'\' AND TRIM(ps.nama_sku) != \'False\' THEN CONCAT(ps.nama_sku, \' \', IFNULL(s.nama_bundle, \'\'), \' \', IFNULL(s.variasi, \'\'))
                ELSE CONCAT(IFNULL(s.nama_bundle, \'\'), \' \', IFNULL(s.variasi, \'\')) 
            END) as nama_barang,
            pr.noresi,
            pr.id_printresi,
            COALESCE(dr.qty_kurang, 0) as qty_kurang
        ');
        $this->db->from('tblprintresi pr');
        $this->db->join('tbldetailprintresi dr', 'dr.id_resi = pr.id_printresi', 'inner');
        $this->db->join('tblsku s', 's.id_sku = dr.sku', 'left');
        $this->db->join('tblsku ps', 'ps.id_sku = s.bundle', 'left');
        $this->db->where('pr.noresi', $noresi);
        
        if (!empty($data['search'])) {
            $this->db->group_start();
            $this->db->like('dr.sku', $data['search']);
            $this->db->or_like('s.nama_sku', $data['search']);
            $this->db->group_end();
        }
        
        if ($data['order'] != null) {
            $this->db->order_by($data['order'], $data['dir']);
        } else {
            $this->db->order_by('dr.id_detail_resi', 'ASC');
        }
        
        // Apply limit
        if ($data['length'] > 0) {
            $this->db->limit($data['length'], $data['start']);
        }
        
        $query = $this->db->get();
        $items = $query->result_array();

        $table_number = $data['start'] + 1;
        $data_table = [];
        
        foreach ($items as $item) {
            $qty_kurang = $item['qty_kurang'] ?? 0;
            $qty = $item['qty'] ?? 0;

            $data_table[] = [
                $table_number++ . '.',
                $item['sku'] ?? '-',
                $item['nama_barang'] ?? '-',
                $qty,
                '<input type="number" class="form-control qty_kurang" data-id-detail="' . $item['id_detail_resi'] . '" data-qty="' . $qty . '" value="' . $qty_kurang . '" min="0" max="' . $qty . '" step="1" style="width: 100px;" />'
            ];
        }

        $output = [
            "draw" => $draw,
            "recordsTotal" => $total,
            "recordsFiltered" => $total,
            "data" => $data_table
        ];

        header('Content-Type: application/json');
        echo json_encode($output);
        exit();
    }

    public function save_kurangan_picker()
    {
        if ($this->input->method() == 'get') {
            header('Content-Type: application/json');
            echo json_encode(array('code' => 400, 'message' => INVALID_REQUEST_METHOD));
            exit();
        }

        $noresi = $this->input->post('noresi');
        $items = $this->input->post('items'); // Array of items with status_kurangan and qty_kurang

        if (empty($noresi)) {
            header('Content-Type: application/json');
            echo json_encode(array('code' => 400, 'message' => 'Nomor resi tidak boleh kosong'));
            exit();
        }

        if (empty($items) || !is_array($items)) {
            header('Content-Type: application/json');
            echo json_encode(array('code' => 400, 'message' => 'Data items tidak valid'));
            exit();
        }

        $this->load->model('receipt_fcd');
        
        // Get receipt ID
        $receipt = $this->db->get_where('tblprintresi', ['noresi' => $noresi])->row_array();
        if (empty($receipt)) {
            header('Content-Type: application/json');
            echo json_encode(array('code' => 404, 'message' => 'Nomor resi tidak ditemukan'));
            exit();
        }

        // Save kurangan data for each item
        $saved_count = 0;
        foreach ($items as $item) {
            $id_detail_resi = $item['id_detail_resi'] ?? null;
            $qty_kurang = intval($item['qty_kurang'] ?? 0);

            if (empty($id_detail_resi)) continue;

            // Check if detail record exists
            $existing = $this->db->get_where('tbldetailprintresi', [
                'id_detail_resi' => $id_detail_resi
            ])->row_array();

            if (!empty($existing)) {
                // Only update status to 'Ya' if qty_kurang > 0, otherwise set to 'Tidak'
                $status_kurangan = $qty_kurang > 0 ? 'Ya' : 'Tidak';

                $update_data = [
                    'status_kurangan' => $status_kurangan,
                    'qty_kurang' => $qty_kurang > 0 ? $qty_kurang : 0
                ];
                
                // Simpan tanggal scan kurangan jika qty_kurang > 0 dan (belum ada tanggal atau status sebelumnya bukan 'Ya')
                if ($qty_kurang > 0 && ($existing['status_kurangan'] !== 'Ya' || empty($existing['tanggal_scan_kurangan']))) {
                    $update_data['tanggal_scan_kurangan'] = date('Y-m-d H:i:s');
                }
                
                $this->db->where('id_detail_resi', $id_detail_resi);
                $this->db->update('tbldetailprintresi', $update_data);
                if ($this->db->affected_rows() > 0) {
                    $saved_count++;
                }
            }
        }

        header('Content-Type: application/json');
        if ($saved_count > 0) {
            // KIRIM NOTIFIKASI KE TIM CS
            $pesan_notif = "Ada kurangan picker baru dari " . $this->data['user']['name'] . " untuk resi: " . $noresi;
            $this->Notification->send($pesan_notif, 'TIM CS', 'Kurangan Picker Baru');

            echo json_encode(array('code' => 201, 'message' => 'Data kurangan berhasil disimpan'));
        } else {
            echo json_encode(array('code' => 200, 'message' => 'Tidak ada data yang diupdate'));
        }
        exit();
    }
}