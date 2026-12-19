<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM RESI > Input SPX Instant (docs/SPX_INSTANT.md).
 *
 * Pesanan SPX Instant sengaja belum diambil resinya supaya kurir tidak langsung menjemput, jadi pesanan itu
 * tidak ada di laporan Jubelio dan tidak masuk iresis lewat upload. Menu ini mengambil pesanannya langsung
 * dari Jubelio berdasarkan no pesanan, lalu menyimpannya dengan resi sementara INSTANT-YYYYMMDDHHMMSS lewat
 * Receipt_fcd::insert_receipt() (jalur yang sama dengan upload resi). Begitu resi asli diambil dan muncul di
 * upload otomatis, Receipt_fcd::ganti_resi_instant() menggantinya di tempat.
 */
class Spx_instant_fcd extends CI_Model
{
    const AWALAN = 'INSTANT-';

    public function __construct()
    {
        parent::__construct();
        $this->load->model('Receipt_fcd');
    }

    /**
     * Ambil pesanan dari Jubelio dan simpan dengan resi sementara.
     *
     * @return array {ok: bool, kode: 'ok'|'dobel'|'gagal', message, no_pesanan?, noresi?, sku?: [[sku, qty]]}
     */
    public function tambah($input, $id_user, $nama_user)
    {
        $no = trim((string) $input);
        if ($no === '') {
            return $this->gagal('Scan no pesanan dulu.');
        }
        if (!$this->db->table_exists('tblspx_instant')) {
            return $this->gagal('Tabel belum siap; muat ulang halaman lalu coba lagi.');
        }

        try {
            $this->load->library('Jubelio_stok');
            $p = $this->jubelio_stok->pesanan_untuk_iresis($no);
        } catch (RuntimeException $e) {
            return $this->gagal($e->getMessage());
        }

        // Kunci per no pesanan: dua scan bersamaan (dua PC, atau klik ganda) tidak boleh sama-sama lolos
        // pemeriksaan dobel di bawah lalu membuat dua resi INSTANT- untuk pesanan yang sama.
        $kunci = 'spx_instant_' . md5(strtoupper($p['no_pesanan']));
        $dapat = $this->db->query('SELECT GET_LOCK(?, 10) AS k', array($kunci))->row();
        if (!$dapat || (int) $dapat->k !== 1) {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' sedang diproses scan lain. Tunggu sebentar lalu cek daftar di bawah.', $p['no_pesanan']);
        }
        try {
            return $this->simpan_terkunci($p, $id_user, $nama_user);
        } finally {
            $this->db->query('DO RELEASE_LOCK(?)', array($kunci));
        }
    }

    /** Bagian tambah() yang harus berjalan di bawah kunci no pesanan. */
    private function simpan_terkunci(array $p, $id_user, $nama_user)
    {
        // Sudah pernah diinput / sudah ada di iresis dengan resi apa pun.
        $ada = $this->db->select('t.noresi')->from('tbldetailprintresi d')
            ->join('tblprintresi t', 't.id_printresi = d.id_resi')
            ->where('d.no_pesanan', $p['no_pesanan'])->limit(1)->get()->row();
        if ($ada) {
            return array('ok' => false, 'kode' => 'dobel', 'no_pesanan' => $p['no_pesanan'],
                'message' => 'Pesanan ' . $p['no_pesanan'] . ' sudah ada di iresis dengan resi ' . $ada->noresi . '.');
        }
        if ($p['tracking_no'] !== '') {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' sudah punya resi asli (' . $p['tracking_no']
                . '). Tidak perlu resi sementara; tunggu upload otomatis atau upload manual.', $p['no_pesanan']);
        }
        if ($p['status'] !== 'PROCESSING') {
            return $this->gagal('Status pesanan ' . $p['no_pesanan'] . ' di Jubelio adalah ' . ($p['status'] ?: '(kosong)')
                . '; hanya pesanan PROCESSING yang bisa dibuat resi sementara.', $p['no_pesanan']);
        }
        if (stripos($p['kurir'], 'instant') === false) {
            return $this->gagal('Kurir pesanan ' . $p['no_pesanan'] . ' adalah "' . $p['kurir'] . '", bukan Instant.', $p['no_pesanan']);
        }
        if (!$p['rows']) {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' tidak punya rincian SKU di Jubelio.', $p['no_pesanan']);
        }

        // Resi sementara: INSTANT-TANGGALJAMMENITDETIK; bila detik itu sudah terpakai, maju satu detik.
        $t = time();
        do {
            $noresi = self::AWALAN . date('YmdHis', $t++);
        } while ($this->db->where('noresi', $noresi)->count_all_results('tblprintresi') > 0);

        $rows = array();
        $sku = array();
        foreach ($p['rows'] as $r) {
            $r['B'] = $noresi;
            $rows[] = $r;
            $sku[] = array($r['P'], (int) $r['Q']);
        }

        $hasil = $this->Receipt_fcd->insert_receipt($rows, $id_user);
        $baru = $this->db->select('id_printresi')->get_where('tblprintresi', array('noresi' => $noresi))->row();
        if (!$baru || strpos((string) $hasil, 'Error') === 0) {
            log_message('error', 'SPX Instant: gagal menyimpan ' . $p['no_pesanan'] . ' sebagai ' . $noresi . ': ' . $hasil);
            return $this->gagal('Gagal menyimpan pesanan ke iresis: ' . $hasil, $p['no_pesanan']);
        }

        $this->db->insert('tblspx_instant', array(
            'no_pesanan'     => $p['no_pesanan'],
            'noresi_instant' => $noresi,
            'id_printresi'   => $baru->id_printresi,
            'dibuat_oleh'    => (int) $id_user,
            'dibuat_nama'    => mb_substr((string) $nama_user, 0, 100),
            'dibuat_at'      => date('Y-m-d H:i:s'),
        ));

        return array('ok' => true, 'kode' => 'ok', 'no_pesanan' => $p['no_pesanan'], 'noresi' => $noresi, 'sku' => $sku,
            'message' => 'Pesanan masuk dengan resi sementara ' . $noresi . '.');
    }

    /** Daftar input terbaru + status pesanan di iresis sekarang. */
    public function daftar($batas = 200)
    {
        return $this->db->select("s.no_pesanan, s.noresi_instant, s.noresi_asli, s.dibuat_nama, s.dibuat_at, s.diganti_at,
                t.status_pesanan, (SELECT GROUP_CONCAT(CONCAT(d.sku, ' x', d.jumlah) SEPARATOR ', ')
                                   FROM tbldetailprintresi d WHERE d.id_resi = s.id_printresi) AS sku", false)
            ->from('tblspx_instant s')
            ->join('tblprintresi t', 't.id_printresi = s.id_printresi', 'left')
            ->order_by('s.id_instant', 'DESC')->limit((int) $batas)->get()->result_array();
    }

    private function gagal($pesan, $no_pesanan = '')
    {
        return array('ok' => false, 'kode' => 'gagal', 'message' => $pesan, 'no_pesanan' => $no_pesanan);
    }
}
