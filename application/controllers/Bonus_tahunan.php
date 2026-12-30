<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Menu Laporan -> "Bonus Tahunan": rekap picking & packing setahun per karyawan,
 * detail per resi, dan unduhan 2 berkas Excel. Alur: docs/BONUS_TAHUNAN.md.
 */
class Bonus_tahunan extends MY_Controller
{
    /** Sejalan dengan MY_Controller::run_bonus_tahunan_migration(). */
    const ROLE_BOLEH = [1];

    public function __construct()
    {
        parent::__construct();
        $this->tolak_role_tanpa_akses();
        $this->load->model('bonus_tahunan_fcd');
    }

    private function tolak_role_tanpa_akses()
    {
        $role = isset($this->data['user']['hakakses']) ? (int) $this->data['user']['hakakses'] : 0;
        if (in_array($role, self::ROLE_BOLEH, TRUE)) {
            return;
        }
        if ($this->router->method === 'index') {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/json');
            echo json_encode([
                'view'    => $this->load->view('bonus_tahunan/index', ['akses_ditolak' => TRUE], TRUE),
                'message' => null,
            ]);
            exit();
        }
        $this->make_ajax_response(403, 'Role Anda tidak punya akses ke menu Bonus Tahunan.');
    }

    private function tahun($nilai)
    {
        $daftar = $this->bonus_tahunan_fcd->daftar_tahun();
        return in_array((int) $nilai, $daftar, TRUE) ? (int) $nilai : $daftar[0];
    }

    public function index()
    {
        $this->show(['daftar_tahun' => $this->bonus_tahunan_fcd->daftar_tahun()], 'bonus_tahunan/index');
    }

    /** Rekap seluruh karyawan + info berkas + status proses. */
    public function get_data()
    {
        $tahun = $this->tahun($this->input->get('tahun'));
        session_write_close();
        $rekap = $this->bonus_tahunan_fcd->rekap($tahun);
        $this->load->library('bonus_tahunan_gen');
        $this->make_ajax_response(200, 'OK', [
            'tahun'  => $tahun,
            'rekap'  => $rekap,
            'ket'    => $rekap ? Bonus_tahunan_gen::keterangan($rekap) : [],
            'berkas' => $this->bonus_tahunan_fcd->info_berkas($tahun),
            'proses' => $this->bonus_tahunan_fcd->status($tahun),
        ]);
    }

    public function detail()
    {
        $tahun = $this->tahun($this->input->get('tahun'));
        session_write_close();
        $daftar = function ($k) {
            $v = $this->input->get($k);
            return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        };
        $teks = function ($k) {
            $v = $this->input->get($k);
            return is_string($v) ? trim($v) : '';
        };
        $tanggal = function ($k) use ($teks) {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $teks($k)) ? $teks($k) : '';
        };
        $per = (int) $this->input->get('per');
        $per = in_array($per, [25, 50, 100, 200], TRUE) ? $per : 50;
        $halaman = max(1, (int) $this->input->get('halaman'));

        $hasil = $this->bonus_tahunan_fcd->detail($tahun, [
            'bulan'       => (int) $teks('bulan'),
            'orang'       => $daftar('orang'),
            'peran'       => in_array($teks('peran'), ['pick', 'pack'], TRUE) ? $teks('peran') : '',
            'status_pick' => $daftar('status_pick'),
            'status_pack' => $daftar('status_pack'),
            'hitung'      => $daftar('hitung'),
            'sku'         => in_array($teks('sku'), ['1', 'multi'], TRUE) ? $teks('sku') : '',
            'dari'        => $tanggal('dari'),
            'sampai'      => $tanggal('sampai'),
            'q'           => mb_substr($teks('q'), 0, 60),
        ], $halaman, $per);

        if ($hasil === null) {
            $this->make_ajax_response(404, 'Data tahun ' . $tahun . ' belum diproses.');
            return;
        }
        $this->make_ajax_response(200, 'OK', $hasil);
    }

    /** Daftar kesalahan picker & packer (tab Kesalahan). */
    public function kesalahan()
    {
        $tahun = $this->tahun($this->input->get('tahun'));
        session_write_close();
        $daftar = function ($k) {
            $v = $this->input->get($k);
            return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        };
        $teks = function ($k) {
            $v = $this->input->get($k);
            return is_string($v) ? trim($v) : '';
        };
        $per = (int) $this->input->get('per');
        $per = in_array($per, [25, 50, 100, 200], TRUE) ? $per : 50;

        $hasil = $this->bonus_tahunan_fcd->kesalahan($tahun, [
            'bulan'    => min(12, max(0, (int) $teks('bulan'))),
            'jenis'    => in_array($teks('jenis'), ['PICKER', 'PACKER'], TRUE) ? $teks('jenis') : '',
            'tipe'     => $daftar('tipe'),
            'orang'    => $daftar('orang'),
            'dipotong' => in_array($teks('dipotong'), ['YA', 'TIDAK'], TRUE) ? $teks('dipotong') : '',
            'q'        => mb_substr($teks('q'), 0, 60),
        ], max(1, (int) $this->input->get('halaman')), $per);

        if ($hasil === null) {
            $this->make_ajax_response(404, 'Data tahun ' . $tahun . ' belum diproses.');
            return;
        }
        $this->make_ajax_response(200, 'OK', $hasil);
    }

    public function mulai_proses()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(405, 'Gunakan tombol Proses Data.');
            return;
        }
        $tahun = $this->tahun($this->input->post('tahun'));
        session_write_close();
        $galat = $this->bonus_tahunan_fcd->mulai_proses($tahun);
        $this->make_ajax_response($galat === null ? 200 : 409, $galat === null ? 'Proses dimulai.' : $galat);
    }

    public function status()
    {
        $tahun = $this->tahun($this->input->get('tahun'));
        session_write_close();
        $this->make_ajax_response(200, 'OK', $this->bonus_tahunan_fcd->status($tahun));
    }

    /** bonus-tahunan/unduh/{lengkap|rekap}?tahun=2026 */
    public function unduh($jenis = 'rekap')
    {
        $tahun = $this->tahun($this->input->get('tahun'));
        session_write_close();   // unduhan besar tidak boleh mengunci session pengguna
        $b = $this->bonus_tahunan_fcd->berkas_excel($tahun, in_array($jenis, ['lengkap', 'bulan'], TRUE) ? $jenis : 'rekap');
        if ($b === null) {
            show_404();
        }
        set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $b[1] . '"');
        header('Content-Length: ' . filesize($b[0]));
        header('Cache-Control: no-store');
        readfile($b[0]);
        exit;
    }
}
