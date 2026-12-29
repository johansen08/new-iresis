<?php
defined('BASEPATH') or exit('No direct script access allowed');

class MY_Controller extends CI_Controller
{

    protected $data;

    public function __construct()
    {
        header("Access-Control-Allow-Origin: *");
        parent::__construct();
        // Hanya aktif saat diagnosa scan dipasang (Picker::__construct).
        if (function_exists('diag_tahap')) diag_tahap('sesi');

        if (!$this->session->userdata('user')) {
            if ($this->input->is_ajax_request()) {
                header('Content-Type: application/json');
                echo json_encode(['status' => 401, 'message' => 'Session expired. Please login again.']);
                exit;
            } else {
                redirect('login');
            }
        } else {
            $this->validate();

            $this->data['user'] = $this->session->userdata('user');
            $this->data['nama_pk'] = $this->session->userdata('nama_pk');
            $this->data['status_performa'] = $this->session->userdata('status_performa');

            $this->jalankan_bootstrap_sekali();

            $this->data['html_menu_tree'] = $this->ambil_menu_tree();

            // Harus paling akhir: bootstrap (DDL) dan cache menu di atas wajib
            // jatuh ke prod, baru koneksi dialihkan ke arsip bila sesi memintanya.
            $this->terapkan_mode_arsip();
        }
    }

    /**
     * Mode Arsip: alihkan koneksi ke database arsip untuk sisa request ini.
     *
     * Dipicu penanda session `mode_arsip` yang hanya dipasang Arsip::masuk()
     * setelah memeriksa hak akses menu `arsip`. Koneksi dan usernya tetap sama
     * (iresis_app punya hak di kedua DB), hanya default database yang dipindah
     * lewat db_select — jadi seluruh model/controller yang menyebut nama tabel
     * tanpa prefix otomatis membaca arsip.
     *
     * Bawaan read-only lewat SET SESSION TRANSACTION READ ONLY: tulisan apa pun
     * ditolak MariaDB (ERROR 1792), bukan nyasar ke arsip. db_debug dimatikan
     * supaya penolakan itu tidak mencetak halaman HTML error CI di tengah JSON
     * (lihat catatan di make_ajax_response). Boleh dibuka lewat
     * config arsip `mode_arsip_tulis`.
     *
     * Ditolak kalau koneksi persisten: SET SESSION akan menempel di koneksi
     * yang dipakai ulang request lain, dan request itu bisa jadi milik prod.
     */
    protected function terapkan_mode_arsip()
    {
        if (!$this->session->userdata('mode_arsip')) {
            return;
        }

        $this->config->load('arsip', TRUE);
        $cfg = $this->config->item('arsip');
        $db_arsip = isset($cfg['db_arsip']) ? $cfg['db_arsip'] : '';

        if ($db_arsip === '' || $db_arsip === $this->db->database || !empty($this->db->pconnect)) {
            $this->session->unset_userdata('mode_arsip');
            log_message('error', 'Mode Arsip dibatalkan: db_arsip kosong/sama dengan prod atau koneksi persisten aktif');
            return;
        }

        if (!$this->db->db_select($db_arsip)) {
            $this->session->unset_userdata('mode_arsip');
            log_message('error', "Mode Arsip dibatalkan: db_select('$db_arsip') gagal");
            return;
        }

        if (empty($cfg['mode_arsip_tulis'])) {
            $this->db->query('SET SESSION TRANSACTION READ ONLY');
            $this->db->db_debug = FALSE;
        }

        $this->data['mode_arsip']       = TRUE;
        $this->data['mode_arsip_db']    = $db_arsip;
        $this->data['mode_arsip_tulis'] = !empty($cfg['mode_arsip_tulis']);
    }

