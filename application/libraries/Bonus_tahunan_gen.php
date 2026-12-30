<?php
defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/Xlsx_alir.php';

/**
 * Pembuat "snapshot" laporan Bonus Tahunan picker & packer (dipanggil Cron::bonus_tahunan).
 *
 * BACA-SAJA ke database (SELECT ke prod dan arsip). Hasilnya berkas di
 * application/cache/bonus_tahunan/<tahun>/<putaran>/:
 *   detail_01..12.tsv  satu baris per resi
 *   kesalahan.tsv      satu baris per kesalahan picker / komplain QC
 *   rekap.json         total per orang per bulan
 *   2 berkas Excel     lengkap dan REKAP ONLY
 * Aturan hitung: docs/BONUS_TAHUNAN.md.
 *
 * Kolom TSV: 0 tgl pesan, 1 no pesanan, 2 no resi, 3 sku, 4 jumlah sku, 5 qty,
 * 6 waktu picking, 7 picker, 8 absen, 9 status, 10 waktu packing, 11 packer,
 * 12 absen, 13 status, 14 dihitung picking, 15 dihitung packing.
 * Kolom kesalahan.tsv: 0 tgl pesan, 1 bulan, 2 no resi, 3 no pesanan, 4 sku,
 * 5 jenis (PICKER/PACKER), 6 tipe, 7 nama, 8 absen, 9 tgl lapor, 10 dipotong, 11 alasan.
 */
class Bonus_tahunan_gen
{
    const POTONG = 40000;   // lebar rentang id_resi per query
    const BULAN  = array('JANUARI', 'FEBRUARI', 'MARET', 'APRIL', 'MEI', 'JUNI', 'JULI', 'AGUSTUS', 'SEPTEMBER', 'OKTOBER', 'NOVEMBER', 'DESEMBER (1-25)');
    const SINGKAT = array('JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES');
    const DIKECUALIKAN = '/train|fake|test|dummy|^iresis\s*$|\(ID 134 /i';
    const POIN_KESALAHAN = 50;
    // tbltypemasalah: 5 = Reject Display, 6 = Selisih Paket Cancel -- bukan kesalahan picker.
    const TIPE_TANPA_POIN = '5,6';

    private $db;
    private $tahun;
    private $dari;
    private $sampai;
    private $db_prod;
    private $db_arsip;
    private $lapor;

    private $status = array();
    private $harian = array();
    private $akun = array();      // id_user => nama
    private $pegawai = array();   // kode_pegawai => nama
    private $cache_orang = array();
    private $salah = array('pick' => array(), 'pack' => array());   // NO RESI => daftar kesalahan

    public function __construct($param = array())
    {
    }

    public static function periode($tahun)
    {
        return array($tahun . '-01-01', $tahun . '-12-25');
    }

