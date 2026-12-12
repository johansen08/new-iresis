<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM CS > Scan Resi Kurangan (docs/SCAN_RESI_KURANGAN.md).
 *
 * Satu scan = satu baris tblresi_kurangan. Resi yang sama tidak boleh tercatat
 * dua kali selama masih aktif: kolom noresi_aktif (UNIQUE) berisi resi saat baris
 * aktif dan NULL saat dihapus (soft-delete), jadi MySQL sendiri yang menolak
 * duplikat -- scan beruntun tidak bisa menembus pengecekan SELECT-lalu-INSERT.
 * Tidak ada DELETE; hapus = is_deleted 1 + noresi_aktif NULL, resi boleh discan lagi.
 */
class Scan_resi_kurangan_fcd extends CI_Model
{
    const TABEL = 'tblresi_kurangan';

    const KODE_OK     = 'ok';
    const KODE_DOUBLE = 'double';
    const KODE_KOSONG = 'kosong';
    const KODE_GAGAL  = 'gagal';
    const KODE_PILIH  = 'pilih';   // resi kombinasi (>1 SKU): user harus memilih SKU yang kurang

    const MAKS_PANJANG = 100;

    /** Pemisah kalau satu resi kombinasi punya lebih dari 1 SKU kurang (kolom sku). */
    const PEMISAH_SKU = ', ';

