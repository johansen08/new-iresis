<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Picking_fcd extends CI_Model
{

    function get_picker($picker_status_aktif = null)
    {
        // Optimized query dengan prepared statement dan index
        $sql = "
            SELECT t.*, t1.nama_pegawai, t1.kode_pegawai 
            FROM tblnamaambilbarang t 
            INNER JOIN tblpegawai t1 ON t1.kode_pegawai = t.id_pegawai 
            WHERE t1.status_aktif = 'AKTIF'
        ";
        
        $params = [];
        
        if (!empty($picker_status_aktif)) {
            $sql .= " AND t.status_aktif = ?";
            $params[] = $picker_status_aktif;
        }
        
        $sql .= " ORDER BY t1.nama_pegawai";
        
        return $this->db->query($sql, $params);
    }

    /**
     * Get next picker using round-robin logic
     * @return string|null kode_pegawai
     */
    function get_next_picker_rr()
    {
        // 1. Get all active pickers
        $pickers = $this->get_picker('AKTIF')->result_array();
        if (empty($pickers)) return null;

        // 2. Get last assigned picker from tblprintresi
        $last_assigned = $this->db
            ->select('assigned_picker')
            ->where('assigned_picker IS NOT NULL')
            ->order_by('id_printresi', 'DESC')
            ->limit(1)
            ->get('tblprintresi')
            ->row();

        if (!$last_assigned) {
            return $pickers[0]['kode_pegawai'];
        }

        // 3. Find index of last assigned picker
        $last_index = -1;
        foreach ($pickers as $index => $p) {
            if ($p['kode_pegawai'] == $last_assigned->assigned_picker) {
                $last_index = $index;
                break;
            }
        }

        // 4. Return next picker in cycle
        $next_index = ($last_index + 1) % count($pickers);
        return $pickers[$next_index]['kode_pegawai'];
    }

    function save($picking, $user, $mode = PICKING_INSERT_PACKER)
    {
        // Start transaction untuk memastikan data konsisten
        $this->db->trans_start();
        
        try {
            // 1. Cek resi + apakah sudah pernah di-picker, DALAM SATU QUERY.
            //
            // Dulu dua SELECT terpisah (tblprintresi lalu tblresiambilbarang).
            // Server DB ada di mesin lain, dan tiap query membayar perjalanan
            // bolak-balik LAN, jadi menggabungkannya memangkas satu round-trip
            // penuh dari setiap scan.
            //
            // LEFT JOIN, bukan INNER: resi yang belum pernah di-picker harus
            // tetap kebaca (justru itu kasus normalnya di menu Scan Picker).
            // tblresiambilbarang.id_resi UNIK, jadi tidak ada risiko baris ganda.
            $receipt = $this->db
                ->select('pr.id_printresi, pr.status_pesanan, pr.batal, rab.id_resiambilbarang')
                ->from('tblprintresi pr')
                ->join('tblresiambilbarang rab', 'rab.id_resi = pr.id_printresi', 'left')
                ->where('pr.noresi', $picking['noresi'])
                ->limit(1)
                ->get()
                ->row();

            if (empty($receipt)) {
                $this->db->trans_rollback();
                return ['error' => TRUE, 'code' => 400, 'message' => 'Nomor resi tidak ditemukan', 'data' => ['EXCEPTION_CODE' => 'NOT_FOUND']];
            }

            // 2. Check if status_pesanan is COMPLETED or CANCELED
            if ($receipt->status_pesanan == 'COMPLETED') {
                $this->db->trans_rollback();
                return ['error' => TRUE, 'code' => 400, 'message' => 'Pesanan sudah SELESAI', 'data' => ['EXCEPTION_CODE' => 'ORDER_COMPLETED']];
            }
            if ($receipt->status_pesanan == 'CANCELED' || $receipt->batal == '1' || $receipt->batal == 1) {
                $this->db->trans_rollback();
                // Jejak paket cancel (docs/PAKET_CANCEL.md §7.1 #1) -- ditulis SETELAH
                // rollback supaya tidak ikut terbuang. Inbound Picker mencatat sendiri
                // (transaksi luar miliknya belum di-rollback di titik ini).
                if (($picking['sumber_scan'] ?? '') !== 'INBOUND') {
                    $receipt->noresi = $picking['noresi'];
                    $this->load->model('cancel_paket_fcd');
                    $this->cancel_paket_fcd->catat_tolak($receipt, 'PICKER', $user, [
                        'barang_sudah_diambil' => !empty($receipt->id_resiambilbarang),
                        'keterangan'           => $mode == PICKING_UPDATE_PACKER ? 'Update Picker' : null,
                    ]);
                }
                return ['error' => TRUE, 'code' => 400, 'message' => 'Pesanan sudah DIBATALKAN', 'data' => ['EXCEPTION_CODE' => 'ORDER_CANCELED']];
            }

            unset($picking['noresi']);
            $id_resi = $receipt->id_printresi;

            // 3. Hasil cek picker sudah ikut terbawa query di atas.
            $picking_exist = empty($receipt->id_resiambilbarang)
                ? NULL
                : (object) ['id_resiambilbarang' => $receipt->id_resiambilbarang];

            if ($mode == PICKING_INSERT_PACKER) {
                if (!empty($picking_exist)) {
                    $this->db->trans_rollback();
                    return ['error' => TRUE, 'code' => 400, 'message' => 'Nomor resi sudah di-picker (Double Scan).', 'data' => ['EXCEPTION_CODE' => 'ALREADY_PICKED']];
                }

                // Insert single record
                // Note: nama_komputer is now synced with database from login fix
                $insert_data = [
                    'id_resi' => $id_resi,
                    'tanggal_resiambilbarang' => date('Y-m-d H:i:s'),
                    'admin_pegawai' => $user['id_user'],
                    'yangambil_pegawai' => $picking['yangambil_pegawai'],
                    'nama_komputer' => $user['nama_komputer'], // Synced with database from login
                    'pending' => $picking['pending'],
                    'status_performa_id' => $picking['status_performa_id'] ?? null,
                    'is_preorder' => $picking['is_preorder'] ?? 0,
                ];

                $this->db->insert('tblresiambilbarang', $insert_data);
                $picking['affected_rows'] = $this->db->affected_rows();

                // Rincian item diambil SEKALI di sini, lalu dipakai untuk dua
                // keperluan: menentukan tipe_resi, dan dikirim balik ke layar
                // untuk tabel summary picker.
                //
                // Dulu isi resi yang sama dibaca dua kali dalam satu request:
                // SUM(jumlah) di sini, lalu Picker::save_scan_picker() menembak
                // query join sendiri untuk daftar item-nya.
                $picking['items'] = $this->db
                    ->select('dr.sku, dr.jumlah, dr.no_rak, s.nama_sku')
                    ->from('tbldetailprintresi dr')
                    ->join('tblsku s', 's.id_sku = dr.sku', 'left')
                    ->where('dr.id_resi', $id_resi)
                    ->get()
                    ->result_array();

                $total_qty = 0;
                foreach ($picking['items'] as $item) {
                    $total_qty += (int) $item['jumlah'];
                }

                // Resi tanpa baris detail dianggap satuan, sama seperti dulu
                // ketika SUM() mengembalikan NULL.
                if ($total_qty < 1) {
                    $total_qty = 1;
                }

                $tipe_resi = ($total_qty > 1) ? 'campuran' : 'satuan';
                $this->db->where('id_printresi', $id_resi)
                    ->update('tblprintresi', ['tipe_resi' => $tipe_resi]);

                // Log KPI secara asynchronous (non-blocking) - gunakan admin_pegawai sebagai id_user
                $this->log_kpi_transaksi_async($user['id_user'], $picking['status_performa_id'] ?? null, $id_resi);

            } else if ($mode == PICKING_UPDATE_PACKER) {
                // Update Picker hanya untuk MENGOREKSI nama picker yang sudah ada.
                // Tanpa baris di tblresiambilbarang, resi itu belum pernah di-scan
                // Picker sama sekali -- tidak ada nama picker yang bisa dikoreksi,
                // resinya harus lewat menu Scan Picker lebih dulu.
                // EXCEPTION_CODE dibaca update_picker.php untuk memilih suara.
                if (empty($picking_exist)) {
                    $this->db->trans_rollback();
                    return ['error' => TRUE, 'code' => 400, 'message' => 'Resi belum memiliki nama picker. Scan lewat menu Scan Picker lebih dulu.', 'data' => ['EXCEPTION_CODE' => 'NOT_PICKED']];
                }

                // Update single record
                // Note: nama_komputer is now synced with database from login fix
                $update_data = [
                    'tanggal_resiambilbarang' => date('Y-m-d H:i:s'),
                    'admin_pegawai' => $user['id_user'],
                    'yangambil_pegawai' => $picking['yangambil_pegawai'],
                    'nama_komputer' => $user['nama_komputer'], // Synced with database from login
                    'is_preorder' => $picking['is_preorder'] ?? 0,
                ];

                $this->db->where('id_resiambilbarang', $picking_exist->id_resiambilbarang);
                $this->db->update('tblresiambilbarang', $update_data);
                $picking['affected_rows'] = $this->db->affected_rows();
            }

            // Commit transaction
            $this->db->trans_complete();
            
            if ($this->db->trans_status() === FALSE) {
                return ['error' => TRUE, 'code' => 500, 'message' => 'Database transaction failed'];
            }

            return $picking;
            
        } catch (Exception $e) {
            $this->db->trans_rollback();
            log_message('error', 'Error in picking save: ' . $e->getMessage());
            return ['error' => TRUE, 'code' => 500, 'message' => 'Internal server error'];
        }
    }

    /**
     * Pecah nama pegawai "NAMA - JABATAN - NOABSEN". Null kalau tidak berakhiran
     * no. absen -- pegawai seperti itu tidak pernah muncul di Upload Resi Spesial.
     */
    private function urai_nama_pegawai($nama_pegawai)
    {
        $bagian = array_map('trim', explode('-', (string) $nama_pegawai));
        $absen  = array_pop($bagian);
        if (count($bagian) < 1 || !ctype_digit($absen) || (int) $absen <= 0) {
            return null;
        }
        $nama = array_shift($bagian);

        return [
            'no_absen' => sprintf('%04d', (int) $absen),
            'nama'     => $nama,
            'role'     => $bagian ? implode(' - ', $bagian) : '-',
        ];
    }

    /**
     * SELECT ke tblresi_spesial_picker. Hasil kosong kalau tabelnya belum ada
     * (Mode Arsip sebelum sinkron malam pertama). Sengaja tidak memakai
     * table_exists(): daftar tabelnya di-cache CI sehingga tabel yang baru
     * dibuat bootstrap di request yang sama dianggap belum ada.
     */
    private function baris_resi_spesial($sql)
    {
        $debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        try {
            // PHP 7.4 mengembalikan FALSE, PHP 8.1+ melempar mysqli_sql_exception.
            $q = $this->db->query($sql);
        } catch (Throwable $e) {
            log_message('error', 'Daftar picker resi spesial tidak terbaca: ' . $e->getMessage());
            $q = FALSE;
        }
        $this->db->db_debug = $debug;

        return $q ? $q->result_array() : [];
    }

    /** id_pegawai tambahan yang aktif (dikelola di Upload Resi Spesial). */
    private function id_tambahan_resi_spesial()
    {
        $rows = $this->baris_resi_spesial('SELECT id_pegawai FROM tblresi_spesial_picker WHERE aktif = 1');

        return array_flip(array_column($rows, 'id_pegawai'));
    }

    /**
     * Saran "Nama Picker" untuk menu Upload Resi Spesial: dari Master Picker
     * aktif (himpunan yang sama dengan dropdown Scan Resi Picker,
     * get_picker('AKTIF')) -- tapi disaring HANYA yang jabatannya "PICKER" di
     * nama ("NAMA - JABATAN - NOABSEN"). Master Picker ikut diisi pegawai
     * dari departemen lain (QC, INB, HVN, HO, dll, lihat SELECT manual 6 Okt
     * 2026) yang pernah dipakai sebagai cadangan picker -- saran di menu ini
     * sengaja tidak menampilkan mereka, kecuali yang ditambahkan lewat
     * "Kelola daftar picker" di halaman itu (tblresi_spesial_picker). Format hasil sama dengan roster lost
     * scan (Scan_paket_ndd_new_fcd::roster_picker()) supaya pola ketik-no-
     * absen/nama-nya konsisten di seluruh aplikasi.
     */
    function roster_picker_aktif()
    {
        $rows     = $this->get_picker('AKTIF')->result_array();
        $tambahan = $this->id_tambahan_resi_spesial();

        $hasil = [];
        foreach ($rows as $r) {
            $p = $this->urai_nama_pegawai($r['nama_pegawai']);
            if ($p === null) {
                continue;
            }
            if (strcasecmp($p['role'], 'PICKER') !== 0 && !isset($tambahan[$r['id_pegawai']])) {
                continue;
            }

            $p['id_pegawai'] = $r['id_pegawai'];
            $hasil[$r['id_pegawai']] = $p;
        }

        $hasil = array_values($hasil);
        usort($hasil, function ($a, $b) {
            return strcmp($a['no_absen'], $b['no_absen']);
        });

        return $hasil;
    }

    /**
     * Semua pegawai aktif ber-no. absen beserta kelayakannya untuk ditambahkan:
     * BISA, SUDAH (sudah di daftar tambahan), OTOMATIS (jabatan PICKER, muncul
     * tanpa ditambahkan), BELUM_MASTER (belum aktif di Master Picker, jadi
     * tidak akan muncul walau ditambahkan).
     */
    function kandidat_resi_spesial()
    {
        $tambahan = $this->id_tambahan_resi_spesial();
        $master   = array_flip(array_column($this->get_picker('AKTIF')->result_array(), 'id_pegawai'));
        $rows     = $this->db->query("SELECT kode_pegawai, nama_pegawai FROM tblpegawai WHERE status_aktif = 'AKTIF'")->result_array();

        $hasil = [];
        foreach ($rows as $r) {
            $p = $this->urai_nama_pegawai($r['nama_pegawai']);
            if ($p === null) {
                continue;
            }
            $id = $r['kode_pegawai'];
            if (!isset($master[$id])) {
                $status = 'BELUM_MASTER';
            } elseif (strcasecmp($p['role'], 'PICKER') === 0) {
                $status = 'OTOMATIS';
            } elseif (isset($tambahan[$id])) {
                $status = 'SUDAH';
            } else {
                $status = 'BISA';
            }
            $p['id_pegawai'] = $id;
            $p['status']     = $status;
            $hasil[] = $p;
        }

        usort($hasil, function ($a, $b) {
            return strcmp($a['no_absen'], $b['no_absen']);
        });

        return $hasil;
    }

    /** Daftar tambahan yang aktif, untuk panel "Kelola daftar picker". */
    function daftar_resi_spesial()
    {
        $master = array_flip(array_column($this->get_picker('AKTIF')->result_array(), 'id_pegawai'));
        $rows = $this->baris_resi_spesial("
            SELECT s.id_pegawai, s.updated_at, u.username AS oleh, p.nama_pegawai
            FROM tblresi_spesial_picker s
            LEFT JOIN tblpegawai p ON p.kode_pegawai = s.id_pegawai
            LEFT JOIN tbluser u ON u.id_user = s.updated_by
            WHERE s.aktif = 1
        ");

        $hasil = [];
        foreach ($rows as $r) {
            $p = $this->urai_nama_pegawai($r['nama_pegawai'])
                ?: ['no_absen' => '-', 'nama' => (string) $r['nama_pegawai'], 'role' => '-'];
            $p['id_pegawai'] = $r['id_pegawai'];
            $p['oleh']       = $r['oleh'] ?: 'bawaan';
            $p['waktu']      = date('d/m/Y H:i', strtotime($r['updated_at']));
            // Master Picker aktif sudah mensyaratkan pegawai aktif.
            $p['tampil']     = $p['no_absen'] !== '-' && isset($master[$r['id_pegawai']]);
            $hasil[] = $p;
        }

        usort($hasil, function ($a, $b) {
            return strcmp($a['no_absen'], $b['no_absen']);
        });

        return $hasil;
    }

    /**
     * Tambah (aktif = 1) atau keluarkan (aktif = 0) dari daftar tambahan.
     * Baris tidak pernah dihapus, hanya ditandai.
     */
    function set_resi_spesial($id_pegawai, $aktif, $id_user)
    {
        $debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;

        $sekarang = date('Y-m-d H:i:s');
        try {
            $ok = $this->db->query(
                'INSERT INTO tblresi_spesial_picker (id_pegawai, aktif, created_by, created_at, updated_by, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE aktif = VALUES(aktif), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                [(int) $id_pegawai, $aktif ? 1 : 0, (int) $id_user, $sekarang, (int) $id_user, $sekarang]
            );
        } catch (Throwable $e) {
            log_message('error', 'Gagal menyimpan picker resi spesial: ' . $e->getMessage());
            $ok = FALSE;
        }

        $this->db->db_debug = $debug;

        return (bool) $ok;
    }

    /**
     * Klasifikasi satu batch No Resi untuk pratinjau Upload Resi Spesial --
     * SATU query, bukan N query per baris file. Aturan kelayakannya sengaja
     * disalin dari pengecekan di save() (bukan dipanggil balik dari sana)
     * karena di sini sifatnya hanya pratinjau baca-saja, belum ada transaksi
     * yang perlu di-rollback. Keputusan final tetap lewat save() saat
     * disimpan -- kalau di antara pratinjau dan konfirmasi ada yang berubah
     * (mis. keduluan di-picker oleh scan manual), save() yang akan menolaknya.
     *
     * @param string[] $list_noresi
     * @return array noresi => ['status' => OK|NOT_FOUND|ALREADY_PICKED|ORDER_CANCELED|ORDER_COMPLETED, 'alasan' => string]
     */
    function cek_batch_noresi(array $list_noresi)
    {
        $hasil = [];
        if (empty($list_noresi)) {
            return $hasil;
        }

        // WHERE IN dalam potongan supaya daftar panjang tidak membuat satu
        // query raksasa dengan ribuan placeholder.
        foreach (array_chunk($list_noresi, 500) as $potongan) {
            $rows = $this->db
                ->select('pr.noresi, pr.status_pesanan, pr.batal, rab.id_resiambilbarang')
                ->from('tblprintresi pr')
                ->join('tblresiambilbarang rab', 'rab.id_resi = pr.id_printresi', 'left')
                ->where_in('pr.noresi', array_map('strval', $potongan))
                ->get()
                ->result();

            foreach ($rows as $row) {
                if ($row->status_pesanan == 'COMPLETED') {
                    $hasil[$row->noresi] = ['status' => 'ORDER_COMPLETED', 'alasan' => 'Pesanan sudah SELESAI'];
                } elseif ($row->status_pesanan == 'CANCELED' || $row->batal == '1' || $row->batal == 1) {
                    $hasil[$row->noresi] = ['status' => 'ORDER_CANCELED', 'alasan' => 'Pesanan sudah DIBATALKAN'];
                } elseif (!empty($row->id_resiambilbarang)) {
                    $hasil[$row->noresi] = ['status' => 'ALREADY_PICKED', 'alasan' => 'Sudah di-picker (Double Scan)'];
                } else {
                    $hasil[$row->noresi] = ['status' => 'OK', 'alasan' => ''];
                }
            }
        }

        foreach ($list_noresi as $noresi) {
            if (!isset($hasil[$noresi])) {
                $hasil[$noresi] = ['status' => 'NOT_FOUND', 'alasan' => 'Nomor resi tidak ditemukan'];
            }
        }

        return $hasil;
    }

    /**
     * Susun ulang agregat Rak/SKU/Qty untuk CETAK ULANG ringkasan Upload Resi
     * Spesial -- BACA-SAJA, tidak menulis apa pun. Hanya resi yang memang
     * tersimpan atas nama picker yang dipilih, berstatus performa
     * $status_id (1_SKU_PICKER), dan tersimpan dalam $jam jam terakhir yang
     * dihitung; sisanya dikembalikan di 'ditolak' supaya tidak bisa dipakai
     * membongkar resi picker lain.
     *
     * @param string[] $list_noresi
     * @return array ['ringkasan' => [...], 'cocok' => noresi[], 'ditolak' => [['noresi','alasan']]]
     */
    function ringkasan_resi_tersimpan(array $list_noresi, $id_pegawaipicker, $status_id, $jam = 24)
    {
        $cocok = [];
        $ditolak = [];
        $id_resi_cocok = [];
        $ditemukan = [];
        $waktu_upload = null;
        $batas = date('Y-m-d H:i:s', time() - ((int) $jam * 3600));

        foreach (array_chunk($list_noresi, 500) as $potongan) {
            $rows = $this->db
                ->select('pr.id_printresi, pr.noresi, rab.yangambil_pegawai, rab.status_performa_id, rab.tanggal_resiambilbarang')
                ->from('tblprintresi pr')
                ->join('tblresiambilbarang rab', 'rab.id_resi = pr.id_printresi')
                ->where_in('pr.noresi', array_map('strval', $potongan))
                ->get()
                ->result();

            foreach ($rows as $r) {
                $ditemukan[$r->noresi] = true;
                if ((string) $r->yangambil_pegawai !== (string) $id_pegawaipicker) {
                    $ditolak[] = ['noresi' => $r->noresi, 'alasan' => 'Tersimpan atas nama picker lain'];
                } elseif ((string) $r->status_performa_id !== (string) $status_id) {
                    $ditolak[] = ['noresi' => $r->noresi, 'alasan' => 'Bukan status 1_SKU_PICKER'];
                } elseif ($r->tanggal_resiambilbarang < $batas) {
                    $ditolak[] = ['noresi' => $r->noresi, 'alasan' => 'Tersimpan lebih dari ' . (int) $jam . ' jam lalu'];
                } else {
                    $cocok[] = $r->noresi;
                    $id_resi_cocok[] = $r->id_printresi;
                    // Jam upload asli = waktu simpan terbaru di antara resi yang dicetak ulang.
                    if ($waktu_upload === null || $r->tanggal_resiambilbarang > $waktu_upload) {
                        $waktu_upload = $r->tanggal_resiambilbarang;
                    }
                }
            }
        }

        foreach ($list_noresi as $noresi) {
            if (!isset($ditemukan[$noresi])) {
                $ditolak[] = ['noresi' => $noresi, 'alasan' => 'Belum tersimpan sebagai di-picker'];
            }
        }

        // Agregat sama persis dengan Picker::simpan_upload_resi_spesial().
        $ringkasan = [];
        foreach (array_chunk($id_resi_cocok, 500) as $potongan) {
            $items = $this->db
                ->select('dr.sku, dr.jumlah, dr.no_rak')
                ->from('tbldetailprintresi dr')
                ->where_in('dr.id_resi', $potongan)
                ->get()
                ->result_array();

            foreach ($items as $item) {
                $rak = !empty($item['no_rak']) ? $item['no_rak'] : 'NO_RAK';
                $qty = ((int) $item['jumlah']) ?: 1;
                $kunci = $rak . '|' . $item['sku'];
                if (!isset($ringkasan[$kunci])) {
                    $ringkasan[$kunci] = ['rak' => $rak, 'sku' => $item['sku'], 'qty' => 0];
                }
                $ringkasan[$kunci]['qty'] += $qty;
            }
        }

        return ['ringkasan' => array_values($ringkasan), 'cocok' => $cocok, 'ditolak' => $ditolak, 'waktu_upload' => $waktu_upload];
    }

    /**
     * Total resi berstatus $status_id yang tersimpan atas nama picker ini
     * HARI INI (sama dengan "Total scan resi Anda hari ini" di Scan Resi Picker,
     * tapi per picker dan per status). Baca-saja.
     */
    function total_resi_hari_ini($id_pegawaipicker, $status_id)
    {
        $awal = date('Y-m-d 00:00:00');
        $akhir = date('Y-m-d 00:00:00', strtotime('+1 day'));

        return (int) $this->db
            ->from('tblresiambilbarang')
            ->where('yangambil_pegawai', $id_pegawaipicker)
            ->where('status_performa_id', $status_id)
            ->where('tanggal_resiambilbarang >=', $awal)
            ->where('tanggal_resiambilbarang <', $akhir)
            ->count_all_results();
    }

    function save_picker($picker)
    {
        $existing_picker = $this->db->get_where('tblnamaambilbarang', ['id_pegawai' => $picker['id_pegawai']])->row_array();

        if (!empty($existing_picker)) {
            $picker['id_namaambilbarang'] = $existing_picker['id_namaambilbarang'];
        }

        $this->db->replace('tblnamaambilbarang', $picker);

        $picker['affected_rows'] = $this->db->affected_rows();

        return $picker;
    }

    function get_data($data)
    {
        // Use subquery to improve performance by filtering first
        $this->db->select('
            t2.noresi,
            COALESCE(t3.nama_pegawai, "-") as nama_pegawai,
            t.tanggal_resiambilbarang,
            COALESCE(t4.name, "-") as name,
            t.nama_komputer
        ');

        // Add index hints for better performance
        $this->db->from('tblresiambilbarang t');
        $this->db->join('tblprintresi t2', 't2.id_printresi = t.id_resi', 'inner');
        $this->db->join('tblpegawai t3', 't3.kode_pegawai = t.yangambil_pegawai', 'left');
        $this->db->join('tbluser t4', 't4.id_user = t.admin_pegawai', 'left');

        if (!empty($data['search'])) {
            $x = 0;
            $this->db->group_start();
            foreach ($data['valid_columns'] as $sterm) {
                if (empty($sterm)) continue;

                if ($x == 0) {
                    $this->db->like($sterm, $data['search']);
                } else {
                    $this->db->or_like($sterm, $data['search']);
                }

                $x++;
            }
            $this->db->group_end();
        }

        if ($data['order'] != null) {
            $this->db->order_by($data['order'], $data['dir'], FALSE);
        } else {
            // Add default ordering for consistent results
            $this->db->order_by('t.tanggal_resiambilbarang', 'DESC');
        }

        $this->db->limit($data['length'], $data['start']);

        return $this->db->get();
    }

    function get_total_data($data)
    {
        // Optimize total count query - avoid unnecessary JOINs when possible
        if (!empty($data['search'])) {
            // Only use JOINs when search is applied
            $this->db->from('tblresiambilbarang t');
            $this->db->join('tblprintresi t2', 't2.id_printresi = t.id_resi', 'inner');
            $this->db->join('tblpegawai t3', 't3.kode_pegawai = t.yangambil_pegawai', 'left');
            $this->db->join('tbluser t4', 't4.id_user = t.admin_pegawai', 'left');

            $x = 0;
            $this->db->group_start();
            foreach ($data['valid_columns'] as $sterm) {
                if (empty($sterm)) continue;

                if ($x == 0) {
                    $this->db->like($sterm, $data['search']);
                } else {
                    $this->db->or_like($sterm, $data['search']);
                }
                $x++;
            }
            $this->db->group_end();

            return $this->db->count_all_results();
        } else {
            // When no search, simply count all records from main table
            return $this->db->count_all('tblresiambilbarang');
        }
    }

    function destroy_picker($id_namaambilbarang)
    {
        $this->db->delete('tblnamaambilbarang', ['id_namaambilbarang' => $id_namaambilbarang]);

        $receipt['affected_rows'] = $this->db->affected_rows();

        return $receipt;
    }

    function get_total_scan_user($id_user)
    {
        // Optimized query dengan prepared statement dan index
        $query = $this->db->query("
            SELECT COUNT(1) as total_scan 
            FROM tblresiambilbarang 
            WHERE DATE(tanggal_resiambilbarang) = CURDATE()
            AND admin_pegawai = ?
        ", [$id_user]);
        
        return $query;
    }

    function get_total_scan_preorder_user($id_user)
    {
        // Optimized query dengan prepared statement dan index
        $query = $this->db->query("
            SELECT COUNT(1) as total_scan 
            FROM tblresiambilbarang 
            WHERE DATE(tanggal_resiambilbarang) = CURDATE()
            AND admin_pegawai = ?
            AND is_preorder = 1
        ", [$id_user]);
        
        return $query;
    }

    /**
     * Log KPI transaksi secara asynchronous (non-blocking)
     */
    private function log_kpi_transaksi_async($user_id, $status_performa_id = null, $id_resi = null) {
        // Log KPI langsung tanpa queue untuk menghindari duplikasi
        // PENTING: JANGAN update tblstatusperforma di sini karena itu adalah status LOGIN (untuk PACKER)
        // Status picker disimpan langsung ke tblkpi saja
        if ($status_performa_id) {
            $this->log_kpi_transaksi_with_status($user_id, 'PICKER', $status_performa_id, 1, $id_resi);
        } else {
            $this->log_kpi_transaksi($user_id, 'PICKER');
        }
        
        return true;
    }
    
    /**
     * Process KPI queue in background (optimized batch processing)
     */
    public function process_kpi_queue() {
        if (!isset($_SESSION['kpi_queue']) || empty($_SESSION['kpi_queue'])) {
            return;
        }
        
        $queue = $_SESSION['kpi_queue'];
        $_SESSION['kpi_queue'] = []; // Clear queue
        
        // Group by user and status for batch processing
        $grouped_queue = [];
        foreach ($queue as $kpi_data) {
            $key = $kpi_data['user_id'] . '_' . ($kpi_data['status_performa_id'] ?? 'default');
            if (!isset($grouped_queue[$key])) {
                $grouped_queue[$key] = [
                    'user_id' => $kpi_data['user_id'],
                    'status_performa_id' => $kpi_data['status_performa_id'],
                    'tipe_transaksi' => $kpi_data['tipe_transaksi'],
                    'count' => 0
                ];
            }
            $grouped_queue[$key]['count']++;
        }
        
        // Process grouped queue
        foreach ($grouped_queue as $group) {
            try {
                if ($group['status_performa_id']) {
                    // Call once with total count for batch processing
                    $this->log_kpi_transaksi_with_status($group['user_id'], $group['tipe_transaksi'], $group['status_performa_id'], $group['count']);
                } else {
                    $this->log_kpi_transaksi_batch($group['user_id'], $group['tipe_transaksi'], $group['count']);
                }
            } catch (Exception $e) {
                log_message('error', 'Error processing KPI queue: ' . $e->getMessage());
            }
        }
    }

    /**
     * Log transaksi picking ke tblkpi untuk KPI tracking (optimized)
     */
    private function log_kpi_transaksi($user_id, $tipe_transaksi) {
        try {
            $tanggal = date('Y-m-d');
            
            // Ambil id_statusperforma dari log status performa user hari ini (optimized query)
            $status_log = $this->db
                ->select('id_statusperforma')
                ->get_where('tblstatusperforma', [
                    'id_user' => $user_id,
                    'tanggal' => $tanggal,
                    'isactive' => 1
                ])
                ->row();
            
            if (!$status_log) {
                // Jika tidak ada log status performa, skip (tidak log warning untuk performa)
                return false;
            }
            
            // Cek apakah sudah ada log transaksi untuk kombinasi ini
            $existing_log = $this->db
                ->get_where('tblkpi', [
                    'id_user' => $user_id,
                    'id_statusperforma' => $status_log->id_statusperforma,
                    'tanggal' => $tanggal,
                    'tipe_transaksi' => $tipe_transaksi
                ])
                ->row();
            
            if ($existing_log) {
                // Update: increment jumlah_resi, waktu created TETAP (scan pertama kali)
                $this->db->where('id_log', $existing_log->id_log);
                $this->db->set('jumlah_resi', 'jumlah_resi + 1', FALSE);
                $this->db->set('updated', date('Y-m-d H:i:s'));
                $this->db->set('updatedby', $user_id);
                $this->db->update('tblkpi');
            } else {
                // Insert: log transaksi baru (scan pertama kali untuk kombinasi ini)
                $this->db->insert('tblkpi', [
                    'id_user' => $user_id,
                    'id_statusperforma' => $status_log->id_statusperforma,
                    'tanggal' => $tanggal,
                    'tipe_transaksi' => $tipe_transaksi,
                    'jumlah_resi' => 1,
                    'createdby' => $user_id,
                    'created' => date('Y-m-d H:i:s')
                ]);
            }
            
            return true;
        } catch (Exception $e) {
            log_message('error', 'Error in log_kpi_transaksi: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Log transaksi picking ke tblkpi dengan status performa yang dipilih (optimized)
     */
    private function log_kpi_transaksi_with_status($user_id, $tipe_transaksi, $status_performa_id, $count = 1, $id_resi = null) {
        try {
            $tanggal = date('Y-m-d');
            
            log_message('debug', 'Logging KPI: user_id=' . $user_id . ', status_performa_id=' . $status_performa_id . ', tipe=' . $tipe_transaksi . ', tanggal=' . $tanggal . ', count=' . $count . ', id_resi=' . $id_resi);
            
            // Cek apakah sudah ada log transaksi untuk kombinasi ini
            $existing_log = $this->db
                ->get_where('tblkpi', [
                    'id_user' => $user_id,
                    'id_statusperforma' => $status_performa_id,
                    'tanggal' => $tanggal,
                    'tipe_transaksi' => $tipe_transaksi
                ])
                ->row();
            
            if ($existing_log) {
                // Update: increment jumlah_resi, waktu created TETAP (scan pertama kali)
                $this->db->where('id_log', $existing_log->id_log);
                $this->db->set('jumlah_resi', 'jumlah_resi + ' . $count, FALSE);
                $this->db->set('updated', date('Y-m-d H:i:s'));
                $this->db->set('updatedby', $user_id);
                $this->db->update('tblkpi');
                log_message('debug', 'KPI updated: affected_rows=' . $this->db->affected_rows());
            } else {
                // Insert: log transaksi baru (scan pertama kali untuk kombinasi ini)
                $this->db->insert('tblkpi', [
                    'id_user' => $user_id,
                    'id_statusperforma' => $status_performa_id,
                    'tanggal' => $tanggal,
                    'tipe_transaksi' => $tipe_transaksi,
                    'jumlah_resi' => $count,
                    'createdby' => $user_id,
                    'created' => date('Y-m-d H:i:s')
                ]);
                log_message('debug', 'KPI inserted: affected_rows=' . $this->db->affected_rows());
            }
            return true;
        } catch (Exception $e) {
            // Log error tapi jangan stop proses
            log_message('error', 'Error log_kpi_transaksi_with_status: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Log KPI transaksi dengan batch processing (optimized)
     */
    private function log_kpi_transaksi_batch($user_id, $tipe_transaksi, $count) {
        try {
            $tanggal = date('Y-m-d');
            
            // Ambil id_statusperforma dari log status performa user hari ini
            $status_log = $this->db
                ->select('id_statusperforma')
                ->get_where('tblstatusperforma', [
                    'id_user' => $user_id,
                    'tanggal' => $tanggal,
                    'isactive' => 1
                ])
                ->row();
            
            if (!$status_log) {
                return false;
            }
            
            // Gunakan INSERT ... ON DUPLICATE KEY UPDATE dengan batch count
            $this->db->query("
                INSERT INTO tblkpi (id_user, id_statusperforma, tanggal, tipe_transaksi, jumlah_resi, createdby, created)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                jumlah_resi = jumlah_resi + ?,
                updated = ?,
                updatedby = ?
            ", [
                $user_id, 
                $status_log->id_statusperforma, 
                $tanggal, 
                $tipe_transaksi, 
                $count,
                $user_id, 
                date('Y-m-d H:i:s'),
                $count,
                date('Y-m-d H:i:s'),
                $user_id
            ]);
            
            return true;
        } catch (Exception $e) {
            log_message('error', 'Error in log_kpi_transaksi_batch: ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Log KPI transaksi dengan status performa dan batch processing (optimized)
     */
    private function log_kpi_transaksi_with_status_batch($user_id, $tipe_transaksi, $status_performa_id, $count) {
        try {
            $tanggal = date('Y-m-d');
            
            // Gunakan INSERT ... ON DUPLICATE KEY UPDATE dengan batch count
            $this->db->query("
                INSERT INTO tblkpi (id_user, id_statusperforma, tanggal, tipe_transaksi, jumlah_resi, createdby, created)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                jumlah_resi = jumlah_resi + ?,
                updated = ?,
                updatedby = ?
            ", [
                $user_id, 
                $status_performa_id, 
                $tanggal, 
                $tipe_transaksi, 
                $count,
                $user_id, 
                date('Y-m-d H:i:s'),
                $count,
                date('Y-m-d H:i:s'),
                $user_id
            ]);
            
            return true;
        } catch (Exception $e) {
            log_message('error', 'Error in log_kpi_transaksi_with_status_batch: ' . $e->getMessage());
            return false;
        }
    }
}
