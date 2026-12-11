<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM RETUR > Scan Retur (Webcam).
 *
 * SALINAN MANDIRI dari menu Scan Retur (Retur::scan_retur + save_retur + Buka Retur
 * per SKU). Controller, model (Scan_retur_webcam_fcd), view, dan route-nya terpisah
 * supaya pengembangan fitur webcam di sini tidak mengganggu menu Scan Retur lama --
 * dan sebaliknya. Yang dipakai bersama hanya tabel (tblresiretur, tblbukaretur) dan
 * helper global (resolusi_noresi_retur, pastikan_resi_live, foto_sku_*).
 *
 * Hanya retur biasa (is_komplain = 0), tanpa mode Update dan tanpa tab Buka Otomatis.
 * Dokumen: docs/SCAN_RETUR_WEBCAM.md.
 */
class Scan_retur_webcam extends MY_Controller
{
    const IS_KOMPLAIN = 0;

    /**
     * Role yang boleh memakai menu ini (K6 docs/RANCANGAN_SCAN_RETUR_WEBCAM.md): webmaster (1),
     * admin (2), dan role 6. Harus sejalan dengan filter sidebar di MY_Controller::ambil_menu_tree().
     * Dijaga di constructor karena semua endpoint bisa dipanggil langsung lewat URL.
     */
    const ROLE_BOLEH = [1, 2, 6];

    private function role_boleh()
    {
        return !empty($this->data['user']['hakakses'])
            && in_array((int) $this->data['user']['hakakses'], self::ROLE_BOLEH, TRUE);
    }

    public function __construct()
    {
        parent::__construct();
        $this->load->model('scan_retur_webcam_fcd');

        // Penolakan lewat JSON valid (show_404/redirect mengirim HTML dan merusak parsing SPA).
        if (!$this->role_boleh()) {
            if ($this->router->method === 'index') {
                $this->show(['akses_ditolak' => TRUE], 'scan_retur_webcam/index');
                $this->output->_display(); // constructor tak bisa return: kirim respons JSON sekarang
                exit();
            }
            $this->make_ajax_response(403, 'Akses ditolak: menu Scan Retur (Webcam) tidak tersedia untuk role Anda.');
        }
    }

    public function index()
    {
        $uid = $this->data['user']['id_user'];
        $data['total_scan_terima'] = $this->scan_retur_webcam_fcd->get_total_scan_terima_today($uid);
        $data['total_scan_buka']   = $this->scan_retur_webcam_fcd->get_total_scan_buka_today($uid);

        if ($this->input->method() == 'post' && !empty($this->input->post('noresi_buka'))) {
            $noresi = resolusi_noresi_retur(trim($this->input->post('noresi_buka')));

            $err_buka = $this->_cek_boleh_buka_retur($noresi);
            if ($err_buka === null) {
                $data['noresi_buka'] = $noresi;
            } else {
                $data['error_message_buka'] = $err_buka;
            }
            $data['active_tab'] = 'buka-retur';
        } else {
            $data['active_tab'] = 'terima-retur';
        }

        $this->show($data);
    }

    // request by ajax - Terima Retur
    public function save_retur()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $retur['hasil_scan'] = $this->input->post('hasil_scan');

        $save = $this->scan_retur_webcam_fcd->save_terima_retur($retur, $this->data['user']['id_user']);

        if (isset($save['error'])) {
            $this->make_ajax_response($save['code'], $save['message']);
        }

        if ($save['affected_rows'] > 0) {
            $message = $save['success_message'];
            if (isset($save['warning'])) {
                $message .= '. Peringatan: ' . $save['warning'];
            }
            $this->make_ajax_response(201, $message);
        }

