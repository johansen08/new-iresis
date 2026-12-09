<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Login extends CI_Controller
{

    function __construct()
    {
        parent::__construct();

        $this->load->model('login_fcd');

        if ($this->session->userdata('user')) {
            redirect('welcome');
        }
    }

    /**
     * Pilihan "Select Computer" di halaman login: tanpa F19-/F16-, urut GB, HO, RESI, ADM, SRV
     * (lainnya di akhir). Baris tblpk tidak dihapus karena riwayat data masih memakai namanya.
     */
    private function urutkan_pk(array $daftar)
    {
        $urutan = array('GB-', 'HO-', 'RESI-', 'ADM-', 'SRV-');
        $hasil = array();
        foreach ($daftar as $pk) {
            $nama = (string) $pk['nama_pk'];
            if (strpos($nama, 'F19-') === 0 || strpos($nama, 'F16-') === 0) {
                continue;
            }
            $rank = count($urutan);
            foreach ($urutan as $i => $awalan) {
                if (strpos($nama, $awalan) === 0) {
                    $rank = $i;
                    break;
                }
            }
            $hasil[] = array($rank, $nama, $pk);
        }
        usort($hasil, function ($a, $b) {
            return $a[0] <=> $b[0] ?: strnatcasecmp($a[1], $b[1]);
        });
        return array_map(function ($x) {
            return $x[2];
        }, $hasil);
    }

    public function index()
    {
        $this->load->model('kpi_fcd');

        // GB-01..GB-25 harus sudah ada di tblpk sebelum login pertama (idempoten, sama dengan MY_Controller).
        for ($i = 1; $i <= 25; $i++) {
            $nama = sprintf('GB-%02d', $i);
            if (!$this->db->query('SELECT 1 FROM tblpk WHERE nama_pk = ? LIMIT 1', array($nama))->row()) {
                $this->db->insert('tblpk', array('nama_pk' => $nama));
            }
        }

        // Hanya ambil data status performa untuk PACKER saja
        $list_status_performa_raw = $this->kpi_fcd->get_status_performa_by_kategori('PACKER')->result_array();
        $grouped_status_performa = [];
        foreach ($list_status_performa_raw as $status) {
            $grouped_status_performa[$status['role']][] = $status;
        }

        // MY_Controller::set_message() menyimpan flashdata 'message' sebagai
        // array {title, message, type}. Kalau sesi habis tepat setelah simpan
        // data, array itu ikut sampai ke halaman login dan view meng-echo-nya
        // langsung -> "Array to string conversion" di login.php.
        $message = $this->session->flashdata('message');
        if (is_array($message)) {
            $message = isset($message['message']) ? $message['message'] : '';
        }

        $data = array(
            'message' => $message,
            'machine_name' => $this->input->get('machine_name'),
            'list_pk' => $this->urutkan_pk($this->login_fcd->get_pk()->result_array()),
            'list_status_performa' => $grouped_status_performa
        );

        $using_scanner = $this->input->get('using_scanner');

        if ($using_scanner) {
            $this->load->view('login_scan', $data);
        }

        $this->load->view('login', $data);
    }

    public function auth()
    {
        $this->load->model('login_fcd');

        $username = $this->input->post('username');
        $password = md5($this->input->post('password'));
        //$nama_komputer = $this->input->post('nama_komputer');
        //$using_scanner = $this->input->post('using_scanner');
        $nama_pk = $this->input->post('nama_pk');
        $status_performa_name = $this->input->post('status_performa');

        $user = $this->login_fcd->auth($username, $password)->row_array();

        if (!empty($user) && ($user['password'] == $password || $user['bypass'])) {
            // Validasi: Nama PK wajib dipilih
            if (empty($nama_pk)) {
                $this->session->set_flashdata('message', EMPTY_PK_NAME);
                redirect('login');
                return;
            }

            // Validasi: Status Performa wajib dipilih untuk menghindari human error
            if (empty($status_performa_name)) {
                $this->session->set_flashdata('message', 'Status Performa wajib dipilih! Silakan pilih status performa untuk memastikan data laporan produksi tercatat dengan benar.');
                redirect('login');
                return;
            }

            $this->load->model('access_fcd');
            $this->load->helper('menu_helper');

            $this->login_fcd->update_last_login_and_nama_komputer($user['id_user'], $nama_pk);

            // IMPORTANT: Update nama_komputer in user array to sync with database
            // This prevents mismatch between session data and database when user logs in from different computer
            $user['nama_komputer'] = $nama_pk;

            $list_menu = $this->access_fcd->get_access_menu($user['hakakses'])->result_array();

            $list_menu_tree = menu_to_tree($list_menu, $list_menu[0]);
            $html_menu_tree = tree_to_html_menu($list_menu_tree['child']);

            // Simpan status performa ke database untuk tracking KPI
            $this->load->model('kpi_fcd');
            
            // Ambil ID status performa berdasarkan nama
            $status_id = $this->kpi_fcd->get_status_id_by_name($status_performa_name);
            
            if ($status_id) {
                // Log status performa ke database
                $this->kpi_fcd->log_status_performa($user['id_user'], $status_id);
                
                // Ambil detail status performa untuk disimpan di session
                $status_detail = $this->kpi_fcd->get_user_status_performa($user['id_user']);
                $sess_data['user_status_performa'] = $status_detail;
            } else {
                // Jika status_id tidak valid, redirect dengan error
                $this->session->set_flashdata('message', 'Status Performa tidak valid. Silakan pilih status performa yang benar.');
                redirect('login');
                return;
            }

            $sess_data['user'] = $user;
            $sess_data['list_menu'] = $list_menu;
            $sess_data['list_menu_tree'] = $list_menu_tree;
            $sess_data['html_menu_tree'] = $html_menu_tree;
            $sess_data['nama_pk'] = $nama_pk;
            $sess_data['status_performa'] = $status_performa_name;

            $this->session->set_userdata($sess_data);

            redirect('/');
        } else {
            $this->session->set_flashdata('message', LOGIN_FAILED);
            redirect('login');
        }
    }
}
