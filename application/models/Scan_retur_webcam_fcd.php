<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Model menu "Scan Retur (Webcam)".
 *
 * SALINAN MANDIRI dari bagian Scan Retur di Retur_fcd (Terima Retur + Buka Retur,
 * jenis retur biasa saja). Sengaja tidak mewarisi atau memanggil Retur_fcd: setiap
 * perubahan/pengembangan di menu Scan Retur (Webcam) tidak boleh menyentuh menu
 * Scan Retur lama, dan sebaliknya. Kedua menu menulis ke tabel yang sama
 * (tblresiretur, tblbukaretur), jadi laporan dan Daftar Retur membaca keduanya.
 *
 * Kalau aturan bisnis Terima/Buka Retur berubah untuk SEMUA menu, ubah di dua tempat
 * (Retur_fcd dan berkas ini). Lihat docs/SCAN_RETUR_WEBCAM.md.
 */
class Scan_retur_webcam_fcd extends CI_Model
{
    /**
     * UPDATE satu baris lewat PK saja (LIMIT 1). PK kosong/0 diblokir supaya tidak
     * pernah menjadi update massal.
     */
    public function guarded_pk_update($table, $pk_column, $id, $data)
    {
        $safe_id = (int) $id;
        if ($safe_id <= 0) {
            log_message('error', sprintf(
                'scan_retur_webcam guarded_pk_update BLOCKED mass-update: %s WHERE %s = %s (data: %s)',
                $table,
                $pk_column,
                var_export($id, true),
                json_encode($data)
            ));
            return FALSE;
        }

        $this->db->where($pk_column, $safe_id)->update($table, $data, NULL, 1);
        return TRUE;
    }

    /**
     * Sisa qty sebuah SKU yang masih boleh diproses di Buka Retur
     * = qty pesanan (tbldetailprintresi) - qty yang sudah diproses (tblbukaretur).
     * NULL bila qty pesanan tidak diketahui (tanpa batas).
     */
    public function sisa_qty_buka($noresi, $sku, $is_komplain = 0)
    {
        pastikan_resi_live($noresi);
        $receipt = $this->db->select('id_printresi')
            ->get_where('tblprintresi', ['noresi' => $noresi])->row();
        if (empty($receipt)) return null;

        $pesan = $this->db->select_sum('jumlah', 'total')
            ->get_where('tbldetailprintresi', ['id_resi' => $receipt->id_printresi, 'sku' => $sku])->row();
        if (empty($pesan) || $pesan->total === null) return null;

        $sudah = $this->db->select_sum('qty', 'total')
            ->get_where('tblbukaretur', [
                'resi_buka'   => $noresi,
                'sku'         => $sku,
                'is_komplain' => $is_komplain,
            ])->row();

        return (int) $pesan->total - (int) ($sudah->total ?? 0);
    }

    /**
     * Simpan 1 baris Buka Retur. SKU + status yang sama pada resi yang sama digabung
     * (qty ditambah); status beda jadi baris baru. FALSE bila bentrok UNIQUE (race).
     */
    public function simpan_buka_sku(array $data, $user_id)
    {
        $now = date('Y-m-d H:i:s');
        $exist = $this->db->get_where('tblbukaretur', [
            'resi_buka'          => $data['resi_buka'],
            'sku'                => $data['sku'],
            'is_komplain'        => $data['is_komplain'] ?? 0,
            'status_detail_buka' => $data['status_detail_buka'],
        ])->row();

        if (!empty($exist)) {
            $upd = [
                'qty'                => (int) $exist->qty + (int) $data['qty'],
                'tanggal_buka_retur' => $data['tanggal_buka_retur'] ?? $now,
                'id_pegawai'         => $user_id,
                'updated_at'         => $now,
            ];
            foreach (['sku_pergantian', 'alasan_ditolak'] as $kolom) {
                if (!empty($data[$kolom]) && empty($exist->$kolom)) $upd[$kolom] = $data[$kolom];
            }
            return $this->guarded_pk_update('tblbukaretur', 'id_bukaretur', $exist->id_bukaretur, $upd);
        }

        // Race-safe: bentrok UNIQUE tidak boleh memunculkan halaman error PHP.
        $prev_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $ok  = $this->db->insert('tblbukaretur', $data);
        $err = $this->db->error();
        $this->db->db_debug = $prev_debug;

        return $ok && !(isset($err['code']) && (int) $err['code'] === 1062);
    }