        $this->make_ajax_response(200, NOTHING_TO_SAVE);
    }

    /** Baris tblresiretur retur biasa milik resi (id_resi ATAU noresi; is_komplain NULL = biasa). */
    private function _cari_baris_retur($id_printresi, $noresi, $is_komplain)
    {
        $this->db->group_start()
            ->where('id_resi', $id_printresi)
            ->or_where('noresi', $noresi)
            ->group_end();

        if ($is_komplain) {
            $this->db->where('is_komplain', 1);
        } else {
            $this->db->group_start()
                ->where('is_komplain', 0)
                ->or_where('is_komplain IS NULL', null, FALSE)
                ->group_end();
        }

        return $this->db->get('tblresiretur')->row();
    }

    /**
     * Gerbang Buka Retur: resi wajib sudah punya catatan Terima Retur (retur biasa).
     * @return string|null pesan error, atau null bila boleh lanjut
     */
    private function _cek_boleh_buka_retur($noresi)
    {
        pastikan_resi_live($noresi);
        $receipt = $this->db->get_where('tblprintresi', ['noresi' => $noresi])->row();
        if (!$receipt) {
            return "Noresi tidak ditemukan.";
        }

        if ($this->_cari_baris_retur($receipt->id_printresi, $noresi, self::IS_KOMPLAIN)) {
            return null;
        }

        if ($this->_cari_baris_retur($receipt->id_printresi, $noresi, 1)) {
            return "Resi $noresi tercatat sebagai Retur Komplain, bukan di menu ini. Gunakan menu Scan Retur Komplain / Update Retur Komplain.";
        }

        return "Resi $noresi belum discan Terima Retur. Scan Terima Retur dulu, baru bisa Buka Retur.";
    }

    private function _json_bersih($isi)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        echo json_encode($isi);
        exit();
    }

    /** GET: daftar SKU resi untuk tabel Buka Retur. */
    public function get_buka_retur_sku_data($noresi)
    {
        $noresi = resolusi_noresi_retur(urldecode($noresi));
        pastikan_resi_live($noresi);

        $err_buka = $this->_cek_boleh_buka_retur($noresi);
        if ($err_buka !== null) {
            $this->_json_bersih(['status' => 'error', 'message' => $err_buka, 'items' => [], 'total' => 0]);
        }

        $data = array(
            'start' => 0,
            'length' => 0, // 0 = tanpa batas
            'search' => '',
            'order'  => null,
            'valid_columns' => []
        );

        try {
            $data_resi = $this->scan_retur_webcam_fcd->get_receipt_for_buka_retur($data, $noresi);

            $result = array();
            foreach ($data_resi as $i => $row) {
                $sku       = $row->sku ?? '-';
                $jumlah    = $row->jumlah ?? 0;
                $nama      = $row->nama_sku ?? '-';
                $link_foto = $row->link_foto ?? '';
                $foto_lokal = foto_sku_lokal_url($link_foto, $row->foto_lokal ?? '');
                $id        = $row->id_printresi ?? '';
                $nr        = $row->noresi ?? $noresi;

                // Penanda bundling di tblsku ada dua ejaan ('True' dan 'Ya'). SKU tanpa rak sendiri
                // dengan penanda kosong/salah tetap dicek ke Jubelio; bila punya isi bundle, tampilkan.
                $flag_bundle = in_array(strtoupper(trim((string) ($row->bundle ?? ''))), array('TRUE', 'YA'), true);
                $rak_sendiri = trim((string) ($row->no_rak ?? ''));
                $tanpa_rak   = ($rak_sendiri === '' || $rak_sendiri === '-');
                $komponen    = ($flag_bundle || $tanpa_rak) ? $this->scan_retur_webcam_fcd->rak_komponen_bundle($sku) : null;
                $is_bundle   = $flag_bundle || !empty($komponen);

                $result[] = array(
                    'is_bundle'    => $is_bundle,
                    'komponen'     => $komponen,
                    'nomor'        => ($i + 1) . '.',
                    'id_printresi' => $id,
                    'noresi'       => $nr,
                    'sku'          => $sku,
                    'no_rak'       => $row->no_rak ?? '-',
                    'jumlah'       => $jumlah,
                    'nama_barang'  => htmlspecialchars($nama, ENT_QUOTES, 'UTF-8'),
                    'link_foto'    => $link_foto,
                    'foto_lokal'   => $foto_lokal,
                    'html_foto'    => $link_foto
                        ? foto_sku_img($link_foto, $row->foto_lokal ?? '', 'style="max-width:80px;max-height:80px;cursor:pointer;" class="img-thumbnail foto-preview" data-foto="' . htmlspecialchars($link_foto, ENT_QUOTES, 'UTF-8') . '"')
                        : '<span class="text-muted">-</span>',
                );
            }

            $this->_json_bersih(['status' => 'ok', 'items' => $result, 'total' => count($result), 'saran' => null]);
        } catch (Exception $e) {
            $this->_json_bersih(['status' => 'error', 'message' => $e->getMessage(), 'items' => [], 'total' => 0]);
        }
    }

    /** POST: Buka Retur satu SKU. */
    public function save_buka_retur_sku()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $noresi = resolusi_noresi_retur($this->input->post('noresi'));
        $sku = $this->input->post('sku');
        $qty = $this->input->post('qty');
        $status_detail = $this->input->post('status_detail');
        $sku_pergantian = $this->input->post('sku_pergantian');
        $alasan_ditolak = $this->input->post('alasan_ditolak');

        if (empty($noresi) || empty($sku) || empty($status_detail)) {
            $this->make_ajax_response(400, 'Data tidak lengkap');
        }

        $is_complain = self::IS_KOMPLAIN;

        $err_buka = $this->_cek_boleh_buka_retur($noresi);
        if ($err_buka !== null) {
            $this->make_ajax_response(409, $err_buka);
        }

        // Guard anti-dobel berbasis QTY: total qty diproses tidak boleh melebihi qty pesanan.
        $qty = max(1, (int) $qty);
        $sisa = $this->scan_retur_webcam_fcd->sisa_qty_buka($noresi, $sku, $is_complain);
        if ($sisa !== null && $qty > $sisa) {
            $pesan = ($sisa <= 0)
                ? "SKU $sku sudah selesai diproses seluruhnya untuk resi ini. Untuk mengubah, gunakan menu Update Retur."
                : "Qty melebihi sisa: SKU $sku hanya tersisa $sisa pcs untuk diproses.";
            $this->make_ajax_response(409, $pesan);
        }

        $now = date('Y-m-d H:i:s');
        $bukaretur = [
            'status_buka' => 'Buka Retur',
            'status_detail_buka' => $status_detail,
            'resi_buka' => $noresi,
            'hasil_scan_buka' => $noresi,
            'sku' => $sku,
            'qty' => $qty,
            'is_komplain' => $is_complain,
            'sku_pergantian' => ($sku_pergantian !== null && $sku_pergantian !== '') ? $sku_pergantian : null,
            'alasan_ditolak' => ($alasan_ditolak !== null && $alasan_ditolak !== '') ? $alasan_ditolak : null,
            'tanggal_buka_retur' => $now,
            'id_pegawai' => $this->data['user']['id_user'],
            'created_at' => $now
        ];
        if (!$this->scan_retur_webcam_fcd->simpan_buka_sku($bukaretur, $this->data['user']['id_user'])) {
            $this->make_ajax_response(409, "SKU $sku dengan status $status_detail sedang/sudah tersimpan. Coba muat ulang halaman.");
        }

        $receipt = $this->db->get_where('tblprintresi', ['noresi' => $noresi])->row();
        if ($receipt) {
            $retur_exist = $this->db->get_where('tblresiretur', ['id_resi' => $receipt->id_printresi, 'is_komplain' => $is_complain])->row();
            if ($retur_exist) {
                $this->scan_retur_webcam_fcd->guarded_pk_update('tblresiretur', 'id_resiretur', $retur_exist->id_resiretur, [
                    'status_retur' => 'Buka Retur',
                    'status_detail' => $status_detail,
                    'id_pegawai' => $this->data['user']['id_user'],
                    'is_update' => 0,
                    'is_komplain' => $is_complain
                ]);
            }
        }

        $this->make_ajax_response(201, "SKU $sku berhasil diproses dengan status $status_detail");
    }

    /** POST: Buka Retur banyak SKU sekaligus dengan status yang sama. */
    public function save_buka_retur_sku_bulk()
    {
        if ($this->input->method() == 'get') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }

        $noresi = resolusi_noresi_retur($this->input->post('noresi'));
        $status_detail = $this->input->post('status_detail');
        $items_json = $this->input->post('items');
        $sku_pergantian = $this->input->post('sku_pergantian');
        $alasan_ditolak = $this->input->post('alasan_ditolak');

        if (empty($noresi) || empty($status_detail) || empty($items_json)) {
            $this->make_ajax_response(400, 'Data tidak lengkap');
        }

        $items = json_decode($items_json, true);
        if (empty($items) || !is_array($items)) {
            $this->make_ajax_response(400, 'Data item tidak valid');
        }

        $is_complain = self::IS_KOMPLAIN;

        // Dicek SEBELUM transaksi dibuka supaya penolakan tidak meninggalkan transaksi menggantung.
        $err_buka = $this->_cek_boleh_buka_retur($noresi);
        if ($err_buka !== null) {
            $this->make_ajax_response(409, $err_buka);
        }

        $this->db->trans_start();

        $processed_skus = [];
        $skipped_skus = [];
        $now = date('Y-m-d H:i:s');
        $user_id = $this->data['user']['id_user'];

        foreach ($items as $item) {
            $sku = $item['sku'] ?? null;
            $qty = $item['qty'] ?? 0;

            if ($qty <= 0) continue;

            $sku_val = ($sku === '') ? null : $sku;
            $qty = max(1, (int) $qty);

            // Guard anti-dobel berbasis QTY. SKU kosong/null tak bisa dicek.
            if ($sku_val !== null) {
                $sisa = $this->scan_retur_webcam_fcd->sisa_qty_buka($noresi, $sku_val, $is_complain);
                if ($sisa !== null && $sisa <= 0) {
                    $skipped_skus[] = $sku_val;
                    continue;
                }
                if ($sisa !== null && $qty > $sisa) $qty = $sisa;
            }

            $bukaretur = [
                'status_buka' => 'Buka Retur',
                'status_detail_buka' => $status_detail,
                'resi_buka' => $noresi,
                'hasil_scan_buka' => $noresi,
                'sku' => $sku_val,
                'qty' => $qty,
                'is_komplain' => $is_complain,
                'sku_pergantian' => ($sku_pergantian !== null && $sku_pergantian !== '') ? $sku_pergantian : null,
                'alasan_ditolak' => ($alasan_ditolak !== null && $alasan_ditolak !== '') ? $alasan_ditolak : null,
                'tanggal_buka_retur' => $now,
                'id_pegawai' => $user_id,
                'created_at' => $now
            ];
            if ($sku_val === null) {
                $this->db->insert('tblbukaretur', $bukaretur);
            } elseif (!$this->scan_retur_webcam_fcd->simpan_buka_sku($bukaretur, $user_id)) {
                $skipped_skus[] = $sku_val;
                continue;
            }
            $processed_skus[] = ($sku_val === null) ? 'TANPA SKU' : $sku_val;
        }

        if (!empty($processed_skus)) {
            $receipt = $this->db->get_where('tblprintresi', ['noresi' => $noresi])->row();
            if ($receipt) {
                $retur_exist = $this->db->get_where('tblresiretur', ['id_resi' => $receipt->id_printresi, 'is_komplain' => $is_complain])->row();
                if ($retur_exist) {
                    $this->scan_retur_webcam_fcd->guarded_pk_update('tblresiretur', 'id_resiretur', $retur_exist->id_resiretur, [
                        'status_retur' => 'Buka Retur',
                        'status_detail' => $status_detail,
                        'id_pegawai' => $user_id,
                        'is_update' => 0,
                        'is_komplain' => $is_complain
                    ]);
                }
            }
        }

        $this->db->trans_complete();

        if ($this->db->trans_status() === FALSE) {
            $this->make_ajax_response(500, 'Gagal memproses data retur massal');
        }

        if (empty($processed_skus) && !empty($skipped_skus)) {
            $this->make_ajax_response(409, 'Semua SKU sudah diproses penuh: (' . implode(', ', $skipped_skus) . '). Tidak ada yang diproses ulang. Untuk mengubah, gunakan menu Update Retur.');
        }

        $sku_list = implode(', ', $processed_skus);
        $msg = "SKU ($sku_list) berhasil diproses dengan status $status_detail";
        if (!empty($skipped_skus)) {
            $msg .= '. Dilewati karena qty sudah habis diproses: (' . implode(', ', $skipped_skus) . ')';
        }
        $this->make_ajax_response(201, $msg);
    }
}