    /** Buang spasi, CR/LF sisa scanner, dan karakter zero-width. */
    public static function bersihkan($mentah)
    {
        return (string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', (string) $mentah);
    }

    /** "12 - Budi Santoso" -> ['absen' => '12', 'nama' => 'Budi Santoso'] (pola sama dengan Cs_new). */
    public static function pecah_nama_user($nama_lengkap)
    {
        $absen = '-';
        $nama  = '-';
        foreach (explode('-', (string) $nama_lengkap) as $potong) {
            $potong = trim($potong);
            if ($potong === '') {
                continue;
            }
            if (ctype_digit($potong)) {
                if ($absen === '-') {
                    $absen = $potong;
                }
            } elseif ($nama === '-') {
                $nama = $potong;
            }
        }
        return ['nama' => $nama, 'absen' => $absen];
    }

    /** Label "NO.ABSEN - NAMA" (kapital), sama dengan kolom Input Manajemen Komplain CS New. */
    public static function label_penginput($absen, $nama)
    {
        $absen = (string) $absen;
        return ($absen !== '' && $absen !== '-' ? $absen . ' - ' : '') . mb_strtoupper((string) $nama);
    }

    /**
     * Jalankan satu tulisan DB tanpa melempar. PHP 7.4 mengembalikan FALSE sedangkan
     * PHP 8.1+ melempar mysqli_sql_exception (mis. duplikat UNIQUE) dan CI mencetak
     * halaman error HTML yang merusak JSON; keduanya diseragamkan jadi [ok, kode, pesan].
     *
     * @return array [bool $ok, int $kode_galat, string $pesan_galat]
     */
    private function tulis(callable $fn)
    {
        $debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $kode = 0;
        $pesan = '';
        try {
            $fn();
            $galat = $this->db->error();
            $kode  = (int) $galat['code'];
            $pesan = (string) $galat['message'];
        } catch (Throwable $e) {
            $kode  = (int) $e->getCode();
            $pesan = $e->getMessage();
        }
        $this->db->db_debug = $debug;

        return [$kode === 0, $kode, $pesan];
    }


    /**
     * SKU pada satu resi, digabung per SKU (resi satuan/spesial = 1 SKU, kombinasi = lebih dari 1).
     * Resi yang tidak ada di data live dicari ke arsip (pastikan_resi_live) sekali lagi.
     *
     * @return array daftar objek {sku}; kosong kalau resi tidak ditemukan
     */
    public function cari_sku_resi($noresi)
    {
        for ($coba = 0; $coba < 2; $coba++) {
            $pr = $this->db->select('id_printresi')->get_where('tblprintresi', ['noresi' => $noresi])->row();
            if ($pr) {
                return $this->db->query(
                    "SELECT d.sku, SUM(d.jumlah) AS jumlah, MIN(d.no_rak) AS no_rak
                     FROM tbldetailprintresi d
                     WHERE d.id_resi = ? GROUP BY d.sku ORDER BY MIN(d.id_detail_resi)",
                    [(int) $pr->id_printresi]
                )->result();
            }
            if ($coba === 0 && function_exists('pastikan_resi_live')) {
                pastikan_resi_live($noresi);   // resi lama bisa sudah di arsip
            }
        }
        return [];
    }

    /**
     * Cocokkan SKU pilihan user dengan SKU resi, buang duplikat, gabung dengan PEMISAH_SKU.
     * @return array ['sku' => string|null (null kalau tidak ada pilihan), 'salah' => SKU yang tidak ada di resi atau null]
     */
    private function _gabung_sku(array $daftar_sku, array $pilihan)
    {
        $tersimpan = [];
        foreach ($pilihan as $x) {
            $x = trim((string) $x);
            if ($x === '') {
                continue;
            }
            $d = self::temukan_sku($daftar_sku, $x);
            if (!$d) {
                return ['sku' => null, 'salah' => $x];
            }
            if (!in_array($d->sku, $tersimpan, true)) {
                $tersimpan[] = $d->sku;
            }
        }
        return ['sku' => $tersimpan ? implode(self::PEMISAH_SKU, $tersimpan) : null, 'salah' => null];
    }

    /** SKU kurang yang tersimpan di satu baris (teks dipisah koma -> array). */
    public static function pecah_sku($teks)
    {
        return preg_split('/\s*,\s*/', (string) $teks, -1, PREG_SPLIT_NO_EMPTY);
    }

    /** Cari satu SKU (tanpa membedakan huruf besar/kecil) di hasil cari_sku_resi(). */
    private static function temukan_sku(array $daftar, $sku)
    {
        foreach ($daftar as $d) {
            if (strcasecmp((string) $d->sku, (string) $sku) === 0) {
                return $d;
            }
        }
        return null;
    }

    /**
     * Simpan satu resi. Resi satuan/spesial (1 SKU) otomatis menyimpan SKU kurangnya; resi kombinasi (>1 SKU)
     * dijawab kode 'pilih' + daftar SKU, lalu dipanggil lagi dengan $sku_pilihan untuk menyimpan.
     *
     * @return array ['kode', 'message', 'noresi', 'id', 'scan_at', 'scan_by', 'sku', 'opsi']
     */
    public function tambah($input, $id_user, $nama_user, $sku_pilihan = '')
    {
        $noresi = self::bersihkan($input);
        $hasil  = ['kode' => '', 'message' => '', 'noresi' => $noresi, 'id' => null, 'scan_at' => null, 'scan_by' => null, 'sku' => null];

        if ($noresi === '') {
            $hasil['kode']    = self::KODE_KOSONG;
            $hasil['message'] = 'Nomor resi kosong.';
            return $hasil;
        }
        if (mb_strlen($noresi) > self::MAKS_PANJANG) {
            $hasil['kode']    = self::KODE_GAGAL;
            $hasil['message'] = 'Nomor resi terlalu panjang (maks. ' . self::MAKS_PANJANG . ' karakter). Pastikan yang discan barcode resi.';
            return $hasil;
        }

        // Sudah tercatat -> langsung double, jangan minta user memilih SKU dulu. (UNIQUE di bawah tetap penjaga akhir.)
        $ada = $this->db->get_where(self::TABEL, ['noresi_aktif' => $noresi, 'is_deleted' => 0])->row();
        if ($ada) {
            return $this->_hasil_double($hasil, $ada);
        }

        // $sku_pilihan: satu SKU (teks) atau beberapa SKU (array) kalau lebih dari 1 SKU kurang
        $pilihan_list = [];
        foreach ((array) $sku_pilihan as $x) {
            $x = trim((string) $x);
            if ($x !== '') {
                $pilihan_list[] = $x;
            }
        }
        $daftar_sku = $this->cari_sku_resi($noresi);
        $sku = null;
        if ($pilihan_list) {
            $g = $this->_gabung_sku($daftar_sku, $pilihan_list);
            if ($g['salah'] !== null) {
                $hasil['kode']    = self::KODE_GAGAL;
                $hasil['message'] = 'SKU ' . $g['salah'] . ' tidak ada di resi ' . $noresi . '. Scan ulang resinya.';
                return $hasil;
            }
            $sku = $g['sku'];
        } elseif (count($daftar_sku) === 1) {
            $sku = $daftar_sku[0]->sku;
        } elseif (count($daftar_sku) > 1) {
            $hasil['kode']    = self::KODE_PILIH;
            $hasil['message'] = 'Resi kombinasi (' . count($daftar_sku) . ' SKU). Klik SKU yang kurang (bisa lebih dari satu).';
            $hasil['opsi']    = array_map(function ($d) {
                return ['sku' => $d->sku];
            }, $daftar_sku);
            return $hasil;
        }

        $p   = self::pecah_nama_user($nama_user);
        $now = date('Y-m-d H:i:s');

        list($ok, $kode_galat, $pesan_galat) = $this->tulis(function () use ($noresi, $now, $id_user, $p, $sku) {
            $this->db->insert(self::TABEL, [
                'noresi'         => $noresi,
                'noresi_aktif'   => $noresi,
                'scan_at'        => $now,
                'scan_by'        => (int) $id_user,
                'no_absen_input' => $p['absen'],
                'nama_penginput' => $p['nama'],
                'sku'            => $sku,
            ]);
        });
        $id = $ok ? (int) $this->db->insert_id() : 0;

        if ($ok) {
            $hasil['kode']    = self::KODE_OK;
            $hasil['message'] = 'Resi ' . $noresi . ' berhasil ditambahkan sebagai resi kurangan'
                . ($sku !== null ? ' (SKU kurang: ' . $sku . ').' : ' (resi tidak ditemukan di data, tersimpan tanpa SKU).');
            $hasil['sku']     = $sku;
            $hasil['id']      = $id;
            $hasil['scan_at'] = $now;
            $hasil['scan_by'] = self::label_penginput($p['absen'], $p['nama']);
            return $hasil;
        }

        if ($kode_galat === 1062) {
            $ada = $this->db->get_where(self::TABEL, ['noresi_aktif' => $noresi, 'is_deleted' => 0])->row();
            return $this->_hasil_double($hasil, $ada ?: null);
        }

        log_message('error', 'Scan_resi_kurangan_fcd::tambah gagal: ' . $kode_galat . ' ' . $pesan_galat);
        $hasil['kode']    = self::KODE_GAGAL;
        $hasil['message'] = 'Gagal menyimpan resi ' . $noresi . '. Scan ulang, atau laporkan ke IT kalau terus berulang.';
        return $hasil;
    }

    /** Isi $hasil sebagai "double" dari baris yang sudah tercatat (boleh NULL kalau barisnya baru saja dihapus). */
    private function _hasil_double(array $hasil, $ada)
    {
        $hasil['kode']    = self::KODE_DOUBLE;
        $hasil['message'] = 'Resi ' . $hasil['noresi'] . ' sudah tercatat sebagai resi kurangan' . ($ada
            ? ' (discan ' . date('d/m/Y H:i:s', strtotime($ada->scan_at)) . ' oleh ' . self::label_penginput($ada->no_absen_input, $ada->nama_penginput) . ').'
            : '.');
        if ($ada) {
            $hasil['id']      = (int) $ada->id_kurangan;
            $hasil['scan_at'] = $ada->scan_at;
            $hasil['scan_by'] = self::label_penginput($ada->no_absen_input, $ada->nama_penginput);
            $hasil['sku']     = $ada->sku;
        }
        return $hasil;
    }

    /** Ganti nomor resi satu baris (untuk salah scan). @return array ['ok' => bool, 'message' => string] */
    public function ubah($id, $input, $id_user, $sku_pilihan = null)
    {
        $noresi = self::bersihkan($input);
        if ($noresi === '') {
            return ['ok' => FALSE, 'message' => 'Nomor resi tidak boleh kosong.'];
        }
        if (mb_strlen($noresi) > self::MAKS_PANJANG) {
            return ['ok' => FALSE, 'message' => 'Nomor resi terlalu panjang (maks. ' . self::MAKS_PANJANG . ' karakter).'];
        }

        $baris = $this->db->get_where(self::TABEL, ['id_kurangan' => (int) $id, 'is_deleted' => 0])->row();
        if (!$baris) {
            return ['ok' => FALSE, 'message' => 'Data tidak ditemukan atau sudah dihapus.'];
        }

        // SKU kurang: dipilih user lewat modal (array, boleh kosong) atau, kalau tidak dikirim,
        // dihitung ulang saat resi diganti (1 SKU otomatis; kombinasi/tidak ditemukan dikosongkan).
        $daftar_sku = $this->cari_sku_resi($noresi);
        if ($sku_pilihan !== null) {
            $g = $this->_gabung_sku($daftar_sku, (array) $sku_pilihan);
            if ($g['salah'] !== null) {
                return ['ok' => FALSE, 'message' => 'SKU ' . $g['salah'] . ' tidak ada di resi ' . $noresi . '.'];
            }
            $sku = $g['sku'];
        } elseif ($baris->noresi === $noresi) {
            return ['ok' => TRUE, 'message' => 'Tidak ada perubahan.'];
        } else {
            $sku = count($daftar_sku) === 1 ? $daftar_sku[0]->sku : null;
        }
        if ($baris->noresi === $noresi && (string) $baris->sku === (string) $sku) {
            return ['ok' => TRUE, 'message' => 'Tidak ada perubahan.'];
        }

        list($ok, $kode_galat, $pesan_galat) = $this->tulis(function () use ($id, $noresi, $id_user, $sku) {
            $this->db->where(['id_kurangan' => (int) $id, 'is_deleted' => 0])->update(self::TABEL, [
                'noresi'       => $noresi,
                'noresi_aktif' => $noresi,
                'sku'          => $sku,
                'updated_at'   => date('Y-m-d H:i:s'),
                'updated_by'   => (int) $id_user,
            ]);
        });

        if ($kode_galat === 1062) {
            return ['ok' => FALSE, 'message' => 'Resi ' . $noresi . ' sudah tercatat sebagai resi kurangan.'];
        }
        if (!$ok) {
            log_message('error', 'Scan_resi_kurangan_fcd::ubah gagal: ' . $kode_galat . ' ' . $pesan_galat);
            return ['ok' => FALSE, 'message' => 'Gagal menyimpan perubahan.'];
        }
        if ($baris->noresi === $noresi) {
            return ['ok' => TRUE, 'message' => 'SKU kurang resi ' . $noresi . ' diperbarui' . ($sku !== null ? ': ' . $sku : ' (dikosongkan)') . '.'];
        }
        return ['ok' => TRUE, 'message' => 'Resi ' . $baris->noresi . ' diubah menjadi ' . $noresi . '.'];
    }

    /**
     * Lengkapi SKU resi kurangan lama (dicatat sebelum kolom sku ada): resi satuan/spesial (tepat 1 SKU)
     * diisi SKU-nya; resi kombinasi (>1 SKU) dan resi yang tidak ditemukan dibiarkan kosong.
     * Hanya mengisi baris yang sku-nya masih NULL, jadi aman dijalankan berulang. Tidak ada DELETE.
     *
     * @return array ['dicek' => int, 'diisi' => int, 'kombinasi' => int, 'tidak_ditemukan' => int]
     */
    public function lengkapi_sku_lama()
    {
        $hasil = ['dicek' => 0, 'diisi' => 0, 'kombinasi' => 0, 'tidak_ditemukan' => 0];
        $baris = $this->db->select('id_kurangan, noresi')->where('is_deleted', 0)->where('sku IS NULL', null, false)
            ->get(self::TABEL)->result();
        foreach ($baris as $b) {
            $hasil['dicek']++;
            $daftar = $this->cari_sku_resi($b->noresi);
            if (count($daftar) === 1) {
                $this->db->where(['id_kurangan' => (int) $b->id_kurangan, 'is_deleted' => 0, 'sku' => null])
                    ->update(self::TABEL, ['sku' => $daftar[0]->sku]);
                $hasil['diisi']++;
            } elseif (count($daftar) > 1) {
                $hasil['kombinasi']++;
            } else {
                $hasil['tidak_ditemukan']++;
            }
        }
        return $hasil;
    }

    /** Soft-delete: baris tetap ada, resinya bebas discan lagi. @return array ['ok', 'message'] */
    public function hapus($id, $id_user)
    {
        $baris = $this->db->get_where(self::TABEL, ['id_kurangan' => (int) $id, 'is_deleted' => 0])->row();
        if (!$baris) {
            return ['ok' => FALSE, 'message' => 'Data tidak ditemukan atau sudah dihapus.'];
        }

        $this->db->where(['id_kurangan' => (int) $id, 'is_deleted' => 0])->update(self::TABEL, [
            'is_deleted'   => 1,
            'noresi_aktif' => NULL,
            'deleted_at'   => date('Y-m-d H:i:s'),
            'deleted_by'   => (int) $id_user,
        ]);
        if ($this->db->affected_rows() < 1) {
            return ['ok' => FALSE, 'message' => 'Gagal menghapus data.'];
        }
        return ['ok' => TRUE, 'message' => 'Resi ' . $baris->noresi . ' dihapus dari daftar resi kurangan.'];
    }

    /**
     * Data DataTables server-side. Kolom: 0 resi, 1 SKU, 2 waktu scan, 3 scan by.
     * @return array ['total', 'terfilter', 'baris' => [object...], 'hari_ini']
     */
    public function daftar($cari, $kolom_urut, $arah, $mulai, $panjang, $periode = '')
    {
        // Total = jumlah resi pada periode terpilih (tanpa pencarian); kosong = semua tanggal
        $this->_filter('', $periode);
        $total = (int) $this->db->count_all_results(self::TABEL . ' k');

        $this->_filter($cari, $periode);
        $terfilter = (int) $this->db->count_all_results(self::TABEL . ' k');

        $urut = [0 => 'k.noresi', 1 => 'k.sku', 2 => 'k.scan_at', 3 => 'k.nama_penginput'];
        $kolom = isset($urut[$kolom_urut]) ? $urut[$kolom_urut] : 'k.scan_at';
        $arah  = strtolower($arah) === 'asc' ? 'ASC' : 'DESC';

        $this->_filter($cari, $periode);
        $this->db->order_by($kolom, $arah)->order_by('k.id_kurangan', $arah);
        if ($panjang > 0) {
            $this->db->limit($panjang, max(0, $mulai));
        }
        $baris = $this->db->get(self::TABEL . ' k')->result();

        $hari_ini = (int) $this->db->where('is_deleted', 0)->where('scan_at >=', date('Y-m-d 00:00:00'))->count_all_results(self::TABEL);

        return ['total' => $total, 'terfilter' => $terfilter, 'baris' => $baris, 'hari_ini' => $hari_ini];
    }

    /** Semua baris aktif sesuai pencarian (terbaru dulu) untuk export; dibatasi supaya memori aman. */
    public function untuk_export($cari, $batas = 50000, $periode = '')
    {
        $this->_filter($cari, $periode);
        $this->db->order_by('k.scan_at', 'DESC')->order_by('k.id_kurangan', 'DESC')->limit((int) $batas);

        return $this->db->get(self::TABEL . ' k')->result();
    }

    /**
     * "YYYY-MM-DD - YYYY-MM-DD" -> ['dari' => 'YYYY-MM-DD', 'sampai' => 'YYYY-MM-DD'], atau NULL kalau kosong/tidak valid.
     * Tanggal yang terbalik ditukar; tanggal yang tidak ada di kalender (mis. 2026-02-31) ditolak.
     */
    public static function parse_periode($teks)
    {
        $bagian = explode(' - ', trim((string) $teks));
        if (count($bagian) !== 2) {
            return NULL;
        }
        $hasil = [];
        foreach ($bagian as $b) {
            $b = trim($b);
            $d = DateTime::createFromFormat('Y-m-d', $b);
            if (!$d || $d->format('Y-m-d') !== $b) {
                return NULL;
            }
            $hasil[] = $b;
        }
        if ($hasil[0] > $hasil[1]) {
            $hasil = [$hasil[1], $hasil[0]];
        }
        return ['dari' => $hasil[0], 'sampai' => $hasil[1]];
    }

    private function _filter($cari, $periode = '')
    {
        $this->db->where('k.is_deleted', 0);
        $p = self::parse_periode($periode);
        if ($p) {
            // Rentang setengah terbuka supaya index (is_deleted, scan_at) terpakai dan detik 23:59:59 ikut masuk
            $this->db->where('k.scan_at >=', $p['dari'] . ' 00:00:00');
            $this->db->where('k.scan_at <', date('Y-m-d', strtotime($p['sampai'] . ' +1 day')) . ' 00:00:00');
        }
        $cari = trim((string) $cari);
        if ($cari !== '') {
            $this->db->group_start()
                ->like('k.noresi', $cari)
                ->or_like('k.sku', $cari)
                ->or_like('k.nama_penginput', $cari)
                ->or_like('k.no_absen_input', $cari)
                ->group_end();
        }
    }
}
