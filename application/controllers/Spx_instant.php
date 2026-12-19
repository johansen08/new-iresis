<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM RESI > Input SPX Instant: scan no pesanan, data diambil live dari Jubelio dan disimpan dengan resi
 * sementara INSTANT-YYYYMMDDHHMMSS. Aturan dan alur penggantian resi: docs/SPX_INSTANT.md.
 */
class Spx_instant extends MY_Controller
{
    const URI = 'spx-instant';

    public function __construct()
    {
        parent::__construct();
        $this->load->model('Spx_instant_fcd');
    }

    /** Role user harus punya akses ke menu (sidebar saja tidak cukup untuk endpoint POST). */
    private function boleh()
    {
        $role = isset($this->data['user']['hakakses']) ? $this->data['user']['hakakses'] : null;
        if ($role === null || $role === '') {
            return false;
        }
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => self::URI])->row();
        if (!$menu) {
            return false;
        }
        return $this->db->where(['menuid' => $menu->id, 'roleid' => $role])->count_all_results('roleaccess') > 0;
    }

    public function index()
    {
        $this->show(['akses_ditolak' => !$this->boleh()]);
    }

    /** POST no_pesanan -> pesanan diambil dari Jubelio dan disimpan. Selalu HTTP 200; status ada di data.kode. */
    public function scan()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.', ['kode' => 'ditolak']);
        }
        if ($this->session->userdata('mode_arsip')) {
            $this->make_ajax_response(200, 'Mode Arsip aktif: data tidak bisa disimpan.', ['kode' => 'gagal']);
        }

        $h = $this->Spx_instant_fcd->tambah(
            $this->input->post('no_pesanan'),
            $this->data['user']['id_user'],
            isset($this->data['user']['name']) ? $this->data['user']['name'] : ''
        );

        $this->make_ajax_response(200, $h['message'], $h);
    }

    /** POST/GET -> daftar input terbaru. */
    public function get_data()
    {
        if (!$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.');
        }
        $this->make_ajax_response(200, 'ok', ['baris' => $this->session->userdata('mode_arsip') ? [] : $this->Spx_instant_fcd->daftar()]);
    }
}