    /**
     * @param array    $kon   hostname, username, password, db_prod, db_arsip
     * @param string   $dir   folder putaran (sudah ada, kosong)
     * @param callable $lapor function(int $persen, string $tahap)
     */
    public function jalankan($tahun, array $kon, $dir, callable $lapor)
    {
        $this->tahun = (int) $tahun;
        list($this->dari, $this->sampai) = self::periode($this->tahun);
        $this->db_prod  = $kon['db_prod'];
        $this->db_arsip = $kon['db_arsip'];
        $this->lapor    = $lapor;

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->db = new mysqli($kon['hostname'], $kon['username'], $kon['password'], $this->db_prod);
        $this->db->set_charset('utf8mb4');

        $this->lapor(1, 'Membaca daftar pegawai');
        $this->muat_referensi();
        $this->tarik($dir);
        $this->lapor(64, 'Membaca data kesalahan picker dan packer');
        $this->muat_kesalahan();
        $this->db->close();

        $rekap = $this->rapikan($dir);
        file_put_contents($dir . '/rekap.json', json_encode($rekap, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->excel_rekap_saja($rekap, $dir);
        $this->excel_lengkap($rekap, $dir);
        return $rekap;
    }

    private function lapor($persen, $tahap)
    {
        call_user_func($this->lapor, $persen, $tahap);
    }

    private function q($db, $sql)
    {
        $this->db->select_db($db);
        $hasil = $this->db->query($sql, MYSQLI_USE_RESULT);
        while ($r = $hasil->fetch_row()) {
            yield $r;
        }
        $hasil->free();
    }

    private function muat_referensi()
    {
        foreach ($this->q($this->db_prod, 'SELECT id_statusperforma, kode_status FROM tblmasterstatusperforma') as $r) {
            $this->status[$r[0]] = $r[1];
        }
        foreach ($this->q($this->db_prod, 'SELECT id_user, tanggal, MAX(id_statusperforma) FROM tblstatusperforma GROUP BY id_user, tanggal') as $r) {
            if (isset($this->status[$r[2]])) {
                $this->harian[$r[0] . '|' . $r[1]] = $this->status[$r[2]];
            }
        }
        // Nama pegawai yang sudah dihapus dari tblpegawai masih bisa diambil dari tbluser.id_pegawai.
        foreach ($this->q($this->db_prod, 'SELECT id_user, username, id_pegawai, name FROM tbluser ORDER BY id_user') as $r) {
            // "NAMA - JABATAN - NOABSEN" ada di kolom `name`.
            $nama = trim((string) $r[3]) !== '' ? trim($r[3]) : trim((string) $r[1]);
            $this->akun[$r[0]] = $nama;
            if ($r[2] !== null && $r[2] !== '') {
                $this->pegawai[$r[2]] = $nama;
            }
        }
        foreach ($this->q($this->db_prod, 'SELECT kode_pegawai, nama_pegawai FROM tblpegawai') as $r) {
            $this->pegawai[$r[0]] = trim($r[1]);
        }
    }

    /** Arsip dibaca dulu lalu ditimpa prod (arsip bisa tertinggal), dikunci per id laporan. */
    private function muat_kesalahan()
    {
        $dari = "'" . $this->tahun . "-01-01'";
        $pick = array();
        $pack = array();
        foreach (array($this->db_arsip, $this->db_prod) as $db) {
            foreach ($this->q($db, "SELECT m.id_masalahpicker, IFNULL(p.noresi, m.noresi), m.sku, IFNULL(t.type_masalah, m.id_typemasalah), m.created
                    FROM tblmasalahpicker m
                    LEFT JOIN tblprintresi p ON p.id_printresi = m.id_printresi
                    LEFT JOIN " . $this->db_prod . ".tbltypemasalah t ON t.id_typemasalah = m.id_typemasalah
                    WHERE m.created >= $dari AND m.id_typemasalah NOT IN (" . self::TIPE_TANPA_POIN . ')') as $r) {
                $pick[$r[0]] = array(trim((string) $r[1]), (string) $r[2], (string) $r[3], (string) $r[4]);
            }
            $hapus = array();
            foreach ($this->q($db, "SELECT id_complain, TRIM(no_resi), kategori_komplain, created_at, hasil_investigasi, is_deleted
                    FROM tblcs_complain WHERE created_at >= $dari") as $r) {
                // Komplain yang diubah/dihapus di prod harus menimpa salinan arsip yang lama.
                if ($r[4] === 'QC Salah' && (int) $r[5] === 0) {
                    $pack[$r[0]] = array((string) $r[1], '', (string) $r[2], (string) $r[3]);
                } else {
                    unset($pack[$r[0]]);
                }
            }
        }
        foreach (array('pick' => $pick, 'pack' => $pack) as $j => $data) {
            foreach ($data as $v) {
                $this->salah[$j][mb_strtoupper($v[0], 'UTF-8')][] = $v;
            }
        }
    }

    /** @return array [nama kapital, no absen, jabatan, ikut dihitung] */
    private function orang($meja, $id)
    {
        $k = $meja . '|' . $id;
        if (isset($this->cache_orang[$k])) {
            return $this->cache_orang[$k];
        }
        $peta = $meja === 'pick' ? $this->pegawai : $this->akun;
        $nama = isset($peta[$id]) ? $peta[$id] : '(ID ' . $id . ' TIDAK ADA)';
        if (preg_match('/^(.*?)\s*-\s*([A-Z ]+?)\s*-\s*(\d+)$/', $nama, $m)) {
            list(, $nm, $jab, $no) = $m;
        } else {
            list($nm, $jab, $no) = array($nama, '', '');
        }
        $nm = mb_strtoupper(trim($nm), 'UTF-8');
        if ($nm === 'SUPRIYATNA' && $no === '0380') {
            $nm = 'SUPRIATNA';
        }
        return $this->cache_orang[$k] = array($nm, $no, mb_strtoupper($jab, 'UTF-8'), !preg_match(self::DIKECUALIKAN, $nama));
    }

    private static function meja()
    {
        return array(
            'pick' => array('tblresiambilbarang', 'yangambil_pegawai', 'id_resiambilbarang', 'tanggal_resiambilbarang'),
            'pack' => array('tblpacking', 'packer_pegawai', 'id_packing', 'tanggal_packing'),
        );
    }

    /** Scan pertama per resi: id_resi => [id_scan, pelaku, kode status, waktu]. */
    private function scan($db, $meja, $di)
    {
        list($tabel, $kolom, $id, $tgl) = self::meja()[$meja];
        $s = array();
        foreach ($this->q($db, "SELECT id_resi, $kolom, $id, IFNULL(status_performa_id,0), $tgl FROM $tabel WHERE $di") as $r) {
            list($resi, $siapa, $ip, $sp, $waktu) = $r;
            $k = isset($this->status[$sp]) ? $this->status[$sp] : 'KOSONG';
            if ($meja === 'pack' && $k === 'KOSONG' && isset($this->harian[$siapa . '|' . substr($waktu, 0, 10)])) {
                $k = 'PULIH_' . $this->harian[$siapa . '|' . substr($waktu, 0, 10)];
            }
            if (!isset($s[$resi]) || (int) $ip < $s[$resi][0]) {
                $s[$resi] = array((int) $ip, $siapa, $k, $waktu);
            }
        }
        return $s;
    }

    /** Menelusuri satu database per potongan id_resi. */
    private function potong($db, $persen_awal, $persen_akhir, $label)
    {
        $batas = "'" . $this->tahun . "-01-01'";
        $r = null;
        foreach ($this->q($db, "SELECT LEAST((SELECT MIN(id_resi) FROM tblpacking WHERE tanggal_packing >= $batas),
                (SELECT MIN(id_resi) FROM tblresiambilbarang WHERE tanggal_resiambilbarang >= $batas)),
                GREATEST((SELECT MAX(id_resi) FROM tblpacking), (SELECT MAX(id_resi) FROM tblresiambilbarang))") as $x) {
            $r = $x;
        }
        if (!$r || $r[0] === null) {
            return;
        }
        $lo = (int) $r[0];
        $hi = (int) $r[1];
        for ($a = $lo; $a <= $hi; $a += self::POTONG) {
            $w = 'BETWEEN ' . $a . ' AND ' . ($a + self::POTONG - 1);
            $s = array('pick' => $this->scan($db, 'pick', "id_resi $w"), 'pack' => $this->scan($db, 'pack', "id_resi $w"));
            if ($s['pick'] || $s['pack']) {
                $head = array();
                foreach ($this->q($db, "SELECT id_printresi, noresi, IFNULL(tanggal_pesan,'') FROM tblprintresi WHERE id_printresi $w") as $x) {
                    $head[$x[0]] = array(trim($x[1]), $x[2]);
                }
                $det = array();
                foreach ($this->q($db, "SELECT id_resi, no_pesanan, sku, jumlah FROM tbldetailprintresi WHERE id_resi $w") as $x) {
                    $det[$x[0]][] = array($x[1], trim((string) $x[2]), (int) $x[3]);
                }
                yield array($s, $head, $det);
            }
            $this->lapor($persen_awal + (int) (($persen_akhir - $persen_awal) * ($a - $lo) / max(1, $hi - $lo)), $label);
            usleep(100000);   // beri napas ke scan operasional
        }
    }

    private function dalam_periode($t)
    {
        $h = substr($t, 0, 10);
        return $h >= $this->dari && $h <= $this->sampai;
    }

    private static function bersih($s)
    {
        return str_replace(array("\t", "\n", "\r"), ' ', (string) $s);
    }

    /** Menulis satu baris DETAIL (kolom "dihitung" diisi belakangan oleh rapikan()). */
    private function tulis_baris(array $f, $t, $noresi, array $detail, array $scan)
    {
        $sku = array();
        $asli = array();
        $pesanan = array();
        foreach ($detail as $d) {
            $u = mb_strtoupper($d[1], 'UTF-8');
            if (!isset($asli[$u])) {
                $asli[$u] = $d[1];
                $sku[$u] = 0;
            }
            $sku[$u] += $d[2];
            if ($d[0] !== null && $d[0] !== '') {
                $pesanan[$d[0]] = TRUE;
            }
        }
        $pesanan = array_map('strval', array_keys($pesanan));
        sort($pesanan, SORT_STRING);
        $teks = array();
        foreach ($sku as $u => $c) {
            $teks[] = $asli[$u] . ' x' . $c;
        }
        $out = array($t, implode(', ', $pesanan), $noresi, implode(' / ', $teks), count($sku), array_sum($sku));
        foreach (array('pick', 'pack') as $j) {
            if (isset($scan[$j])) {
                list(, $siapa, $k, $waktu) = $scan[$j];
                list($nm, $no) = $this->orang($j, $siapa);
                array_push($out, $waktu, $nm, $no, $this->label($k), $siapa);
            } else {
                array_push($out, '', '', '', 'BELUM SCAN', '');
            }
        }
        $m = (int) substr($t, 5, 2);
        fwrite($f[$m], implode("\t", array_map(array(__CLASS__, 'bersih'), $out)) . "\n");
    }

    private function label($k)
    {
        static $peta = array('NORMAL_PACKER' => 'NORMAL', 'NORMAL_PICKER' => 'NORMAL', '1_SKU_PACKER' => '1 SKU (SPESIAL)',
            '1_SKU_PICKER' => '1 SKU (SPESIAL)', 'QTY_BANYAK' => 'QTY BANYAK', 'KOSONG' => 'TANPA STATUS');
        $pulih = strpos($k, 'PULIH_') === 0;
        if ($pulih) {
            $k = substr($k, 6);
        }
        return (isset($peta[$k]) ? $peta[$k] : $k) . ($pulih ? ' (CATATAN HARIAN)' : '');
    }

    private static function kemas(array $s)
    {
        $out = array();
        foreach (array('pick', 'pack') as $j) {
            $out[] = isset($s[$j]) ? implode("\x1f", $s[$j]) : '';
        }
        return implode("\x1e", $out);
    }

    private static function buka($teks)
    {
        $s = array();
        foreach (explode("\x1e", $teks) as $i => $bagian) {
            if ($bagian !== '') {
                $v = explode("\x1f", $bagian);
                $s[$i ? 'pack' : 'pick'] = array((int) $v[0], $v[1], $v[2], $v[3]);
            }
        }
        return $s;
    }

    /** Menggabungkan scan prod + arsip per no resi ke berkas sementara mentah_MM.tsv. */
    private function tarik($dir)
    {
        $f = array();
        for ($m = 1; $m <= 12; $m++) {
            $f[$m] = fopen(sprintf('%s/mentah_%02d.tsv', $dir, $m), 'wb');
        }

        // Prod: simpan scan-nya saja; diutamakan saat digabung dengan arsip.
        $prod = array();
        foreach ($this->potong($this->db_prod, 2, 18, 'Membaca database utama') as $p) {
            list($s, $head, $det) = $p;
            foreach (array_keys($s['pick'] + $s['pack']) as $i) {
                if (!isset($head[$i]) || !isset($det[$i])) {
                    continue;
                }
                $isi = array();
                foreach (array('pick', 'pack') as $j) {
                    if (isset($s[$j][$i])) {
                        $isi[$j] = $s[$j][$i];
                    }
                }
                $prod[mb_strtoupper($head[$i][0], 'UTF-8')] = array($i, self::kemas($isi));
            }
        }

        $sudah = array();
        $yatim = array('pick' => array(), 'pack' => array());
        $awal = $this->tahun . '-01-01';
        foreach ($this->potong($this->db_arsip, 18, 60, 'Membaca database arsip') as $p) {
            list($s, $head, $det) = $p;
            foreach (array_keys($s['pick'] + $s['pack']) as $i) {
                if (!isset($det[$i])) {
                    continue;
                }
                if (!isset($head[$i])) {   // scan "yatim": header resinya sudah diinput ulang
                    foreach (array('pick', 'pack') as $j) {
                        if (isset($s[$j][$i]) && $s[$j][$i][3] >= $awal) {
                            $yatim[$j][$i] = $s[$j][$i];
                        }
                    }
                    continue;
                }
                list($noresi, $t) = $head[$i];
                $k = mb_strtoupper($noresi, 'UTF-8');
                $gab = array();
                foreach (array('pick', 'pack') as $j) {
                    if (isset($s[$j][$i])) {
                        $gab[$j] = $s[$j][$i];
                    }
                }
                if (isset($prod[$k])) {
                    $gab = array_merge($gab, self::buka($prod[$k][1]));
                    unset($prod[$k]);
                }
                $sudah[$k] = TRUE;
                if ($this->dalam_periode($t)) {
                    $this->tulis_baris($f, $t, $noresi, $det[$i], $gab);
                }
            }
        }

        // Resi yang hanya ada di prod (belum tersinkron ke arsip).
        $this->lapor(62, 'Melengkapi resi yang belum tersinkron');
        $sisa = array();
        foreach ($prod as $v) {
            $sisa[$v[0]] = $v[1];
        }
        unset($prod);
        foreach (array_chunk(array_keys($sisa), 2000) as $ids) {
            $daftar = implode(',', array_map('intval', $ids));
            $det = array();
            foreach ($this->q($this->db_prod, "SELECT id_resi, no_pesanan, sku, jumlah FROM tbldetailprintresi WHERE id_resi IN ($daftar)") as $x) {
                $det[$x[0]][] = array($x[1], trim((string) $x[2]), (int) $x[3]);
            }
            $baris = array();
            foreach ($this->q($this->db_prod, "SELECT id_printresi, noresi, IFNULL(tanggal_pesan,'') FROM tblprintresi WHERE id_printresi IN ($daftar)") as $x) {
                $baris[] = $x;
            }
            foreach ($baris as $x) {
                $n = trim($x[1]);
                $sudah[mb_strtoupper($n, 'UTF-8')] = TRUE;
                if ($this->dalam_periode($x[2])) {
                    $this->tulis_baris($f, $x[2], $n, isset($det[$x[0]]) ? $det[$x[0]] : array(), self::buka($sisa[$x[0]]));
                }
            }
        }

        // Scan yang masih menempel di ID resi lama: lacak lewat nomor pesanan (hanya yang 1:1).
        $this->lapor(64, 'Memulihkan scan resi yang diinput ulang');
        $baru = array();
        foreach ($yatim as $j => $y) {
            if (!$y) {
                continue;
            }
            $tb = self::meja()[$j][0];
            $daftar = implode(',', array_map('intval', array_keys($y)));
            $m = array();
            foreach ($this->q($this->db_arsip, "SELECT DISTINCT y.id_resi, h.noresi, h.tanggal_pesan, h.id_printresi,
                    (SELECT COUNT(*) FROM $tb k WHERE k.id_resi = h.id_printresi)
                    FROM tbldetailprintresi y
                    JOIN tbldetailprintresi d ON d.no_pesanan = y.no_pesanan AND d.id_resi <> y.id_resi
                    JOIN tblprintresi h ON h.id_printresi = d.id_resi
                    WHERE y.id_resi IN ($daftar)") as $x) {
                $m[] = $x;
            }
            $per_scan = array_count_values(array_column($m, 0));
            $per_resi = array();
            foreach ($m as $x) {
                $u = mb_strtoupper($x[1], 'UTF-8');
                $per_resi[$u] = isset($per_resi[$u]) ? $per_resi[$u] + 1 : 1;
            }
            foreach ($m as $x) {
                list($i, $n, $t, $hid, $ns) = $x;
                $u = mb_strtoupper($n, 'UTF-8');
                if ($per_scan[$i] === 1 && $per_resi[$u] === 1 && (int) $ns === 0 && $this->dalam_periode((string) $t)) {
                    if (!isset($baru[$u])) {
                        $baru[$u] = array('n' => $n, 't' => $t, 'id' => (int) $hid, 's' => array());
                    }
                    $baru[$u]['s'][$j] = $y[$i];
                }
            }
        }
        foreach ($baru as $u => $b) {
            if (isset($sudah[$u])) {
                continue;   // digabungkan ke baris yang sudah ada di rapikan()
            }
            $d = array();
            foreach ($this->q($this->db_arsip, 'SELECT no_pesanan, sku, jumlah FROM tbldetailprintresi WHERE id_resi = ' . $b['id']) as $x) {
                $d[] = array($x[0], trim((string) $x[1]), (int) $x[2]);
            }
            $this->tulis_baris($f, $b['t'], $b['n'], $d, $b['s']);
            unset($baru[$u]);
        }
        foreach ($f as $h) {
            fclose($h);
        }

        // Titipkan scan pulihan yang resinya sudah punya baris.
        $titip = array();
        foreach ($baru as $u => $b) {
            if (isset($sudah[$u])) {
                foreach ($b['s'] as $j => $v) {
                    list($nm, $no) = $this->orang($j, $v[1]);
                    $titip[$u][$j] = array($v[3], $nm, $no, $this->label($v[2]), $v[1]);
                }
            }
        }
        file_put_contents($dir . '/titip.json', json_encode($titip));
    }

    /** Mengurutkan per bulan, menetapkan kolom "dihitung", dan menyusun rekap dari isi DETAIL. */
    private function rapikan($dir)
    {
        $titip = json_decode(file_get_contents($dir . '/titip.json'), TRUE);
        $orang = array();
        $jumlah = array();
        $status = array('pick' => array(), 'pack' => array());
        $daftar = array();   // baris kesalahan.tsv
        $sisa = $this->salah;

        for ($m = 1; $m <= 12; $m++) {
            $this->lapor(65 + $m, 'Menghitung rekap ' . self::BULAN[$m - 1]);
            $mentah = sprintf('%s/mentah_%02d.tsv', $dir, $m);
            $baris = file($mentah, FILE_IGNORE_NEW_LINES);
            $kunci = array();
            foreach ($baris as $l) {
                $v = explode("\t", $l, 4);
                $kunci[] = $v[0] . "\t" . $v[2];
            }
            array_multisort($kunci, SORT_ASC, SORT_STRING, $baris);
            unset($kunci);

            $f = fopen(sprintf('%s/detail_%02d.tsv', $dir, $m), 'wb');
            foreach ($baris as $l) {
                // mentah: 0-5 resi, 6-10 picking (+id pelaku), 11-15 packing (+id pelaku)
                $v = explode("\t", $l);
                $p = array('pick' => array_slice($v, 6, 5), 'pack' => array_slice($v, 11, 5));
                $u = mb_strtoupper($v[2], 'UTF-8');
                if (isset($titip[$u])) {
                    foreach ($titip[$u] as $j => $isi) {
                        if ($p[$j][0] === '') {
                            $p[$j] = $isi;
                        }
                    }
                }
                // Resi 1 SKU yang ditandai SPESIAL di picking tidak dihitung di kedua meja.
                $spesial = $v[4] === '1' && strpos($p['pick'][3], '1 SKU (SPESIAL)') === 0;
                $hit = array();
                foreach (array('pick', 'pack') as $j) {
                    $hit[$j] = FALSE;
                    if ($p[$j][0] === '') {
                        continue;
                    }
                    $status[$j][$p[$j][3]] = TRUE;
                    list($nm, $no, $jab, $ikut) = $this->orang($j, $p[$j][4]);
                    if (!$ikut) {
                        continue;
                    }
                    $k = $nm . '|' . $no;
                    if (!isset($orang[$k])) {
                        $orang[$k] = array('nama' => $nm, 'absen' => $no, 'jab' => array(),
                            'pick' => array_fill(0, 12, 0), 'pack' => array_fill(0, 12, 0),
                            'salah_pick' => array_fill(0, 12, 0), 'salah_pack' => array_fill(0, 12, 0));
                    }
                    if ($jab !== '') {
                        $orang[$k]['jab'][$jab] = TRUE;
                    }
                    if (!$spesial) {
                        $hit[$j] = TRUE;
                        $orang[$k][$j][$m - 1]++;
                    }
                }
                // Kesalahan hanya memotong bila resinya dihitung di meja yang bersangkutan.
                foreach (array('pick', 'pack') as $j) {
                    if (empty($this->salah[$j][$u])) {
                        continue;
                    }
                    unset($sisa[$j][$u]);
                    $scan = $p[$j][0] !== '';
                    list($nm, $no, , $ikut) = $scan ? $this->orang($j, $p[$j][4]) : array('', '', '', FALSE);
                    $alasan = !$scan ? 'Resi tidak punya scan di meja ini'
                        : (!$ikut ? 'Akun tidak ikut dihitung' : ($spesial ? 'Resi 1 SKU spesial tidak dihitung' : ''));
                    foreach ($this->salah[$j][$u] as $e) {
                        if ($hit[$j]) {
                            $orang[$nm . '|' . $no]['salah_' . $j][$m - 1]++;
                        }
                        $daftar[] = array($v[0], $m, $v[2], $v[1], $e[1] !== '' ? $e[1] : $v[3], $j === 'pick' ? 'PICKER' : 'PACKER',
                            $e[2], $nm, $no, $e[3], $hit[$j] ? 'YA' : 'TIDAK', $alasan);
                    }
                }
                fwrite($f, implode("\t", array_merge(array_slice($v, 0, 6), array_slice($p['pick'], 0, 4), array_slice($p['pack'], 0, 4),
                    array($hit['pick'] ? 'YA' : 'TIDAK', $hit['pack'] ? 'YA' : 'TIDAK'))) . "\n");
            }
            fclose($f);
            $jumlah[] = count($baris);
            unset($baris);
            unlink($mentah);
        }
        unlink($dir . '/titip.json');

        // Kesalahan yang resinya tidak ada di data periode ini tetap didaftar, tanpa memotong.
        foreach ($sisa as $j => $per_resi) {
            foreach ($per_resi as $daftar_e) {
                foreach ($daftar_e as $e) {
                    $daftar[] = array('', '', $e[0], '', $e[1], $j === 'pick' ? 'PICKER' : 'PACKER', $e[2], '', '', $e[3],
                        'TIDAK', 'Resi tidak ada di data periode ini');
                }
            }
        }
        usort($daftar, function ($a, $b) {
            return array($a[0] === '', $a[0], $a[2], $a[5], $a[9]) <=> array($b[0] === '', $b[0], $b[2], $b[5], $b[9]);
        });
        $f = fopen($dir . '/kesalahan.tsv', 'wb');
        $tipe = array();
        foreach ($daftar as $d) {
            $tipe[$d[6]] = TRUE;
            fwrite($f, implode("\t", array_map(array(__CLASS__, 'bersih'), $d)) . "\n");
        }
        fclose($f);
        $tipe = array_keys($tipe);
        sort($tipe);

        $orang = array_values($orang);
        usort($orang, function ($a, $b) {
            return array($a['absen'] === '', (int) $a['absen'], $a['nama']) <=> array($b['absen'] === '', (int) $b['absen'], $b['nama']);
        });
        foreach ($orang as &$o) {
            $j = array_keys($o['jab']);
            sort($j);
            $o['jab'] = implode(' / ', $j);
        }
        unset($o);

        foreach ($status as &$s) {
            $s = array_keys($s);
            sort($s);
        }
        unset($s);

        return array(
            'tahun'         => $this->tahun,
            'dari'          => $this->dari,
            'sampai'        => $this->sampai,
            'dibuat'        => date('Y-m-d H:i:s'),
            'jumlah_detail' => $jumlah,
            'status'        => $status,
            'poin'          => self::POIN_KESALAHAN,
            'jumlah_kesalahan' => count($daftar),
            'tipe_kesalahan'   => $tipe,
            'orang'         => $orang,
        );
    }

    public static function nama_berkas($tahun, $rekap_saja)
    {
        return 'Rekap_Bonus_Picker_Packer_' . $tahun . ($rekap_saja ? ' (REKAP ONLY)' : '') . '.xlsx';
    }

    public static function nama_berkas_bulan($tahun)
    {
        return 'Rekap_Bonus_Picker_Packer_' . $tahun . ' (REKAP + PER BULAN).xlsx';
    }

    /**
     * Berkas ringan berisi REKAP dan REKAP PER BULAN. Dibuat dari rekap.json saat
     * diunduh, jadi tidak perlu Proses Data ulang. Angka per bulan berupa nilai
     * (sheet DETAIL tidak ikut); REKAP dan total tetap berumus.
     */
    public function excel_rekap_bulan(array $rekap, $tujuan)
    {
        $tmp = $tujuan . '.' . uniqid('', TRUE) . '.tmp';
        if (!mkdir($tmp, 0775)) {
            throw new RuntimeException('Tidak bisa membuat folder sementara.');
        }
        $x = new Xlsx_alir();
        $x->mulai($tmp);
        $this->sheet_rekap($x, $rekap, TRUE);
        $this->sheet_bulan($x, $rekap, FALSE);
        $x->simpan($tmp . '/hasil.xlsx');
        // Dua unduhan bersamaan: yang kalah cukup memakai berkas yang sudah jadi.
        if (!@rename($tmp . '/hasil.xlsx', $tujuan)) {
            @unlink($tmp . '/hasil.xlsx');
        }
        @rmdir($tmp);
    }

    public static function keterangan(array $rekap)
    {
        $tgl = function ($s) {
            $b = array('Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember');
            return (int) substr($s, 8, 2) . ' ' . $b[(int) substr($s, 5, 2) - 1] . ' ' . substr($s, 0, 4);
        };
        // Istilah KAPITAL, penjelasan singkat dan formal (maks. 140 karakter) -- tampil di web dan Excel.
        return array(
            array('PERIODE', 'Tanggal pesan ' . $tgl($rekap['dari']) . ' s.d. ' . $tgl($rekap['sampai']) . '. Data ditarik ' . $tgl($rekap['dibuat']) . '.'),
            array('SUMBER DATA', 'Basis data produksi dan arsip.'),
            array('TOTAL PICKING', 'Jumlah resi menurut pegawai pada pemindaian picking.'),
            array('TOTAL PACKING', 'Jumlah resi menurut akun pada pemindaian packing pertama.'),
            array('TOTAL KOTOR', 'Total picking ditambah total packing.'),
            array('SALAH PICKER', 'Laporan tidak, lebih, kurang, atau salah ambil. Reject display dan selisih paket cancel dikecualikan.'),
            array('SALAH PACKER', 'Komplain CS berhasil investigasi QC Salah, dibebankan kepada packer resi tersebut.'),
            array('MINUS POIN', 'Jumlah salah dikali ' . self::POIN_KESALAHAN . '. Satu poin setara satu resi.'),
            array('TOTAL BERSIH', 'Total kotor dikurangi minus poin. Nilai dapat negatif.'),
            array('KETENTUAN POTONGAN', 'Berlaku hanya pada resi yang dihitung. Kesalahan lain tetap dicatat tanpa potongan.'),
            array('BULAN KESALAHAN', 'Mengikuti tanggal pesan resi, bukan tanggal laporan.'),
            array('RESI LEBIH DARI 1 SKU', 'Seluruhnya dihitung.'),
            array('RESI 1 SKU', 'Dihitung, kecuali berstatus 1 SKU (SPESIAL) pada picking: tidak dihitung bagi picker maupun packer.'),
            array('STATUS PACKING KOSONG', 'Diisi dari status harian packer bertanda CATATAN HARIAN. Tidak memengaruhi hitungan.'),
            array('TIDAK DIHITUNG', 'Akun trainee, trainer, fake, testing, IRESIS, dan picker nomor pegawai 134.'),
            array('PENGGABUNGAN NAMA', 'Berdasarkan nama dan nomor absen.'),
            array('CANCEL DAN RETUR', 'Tetap dihitung apabila sudah dipindai.'),
            array('BELUM SCAN', 'Resi belum dipindai pada meja terkait.'),
            array('RUMUS EXCEL', 'REKAP menjumlahkan REKAP PER BULAN, yang mengacu pada sheet DETAIL dan KESALAHAN.'),
        );
    }

    /** Angka satu karyawan setahun, urut sesuai kolom E..O sheet REKAP. */
    private static function ringkas(array $o)
    {
        $p = array_sum($o['pick']);
        $sp = array_sum($o['salah_pick']);
        $k = array_sum($o['pack']);
        $sk = array_sum($o['salah_pack']);
        $mp = $sp * self::POIN_KESALAHAN;
        $mk = $sk * self::POIN_KESALAHAN;
        return array($p, $sp, $mp, $p - $mp, $k, $sk, $mk, $k - $mk, $p + $k, $mp + $mk, $p + $k - $mp - $mk);
    }

    const JUDUL_REKAP = array('TOTAL PICKING', 'SALAH PICKER', 'MINUS POIN PICKER', 'BERSIH PICKING', 'TOTAL PACKING', 'SALAH PACKER',
        'MINUS POIN PACKER', 'BERSIH PACKING', 'TOTAL KOTOR', 'TOTAL MINUS POIN', 'TOTAL BERSIH');

    private function sheet_rekap(Xlsx_alir $x, array $rekap, $berumus)
    {
        $orang = $rekap['orang'];
        $b = 3 + count($orang);
        $x->buka_sheet('REKAP', array(6, 26, 11, 18, 15, 14, 14, 15, 15, 14, 14, 15, 15, 14, 16), 'A3:O' . $b, 'E4', 'BF9000');

        $total = array_fill(0, 11, 0);
        foreach ($orang as $o) {
            foreach (self::ringkas($o) as $i => $v) {
                $total[$i] += $v;
            }
        }
        $sel = array();
        foreach ($total as $i => $v) {
            $c = Xlsx_alir::kolom(5 + $i);
            $sel[] = Xlsx_alir::sel($c . '1', $v, 4, $berumus ? "SUM({$c}4:{$c}$b)" : null);
        }
        $x->baris(1, $sel);
        $this->baris_judul($x, 3, array_merge(array('NO', 'NAMA', 'NO ABSEN', 'JABATAN'), self::JUDUL_REKAP));

        foreach ($orang as $i => $o) {
            $r = $i + 4;
            // REKAP PER BULAN: per bulan 5 kolom (picking, salah picker, packing, salah packer, bersih) mulai E.
            $jumlah = function ($geser) use ($i) {
                $f = array();
                for ($m = 0; $m < 12; $m++) {
                    $f[] = "'REKAP PER BULAN'!" . Xlsx_alir::kolom(5 + 5 * $m + $geser) . ($i + 2);
                }
                return implode('+', $f);
            };
            $poin = self::POIN_KESALAHAN;
            $rumus = !$berumus ? array() : array($jumlah(0), $jumlah(1), "F$r*$poin", "E$r-G$r", $jumlah(2), $jumlah(3), "J$r*$poin",
                "I$r-K$r", "E$r+I$r", "G$r+K$r", "H$r+L$r");
            $sel = $this->sel_orang($r, $i, $o);
            foreach (self::ringkas($o) as $k => $v) {
                $sel[] = Xlsx_alir::sel(Xlsx_alir::kolom(5 + $k) . $r, $v, $k === 10 ? 6 : 2, $berumus ? $rumus[$k] : null);
            }
            $x->baris($r, $sel);
        }
        $x->tutup_sheet();
    }

    private function sheet_bulan(Xlsx_alir $x, array $rekap, $rujuk_detail = TRUE)
    {
        $orang = $rekap['orang'];
        $jml = $rekap['jumlah_detail'];
        $n = count($orang);
        $akhir_salah = $rekap['jumlah_kesalahan'] + 1;
        $judul = array('NO', 'NAMA', 'NO ABSEN', 'JABATAN');
        foreach (self::BULAN as $b) {
            array_push($judul, "$b PICKING", "$b SALAH PICKER", "$b PACKING", "$b SALAH PACKER", "$b BERSIH");
        }
        $judul[] = 'TOTAL BERSIH';
        $ujung = Xlsx_alir::kolom(count($judul));
        $x->buka_sheet('REKAP PER BULAN', array_merge(array(6, 26, 11, 18), array_fill(0, 61, 14)), 'A1:' . $ujung . ($n + 1), 'E2', 'BF9000');
        $this->baris_judul($x, 1, $judul);

        $jumlah_kolom = array_fill(0, 61, 0);
        foreach ($orang as $i => $o) {
            $r = $i + 2;
            $sel = $this->sel_orang($r, $i, $o);
            $bersih = array();
            $total = 0;
            for ($m = 0; $m < 12; $m++) {
                $k = 5 * $m;
                $c = array();
                for ($g = 0; $g < 5; $g++) {
                    $c[] = Xlsx_alir::kolom(5 + $k + $g);
                }
                $sh = "'DETAIL " . self::SINGKAT[$m] . "'!";
                $akhir = $jml[$m] + 1;
                $resi = function ($c1, $c2, $c3) use ($sh, $akhir, $r) {
                    return "COUNTIFS($sh\$$c1\$2:\$$c1\$$akhir,\$B$r,$sh\$$c2\$2:\$$c2\$$akhir,\$C$r,$sh\$$c3\$2:\$$c3\$$akhir,\"YA\")";
                };
                $salah = function ($jenis) use ($akhir_salah, $r, $m) {
                    $s = "KESALAHAN!";
                    $z = max(2, $akhir_salah);
                    return "COUNTIFS($s\$I\$2:\$I\$$z,\$B$r,$s\$J\$2:\$J\$$z,\$C$r,$s\$G\$2:\$G\$$z,\"$jenis\",$s\$C\$2:\$C\$$z," . ($m + 1) . ",$s\$L\$2:\$L\$$z,\"YA\")";
                };
                $nilai = array($o['pick'][$m], $o['salah_pick'][$m], $o['pack'][$m], $o['salah_pack'][$m]);
                $nilai[] = $nilai[0] + $nilai[2] - self::POIN_KESALAHAN * ($nilai[1] + $nilai[3]);
                $rumus = array($resi('I', 'J', 'P'), $salah('PICKER'), $resi('M', 'N', 'Q'), $salah('PACKER'),
                    "{$c[0]}$r+{$c[2]}$r-" . self::POIN_KESALAHAN . "*({$c[1]}$r+{$c[3]}$r)");
                for ($g = 0; $g < 5; $g++) {
                    // Kolom ke-4 (bersih) hanya merujuk sheet ini sendiri.
                    $sel[] = Xlsx_alir::sel($c[$g] . $r, $nilai[$g], 2, ($rujuk_detail || $g === 4) ? $rumus[$g] : null);
                    $jumlah_kolom[$k + $g] += $nilai[$g];
                }
                $bersih[] = $c[4] . $r;
                $total += $nilai[4];
            }
            $jumlah_kolom[60] += $total;
            $sel[] = Xlsx_alir::sel($ujung . $r, $total, 6, implode('+', $bersih));
            $x->baris($r, $sel);
        }
        $r = $n + 2;
        $sel = array(Xlsx_alir::sel("B$r", 'TOTAL', 8));
        foreach ($jumlah_kolom as $k => $v) {
            $c = Xlsx_alir::kolom(5 + $k);
            $sel[] = Xlsx_alir::sel("$c$r", $v, 6, "SUM({$c}2:{$c}" . ($n + 1) . ')');
        }
        $x->baris($r, $sel);
        $x->tutup_sheet();
    }

    private function sheet_kesalahan(Xlsx_alir $x, array $rekap, $dir)
    {
        $x->buka_sheet('KESALAHAN', array(8, 17, 7, 22, 24, 40, 10, 24, 18, 11, 17, 10, 36), 'A1:M' . ($rekap['jumlah_kesalahan'] + 1), 'E2', 'C00000');
        $this->baris_judul($x, 1, array('NO', 'TANGGAL PESAN', 'BULAN', 'NO RESI', 'NO PESANAN', 'SKU', 'JENIS', 'TIPE KESALAHAN', 'NAMA',
            'NO ABSEN', 'TANGGAL LAPOR', 'DIPOTONG', 'ALASAN'));
        $h = fopen($dir . '/kesalahan.tsv', 'rb');
        $i = 0;
        while (($l = fgets($h)) !== FALSE) {
            $v = explode("\t", rtrim($l, "\n"));
            $r = ++$i + 1;
            $v[0] = self::serial($v[0]);
            $v[1] = $v[1] === '' ? '' : (int) $v[1];
            $v[9] = self::serial($v[9]);
            $gaya = array(0 => 7, 9 => 7, 2 => 3, 3 => 3, 8 => 3);
            $sel = array(Xlsx_alir::sel("A$r", $i));
            foreach ($v as $k => $isi) {
                $sel[] = Xlsx_alir::sel(Xlsx_alir::kolom($k + 2) . $r, $isi, isset($gaya[$k]) ? $gaya[$k] : 0);
            }
            $x->baris($r, $sel);
        }
        fclose($h);
        $x->tutup_sheet();
    }

    private function sel_orang($r, $i, array $o)
    {
        return array(Xlsx_alir::sel("A$r", $i + 1), Xlsx_alir::sel("B$r", $o['nama']), Xlsx_alir::sel("C$r", (string) $o['absen'], 3), Xlsx_alir::sel("D$r", $o['jab']));
    }

    private function baris_judul(Xlsx_alir $x, $r, array $judul)
    {
        $sel = array();
        foreach ($judul as $i => $j) {
            $sel[] = Xlsx_alir::sel(Xlsx_alir::kolom($i + 1) . $r, $j, 1);
        }
        $x->baris($r, $sel);
    }

    private function excel_rekap_saja(array $rekap, $dir)
    {
        $x = new Xlsx_alir();
        $x->mulai($dir);
        $this->sheet_rekap($x, $rekap, FALSE);
        $x->simpan($dir . '/' . self::nama_berkas($rekap['tahun'], TRUE));
    }

    private function excel_lengkap(array $rekap, $dir)
    {
        $jml = $rekap['jumlah_detail'];
        foreach ($jml as $c) {
            if ($c > 1048574) {
                throw new RuntimeException('Baris DETAIL satu bulan melebihi batas Excel.');
            }
        }
        $x = new Xlsx_alir();
        $x->mulai($dir);
        $this->lapor(78, 'Menyusun sheet REKAP');
        $this->sheet_rekap($x, $rekap, TRUE);

        $this->lapor(78, 'Menyusun sheet REKAP PER BULAN dan KESALAHAN');
        $this->sheet_bulan($x, $rekap);
        $this->sheet_kesalahan($x, $rekap, $dir);

        $judul = array('NO', 'TANGGAL PESAN', 'NO PESANAN', 'NO RESI', 'SKU', 'JUMLAH SKU', 'TOTAL QTY', 'TANGGAL PICKING', 'PICKER', 'NO ABSEN PICKER',
            'STATUS PICKING', 'TANGGAL PACKING', 'PACKER', 'NO ABSEN PACKER', 'STATUS PACKING', 'DIHITUNG PICKING', 'DIHITUNG PACKING');
        $lebar = array(9, 17, 24, 22, 60, 9, 9, 17, 18, 11, 26, 17, 18, 11, 26, 11, 11);
        // kolom TSV ke-0.. menjadi kolom Excel B..; gaya khusus: tanggal (7) dan teks (3)
        $gaya = array(0 => 7, 6 => 7, 10 => 7, 1 => 3, 2 => 3, 8 => 3, 12 => 3);
        $kolom = array();
        for ($k = 1; $k <= 17; $k++) {
            $kolom[] = Xlsx_alir::kolom($k);
        }
        for ($m = 0; $m < 12; $m++) {
            $this->lapor(79 + $m, 'Menyusun sheet DETAIL ' . self::SINGKAT[$m]);
            $x->buka_sheet('DETAIL ' . self::SINGKAT[$m], $lebar, 'A1:Q' . ($jml[$m] + 1), 'E2', '1F4E78');
            $this->baris_judul($x, 1, $judul);
            $h = fopen(sprintf('%s/detail_%02d.tsv', $dir, $m + 1), 'rb');
            $i = 0;
            while (($l = fgets($h)) !== FALSE) {
                $v = explode("\t", rtrim($l, "\n"));
                $r = ++$i + 1;
                foreach (array(0, 6, 10) as $k) {
                    $v[$k] = self::serial($v[$k]);
                }
                $v[4] = (int) $v[4];
                $v[5] = (int) $v[5];
                $sel = array(Xlsx_alir::sel("A$r", $i));
                foreach ($v as $k => $isi) {
                    $sel[] = Xlsx_alir::sel($kolom[$k + 1] . $r, $isi, isset($gaya[$k]) ? $gaya[$k] : 0);
                }
                $x->baris($r, $sel);
            }
            fclose($h);
            $x->tutup_sheet();
        }

        $ket = self::keterangan($rekap);
        $x->buka_sheet('KETERANGAN', array(28, 105), 'A1:B' . (count($ket) + 1), 'A2', '548235');
        $this->baris_judul($x, 1, array('KETERANGAN', 'PENJELASAN'));
        foreach ($ket as $i => $k) {
            $r = $i + 2;
            $x->baris($r, array(Xlsx_alir::sel("A$r", $k[0], 8), Xlsx_alir::sel("B$r", $k[1], 9)));
        }
        $x->tutup_sheet();

        $this->lapor(92, 'Mengemas berkas Excel (bagian terlama terakhir)');
        $x->simpan($dir . '/' . self::nama_berkas($rekap['tahun'], FALSE));
    }

    /** "yyyy-mm-dd hh:mm:ss" menjadi angka tanggal Excel. */
    private static function serial($s)
    {
        if ($s === '') {
            return '';
        }
        $t = strtotime($s . ' UTC');
        return $t === FALSE ? $s : $t / 86400 + 25569;
    }
}