    /**
     * Apakah role user ini boleh memakai Mode Arsip: punya akses ke menu `arsip`
     * di roleaccess. Dibuka untuk role lain cukup lewat halaman Access.
     */
    public function boleh_mode_arsip()
    {
        $peran = isset($this->data['user']['hakakses']) ? (int) $this->data['user']['hakakses'] : 0;
        if ($peran <= 0) {
            return FALSE;
        }
        $n = $this->db->query("SELECT COUNT(*) n FROM roleaccess r JOIN menu m ON m.id = r.menuid
            WHERE m.uri = 'arsip' AND m.isactive = 1 AND r.roleid = ?", array($peran))->row();
        return $n && (int) $n->n > 0;
    }

    /**
     * Versi bootstrap.
     *
     * NAIKKAN nilai ini setiap kali ada migrasi atau menu baru ditambahkan di
     * berkas ini. Itulah satu-satunya pemicu agar blok migrasi dijalankan ulang
     * di server, sekaligus membuang cache pohon menu semua pengguna.
     */
    const BOOTSTRAP_VERSI = '2026-12-29.1';

    /**
     * Menjalankan seluruh migrasi + auto-create menu SEKALI saja per versi.
     *
     * Sebelumnya blok ini jalan di SETIAP request, termasuk ~16rb POST scan HO
     * per hari, dengan ongkos ~98 query plus sederet DDL. Pengukuran 2026-08-10
     * di menu Scan HO membuktikan biayanya: total waktu server 228 ms, dan
     * boot_ms-nya juga 228 ms -- seluruh waktu habis di sini sebelum kode menu
     * tersentuh sama sekali. Sisi jaringan cuma 2 ms.
     *
     * Penanda sengaja berupa berkas, bukan variabel statis: dengan mod_php tiap
     * request memulai ulang state PHP, jadi statis tidak bertahan lintas
     * request. Kalau penanda gagal ditulis (mis. folder tidak bisa ditulisi),
     * migrasi tetap jalan seperti dulu -- lambat, tapi tidak pernah gagal.
     *
     * Dijaga kunci berkas (flock) karena pada 2026-09-14 dua request tiba
     * bersamaan tepat setelah versi dinaikkan: keduanya membaca penanda lama,
     * keduanya menjalankan migrasi, dan menu "Video Packing" pun tercipta dua
     * kali (id 175 & 176). Request kedua kini menunggu yang pertama selesai,
     * lalu membaca ulang penanda dan langsung keluar.
     */
    protected function jalankan_bootstrap_sekali()
    {
        $penanda = APPPATH . 'cache/bootstrap_migrasi.txt';

        if ($this->bootstrap_sudah_versi_ini($penanda)) {
            return FALSE;
        }

        $kunci = @fopen(APPPATH . 'cache/bootstrap_migrasi.lock', 'c');
        if ($kunci) {
            @flock($kunci, LOCK_EX);
            // Cek ulang setelah dapat kunci: request lain mungkin baru saja selesai.
            if ($this->bootstrap_sudah_versi_ini($penanda)) {
                @flock($kunci, LOCK_UN);
                @fclose($kunci);
                return FALSE;
            }
        }

        $this->migrasi_menu_cek_sku();
        $this->run_display_return_migrations();
        $this->run_daftar_sku_migrations();
        $this->run_accounting_menu_migrations();
        $this->run_complain_migrations();
        $this->run_complain_new_menu_migrations();
        $this->run_cancel_order_migrations();
        $this->run_tracking_picker_migration();
        $this->run_menu_scan_packer_webcam();
        $this->run_batal_scan_packer_migration();
        $this->run_video_packing_migration();
        $this->run_fake_video_packing_migration();
        $this->run_nonaktifkan_menu_ngrok();
        $this->run_nonaktifkan_menu_tanpa_route();
        $this->run_nonaktifkan_menu_accounting_lain();
        $this->run_masalah_picker_new_migration();
        $this->run_lost_scan_picker_migration();
        $this->run_scan_paket_ndd_new_migration();
        $this->run_salah_ambil_special_migration();
        $this->run_foto_sku_lokal_migration();
        $this->run_mode_arsip_migration();
        $this->run_paket_cancel_migration();
        $this->run_paket_cancel_terima_migration();
        $this->run_tipe_masalah_selisih_paket_cancel();
        $this->run_tipe_masalah_packer_selisih_paket_cancel();
        $this->run_pemenuhan_kirim_harian_migration();
        $this->run_penyimpanan_video_migration();
        $this->run_upload_resi_spesial_migration();
        $this->run_resi_spesial_picker_migration();
        $this->run_laporan_resi_spesial_migration();
        $this->run_bonus_picker_migration();
        $this->run_bonus_packer_migration();
        $this->run_daftar_retur_penjualan_migration();
        $this->run_dashboard_retur_new_menu_migration();
        $this->run_stok_retur_buka_menu_migration();
        $this->run_tanggal_pencairan_mp_migration();
        $this->run_status_dicek_migration();
        $this->run_nominal_pencairan_migration();
        $this->run_pencairan_dana_menu_migration();
        $this->run_indeks_pencairan_dana_migration();
        $this->run_top_level_migration();
        $this->run_serah_terima_qc_migration();
        $this->run_sku_bonus_migration();
        $this->run_transfer_stok_migration();
        $this->run_penerimaan_transfer_migration();
        $this->run_stok_aks27_migration();
        $this->run_stok_aks27_kembali_migration();
        $this->run_barang_reject_menu_migration();
        $this->run_gdbr_migration();
        $this->run_sinkron_rak_migration();
        $this->run_terima_retur_ho_migration();
        $this->run_cabut_sku_migration();
        $this->run_kategori_sku_migration();
        $this->run_daftar_kategori_sku_migration();
        $this->run_serah_terima_retur_migration();
        $this->run_status_label_mp_migration();
        $this->run_pk_gb_migration();
        $this->run_update_picker_spesial_migration();
        $this->run_scan_resi_kurangan_migration();
        $this->run_scan_retur_webcam_migration();
        $this->run_video_retur_menu_migration();
        $this->run_spx_instant_migration();
        $this->run_bonus_tahunan_migration();

        @file_put_contents($penanda, self::BOOTSTRAP_VERSI, LOCK_EX);

        if ($kunci) {
            @flock($kunci, LOCK_UN);
            @fclose($kunci);
        }

        return TRUE;
    }

    protected function bootstrap_sudah_versi_ini($penanda)
    {
        return is_file($penanda) && trim((string) @file_get_contents($penanda)) === self::BOOTSTRAP_VERSI;
    }

    /**
     * Menu + hak akses "Cek SKU Retur". Isinya persis seperti sebelumnya,
     * hanya dipindah keluar dari konstruktor supaya ikut terjaga penanda versi.
     */
    protected function migrasi_menu_cek_sku()
    {
        // Automatically create menu and role access for Cek SKU if not present
        $menu = $this->db->get_where('menu', ['uri' => 'retur/cek-sku'])->row();
        if (!$menu) {
            $scan_menu = $this->db->get_where('menu', ['uri' => 'retur/scan_retur'])->row();
            $parent_id = $scan_menu ? $scan_menu->parentid : 30; // fallback to 30

            $menu_data = [
                'name'      => 'Cek SKU Retur',
                'parentid'  => $parent_id,
                'uri'       => 'retur/cek-sku',
                'icon'      => 'fa fa-search',
                'sortorder' => 15,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
            $parent_id = $menu->parentid;
            if ($parent_id == 0) {
                $scan_menu = $this->db->get_where('menu', ['uri' => 'retur/scan_retur'])->row();
                $parent_id = $scan_menu ? $scan_menu->parentid : 30;
                $this->db->where('id', $menu_id)->update('menu', ['parentid' => $parent_id]);
            }
        }

        // Ensure role access is granted for all roles that have access to scan_retur (ID 31)
        $roles = $this->db->get_where('roleaccess', ['menuid' => 31])->result();
        foreach ($roles as $r) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $r->roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Pohon menu HTML, dibangun sekali lalu disimpan di session.
     *
     * Dulu selalu dibangun ulang tiap request "to prevent stale caching". Cache
     * di sini dikunci ke BOOTSTRAP_VERSI + hak akses pengguna, jadi menu baru
     * tetap muncul serentak begitu versinya dinaikkan -- tanpa membayar query
     * menu di setiap request.
     *
     * Kalau menu diubah langsung lewat DB tanpa menaikkan versi, perubahan baru
     * terlihat setelah pengguna login ulang.
     */
    protected function ambil_menu_tree()
    {
        $peran = isset($this->data['user']['hakakses']) ? $this->data['user']['hakakses'] : '';
        $kunci = self::BOOTSTRAP_VERSI . '|' . $peran;

        $tersimpan = $this->session->userdata('html_menu_tree');
        if (!empty($tersimpan) && $this->session->userdata('html_menu_tree_kunci') === $kunci) {
            return $tersimpan;
        }

        $this->load->model('access_fcd');
        $this->load->helper('menu_helper');

        $list_menu = $this->access_fcd->get_access_menu($peran)->result_array();
        // Menu bonus khusus webmaster: baris roleaccess lama untuk role lain
        // (mis. admin di Bonus Picker) tidak boleh memunculkannya di sidebar.
        if ((int) $peran !== 1) {
            $list_menu = array_values(array_filter($list_menu, function ($m) {
                return !in_array($m['uri'], ['bonus-picker', 'bonus-packer', 'monitoring/penyimpanan-video'], TRUE);
            }));
        }
        // Scan Retur (Webcam): hanya role 1, 2, 6 (K6). Baris roleaccess role lain (mis. 3, 12, yang ikut
        // tersalin dari Scan Retur lama) tidak boleh memunculkannya di sidebar.
        if (!in_array((int) $peran, [1, 2, 6], TRUE)) {
            $list_menu = array_values(array_filter($list_menu, function ($m) {
                return $m['uri'] !== 'scan-retur-webcam';
            }));
        }
        // Menu terpisah "Picker Resi Spesial" digabung ke halaman Upload Resi
        // Spesial; baris menunya masih ada di database, cukup tidak ditampilkan.
        $list_menu = array_values(array_filter($list_menu, function ($m) {
            return $m['uri'] !== 'picker/resi-spesial-picker';
        }));
        if (empty($list_menu)) {
            return $tersimpan;
        }

        $list_menu_tree  = menu_to_tree($list_menu, $list_menu[0]);
        $html_menu_tree  = tree_to_html_menu($list_menu_tree['child']);

        $this->session->set_userdata([
            'html_menu_tree'       => $html_menu_tree,
            'html_menu_tree_kunci' => $kunci,
        ]);

        return $html_menu_tree;
    }

    public function validate()
    {
        if ($this->router->class == 'welcome') {
            return true;
        }

        $class = $this->router->class;
        $method = $this->router->method == 'index' ? '' : '/' . $this->router->method; // leave it blank when it is `index` method
    }

    public function show($data_content = null, $view_path = null)
    {
        // Clear any output buffer to prevent HTML/whitespace before JSON
        if (ob_get_length()) ob_clean();
        
        // Set JSON header and prevent browser caching of SPA views
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Cache-Control: post-check=0, pre-check=0', false);
        header('Pragma: no-cache');
        
        $view = $view_path ? $view_path : $this->router->class . '/' . $this->router->method;

        $json = json_encode(array(
            'view' => $this->load->view($view, $data_content, TRUE),
            'message' => empty($data_content['message']) ? null : $data_content['message'],
        ));

        // JANGAN dikembalikan ke 'echo'. Dengan echo, CI_Output::$final_output tetap
        // NULL, lalu CI_Output::_display() menjalankan str_replace() dengan subject
        // NULL -> "Deprecated" di PHP 8.1+. Karena ENVIRONMENT development menyalakan
        // display_errors, kotak HTML error itu ikut tercetak SESUDAH JSON. Respons
        // jadi bukan JSON valid, jQuery gagal parse, dan plugins.js membuang seluruh
        // body mentah ke .page-content-wrap -- halaman tampil sebagai teks JSON.
        $this->output
            ->set_content_type('application/json')
            ->set_output($json);
    }

    public function show_index($override_index = null)
    {
        redirect($this->router->class . ($override_index ? '/' . $override_index : ''));
    }

    public function show_page($override_index = null)
    {
        $this->show_index($override_index);
    }

    public function set_message($title, $message, $type)
    {
        $this->session->set_flashdata('message', array(
            'title' => $title,
            'message' => $message,
            'type' => $type,
        ));
    }

    public function make_ajax_response($status_code, $message, $data = [])
    {
        // Clear ALL output buffer levels to prevent HTML/whitespace before JSON
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        // Always send HTTP 200 - communicating status via JSON body
        // set_status_header(4xx) in CodeIgniter returns an HTML error page which
        // breaks all AJAX JSON parsing in plugins.js
        header('Content-Type: application/json');

        $response = array(
            'code'    => $status_code,
            'message' => $message,
        );

        if (!empty($data)) {
            $response['data'] = $data;
        }

        $this->kirim_json(json_encode($response));
        exit();
    }

    /**
     * Kirim JSON, dimampatkan bila besar dan browser mendukung: mod_deflate
     * Apache di server ini tidak aktif, sehingga daftar berisi ribuan baris
     * terkirim utuh (daftar Pemenuhan Kirim Harian ±1,9 MB → ±190 KB).
     */
    private function kirim_json($json)
    {
        if (is_string($json) && strlen($json) > 51200 && function_exists('gzencode')
            && !headers_sent() && !ini_get('zlib.output_compression')
            && strpos((string) $this->input->server('HTTP_ACCEPT_ENCODING'), 'gzip') !== FALSE) {
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
            $json = gzencode($json, 4);
            header('Content-Length: ' . strlen($json));
        }
        echo $json;
    }

    protected function run_display_return_migrations()
    {
        // 1. Create tables
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblretur_display_batch` (
          `id_batch` int(11) NOT NULL AUTO_INCREMENT,
          `kode_batch` varchar(50) NOT NULL,
          `status` enum('DIKIRIM','DITERIMA') NOT NULL DEFAULT 'DIKIRIM',
          `total_qty` int(11) NOT NULL DEFAULT 0,
          `created_by` int(11) NOT NULL,
          `created_at` datetime NOT NULL,
          `received_by` int(11) DEFAULT NULL,
          `received_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_batch`),
          UNIQUE KEY `idx_kode_batch` (`kode_batch`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblretur_display_batch_detail` (
          `id_detail` int(11) NOT NULL AUTO_INCREMENT,
          `batch_id` int(11) NOT NULL,
          `id_bukaretur` int(11) NOT NULL,
          `qty` int(11) NOT NULL DEFAULT 1,
          `keterangan` text DEFAULT NULL,
          PRIMARY KEY (`id_detail`),
          KEY `idx_batch_id` (`batch_id`),
          KEY `idx_id_bukaretur` (`id_bukaretur`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 2. Automatically create menu and role access for Kirim ke Display (TIM RETUR, parentid = 30)
        $menu_kirim = $this->db->get_where('menu', ['uri' => 'retur/kirim-display'])->row();
        if (!$menu_kirim) {
            $menu_data = [
                'name'      => 'Kirim ke Display',
                'parentid'  => 30,
                'uri'       => 'retur/kirim-display',
                'icon'      => 'fa fa-send',
                'sortorder' => 18,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_kirim_id = $this->db->insert_id();
        } else {
            $menu_kirim_id = $menu_kirim->id;
        }

        // Grant access to Kirim ke Display for roles 1, 2, 3, 6 (same as Scan Retur / Cek SKU)
        $kirim_roles = [1, 2, 3, 6];
        foreach ($kirim_roles as $role_id) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $role_id, 'menuid' => $menu_kirim_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $role_id,
                    'menuid'    => $menu_kirim_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        // 3. Automatically create menu and role access for Laporan Retur Display (TIM RESTOCK, parentid = 77)
        $menu_laporan = $this->db->get_where('menu', ['uri' => 'restock/laporan-retur-display'])->row();
        if (!$menu_laporan) {
            $menu_data = [
                'name'      => 'Laporan Retur Display',
                'parentid'  => 77,
                'uri'       => 'restock/laporan-retur-display',
                'icon'      => 'fa fa-bar-chart',
                'sortorder' => 40,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_laporan_id = $this->db->insert_id();
        } else {
            $menu_laporan_id = $menu_laporan->id;
        }

        // Grant access to Laporan Retur Display for roles 1, 2, 4, 6, 11 (Restock group)
        $laporan_roles = [1, 2, 4, 6, 11];
        foreach ($laporan_roles as $role_id) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $role_id, 'menuid' => $menu_laporan_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $role_id,
                    'menuid'    => $menu_laporan_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Sinkron Rak Jubelio: tabel batch + kolom batch_id di tblrak_history.
     * Murni tambahan (CREATE IF NOT EXISTS / ADD COLUMN), tidak mengubah data.
     */
    protected function run_sinkron_rak_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tblrak_batch (
            id INT NOT NULL AUTO_INCREMENT,
            jenis VARCHAR(20) NOT NULL COMMENT 'SINKRON atau ROLLBACK',
            keterangan VARCHAR(255) DEFAULT NULL,
            ref_batch_id INT DEFAULT NULL COMMENT 'untuk ROLLBACK: batch yang dikembalikan',
            tabel_cadangan VARCHAR(100) DEFAULT NULL COMMENT 'salinan no_rak sebelum update',
            jumlah_sku INT NOT NULL DEFAULT 0,
            jumlah_lewati INT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'AKTIF' COMMENT 'AKTIF atau DIKEMBALIKAN',
            id_pegawai INT DEFAULT NULL,
            created_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        if (!in_array('batch_id', $this->db->list_fields('tblrak_history'))) {
            $this->db->query("ALTER TABLE tblrak_history ADD COLUMN batch_id INT NULL DEFAULT NULL, ADD INDEX idx_rakhist_batch (batch_id)");
        }
    }

    protected function run_daftar_sku_migrations()
    {
        // 1. Add jenis_packing column to tblsku if not exists
        $fields = $this->db->list_fields('tblsku');
        if (!in_array('jenis_packing', $fields)) {
            $this->db->query("ALTER TABLE tblsku ADD COLUMN jenis_packing VARCHAR(100) DEFAULT NULL AFTER is_special");
        }

        // 2. Automatically create menu and role access for Daftar SKU (TIM RESI, parentid = 83)
        $menu = $this->db->get_where('menu', ['uri' => 'resi_team/daftar_sku'])->row();
        if (!$menu) {
            $menu_data = [
                'name'      => 'Daftar SKU',
                'parentid'  => 83,
                'uri'       => 'resi_team/daftar_sku',
                'icon'      => 'fa fa-cube',
                'sortorder' => 15,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // Grant access to Daftar SKU for ALL roles having access to parent menu (ID 83 = TIM MONITORING)
        $roles = $this->db->get_where('roleaccess', ['menuid' => 83])->result();
        foreach ($roles as $r) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $r->roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    protected function run_accounting_menu_migrations()
    {
        // 1. Find or insert TIM ACCOUNTING parent menu
        $parent = $this->db->get_where('menu', ['name' => 'TIM ACCOUNTING'])->row();
        if (!$parent) {
            $parent = $this->db->get_where('menu', ['id' => 92])->row();
        }

        if (!$parent) {
            $menu_data = [
                'id'        => 92,
                'name'      => 'TIM ACCOUNTING',
                'parentid'  => 1,
                'uri'       => null,
                'icon'      => 'fa fa-book',
                'sortorder' => 130,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $parent_id = 92;
        } else {
            $parent_id = $parent->id;
            // Ensure icon is fa fa-book
            if ($parent->icon !== 'fa fa-book') {
                $this->db->where('id', $parent_id)->update('menu', ['icon' => 'fa fa-book']);
            }
        }

        // 2. Rename or create "Surat Jalan" (formerly "Unggah Surat Jalan")
        $menu_sj = $this->db->where('parentid', $parent_id)
                            ->group_start()
                            ->where('uri', 'accounting/form-unggah-surat-jalan')
                            ->or_where('name', 'Unggah Surat Jalan')
                            ->group_end()
                            ->get('menu')->row();
        if ($menu_sj) {
            $this->db->where('id', $menu_sj->id)->update('menu', [
                'name' => 'Surat Jalan',
                'uri'  => 'accounting/form-unggah-surat-jalan'
            ]);
        } else {
            $this->db->insert('menu', [
                'name'      => 'Surat Jalan',
                'parentid'  => $parent_id,
                'uri'       => 'accounting/form-unggah-surat-jalan',
                'icon'      => 'fa fa-upload',
                'sortorder' => 10,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
        }

        // 3. Rename or create "Surat Jalan Database" (formerly "Riwayat Surat Jalan")
        $menu_sj_db = $this->db->where('parentid', $parent_id)
                               ->group_start()
                               ->where('uri', 'accounting/riwayat-surat-jalan')
                               ->or_where('name', 'Riwayat Surat Jalan')
                               ->group_end()
                               ->get('menu')->row();
        if ($menu_sj_db) {
            $this->db->where('id', $menu_sj_db->id)->update('menu', [
                'name' => 'Surat Jalan Database',
                'uri'  => 'accounting/riwayat-surat-jalan'
            ]);
        } else {
            $this->db->insert('menu', [
                'name'      => 'Surat Jalan Database',
                'parentid'  => $parent_id,
                'uri'       => 'accounting/riwayat-surat-jalan',
                'icon'      => 'fa fa-history',
                'sortorder' => 20,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
        }

        // 4. Create "Nomor Rak" (points to accounting/nomor-rak) under parent_id
        $menu_rak = $this->db->where('parentid', $parent_id)
                             ->group_start()
                             ->where('uri', 'accounting/nomor-rak')
                             ->or_where('uri', 'resi_team/daftar_sku')
                             ->or_where('name', 'Nomor Rak')
                             ->group_end()
                             ->get('menu')->row();
        if ($menu_rak) {
            $this->db->where('id', $menu_rak->id)->update('menu', [
                'name' => 'Nomor Rak',
                'uri'  => 'accounting/nomor-rak'
            ]);
        } else {
            $this->db->insert('menu', [
                'name'      => 'Nomor Rak',
                'parentid'  => $parent_id,
                'uri'       => 'accounting/nomor-rak',
                'icon'      => 'fa fa-cube',
                'sortorder' => 25,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
        }

        // 5. Create "Laporan Retur Shipped" (points to retur/laporan-retur-shipped) under parent_id
        $menu_shipped = $this->db->get_where('menu', ['uri' => 'retur/laporan-retur-shipped'])->row();
        if (!$menu_shipped) {
            $menu_data = [
                'name'      => 'Laporan Retur Shipped',
                'parentid'  => $parent_id,
                'uri'       => 'retur/laporan-retur-shipped',
                'icon'      => 'fa fa-file-text-o',
                'sortorder' => 90,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_shipped_id = $this->db->insert_id();
        } else {
            $menu_shipped_id = $menu_shipped->id;
            $this->db->where('id', $menu_shipped_id)->update('menu', [
                'parentid'  => $parent_id,
                'sortorder' => 90
            ]);
        }

        // Copy role access from Verifikasi Retur (ID 137) to ensure all allowed roles get access
        $roles_shipped = $this->db->get_where('roleaccess', ['menuid' => 137])->result();
        foreach ($roles_shipped as $r) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_shipped_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $r->roleid,
                    'menuid'    => $menu_shipped_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        // 6. Grant access for role 1 (webmaster), 2 (admin), and 8 (tim accounting)
        // Get all menu ids under TIM ACCOUNTING parent menu
        $menu_ids = [$parent_id];
        $children = $this->db->get_where('menu', ['parentid' => $parent_id])->result();
        foreach ($children as $child) {
            $menu_ids[] = $child->id;
        }

        $roles = [1, 2, 8];
        foreach ($menu_ids as $menu_id) {
            foreach ($roles as $role_id) {
                $exists = $this->db->get_where('roleaccess', [
                    'roleid' => $role_id,
                    'menuid' => $menu_id
                ])->row();
                if (!$exists) {
                    $this->db->insert('roleaccess', [
                        'roleid'    => $role_id,
                        'menuid'    => $menu_id,
                        'created'   => date('Y-m-d H:i:s'),
                        'createdby' => 1
                    ]);
                }
            }
        }

        // Create tblsurat_jalan_items if not exists
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblsurat_jalan_items` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `tgl` DATE DEFAULT NULL,
          `jenis_sj` VARCHAR(100) DEFAULT NULL,
          `no_trf_jubelio` VARCHAR(100) DEFAULT NULL,
          `sku` VARCHAR(100) DEFAULT NULL,
          `qty_restock_rqst` INT DEFAULT 0,
          `qty_restock_real` INT DEFAULT 0,
          `qty_restock_over` INT DEFAULT 0,
          `qty_jubelio_disp` INT DEFAULT 0,
          `qty_jubelio_gd` INT DEFAULT 0,
          `sj_jubelio_sku` VARCHAR(100) DEFAULT NULL,
          `sj_jubelio_qty` INT DEFAULT 0,
          `real_vs_jb_sku` VARCHAR(100) DEFAULT NULL,
          `real_vs_jb_qty` INT DEFAULT 0,
          `selisih` INT DEFAULT 0,
          `action_in_jubelio` VARCHAR(255) DEFAULT NULL,
          `created_at` DATETIME DEFAULT NULL,
          `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Add no_rak_gudang to tblsku if not exists
        if (!$this->db->field_exists('no_rak_gudang', 'tblsku')) {
            $this->db->query("ALTER TABLE `tblsku` ADD COLUMN `no_rak_gudang` VARCHAR(100) DEFAULT NULL AFTER `no_rak`");
        }
    }

    /**
     * Menu "Manajemen Komplain CS New": duplikat menu lama (cs/complain-management) untuk
     * eksperimen. Induk dan hak akses disalin dari menu lama; menu lama tidak disentuh.
     * Aman dijalankan berulang.
     */
    protected function run_complain_new_menu_migrations()
    {
        // Kolom Jenis Komplain (CCTV / PENGEMBALIAN / BANDING); baris lama otomatis CCTV
        if ($this->db->table_exists('tblcs_complain') && !$this->db->field_exists('jenis_komplain', 'tblcs_complain')) {
            $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `jenis_komplain` VARCHAR(20) NOT NULL DEFAULT 'CCTV' AFTER `sumber_komplain`");
        }

        // Data penginput terpisah per kolom (tanggal input = created_at yang sudah ada)
        if ($this->db->table_exists('tblcs_complain')) {
            if (!$this->db->field_exists('no_absen_input', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `no_absen_input` VARCHAR(20) NULL AFTER `created_by`");
            }
            if (!$this->db->field_exists('nama_penginput', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `nama_penginput` VARCHAR(100) NULL AFTER `no_absen_input`");
            }
        }

        // Status komplain (tab Perlu Status / Retur / Selesai). NULL = belum ditetapkan;
        // komplain sebelum 2026-11-01 yang NULL ditampilkan sebagai "Selesai (lama)" lewat query
        // (tanpa UPDATE massal). Nilai: DANA, DANA_BARANG, TIDAK_ADA_PENGAJUAN, RETUR_BATAL, SELESAI_LAMA.
        if ($this->db->table_exists('tblcs_complain')) {
            if (!$this->db->field_exists('status_komplain', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `status_komplain` VARCHAR(30) NULL DEFAULT NULL");
            }
            if (!$this->db->field_exists('tgl_status', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `tgl_status` DATETIME NULL DEFAULT NULL");
            }
            // Resi paket pengembalian barang dari marketplace (wajib untuk status DANA_BARANG)
            if (!$this->db->field_exists('no_resi_retur', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `no_resi_retur` VARCHAR(100) NULL DEFAULT NULL");
            }
            if (!$this->db->field_exists('status_by', 'tblcs_complain')) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD COLUMN `status_by` INT(11) NULL DEFAULT NULL");
            }
            if ($this->db->query("SHOW INDEX FROM `tblcs_complain` WHERE Key_name = 'idx_cs_complain_status'")->num_rows() === 0) {
                $this->db->query("ALTER TABLE `tblcs_complain` ADD INDEX `idx_cs_complain_status` (`is_deleted`, `status_komplain`, `created_at`)");
            }
            $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_status_log` (
                `id_log` INT(11) NOT NULL AUTO_INCREMENT,
                `id_complain` INT(11) NOT NULL,
                `status_dari` VARCHAR(30) NULL,
                `status_ke` VARCHAR(30) NOT NULL,
                `catatan` VARCHAR(255) NULL,
                `oleh` INT(11) NOT NULL,
                `waktu` DATETIME NOT NULL,
                PRIMARY KEY (`id_log`),
                KEY `idx_status_log_complain` (`id_complain`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        // Index untuk daftar komplain: filter is_deleted=0 + urut created_at DESC (urutan bawaan tabel)
        if ($this->db->table_exists('tblcs_complain')
            && $this->db->query("SHOW INDEX FROM `tblcs_complain` WHERE Key_name = 'idx_cs_complain_deleted_created'")->num_rows() === 0) {
            $this->db->query("ALTER TABLE `tblcs_complain` ADD INDEX `idx_cs_complain_deleted_created` (`is_deleted`, `created_at`, `id_complain`)");
        }

        // Kategori komplain baru "Bukan Barang Kita" (nilai enum ditambahkan di ujung: tanpa membangun ulang tabel)
        if ($this->db->table_exists('tblcs_complain')) {
            $kol = $this->db->query("SHOW COLUMNS FROM `tblcs_complain` LIKE 'kategori_komplain'")->row_array();
            if ($kol && stripos((string) $kol['Type'], "'Bukan Barang Kita'") === false) {
                $this->db->query("ALTER TABLE `tblcs_complain` MODIFY COLUMN `kategori_komplain` ENUM('Kurang Kirim','Reject','Paket Kosong','Salah Kirim','Tidak Sesuai Deskripsi','Barang Rusak','Paket Hilang','Telat Kirim','Salah Alamat','Barang Tidak Original','Lainnya','Bukan Barang Kita') NOT NULL");
            }
        }

        // Kategori "Salah Kirim QC" dan "Salah Kirim Ekspedisi" (menggantikan "Salah Kirim"; nilai lama tetap ada di enum)
        if ($this->db->table_exists('tblcs_complain')) {
            $kol = $this->db->query("SHOW COLUMNS FROM `tblcs_complain` LIKE 'kategori_komplain'")->row_array();
            if ($kol && stripos((string) $kol['Type'], "'Salah Kirim Ekspedisi'") === false) {
                $this->db->query("ALTER TABLE `tblcs_complain` MODIFY COLUMN `kategori_komplain` ENUM('Kurang Kirim','Reject','Paket Kosong','Salah Kirim','Tidak Sesuai Deskripsi','Barang Rusak','Paket Hilang','Telat Kirim','Salah Alamat','Barang Tidak Original','Lainnya','Bukan Barang Kita','Salah Kirim QC','Salah Kirim Ekspedisi') NOT NULL");
            }
        }

        // Pemetaan resi pengembalian -> resi asli saat scan Terima/Buka Retur (resolusi_noresi_retur)
        if ($this->db->table_exists('tblcs_complain') && $this->db->field_exists('no_resi_retur', 'tblcs_complain')
            && $this->db->query("SHOW INDEX FROM `tblcs_complain` WHERE Key_name = 'idx_cs_complain_resi_retur'")->num_rows() === 0) {
            $this->db->query("ALTER TABLE `tblcs_complain` ADD INDEX `idx_cs_complain_resi_retur` (`no_resi_retur`)");
        }

        $lama = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'cs/complain-management'])->row();
        if (!$lama) {
            return;
        }

        $uri  = 'cs-new/complain-management';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Manajemen Komplain CS New',
                'parentid'  => $lama->parentid,
                'uri'       => $uri,
                'icon'      => 'fa fa-exclamation-triangle',
                'sortorder' => 67,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $akses = $this->db->select('roleid')->get_where('roleaccess', ['menuid' => $lama->id])->result_array();
        foreach ($akses as $a) {
            $ada = $this->db->get_where('roleaccess', ['roleid' => $a['roleid'], 'menuid' => $menu_id])->row();
            if (!$ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $a['roleid'],
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    protected function run_complain_migrations()
    {
        // 1. Create tables
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain` (
          `id_complain` int(11) NOT NULL AUTO_INCREMENT,
          `no_resi` varchar(100) NOT NULL,
          `no_pesanan` varchar(100) DEFAULT NULL,
          `tgl_komplain` date DEFAULT NULL,
          `tgl_pesanan` datetime DEFAULT NULL,
          `id_marketplace` int(11) NOT NULL,
          `toko` varchar(100) NOT NULL,
          `kategori_komplain` enum('Kurang Kirim','Reject','Paket Kosong','Salah Kirim','Tidak Sesuai Deskripsi','Barang Rusak','Paket Hilang','Telat Kirim','Salah Alamat','Barang Tidak Original','Lainnya') NOT NULL,
          `detail_lainnya` text DEFAULT NULL,
          `sumber_komplain` enum('Chat Marketplace','WhatsApp','Telepon','Review/Rating','Email','Retur Fisik','Lainnya') DEFAULT NULL,
          `status_penanganan` enum('Baru','Proses','Selesai','Ditolak') DEFAULT NULL,
          `hasil_investigasi` enum('QC Salah','QC Benar','Tidak Terlihat CCTV','CCTV Tidak Bisa Diakses') DEFAULT NULL,
          `id_masalahpacker` int(11) DEFAULT NULL,
          `catatan_penanganan` text DEFAULT NULL,
          `id_resiretur` int(10) unsigned DEFAULT NULL,
          `nama_qc` varchar(100) DEFAULT NULL,
          `nama_packer` varchar(100) DEFAULT NULL,
          `nama_picker` varchar(100) DEFAULT NULL,
          `nominal_total` decimal(15,2) NOT NULL DEFAULT 0.00,
          `nilai_pesanan` decimal(15,2) DEFAULT NULL,
          `tgl_banding_pengajuan` datetime DEFAULT NULL,
          `tgl_banding_tinjauan` datetime DEFAULT NULL,
          `tgl_claim_dana` date DEFAULT NULL,
          `keterangan_banding` text DEFAULT NULL,
          `nominal_claim_dana` decimal(15,2) DEFAULT 0.00,
          `created_at` datetime NOT NULL,
          `created_by` int(11) NOT NULL,
          `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
          `updated_by` int(11) DEFAULT NULL,
          `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id_complain`),
          KEY `idx_cs_complain_resi` (`no_resi`),
          KEY `idx_cs_complain_marketplace` (`id_marketplace`),
          KEY `idx_cs_complain_updated` (`updated_at`),
          KEY `idx_cs_complain_deleted` (`is_deleted`),
          KEY `idx_cs_complain_tgl` (`tgl_komplain`),
          KEY `idx_cs_complain_sumber` (`sumber_komplain`),
          KEY `idx_cs_complain_status` (`status_penanganan`),
          KEY `idx_cs_complain_resiretur` (`id_resiretur`),
          KEY `idx_cs_complain_hasil` (`hasil_investigasi`),
          KEY `idx_cs_complain_masalahpacker` (`id_masalahpacker`),
          KEY `idx_cs_complain_pesanan` (`no_pesanan`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_detail` (
          `id_complain_detail` int(11) NOT NULL AUTO_INCREMENT,
          `id_complain` int(11) NOT NULL,
          `no_resi` varchar(100) NOT NULL,
          `sku` varchar(100) NOT NULL,
          `qty` int(11) NOT NULL DEFAULT 1,
          `price` decimal(15,2) NOT NULL DEFAULT 0.00,
          `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id_complain_detail`),
          KEY `idx_cs_complain_detail_master` (`id_complain`),
          KEY `idx_cs_complain_detail_resi` (`no_resi`),
          KEY `idx_cs_complain_detail_deleted` (`is_deleted`),
          CONSTRAINT `fk_cs_complain_detail_master` FOREIGN KEY (`id_complain`) REFERENCES `tblcs_complain` (`id_complain`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 1b. Upgrade skema lama (PK no_resi, tanpa kolom cakupan baru) ke skema baru.
        //     Satu query pengecekan; ALTER hanya jalan sekali seumur hidup database.
        //     Harus dijalankan sebelum tabel lampiran dibuat karena FK-nya menunjuk id_complain.
        $this->upgrade_complain_schema();

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_lampiran` (
          `id_lampiran` int(11) NOT NULL AUTO_INCREMENT,
          `id_complain` int(11) NOT NULL,
          `nama_file` varchar(255) NOT NULL,
          `nama_asli` varchar(255) DEFAULT NULL,
          `mime_type` varchar(100) DEFAULT NULL,
          `ukuran` int(11) NOT NULL DEFAULT 0,
          `uploaded_by` int(11) NOT NULL,
          `uploaded_at` datetime NOT NULL,
          `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id_lampiran`),
          KEY `idx_cs_lampiran_complain` (`id_complain`),
          KEY `idx_cs_lampiran_deleted` (`is_deleted`),
          CONSTRAINT `fk_cs_lampiran_complain` FOREIGN KEY (`id_complain`) REFERENCES `tblcs_complain` (`id_complain`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");


        // 2. Automatically create menu and role access for Manajemen Komplain (TIM CS, parentid = 51)
        $menu_complain = $this->db->get_where('menu', ['uri' => 'cs/complain-management'])->row();
        if (!$menu_complain) {
            $menu_data = [
                'name'      => 'Manajemen Komplain',
                'parentid'  => 51,
                'uri'       => 'cs/complain-management',
                'icon'      => 'fa fa-exclamation-triangle',
                'sortorder' => 60,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ];
            $this->db->insert('menu', $menu_data);
            $menu_complain_id = $this->db->insert_id();
        } else {
            $menu_complain_id = $menu_complain->id;
            // Ensure correct sort order & icon & parent
            $this->db->where('id', $menu_complain_id)->update('menu', [
                'parentid'  => 51,
                'sortorder' => 60,
                'icon'      => 'fa fa-exclamation-triangle'
            ]);
        }

        // Grant access to Manajemen Komplain for roles 1 (webmaster), 2 (admin), 6 (tim retur), 11 (client orders)
        $complain_roles = [1, 2, 6, 11];
        foreach ($complain_roles as $role_id) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $role_id, 'menuid' => $menu_complain_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $role_id,
                    'menuid'    => $menu_complain_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Naikkan tblcs_complain dari skema lama (PK no_resi, 1 komplain per resi)
     * ke skema baru (PK id_complain, multi komplain per resi + kolom cakupan baru).
     * Aman dipanggil berulang: keluar lebih awal begitu kolom id_complain sudah ada.
     */
    protected function upgrade_complain_schema()
    {
        // Satu query untuk dua penanda sekaligus: kolom PK baru dan kolom hasil
        // investigasi. Keduanya dijaga terpisah supaya database yang sudah naik
        // ke tahap pertama tetap kebagian tahap kedua.
        $kolom = $this->db->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblcs_complain'
               AND COLUMN_NAME IN ('id_complain', 'hasil_investigasi', 'no_pesanan')"
        )->result_array();

        $ada = array_column($kolom, 'COLUMN_NAME');
        $perlu_pk = !in_array('id_complain', $ada);
        $perlu_hasil = !in_array('hasil_investigasi', $ada);
        $perlu_autofill = !in_array('no_pesanan', $ada);

        if (!$perlu_pk && !$perlu_hasil && !$perlu_autofill) {
            return;
        }

        if ($perlu_hasil) {
            $this->upgrade_complain_hasil_investigasi();
        }

        if ($perlu_autofill) {
            $this->upgrade_complain_autofill();
        }

        if (!$perlu_pk) {
            return;
        }

        $stamp = date('Ymd');

        // Cadangan sebelum struktur diubah
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_backup_{$stamp}` AS SELECT * FROM `tblcs_complain`");
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_detail_backup_{$stamp}` AS SELECT * FROM `tblcs_complain_detail`");

        // Lepas FK lama kalau masih ada
        $fk_lama = $this->db->query(
            "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tblcs_complain_detail'
               AND CONSTRAINT_NAME = 'fk_cs_complain_detail_resi'"
        )->row();
        if ($fk_lama) {
            $this->db->query("ALTER TABLE `tblcs_complain_detail` DROP FOREIGN KEY `fk_cs_complain_detail_resi`");
        }

        // PK no_resi -> id_complain
        $this->db->query("ALTER TABLE `tblcs_complain`
            DROP PRIMARY KEY,
            ADD COLUMN `id_complain` INT(11) NOT NULL AUTO_INCREMENT FIRST,
            ADD PRIMARY KEY (`id_complain`),
            ADD KEY `idx_cs_complain_resi` (`no_resi`)");

        // Kolom cakupan baru + perluasan kategori
        $this->db->query("ALTER TABLE `tblcs_complain`
            MODIFY COLUMN `kategori_komplain` ENUM('Kurang Kirim','Reject','Paket Kosong','Salah Kirim','Tidak Sesuai Deskripsi','Barang Rusak','Paket Hilang','Telat Kirim','Salah Alamat','Barang Tidak Original','Lainnya') NOT NULL,
            ADD COLUMN `tgl_komplain` DATE DEFAULT NULL AFTER `no_resi`,
            ADD COLUMN `sumber_komplain` ENUM('Chat Marketplace','WhatsApp','Telepon','Review/Rating','Email','Retur Fisik','Lainnya') DEFAULT NULL AFTER `detail_lainnya`,
            ADD COLUMN `status_penanganan` ENUM('Baru','Proses','Selesai','Ditolak') DEFAULT NULL AFTER `sumber_komplain`,
            ADD COLUMN `catatan_penanganan` TEXT DEFAULT NULL AFTER `status_penanganan`,
            ADD COLUMN `id_resiretur` INT(10) UNSIGNED DEFAULT NULL AFTER `catatan_penanganan`,
            ADD KEY `idx_cs_complain_tgl` (`tgl_komplain`),
            ADD KEY `idx_cs_complain_sumber` (`sumber_komplain`),
            ADD KEY `idx_cs_complain_status` (`status_penanganan`),
            ADD KEY `idx_cs_complain_resiretur` (`id_resiretur`)");

        // Detail: pindah relasi no_resi -> id_complain (data lama 1 resi = 1 komplain)
        $this->db->query("ALTER TABLE `tblcs_complain_detail`
            ADD COLUMN `id_complain` INT(11) DEFAULT NULL AFTER `id_complain_detail`,
            ADD KEY `idx_cs_complain_detail_master` (`id_complain`)");

        $this->db->query("UPDATE `tblcs_complain_detail` d
            JOIN `tblcs_complain` c ON c.`no_resi` = d.`no_resi`
            SET d.`id_complain` = c.`id_complain`
            WHERE d.`id_complain` IS NULL");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcs_complain_detail_orphan_{$stamp}` AS
            SELECT * FROM `tblcs_complain_detail` WHERE `id_complain` IS NULL");
        $this->db->query("DELETE FROM `tblcs_complain_detail` WHERE `id_complain` IS NULL");

        $this->db->query("ALTER TABLE `tblcs_complain_detail`
            MODIFY COLUMN `id_complain` INT(11) NOT NULL,
            ADD CONSTRAINT `fk_cs_complain_detail_master`
              FOREIGN KEY (`id_complain`) REFERENCES `tblcs_complain` (`id_complain`)
              ON DELETE CASCADE ON UPDATE CASCADE");

        log_message('info', 'tblcs_complain berhasil dinaikkan ke skema multi-komplain.');
    }

    /**
     * Tambahkan kolom hasil investigasi CCTV + kaitan ke poin KPI packer.
     * Dipisah dari upgrade PK supaya database yang sudah lewat tahap pertama
     * tetap ikut naik.
     */
    protected function upgrade_complain_hasil_investigasi()
    {
        $this->db->query("ALTER TABLE `tblcs_complain`
            ADD COLUMN `hasil_investigasi` ENUM('QC Salah','QC Benar','Tidak Terlihat CCTV','CCTV Tidak Bisa Diakses') DEFAULT NULL AFTER `status_penanganan`,
            ADD COLUMN `id_masalahpacker` INT(11) DEFAULT NULL AFTER `hasil_investigasi`,
            ADD KEY `idx_cs_complain_hasil` (`hasil_investigasi`),
            ADD KEY `idx_cs_complain_masalahpacker` (`id_masalahpacker`)");

        $type_ada = $this->db->get_where('tbltypemasalahpacker', ['type_masalah' => 'QC Salah (Komplain CS)'])->row();
        if (!$type_ada) {
            $this->db->insert('tbltypemasalahpacker', ['type_masalah' => 'QC Salah (Komplain CS)']);
        }

        log_message('info', 'tblcs_complain: kolom hasil_investigasi ditambahkan.');
    }

    /**
     * Kolom hasil auto-fill dari nomor resi: nomor & tanggal pesanan, picker,
     * dan nilai pesanan.
     */
    protected function upgrade_complain_autofill()
    {
        $this->db->query("ALTER TABLE `tblcs_complain`
            ADD COLUMN `no_pesanan` VARCHAR(100) DEFAULT NULL AFTER `no_resi`,
            ADD COLUMN `tgl_pesanan` DATETIME DEFAULT NULL AFTER `tgl_komplain`,
            ADD COLUMN `nama_picker` VARCHAR(100) DEFAULT NULL AFTER `nama_packer`,
            ADD COLUMN `nilai_pesanan` DECIMAL(15,2) DEFAULT NULL AFTER `nominal_total`,
            ADD KEY `idx_cs_complain_pesanan` (`no_pesanan`)");

        log_message('info', 'tblcs_complain: kolom auto-fill pesanan ditambahkan.');
    }

    /**
     * Menu Cancel Order (TIM RESI): tabel penampung resi yang batal, baik yang
     * ketahuan dari sinkron Jubelio (status_pesanan CANCELED/REQUEST_CANCEL di
     * tblprintresi) maupun yang diinput manual lewat scan.
     *
     * CATATAN CHARSET: `noresi` & `no_pesanan` sengaja dipaksa latin1 mengikuti
     * tblprintresi/tbldetailprintresi supaya JOIN tetap bisa pakai index dan
     * tidak kena masalah campur utf8/latin1 seperti tblreturjubelio.
     */
    protected function run_cancel_order_migrations()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancelorder` (
          `id_cancel` int(11) NOT NULL AUTO_INCREMENT,
          `noresi` varchar(100) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
          `no_pesanan` varchar(100) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT NULL,
          `id_printresi` bigint(20) unsigned DEFAULT NULL,
          `id_marketplace` int(11) DEFAULT NULL,
          `nama_marketplace` varchar(100) DEFAULT NULL,
          `toko` varchar(100) DEFAULT NULL,
          `status_marketplace` varchar(50) DEFAULT NULL,
          `tanggal_pesan` datetime DEFAULT NULL,
          `tanggal_cancel` datetime DEFAULT NULL,
          `sumber` enum('JUBELIO','SCAN') NOT NULL DEFAULT 'JUBELIO',
          `terkonfirmasi_jubelio` tinyint(1) NOT NULL DEFAULT 0,
          `ada_di_iresis` tinyint(1) NOT NULL DEFAULT 1,
          `catatan` varchar(255) DEFAULT NULL,
          `created_by` int(11) DEFAULT NULL,
          `created_at` datetime DEFAULT NULL,
          `updated_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_cancel`),
          UNIQUE KEY `uq_cancelorder_noresi` (`noresi`),
          KEY `idx_cancelorder_tglcancel` (`tanggal_cancel`),
          KEY `idx_cancelorder_tglpesan` (`tanggal_pesan`),
          KEY `idx_cancelorder_sumber` (`sumber`),
          KEY `idx_cancelorder_status` (`status_marketplace`),
          KEY `idx_cancelorder_mp` (`id_marketplace`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Menu induk "Cancel Order" di bawah TIM RESI (parentid = 6)
        $menu_induk = $this->db->get_where('menu', ['uri' => null, 'name' => 'Cancel Order', 'parentid' => 6])->row();
        if (!$menu_induk) {
            $this->db->insert('menu', [
                'name'      => 'Cancel Order',
                'parentid'  => 6,
                'uri'       => null,
                'icon'      => 'fa fa-ban',
                'sortorder' => 75,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $id_induk = $this->db->insert_id();
        } else {
            $id_induk = $menu_induk->id;
        }

        $submenu = [
            [
                'name'      => 'Daftar Cancel Order',
                'uri'       => 'resi_team/cancel_order',
                'icon'      => 'fa fa-list-alt',
                'sortorder' => 10,
            ],
            [
                'name'      => 'Scan Cek Cancel',
                'uri'       => 'resi_team/scan_cancel_order',
                'icon'      => 'fa fa-barcode',
                'sortorder' => 20,
            ],
        ];

        // Hak akses: samakan dengan menu TIM RESI lain (Scan Resi / Cek Paket RTS)
        $cancel_roles = [1, 2, 6];

        foreach ($submenu as $m) {
            $row = $this->db->get_where('menu', ['uri' => $m['uri']])->row();
            if (!$row) {
                $this->db->insert('menu', [
                    'name'      => $m['name'],
                    'parentid'  => $id_induk,
                    'uri'       => $m['uri'],
                    'icon'      => $m['icon'],
                    'sortorder' => $m['sortorder'],
                    'isactive'  => 1,
                    'createdby' => 1,
                    'created'   => date('Y-m-d H:i:s')
                ]);
                $menu_id = $this->db->insert_id();
            } else {
                $menu_id = $row->id;
                // Pastikan tetap nempel di induk yang benar kalau menu pernah dipindah
                $this->db->where('id', $menu_id)->update('menu', [
                    'parentid'  => $id_induk,
                    'icon'      => $m['icon'],
                    'sortorder' => $m['sortorder'],
                ]);
            }

            foreach ($cancel_roles as $role_id) {
                $access_exist = $this->db->get_where('roleaccess', ['roleid' => $role_id, 'menuid' => $menu_id])->row();
                if (!$access_exist) {
                    $this->db->insert('roleaccess', [
                        'roleid'    => $role_id,
                        'menuid'    => $menu_id,
                        'created'   => date('Y-m-d H:i:s'),
                        'createdby' => 1
                    ]);
                }
            }
        }

        // Menu induk juga butuh roleaccess supaya ikut kebawa di menu tree
        foreach ($cancel_roles as $role_id) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $role_id, 'menuid' => $id_induk])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $role_id,
                    'menuid'    => $id_induk,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu "Tracking Picker" di bawah Laporan Operasional (parentid = 141),
     * sejajar dengan Totalan Picker/Packer dkk.
     */
    protected function run_tracking_picker_migration()
    {
        $menu = $this->db->get_where('menu', ['uri' => 'laporan/tracking-picker'])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Tracking Picker',
                'parentid'  => 15,
                'uri'       => 'laporan/tracking-picker',
                'icon'      => 'fa fa-map-marker',
                'sortorder' => 45,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
            // Pindahkan entri lama (kalau sempat kebuat di bawah parentid=141 yang cacat)
            if ($menu->parentid != 15) {
                $this->db->where('id', $menu_id)->update('menu', ['parentid' => 15]);
            }
        }

        // Samakan hak akses dengan menu Laporan lain (mis. Dashboard Operasional Harian, id 135)
        $roles = $this->db->get_where('roleaccess', ['menuid' => 135])->result();
        foreach ($roles as $r) {
            $access_exist = $this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_id])->row();
            if (!$access_exist) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $r->roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu "Scan Resi Packer (Webcam)" di grup TIM PACKER.
     *
     * Untuk sekarang halamannya salinan utuh Scan Resi Packer; pembedanya baru
     * menyusul, yaitu rekam video saat packing. Versi biasa tetap dipertahankan
     * sebagai cadangan kalau kamera bermasalah, jadi kedua menu ini berdiri
     * sendiri-sendiri -- controller dan view-nya pun sengaja tidak dipakai
     * bersama.
     *
     * Hak aksesnya: webmaster (roleid 1) sejak uji coba, lalu client packer
     * (roleid 4) sejak 2026-09-16, lalu client orders (roleid 11) sejak 2026-11-17. Jangan disamakan dengan hak akses menu Scan
     * Resi Packer (menuid 25) yang dipegang hampir semua role.
     *
     * Sejak 2026-12-12 dibuka untuk semua role (semua roleid di roleaccess);
     * penjaga di controller hanya memeriksa user sudah login. Role baru
     * butuh BOOTSTRAP_VERSI dinaikkan agar mendapat baris roleaccess.
     */
    protected function run_menu_scan_packer_webcam()
    {
        $uri = 'packer/scan_packer_webcam';

        // Urutan dikunci ke id terkecil: bootstrap ini pernah jalan dua kali
        // serentak (dua request masuk sebelum penanda versi sempat ditulis) dan
        // menghasilkan dua baris menu dengan uri sama. Tanpa order_by, row() bisa
        // memungut baris duplikat yang sudah dinonaktifkan lalu memberinya hak
        // akses lagi.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            // Induknya diambil dari menu Scan Resi Packer supaya ikut pindah kalau
            // grup TIM PACKER pernah ditata ulang; 24 hanya cadangan.
            $menu_asal = $this->db->get_where('menu', ['uri' => 'packer/scan_packer'])->row();
            $parent_id = $menu_asal ? $menu_asal->parentid : 24;

            $this->db->insert('menu', [
                'name'      => 'Scan Resi Packer (Webcam)',
                'parentid'  => $parent_id,
                'uri'       => $uri,
                'icon'      => 'fa fa-video-camera',
                'sortorder' => 11,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // Sejak 2026-12-12 terbuka untuk SEMUA role: semua roleid yang punya
        // baris di roleaccess (Packer::scan_packer_webcam tidak lagi membatasi role).
        $role_boleh = array_map('intval', array_column(
            $this->db->distinct()->select('roleid')->get('roleaccess')->result_array(), 'roleid'
        ));
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Tabel jejak tombol Batal Scan di Scan Resi Packer (Webcam).
     *
     * Batal Scan membuka kembali siklus scan pertama yang menggantung sekaligus
     * membuang rekamannya. Itu memang perlu -- barang kurang atau salah bisa
     * lama beresnya -- tapi tanpa catatan, urutan "scan, packing sampai selesai,
     * lalu Batal Scan" menghasilkan resi yang tersimpan normal dengan video
     * beberapa detik saja, dan tidak ada yang bisa melihatnya terjadi.
     */
    protected function run_batal_scan_packer_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblbatalscanpacker` (
          `id_batalscan` int(11) NOT NULL AUTO_INCREMENT,
          `noresi` varchar(100) NOT NULL,
          `id_user` int(11) DEFAULT NULL,
          `nama_komputer` varchar(50) DEFAULT NULL,
          `durasi_detik` int(11) NOT NULL DEFAULT 0,
          `tanggal_batal` datetime NOT NULL,
          PRIMARY KEY (`id_batalscan`),
          KEY `idx_noresi` (`noresi`),
          KEY `idx_tanggal_batal` (`tanggal_batal`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }

    /**
     * Tabel metadata rekaman video packing + menu "Video Packing" untuk CS.
     *
     * Berkas videonya sendiri ada di C:/video-packing/ -- di luar document
     * root, bisa diubah lewat kunci video_packing_dir di secrets.php (lihat
     * Video_packing_fcd); tabel ini hanya menyimpan siapa, kapan, berapa lama,
     * dan status rekamannya. Satu baris = satu sesi rekam (satu resi, satu
     * kali packing; bagian 2+ lahir kalau tab packer mati di tengah).
     */
    protected function run_video_packing_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblvideopacking` (
          `id_videopacking` int(11) NOT NULL AUTO_INCREMENT,
          `noresi` varchar(100) NOT NULL,
          `kode_sesi` varchar(40) NOT NULL,
          `nama_file` varchar(255) NOT NULL,
          `folder` varchar(20) NOT NULL,
          `bagian` int(11) NOT NULL DEFAULT 1,
          `mime_type` varchar(60) NOT NULL DEFAULT 'video/webm',
          `durasi_detik` int(11) NOT NULL DEFAULT 0,
          `ukuran_byte` bigint(20) NOT NULL DEFAULT 0,
          `status` enum('MEREKAM','SELESAI','TERPUTUS','DIBATALKAN') NOT NULL DEFAULT 'MEREKAM',
          `id_user` int(11) DEFAULT NULL,
          `nama_komputer` varchar(50) DEFAULT NULL,
          `mulai_at` datetime NOT NULL,
          `selesai_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_videopacking`),
          UNIQUE KEY `idx_kode_sesi` (`kode_sesi`),
          KEY `idx_noresi` (`noresi`),
          KEY `idx_mulai_at` (`mulai_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Menu "Video Packing" di grup TIM CS. Induknya diambil dari menu
        // Manajemen Komplain supaya ikut pindah kalau grup CS pernah ditata
        // ulang; 51 hanya cadangan. order_by id: bootstrap pernah jalan dua kali
        // serentak dan membuat baris menu dobel, jadi baris terkecil yang dipegang.
        $uri = 'cs/video-packing';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $menu_cs   = $this->db->get_where('menu', ['uri' => 'cs/complain-management'])->row();
            $parent_id = $menu_cs ? $menu_cs->parentid : 51;

            $this->db->insert('menu', [
                'name'      => 'Video Packing',
                'parentid'  => $parent_id,
                'uri'       => $uri,
                'icon'      => 'fa fa-video-camera',
                'sortorder' => 70,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // Hak akses SENGAJA cuma webmaster (roleid 1) selama fitur webcam masih
        // uji coba -- sama seperti menu Scan Resi Packer (Webcam). Kalau nanti
        // dibuka untuk tim CS, tambahkan roleid-nya di sini dan naikkan
        // BOOTSTRAP_VERSI; jangan menghapus baris roleaccess yang ada.
        $akses_ada = $this->db->get_where('roleaccess', ['roleid' => 1, 'menuid' => $menu_id])->row();
        if (!$akses_ada) {
            $this->db->insert('roleaccess', [
                'roleid'    => 1,
                'menuid'    => $menu_id,
                'created'   => date('Y-m-d H:i:s'),
                'createdby' => 1
            ]);
        }

        // Lokasi berkas (SSD dulu, dipindah ke HDD malam hari oleh Cron::pindah_video).
        // Arsip ikut ditambah saat ini juga: salin arsip dan tarik_balik() memakai
        // SELECT *, jadi susunan kolom keduanya harus sama. NULL = rekaman lama.
        $this->config->load('arsip', TRUE);
        $db_arsip = (string) $this->config->item('db_arsip', 'arsip');
        foreach (array_filter([$this->db->database, $db_arsip]) as $nama_db) {
            $kolom = $this->db->query("SELECT SUM(column_name = 'path_simpan') AS ada, COUNT(*) AS n
                FROM information_schema.columns WHERE table_schema = ? AND table_name = 'tblvideopacking'",
                [$nama_db])->row();
            if ($kolom && (int) $kolom->n > 0 && (int) $kolom->ada === 0) {
                $this->db->query("ALTER TABLE `{$nama_db}`.`tblvideopacking`
                    ADD COLUMN `path_simpan` VARCHAR(255) NULL DEFAULT NULL,
                    ADD COLUMN `dipindah_at` DATETIME NULL DEFAULT NULL");
            }
        }

        // Penanda berkas yang dibuang manual (dikirim ke Recycle Bin): baris tetap ada sebagai jejak, tetapi
        // tidak ikut hitungan Penyimpanan Video, daftar video CS, dan antrean finalisasi.
        if (!$this->db->field_exists('berkas_dihapus', 'tblvideopacking')) {
            $this->db->query("ALTER TABLE `tblvideopacking`
                ADD COLUMN `berkas_dihapus` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `berkas_dihapus_at` DATETIME NULL DEFAULT NULL");
        }

        // Kolom finalisasi (remux WebM oleh ffmpeg agar punya durasi/cues) dan
        // konversi MP4 atas permintaan CS. Keduanya dikerjakan Cron::finalisasi_video,
        // bukan di request upload, jadi statusnya harus tersimpan di tabel.
        // Baris lama otomatis BELUM -> ikut di-remux bertahap oleh cron.
        if (!$this->db->field_exists('finalisasi', 'tblvideopacking')) {
            $this->db->query("ALTER TABLE `tblvideopacking`
                ADD COLUMN `finalisasi` ENUM('BELUM','PROSES','SELESAI','GAGAL') NOT NULL DEFAULT 'BELUM' AFTER `selesai_at`,
                ADD COLUMN `finalisasi_percobaan` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0 AFTER `finalisasi`,
                ADD COLUMN `finalisasi_at` DATETIME DEFAULT NULL AFTER `finalisasi_percobaan`,
                ADD COLUMN `finalisasi_pesan` VARCHAR(255) DEFAULT NULL AFTER `finalisasi_at`,
                ADD COLUMN `mp4_status` ENUM('TIDAK','ANTRI','PROSES','SIAP','GAGAL') NOT NULL DEFAULT 'TIDAK' AFTER `finalisasi_pesan`,
                ADD COLUMN `mp4_nama_file` VARCHAR(255) DEFAULT NULL AFTER `mp4_status`,
                ADD COLUMN `mp4_ukuran_byte` BIGINT(20) NOT NULL DEFAULT 0 AFTER `mp4_nama_file`,
                ADD COLUMN `mp4_percobaan` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0 AFTER `mp4_ukuran_byte`,
                ADD COLUMN `mp4_diminta_at` DATETIME DEFAULT NULL AFTER `mp4_percobaan`,
                ADD COLUMN `mp4_diminta_oleh` INT(11) DEFAULT NULL AFTER `mp4_diminta_at`,
                ADD COLUMN `mp4_selesai_at` DATETIME DEFAULT NULL AFTER `mp4_diminta_oleh`,
                ADD COLUMN `mp4_pesan` VARCHAR(255) DEFAULT NULL AFTER `mp4_selesai_at`,
                ADD KEY `idx_finalisasi` (`finalisasi`),
                ADD KEY `idx_mp4_status` (`mp4_status`)");
        }
    }

    /**
     * Menu "Fake Video Packing" (TIM CS) + kolom penanda jenis rekaman.
     *
     * Dipakai kalau resi sudah selesai di-packing lewat Scan Resi Packer
     * (Webcam) tetapi videonya terhapus: resi direkam ulang di menu ini, dan
     * hasilnya disimpan sebagai berkas "<noresi>-F.webm" tanpa menyentuh data
     * packing maupun video yang sudah ada. Kolom `jenis` membedakan rekaman
     * ulang (FAKE) dari rekaman packing asli (NORMAL) -- tanpa kolom ini
     * nomor bagian rekaman asli bisa terhitung salah dan CS tidak bisa
     * membedakannya. Baris lama otomatis NORMAL.
     *
     * Hak akses: webmaster (1), admin (2), client packer (4). Daftar yang sama
     * dikunci di Fake_video_packing::ROLE_BOLEH dan Packer::ROLE_BOLEH_FAKE_VIDEO
     * (penjaga di controller); ketiganya harus sejalan. Kalau dibuka untuk role
     * lain, tambahkan di ketiganya lalu naikkan BOOTSTRAP_VERSI -- jangan
     * menghapus baris roleaccess yang ada.
     */
    protected function run_fake_video_packing_migration()
    {
        if ($this->db->table_exists('tblvideopacking') && !$this->db->field_exists('jenis', 'tblvideopacking')) {
            $this->db->query("ALTER TABLE `tblvideopacking`
                ADD COLUMN `jenis` ENUM('NORMAL','FAKE') NOT NULL DEFAULT 'NORMAL'");
        }

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $uri  = 'fake-video-packing';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $menu_cs   = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'cs/complain-management'])->row();
            $parent_id = $menu_cs ? $menu_cs->parentid : 51;

            $this->db->insert('menu', [
                'name'      => 'Fake Video Packing',
                'parentid'  => $parent_id,
                'uri'       => $uri,
                'icon'      => 'fa fa-video-camera',
                'sortorder' => 71,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 2, 4] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Controller Ngrok_control dihapus 17 Sep 2026 (ngrok tidak dipakai lagi,
     * akses LAN sudah lewat HTTPS Apache). Baris menunya disembunyikan, bukan
     * dihapus, dan roleaccess dibiarkan -- konsisten dengan migrasi lain.
     */
    protected function run_nonaktifkan_menu_ngrok()
    {
        $this->db->where('uri', 'ngrok_control')
                 ->where('isactive', 1)
                 ->update('menu', ['isactive' => 0]);
    }

    /**
     * Menu yang uri-nya tidak punya controller maupun route (klik = 404):
     * id 135 "Dashboard Operasional Harian" (dashboard-harian) dan
     * id 136 "Master Jadwal Kerja" (jadwal-kerja). Disembunyikan 17 Sep 2026;
     * roleaccess dibiarkan supaya tinggal diaktifkan lagi kalau fiturnya dibuat.
     */
    protected function run_nonaktifkan_menu_tanpa_route()
    {
        $this->db->where_in('uri', ['dashboard-harian', 'jadwal-kerja'])
                 ->where('isactive', 1)
                 ->update('menu', ['isactive' => 0]);
    }

    /**
     * Grup TIM ACCOUNTING (id 92) hanya memakai tiga menu: Upload Retur Jubelio
     * (158), Verifikasi Retur (137), Verifikasi Retur Komplain (157). Sisanya
     * disembunyikan 7 Nov 2026 (docs/ACCOUNTING.md); roleaccess dan kode
     * controller dibiarkan, jadi cukup isactive=1 untuk mengaktifkan kembali.
     */
    protected function run_nonaktifkan_menu_accounting_lain()
    {
        $this->db->where('parentid', 92)
                 ->where('isactive', 1)
                 ->where_not_in('id', [158, 137, 157])
                 ->update('menu', ['isactive' => 0]);
    }

    /**
     * Menu TIM CS -> "Daftar Masalah Picker New" + tabel riwayat prosesnya.
     *
     * Versi baru berdiri sendiri (controller Masalah_picker_new, model, view,
     * route) supaya menu lama "Daftar Masalah Picker" (cs/masalah-picker)
     * tetap utuh sebagai cadangan. Sumber datanya tetap tblmasalahpicker.
     *
     * tblmasalahpicker_proses mencatat tiap klik "Proses & Cetak" (siapa,
     * kapan, berapa picker/item); _item menyimpan snapshot tiap baris yang
     * ikut diproses -- termasuk picker yang terdeteksi, packer, dan no rak --
     * supaya slip bisa dicetak ulang persis meski data induknya berubah atau
     * dihapus lewat Laporan Masalah Picker (Restock).
     *
     * Hak akses: disamakan dengan pemegang menu lama "Daftar Masalah Picker"
     * per 17 Sep 2026 -- webmaster (1), admin (2), client packer (4), tim
     * retur (6), client orders (11) -- tetapi sebagai daftar tetap, bukan
     * disalin saat migrasi jalan, supaya perubahan hak akses menu lama di
     * kemudian hari tidak diam-diam ikut ke menu ini. Daftar yang sama dikunci
     * di Masalah_picker_new::ROLE_BOLEH (penjaga di controller); keduanya
     * harus sejalan. Tidak ada role "CS" tersendiri di tblhakakses; akun CS
     * tersebar di 1, 2, 6.
     */
    protected function run_masalah_picker_new_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblmasalahpicker_proses` (
          `id_proses` int(11) NOT NULL AUTO_INCREMENT,
          `waktu_proses` datetime NOT NULL,
          `id_user` int(11) NOT NULL,
          `nama_user` varchar(100) DEFAULT NULL,
          `jumlah_picker` int(11) NOT NULL DEFAULT 0,
          `jumlah_item` int(11) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id_proses`),
          KEY `idx_waktu_proses` (`waktu_proses`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblmasalahpicker_proses_item` (
          `id_proses_item` int(11) NOT NULL AUTO_INCREMENT,
          `id_proses` int(11) NOT NULL,
          `id_masalahpicker` int(11) NOT NULL,
          `kode_picker` int(11) DEFAULT NULL,
          `nama_picker` varchar(255) DEFAULT NULL,
          `nama_packer` varchar(255) DEFAULT NULL,
          `noresi` varchar(100) DEFAULT NULL,
          `sku` varchar(100) DEFAULT NULL,
          `nama_barang` varchar(255) DEFAULT NULL,
          `sku_salah` varchar(100) DEFAULT NULL,
          `qty_bermasalah` int(11) NOT NULL DEFAULT 0,
          `no_rak` varchar(100) DEFAULT NULL,
          `id_typemasalah` int(11) DEFAULT NULL,
          `type_masalah` varchar(100) DEFAULT NULL,
          `dicetak` tinyint(1) NOT NULL DEFAULT 1,
          PRIMARY KEY (`id_proses_item`),
          KEY `idx_id_proses` (`id_proses`),
          KEY `idx_id_masalahpicker` (`id_masalahpicker`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $uri_baru = 'masalah-picker-new';
        $uri_lama = 'cs/masalah-picker';

        $menu_lama = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_lama])->row();

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_baru])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Daftar Masalah Picker New',
                'parentid'  => $menu_lama ? $menu_lama->parentid : 51,
                'uri'       => $uri_baru,
                'icon'      => 'fa fa-print',
                'sortorder' => $menu_lama ? ((int) $menu_lama->sortorder + 1) : 1,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2, 4, 6, 11];
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Tabel antrean + menu TIM PICKER -> "Laporan Lost Scan Picker".
     *
     * Resi yang ditolak karena belum di-picker dilaporkan packer/HO ke antrean
     * ini; tim picker menentukan picker-nya lewat tombol Tambahkan Picker
     * (Lost_scan_picker_fcd::tambah_picker) -- baru setelah itu packer bisa
     * scan ulang, lalu HO. SKU/qty/rak tidak disimpan, dibaca dari
     * tbldetailprintresi saat tampil.
     *
     * Hak akses: webmaster (1), admin (2), tim retur (6) -- pola menu TIM
     * PICKER yang menulis atas nama orang lain (SCAN COMBINED, Master Picker,
     * Resi Pending). Daftar tetap; harus sejalan dengan
     * Lost_scan_picker::ROLE_BOLEH.
     */
    protected function run_lost_scan_picker_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tbllostscanpicker_pending` (
          `id_pending` int(11) NOT NULL AUTO_INCREMENT,
          `id_printresi` bigint(20) NOT NULL,
          `noresi` varchar(100) NOT NULL,
          `sumber` enum('PACKER','HO') NOT NULL DEFAULT 'PACKER',
          `dilaporkan_oleh` int(11) NOT NULL,
          `waktu_lapor` datetime NOT NULL,
          `status` enum('PENDING','SELESAI','SELESAI_LUAR') NOT NULL DEFAULT 'PENDING',
          `kode_picker` int(11) DEFAULT NULL,
          `diproses_oleh` int(11) DEFAULT NULL,
          `waktu_proses` datetime DEFAULT NULL,
          `id_resiambilbarang` int(11) DEFAULT NULL,
          `id_lostscanpacker` int(11) DEFAULT NULL,
          PRIMARY KEY (`id_pending`),
          KEY `idx_noresi_status` (`noresi`, `status`),
          KEY `idx_status_waktu` (`status`, `waktu_lapor`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $uri = 'lost-scan-picker';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Laporan Lost Scan Picker',
                'parentid'  => 19,
                'uri'       => $uri,
                'icon'      => 'fa fa-user-times',
                'sortorder' => 26, // tepat setelah SCAN COMBINED (25)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2, 6];
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM HO -> "Scan Paket NDD New".
     *
     * Versi baru berdiri sendiri (controller Scan_paket_ndd_new, model, view,
     * route) di samping menu lama "Scan Paket NDD" (scan_logistic) yang tetap
     * aktif sebagai cadangan. Tidak ada tabel baru: lost scan tetap ditulis
     * ke tbllostscanpacker lewat model lama.
     *
     * Hak akses: disamakan dengan pemegang menu lama per 18 Sep 2026 --
     * webmaster (1), admin (2), ho (5) -- sebagai daftar tetap, bukan disalin
     * saat migrasi jalan (alasan yang sama dengan run_masalah_picker_new_migration).
     */
    protected function run_scan_paket_ndd_new_migration()
    {
        $uri_baru = 'scan-paket-ndd-new';
        $uri_lama = 'scan_logistic';

        $menu_lama = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_lama])->row();

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_baru])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Scan Paket NDD New',
                'parentid'  => $menu_lama ? $menu_lama->parentid : 27,
                'uri'       => $uri_baru,
                'icon'      => $menu_lama ? $menu_lama->icon : 'fa fa-bolt',
                // +2, bukan +1: Laporan Paket NDD sudah memakai sortorder lama+1 (11),
                // jadi menu baru duduk tepat di bawahnya, tidak berebut urutan.
                'sortorder' => $menu_lama ? ((int) $menu_lama->sortorder + 2) : 12,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2, 5];
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PACKER -> "Salah Ambil Special" (controller Salah_ambil_special).
     *
     * Untuk batch resi spesial (1 SKU / 1 qty) yang salah diambil picker:
     * dua SKU diisi sekali, semua resi discan berantai, tiap resi langsung
     * jadi baris SALAH AMBIL di tblmasalahpicker. Tidak ada tabel baru.
     *
     * Hak akses disamakan dengan Scan Resi Packer (Webcam): webmaster (1) dan
     * client packer (4). Daftar yang sama dikunci di
     * Salah_ambil_special::ROLE_BOLEH; keduanya harus sejalan.
     */
    /**
     * Kolom tblsku.foto_lokal: nama berkas salinan lokal foto produk
     * (= md5(link_foto).ext di folder foto_produk_dir, bawaan C:/foto-produk/).
     * Diisi Cron::sinkron_foto_sku; dibaca helper foto_sku (URL asli dulu,
     * lokal hanya cadangan saat internet putus). Menambah kolom saja, tidak
     * menyentuh baris.
     */
    protected function run_foto_sku_lokal_migration()
    {
        if (!in_array('foto_lokal', $this->db->list_fields('tblsku'))) {
            $this->db->query("ALTER TABLE tblsku ADD COLUMN foto_lokal VARCHAR(64) DEFAULT NULL"
                . " COMMENT 'Nama berkas salinan lokal foto (folder foto_produk_dir, = md5(link_foto).ext), diisi cron sinkron_foto_sku'"
                . " AFTER link_foto");
        }
    }

    protected function run_salah_ambil_special_migration()
    {
        $uri = 'salah-ambil-special';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            // Induknya diambil dari menu Scan Resi Packer supaya ikut pindah kalau
            // grup TIM PACKER pernah ditata ulang; 24 hanya cadangan.
            $menu_asal = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'packer/scan_packer'])->row();
            $parent_id = $menu_asal ? $menu_asal->parentid : 24;

            $this->db->insert('menu', [
                'name'      => 'Salah Ambil Special',
                'parentid'  => $parent_id,
                'uri'       => $uri,
                'icon'      => 'fa fa-exchange',
                'sortorder' => 12,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 4, 11];
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM RESI -> "Upload Resi Spesial" (uri `picker/upload-resi-spesial`).
     *
     * Upload file Excel berisi banyak No Resi sekaligus untuk SATU Nama
     * Picker dengan status performa 1_SKU_PICKER, tanpa scan satu per satu.
     * Tidak ada tabel baru -- menulis lewat Picking_fcd::save() yang sama
     * dengan menu Scan Resi Picker, jadi aturan bisnisnya (double scan,
     * batal, selesai) satu sumber.
     *
     * Hak akses disamakan dengan menu "Upload Resi" (id 43) di grup yang
     * sama: webmaster (1), admin (2), tim retur (6).
     */
    protected function run_upload_resi_spesial_migration()
    {
        $uri = 'picker/upload-resi-spesial';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Upload Resi Spesial',
                'parentid'  => 6, // TIM RESI
                'uri'       => $uri,
                'icon'      => 'fa fa-upload',
                'sortorder' => 11, // tepat setelah "Upload Resi" (10)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2, 6];
        foreach ($role_boleh as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Daftar pegawai non-PICKER yang boleh dipilih di Upload Resi Spesial,
     * dikelola dari halaman itu sendiri. Menggantikan array pengecualian di
     * Picking_fcd::roster_picker_aktif().
     */
    protected function run_resi_spesial_picker_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_spesial_picker` (
          `id_pegawai` int(11) NOT NULL,
          `aktif` tinyint(1) NOT NULL DEFAULT 1,
          `created_by` int(11) NOT NULL DEFAULT 0,
          `created_at` datetime NOT NULL,
          `updated_by` int(11) NOT NULL DEFAULT 0,
          `updated_at` datetime NOT NULL,
          PRIMARY KEY (`id_pegawai`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Isi awal = daftar pengecualian lama. Hanya saat tabel masih kosong;
        // baris tidak pernah dihapus, jadi yang sudah dikeluarkan tidak kembali.
        if ($this->db->count_all('tblresi_spesial_picker') == 0) {
            $lama = ['FADILLAH' => 'QC', 'ENOS' => 'QC', 'SAHRUL' => 'RESI', 'REIHAN' => 'PICK', 'MUSTAQIM' => 'QC', 'JONATHAN' => 'QC', 'ABU' => 'HVN', 'INDRA' => 'PURC'];
            $sekarang = date('Y-m-d H:i:s');
            foreach ($this->db->query('SELECT kode_pegawai, nama_pegawai FROM tblpegawai')->result() as $p) {
                $bagian = array_map('trim', explode('-', $p->nama_pegawai));
                array_pop($bagian);
                $nama = strtoupper((string) array_shift($bagian));
                if (isset($lama[$nama]) && strcasecmp(implode(' - ', $bagian), $lama[$nama]) === 0) {
                    $this->db->query('INSERT IGNORE INTO tblresi_spesial_picker (id_pegawai, created_at, updated_at) VALUES (?, ?, ?)',
                        [$p->kode_pegawai, $sekarang, $sekarang]);
                }
            }
        }
    }

    /**
     * Menu TIM RESI -> "Update Picker Spesial" (uri `picker/update-picker-spesial`)
     * + tabel history per batch Upload Resi Spesial. Hak akses awal disalin dari
     * menu "Upload Resi Spesial", hanya saat menu dibuat (pencabutan akses lewat
     * halaman Access tidak dikembalikan). Alur: docs/UPDATE_PICKER_SPESIAL.md.
     */
    protected function run_update_picker_spesial_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_spesial_batch` (
          `id_batch` int(11) NOT NULL AUTO_INCREMENT,
          `id_pegawaipicker` int(11) NOT NULL,
          `id_pegawaipicker_awal` int(11) NOT NULL,
          `status_performa_id` int(11) NOT NULL,
          `nama_file` varchar(200) NOT NULL DEFAULT '',
          `total_diminta` int(11) NOT NULL DEFAULT 0,
          `created_by` int(11) NOT NULL,
          `created_at` datetime NOT NULL,
          `updated_by` int(11) DEFAULT NULL,
          `updated_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_batch`),
          KEY `idx_rsb_dibuat` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_spesial_batch_resi` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `id_batch` int(11) NOT NULL,
          `id_resi` bigint(20) NOT NULL,
          `noresi` varchar(190) NOT NULL,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_rsbr` (`id_batch`, `id_resi`),
          KEY `idx_rsbr_noresi` (`noresi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_spesial_batch_log` (
          `id_log` int(11) NOT NULL AUTO_INCREMENT,
          `id_batch` int(11) NOT NULL,
          `picker_lama` int(11) NOT NULL,
          `picker_baru` int(11) NOT NULL,
          `jumlah_diubah` int(11) NOT NULL,
          `jumlah_dilewati` int(11) NOT NULL,
          `changed_by` int(11) NOT NULL,
          `changed_at` datetime NOT NULL,
          PRIMARY KEY (`id_log`),
          KEY `idx_rsbl_batch` (`id_batch`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $uri = 'picker/update-picker-spesial';
        if ($this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row()) {
            return;
        }

        $this->db->insert('menu', [
            'name'      => 'Update Picker Spesial',
            'parentid'  => 6, // TIM RESI
            'uri'       => $uri,
            'icon'      => 'fa fa-exchange',
            'sortorder' => 12, // tepat setelah "Upload Resi Spesial" (11)
            'isactive'  => 1,
            'createdby' => 1,
            'created'   => date('Y-m-d H:i:s')
        ]);
        $menu_id = $this->db->insert_id();

        $roles = $this->db->query("SELECT DISTINCT r.roleid FROM roleaccess r JOIN menu m ON m.id = r.menuid
            WHERE m.uri = 'picker/upload-resi-spesial'")->result();
        foreach ($roles as $r) {
            $this->db->insert('roleaccess', [
                'roleid'    => $r->roleid,
                'menuid'    => $menu_id,
                'created'   => date('Y-m-d H:i:s'),
                'createdby' => 1
            ]);
        }
    }

    /**
     * Menu Laporan -> "Laporan Resi Spesial" (uri `laporan-resi-spesial`): per tanggal
     * scan picker, jumlah resi 1 SKU 1 QTY vs yang discan 1_SKU_PICKER, plus persen.
     * Baca-saja, tanpa tabel baru. Hak akses disamakan dengan "Upload Resi Spesial":
     * webmaster (1), admin (2), tim retur (6).
     */
    protected function run_laporan_resi_spesial_migration()
    {
        $uri = 'laporan-resi-spesial';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Laporan Resi Spesial',
                'parentid'  => 15, // Laporan
                'uri'       => $uri,
                'icon'      => 'fa fa-bar-chart-o',
                'sortorder' => 105, // setelah Laporan Resi Cancel (100)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 2, 6] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM MONITORING -> "Cabut SKU" (uri `cabut-sku`): SKU berkategori EOL / WP EOL / CUT dengan stok total
     * Jubelio <= 10. Stok disimpan di tblcabut_sku_stok dan hanya diperbarui saat tombol Perbarui diklik.
     * Juga memastikan kolom tblsku.kategori_sku ada (diisi dari Excel KATEGORI SKU, 17 Nov 2026).
     * Hak akses: hanya webmaster (1) -- harus sejalan dengan Cabut_sku::ROLE_BOLEH. Alur: docs/CABUT_SKU.md.
     */
    protected function run_cabut_sku_migration()
    {
        if (!in_array('kategori_sku', $this->db->list_fields('tblsku'))) {
            $this->db->query("ALTER TABLE tblsku ADD COLUMN kategori_sku VARCHAR(50) NULL DEFAULT NULL");
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS tblcabut_sku_stok (
            id_sku VARCHAR(100) NOT NULL,
            item_id INT DEFAULT NULL,
            stok_total INT NULL DEFAULT NULL COMMENT 'total_stocks.on_hand Jubelio',
            rak_jubelio VARCHAR(100) NULL DEFAULT NULL COMMENT 'rack_no Jubelio (/variations/v2/)',
            diperbarui DATETIME NOT NULL,
            PRIMARY KEY (id_sku),
            KEY idx_cabut_stok (stok_total)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Tabel versi pertama (2026-11-17.2) belum punya rak_jubelio dan stok_total-nya NOT NULL.
        if (!in_array('rak_jubelio', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok ADD COLUMN rak_jubelio VARCHAR(100) NULL DEFAULT NULL AFTER stok_total");
        }
        $this->db->query("ALTER TABLE tblcabut_sku_stok MODIFY stok_total INT NULL DEFAULT NULL");
        // Qty real: hitungan fisik yang diisi user lewat pop-up menu Cabut SKU (tidak ditimpa tombol Perbarui).
        if (!in_array('qty_real', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok
                ADD COLUMN qty_real INT UNSIGNED NULL DEFAULT NULL COMMENT 'hitungan fisik, bilangan bulat >= 0',
                ADD COLUMN qty_real_oleh VARCHAR(100) NULL DEFAULT NULL,
                ADD COLUMN qty_real_at DATETIME NULL DEFAULT NULL");
        }
        // Foto bukti qty real (nama berkas di assets/uploads/cabut_sku/).
        if (!in_array('qty_real_foto', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok ADD COLUMN qty_real_foto VARCHAR(100) NULL DEFAULT NULL");
        }

        // Rincian stok per gudang (Display Barang & Gudang Utama) dan no rak tujuan pemindahan (tab Perlu Isi No. Rak).
        if (!in_array('stok_display', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok
                ADD COLUMN stok_display INT NULL DEFAULT NULL COMMENT 'on_hand Display Barang (location -1)',
                ADD COLUMN stok_gudang INT NULL DEFAULT NULL COMMENT 'on_hand Gudang Utama (location 1)'");
        }
        // Stok Transit (location 0), diambil sama seperti Cek Top Level: angka On Available.
        if (!in_array('stok_transit', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok ADD COLUMN stok_transit INT NULL DEFAULT NULL COMMENT 'available Transit (location 0)'");
        }
        // Empat angka stok per gudang (On Hand sudah ada: stok_display / stok_gudang / stok_total; sisanya di sini).
        $kol_stok = $this->db->list_fields('tblcabut_sku_stok');
        $baru = [];
        foreach (['disp' => 'Display Barang', 'gud' => 'Gudang Utama', 'tot' => 'Total'] as $pfx => $nama) {
            foreach (['order' => 'on_order', 'reserved' => 'reserved', 'available' => 'available'] as $sfx => $ket) {
                if (!in_array($pfx . '_' . $sfx, $kol_stok)) {
                    $baru[] = "ADD COLUMN {$pfx}_{$sfx} INT NULL DEFAULT NULL COMMENT '{$ket} {$nama}'";
                }
            }
        }
        if ($baru) {
            $this->db->query('ALTER TABLE tblcabut_sku_stok ' . implode(', ', $baru));
        }
        if (!in_array('pindah_ke', $this->db->list_fields('tblcabut_sku_stok'))) {
            $this->db->query("ALTER TABLE tblcabut_sku_stok
                ADD COLUMN pindah_ke VARCHAR(50) NULL DEFAULT NULL COMMENT 'no rak tujuan, tanpa spasi',
                ADD COLUMN pindah_ke_oleh VARCHAR(100) NULL DEFAULT NULL,
                ADD COLUMN pindah_ke_at DATETIME NULL DEFAULT NULL");
        }

        $uri = 'cabut-sku';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Cabut SKU',
                'parentid'  => 83, // TIM MONITORING
                'uri'       => $uri,
                'icon'      => 'fa fa-scissors',
                'sortorder' => 13, // setelah Rekap Resi GD-BR (12)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PURCHASING -> "Update Kategori SKU" (uri `purchasing/update-kategori-sku`): upload Excel (SKU, Kategori)
     * untuk mengisi tblsku.kategori_sku. Nilai lama dicatat di tblkategori_sku_riwayat per batch.
     * Hak akses: webmaster (1) dan tim purchasing (7) -- sejalan dengan Kategori_sku::ROLE_BOLEH.
     * Alur: docs/KATEGORI_SKU.md.
     */
    protected function run_kategori_sku_migration()
    {
        if (!in_array('kategori_sku', $this->db->list_fields('tblsku'))) {
            $this->db->query("ALTER TABLE tblsku ADD COLUMN kategori_sku VARCHAR(50) NULL DEFAULT NULL");
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS tblkategori_sku_riwayat (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            batch VARCHAR(30) NOT NULL,
            id_sku VARCHAR(100) NOT NULL,
            kategori_lama VARCHAR(50) NULL DEFAULT NULL,
            kategori_baru VARCHAR(50) NULL DEFAULT NULL,
            id_user INT NULL DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_katriwayat_batch (batch),
            KEY idx_katriwayat_sku (id_sku)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        // Satu baris per upload yang berhasil (termasuk yang tidak mengubah apa pun), untuk info "Upload terakhir".
        $this->db->query("CREATE TABLE IF NOT EXISTS tblkategori_sku_upload (
            batch VARCHAR(30) NOT NULL,
            nama_file VARCHAR(255) NULL DEFAULT NULL,
            total INT UNSIGNED NOT NULL DEFAULT 0,
            berubah INT UNSIGNED NOT NULL DEFAULT 0,
            id_user INT NULL DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (batch),
            KEY idx_katupload_waktu (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $uri  = 'purchasing/update-kategori-sku';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PURCHASING'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'      => 'Update Kategori SKU',
                'parentid'  => $induk->id,
                'uri'       => $uri,
                'icon'      => 'fa fa-tags',
                'sortorder' => 9, // setelah Persetujuan Stok AKS27 (8)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 7] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PURCHASING -> "Kategori SKU" (uri `purchasing/kategori-sku`): daftar SKU + gambar + no rak + kategori,
     * baca-saja, dengan pencarian dan filter kategori multi-pilih. Tidak ada tabel baru.
     * Hak akses: webmaster (1) dan tim purchasing (7) -- sejalan dengan Daftar_kategori_sku::ROLE_BOLEH.
     */
    protected function run_daftar_kategori_sku_migration()
    {
        $uri  = 'purchasing/kategori-sku';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PURCHASING'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'      => 'Kategori SKU',
                'parentid'  => $induk->id,
                'uri'       => $uri,
                'icon'      => 'fa fa-list-alt',
                'sortorder' => 10, // setelah Update Kategori SKU (9)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 7] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PICKER -> "Bonus Picker" (laporan hasil hitung, baca-saja; tidak
     * ada tabel baru). Hak akses: hanya webmaster (1) --
     * harus sejalan dengan Bonus_picker::ROLE_BOLEH.
     */
    protected function run_bonus_picker_migration()
    {
        $uri = 'bonus-picker';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Bonus Picker',
                'parentid'  => 19, // TIM PICKER
                'uri'       => $uri,
                'icon'      => 'fa fa-money',
                'sortorder' => 27, // setelah Laporan Lost Scan Picker (26)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PACKER -> "Bonus Packer" (laporan hasil hitung, baca-saja; tidak
     * ada tabel baru). Hak akses: hanya webmaster (1) --
     * harus sejalan dengan Bonus_packer::ROLE_BOLEH.
     */
    protected function run_bonus_packer_migration()
    {
        $uri = 'bonus-packer';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Bonus Packer',
                'parentid'  => 24, // TIM PACKER
                'uri'       => $uri,
                'icon'      => 'fa fa-money',
                'sortorder' => 13, // setelah Salah Ambil Special (12)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu Laporan -> "Bonus Tahunan" (uri `bonus-tahunan`). Tanpa tabel baru.
     * Hak akses awal hanya webmaster (1) -- harus sejalan dengan
     * Bonus_tahunan::ROLE_BOLEH. Alur: docs/BONUS_TAHUNAN.md.
     */
    protected function run_bonus_tahunan_migration()
    {
        $uri = 'bonus-tahunan';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'      => 'Bonus Tahunan',
                'parentid'  => 15, // Laporan
                'uri'       => $uri,
                'icon'      => 'fa fa-trophy',
                'sortorder' => 110, // setelah Laporan Resi Spesial (105)
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu "Mode Arsip" (uri `arsip`) di tingkat atas, tepat di bawah root `/`.
     *
     * Akses ke menu ini = izin memakai Mode Arsip (lihat terapkan_mode_arsip dan
     * boleh_mode_arsip). Keputusan 21 Sep 2026: webmaster (1), admin (2),
     * tim retur (6), tim finance (10); role lain dibuka lewat halaman Access
     * bila butuh -- daftar di sini hanya nilai awal, tidak dipaksakan ulang.
     * Alur lengkap: docs/ARSIP_DATA.md.
     */
    protected function run_mode_arsip_migration()
    {
        $uri = 'arsip';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Mode Arsip',
                'parentid'    => 1,
                'uri'         => $uri,
                'icon'        => 'fa fa-archive',
                'sortorder'   => 98,
                'description' => 'Lihat data lama di iresis_arsip (hanya baca). Akses menu ini = izin memakai Mode Arsip.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();

            $role_boleh = [1, 2, 6, 10];
            foreach ($role_boleh as $roleid) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Paket Cancel tahap 1 (docs/PAKET_CANCEL.md §7–8): jejak scan yang
     * ditolak karena resi cancel + baris paket cancel per resi yang barangnya
     * sudah keluar display. Tidak ada menu baru di tahap ini.
     */
    protected function run_paket_cancel_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_paket` (
          `id_cancel_paket` int(11) NOT NULL AUTO_INCREMENT,
          `id_resi` bigint(20) NOT NULL,
          `noresi` varchar(100) NOT NULL,
          `status` enum('DITEMUKAN','DICEK','DIKIRIM','SELESAI') NOT NULL DEFAULT 'DITEMUKAN',
          `ditemukan_di` enum('PICKER','INBOUND','PACKER','HO') NOT NULL,
          `ditemukan_oleh` int(11) DEFAULT NULL,
          `ditemukan_komputer` varchar(50) DEFAULT NULL,
          `ditemukan_at` datetime NOT NULL,
          `jumlah_tolak` int(11) NOT NULL DEFAULT 1,
          `tolak_terakhir_di` enum('PICKER','INBOUND','PACKER','HO','LOST_SCAN') DEFAULT NULL,
          `tolak_terakhir_at` datetime DEFAULT NULL,
          `dicek_oleh` int(11) DEFAULT NULL,
          `dicek_at` datetime DEFAULT NULL,
          `id_batch` int(11) DEFAULT NULL,
          `selesai_at` datetime DEFAULT NULL,
          `catatan` varchar(255) DEFAULT NULL,
          `created_at` datetime NOT NULL,
          `updated_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_cancel_paket`),
          UNIQUE KEY `uq_cancel_paket_resi` (`id_resi`),
          KEY `idx_cancel_paket_status` (`status`, `ditemukan_at`),
          KEY `idx_cancel_paket_noresi` (`noresi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_paket_tolak` (
          `id_tolak` int(11) NOT NULL AUTO_INCREMENT,
          `id_resi` bigint(20) NOT NULL,
          `noresi` varchar(100) NOT NULL,
          `tahap` enum('PICKER','INBOUND','PACKER','HO','LOST_SCAN') NOT NULL,
          `alasan` varchar(30) NOT NULL,
          `id_user` int(11) DEFAULT NULL,
          `nama_komputer` varchar(50) DEFAULT NULL,
          `waktu` datetime NOT NULL,
          `keterangan` varchar(255) DEFAULT NULL,
          PRIMARY KEY (`id_tolak`),
          KEY `idx_cancel_tolak_resi` (`id_resi`, `waktu`),
          KEY `idx_cancel_tolak_waktu` (`waktu`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }

    /** Tipe masalah packer 7 "SELISIH PAKET CANCEL": selisih paket cancel dari HO / kurir, atas nama packer resi. */
    protected function run_tipe_masalah_packer_selisih_paket_cancel()
    {
        if (!$this->db->query("SELECT 1 FROM tbltypemasalahpacker WHERE id_typemasalahpacker = 7")->num_rows()) {
            $this->db->query("INSERT INTO tbltypemasalahpacker (id_typemasalahpacker, type_masalah) VALUES (7, 'SELISIH PAKET CANCEL')");
        }
    }

    /**
     * Tipe masalah picker 6 "SELISIH PAKET CANCEL" (docs/PAKET_CANCEL.md §13): selisih isi paket cancel
     * dicatat atas nama picker resi, tanpa poin bonus/KPI, tanpa slip cetak, dan tidak masuk Restock.
     * Hanya menambah satu baris referensi bila belum ada.
     */
    protected function run_tipe_masalah_selisih_paket_cancel()
    {
        if (!$this->db->query("SELECT 1 FROM tbltypemasalah WHERE id_typemasalah = 6")->num_rows()) {
            $this->db->query("INSERT INTO tbltypemasalah (id_typemasalah, type_masalah) VALUES (6, 'SELISIH PAKET CANCEL')");
        }
    }

    /**
     * Terima Paket Cancel & Laporan Paket Cancel (docs/PAKET_CANCEL.md §12): tim retur
     * menerima paket cancel dari packer / HO / kurir, mencatat isi (termasuk selisih
     * SKU & qty), lalu mencetak serah terima harian ke restock. Hanya menambah:
     * kolom baru di tblcancel_paket & tblcancel_paket_item (hapus = penanda, bukan
     * DELETE), tabel riwayat tblcancel_paket_log (insert-saja). Tabel
     * tblcancel_serah / tblcancel_serah_detail dari rancangan awal tidak dipakai
     * lagi tetapi dibiarkan. Dua menu di TIM RETUR; akses awal hanya role 1 --
     * buka untuk role tim retur lewat halaman Access.
     */
    protected function run_paket_cancel_terima_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_paket_item` (
          `id_item` int(11) NOT NULL AUTO_INCREMENT,
          `id_cancel_paket` int(11) NOT NULL,
          `id_resi` bigint(20) NOT NULL,
          `sku` varchar(100) NOT NULL,
          `no_rak` varchar(100) DEFAULT NULL,
          `qty_resi` int(11) NOT NULL DEFAULT 0,
          `qty_ditemukan` int(11) NOT NULL DEFAULT 0,
          `aktif` tinyint(1) NOT NULL DEFAULT 1,
          `created_at` datetime NOT NULL,
          PRIMARY KEY (`id_item`),
          KEY `idx_cancel_item_paket` (`id_cancel_paket`, `aktif`),
          KEY `idx_cancel_item_resi` (`id_resi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_paket_log` (
          `id_log` int(11) NOT NULL AUTO_INCREMENT,
          `id_cancel_paket` int(11) NOT NULL,
          `aksi` enum('TERIMA','EDIT','HAPUS') NOT NULL,
          `id_user` int(11) DEFAULT NULL,
          `waktu` datetime NOT NULL,
          `alasan` varchar(255) DEFAULT NULL,
          `detail` text DEFAULT NULL,
          PRIMARY KEY (`id_log`),
          KEY `idx_cancel_log_paket` (`id_cancel_paket`, `waktu`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket_item LIKE 'aktif'")->num_rows()) {
            $this->db->query("ALTER TABLE tblcancel_paket_item ADD COLUMN aktif tinyint(1) NOT NULL DEFAULT 1 AFTER qty_ditemukan");
        }

        $kolom = [
            'diterima_dari' => "ADD COLUMN diterima_dari enum('PACKER','HO','KURIR') DEFAULT NULL AFTER id_batch",
            'diedit_at'     => "ADD COLUMN diedit_at datetime DEFAULT NULL AFTER dicek_at",
            'diedit_oleh'   => "ADD COLUMN diedit_oleh int(11) DEFAULT NULL AFTER diedit_at",
            'dihapus_at'    => "ADD COLUMN dihapus_at datetime DEFAULT NULL AFTER diedit_oleh",
            'dihapus_oleh'  => "ADD COLUMN dihapus_oleh int(11) DEFAULT NULL AFTER dihapus_at",
            'alasan_hapus'  => "ADD COLUMN alasan_hapus varchar(255) DEFAULT NULL AFTER dihapus_oleh",
        ];
        foreach ($kolom as $nama => $ddl) {
            if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE '$nama'")->num_rows()) {
                $this->db->query("ALTER TABLE tblcancel_paket $ddl");
            }
        }
        // Kurir ikut jadi asal paket (enum hanya diperluas).
        $tipe = $this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE 'diterima_dari'")->row_array();
        if ($tipe && stripos($tipe['Type'], 'KURIR') === false) {
            $this->db->query("ALTER TABLE tblcancel_paket MODIFY diterima_dari enum('PACKER','HO','KURIR') DEFAULT NULL");
        }
        $tipe = $this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE 'ditemukan_di'")->row_array();
        if ($tipe && stripos($tipe['Type'], 'KURIR') === false) {
            $this->db->query("ALTER TABLE tblcancel_paket MODIFY ditemukan_di enum('PICKER','INBOUND','PACKER','HO','KURIR') NOT NULL");
        }

        // Barang diambil lebih dulu dari keranjang paket cancel lalu dikembalikan ke display
        // (tanda per paket; sumber pengganti QC / Restok bersifat opsional).
        $kolom_display = [
            'display_at'      => "ADD COLUMN display_at datetime DEFAULT NULL AFTER alasan_hapus",
            'display_oleh'    => "ADD COLUMN display_oleh int(11) DEFAULT NULL AFTER display_at",
            'display_sumber'  => "ADD COLUMN display_sumber enum('QC','RESTOK') DEFAULT NULL AFTER display_oleh",
            'display_catatan' => "ADD COLUMN display_catatan varchar(255) DEFAULT NULL AFTER display_sumber",
        ];
        foreach ($kolom_display as $nama => $ddl) {
            if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE '$nama'")->num_rows()) {
                $this->db->query("ALTER TABLE tblcancel_paket $ddl");
            }
        }
        // Status pengembalian paket ke restock, 2 tahap: serah terima dicetak -> selesai (centang di laporan).
        $kolom_kembali = [
            'serah_cetak_at'   => "ADD COLUMN serah_cetak_at datetime DEFAULT NULL AFTER display_catatan",
            'serah_cetak_oleh' => "ADD COLUMN serah_cetak_oleh int(11) DEFAULT NULL AFTER serah_cetak_at",
            'selesai_at'       => "ADD COLUMN selesai_at datetime DEFAULT NULL AFTER serah_cetak_oleh",
            'selesai_oleh'     => "ADD COLUMN selesai_oleh int(11) DEFAULT NULL AFTER selesai_at",
        ];
        foreach ($kolom_kembali as $nama => $ddl) {
            if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE '$nama'")->num_rows()) {
                $this->db->query("ALTER TABLE tblcancel_paket $ddl");
            }
        }
        // Jenis selisih per baris item (SESUAI / KURANG / LEBIH / SALAH_AMBIL / DI_LUAR_RESI), kode alasan,
        // SKU pasangan (salah ambil), dan ringkasan qty per jenis di paket. Dihitung ulang di server dari qty.
        $kolom_jenis_item = [
            'jenis'        => "ADD COLUMN jenis varchar(16) DEFAULT NULL AFTER qty_ditemukan",
            'kode_alasan'  => "ADD COLUMN kode_alasan varchar(24) DEFAULT NULL AFTER jenis",
            'pasangan_sku' => "ADD COLUMN pasangan_sku varchar(100) DEFAULT NULL AFTER kode_alasan",
        ];
        foreach ($kolom_jenis_item as $nama => $ddl) {
            if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket_item LIKE '$nama'")->num_rows()) {
                $this->db->query("ALTER TABLE tblcancel_paket_item $ddl");
            }
        }
        $kolom_total = [
            'total_kurang'      => "ADD COLUMN total_kurang int(11) NOT NULL DEFAULT 0 AFTER selesai_oleh",
            'total_lebih'       => "ADD COLUMN total_lebih int(11) NOT NULL DEFAULT 0 AFTER total_kurang",
            'total_salah_ambil' => "ADD COLUMN total_salah_ambil int(11) NOT NULL DEFAULT 0 AFTER total_lebih",
            'total_luar_resi'   => "ADD COLUMN total_luar_resi int(11) NOT NULL DEFAULT 0 AFTER total_salah_ambil",
        ];
        foreach ($kolom_total as $nama => $ddl) {
            if (!$this->db->query("SHOW COLUMNS FROM tblcancel_paket LIKE '$nama'")->num_rows()) {
                $this->db->query("ALTER TABLE tblcancel_paket $ddl");
            }
        }
        // Kejadian selisih per paket (satu baris per kejadian: KURANG / SALAH_AMBIL / LEBIH / DI_LUAR_RESI). Satu SKU bisa
        // punya beberapa kejadian (mis. A 5 -> A 2 + B 2 = salah ambil 2 + kurang 1), jadi tidak cukup satu kolom jenis per item.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_paket_selisih` (
          `id_selisih` int(11) NOT NULL AUTO_INCREMENT,
          `id_cancel_paket` int(11) NOT NULL,
          `id_resi` bigint(20) NOT NULL,
          `jenis` varchar(16) NOT NULL,
          `sku` varchar(100) NOT NULL,
          `pasangan_sku` varchar(100) DEFAULT NULL,
          `qty` int(11) NOT NULL DEFAULT 0,
          `aktif` tinyint(1) NOT NULL DEFAULT 1,
          `created_at` datetime NOT NULL,
          PRIMARY KEY (`id_selisih`),
          KEY `idx_cancel_selisih_paket` (`id_cancel_paket`, `aktif`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        $tipe = $this->db->query("SHOW COLUMNS FROM tblcancel_paket_log LIKE 'aksi'")->row_array();
        if ($tipe && stripos($tipe['Type'], 'BATAL_SELESAI') === false) {
            $this->db->query("ALTER TABLE tblcancel_paket_log MODIFY aksi enum('TERIMA','EDIT','HAPUS','DISPLAY','BATAL_DISPLAY','SELESAI','BATAL_SELESAI') NOT NULL");
        }

        // Catatan barang kembali ke display per SKU & qty (dari paket diterima, atau tanpa resi).
        // Insert-saja; batal = batal_at terisi.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblcancel_display` (
          `id_display` int(11) NOT NULL AUTO_INCREMENT,
          `id_cancel_paket` int(11) DEFAULT NULL,
          `noresi` varchar(100) DEFAULT NULL,
          `sku` varchar(100) NOT NULL,
          `qty` int(11) NOT NULL,
          `sumber` enum('QC','RESTOK') DEFAULT NULL,
          `catatan` varchar(255) DEFAULT NULL,
          `dibuat_oleh` int(11) DEFAULT NULL,
          `dibuat_at` datetime NOT NULL,
          `batal_at` datetime DEFAULT NULL,
          `batal_oleh` int(11) DEFAULT NULL,
          PRIMARY KEY (`id_display`),
          KEY `idx_cancel_display_paket` (`id_cancel_paket`, `batal_at`),
          KEY `idx_cancel_display_waktu` (`dibuat_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Indeks SKU untuk kartu Keranjang Paket Cancel di Cek Top Level (cari stok satu SKU tanpa memindai seluruh tabel).
        if (!$this->db->query("SHOW INDEX FROM tblcancel_paket_item WHERE Key_name = 'idx_cancel_item_sku'")->num_rows()) {
            $this->db->query("ALTER TABLE tblcancel_paket_item ADD KEY `idx_cancel_item_sku` (`sku`, `aktif`)");
        }

        $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM RETUR'])->row();
        if (!$induk) {
            return;
        }
        $daftar = [
            ['Terima Paket Cancel',  'paket-cancel/terima',  'fa fa-inbox',     12, 'Tim retur menerima paket cancel dari packer / HO / kurir: scan resi, cocokkan SKU & qty.'],
            ['Laporan Paket Cancel', 'paket-cancel/laporan', 'fa fa-file-text', 62, 'Laporan paket cancel diterima, edit / hapus, dan cetak serah terima harian ke restock.'],
            ['Stok Paket Cancel',    'paket-cancel/stok',    'fa fa-cubes',     63, 'Stok barang paket cancel yang sudah diterima tapi belum selesai, per SKU, sesuai isi fisik hasil pengecekan (bukan SKU di resi).'],
        ];
        foreach ($daftar as $m) {
            if ($this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $m[1]])->row()) {
                continue;
            }
            $this->db->insert('menu', [
                'name' => $m[0], 'parentid' => $induk->id, 'uri' => $m[1], 'icon' => $m[2],
                'sortorder' => $m[3], 'description' => $m[4], 'isactive' => 1,
                'createdby' => 1, 'created' => date('Y-m-d H:i:s')
            ]);
            $this->db->insert('roleaccess', [
                'roleid' => 1, 'menuid' => $this->db->insert_id(),
                'created' => date('Y-m-d H:i:s'), 'createdby' => 1
            ]);
        }
    }

    /**
     * Menu "Stok Retur Buka" di grup TIM RETUR (uri `retur/stok-retur-buka`): stok barang retur sudah
     * dibuka (KE_DISPLAY) yang belum diverifikasi accounting. Baca saja, tanpa tabel baru. Hak akses
     * disalin dari Stok Paket Cancel dan Daftar Retur Penjualan (hanya menambah, tidak pernah menghapus).
     */
    protected function run_stok_retur_buka_menu_migration()
    {
        $uri = 'retur/stok-retur-buka';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'paket-cancel/stok'])->row();
            if (!$saudara) {
                $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/daftar-retur-penjualan'])->row();
            }
            if (!$saudara) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Stok Retur Buka',
                'parentid'    => $saudara->parentid,
                'uri'         => $uri,
                'icon'        => 'fa fa-cubes',
                'sortorder'   => 64,
                'description' => 'Stok barang retur yang sudah dibuka (ke display) tetapi belum diverifikasi accounting, per SKU.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1];
        foreach (['paket-cancel/stok', 'retur/daftar-retur-penjualan'] as $u) {
            $m = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $u])->row();
            if ($m) {
                $role_boleh = array_merge($role_boleh, array_column($this->db->get_where('roleaccess', ['menuid' => $m->id])->result_array(), 'roleid'));
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid' => $roleid, 'menuid' => $menu_id,
                    'created' => date('Y-m-d H:i:s'), 'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu "Pemenuhan Kirim Harian" di grup TIM MONITORING, paling atas
     * (docs/PEMENUHAN_KIRIM_HARIAN.md), plus tiga setelan bawaannya di
     * tb_config_operasional. Setelan yang sudah ada tidak ditimpa. Baris
     * pkh_jam_upload_terlambat (versi 2026-09-24.2) tidak dipakai lagi sejak
     * aturan wajib memakai batas kirim MP; barisnya dibiarkan.
     *
     * Hak akses disalin dari menu saudaranya, Laporan Pesanan Masuk (per 24 Sep
     * 2026: role 1, 2, 6); role lain dibuka lewat halaman Access.
     */
    protected function run_pemenuhan_kirim_harian_migration()
    {
        $uri = 'monitoring/pemenuhan-kirim-harian';

        // Urutan dikunci ke id terkecil -- lihat catatan di run_menu_scan_packer_webcam.
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'monitoring/laporan_pesanan_masuk'])->row();

            $this->db->insert('menu', [
                'name'        => 'Pemenuhan Kirim Harian',
                'parentid'    => $saudara ? $saudara->parentid : 83,
                'uri'         => $uri,
                'icon'        => 'fa fa-truck',
                'sortorder'   => 10,
                'description' => 'Resi wajib keluar hari ini, progres picker/packer/HO, dan hitungan OT/perbantuan packer.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();

            $role_boleh = $saudara
                ? array_column($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result_array(), 'roleid')
                : [];
            if (empty($role_boleh)) {
                $role_boleh = [1, 2, 6];
            }
            foreach (array_unique($role_boleh) as $roleid) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        $setelan = [
            'pkh_jam_selesai_packer' => ['18:00', 'Jam selesai kerja packer (menu Pemenuhan Kirim Harian)'],
            'pkh_default_packer'     => ['8', 'Jumlah packer bawaan di hitungan OT/perbantuan (menu Pemenuhan Kirim Harian)'],
            'pkh_batas_per_packer'   => ['120', 'Batas paket >1 Qty per packer sampai jam selesai (menu Pemenuhan Kirim Harian)'],
        ];
        foreach ($setelan as $kunci => $isi) {
            if (!$this->db->get_where('tb_config_operasional', ['kunci' => $kunci])->row()) {
                $this->db->insert('tb_config_operasional', ['kunci' => $kunci, 'nilai' => $isi[0], 'keterangan' => $isi[1]]);
            }
        }
    }

    /**
     * Menu "Penyimpanan Video" di grup TIM MONITORING: total video + ukuran per
     * tanggal di HDD backup, sisa ruang, dan perkiraan kapan penuh. Tanpa tabel
     * baru. Induk dan hak akses disalin dari menu saudara Pemenuhan Kirim Harian.
     */
    protected function run_penyimpanan_video_migration()
    {
        $uri = 'monitoring/penyimpanan-video';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if ($menu) {
            return;
        }

        $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'monitoring/pemenuhan-kirim-harian'])->row();

        $this->db->insert('menu', [
            'name'        => 'Penyimpanan Video',
            'parentid'    => $saudara ? $saudara->parentid : 83,
            'uri'         => $uri,
            'icon'        => 'fa fa-hdd-o',
            'sortorder'   => 11,
            'description' => 'Total video dan ukuran per tanggal di HDD backup, sisa ruang, dan perkiraan kapan penuh.',
            'isactive'    => 1,
            'createdby'   => 1,
            'created'     => date('Y-m-d H:i:s')
        ]);
        $menu_id = $this->db->insert_id();

        $role_boleh = $saudara
            ? array_column($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result_array(), 'roleid')
            : [];
        if (empty($role_boleh)) {
            $role_boleh = [1, 2, 6];
        }
        foreach (array_unique($role_boleh) as $roleid) {
            $this->db->insert('roleaccess', [
                'roleid'    => $roleid,
                'menuid'    => $menu_id,
                'created'   => date('Y-m-d H:i:s'),
                'createdby' => 1
            ]);
        }
    }

    /**
     * Menu "Terima Retur" (TIM HO): retur ekspedisi + retur komplain dalam satu layar scan
     * (docs/TERIMA_RETUR_HO.md). Tanpa tabel baru -- menulis ke tblresiretur seperti menu lama.
     * Induk dan hak akses mengikuti menu saudara "Lost Scan HO" (lost_scan_packer/input/ho),
     * ditambah role 5 (HO). Hanya menambah baris roleaccess; yang sudah ada tidak diubah.
     */
    /**
     * Riwayat cetak Serah Terima dari Daftar Retur Penjualan (tab Sudah dibuka). Sebelumnya cetak tidak meninggalkan
     * jejak. Satu baris per resi per kali cetak: waktu, petugas (id_user + teks NOABSEN - NAMA - ROLE saat itu), kode batch.
     * Kolom no_resi latin1 supaya cocok dengan tblresiretur / tblbukaretur.
     */
    protected function run_serah_terima_retur_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblretur_serah_terima` (
          `id_serah` int(11) NOT NULL AUTO_INCREMENT,
          `no_resi` varchar(100) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
          `tanggal_serah` datetime NOT NULL,
          `id_pegawai` int(11) NOT NULL,
          `petugas` varchar(255) DEFAULT NULL,
          `batch` varchar(40) DEFAULT NULL,
          PRIMARY KEY (`id_serah`),
          KEY `idx_serah_resi` (`no_resi`),
          KEY `idx_serah_tgl` (`tanggal_serah`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Cetak ulang: tiap cetak = satu baris; cetak_ke = urutan cetak resi itu (1 = serah terima pertama), is_ulang = 1 untuk cetak ke-2 dst.
        foreach (array('cetak_ke' => "int(11) NOT NULL DEFAULT 1", 'is_ulang' => "tinyint(1) NOT NULL DEFAULT 0") as $kolom => $def) {
            $ada = $this->db->query("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema = DATABASE()
                AND table_name = 'tblretur_serah_terima' AND column_name = ?", array($kolom))->row();
            if ((int) $ada->n === 0) {
                $this->db->query("ALTER TABLE `tblretur_serah_terima` ADD COLUMN `{$kolom}` {$def}");
            }
        }
    }

    /**
     * Menu TIM CS -> "Scan Resi Kurangan" + tabel tblresi_kurangan (docs/SCAN_RESI_KURANGAN.md).
     *
     * noresi_aktif berisi resi selama baris aktif dan NULL setelah di-soft-delete;
     * UNIQUE di kolom itu mencegah resi aktif ganda tapi tetap membolehkan resi
     * yang pernah dihapus discan lagi (MySQL membolehkan banyak NULL di UNIQUE).
     *
     * Hak akses disalin dari Manajemen Komplain CS New (+ role 1 dan 2), sebagai
     * tambahan baris roleaccess saja -- yang sudah ada tidak diubah.
     */
    protected function run_scan_resi_kurangan_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_kurangan` (
          `id_kurangan` int(11) NOT NULL AUTO_INCREMENT,
          `noresi` varchar(100) NOT NULL,
          `noresi_aktif` varchar(100) DEFAULT NULL,
          `scan_at` datetime NOT NULL,
          `scan_by` int(11) NOT NULL,
          `no_absen_input` varchar(20) DEFAULT NULL,
          `nama_penginput` varchar(100) DEFAULT NULL,
          `updated_at` datetime DEFAULT NULL,
          `updated_by` int(11) DEFAULT NULL,
          `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
          `deleted_at` datetime DEFAULT NULL,
          `deleted_by` int(11) DEFAULT NULL,
          PRIMARY KEY (`id_kurangan`),
          UNIQUE KEY `uq_kurangan_resi_aktif` (`noresi_aktif`),
          KEY `idx_kurangan_scan` (`is_deleted`, `scan_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 2026-12-11.1: SKU kurang. Resi satuan/spesial otomatis, kombinasi dipilih user saat scan (docs/SCAN_RESI_KURANGAN.md).
        // Saat kolom sku baru ditambahkan, resi lama yang tepat 1 SKU dilengkapi sekali (kombinasi dibiarkan kosong);
        // sebelum itu tabel dicadangkan ke tblresi_kurangan_bak_20261211.
        $baru = FALSE;
        foreach (array('sku' => 'varchar(100) DEFAULT NULL', 'qty_kurang' => 'int(11) DEFAULT NULL') as $kolom => $def) {
            $ada = $this->db->query("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema = DATABASE()
                AND table_name = 'tblresi_kurangan' AND column_name = ?", array($kolom))->row();
            if ((int) $ada->n === 0) {
                if (!$baru) {
                    $this->db->query("CREATE TABLE IF NOT EXISTS `tblresi_kurangan_bak_20261211` AS SELECT * FROM `tblresi_kurangan`");
                    $baru = TRUE;
                }
                $this->db->query("ALTER TABLE `tblresi_kurangan` ADD COLUMN `{$kolom}` {$def}");
            }
        }
        if ($baru) {
            try {
                $this->load->model('scan_resi_kurangan_fcd');
                $lengkap = $this->scan_resi_kurangan_fcd->lengkapi_sku_lama();
                log_message('error', 'Scan resi kurangan: SKU resi lama dilengkapi ' . json_encode($lengkap));
            } catch (Throwable $e) {
                log_message('error', 'Scan resi kurangan: gagal melengkapi SKU resi lama: ' . $e->getMessage());
            }
        }

        // 2026-12-11.3: satu resi kombinasi boleh punya beberapa SKU kurang (dipisah koma) -> kolom sku diperlebar.
        $lebar = $this->db->query("SELECT CHARACTER_MAXIMUM_LENGTH n FROM information_schema.columns WHERE table_schema = DATABASE()
            AND table_name = 'tblresi_kurangan' AND column_name = 'sku'")->row();
        if ($lebar && (int) $lebar->n > 0 && (int) $lebar->n < 500) {
            $this->db->query("ALTER TABLE `tblresi_kurangan` MODIFY `sku` varchar(500) DEFAULT NULL");
        }

        $uri   = 'scan-resi-kurangan';
        $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'cs-new/complain-management'])->row();

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Scan Resi Kurangan',
                'parentid'    => $induk ? $induk->parentid : 51,
                'uri'         => $uri,
                'icon'        => 'fa fa-barcode',
                'sortorder'   => 60,
                'description' => 'Scan resi paket kurangan; daftar bisa diedit atau dihapus kalau salah scan.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // 2026-12-10.2: Scan Resi Kurangan persis di atas Cek Top Level (61). Manajemen Komplain (sebelumnya 60)
        // digeser ke 59 supaya tiap menu punya urutan sendiri. Hanya sortorder yang berubah, dan hanya bila belum
        // sesuai (aman dijalankan berulang).
        $tgl = date('Y-m-d H:i:s');
        $this->db->where(array('uri' => 'cs/complain-management', 'sortorder' => 60))
            ->update('menu', array('sortorder' => 59, 'updatedby' => 1, 'updated' => $tgl));
        $this->db->where(array('id' => $menu_id, 'sortorder <>' => 60))
            ->update('menu', array('sortorder' => 60, 'updatedby' => 1, 'updated' => $tgl));

        $role_boleh = [1, 2];
        if ($induk) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $induk->id])->result_array() as $r) {
                $role_boleh[] = (int) $r['roleid'];
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM RESI -> "Input SPX Instant" + tabel tblspx_instant (docs/SPX_INSTANT.md). Hak akses disalin
     * dari menu Upload Resi (receipt/upload_receipt) sebagai tambahan baris roleaccess saja.
     */
    protected function run_spx_instant_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblspx_instant` (
          `id_instant` int(11) NOT NULL AUTO_INCREMENT,
          `no_pesanan` varchar(100) NOT NULL,
          `noresi_instant` varchar(60) NOT NULL,
          `noresi_asli` varchar(255) DEFAULT NULL,
          `id_printresi` bigint(20) unsigned DEFAULT NULL,
          `dibuat_oleh` int(11) DEFAULT NULL,
          `dibuat_nama` varchar(100) DEFAULT NULL,
          `dibuat_at` datetime NOT NULL,
          `diganti_at` datetime DEFAULT NULL,
          PRIMARY KEY (`id_instant`),
          UNIQUE KEY `uq_instant_pesanan` (`no_pesanan`),
          UNIQUE KEY `uq_instant_resi` (`noresi_instant`),
          KEY `idx_instant_tunggu` (`diganti_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $uri  = 'spx-instant';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Input SPX Instant',
                'parentid'    => 6, // TIM RESI
                'uri'         => $uri,
                'icon'        => 'fa fa-bolt',
                'sortorder'   => 13,
                'description' => 'Scan no pesanan SPX Instant; data diambil dari Jubelio dengan resi sementara INSTANT-.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2];
        $sumber = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'receipt/upload_receipt'])->row();
        if ($sumber) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $sumber->id])->result_array() as $r) {
                $role_boleh[] = (int) $r['roleid'];
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM RETUR -> "Scan Retur (Webcam)" (docs/SCAN_RETUR_WEBCAM.md). Tanpa tabel baru:
     * menulis ke tblresiretur/tblbukaretur seperti Scan Retur. Hak akses disalin dari menu
     * Scan Retur (retur/scan_retur) sebagai tambahan baris roleaccess saja.
     */
    protected function run_scan_retur_webcam_migration()
    {
        // Tahap 2 (docs/RANCANGAN_SCAN_RETUR_WEBCAM.md): jenis rekaman RETUR + log Buka Kunci Rekam (K12).
        // Menambah anggota ENUM di akhir daftar (tanpa menulis ulang baris); baris lama tetap NORMAL/FAKE.
        // Sesudah deploy jalankan: php index.php cron arsip_harian cek_skema (samakan skema arsip).
        if ($this->db->table_exists('tblvideopacking') && $this->db->field_exists('jenis', 'tblvideopacking')) {
            $kol = $this->db->query("SHOW COLUMNS FROM tblvideopacking LIKE 'jenis'")->row_array();
            if (!empty($kol['Type']) && stripos($kol['Type'], "'RETUR'") === FALSE) {
                $this->db->query("ALTER TABLE `tblvideopacking`
                    MODIFY COLUMN `jenis` ENUM('NORMAL','FAKE','RETUR') NOT NULL DEFAULT 'NORMAL'");
            }
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblvideo_retur_buka_kunci` (
          `id_buka_kunci` int(11) NOT NULL AUTO_INCREMENT,
          `noresi` varchar(100) NOT NULL,
          `id_video_asal` int(11) DEFAULT NULL,
          `alasan` varchar(255) NOT NULL,
          `dibuka_by` int(11) NOT NULL,
          `dibuka_at` datetime NOT NULL,
          PRIMARY KEY (`id_buka_kunci`),
          KEY `idx_buka_kunci_resi` (`noresi`, `dibuka_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/scan_retur'])->row();

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'scan-retur-webcam'])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Scan Retur (Webcam)',
                'parentid'    => $induk ? $induk->parentid : 30,
                'uri'         => 'scan-retur-webcam',
                'icon'        => 'fa fa-video-camera',
                'sortorder'   => 11,
                'description' => 'Salinan mandiri Scan Retur untuk pengembangan fitur webcam.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1, 2];
        if ($induk) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $induk->id])->result_array() as $r) {
                $role_boleh[] = (int) $r['roleid'];
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu Retur -> Video Retur (cs/video_retur): lihat dan putar rekaman Buka Retur. Hak akses = gabungan
     * hak menu Scan Retur (retur/scan_retur) dan CS Video Packing (cs/video-packing), plus role 1 dan 2.
     */
    protected function run_video_retur_menu_migration()
    {
        $uri = 'retur/video-retur';
        $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/scan_retur'])->row();

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Video Retur',
                'parentid'    => $induk ? $induk->parentid : 30,
                'uri'         => $uri,
                'icon'        => 'fa fa-video-camera',
                'sortorder'   => 12,
                'description' => 'Cari dan putar video Buka Retur (rekaman Scan Retur Webcam) berdasarkan nomor resi.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role = [1, 2];
        foreach (['retur/scan_retur', 'cs/video-packing'] as $uri_sumber) {
            $sumber = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_sumber])->row();
            if ($sumber) {
                foreach ($this->db->get_where('roleaccess', ['menuid' => $sumber->id])->result_array() as $r) {
                    $role[] = (int) $r['roleid'];
                }
            }
        }
        foreach (array_unique($role) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    protected function run_terima_retur_ho_migration()
    {
        $uri = 'terima-retur-ho';
        $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'lost_scan_packer/input/ho'])->row();

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $this->db->insert('menu', [
                'name'        => 'Terima Retur',
                'parentid'    => $saudara ? $saudara->parentid : 27,
                'uri'         => $uri,
                'icon'        => 'fa fa-undo',
                'sortorder'   => 5,
                'description' => 'Terima retur dengan scan beruntun: Retur Ekspedisi (gagal kirim) atau Retur Komplain (pengembalian barang).',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // Jejak hapus resi salah scan: salinan baris tblresiretur + siapa/kapan dihapus.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblresiretur_salah_scan` LIKE `tblresiretur`");
        foreach (array('dihapus_oleh' => "int(11) DEFAULT NULL", 'dihapus_at' => "datetime DEFAULT NULL") as $kolom => $def) {
            $ada = $this->db->query("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema = DATABASE()
                AND table_name = 'tblresiretur_salah_scan' AND column_name = ?", array($kolom))->row();
            if ((int) $ada->n === 0) {
                $this->db->query("ALTER TABLE `tblresiretur_salah_scan` ADD COLUMN `{$kolom}` {$def}");
            }
        }

        $role_boleh = [1, 5];
        if ($saudara) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result_array() as $r) {
                $role_boleh[] = (int) $r['roleid'];
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        // Menu anak "Batal Scan Terima Retur" (hapus resi salah scan): sebelumnya kartu di layar Terima Retur.
        // Induk sama dengan Terima Retur; hak akses disalin dari Terima Retur (+ role 1 dan 5).
        $uri_batal = 'batal-scan-terima-retur';
        $batal = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri_batal])->row();
        if (!$batal) {
            $this->db->insert('menu', [
                'name'        => 'Batal Scan Terima Retur',
                'parentid'    => $saudara ? $saudara->parentid : 27,
                'uri'         => $uri_batal,
                'icon'        => 'fa fa-eraser',
                'sortorder'   => 6,
                'description' => 'Hapus resi yang salah scan di Terima Retur (mis. paket reguler/NDD) dari data retur.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $batal_id = $this->db->insert_id();
        } else {
            $batal_id = $batal->id;
        }
        $role_batal = [1, 5];
        foreach ($this->db->get_where('roleaccess', ['menuid' => $menu_id])->result_array() as $r) {
            $role_batal[] = (int) $r['roleid'];
        }
        foreach (array_unique($role_batal) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $batal_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $batal_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Cek barang gedung baru (GD-BR): tim resi menandai resi gedung baru, pengecek gedung
     * baru dan packer mencocokkan barang dengan resi (docs/GDBR.md). Tiga tabel baru
     * (tblgdbr_resi, tblgdbr_cek, tblgdbr_cek_item) dan dua menu anak TIM MONITORING:
     * Scan Resi GD-BR dan Rekap Resi GD-BR. Hanya menambah; tidak menyentuh tabel lama.
     *
     * Hak akses: role 1 (webmaster), 2 (admin, termasuk tim resi), 4 (client packer), 5 (HO), dan
     * 12 (tim restok). Akses diatur per role, jadi semua akun aktif di role itu ikut bisa membuka
     * menu ini (role 2 juga berisi akun CS); persempit lewat halaman Access bila perlu. Hanya
     * menambah baris roleaccess; yang sudah ada tidak diubah.
     */
    protected function run_gdbr_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblgdbr_resi` (
          `id_gdbr` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `id_resi` bigint(20) unsigned NOT NULL,
          `noresi` varchar(255) NOT NULL,
          `ditandai_oleh` int(10) unsigned NOT NULL,
          `petugas_absen` varchar(10) DEFAULT NULL,
          `petugas_nama` varchar(100) DEFAULT NULL,
          `petugas_role` varchar(50) DEFAULT NULL,
          `ditandai_at` datetime NOT NULL,
          PRIMARY KEY (`id_gdbr`),
          UNIQUE KEY `uq_gdbr_resi` (`id_resi`),
          KEY `idx_gdbr_noresi` (`noresi`),
          KEY `idx_gdbr_tanggal` (`ditandai_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblgdbr_cek` (
          `id_cek` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `id_gdbr` int(10) unsigned NOT NULL,
          `tahap` enum('GEDUNG_BARU','PACKER') NOT NULL,
          `id_user` int(10) unsigned NOT NULL,
          `petugas_absen` varchar(10) DEFAULT NULL,
          `petugas_nama` varchar(100) DEFAULT NULL,
          `petugas_role` varchar(50) DEFAULT NULL,
          `waktu_scan` datetime NOT NULL,
          `qty_kurang` int(11) NOT NULL DEFAULT 0,
          `qty_lebih` int(11) NOT NULL DEFAULT 0,
          `qty_salah` int(11) NOT NULL DEFAULT 0,
          `lain` tinyint(1) NOT NULL DEFAULT 0,
          `sesuai` tinyint(1) NOT NULL DEFAULT 1,
          `catatan` varchar(255) DEFAULT NULL,
          `nama_komputer` varchar(50) DEFAULT NULL,
          `created_at` datetime NOT NULL,
          PRIMARY KEY (`id_cek`),
          UNIQUE KEY `uq_gdbr_cek_tahap` (`id_gdbr`, `tahap`),
          KEY `idx_gdbr_cek_waktu` (`waktu_scan`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblgdbr_cek_item` (
          `id_item` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `id_cek` int(10) unsigned NOT NULL,
          `sku` varchar(100) NOT NULL,
          `qty_resi` int(11) NOT NULL DEFAULT 0,
          `qty_ada` int(11) NOT NULL DEFAULT 0,
          `di_luar_resi` tinyint(1) NOT NULL DEFAULT 0,
          PRIMARY KEY (`id_item`),
          KEY `idx_gdbr_item_cek` (`id_cek`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Edit/hapus khusus webmaster (2026-11-03.3): hapus = soft-delete (dihapus_at), edit dicatat (diubah_at).
        $tambah_kolom = [
            ['tblgdbr_resi', 'dihapus_at',   'datetime DEFAULT NULL'],
            ['tblgdbr_resi', 'dihapus_oleh', 'varchar(100) DEFAULT NULL'],
            ['tblgdbr_cek',  'diubah_at',    'datetime DEFAULT NULL'],
            ['tblgdbr_cek',  'diubah_oleh',  'varchar(100) DEFAULT NULL'],
        ];
        foreach ($tambah_kolom as $k) {
            if (!$this->db->query("SHOW COLUMNS FROM `{$k[0]}` LIKE '{$k[1]}'")->row()) {
                $this->db->query("ALTER TABLE `{$k[0]}` ADD COLUMN `{$k[1]}` {$k[2]}");
            }
        }

        // Grup induk mengikuti menu saudaranya di TIM MONITORING (bawaan id 83).
        $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'monitoring/laporan_pesanan_masuk'])->row();
        $induk   = $saudara ? (int) $saudara->parentid : 83;

        $daftar = [
            ['Scan Resi GD-BR',  'gdbr/scan',  'fa fa-barcode',  11, 'Tandai resi gedung baru (RESI), cek barang di gedung baru, dan cek ulang packer sebelum dipacking.'],
            ['Rekap Resi GD-BR', 'gdbr/rekap', 'fa fa-list-alt', 12, 'Rekap resi gedung baru: ditandai tim resi, cek gedung baru, cek packer, dan selisih per SKU.'],
        ];
        foreach ($daftar as $m) {
            $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $m[1]])->row();
            if (!$menu) {
                $this->db->insert('menu', [
                    'name'        => $m[0],
                    'parentid'    => $induk,
                    'uri'         => $m[1],
                    'icon'        => $m[2],
                    'sortorder'   => $m[3],
                    'description' => $m[4],
                    'isactive'    => 1,
                    'createdby'   => 1,
                    'created'     => date('Y-m-d H:i:s')
                ]);
                $menu_id = $this->db->insert_id();
            } else {
                $menu_id = $menu->id;
            }
            foreach ([1, 2, 4, 5, 12] as $roleid) {
                if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                    $this->db->insert('roleaccess', [
                        'roleid'    => $roleid,
                        'menuid'    => $menu_id,
                        'created'   => date('Y-m-d H:i:s'),
                        'createdby' => 1
                    ]);
                }
            }
        }
    }

    /**
     * Menu "Dashboard Retur New" (TIM RETUR, uri retur/dashboard-retur-new): progres retur 6 tahap + peringkat MP / Kurir / Toko.
     * Hak akses disalin dari menu Daftar Retur Penjualan (angkanya dari data yang sama); hanya menambah, tidak pernah menghapus.
     */
    protected function run_dashboard_retur_new_menu_migration()
    {
        $uri = 'retur/dashboard-retur-new';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/daftar-retur-penjualan'])->row();
        if (!$menu) {
            if (!$saudara) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Dashboard Retur New',
                'parentid'    => $saudara->parentid,
                'uri'         => $uri,
                'icon'        => 'fa fa-bar-chart-o',
                'sortorder'   => 2,
                'description' => 'Progres retur 6 tahap dan peringkat per marketplace, kurir, dan toko (data sama dengan Daftar Retur Penjualan).',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        $role_boleh = [1];
        if ($saudara) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result() as $r) {
                $role_boleh[] = (int) $r->roleid;
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu "Daftar Retur Penjualan" (TIM RETUR): retur ekspedisi + umur dari tanggal retur.
     * Hak akses disalin dari menu Laporan Retur (retur/laporan-retur) -- jangan menghapus
     * baris roleaccess yang sudah ada.
     */
    protected function run_daftar_retur_penjualan_migration()
    {
        $uri = 'retur/daftar-retur-penjualan';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/laporan-retur'])->row();

            $this->db->insert('menu', [
                'name'        => 'Daftar Retur Penjualan',
                'parentid'    => $saudara ? $saudara->parentid : 30,
                'uri'         => $uri,
                'icon'        => 'fa fa-truck',
                'sortorder'   => 5,
                'description' => 'Retur ekspedisi (BARANG RETUR Jubelio) dengan umur dari tanggal retur: oranye >= 25 hari, merah >= 30 hari (wajib klaim).',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();

            $role_boleh = $saudara
                ? array_column($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result_array(), 'roleid')
                : [];
            if (empty($role_boleh)) {
                $role_boleh = [1, 2, 6];
            }
            foreach (array_unique($role_boleh) as $roleid) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        // Menu ini baca-saja dan berdampingan dengan Rekap Proses Retur (TIM ACCOUNTING), jadi
        // role yang sudah boleh membuka Rekap Proses Retur ikut diberi akses (hanya menambah,
        // tidak pernah menghapus). Tanpa ini endpoint data menolak role accounting dengan
        // "Anda tidak punya akses ke menu ini".
        $menu_id = isset($menu_id) ? $menu_id : $menu->id;
        $rekap = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'retur/rekap-proses-retur'])->row();
        if ($rekap) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $rekap->id])->result() as $r) {
                if (!$this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_id])->row()) {
                    $this->db->insert('roleaccess', [
                        'roleid'    => $r->roleid,
                        'menuid'    => $menu_id,
                        'created'   => date('Y-m-d H:i:s'),
                        'createdby' => 1
                    ]);
                }
            }
        }
    }

    /**
     * Kolom tanggal pencairan dana marketplace di tblprintresi. Diisi nanti dari upload
     * laporan keuangan MP; NULL = belum cair. Ditaruh di ujung tabel dan NULL agar ALTER
     * bersifat INSTANT (tidak menyalin ratusan ribu baris dan tidak mengunci tabel).
     * Data lama tidak disentuh.
     */
    protected function run_tanggal_pencairan_mp_migration()
    {
        if (!$this->db->field_exists('tanggal_pencairan', 'tblprintresi')) {
            $this->db->query("ALTER TABLE `tblprintresi`
                ADD COLUMN `tanggal_pencairan` DATETIME DEFAULT NULL");
        }

        // Skema arsip harus persis sama dengan prod (nama + tipe + urutan kolom). Kalau tidak,
        // Arsip_fcd::cek_skema menandai tblprintresi "kolom beda": sinkron tabel itu dilewati
        // dan gerbang purna menolak jalan. Jadi kolom yang sama ditambahkan ke arsip juga.
        $this->config->load('arsip', TRUE, TRUE);
        $arsip = (string) $this->config->item('db_arsip', 'arsip');
        if (preg_match('/^[A-Za-z0-9_]+$/', $arsip)) {
            $ada_db = $this->db->query('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', array($arsip, 'tblprintresi'))->row();
            $ada_kol = $this->db->query('SELECT 1 FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?', array($arsip, 'tblprintresi', 'tanggal_pencairan'))->row();
            if ($ada_db && !$ada_kol) {
                $this->db->query("ALTER TABLE `{$arsip}`.`tblprintresi` ADD COLUMN `tanggal_pencairan` DATETIME DEFAULT NULL");
            }
        }
    }

    /**
     * Pilihan komputer GB-01 s/d GB-25 di dropdown "Select Computer" halaman login
     * (daftar dibaca dari tblpk). Idempoten: hanya menambah yang belum ada.
     */
    protected function run_pk_gb_migration()
    {
        for ($i = 1; $i <= 25; $i++) {
            $nama = sprintf('GB-%02d', $i);
            $ada = $this->db->query('SELECT 1 FROM tblpk WHERE nama_pk = ? LIMIT 1', array($nama))->row();
            if (!$ada) {
                $this->db->insert('tblpk', array('nama_pk' => $nama));
            }
        }
    }

    /**
     * Label asli marketplace dari kolom "Status" ekspor Jubelio (mis. "Paket Hilang", yang
     * STATUS_PESANAN-nya COMPLETED), diisi Receipt_fcd::insert_receipt(). NULL = belum pernah diisi.
     * Di ujung tabel dan NULL agar ALTER bersifat INSTANT; skema arsip disamakan (lihat catatan di
     * run_tanggal_pencairan_mp_migration).
     */
    protected function run_status_label_mp_migration()
    {
        if (!$this->db->field_exists('status_label_mp', 'tblprintresi')) {
            $this->db->query("ALTER TABLE `tblprintresi`
                ADD COLUMN `status_label_mp` VARCHAR(50) DEFAULT NULL");
        }

        $this->config->load('arsip', TRUE, TRUE);
        $arsip = (string) $this->config->item('db_arsip', 'arsip');
        if (preg_match('/^[A-Za-z0-9_]+$/', $arsip)) {
            $ada_db = $this->db->query('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', array($arsip, 'tblprintresi'))->row();
            $ada_kol = $this->db->query('SELECT 1 FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?', array($arsip, 'tblprintresi', 'status_label_mp'))->row();
            if ($ada_db && !$ada_kol) {
                $this->db->query("ALTER TABLE `{$arsip}`.`tblprintresi` ADD COLUMN `status_label_mp` VARCHAR(50) DEFAULT NULL");
            }
        }
    }

    /**
     * Penanda kapan status_pesanan sebuah resi terakhir dicek ulang ke Jubelio oleh
     * job refresh berkala (scripts/refresh_status_resi.py, docs/RANCANGAN_REFRESH_STATUS_RESI.md).
     * NULL = belum pernah dicek job itu. Di ujung tabel dan NULL agar ALTER bersifat INSTANT;
     * skema arsip disamakan (lihat catatan di run_tanggal_pencairan_mp_migration).
     */
    protected function run_status_dicek_migration()
    {
        if (!$this->db->field_exists('status_dicek_at', 'tblprintresi')) {
            $this->db->query("ALTER TABLE `tblprintresi`
                ADD COLUMN `status_dicek_at` DATETIME DEFAULT NULL");
        }

        $this->config->load('arsip', TRUE, TRUE);
        $arsip = (string) $this->config->item('db_arsip', 'arsip');
        if (preg_match('/^[A-Za-z0-9_]+$/', $arsip)) {
            $ada_db = $this->db->query('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', array($arsip, 'tblprintresi'))->row();
            $ada_kol = $this->db->query('SELECT 1 FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?', array($arsip, 'tblprintresi', 'status_dicek_at'))->row();
            if ($ada_db && !$ada_kol) {
                $this->db->query("ALTER TABLE `{$arsip}`.`tblprintresi` ADD COLUMN `status_dicek_at` DATETIME DEFAULT NULL");
            }
        }
    }

    /**
     * Tiga kolom nominal untuk tab "Sudah cair: ada selisih / full" di Pencairan Dana:
     *   nilai_pesanan      = harga final pesanan menurut Jubelio (escrow_list.revenue_amount / grand_total)
     *   dana_diterima_mp   = dana diterima menurut Jubelio (escrow_list.settlement_amount)
     *   dana_diterima_file = dana diterima menurut laporan marketplace yang diunggah finance
     * Semua NULL = belum ada data. Di ujung tabel dan NULL agar ALTER bersifat INSTANT; skema arsip
     * disamakan (lihat catatan di run_tanggal_pencairan_mp_migration).
     */
    protected function run_nominal_pencairan_migration()
    {
        $kolom = array('nilai_pesanan', 'dana_diterima_mp', 'dana_diterima_file');

        $tambah = array();
        foreach ($kolom as $k) {
            if (!$this->db->field_exists($k, 'tblprintresi')) {
                $tambah[] = "ADD COLUMN `{$k}` DECIMAL(15,2) DEFAULT NULL";
            }
        }
        if ($tambah) {
            $this->db->query('ALTER TABLE `tblprintresi` ' . implode(', ', $tambah));
        }

        $this->config->load('arsip', TRUE, TRUE);
        $arsip = (string) $this->config->item('db_arsip', 'arsip');
        if (preg_match('/^[A-Za-z0-9_]+$/', $arsip)) {
            $ada_db = $this->db->query('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', array($arsip, 'tblprintresi'))->row();
            if ($ada_db) {
                $tambah = array();
                foreach ($kolom as $k) {
                    $ada = $this->db->query('SELECT 1 FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?', array($arsip, 'tblprintresi', $k))->row();
                    if (!$ada) $tambah[] = "ADD COLUMN `{$k}` DECIMAL(15,2) DEFAULT NULL";
                }
                if ($tambah) {
                    $this->db->query("ALTER TABLE `{$arsip}`.`tblprintresi` " . implode(', ', $tambah));
                }
            }
        }
    }

    /**
     * Indeks (status_pesanan, tanggal_selesai) di tblprintresi untuk menu Pencairan Dana: tanpa itu
     * tiap pencarian memindai ±600 ribu baris (±1 dtk per query). Dibuat online (INPLACE, tanpa
     * mengunci tulis). Indeks tidak ikut dibandingkan Arsip_fcd::cek_skema (hanya nama+tipe+urutan kolom).
     */
    protected function run_indeks_pencairan_dana_migration()
    {
        $ada = $this->db->query("SELECT 1 FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'tblprintresi' AND index_name = 'idx_printresi_status_selesai'")->row();
        if (!$ada) {
            $this->db->query("ALTER TABLE `tblprintresi`
                ADD INDEX `idx_printresi_status_selesai` (`status_pesanan`, `tanggal_selesai`), ALGORITHM=INPLACE, LOCK=NONE");
        }
    }

    /**
     * Menu "Pencairan Dana" sebagai anak TIM FINANCE (parent id 101, dicari lewat nama).
     * Akses: role yang sudah boleh membuka menu saudaranya di TIM FINANCE (Denda), ditambah
     * webmaster. Hanya menambah baris roleaccess, tidak pernah menghapus.
     */
    protected function run_pencairan_dana_menu_migration()
    {
        $uri = 'finance/pencairan-dana';

        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if ($menu) {
            return;
        }

        $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM FINANCE'])->row();
        if (!$induk) {
            return;
        }

        $this->db->insert('menu', [
            'name'        => 'Pencairan Dana',
            'parentid'    => $induk->id,
            'uri'         => $uri,
            'icon'        => 'fa fa-money',
            'sortorder'   => 6,
            'description' => 'Pesanan Completed: dana marketplace sudah cair atau belum. Kuning 1-7 hari dari tanggal completed, merah 8 hari atau lebih.',
            'isactive'    => 1,
            'createdby'   => 1,
            'created'     => date('Y-m-d H:i:s')
        ]);
        $menu_id = $this->db->insert_id();

        $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'finance/denda'])->row();
        $role_boleh = [1];
        if ($saudara) {
            foreach ($this->db->get_where('roleaccess', ['menuid' => $saudara->id])->result() as $r) {
                $role_boleh[] = (int) $r->roleid;
            }
        }
        foreach (array_unique($role_boleh) as $roleid) {
            $this->db->insert('roleaccess', [
                'roleid'    => $roleid,
                'menuid'    => $menu_id,
                'created'   => date('Y-m-d H:i:s'),
                'createdby' => 1
            ]);
        }
    }

    /**
     * Menu TIM PURCHASING -> "Daftar SKU Bonus" (uri purchasing/sku-bonus).
     * Tabel tblsku_bonus (sku UNIQUE; SKU tidak dihapus, hanya dinonaktifkan),
     * diisi 22 SKU awal dari file AKS27-RDM.xlsx -- hanya saat tabel baru
     * dibuat, supaya perubahan status oleh Purchasing tidak tertimpa. Akses:
     * webmaster (1) dan tim purchasing (7); sejalan dengan Sku_bonus::ROLE_BOLEH.
     */
    protected function run_sku_bonus_migration()
    {
        if (!$this->db->table_exists('tblsku_bonus')) {
            $this->db->query("CREATE TABLE IF NOT EXISTS `tblsku_bonus` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sku` VARCHAR(100) NOT NULL,
                `aktif` TINYINT(1) NOT NULL DEFAULT 1,
                `created` DATETIME NULL,
                `createdby` INT NULL,
                `updated` DATETIME NULL,
                `updatedby` INT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_sku` (`sku`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

            $awal = ['BM-MK01', 'BM-MK02', 'BM-MK02A', 'BM-MK03', 'BM-MK04', 'BM-MK05', 'BM-MK06', 'BM-MK07', 'BM-MK08', 'BM-MK09',
                'BM-MK10', 'BM-MK11', 'BM-MK12', 'BM-MKB01', 'BM-MKB02', 'BM-MKB03', 'BM-MKB04', 'BM-MKB05', 'BM-MKB06', 'BM-MKB07',
                'BM-MKB09', 'BM-MKB10'];
            $this->db->query(
                'INSERT IGNORE INTO tblsku_bonus (sku, aktif, created, createdby) '
                . 'SELECT id_sku, 1, NOW(), 1 FROM tblsku WHERE id_sku IN (' . implode(',', array_map([$this->db, 'escape'], $awal)) . ')'
            );
        }

        $uri  = 'purchasing/sku-bonus';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PURCHASING'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Daftar SKU Bonus',
                'parentid'    => $induk->id,
                'uri'         => $uri,
                'icon'        => 'fa fa-gift',
                'sortorder'   => 5,
                'description' => 'SKU pemicu bonus pinset AKS27-RDM: 1 resi yang berisi SKU aktif mendapat 1 pinset.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 7] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PACKER -> "Barang Reject" (uri qc_return/barang_reject).
     * Tampilan sama dengan Pengembalian Barang, tapi hanya baris tblmasalahpicker
     * berjenis Reject Display (id 5) dan hanya tombol Export Excel. Hak akses
     * disalin dari menu Pengembalian Barang (qc_return/index); hanya INSERT.
     */
    protected function run_barang_reject_menu_migration()
    {
        $uri = 'qc_return/barang_reject';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $asal = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'qc_return/index'])->row();
            $this->db->insert('menu', [
                'name'      => 'Barang Reject',
                'parentid'  => $asal ? $asal->parentid : 24,
                'uri'       => $uri,
                'icon'      => 'fa fa-times-circle',
                'sortorder' => 31,
                'isactive'  => 1,
                'createdby' => 1,
                'created'   => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        // Soft-delete + riwayat edit untuk menu Barang Reject (baris tidak pernah di-DELETE)
        $kolom = $this->db->list_fields('tblpengembalian_qc');
        if (!in_array('dihapus_at', $kolom)) {
            $this->db->query("ALTER TABLE tblpengembalian_qc ADD COLUMN dihapus_at DATETIME DEFAULT NULL, ADD COLUMN dihapus_oleh INT UNSIGNED DEFAULT NULL");
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblpengembalian_qc_riwayat` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_pengembalian` INT NOT NULL,
            `aksi` VARCHAR(10) NOT NULL,
            `data_sebelum` TEXT,
            `data_sesudah` TEXT,
            `oleh` INT UNSIGNED DEFAULT NULL,
            `at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_pengembalian` (`id_pengembalian`)
        ) ENGINE=InnoDB DEFAULT CHARSET=latin1");

        $asal = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => 'qc_return/index'])->row();
        $roles = $asal ? $this->db->select('roleid')->get_where('roleaccess', ['menuid' => $asal->id])->result() : [];
        foreach ($roles as $r) {
            if (!$this->db->get_where('roleaccess', ['roleid' => $r->roleid, 'menuid' => $menu_id])->row()) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $r->roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PURCHASING -> "Transfer Stok" (uri purchasing/transfer-stok).
     * Tabel tbltransfer_stok: catatan pinset AKS27-RDM yang dikirim Purchasing ke
     * lokasi packer. qty_terima diisi menu Penerimaan Transfer (belum ada;
     * sementara 0). Akses: webmaster (1) dan tim purchasing (7); sejalan dengan
     * Transfer_stok::ROLE_BOLEH.
     */
    protected function run_transfer_stok_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tbltransfer_stok` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `tanggal` DATE NOT NULL,
            `jam` TIME NULL,
            `qty_kirim` INT UNSIGNED NOT NULL,
            `qty_terima` INT UNSIGNED NOT NULL DEFAULT 0,
            `keterangan` VARCHAR(255) NOT NULL DEFAULT 'transfer stok',
            `created` DATETIME NULL,
            `createdby` INT NULL,
            `updated` DATETIME NULL,
            `updatedby` INT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_tanggal` (`tanggal`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $uri  = 'purchasing/transfer-stok';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PURCHASING'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Transfer Stok',
                'parentid'    => $induk->id,
                'uri'         => $uri,
                'icon'        => 'fa fa-truck',
                'sortorder'   => 6,
                'description' => 'Catatan pinset AKS27-RDM yang dikirim Purchasing ke lokasi packer.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 7] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PACKER -> "Penerimaan Transfer" (uri packer/penerimaan-transfer).
     * Tabel tbltransfer_stok_terima: satu baris per transfer (transfer_id UNIQUE,
     * karena satu transfer hanya diterima sekali). Saldo stok packing sementara =
     * jumlah qty di tabel ini; Kartu Stok akan mengambil alih. Akses: webmaster (1)
     * dan client packer (4); sejalan dengan Penerimaan_transfer::ROLE_BOLEH.
     */
    protected function run_penerimaan_transfer_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tbltransfer_stok_terima` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `transfer_id` INT UNSIGNED NOT NULL,
            `tanggal` DATE NOT NULL,
            `jam` TIME NULL,
            `qty` INT UNSIGNED NOT NULL,
            `created` DATETIME NULL,
            `createdby` INT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_transfer` (`transfer_id`),
            KEY `idx_tanggal` (`tanggal`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $uri  = 'packer/penerimaan-transfer';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PACKER'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Penerimaan Transfer',
                'parentid'    => $induk->id,
                'uri'         => $uri,
                'icon'        => 'fa fa-inbox',
                'sortorder'   => 5,
                'description' => 'Packer menghitung ulang dan menerima transfer pinset AKS27-RDM dari Purchasing.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 4] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Menu TIM PURCHASING -> "Stok AKS27-RDM" (uri purchasing/stok-aks27).
     * Buku stok pinset bonus. Baris INPUT diambil langsung dari penerimaan transfer
     * (tbltransfer_stok_terima), jadi tidak disalin. Tabel tblstok_aks27 menampung
     * ref lain (PENJUALAN, CANCEL, RETURAN, PENYESUAIAN) yang ditulis menu scan dan
     * penyesuaian nanti; kolom kunci UNIQUE menjaga satu pemotongan per resi.
     * Baris tidak pernah diubah/dihapus. Akses: webmaster (1) dan tim purchasing (7);
     * sejalan dengan Stok_aks27::ROLE_BOLEH.
     */
    protected function run_stok_aks27_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblstok_aks27` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ref` ENUM('PENJUALAN','CANCEL','RETURAN','PENYESUAIAN') NOT NULL,
            `tanggal` DATE NOT NULL,
            `jam` TIME NULL,
            `masuk` INT UNSIGNED NOT NULL DEFAULT 0,
            `keluar` INT UNSIGNED NOT NULL DEFAULT 0,
            `qty` INT UNSIGNED NULL,
            `no_ref` VARCHAR(100) NOT NULL DEFAULT '',
            `keterangan` VARCHAR(255) NOT NULL DEFAULT '',
            `flag` VARCHAR(20) NULL,
            `kunci` VARCHAR(100) NULL,
            `created` DATETIME NULL,
            `createdby` INT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_kunci` (`kunci`),
            KEY `idx_tanggal` (`tanggal`),
            KEY `idx_no_ref` (`no_ref`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $uri  = 'purchasing/stok-aks27';
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $uri])->row();
        if (!$menu) {
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => 'TIM PURCHASING'])->row();
            if (!$induk) {
                return;
            }
            $this->db->insert('menu', [
                'name'        => 'Stok AKS27-RDM',
                'parentid'    => $induk->id,
                'uri'         => $uri,
                'icon'        => 'fa fa-cubes',
                'sortorder'   => 7,
                'description' => 'Buku stok pinset bonus AKS27-RDM di lokasi packer: masuk, keluar, dan saldo.',
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s')
            ]);
            $menu_id = $this->db->insert_id();
        } else {
            $menu_id = $menu->id;
        }

        foreach ([1, 7] as $roleid) {
            $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
            if (!$akses_ada) {
                $this->db->insert('roleaccess', [
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }
    }

    /**
     * Pinset bonus AKS27-RDM yang kembali (cancel/retur) harus dikonfirmasi fisik dulu oleh packer.
     * - tblstok_aks27_kembali : satu keputusan per resi (noresi UNIQUE).
     * - tblstok_aks27_ajuan   : pengajuan yang baru berlaku setelah disetujui purchasing
     *                           (koreksi "lupa dimasukkan" dan opname).
     * Menu TIM PACKER "Konfirmasi Stok AKS27-RDM" (role 1, 4) dan TIM PURCHASING "Persetujuan Stok AKS27"
     * (role 1, 7); sejalan dengan Pinset_kembali::ROLE_BOLEH dan Persetujuan_aks27::ROLE_BOLEH.
     */
    protected function run_stok_aks27_kembali_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblstok_aks27_kembali` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `noresi` VARCHAR(100) NOT NULL,
            `jenis` ENUM('CANCEL','RETUR') NOT NULL,
            `status` ENUM('KEMBALI','TIDAK_KEMBALI','TIDAK_PERNAH_MASUK','RUSAK') NOT NULL,
            `catatan` VARCHAR(255) NOT NULL DEFAULT '',
            `ajuan_id` INT UNSIGNED NULL,
            `created` DATETIME NOT NULL,
            `createdby` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_noresi` (`noresi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblstok_aks27_ajuan` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `jenis` ENUM('LUPA_MASUK','OPNAME') NOT NULL,
            `noresi` VARCHAR(100) NULL,
            `selisih` INT NOT NULL,
            `qty_fisik` INT NULL,
            `qty_sistem` INT NULL,
            `alasan` VARCHAR(255) NOT NULL DEFAULT '',
            `status` ENUM('MENUNGGU','DISETUJUI','DITOLAK') NOT NULL DEFAULT 'MENUNGGU',
            `diajukan` DATETIME NOT NULL,
            `diajukanby` INT NOT NULL DEFAULT 0,
            `diputus` DATETIME NULL,
            `diputusby` INT NULL,
            `catatan_putus` VARCHAR(255) NOT NULL DEFAULT '',
            `stok_id` BIGINT UNSIGNED NULL,
            PRIMARY KEY (`id`),
            KEY `idx_status` (`status`),
            KEY `idx_noresi` (`noresi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");

        $menu_baru = [
            ['TIM PACKER', 'Konfirmasi Stok AKS27-RDM', 'packer/pinset-kembali', 'fa fa-undo', 6, [1, 4],
                'Packer mengonfirmasi pinset bonus AKS27-RDM dari resi cancel/retur sudah kembali fisik atau belum, dan mengajukan opname.'],
            ['TIM PURCHASING', 'Persetujuan Stok AKS27', 'purchasing/persetujuan-aks27', 'fa fa-check-square-o', 8, [1, 7],
                'Purchasing menyetujui atau menolak koreksi dan opname stok pinset bonus AKS27-RDM yang diajukan packer.'],
        ];
        foreach ($menu_baru as $m) {
            $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => $m[2]])->row();
            if (!$menu) {
                $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['name' => $m[0]])->row();
                if (!$induk) {
                    continue;
                }
                $this->db->insert('menu', [
                    'name'        => $m[1],
                    'parentid'    => $induk->id,
                    'uri'         => $m[2],
                    'icon'        => $m[3],
                    'sortorder'   => $m[4],
                    'description' => $m[6],
                    'isactive'    => 1,
                    'createdby'   => 1,
                    'created'     => date('Y-m-d H:i:s')
                ]);
                $menu_id = $this->db->insert_id();
            } else {
                $menu_id = $menu->id;
                if ($menu->name !== $m[1]) {
                    // menu lama ("Konfirmasi Pinset Kembali") diganti namanya
                    $this->db->where('id', $menu_id)->update('menu', ['name' => $m[1]]);
                }
            }
            foreach ($m[5] as $roleid) {
                $akses_ada = $this->db->get_where('roleaccess', ['roleid' => $roleid, 'menuid' => $menu_id])->row();
                if (!$akses_ada) {
                    $this->db->insert('roleaccess', [
                        'roleid'    => $roleid,
                        'menuid'    => $menu_id,
                        'created'   => date('Y-m-d H:i:s'),
                        'createdby' => 1
                    ]);
                }
            }
        }
    }

    /**
     * Serah terima QC -> Restok (menu Laporan Pengembalian Barang QC).
     * 1) Enum kondisi diperluas dengan SALAH AMBIL: form input sudah menawarkannya, tapi enum lama
     *    hanya LEBIH AMBIL/REJECT sehingga SALAH AMBIL tersimpan sebagai string kosong.
     * 2) Tabel riwayat cetak (hanya ditambah, tidak ada yang dihapus/diubah).
     */
    protected function run_serah_terima_qc_migration()
    {
        $tipe = $this->db->query("SHOW COLUMNS FROM tblpengembalian_qc LIKE 'kondisi'")->row_array();
        if ($tipe && stripos($tipe['Type'], 'SALAH AMBIL') === false) {
            $this->db->query("ALTER TABLE tblpengembalian_qc MODIFY kondisi enum('LEBIH AMBIL','SALAH AMBIL','REJECT') NOT NULL");
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS `tblpengembalian_qc_cetak` (
          `id_cetak` int(11) NOT NULL AUTO_INCREMENT,
          `tanggal_awal` date NOT NULL,
          `tanggal_akhir` date NOT NULL,
          `jumlah_sku` int(11) NOT NULL DEFAULT 0,
          `total_qty` int(11) NOT NULL DEFAULT 0,
          `penyerah` varchar(255) DEFAULT NULL,
          `detail` mediumtext DEFAULT NULL,
          `dicetak_oleh` int(11) NOT NULL,
          `dicetak_at` datetime NOT NULL,
          PRIMARY KEY (`id_cetak`),
          KEY `idx_dicetak_at` (`dicetak_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Penanda per baris: kesalahan picker (LEBIH/SALAH AMBIL) yang barangnya sudah diambil Restok.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblkesalahan_picker_diambil` (
          `id_masalahpicker` int(11) NOT NULL,
          `diambil_oleh` int(11) NOT NULL,
          `diambil_at` datetime NOT NULL,
          PRIMARY KEY (`id_masalahpicker`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Riwayat setiap perubahan status pengembalian kesalahan picker (hanya ditambah, tidak diubah/dihapus):
        // siapa (no absen - nama - role), kapan, status apa.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblkesalahan_picker_status_log` (
          `id_log` int(11) NOT NULL AUTO_INCREMENT,
          `id_masalahpicker` int(11) NOT NULL,
          `status` varchar(40) NOT NULL,
          `id_user` int(11) NOT NULL,
          `no_absen` varchar(20) DEFAULT NULL,
          `nama` varchar(150) DEFAULT NULL,
          `role` varchar(50) DEFAULT NULL,
          `akses` varchar(50) DEFAULT NULL,
          `dicatat_at` datetime NOT NULL,
          PRIMARY KEY (`id_log`),
          KEY `idx_masalahpicker` (`id_masalahpicker`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Role "tim restok" (id 12) terpisah dari "tim retur" (6): hanya role ini (+ webmaster) yang melihat tombol
        // Cetak Serah Terima di Pengembalian Barang. Hak menunya disalin dari tim retur (hanya INSERT, tidak ada
        // yang diubah/dihapus); akun TIDAK dipindahkan otomatis, itu dikerjakan manual lewat halaman user.
        if (!$this->db->get_where('tblhakakses', ['id_hakakses' => 12])->row()) {
            $this->db->insert('tblhakakses', ['id_hakakses' => 12, 'akses' => 'tim restok']);
        }
        $this->db->query("INSERT INTO roleaccess (menuid, roleid, createdby, created)
          SELECT ra.menuid, '12', ra.createdby, NOW() FROM roleaccess ra
          WHERE ra.roleid = '6' AND NOT EXISTS (SELECT 1 FROM roleaccess x WHERE x.roleid = '12' AND x.menuid = ra.menuid)");

        // Menu: "Daftar Pengembalian" (TIM PACKER) jadi "Pengembalian Barang"; tim Restok (role 6)
        // diberi akses ke "Laporan Pengembalian Barang" (TIM RESTOCK) agar bisa Cetak/Selesai.
        $this->db->query("UPDATE menu SET name = 'Pengembalian Barang' WHERE uri = 'qc_return/index' AND name IN ('Daftar Pengembalian', 'Serah Terima Pengembalian')");
        $menu_laporan = $this->db->get_where('menu', ['uri' => 'report/qc-return-report'])->row();
        if ($menu_laporan) {
            $sudah = $this->db->get_where('roleaccess', ['roleid' => 6, 'menuid' => $menu_laporan->id])->row();
            if (!$sudah) {
                $this->db->insert('roleaccess', [
                    'roleid'    => 6,
                    'menuid'    => $menu_laporan->id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1
                ]);
            }
        }

        // Satu baris per tanggal data = satu pengerjaan: kapan keranjang diambil Restok dan kapan selesai.
        $this->db->query("CREATE TABLE IF NOT EXISTS `tblpengembalian_qc_serah` (
          `tanggal` date NOT NULL,
          `diambil_at` datetime DEFAULT NULL,
          `diambil_oleh` int(11) DEFAULT NULL,
          `selesai_at` datetime DEFAULT NULL,
          `selesai_oleh` int(11) DEFAULT NULL,
          PRIMARY KEY (`tanggal`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    }

    /**
     * Menu "Top Level" (docs/TOP_LEVEL.md): stok sisa restok yang tidak muat di rak display.
     * Semua menunya di TIM CS (Cek, Request, Upload, Stok, Input, Daftar Transfer Top Level). Cek Top Level semula di TIM PICKER
     * dan dipindah ke TIM CS (migrasi 2026-10-24.2, lihat akhir fungsi ini).
     * Tabelnya hanya ditambah (CREATE TABLE IF NOT EXISTS), tidak ada yang dihapus atau diubah.
     * Hak akses menu baru disalin dari menu saudaranya; Admin (role 1) selalu ikut.
     */
    protected function run_top_level_migration()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            sku VARCHAR(100) NOT NULL,
            no_rak VARCHAR(100) NOT NULL,
            qty INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_sku_rak (sku, no_rak),
            KEY idx_rak (no_rak)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_request (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            sku VARCHAR(100) NOT NULL,
            asal VARCHAR(10) NOT NULL DEFAULT 'PICKER',
            status VARCHAR(20) NOT NULL DEFAULT 'DIAJUKAN',
            request_at DATETIME NOT NULL,
            request_by VARCHAR(100) NULL,
            cetak_at DATETIME NULL,
            cetak_ke INT NOT NULL DEFAULT 0,
            cetak_by VARCHAR(100) NULL,
            selesai_at DATETIME NULL,
            selesai_by VARCHAR(100) NULL,
            batal_at DATETIME NULL,
            slip MEDIUMTEXT NULL,
            hasil MEDIUMTEXT NULL,
            PRIMARY KEY (id),
            KEY idx_status_sku (status, sku),
            KEY idx_request_at (request_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2026-10-24.1: abaikan = 1 untuk request yang hanya data uji (soft-hide, barisnya tetap ada untuk audit).
        // Daftar dan hitungan CS serta antrian picker melewati baris bertanda ini.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_request LIKE 'abaikan'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_request ADD COLUMN abaikan TINYINT NOT NULL DEFAULT 0 AFTER hasil");
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_request_resi (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            id_request INT UNSIGNED NOT NULL,
            noresi VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_request (id_request),
            KEY idx_noresi (noresi(100))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_import (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            nama_file VARCHAR(255) NOT NULL,
            import_by VARCHAR(100) NULL,
            import_at DATETIME NOT NULL,
            jumlah_baris INT NOT NULL DEFAULT 0,
            jumlah_qty INT NOT NULL DEFAULT 0,
            jumlah_lewat INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_import_baris (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            id_import INT UNSIGNED NOT NULL,
            baris_excel INT NOT NULL,
            sku VARCHAR(100) NOT NULL,
            no_rak VARCHAR(100) NOT NULL,
            qty INT NOT NULL,
            ac_no_list VARCHAR(50) NULL,
            nama_list VARCHAR(100) NULL,
            tgl_list DATETIME NULL,
            ac_no_input VARCHAR(50) NULL,
            nama_input VARCHAR(100) NULL,
            tgl_input DATETIME NULL,
            hash_baris CHAR(40) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_hash (hash_baris),
            KEY idx_import (id_import)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            waktu DATETIME NOT NULL,
            jenis VARCHAR(20) NOT NULL,
            sku VARCHAR(100) NULL,
            no_rak VARCHAR(100) NULL,
            qty_sebelum INT NULL,
            qty_sesudah INT NULL,
            oleh VARCHAR(100) NULL,
            ref VARCHAR(50) NULL,
            keterangan VARCHAR(500) NULL,
            PRIMARY KEY (id),
            KEY idx_waktu (waktu),
            KEY idx_sku (sku),
            KEY idx_ref (ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Nomor transfer top level TTL-TAHUN-NNNNN untuk setiap stok masuk dan keluar.
        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_nomor (
            tahun INT NOT NULL,
            urut INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (tahun)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_transfer (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            nomor VARCHAR(20) NOT NULL,
            tahun INT NOT NULL,
            urut INT UNSIGNED NOT NULL,
            arah VARCHAR(10) NOT NULL,
            sumber VARCHAR(10) NOT NULL,
            nama_tim VARCHAR(150) NULL,
            nama_input VARCHAR(150) NULL,
            ref VARCHAR(50) NULL,
            tgl_list DATE NULL,
            tgl_input DATE NULL,
            dibuat_at DATETIME NOT NULL,
            dibuat_by VARCHAR(100) NULL,
            jumlah_baris INT NOT NULL DEFAULT 0,
            jumlah_qty INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_nomor (nomor),
            UNIQUE KEY uq_tahun_urut (tahun, urut),
            KEY idx_ref (sumber, ref),
            KEY idx_nama_tim (nama_tim)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Tabel yang sudah ada sebelum kolom tanggal input ditambahkan (2026-10-23.3): tambah kolomnya, tanpa mengubah isi.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'tgl_input'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN tgl_input DATE NULL AFTER ref");
        }

        // 2026-10-23.5: tanggal list (pasangan Petugas List), tanpa mengubah isi tabel yang sudah ada.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'tgl_list'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN tgl_list DATE NULL AFTER ref");
        }

        // 2026-10-23.4: nama_tim = Petugas List, kolom baru nama_input = Petugas Input.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'nama_input'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN nama_input VARCHAR(150) NULL AFTER nama_tim");
        }

        // 2026-10-23.7: batal transfer (soft-delete, tidak ada DELETE). aktif_key = 1 untuk transfer yang berlaku, NULL untuk
        // yang dibatalkan; nomor + aktif_key dibuat unik, jadi nomor transfer yang dibatalkan bebas dipakai lagi.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'aktif_key'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer
                ADD COLUMN aktif_key TINYINT NULL DEFAULT 1,
                ADD COLUMN batal_at DATETIME NULL,
                ADD COLUMN batal_by VARCHAR(100) NULL,
                ADD COLUMN batal_alasan VARCHAR(255) NULL,
                DROP INDEX uq_nomor,
                DROP INDEX uq_tahun_urut,
                ADD UNIQUE KEY uq_nomor_aktif (nomor, aktif_key),
                ADD UNIQUE KEY uq_tahun_urut_aktif (tahun, urut, aktif_key)");
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_transfer_baris (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            id_transfer INT UNSIGNED NOT NULL,
            sku VARCHAR(100) NOT NULL,
            no_rak VARCHAR(100) NOT NULL,
            qty INT NOT NULL,
            qty_sebelum INT NOT NULL,
            qty_sesudah INT NOT NULL,
            PRIMARY KEY (id),
            KEY idx_transfer (id_transfer),
            KEY idx_sku (sku)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2026-10-24.4: edit transfer dari menu Daftar Transfer Top Level. Baris yang dihapus saat edit cukup ditandai
        // dibatalkan = 1 (tidak ada DELETE); diinput_at = waktu petugas input mengisi qty (kolom lama hanya punya tanggal).
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer_baris LIKE 'dibatalkan'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer_baris ADD COLUMN dibatalkan TINYINT NOT NULL DEFAULT 0");
        }
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'diinput_at'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN diinput_at DATETIME NULL AFTER dibuat_by");
        }
        // keterangan = catatan bebas per transfer, bisa diisi/diubah dari popup Edit tanpa mengubah baris.
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'keterangan'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN keterangan VARCHAR(255) NULL");
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_transfer_edit (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            id_transfer INT UNSIGNED NOT NULL,
            nomor VARCHAR(20) NOT NULL,
            waktu DATETIME NOT NULL,
            oleh VARCHAR(100) NULL,
            alasan VARCHAR(255) NOT NULL,
            perubahan TEXT NOT NULL,
            PRIMARY KEY (id),
            KEY idx_transfer (id_transfer)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2026-11-13.1: koreksi kesalahan input. Satu kejadian kesalahan = satu baris tbltoplevel_kesalahan; transfer Keluar dan Masuk
        // dari kejadian yang sama menunjuk ke baris itu lewat kesalahan_id, jadi rekap menghitung kejadian, bukan transfer.
        // pihak = LIST / INPUT / LIST,INPUT; jenis = daftar jenis dipisah koma. is_penambahan = baris Masuk ke SKU + rak yang
        // sudah ada stoknya dan ditandai petugas sebagai penambahan stok (bukan input dobel). Hanya menambah, tidak mengubah isi lama.
        $this->db->query("CREATE TABLE IF NOT EXISTS tbltoplevel_kesalahan (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            pihak VARCHAR(20) NOT NULL,
            jenis VARCHAR(120) NOT NULL,
            keterangan VARCHAR(500) NULL,
            ref_nomor VARCHAR(20) NULL,
            dibuat_at DATETIME NOT NULL,
            dibuat_by VARCHAR(100) NULL,
            PRIMARY KEY (id),
            KEY idx_dibuat (dibuat_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer LIKE 'kesalahan_id'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer ADD COLUMN kesalahan_id INT UNSIGNED NULL, ADD KEY idx_kesalahan (kesalahan_id)");
        }
        if (!$this->db->query("SHOW COLUMNS FROM tbltoplevel_transfer_baris LIKE 'is_penambahan'")->num_rows()) {
            $this->db->query("ALTER TABLE tbltoplevel_transfer_baris ADD COLUMN is_penambahan TINYINT NOT NULL DEFAULT 0");
        }

        // [induk, nama, uri, ikon, urutan, deskripsi, uri saudara untuk menyalin hak akses]
        $daftar = array(
            array('TIM CS', 'Cek Top Level', 'picker/cek-top-level', 'fa fa-search', 61,
                'Scan resi, cek stok top level per SKU, lalu request restok display.', 'picker/scan_picker'),
            array('TIM CS', 'Request Top Level', 'cs/request-top-level', 'fa fa-inbox', 62,
                'Request restok display dari picker: cetak slip 100x150, input qty dari slip.', 'masalah-picker-new'),
            array('TIM CS', 'Upload Top Level', 'cs/upload-top-level', 'fa fa-upload', 63,
                'Unggah Excel stok top level dari tim Restok (header baris 3).', 'masalah-picker-new'),
            array('TIM CS', 'Stok Top Level', 'cs/stok-top-level', 'fa fa-database', 64,
                'Total stok top level per SKU dan rincian per rak.', 'masalah-picker-new'),
            array('TIM CS', 'Daftar Transfer Top Level', 'cs/daftar-transfer-top-level', 'fa fa-exchange', 66,
                'Daftar nomor transfer TTL-TAHUN-NNNNN (masuk dan keluar) beserta rincian per SKU dan rak.', 'masalah-picker-new'),
            array('TIM CS', 'Input Top Level', 'cs/input-top-level', 'fa fa-pencil-square-o', 65,
                'Input manual stok top level dari tim Restok; menghasilkan nomor transfer TTL-TAHUN-NNNNN.', 'masalah-picker-new'),
            array('TIM CS', 'Kesalahan List/Input Top Level', 'cs/kesalahan-top-level', 'fa fa-exclamation-triangle', 67,
                'Daftar kesalahan petugas list dan petugas input yang ditandai saat Input Top Level, dihitung per kejadian.', 'masalah-picker-new'),
        );

        foreach ($daftar as $m) {
            $ada = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', array('uri' => $m[2]))->row();
            if ($ada) {
                continue;
            }
            $induk = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', array('name' => $m[0]))->row();
            if (!$induk) {
                continue;
            }

            $this->db->insert('menu', array(
                'name'        => $m[1],
                'parentid'    => $induk->id,
                'uri'         => $m[2],
                'icon'        => $m[3],
                'sortorder'   => $m[4],
                'description' => $m[5],
                'isactive'    => 1,
                'createdby'   => 1,
                'created'     => date('Y-m-d H:i:s'),
            ));
            $menu_id = $this->db->insert_id();

            $role_boleh = array(1);
            $saudara = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', array('uri' => $m[6]))->row();
            if ($saudara) {
                foreach ($this->db->get_where('roleaccess', array('menuid' => $saudara->id))->result() as $r) {
                    $role_boleh[] = (int) $r->roleid;
                }
            }
            foreach (array_unique($role_boleh) as $roleid) {
                $this->db->insert('roleaccess', array(
                    'roleid'    => $roleid,
                    'menuid'    => $menu_id,
                    'created'   => date('Y-m-d H:i:s'),
                    'createdby' => 1,
                ));
            }
        }

        // 2026-10-24.2: Cek Top Level pindah dari TIM PICKER ke TIM CS (sortorder 61, tepat sebelum Request Top Level).
        // Hanya induk dan urutan menu yang berubah: URI, hak akses (roleaccess), dan barisnya tetap. Aman dijalankan
        // berulang: setelah dipindah, induknya bukan TIM PICKER lagi sehingga tidak ada yang diubah.
        $cs = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', array('name' => 'TIM CS'))->row();
        $picker = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', array('name' => 'TIM PICKER'))->row();
        if ($cs && $picker) {
            $this->db->where(array('uri' => 'picker/cek-top-level', 'parentid' => $picker->id))
                ->update('menu', array('parentid' => $cs->id, 'sortorder' => 61, 'updatedby' => 1, 'updated' => date('Y-m-d H:i:s')));
        }

        // 2026-10-24.3: Cek Top Level persis di atas Request Top Level. Sebelumnya Cek 59 dan Request 60 sama-sama berdekatan
        // dengan Manajemen Komplain (60): menu yang sortorder-nya sama tidak dijamin urutannya, jadi grup Top Level digeser
        // satu angka (Cek 61, Request 62, Upload 63, Stok 64, Input 65, Daftar Transfer 66). Hanya sortorder baris TIM CS
        // yang berubah, dan hanya bila nilainya belum sesuai (aman dijalankan berulang).
        if ($cs) {
            $urutan = array(
                'picker/cek-top-level' => 61, 'cs/request-top-level' => 62, 'cs/upload-top-level' => 63,
                'cs/stok-top-level' => 64, 'cs/input-top-level' => 65, 'cs/daftar-transfer-top-level' => 66,
                // 2026-12-10.3: Kesalahan List/Input persis di bawah Daftar Transfer; Komplain CS New bergeser ke 68.
                'cs/kesalahan-top-level' => 67, 'cs-new/complain-management' => 68,
                // 2026-12-10.4: Komplain CS New (68), Video Packing (69), Fake Video Packing (70) berurutan.
                'cs/video-packing' => 69, 'fake-video-packing' => 70,
            );
            foreach ($urutan as $uri => $urut) {
                $this->db->where(array('uri' => $uri, 'parentid' => $cs->id, 'sortorder <>' => $urut))
                    ->update('menu', array('sortorder' => $urut, 'updatedby' => 1, 'updated' => date('Y-m-d H:i:s')));
            }
        }
    }
}