    /**
     * Terima Retur (retur biasa, is_komplain = 0). Satu baris tblresiretur per resi.
     * $retur['hasil_scan'] boleh berisi banyak resi (dipisah baris baru).
     */
    public function save_terima_retur($retur, $user)
    {
        if (empty($retur['hasil_scan'])) {
            return ['error' => TRUE, 'code' => 400, 'message' => 'Hasil Scan harus diisi'];
        }

        $resi_list = array_filter(array_map('trim', explode("\n", $retur['hasil_scan'])));
        if (empty($resi_list)) {
            return ['error' => TRUE, 'code' => 400, 'message' => 'Hasil scan tidak valid'];
        }

        $success_count = 0;
        $error_messages = [];
        $is_complain = 0;

        foreach ($resi_list as $noresi) {
            // Resi balik kurir dipetakan ke resi pengiriman Iresis; resi lama diarsipkan ditarik ke prod.
            $noresi = resolusi_noresi_retur($noresi);
            $receipt = $this->db
                ->select('id_printresi, id_kurir, id_marketplace, noresi, status_pesanan, batal')
                ->get_where('tblprintresi', ['noresi' => $noresi])
                ->row_array();

            if (empty($receipt)) {
                $error_messages[] = "Resi $noresi tidak ditemukan";
                continue;
            }

            $status_pesanan = strtoupper(trim($receipt['status_pesanan'] ?? ''));
            if (
                stripos($status_pesanan, 'CANCEL') !== false ||
                (string)($receipt['batal'] ?? '') === '1'
            ) {
                $error_messages[] = "Resi $noresi tidak dapat diterima karena status paket adalah CANCEL";
                continue;
            }

            $retur_exist = $this->db
                ->select('id_resiretur, status_retur')
                ->get_where('tblresiretur', ['id_resi' => $receipt['id_printresi'], 'is_komplain' => $is_complain])
                ->row_array();

            if (!empty($retur_exist)) {
                $error_messages[] = "Resi $noresi sudah diinput di Terima Retur";
                continue;
            }

            // Guard salah menu: satu resi tidak boleh tercatat retur biasa DAN komplain.
            $lawan = $this->db
                ->select('id_resiretur, status_retur')
                ->get_where('tblresiretur', [
                    'id_resi'     => $receipt['id_printresi'],
                    'is_komplain' => 1,
                ])->row_array();
            if (!empty($lawan)) {
                $error_messages[] = "Resi $noresi sudah tercatat sebagai Retur Komplain (status: "
                    . ($lawan['status_retur'] ?: '-') . "). Gunakan menu Scan Retur Komplain / Update Retur Komplain, atau hubungi admin bila jenisnya perlu diubah";
                continue;
            }

            $this->db->insert('tblresiretur', [
                'id_resi' => $receipt['id_printresi'],
                'tanggal_resiretur' => date('Y-m-d H:i:s'),
                'status_retur' => 'Terima Retur',
                'status_detail' => null,
                'sudah_cetak' => '',
                'id_kurir' => $receipt['id_kurir'],
                'id_pegawai' => $user,
                'id_marketplace' => $receipt['id_marketplace'],
                'noresi' => $receipt['noresi'],
                'is_komplain' => $is_complain
            ]);
            $success_count++;
        }

        if ($success_count === 0) {
            $is_double = false;
            foreach ($error_messages as $em) {
                if (stripos($em, 'sudah diinput') !== false) {
                    $is_double = true;
                    break;
                }
            }
            return ['error' => TRUE, 'code' => $is_double ? 409 : 400, 'message' => 'Tidak ada resi yang berhasil diproses. ' . implode(', ', $error_messages)];
        }

        $response = [
            'affected_rows' => $success_count,
            'success_message' => "$success_count resi berhasil diproses"
        ];
        if (!empty($error_messages)) {
            $response['warning'] = implode(', ', $error_messages);
        }
        return $response;
    }

