<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM CS > Scan Resi Kurangan: scan resi paket yang kurang, daftar + edit + hapus
 * (soft-delete) kalau salah scan. Aturan dan data: docs/SCAN_RESI_KURANGAN.md.
 */
class Scan_resi_kurangan extends MY_Controller
{
    const URI = 'scan-resi-kurangan';

    public function __construct()
    {
        parent::__construct();
        $this->load->model('scan_resi_kurangan_fcd');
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

    /** Penjaga bersama semua endpoint POST yang menulis. Berhenti dengan JSON kalau ditolak. */
    private function jaga_tulis()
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
    }

    public function index()
    {
        $this->show(['akses_ditolak' => !$this->boleh()]);
    }

    /** POST noresi -> satu resi dicatat. Selalu HTTP 200; status ada di data.kode. */
    public function scan()
    {
        $this->jaga_tulis();

        $hasil = $this->scan_resi_kurangan_fcd->tambah(
            $this->input->post('noresi'),
            $this->data['user']['id_user'],
            isset($this->data['user']['name']) ? $this->data['user']['name'] : ''
        );

        $this->make_ajax_response(200, $hasil['message'], $hasil);
    }

    /** POST id + noresi -> ganti nomor resi. */
    public function edit()
    {
        $this->jaga_tulis();

        $h = $this->scan_resi_kurangan_fcd->ubah(
            (int) $this->input->post('id'),
            $this->input->post('noresi'),
            $this->data['user']['id_user']
        );

        $this->make_ajax_response($h['ok'] ? 200 : 400, $h['message']);
    }

    /** POST id -> soft-delete. */
    public function hapus()
    {
        $this->jaga_tulis();

        $h = $this->scan_resi_kurangan_fcd->hapus((int) $this->input->post('id'), $this->data['user']['id_user']);

        $this->make_ajax_response($h['ok'] ? 200 : 400, $h['message']);
    }

    /** DataTables server-side: baris berupa array string HTML (konvensi proyek). */
    public function get_data()
    {
        if ($this->input->method() !== 'post' || !$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.');
        }

        $draw    = (int) $this->input->post('draw');

        // Mode Arsip: tabel ini tidak ikut diarsipkan (data kerja harian), jadi daftar dikosongkan.
        if ($this->session->userdata('mode_arsip')) {
            $this->output->set_content_type('application/json')->set_output(json_encode([
                'draw' => $draw, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'hari_ini' => 0, 'data' => [],
            ]));
            return;
        }
        $cari    = $this->input->post('search');
        $cari    = is_array($cari) ? (isset($cari['value']) ? $cari['value'] : '') : (string) $cari;
        $urut    = $this->input->post('order');
        $kolom   = isset($urut[0]['column']) ? (int) $urut[0]['column'] : 1;
        $arah    = isset($urut[0]['dir']) ? (string) $urut[0]['dir'] : 'desc';
        $mulai   = (int) $this->input->post('start');
        $panjang = (int) $this->input->post('length');
        if ($panjang < 1 || $panjang > 500) {
            $panjang = 25;
        }

        $d = $this->scan_resi_kurangan_fcd->daftar($cari, $kolom, $arah, $mulai, $panjang);

        $h = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        };

        $baris = [];
        foreach ($d['baris'] as $r) {
            $label = Scan_resi_kurangan_fcd::label_penginput($r->no_absen_input, $r->nama_penginput);
            $baris[] = [
                '<span class="rk-resi" data-id="' . (int) $r->id_kurangan . '">' . $h($r->noresi) . '</span>',
                '<span class="rk-tgl">' . date('d/m/Y', strtotime($r->scan_at)) . '</span>'
                    . '<span class="rk-jam">' . date('H:i:s', strtotime($r->scan_at)) . '</span>',
                '<span class="rk-oleh">' . $h($label) . '</span>',
                '<div class="rk-aksi">'
                    . '<button type="button" class="rk-ibtn rk-edit" title="Edit nomor resi" data-id="' . (int) $r->id_kurangan . '" data-noresi="' . $h($r->noresi) . '"><i class="fa fa-pencil"></i></button>'
                    . '<button type="button" class="rk-ibtn rk-hapus" title="Hapus (salah scan)" data-id="' . (int) $r->id_kurangan . '" data-noresi="' . $h($r->noresi) . '"><i class="fa fa-trash"></i></button>'
                    . '</div>',
            ];
        }

        $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'draw'            => $draw,
                'recordsTotal'    => $d['total'],
                'recordsFiltered' => $d['terfilter'],
                'hari_ini'        => $d['hari_ini'],
                'data'            => $baris,
            ]));
    }
}
