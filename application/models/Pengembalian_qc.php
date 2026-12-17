<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Pengembalian_qc extends CI_Model {
    
    private $_table = "tblpengembalian_qc";

    public function __construct()
    {
        parent::__construct();
    }

    public function get_pengembalian_qc($range = null)
    {
        // Hanya tampilkan data dengan kondisi REJECT yang belum disortir (status_sortir=0)
        // dan belum diproses (status masih PENDING atau APPROVED)
        // LEFT JOIN tblsku (PK id_sku) supaya foto + nama SKU ikut terambil dalam satu query,
        // tanpa request get_sku_img per baris.
        $this->db->select('t.*, s.nama_sku, s.link_foto, s.foto_lokal');
        $this->db->from($this->_table . ' t');
        $this->db->join('tblsku s', 's.id_sku = t.sku', 'left');
        $this->db->where('t.kondisi', 'REJECT');
        $this->db->where('t.dihapus_at IS NULL', NULL, FALSE);
        $this->db->where('t.status_sortir', 0);
        $this->db->where_not_in('t.status', ['REJECTED', 'REPAIR', 'GIVEAWAY', 'BARANG_TIDAK_ADA']);

        if (!empty($range) && strpos($range, ' - ') !== false) {
            $dates = explode(' - ', $range);
            if (count($dates) == 2) {
                $start = trim($dates[0]);
                $end   = trim($dates[1]);
                $this->db->where('t.tanggal >=', $start);
                $this->db->where('t.tanggal <=', $end);
            }
        }

        $this->db->order_by('t.tanggal', 'DESC');

        return $this->db->get();
    }

    /**
     * Ganti Tgl Masuk satu baris Pengembalian QC yang belum diproses.
     * Format wajib YYYY-MM-DD, tanggal harus ada di kalender, mulai 2020, tidak boleh melewati hari ini.
     *
     * @return array ['ok'=>bool, 'pesan'=>string, 'tanggal'=>string|null]
     */
    public function ganti_tanggal($id_pengembalian, $tanggal)
    {
        $tanggal = trim((string) $tanggal);
        $d = DateTime::createFromFormat('!Y-m-d', $tanggal);
        if ((int) $id_pengembalian <= 0 || !$d || $d->format('Y-m-d') !== $tanggal) {
            return ['ok' => false, 'pesan' => 'Tanggal tidak valid.', 'tanggal' => null];
        }
        if ($tanggal < '2020-01-01' || $tanggal > date('Y-m-d')) {
            return ['ok' => false, 'pesan' => 'Tanggal harus antara 01-01-2020 dan hari ini.', 'tanggal' => null];
        }

        $baris = $this->db->where('id_pengembalian', (int) $id_pengembalian)
            ->where('kondisi', 'REJECT')->where('status_sortir', 0)
            ->where('dihapus_at IS NULL', NULL, FALSE)
            ->get($this->_table)->row_array();
        if (!$baris) {
            return ['ok' => false, 'pesan' => 'Data tidak ditemukan atau sudah diproses.', 'tanggal' => null];
        }

        if ($baris['tanggal'] !== $tanggal) {
            $this->db->where('id_pengembalian', (int) $id_pengembalian)
                ->where('status_sortir', 0)
                ->update($this->_table, ['tanggal' => $tanggal, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        return ['ok' => true, 'pesan' => 'Tanggal berhasil diperbarui.', 'tanggal' => $tanggal];
    }

    /**
     * Ganti SKU satu baris Pengembalian QC yang belum diproses.
     * SKU baru wajib terdaftar di tblsku (dicocokkan persis, tanpa peduli besar/kecil huruf)
     * dan dipakai dalam bentuk standarnya (id_sku).
     *
     * @return array ['ok'=>bool, 'pesan'=>string, 'sku'=>baris tblsku|null]
     */
    public function ganti_sku($id_pengembalian, $sku_baru)
    {
        $sku_baru = trim((string) $sku_baru);
        if ((int) $id_pengembalian <= 0 || $sku_baru === '') {
            return ['ok' => false, 'pesan' => 'Data tidak lengkap.', 'sku' => null];
        }

        $master = $this->db->select('id_sku, nama_sku, no_rak, link_foto, foto_lokal')
            ->where('id_sku', $sku_baru)->get('tblsku')->row_array();
        if (!$master) {
            return ['ok' => false, 'pesan' => 'SKU "' . $sku_baru . '" belum terdaftar. Pilih dari rekomendasi.', 'sku' => null];
        }

        $baris = $this->db->where('id_pengembalian', (int) $id_pengembalian)
            ->where('kondisi', 'REJECT')->where('status_sortir', 0)
            ->where('dihapus_at IS NULL', NULL, FALSE)
            ->get($this->_table)->row_array();
        if (!$baris) {
            return ['ok' => false, 'pesan' => 'Data tidak ditemukan atau sudah diproses.', 'sku' => null];
        }

        if ($baris['sku'] !== $master['id_sku']) {
            $this->db->where('id_pengembalian', (int) $id_pengembalian)
                ->where('status_sortir', 0)
                ->update($this->_table, ['sku' => $master['id_sku'], 'updated_at' => date('Y-m-d H:i:s')]);
        }
        return ['ok' => true, 'pesan' => 'SKU berhasil diperbarui.', 'sku' => $master];
    }
    public function get_giveaway($range = null)
    {
        $this->db->select('*');
        $this->db->from($this->_table);
        $this->db->where('dihapus_at IS NULL', NULL, FALSE);
        $this->db->where('status', 'GIVEAWAY');

        if (!empty($range) && strpos($range, ' - ') !== false) {
            $dates = explode(' - ', $range);
            if (count($dates) == 2) {
                $start = trim($dates[0]);
                $end   = trim($dates[1]);
                $this->db->where('acc_at >=', $start);
                $this->db->where('acc_at <=', $end);
            }
        }
        
        $this->db->order_by('acc_at', 'DESC');

        return $this->db->get();
    }

    public function get_laporan_giveaway($range = null)
    {
        $this->db->select('*');
        $this->db->from($this->_table);
        $this->db->where('dihapus_at IS NULL', NULL, FALSE);
        $this->db->where('status', 'DIKIRIM KE GUDANG PURCHASING');

        if (!empty($range) && strpos($range, ' - ') !== false) {
            $dates = explode(' - ', $range);
            if (count($dates) == 2) {
                $start = trim($dates[0]);
                $end   = trim($dates[1]);
                $this->db->where('updated_at >=', $start);
                $this->db->where('updated_at <=', $end);
            }
        }
        
        $this->db->order_by('updated_at', 'DESC');

        return $this->db->get();
    }

    public function get_laporan_penolakan($range = null)
    {
        $this->db->select('t.*, u.name as nama_acc');
        $this->db->from($this->_table . ' t');
        $this->db->join('tbluser u', 't.acc_by = u.id_user', 'left');
        $this->db->where('t.dihapus_at IS NULL', NULL, FALSE);
        $this->db->where('t.status', 'REJECTED');
        $this->db->where('t.status_sortir', 1);

        if (!empty($range) && strpos($range, ' - ') !== false) {
            $dates = explode(' - ', $range);
            if (count($dates) == 2) {
                $start = trim($dates[0]);
                $end   = trim($dates[1]);
                $this->db->where('t.acc_at >=', $start);
                $this->db->where('t.acc_at <=', $end);
            }
        }
        
        $this->db->order_by('t.acc_at', 'DESC');

        return $this->db->get();
    }

    public function get_laporan_tidak_ada($range = null)
    {
        $this->db->select('t.*, u.name as nama_acc');
        $this->db->from($this->_table . ' t');
        $this->db->join('tbluser u', 't.acc_by = u.id_user', 'left');
        $this->db->where('t.dihapus_at IS NULL', NULL, FALSE);
        $this->db->where('t.status', 'BARANG_TIDAK_ADA');

        if (!empty($range) && strpos($range, ' - ') !== false) {
            $dates = explode(' - ', $range);
            if (count($dates) == 2) {
                $start = trim($dates[0]);
                $end   = trim($dates[1]);
                $this->db->where('t.acc_at >=', $start);
                $this->db->where('t.acc_at <=', $end);
            }
        }
        
        $this->db->order_by('t.acc_at', 'DESC');

        return $this->db->get();
    }
}
