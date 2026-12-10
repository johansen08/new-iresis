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

    const MAKS_PANJANG = 100;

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

    /** Simpan satu resi. @return array ['kode', 'message', 'noresi', 'id', 'scan_at', 'scan_by'] */
    public function tambah($input, $id_user, $nama_user)
    {
        $noresi = self::bersihkan($input);
        $hasil  = ['kode' => '', 'message' => '', 'noresi' => $noresi, 'id' => null, 'scan_at' => null, 'scan_by' => null];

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

        $p   = self::pecah_nama_user($nama_user);
        $now = date('Y-m-d H:i:s');

        list($ok, $kode_galat, $pesan_galat) = $this->tulis(function () use ($noresi, $now, $id_user, $p) {
            $this->db->insert(self::TABEL, [
                'noresi'         => $noresi,
                'noresi_aktif'   => $noresi,
                'scan_at'        => $now,
                'scan_by'        => (int) $id_user,
                'no_absen_input' => $p['absen'],
                'nama_penginput' => $p['nama'],
            ]);
        });
        $id = $ok ? (int) $this->db->insert_id() : 0;

        if ($ok) {
            $hasil['kode']    = self::KODE_OK;
            $hasil['message'] = 'Resi ' . $noresi . ' berhasil ditambahkan sebagai resi kurangan.';
            $hasil['id']      = $id;
            $hasil['scan_at'] = $now;
            $hasil['scan_by'] = self::label_penginput($p['absen'], $p['nama']);
            return $hasil;
        }

        if ($kode_galat === 1062) {
            $ada = $this->db->get_where(self::TABEL, ['noresi_aktif' => $noresi, 'is_deleted' => 0])->row();
            $hasil['kode']    = self::KODE_DOUBLE;
            $hasil['message'] = 'Resi ' . $noresi . ' sudah tercatat sebagai resi kurangan' . ($ada
                ? ' (discan ' . date('d/m/Y H:i:s', strtotime($ada->scan_at)) . ' oleh ' . self::label_penginput($ada->no_absen_input, $ada->nama_penginput) . ').'
                : '.');
            if ($ada) {
                $hasil['id']      = (int) $ada->id_kurangan;
                $hasil['scan_at'] = $ada->scan_at;
                $hasil['scan_by'] = self::label_penginput($ada->no_absen_input, $ada->nama_penginput);
            }
            return $hasil;
        }

        log_message('error', 'Scan_resi_kurangan_fcd::tambah gagal: ' . $kode_galat . ' ' . $pesan_galat);
        $hasil['kode']    = self::KODE_GAGAL;
        $hasil['message'] = 'Gagal menyimpan resi ' . $noresi . '. Scan ulang, atau laporkan ke IT kalau terus berulang.';
        return $hasil;
    }

    /** Ganti nomor resi satu baris (untuk salah scan). @return array ['ok' => bool, 'message' => string] */
    public function ubah($id, $input, $id_user)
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
        if ($baris->noresi === $noresi) {
            return ['ok' => TRUE, 'message' => 'Tidak ada perubahan.'];
        }

        list($ok, $kode_galat, $pesan_galat) = $this->tulis(function () use ($id, $noresi, $id_user) {
            $this->db->where(['id_kurangan' => (int) $id, 'is_deleted' => 0])->update(self::TABEL, [
                'noresi'       => $noresi,
                'noresi_aktif' => $noresi,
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
        return ['ok' => TRUE, 'message' => 'Resi ' . $baris->noresi . ' diubah menjadi ' . $noresi . '.'];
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
     * Data DataTables server-side. Kolom: 0 resi, 1 waktu scan, 2 scan by.
     * @return array ['total', 'terfilter', 'baris' => [object...], 'hari_ini']
     */
    public function daftar($cari, $kolom_urut, $arah, $mulai, $panjang, $periode = '')
    {
        // Total = jumlah resi pada periode terpilih (tanpa pencarian); kosong = semua tanggal
        $this->_filter('', $periode);
        $total = (int) $this->db->count_all_results(self::TABEL);

        $this->_filter($cari, $periode);
        $terfilter = (int) $this->db->count_all_results(self::TABEL);

        $urut = [0 => 'noresi', 1 => 'scan_at', 2 => 'nama_penginput'];
        $kolom = isset($urut[$kolom_urut]) ? $urut[$kolom_urut] : 'scan_at';
        $arah  = strtolower($arah) === 'asc' ? 'ASC' : 'DESC';

        $this->_filter($cari, $periode);
        $this->db->order_by($kolom, $arah)->order_by('id_kurangan', $arah);
        if ($panjang > 0) {
            $this->db->limit($panjang, max(0, $mulai));
        }
        $baris = $this->db->get(self::TABEL)->result();

        $hari_ini = (int) $this->db->where('is_deleted', 0)->where('scan_at >=', date('Y-m-d 00:00:00'))->count_all_results(self::TABEL);

        return ['total' => $total, 'terfilter' => $terfilter, 'baris' => $baris, 'hari_ini' => $hari_ini];
    }

    /** Semua baris aktif sesuai pencarian (terbaru dulu) untuk export; dibatasi supaya memori aman. */
    public function untuk_export($cari, $batas = 50000, $periode = '')
    {
        $this->_filter($cari, $periode);
        $this->db->order_by('scan_at', 'DESC')->order_by('id_kurangan', 'DESC')->limit((int) $batas);

        return $this->db->get(self::TABEL)->result();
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
        $this->db->where('is_deleted', 0);
        $p = self::parse_periode($periode);
        if ($p) {
            // Rentang setengah terbuka supaya index (is_deleted, scan_at) terpakai dan detik 23:59:59 ikut masuk
            $this->db->where('scan_at >=', $p['dari'] . ' 00:00:00');
            $this->db->where('scan_at <', date('Y-m-d', strtotime($p['sampai'] . ' +1 day')) . ' 00:00:00');
        }
        $cari = trim((string) $cari);
        if ($cari !== '') {
            $this->db->group_start()
                ->like('noresi', $cari)
                ->or_like('nama_penginput', $cari)
                ->or_like('no_absen_input', $cari)
                ->group_end();
        }
    }
}