    /** Jumlah scan Terima Retur hari ini oleh satu pegawai. */
    public function get_total_scan_terima_today($user_id)
    {
        $this->db->select('COUNT(*) as total');
        $this->db->from('tblresiretur');
        $this->db->where('id_pegawai', $user_id);
        $this->db->where('status_retur', 'Terima Retur');
        $this->db->where('DATE(tanggal_resiretur)', date('Y-m-d'));

        $result = $this->db->get()->row();
        return $result ? $result->total : 0;
    }

    /** Jumlah scan Buka Retur hari ini oleh satu pegawai. */
    public function get_total_scan_buka_today($user_id)
    {
        $this->db->select('COUNT(*) as total');
        $this->db->from('tblbukaretur');
        $this->db->where('id_pegawai', $user_id);
        $this->db->where('DATE(tanggal_buka_retur)', date('Y-m-d'));

        $result = $this->db->get()->row();
        return $result ? $result->total : 0;
    }

    /** Baris SKU sebuah resi untuk tabel Buka Retur (qty = sisa yang belum diproses). */
    public function get_receipt_for_buka_retur($data, $noresi)
    {
        $this->db->select('
            pr.noresi,
            pr.id_printresi,
            dr.sku,
            dr.jumlah as original_jumlah,
            COALESCE(SUM(br.qty), 0) as processed_jumlah,
            dr.jumlah - COALESCE(SUM(br.qty), 0) as jumlah,
            COALESCE(NULLIF(TRIM(s.no_rak), \'\'), dr.no_rak) as no_rak,
            (CASE
                WHEN s.nama_sku IS NOT NULL AND TRIM(s.nama_sku) != \'\' AND TRIM(s.nama_sku) != \'False\' THEN s.nama_sku
                WHEN ps.nama_sku IS NOT NULL AND TRIM(ps.nama_sku) != \'\' AND TRIM(ps.nama_sku) != \'False\' THEN CONCAT(ps.nama_sku, \' \', IFNULL(s.nama_bundle, \'\'), \' \', IFNULL(s.variasi, \'\'))
                ELSE CONCAT(IFNULL(s.nama_bundle, \'\'), \' \', IFNULL(s.variasi, \'\'))
            END) as nama_sku,
            s.link_foto,
            s.foto_lokal,
            s.bundle
        ');
        $this->db->from('tblprintresi pr');
        $this->db->join('tbldetailprintresi dr', 'dr.id_resi = pr.id_printresi', 'left');
        $this->db->join('tblsku s', 's.id_sku = dr.sku', 'left');
        $this->db->join('tblsku ps', 'ps.id_sku = s.bundle', 'left');
        $this->db->join('tblbukaretur br', 'br.resi_buka = pr.noresi AND br.sku = dr.sku', 'left');

        $this->db->where('pr.noresi', $noresi);
        $this->db->group_by('dr.sku');

        if (!empty($data['length'])) {
            $this->db->limit($data['length'], $data['start']);
        }
        $this->db->order_by('pr.created_at', 'DESC');

        return $this->db->get()->result();
    }

    /**
     * Isi satu SKU bundling beserta no rak tiap komponennya (SKU bundling tidak punya
     * rak sendiri). Komposisi dari Jubelio (Jubelio_stok::komponen), rak dari tblsku.
     *
     * @return array|null daftar {sku, qty, no_rak}; null bila isi bundle tidak terbaca
     */
    public function rak_komponen_bundle($sku)
    {
        try {
            $this->load->library('jubelio_stok');
            $isi = $this->jubelio_stok->komponen($sku);
        } catch (Exception $e) {
            log_message('error', 'Scan Retur Webcam: isi bundle ' . $sku . ' gagal dibaca: ' . $e->getMessage());
            return null;
        }
        if (empty($isi)) {
            return null;
        }

        $rak = [];
        foreach ($this->db->select('id_sku, no_rak')->where_in('id_sku', array_column($isi, 'sku'))->get('tblsku')->result() as $r) {
            $rak[strtoupper(trim($r->id_sku))] = trim((string) $r->no_rak);
        }

        $out = [];
        foreach ($isi as $k) {
            $out[] = [
                'sku'    => $k['sku'],
                'qty'    => (int) $k['qty'],
                'no_rak' => $rak[strtoupper($k['sku'])] ?? '',
            ];
        }
        return $out;
    }
}
