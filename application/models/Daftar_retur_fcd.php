<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Daftar Retur Penjualan (TIM RETUR) — retur EKSPEDISI (kurir) yang masih ditunggu.
 *
 * Retur ekspedisi = paket sudah diambil kurir dari toko, tapi gudang kurir
 * kewalahan lalu paket dikembalikan ke toko. Di Excel "daftar retur penjualan"
 * Jubelio ditandai status_retur = BARANG RETUR. Status SELESAI / DITOLAK adalah
 * pengembalian complain dari customer dan SENGAJA tidak masuk daftar ini.
 *
 * Satu baris = satu resi (yang semua barisnya di tblreturjubelio BARANG RETUR;
 * resi yang di sebagian barisnya sudah SELESAI/DITOLAK dianggap sudah diproses).
 *
 * TANGGAL RETUR dipilih berlapis (yang pertama tersedia):
 *   1. tblprintresi.tanggal_retur — dari Excel pesanan (TGL_RETUR + WAKTU_RETUR),
 *      dicari di prod lalu arsip. Ini tanggal yang akurat.
 *   2. tblprintresi.tanggal_pengiriman   — perkiraan (resi Shopee lama, Jubelio
 *                                           hanya menyimpan 3 bulan terakhir).
 *   3. tblreturjubelio.tanggal_retur      — sebenarnya tanggal ORDER; perkiraan kasar.
 * Kolom `sumber_tanggal` memberi tahu lapisan mana yang dipakai.
 *
 * Umur = selisih hari dari tanggal retur sampai hari ini.
 * >= 25 hari oranye (peringatan), >= 30 hari merah (wajib klaim ke ekspedisi).
 *
 * PENTING — charset: tblreturjubelio.no_resi utf8 sedangkan tblprintresi.noresi,
 * tblresiretur.noresi, tblbukaretur.resi_buka latin1. no_resi di-CONVERT ke latin1
 * lebih dulu supaya index sisi latin1 tetap dipakai (lihat Retur_fcd::_rekap_base).
 */
class Daftar_retur_fcd extends CI_Model
{
    const UMUR_ORANYE = 25;
    const UMUR_MERAH  = 30;

    /** Berkas penanda waktu jalan terakhir schedule (upload Excel Jubelio & cek status Jubelio). */
    private function _berkas_jadwal()
    {
        return APPPATH . 'cache/jadwal_retur_terakhir.json';
    }

    /** Catat bahwa schedule $kunci ('upload'|'cek_status') baru saja berhasil jalan. */
    public function catat_jadwal($kunci)
    {
        $data = $this->baca_jadwal();
        $data[$kunci] = date('Y-m-d H:i:s');
        @file_put_contents($this->_berkas_jadwal(), json_encode($data), LOCK_EX);
    }

    /** @return array ['upload' => 'Y-m-d H:i:s', 'cek_status' => '...'] (kunci hilang bila belum pernah jalan) */
    public function baca_jadwal()
    {
        $f = $this->_berkas_jadwal();
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($d) ? $d : array();
    }

    /** Lama cache daftar (detik). Perubahan scan retur terlihat paling lambat segini. */
    const CACHE_DETIK = 120;

    /** Lama cache baris tambahan tab Semua (resi SELESAI/DITOLAK, ~72 ribu baris; queri ~9 detik). */
    const CACHE_SEMUA_DETIK = 600;

    /** Nilai tblreturjubelio.status_retur yang bisa dipilih di filter tab Semua. */
    const STATUS_RETUR = array('SELESAI', 'DITOLAK', 'BARANG RETUR', 'SELESAI (PESANAN COMPLETED)', 'SELESAI (DATA LAMA)', 'DITOLAK (PENYESUAIAN)', 'SELESAI (PENGEMBALIAN DANA)', 'SELESAI (BUKAN BARANG KITA)', 'SELESAI (REJECT)', 'SELESAI (BARANG TIDAK ADA)');

    /**
     * Status retur FINAL buatan iresis (bukan dari Excel Jubelio): pesanan yang tadinya RETURNED ternyata berubah COMPLETED di Jubelio.
     * Diisi oleh Cron::terapkan_status_retur (tugas terjadwal cek_status_retur_jubelio.py); upload Excel TIDAK boleh menimpanya.
     */
    const STATUS_COMPLETED = 'SELESAI (PESANAN COMPLETED)';

    /**
     * Status retur FINAL buatan iresis untuk pesanan lama (> 3 bulan) yang sudah tidak ada di Jubelio / Excel sehingga statusnya tidak bisa
     * dicek lagi. Ditetapkan manual atas keputusan user (24 Nov 2026); upload Excel TIDAK boleh menimpanya.
     */
    const STATUS_DATA_LAMA = 'SELESAI (DATA LAMA)';

    /** Status retur FINAL buatan iresis: retur ditolak lewat penyesuaian manual (24 Nov 2026). Upload Excel TIDAK boleh menimpanya. */
    const STATUS_DITOLAK_PENYESUAIAN = 'DITOLAK (PENYESUAIAN)';

    /** Status retur FINAL buatan iresis: dana pesanan sudah dikembalikan (refund) sehingga retur fisik tidak ditunggu lagi (24 Nov 2026). Upload Excel TIDAK boleh menimpanya. */
    const STATUS_PENGEMBALIAN_DANA = 'SELESAI (PENGEMBALIAN DANA)';

    /** Status retur FINAL buatan iresis: barang yang kembali ternyata bukan barang kita (25 Nov 2026). Upload Excel TIDAK boleh menimpanya. */
    const STATUS_BUKAN_BARANG_KITA = 'SELESAI (BUKAN BARANG KITA)';

    /** Status retur FINAL buatan iresis: barang retur direject (25 Nov 2026). Upload Excel TIDAK boleh menimpanya. */
    const STATUS_REJECT = 'SELESAI (REJECT)';

    /** Status retur FINAL buatan iresis: barang retur tidak ada / tidak ditemukan (25 Nov 2026). Upload Excel TIDAK boleh menimpanya. */
    const STATUS_BARANG_TIDAK_ADA = 'SELESAI (BARANG TIDAK ADA)';

    /** Bit status_retur (kolom stm) supaya penyaringan puluhan ribu baris tanpa explode/array_intersect per baris. */
    const BIT_STATUS = array('SELESAI' => 1, 'DITOLAK' => 2, 'BARANG RETUR' => 4, 'SELESAI (PESANAN COMPLETED)' => 8, 'SELESAI (DATA LAMA)' => 16, 'DITOLAK (PENYESUAIAN)' => 32, 'SELESAI (PENGEMBALIAN DANA)' => 64, 'SELESAI (BUKAN BARANG KITA)' => 128, 'SELESAI (REJECT)' => 256, 'SELESAI (BARANG TIDAK ADA)' => 512);

    /** Gabungan bit status final (selain BARANG RETUR). */
    const BIT_FINAL = 1019;

    /**
     * Cache basi boleh disajikan (user tidak menunggu hitung ulang) selama tugas terjadwal "segarkan_daftar_retur" hidup:
     * denyutnya (berkas daftar_retur_warm.txt) lebih baru dari DENYUT_DETIK. Tanpa denyut perilaku lama berlaku: cache
     * lewat umur = hitung ulang saat itu juga. Cache basi paling tua yang masih disajikan = STALE_MAKS_DETIK.
     */
    const DENYUT_DETIK    = 600;
    const STALE_MAKS_DETIK = 1800;

    /**
     * Belum Terima dibagi menurut umur dari tanggal retur: <= UMUR_HANGUS hari tetap di tab Belum Terima, lebih dari itu masuk tab
     * Belum Terima (Hangus) -- paket yang tak kunjung diterima sampai lewat batas ini dianggap hangus (tidak lagi ditunggu / dibuka klaim).
     */
    const UMUR_HANGUS = 30;

    const POSISI_BELUM_DITERIMA = 'BELUM_DITERIMA';
    const POSISI_BELUM_HANGUS   = 'BELUM_HANGUS';   // belum ada scan terima DAN umur > UMUR_HANGUS hari
    const POSISI_BELUM_DIBUKA   = 'BELUM_DIBUKA';
    const POSISI_SUDAH_DIBUKA   = 'SUDAH_DIBUKA';   // sudah scan buka, BELUM diverifikasi accounting
    const POSISI_SUDAH_SERAH    = 'SUDAH_SERAH';    // sudah dibuka DAN sudah dicetak serah terimanya, BELUM diverifikasi
    const POSISI_SUDAH_VERIF    = 'SUDAH_VERIF';    // sudah scan buka DAN sudah diverifikasi accounting
    const TAB_SELESAI           = 'SELESAI';        // tab tampilan (bukan posisi): sudah verifikasi + status Jubelio final (SELESAI / DITOLAK)

    /**
     * Tahap progres retur (kolom Progress): 0 belum terima -> 1 sudah terima (scan Terima Retur) -> 2 sudah buka
     * (scan Buka Retur) -> 3 sudah serah terima (kertas serah terima dicetak) -> 4 sudah verifikasi (accounting).
     * Tiap tahap >= 1 tersimpan lengkap: petugas (id_user, ditampilkan NO ABSEN - NAMA - ROLE) + tanggal & jam.
     */
    const TAHAP_NAMA = array(
        0 => 'Belum Terima', 1 => 'Sudah Terima', 2 => 'Sudah Buka', 3 => 'Sudah Serah Terima', 4 => 'Sudah Verifikasi',
    );

    /**
     * Alur Serah Terima (cetak tercatat) baru ada sejak tanggal ini. Resi yang dibuka SEBELUM tanggal ini tidak punya
     * jejak serah terima dan TIDAK dibuatkan data palsu (tanpa backfill): tahap dikosongkan dan diberi keterangan "data lama".
     */
    const SERAH_MULAI = '2026-11-20 00:00:00';

    /** Jenis retur fisik di tblresiretur / tblbukaretur: B = retur ekspedisi / gagal kirim (is_komplain = 0), K = retur komplain / pengembalian dari customer (is_komplain = 1). */
    const JENIS_BIASA    = 'B';
    const JENIS_KOMPLAIN = 'K';

    public function __construct()
    {
        parent::__construct();
    }

    /** Nama DB arsip dari config (satu server dengan prod). */
    private function _db_arsip()
    {
        $this->config->load('arsip', TRUE, TRUE);
        $nama = $this->config->item('db_arsip', 'arsip');
        return preg_match('/^[A-Za-z0-9_]+$/', (string) $nama) ? $nama : 'iresis_arsip';
    }

    /**
     * SQL dasar: satu baris per resi, lengkap dengan tanggal retur terpilih,
     * sumber tanggal, umur, dan posisi paket. Sudah tanpa filter tanggal/cari.
     */
    private function _sql_dasar()
    {
        $arsip = '`' . $this->_db_arsip() . '`';
        $sah   = "'2000-01-01'";
        // is_komplain NULL diperlakukan sebagai retur biasa (sama seperti Retur::_cari_baris_retur).
        $biasa_r = '(r.is_komplain IS NULL OR r.is_komplain = 0)';
        $biasa_b = '(b.is_komplain IS NULL OR b.is_komplain = 0)';

        return "
            SELECT f.*,
                   DATEDIFF(NOW(), f.tanggal_retur) AS umur_hari
            FROM (
                SELECT g.no_resi, g.no_pesanan, g.kurir, g.marketplace, g.nama_toko, g.qty, g.nilai, g.stat,
                       COALESCE(g.d_pesan_p, g.d_pesan_a, g.tgl_order) AS tanggal_pesan,
                       COALESCE(g.d_retur_p, g.d_retur_a, g.d_kirim_p, g.d_kirim_a, g.tgl_order) AS tanggal_retur,
                       CASE
                         WHEN g.d_retur_p IS NOT NULL OR g.d_retur_a IS NOT NULL THEN 'RETUR'
                         WHEN g.d_kirim_p IS NOT NULL OR g.d_kirim_a IS NOT NULL THEN 'KIRIM'
                         ELSE 'ORDER'
                       END AS sumber_tanggal,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblresiretur r WHERE r.noresi = g.resi_l AND {$biasa_r}),
                         (SELECT COUNT(*) FROM {$arsip}.tblresiretur r WHERE r.noresi = g.resi_l AND {$biasa_r})
                       ) AS ir_b,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblresiretur r WHERE r.noresi = g.resi_l AND r.is_komplain = 1),
                         (SELECT COUNT(*) FROM {$arsip}.tblresiretur r WHERE r.noresi = g.resi_l AND r.is_komplain = 1)
                       ) AS ir_k,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b}),
                         (SELECT COUNT(*) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b})
                       ) AS bk_b,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1),
                         (SELECT COUNT(*) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1)
                       ) AS bk_k,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b} AND b.status_acc = 1),
                         (SELECT COUNT(*) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b} AND b.status_acc = 1)
                       ) AS av_b,
                       GREATEST(
                         (SELECT COUNT(*) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1 AND b.status_acc = 1),
                         (SELECT COUNT(*) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1 AND b.status_acc = 1)
                       ) AS av_k,
                       IF(EXISTS (SELECT 1 FROM tblreturverifikasi v WHERE v.no_resi = g.resi_l),
                          EXISTS (SELECT 1 FROM tblreturverifikasi v WHERE v.no_resi = g.resi_l AND v.verified = 1),
                          EXISTS (SELECT 1 FROM {$arsip}.tblreturverifikasi v WHERE v.no_resi = g.resi_l AND v.verified = 1)) AS vf,
                       GREATEST(
                         COALESCE((SELECT MAX(COALESCE(b.tanggal_buka_retur, b.created_at)) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b}), '1000-01-01'),
                         COALESCE((SELECT MAX(COALESCE(b.tanggal_buka_retur, b.created_at)) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND {$biasa_b}), '1000-01-01')
                       ) AS tb_b,
                       GREATEST(
                         COALESCE((SELECT MAX(COALESCE(b.tanggal_buka_retur, b.created_at)) FROM tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1), '1000-01-01'),
                         COALESCE((SELECT MAX(COALESCE(b.tanggal_buka_retur, b.created_at)) FROM {$arsip}.tblbukaretur b WHERE b.resi_buka = g.resi_l AND b.is_komplain = 1), '1000-01-01')
                       ) AS tb_k
                FROM (
                    SELECT j.no_resi, j.resi_l, j.no_pesanan, j.kurir, j.marketplace, j.nama_toko,
                           j.qty, j.nilai, j.tgl_order, j.stat,
                           CASE WHEN p.tanggal_pesan >= {$sah} THEN p.tanggal_pesan END           AS d_pesan_p,
                           CASE WHEN a.tanggal_pesan >= {$sah} THEN a.tanggal_pesan END           AS d_pesan_a,
                           CASE WHEN p.tanggal_retur >= {$sah} THEN p.tanggal_retur END           AS d_retur_p,
                           CASE WHEN a.tanggal_retur >= {$sah} THEN a.tanggal_retur END           AS d_retur_a,
                           CASE WHEN p.tanggal_pengiriman >= {$sah} THEN p.tanggal_pengiriman END AS d_kirim_p,
                           CASE WHEN a.tanggal_pengiriman >= {$sah} THEN a.tanggal_pengiriman END AS d_kirim_a
                    FROM (
                        SELECT no_resi,
                               CONVERT(no_resi USING latin1) AS resi_l,
                               MAX(no_pesanan)  AS no_pesanan,
                               MAX(kurir)       AS kurir,
                               MAX(marketplace) AS marketplace,
                               MAX(nama_toko)   AS nama_toko,
                               SUM(qty)         AS qty,
                               SUM(amount)      AS nilai,
                               MIN(tanggal_retur) AS tgl_order,
                               CONCAT_WS(',',
                                   IF(SUM(status_retur = 'SELESAI') > 0, 'SELESAI', NULL),
                                   IF(SUM(status_retur = 'DITOLAK') > 0, 'DITOLAK', NULL),
                                   IF(SUM(status_retur = 'BARANG RETUR') > 0, 'BARANG RETUR', NULL),
                                   IF(SUM(status_retur = 'SELESAI (PESANAN COMPLETED)') > 0, 'SELESAI (PESANAN COMPLETED)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (DATA LAMA)') > 0, 'SELESAI (DATA LAMA)', NULL),
                                   IF(SUM(status_retur = 'DITOLAK (PENYESUAIAN)') > 0, 'DITOLAK (PENYESUAIAN)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (PENGEMBALIAN DANA)') > 0, 'SELESAI (PENGEMBALIAN DANA)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (BUKAN BARANG KITA)') > 0, 'SELESAI (BUKAN BARANG KITA)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (REJECT)') > 0, 'SELESAI (REJECT)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (BARANG TIDAK ADA)') > 0, 'SELESAI (BARANG TIDAK ADA)', NULL)) AS stat
                        FROM tblreturjubelio
                        WHERE no_resi IS NOT NULL AND no_resi <> ''
                        GROUP BY no_resi
                        HAVING SUM(status_retur = 'BARANG RETUR') > 0
                    ) j
                    LEFT JOIN tblprintresi p ON p.noresi = j.resi_l
                    LEFT JOIN {$arsip}.tblprintresi a ON a.noresi = j.resi_l
                ) g
            ) f
        ";
    }

    /**
     * Seluruh baris daftar (sudah lengkap tanggal/umur/posisi). Query dasarnya berat
     * (~2 detik: grup tblreturjubelio + join prod/arsip + cek scan), padahal hasilnya
     * cuma ~8 ribu baris. Karena itu hasilnya disimpan di file cache singkat dan semua
     * penyaringan / pengurutan / paging dikerjakan di PHP -- klik tab, sort, atau ganti
     * halaman jadi hampir seketika. Cache dibuang otomatis setelah CACHE_DETIK; parameter
     * $segarkan memaksa hitung ulang (tombol atur ulang di halaman).
     *
     * @return array [baris(array of object), waktu_hitung(timestamp)]
     */
    public function semua_baris($segarkan = false)
    {
        $file = $this->_berkas_cache('daftar_retur6');

        if (!$segarkan && $this->_cache_layak($file, self::CACHE_DETIK)) {
            $isi = json_decode((string) @file_get_contents($file), true);
            if (is_array($isi) && isset($isi['baris'])) {
                return array(array_map(function ($r) { return (object) $r; }, $isi['baris']), (int) $isi['waktu']);
            }
        }

        $rows  = $this->db->query($this->_sql_dasar())->result();
        $waktu = time();
        $this->_tulis_cache($file, json_encode(array('waktu' => $waktu, 'baris' => $rows)));

        return array($rows, $waktu);
    }

    /**
     * SQL baris tambahan untuk tab Semua: resi yang punya minimal satu baris SELESAI / DITOLAK (atau status kosong)
     * di tblreturjubelio -- kebalikan dari _sql_dasar() (resi yang masih punya BARANG RETUR, termasuk campuran): hanya resi yang SELURUHNYA final. Kolomnya sama
     * dengan _sql_dasar() ditambah `stat` (daftar status_retur resi itu, dipisah koma).
     *
     * Beda cara hitung: jumlah scan terima/buka/verifikasi diambil dari tabel agregat (GROUP BY satu kali) lalu di-JOIN,
     * bukan subquery per resi. Untuk ~72 ribu resi cara per resi memakan ~17 detik, cara ini ~9 detik. Arti kolomnya
     * identik (prod dan arsip dibandingkan dengan GREATEST, bukan dijumlah, karena arsip adalah superset).
     */
    private function _sql_tambahan()
    {
        $arsip = '`' . $this->_db_arsip() . '`';
        $prod  = '`' . $this->db->database . '`';
        $sah   = "'2000-01-01'";
        $tb    = 'COALESCE(tanggal_buka_retur, created_at)';
        $agr_resi = function ($sk) {
            return "SELECT noresi, SUM(is_komplain IS NULL OR is_komplain = 0) ir_b, SUM(is_komplain = 1) ir_k
                    FROM {$sk}.tblresiretur GROUP BY noresi";
        };
        $agr_buka = function ($sk) use ($tb) {
            return "SELECT resi_buka, SUM(is_komplain IS NULL OR is_komplain = 0) bk_b, SUM(is_komplain = 1) bk_k,
                           SUM((is_komplain IS NULL OR is_komplain = 0) AND status_acc = 1) av_b,
                           SUM(is_komplain = 1 AND status_acc = 1) av_k,
                           MAX(IF(is_komplain IS NULL OR is_komplain = 0, {$tb}, NULL)) tb_b,
                           MAX(IF(is_komplain = 1, {$tb}, NULL)) tb_k,
                           MAX(IF((is_komplain IS NULL OR is_komplain = 0) AND status_acc = 1, updated_at, NULL)) ac_b,
                           MAX(IF(is_komplain = 1 AND status_acc = 1, updated_at, NULL)) ac_k
                    FROM {$sk}.tblbukaretur GROUP BY resi_buka";
        };
        $r_prod = $agr_resi($prod);   $r_arsip = $agr_resi($arsip);
        $b_prod = $agr_buka($prod);   $b_arsip = $agr_buka($arsip);

        return "
            SELECT f.*, DATEDIFF(NOW(), f.tanggal_retur) AS umur_hari
            FROM (
                SELECT g.no_resi, g.no_pesanan, g.kurir, g.marketplace, g.nama_toko, g.qty, g.nilai, g.stat,
                       COALESCE(g.d_pesan_p, g.d_pesan_a, g.tgl_order) AS tanggal_pesan,
                       COALESCE(g.d_retur_p, g.d_retur_a, g.d_kirim_p, g.d_kirim_a, g.tgl_order) AS tanggal_retur,
                       CASE
                         WHEN g.d_retur_p IS NOT NULL OR g.d_retur_a IS NOT NULL THEN 'RETUR'
                         WHEN g.d_kirim_p IS NOT NULL OR g.d_kirim_a IS NOT NULL THEN 'KIRIM'
                         ELSE 'ORDER'
                       END AS sumber_tanggal,
                       GREATEST(COALESCE(rp.ir_b, 0), COALESCE(ra.ir_b, 0)) AS ir_b,
                       GREATEST(COALESCE(rp.ir_k, 0), COALESCE(ra.ir_k, 0)) AS ir_k,
                       GREATEST(COALESCE(bp.bk_b, 0), COALESCE(ba.bk_b, 0)) AS bk_b,
                       GREATEST(COALESCE(bp.bk_k, 0), COALESCE(ba.bk_k, 0)) AS bk_k,
                       GREATEST(COALESCE(bp.av_b, 0), COALESCE(ba.av_b, 0)) AS av_b,
                       GREATEST(COALESCE(bp.av_k, 0), COALESCE(ba.av_k, 0)) AS av_k,
                       IF(vp.r IS NOT NULL, vp.v = 1, va.r IS NOT NULL) AS vf,
                       IF(vp.r IS NOT NULL, vp.t, va.t) AS vf_at,
                       NULLIF(GREATEST(COALESCE(bp.ac_b, '1000-01-01'), COALESCE(ba.ac_b, '1000-01-01')), '1000-01-01') AS ac_b,
                       NULLIF(GREATEST(COALESCE(bp.ac_k, '1000-01-01'), COALESCE(ba.ac_k, '1000-01-01')), '1000-01-01') AS ac_k,
                       NULLIF(GREATEST(COALESCE(bp.tb_b, '1000-01-01'), COALESCE(ba.tb_b, '1000-01-01')), '1000-01-01') AS tb_b,
                       NULLIF(GREATEST(COALESCE(bp.tb_k, '1000-01-01'), COALESCE(ba.tb_k, '1000-01-01')), '1000-01-01') AS tb_k
                FROM (
                    SELECT j.no_resi, j.resi_l, j.no_pesanan, j.kurir, j.marketplace, j.nama_toko,
                           j.qty, j.nilai, j.tgl_order, j.stat,
                           CASE WHEN p.tanggal_pesan >= {$sah} THEN p.tanggal_pesan END           AS d_pesan_p,
                           CASE WHEN a.tanggal_pesan >= {$sah} THEN a.tanggal_pesan END           AS d_pesan_a,
                           CASE WHEN p.tanggal_retur >= {$sah} THEN p.tanggal_retur END           AS d_retur_p,
                           CASE WHEN a.tanggal_retur >= {$sah} THEN a.tanggal_retur END           AS d_retur_a,
                           CASE WHEN p.tanggal_pengiriman >= {$sah} THEN p.tanggal_pengiriman END AS d_kirim_p,
                           CASE WHEN a.tanggal_pengiriman >= {$sah} THEN a.tanggal_pengiriman END AS d_kirim_a
                    FROM (
                        SELECT no_resi,
                               CONVERT(no_resi USING latin1) AS resi_l,
                               MAX(no_pesanan)  AS no_pesanan,
                               MAX(kurir)       AS kurir,
                               MAX(marketplace) AS marketplace,
                               MAX(nama_toko)   AS nama_toko,
                               SUM(qty)         AS qty,
                               SUM(amount)      AS nilai,
                               MIN(tanggal_retur) AS tgl_order,
                               CONCAT_WS(',',
                                   IF(SUM(status_retur = 'SELESAI') > 0, 'SELESAI', NULL),
                                   IF(SUM(status_retur = 'DITOLAK') > 0, 'DITOLAK', NULL),
                                   IF(SUM(status_retur = 'BARANG RETUR') > 0, 'BARANG RETUR', NULL),
                                   IF(SUM(status_retur = 'SELESAI (PESANAN COMPLETED)') > 0, 'SELESAI (PESANAN COMPLETED)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (DATA LAMA)') > 0, 'SELESAI (DATA LAMA)', NULL),
                                   IF(SUM(status_retur = 'DITOLAK (PENYESUAIAN)') > 0, 'DITOLAK (PENYESUAIAN)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (PENGEMBALIAN DANA)') > 0, 'SELESAI (PENGEMBALIAN DANA)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (BUKAN BARANG KITA)') > 0, 'SELESAI (BUKAN BARANG KITA)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (REJECT)') > 0, 'SELESAI (REJECT)', NULL),
                                   IF(SUM(status_retur = 'SELESAI (BARANG TIDAK ADA)') > 0, 'SELESAI (BARANG TIDAK ADA)', NULL)) AS stat
                        FROM tblreturjubelio
                        WHERE no_resi IS NOT NULL AND no_resi <> ''
                        GROUP BY no_resi
                        HAVING SUM(status_retur = 'BARANG RETUR') = 0 AND SUM(status_retur IS NULL OR status_retur <> 'BARANG RETUR') > 0
                    ) j
                    LEFT JOIN tblprintresi p ON p.noresi = j.resi_l
                    LEFT JOIN {$arsip}.tblprintresi a ON a.noresi = j.resi_l
                ) g
                LEFT JOIN ({$r_prod}) rp ON rp.noresi = g.resi_l
                LEFT JOIN ({$r_arsip}) ra ON ra.noresi = g.resi_l
                LEFT JOIN ({$b_prod}) bp ON bp.resi_buka = g.resi_l
                LEFT JOIN ({$b_arsip}) ba ON ba.resi_buka = g.resi_l
                LEFT JOIN (SELECT no_resi AS r, MAX(verified) AS v, MAX(IF(verified = 1, verified_at, NULL)) AS t FROM {$prod}.tblreturverifikasi GROUP BY no_resi) vp ON vp.r = g.resi_l
                LEFT JOIN (SELECT no_resi AS r, MAX(verified_at) AS t FROM {$arsip}.tblreturverifikasi WHERE verified = 1 GROUP BY no_resi) va ON va.r = g.resi_l
            ) f
        ";
    }

    /** Berkas cache di application/cache; nama memuat nama DB supaya dev / uji / prod tidak saling timpa. */
    private function _berkas_cache($nama, $ekstensi = 'json')
    {
        return APPPATH . 'cache/' . $nama . '_' . preg_replace('/[^A-Za-z0-9_]/', '', $this->db->database) . '.' . $ekstensi;
    }

    /** Berkas denyut yang disentuh tugas terjadwal segarkan_daftar_retur (lihat DENYUT_DETIK). */
    private function _berkas_denyut()
    {
        return APPPATH . 'cache/daftar_retur_warm.txt';
    }

    /** Cache $berkas masih layak disajikan? Segar (umur < $ttl), atau basi tapi tugas terjadwal hidup (user tidak perlu menunggu). */
    private function _cache_layak($berkas, $ttl)
    {
        if (!is_file($berkas)) return false;
        $umur = time() - filemtime($berkas);
        if ($umur < $ttl) return true;
        $denyut = $this->_berkas_denyut();
        return $umur < self::STALE_MAKS_DETIK && is_file($denyut) && (time() - filemtime($denyut)) < self::DENYUT_DETIK;
    }

    /** Tulis cache lewat berkas sementara lalu rename, supaya pembaca tidak pernah menemukan berkas separuh jadi. */
    private function _tulis_cache($berkas, $isi)
    {
        $tmp = $berkas . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $isi) === false) {
            @unlink($tmp);
            @file_put_contents($berkas, $isi, LOCK_EX);
            return;
        }
        if (!@rename($tmp, $berkas)) {   // Windows menolak bila berkas sedang dibaca proses lain
            @file_put_contents($berkas, $isi, LOCK_EX);
            @unlink($tmp);
        }
    }

    /**
     * Baris tambahan tab Semua (resi dengan status SELESAI / DITOLAK). Cache terpisah dari semua_baris() dengan umur
     * lebih panjang karena queri-nya berat dan hanya dibaca saat tab Semua dibuka dengan SELESAI/DITOLAK terpilih.
     * Posisi paket tetap dihitung di get_list() dari kolom ir_* / bk_* yang ikut tersimpan di cache ini.
     * Format serialize() (dibaca ~2x lebih cepat dari JSON untuk ~72 ribu baris) dan nilai bawaan NULL supaya berkas ramping.
     *
     * @return array baris (array of object)
     */
    public function baris_tambahan($segarkan = false)
    {
        $file = $this->_berkas_cache('daftar_retur_semua3', 'dat');

        if (!$segarkan && $this->_cache_layak($file, self::CACHE_SEMUA_DETIK)) {
            $isi = @unserialize((string) @file_get_contents($file), array('allowed_classes' => false));
            if (is_array($isi)) {
                foreach ($isi as $i => $r) $isi[$i] = (object) $r;
                return $isi;
            }
        }

        $rows = array();
        foreach ($this->db->query($this->_sql_tambahan())->result_array() as $r) {
            $stm = 0;
            foreach (explode(',', (string) $r['stat']) as $st) {
                if (isset(self::BIT_STATUS[$st])) $stm |= self::BIT_STATUS[$st];
            }
            $r['stm'] = $stm;
            $rows[] = $r;
        }
        $this->_tulis_cache($file, serialize($rows));
        foreach ($rows as $i => $r) $rows[$i] = (object) $r;
        return $rows;
    }

    /**
     * Dipanggil tugas terjadwal (Cron::segarkan_daftar_retur): bangun ulang cache supaya user hampir tidak pernah
     * menunggu hitung ulang. Daftar dasar selalu dibangun; baris tambahan hanya bila sudah lebih tua dari $umur_tambahan
     * detik (queri-nya ~3 detik + tulis ~30 MB). Menyentuh denyut sehingga cache basi boleh disajikan (lihat _cache_layak).
     * @return array ringkasan untuk log
     */
    public function segarkan_cache($umur_tambahan = 300)
    {
        $t = microtime(true);
        list($dasar) = $this->semua_baris(true);
        $info = array('dasar' => count($dasar));
        $file = $this->_berkas_cache('daftar_retur_semua3', 'dat');
        if (!is_file($file) || (time() - filemtime($file)) >= $umur_tambahan) {
            $info['tambahan'] = count($this->baris_tambahan(true));
        } else {
            $info['tambahan'] = 'dilewati (masih baru)';
        }
        @file_put_contents($this->_berkas_denyut(), date('Y-m-d H:i:s'));
        $info['detik'] = round(microtime(true) - $t, 1);
        return $info;
    }

    /**
     * Posisi paket menurut jenis retur yang dipilih ($jenis = daftar 'B' / 'K').
     * Tiap jenis: ada scan buka -> sudah dibuka; ada scan terima saja -> diterima belum dibuka;
     * selain itu -> belum diterima. Bila dua jenis dipilih, yang masih menunggu dibuka menang
     * (paling perlu ditindak), lalu sudah dibuka, lalu belum diterima.
     * Return NULL = baris tidak termasuk (pilih Komplain saja tapi resi tak pernah komplain).
     */
    public function hitung_posisi($r, array $jenis)
    {
        $pakai_b = in_array(self::JENIS_BIASA, $jenis, true);
        $pakai_k = in_array(self::JENIS_KOMPLAIN, $jenis, true);
        if (!$pakai_b && !$pakai_k) return null;

        // Komplain saja: hanya resi yang memang punya scan komplain.
        if (!$pakai_b && ((int) $r->ir_k + (int) $r->bk_k) === 0) return null;

        $n_buka = ($pakai_b ? (int) $r->bk_b : 0) + ($pakai_k ? (int) $r->bk_k : 0);
        $n_terima = ($pakai_b ? (int) $r->ir_b : 0) + ($pakai_k ? (int) $r->ir_k : 0);

        // Dua jenis: satu jenis menunggu dibuka sudah cukup untuk masuk tab "Terima".
        if ($pakai_b && $pakai_k) {
            $tunggu_b = ((int) $r->ir_b > 0 && (int) $r->bk_b === 0);
            $tunggu_k = ((int) $r->ir_k > 0 && (int) $r->bk_k === 0);
            if ($tunggu_b || $tunggu_k) return self::POSISI_BELUM_DIBUKA;
        }
        if ($n_buka > 0) {
            // Sudah diverifikasi accounting -> tab Sudah verif. Dua penanda yang dipakai:
            //  1. menu Verifikasi Retur (tblreturverifikasi.verified = 1, per resi) -- penanda utama accounting;
            //  2. Accounting > Returan Buka (tblbukaretur.status_acc = 1) bila SEMUA baris buka sudah di-ACC.
            // Penanda 1 bisa diturunkan accounting (uncheck): bila prod punya barisnya, nilai prod menang atas arsip
            // (arsip hanya dipakai bila barisnya sudah dipurna dari prod), supaya salinan arsip yang basi tidak menghidupkannya lagi.
            if ((int) $r->vf === 1) return self::POSISI_SUDAH_VERIF;
            $n_acc = ($pakai_b ? (int) $r->av_b : 0) + ($pakai_k ? (int) $r->av_k : 0);
            return ($n_acc >= $n_buka) ? self::POSISI_SUDAH_VERIF : self::POSISI_SUDAH_DIBUKA;
        }
        if ($n_terima > 0) return self::POSISI_BELUM_DIBUKA;
        return self::POSISI_BELUM_DITERIMA;
    }

    /**
     * Tanggal verifikasi baris tambahan tab Semua (sama dengan _peta_tanggal 'verif' untuk baris ekspedisi):
     * verifikasi accounting (tblreturverifikasi.verified_at); bila tidak ada, ACC Returan Buka menurut jenis yang dipilih.
     */
    private function _tanggal_verif_baris($r, array $jenis)
    {
        $v = (string) $r->vf_at;
        if ($v >= '2000-01-01') return $v;
        $t = '';
        if (in_array(self::JENIS_BIASA, $jenis, true)) $t = max($t, (string) $r->ac_b);
        if (in_array(self::JENIS_KOMPLAIN, $jenis, true)) $t = max($t, (string) $r->ac_k);
        return ($t >= '2000-01-01') ? $t : null;
    }

    /**
     * Sudah diverifikasi di iresis tetapi di Jubelio retur itu masih BARANG RETUR (belum SELESAI / DITOLAK): accounting
     * perlu menuntaskannya di Jubelio. Hanya penanda tampilan.
     */
    public function belum_final_jubelio($r)
    {
        return $r->posisi === self::POSISI_SUDAH_VERIF && ((int) $r->stm & self::BIT_STATUS['BARANG RETUR']) !== 0;
    }

    /** Tanggal buka retur terakhir menurut jenis yang dipilih; NULL bila belum pernah dibuka. */
    private function _tanggal_buka($r, array $jenis)
    {
        $t = '';
        if (in_array(self::JENIS_BIASA, $jenis, true) && (int) $r->bk_b > 0) $t = max($t, (string) $r->tb_b);
        if (in_array(self::JENIS_KOMPLAIN, $jenis, true) && (int) $r->bk_k > 0) $t = max($t, (string) $r->tb_k);
        return ($t >= '2000-01-01') ? $t : null;
    }

    /**
     * @param array $p start, end (Y-m-d H:i:s), status (posisi/kosong), search, order (kolom),
     *                 dir, offset, limit, segarkan, jenis (array 'B'/'K'; kosong/tak diisi = keduanya)
     *                 status_retur (array 'SELESAI'/'DITOLAK'/'BARANG RETUR'; HANYA berlaku di tab Semua, status kosong):
     *                 tampilkan semua retur Jubelio dengan status itu. Tidak diisi = perilaku lama (hanya resi yang masih punya BARANG RETUR).
     *                 Filter status_retur berlaku juga di tab SELESAI (memuat resi final di Jubelio; hanya SELESAI / DITOLAK).
     * @return array [rows, total_difilter, total_semua_pada_rentang, jumlah_per_status, waktu_hitung, jumlah_tab_semua (NULL bila bukan tab Semua),
     *                jumlah_tab_selesai (NULL bila baris tambahan tidak dimuat)]
     */
    public function get_list(array $p)
    {
        list($semua, $waktu) = $this->semua_baris(!empty($p['segarkan']));

        // Tab Semua: selain retur ekspedisi (masih ada BARANG RETUR) ikut resi yang seluruhnya SELESAI / DITOLAK.
        $status_retur = (isset($p['status_retur']) && is_array($p['status_retur']))
            ? array_values(array_intersect($p['status_retur'], self::STATUS_RETUR)) : null;
        $mode_semua = ($status_retur !== null && empty($p['status']));
        // Tab Selesai memuat resi final di Jubelio (SELESAI / DITOLAK). Tab Sudah Verifikasi hanya resi yang di Jubelio MASIH BARANG RETUR
        // (baris dasar), jadi tidak butuh baris tambahan.
        $mode_selesai = ($status_retur !== null && isset($p['status']) && $p['status'] === self::TAB_SELESAI);
        $pakai_ekstra = ($mode_semua || $mode_selesai);
        $mask = 0;
        foreach ((array) $status_retur as $st) $mask |= self::BIT_STATUS[$st];
        // Filter Status Jubelio berlaku di SEMUA tab: resi disaring menurut status_retur yang dimilikinya (resi campuran lolos bila salah satu
        // statusnya dipilih). Dipasang sebelum hitungan tab, jadi angka tab ikut menyempit. Semua status terpilih = tanpa filter.
        $mask_saring = $mask;
        // Tab Selesai: filter Status retur hanya berlaku untuk SELESAI / DITOLAK.
        if ($mode_selesai) $mask &= self::BIT_FINAL;
        // Baris dasar = resi yang masih punya minimal satu baris BARANG RETUR (termasuk campuran dengan SELESAI / DITOLAK); stat dari SQL.
        foreach ($semua as $r) {
            $stm = 0;
            foreach (explode(',', (string) $r->stat) as $st) {
                if (isset(self::BIT_STATUS[$st])) $stm |= self::BIT_STATUS[$st];
            }
            $r->stm = $stm ?: self::BIT_STATUS['BARANG RETUR'];
            $r->ekstra = 0;
        }
        if ($pakai_ekstra && ($mask & self::BIT_FINAL)) {
            foreach ($this->baris_tambahan(!empty($p['segarkan'])) as $r) {
                if (!($r->stm & $mask)) continue;
                $r->ekstra = 1;
                $semua[] = $r;
            }
        }

        if ($status_retur !== null && $mask_saring !== (self::BIT_FINAL | self::BIT_STATUS['BARANG RETUR'])) {
            $semua = array_values(array_filter($semua, function ($r) use ($mask_saring) { return ($r->stm & $mask_saring) !== 0; }));
        }

        // Umur yang ditampilkan: dari tanggal retur sebenarnya; bila tidak ada, dari tanggal pesan. (umur_hari tetap dipakai
        // untuk batas Hangus: tanggal retur berlapis retur -> kirim -> order.) Sekaligus kumpulkan pilihan filter Kurir / MP / Toko.
        $sekarang = strtotime(date('Y-m-d'));
        $opsi = array('kurir' => array(), 'mp' => array(), 'toko' => array());
        $ts_hari = array();   // tab Semua ~84 ribu baris hanya berisi ratusan tanggal berbeda: strtotime sekali per tanggal
        foreach ($semua as $r) {
            $dasar = ($r->sumber_tanggal === 'RETUR') ? $r->tanggal_retur : $r->tanggal_pesan;
            $ts = false;
            if ($dasar) {
                $hari = substr($dasar, 0, 10);
                $ts = isset($ts_hari[$hari]) ? $ts_hari[$hari] : ($ts_hari[$hari] = strtotime($hari));
            }
            $r->umur_tampil = $ts ? max(0, (int) floor(($sekarang - $ts) / 86400)) : (int) $r->umur_hari;
            $opsi['kurir'][trim((string) $r->kurir)] = true;
            $opsi['mp'][trim((string) $r->marketplace)] = true;
            $opsi['toko'][trim((string) $r->nama_toko)] = true;
        }
        foreach ($opsi as $k => $v) {
            $v = array_keys($v);
            sort($v, SORT_NATURAL | SORT_FLAG_CASE);
            $opsi[$k] = $v;
        }
        // Filter multi-pilih Kurir / MP / Toko (array nilai persis; tidak diisi / kosong = tanpa filter). Dipasang SEBELUM penghitungan
        // tab, jadi angka tiap tab ikut menyempit.
        $saring = array('kurir' => 'kurir', 'mp' => 'marketplace', 'toko' => 'nama_toko');
        foreach ($saring as $kunci_p => $kolom_r) {
            if (empty($p[$kunci_p]) || !is_array($p[$kunci_p])) continue;
            $boleh = array_flip(array_map('strval', $p[$kunci_p]));
            $semua = array_values(array_filter($semua, function ($r) use ($boleh, $kolom_r) {
                return isset($boleh[trim((string) $r->$kolom_r)]);
            }));
        }

        // Filter rentang Nilai (jumlah amount resi) dan Umur (umur_tampil, hari). Salah satu batas boleh kosong = tidak terbatas.
        // Sama dengan Kurir/MP/Toko: dipasang sebelum penghitungan tab, jadi angka tiap tab ikut menyempit.
        foreach (array('nilai' => 'nilai', 'umur' => 'umur_tampil') as $kunci_p => $kolom_r) {
            $min = isset($p[$kunci_p . '_min']) ? (float) $p[$kunci_p . '_min'] : null;
            $max = isset($p[$kunci_p . '_max']) ? (float) $p[$kunci_p . '_max'] : null;
            if ($min === null && $max === null) continue;
            $semua = array_values(array_filter($semua, function ($r) use ($min, $max, $kolom_r) {
                $v = (float) $r->$kolom_r;
                return ($min === null || $v >= $min) && ($max === null || $v <= $max);
            }));
        }

        $jenis = isset($p['jenis']) && is_array($p['jenis'])
            ? array_values(array_intersect($p['jenis'], array(self::JENIS_BIASA, self::JENIS_KOMPLAIN)))
            : array(self::JENIS_BIASA, self::JENIS_KOMPLAIN);

        // Rentang: tiap baris disaring dengan TANGGAL TAHAP-nya sendiri (tanggal_tahap): Belum diterima = tanggal pesan,
        // Sudah Terima = tanggal terima, Sudah Buka = tanggal buka, Sudah Serah Terima = tanggal serah terima,
        // Sudah Verifikasi = tanggal verifikasi (cadangan tanggal pesan bila tanggal tahap tidak tercatat).
        $serah = $this->peta_serah();
        $rentang = array();
        $tab = array(self::POSISI_BELUM_DITERIMA => 0, self::POSISI_BELUM_HANGUS => 0, self::POSISI_BELUM_DIBUKA => 0, self::POSISI_SUDAH_DIBUKA => 0,
            self::POSISI_SUDAH_SERAH => 0, self::POSISI_SUDAH_VERIF => 0, self::TAB_SELESAI => 0);
        $kandidat = array();
        $perlu_terima = array();
        $perlu_verif = array();
        $dua_jenis = array(self::JENIS_BIASA, self::JENIS_KOMPLAIN);
        $jenis_lengkap = in_array(self::JENIS_BIASA, $jenis, true) && in_array(self::JENIS_KOMPLAIN, $jenis, true);
        foreach ($semua as $r) {
            $posisi = $this->hitung_posisi($r, $jenis);
            if ($posisi === null) continue;
            // Jenis retur (ekspedisi / komplain) baru diketahui SETELAH scan terima, jadi tab Belum Terima & Hangus TIDAK boleh
            // terpengaruh filter jenis: resi tanpa scan terima/buka apa pun (jenis apa pun) selalu Belum Terima, dan resi yang sudah
            // di-scan sebagai jenis lain (mis. komplain saat filter ekspedisi) bukan Belum Terima, melainkan tidak ikut jenis ini.
            // Bila kedua jenis dipilih (bawaan), posisi gabungan = $posisi: tidak perlu dihitung dua kali.
            $posisi_gabungan = $jenis_lengkap ? $posisi : $this->hitung_posisi($r, $dua_jenis);
            if ($posisi_gabungan === self::POSISI_BELUM_DITERIMA) {
                $posisi = self::POSISI_BELUM_DITERIMA;
            } elseif ($posisi === self::POSISI_BELUM_DITERIMA) {
                continue;
            }
            // Final di Jubelio: SEMUA barisnya SELESAI / DITOLAK (tanpa BARANG RETUR) = accounting sudah menyelesaikan / menolak
            // retur itu di Jubelio dan tidak bisa diubah lagi, jadi setara Sudah Verifikasi walau iresis tidak punya scan atau
            // catatan verifikasi (data lama). Jejak scan yang tidak ada TIDAK dibuatkan data palsu; dari_jubelio = 1 menandai
            // verifikasi yang hanya disimpulkan dari status Jubelio (kartu Progress & Excel menjelaskannya).
            $r->final_jubelio = 0;
            $r->dari_jubelio = 0;
            if ($r->ekstra && (int) $r->stm !== 0 && !((int) $r->stm & self::BIT_STATUS['BARANG RETUR'])) {
                $r->final_jubelio = 1;
                if ($posisi !== self::POSISI_SUDAH_VERIF) {
                    $r->dari_jubelio = 1;
                    $posisi = self::POSISI_SUDAH_VERIF;
                }
            }
            $r->tanggal_buka = ($r->bk_b || $r->bk_k) ? $this->_tanggal_buka($r, $jenis) : null;
            $kunci_serah = strtoupper((string) $r->no_resi);
            // Serah terima = cetak PERTAMA; cetak ulang tercatat terpisah (jumlah cetak + waktu cetak terakhir).
            $r->tgl_serah = isset($serah[$kunci_serah]) ? $serah[$kunci_serah]['awal'] : null;
            $r->serah_akhir = isset($serah[$kunci_serah]) ? $serah[$kunci_serah]['akhir'] : null;
            $r->serah_n = isset($serah[$kunci_serah]) ? $serah[$kunci_serah]['n'] : 0;
            // Kemungkinan lost scan: tercatat diterima tapi TIDAK ADA scan buka, padahal paket sudah melewati tahap berikutnya
            // (sudah dicetak serah terima, sudah diverifikasi accounting, atau retur sudah punya status SELESAI / DITOLAK di Jubelio).
            // Paket seperti itu tidak mungkin masih menunggu dibuka, jadi bukan lagi "Sudah Terima": pindah ke tahap terjauhnya
            // (verifikasi / Jubelio -> Sudah Verifikasi, serah terima -> Sudah Serah Terima). Scan buka yang hilang TIDAK dibuatkan data palsu.
            $r->lost_scan = 0;
            if ($posisi === self::POSISI_BELUM_DIBUKA) {
                $ada_verif = ((int) $r->vf === 1);
                $ada_jub = (((int) $r->stm & self::BIT_FINAL) !== 0);
                if ($ada_verif || $ada_jub) {
                    $r->lost_scan = 1;
                    if (!$ada_verif) $r->dari_jubelio = 1;
                    $posisi = self::POSISI_SUDAH_VERIF;
                } elseif ($r->tgl_serah !== null) {
                    $r->lost_scan = 1;
                    $posisi = self::POSISI_SUDAH_SERAH;
                }
            }
            // Sudah dibuka + pernah dicetak serah terima -> pindah ke tab Sudah Serah Terima.
            if ($posisi === self::POSISI_SUDAH_DIBUKA && $r->tgl_serah !== null) $posisi = self::POSISI_SUDAH_SERAH;
            // Belum diterima lebih dari UMUR_HANGUS hari -> tab Belum Terima (Hangus).
            if ($posisi === self::POSISI_BELUM_DITERIMA && (int) $r->umur_hari > self::UMUR_HANGUS) $posisi = self::POSISI_BELUM_HANGUS;
            $r->posisi = $posisi;
            // Tab tampilan: final di Jubelio (SELESAI / DITOLAK) -> tab Selesai; verifikasi lain (Jubelio masih BARANG RETUR) -> Sudah Verifikasi.
            $r->tab = ($posisi === self::POSISI_SUDAH_VERIF && $r->final_jubelio) ? self::TAB_SELESAI : $posisi;
            $r->tahap =$this->hitung_tahap($posisi, $r->tgl_serah !== null);
            // Data lama: sudah dibuka sebelum alur serah terima ada dan tidak punya catatan serah terima.
            $r->data_lama = ($r->tgl_serah === null && $r->tanggal_buka !== null && $r->tanggal_buka < self::SERAH_MULAI
                && ($posisi === self::POSISI_SUDAH_DIBUKA || $posisi === self::POSISI_SUDAH_VERIF));
            if ($posisi === self::POSISI_BELUM_DIBUKA) $perlu_terima[] = (string) $r->no_resi;
            // Baris tambahan tab Semua membawa tanggal verifikasi dari queri-nya sendiri (vf_at / ac_*): tidak perlu dibaca lagi.
            if ($posisi === self::POSISI_SUDAH_VERIF && !$r->ekstra) $perlu_verif[] = (string) $r->no_resi;
            $kandidat[] = $r;
        }
        // Tanggal terima & verifikasi tidak ada di query dasar (berat, di-cache): dibaca hanya untuk resi yang butuh.
        $tgl_terima = $this->_peta_tanggal($perlu_terima, $jenis, 'terima');
        $tgl_verif = $this->_peta_tanggal($perlu_verif, $jenis, 'verif');
        foreach ($kandidat as $r) {
            $k = strtoupper((string) $r->no_resi);
            switch ($r->posisi) {
                case self::POSISI_BELUM_DIBUKA: $t = isset($tgl_terima[$k]) ? $tgl_terima[$k] : null; break;
                case self::POSISI_SUDAH_DIBUKA: $t = $r->tanggal_buka; break;
                case self::POSISI_SUDAH_SERAH:  $t = $r->tgl_serah; break;
                case self::POSISI_SUDAH_VERIF:
                    $t = $r->ekstra ? $this->_tanggal_verif_baris($r, $jenis) : (isset($tgl_verif[$k]) ? $tgl_verif[$k] : null);
                    // Verifikasi yang hanya disimpulkan dari status Jubelio tidak punya tanggal: kolom '-' (tidak dikarang dari tanggal buka);
                    // penyaringan rentang tetap jalan lewat tanggal pesan (lihat $tgl_filter).
                    if (!$t && !$r->dari_jubelio) $t = $r->tanggal_buka;
                    break;
                default: $t = null;
            }
            $r->tanggal_tahap = $t ?: null;
            $tgl_filter = $t ?: $r->tanggal_pesan;
            if ($tgl_filter >= $p['start'] && $tgl_filter <= $p['end']) {
                $rentang[] = $r;
                // Hitungan tab hanya dari retur ekspedisi, supaya angka tab lain tidak berubah oleh baris tambahan tab Semua.
                if (!$r->ekstra) $tab[$r->tab]++;
            }
        }
        $total_rentang = count($rentang);
        // Angka tab Semua dan Selesai (resi final di Jubelio) hanya dihitung saat baris tambahan dimuat.
        $jumlah_semua = null;
        $jumlah_selesai = null;
        if ($pakai_ekstra) {
            $jumlah_selesai = 0;
            if ($mode_semua) $jumlah_semua = 0;
            foreach ($rentang as $r) {
                if (!($r->stm & $mask)) continue;
                if ($mode_semua) $jumlah_semua++;
                if ($r->tab === self::TAB_SELESAI) $jumlah_selesai++;
            }
        }

        $cari = mb_strtolower((string) $p['search']);
        $status = (!empty($p['status']) && isset($tab[$p['status']])) ? $p['status'] : '';
        $hasil = array();
        foreach ($rentang as $r) {
            if ($status !== '' && $r->tab !== $status) continue;
            if ($pakai_ekstra && !($r->stm & $mask)) continue;
            if ($cari !== '') {
                $gabung = mb_strtolower($r->no_resi . ' ' . $r->no_pesanan . ' ' . $r->kurir . ' ' . $r->marketplace . ' ' . $r->nama_toko);
                if (mb_strpos($gabung, $cari) === false) continue;
            }
            $hasil[] = $r;
        }
        $total_filter = count($hasil);

        // Kolom pengurutan. 'umur' = umur yang tampil di tabel (umur_tampil).
        $kol = $p['order'];
        $asc = ($p['dir'] === 'asc');
        if ($kol === 'umur') $kol = 'umur_tampil';
        $angka = in_array($kol, array('nilai', 'umur_hari', 'umur_tampil', 'tahap'), true);

        // Urut lewat array_multisort (kunci dihitung sekali): usort dengan closure untuk puluhan ribu baris memakan ~1 detik.
        // Kunci sama -> urut no_resi, arah mengikuti kolom (sama dengan perilaku usort sebelumnya).
        $kunci = array();
        $tie = array();
        foreach ($hasil as $r) {
            $kunci[] = $angka ? (float) $r->$kol : strtolower((string) $r->$kol);
            $tie[] = (string) $r->no_resi;
        }
        $arah = $asc ? SORT_ASC : SORT_DESC;
        array_multisort($kunci, $arah, $angka ? SORT_NUMERIC : SORT_STRING, $tie, $arah, SORT_STRING, $hasil);

        $rows = array_slice($hasil, (int) $p['offset'], (int) $p['limit']);

        return array($rows, $total_filter, $total_rentang, $tab, $waktu, $jumlah_semua, $jumlah_selesai, $opsi);
    }

    /** Tahap progres 0..4 dari posisi paket; serah terima hanya relevan untuk paket yang sudah dibuka dan belum diverifikasi. */
    public function hitung_tahap($posisi, $ada_serah)
    {
        switch ($posisi) {
            case self::POSISI_SUDAH_VERIF: return 4;
            case self::POSISI_SUDAH_SERAH: return 3;
            case self::POSISI_SUDAH_DIBUKA: return $ada_serah ? 3 : 2;
            case self::POSISI_BELUM_DIBUKA: return 1;
            default: return 0;
        }
    }

    /** "NAMA - ROLE - NOABSEN" (tbluser.name) -> "NOABSEN - NAMA - ROLE" (sama dengan serah terima paket cancel). */
    public function format_petugas($nama)
    {
        $nama = trim((string) $nama);
        $p = array_map('trim', explode(' - ', $nama));
        return count($p) >= 3 ? end($p) . ' - ' . $p[0] . ' - ' . $p[1] : $nama;
    }

    /** Tabel ada di DB arsip? (tabel baru baru ikut ke arsip setelah cek skema malam berikutnya.) */
    private function _tabel_arsip_ada($tabel)
    {
        static $cache = array();
        if (!isset($cache[$tabel])) {
            $n = $this->db->query(
                'SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
                array($this->_db_arsip(), $tabel)
            )->row();
            $cache[$tabel] = ((int) $n->n > 0);
        }
        return $cache[$tabel];
    }

    /** Skema yang perlu dibaca untuk $tabel: prod, plus arsip bila tabelnya sudah ada di sana. */
    /**
     * Syarat tambahan untuk membaca tblreturverifikasi dari arsip: resi yang masih punya baris di prod dibaca dari prod saja
     * (uncheck accounting di prod tidak boleh dikalahkan salinan arsip yang basi). Untuk skema prod hasilnya kosong.
     */
    private function _syarat_verif_arsip($sk, $kolom_resi)
    {
        $prod = '`' . $this->db->database . '`';
        if ($sk === $prod) return '';
        return " AND NOT EXISTS (SELECT 1 FROM {$prod}.tblreturverifikasi pv WHERE pv.no_resi = {$kolom_resi})";
    }

    private function _skema($tabel)
    {
        $skema = array('`' . $this->db->database . '`');
        if ($this->_tabel_arsip_ada($tabel)) $skema[] = '`' . $this->_db_arsip() . '`';
        return $skema;
    }

    /**
     * Peta resi (huruf besar) -> array('awal' => cetak pertama, 'akhir' => cetak terakhir, 'n' => jumlah cetak).
     * Tabel kecil, dibaca segar tiap permintaan (tidak ikut cache daftar). Arsip adalah salinan superset, jadi
     * jumlah cetak diambil yang terbesar (bukan dijumlah) supaya baris yang ada di prod dan arsip tidak dihitung dua kali.
     */
    public function peta_serah()
    {
        $peta = array();
        if (!$this->db->table_exists('tblretur_serah_terima')) return $peta;
        foreach ($this->_skema('tblretur_serah_terima') as $sk) {
            foreach ($this->db->query("SELECT UPPER(no_resi) r, MIN(tanggal_serah) a, MAX(tanggal_serah) z, COUNT(*) n FROM {$sk}.tblretur_serah_terima GROUP BY UPPER(no_resi)")->result() as $x) {
                if (!isset($peta[$x->r])) {
                    $peta[$x->r] = array('awal' => $x->a, 'akhir' => $x->z, 'n' => (int) $x->n);
                } else {
                    $peta[$x->r] = array(
                        'awal' => min($peta[$x->r]['awal'], $x->a), 'akhir' => max($peta[$x->r]['akhir'], $x->z),
                        'n' => max($peta[$x->r]['n'], (int) $x->n),
                    );
                }
            }
        }
        return $peta;
    }

    /**
     * Catat cetak serah terima: satu baris per resi per kali cetak (riwayat tidak ditimpa). cetak_ke = jumlah cetak
     * sebelumnya + 1; cetak ke-2 dan seterusnya bertanda is_ulang = 1 (cetak ulang).
     * @return int jumlah baris tercatat
     */
    public function catat_serah(array $resi, $id_user, $nama_user)
    {
        $resi = array_values(array_unique(array_filter(array_map('strval', $resi))));
        if (!$resi || !$this->db->table_exists('tblretur_serah_terima')) return 0;
        $now = date('Y-m-d H:i:s');
        $batch = 'SRH-' . date('ymd-His') . '-' . (int) $id_user;
        $petugas = $this->format_petugas($nama_user);
        $sudah = $this->peta_serah();
        $baris = array();
        foreach ($resi as $r) {
            $n = isset($sudah[strtoupper($r)]) ? (int) $sudah[strtoupper($r)]['n'] : 0;
            $baris[] = array('no_resi' => $r, 'tanggal_serah' => $now, 'id_pegawai' => (int) $id_user,
                'petugas' => $petugas, 'batch' => $batch, 'cetak_ke' => $n + 1, 'is_ulang' => $n > 0 ? 1 : 0);
        }
        $this->db->trans_start();
        $this->db->insert_batch('tblretur_serah_terima', $baris);
        $this->db->trans_complete();
        return $this->db->trans_status() ? count($baris) : 0;
    }

    /**
     * Hasil Buka Retur khusus RETUR KOMPLAIN (is_komplain = 1) untuk sekumpulan resi: kategori ke mana barangnya
     * (REJECT, BUKAN_BARANG_KITA, KE_DISPLAY, dst) beserta total qty. Prod + arsip, baris yang sama tidak dihitung dua kali.
     * Hanya membaca.
     *
     * @return array resi(huruf besar) => array(status_detail_buka => total qty)
     */
    public function hasil_buka_komplain(array $resi, array $jenis = null)
    {
        $out = array();
        $resi = array_values(array_unique(array_map('strval', $resi)));
        if (!$resi) return $out;
        // Jenis retur yang dibaca: default hanya komplain; Daftar Retur memakai filter jenis layar (biasa dan/atau komplain).
        $kond = 'is_komplain = 1';
        if ($jenis !== null) {
            $k = array();
            if (in_array(self::JENIS_BIASA, $jenis, true)) $k[] = '(is_komplain IS NULL OR is_komplain = 0)';
            if (in_array(self::JENIS_KOMPLAIN, $jenis, true)) $k[] = 'is_komplain = 1';
            $kond = $k ? '(' . implode(' OR ', $k) . ')' : '1=0';
        }
        $dilihat = array();   // id_bukaretur yang sudah dihitung
        foreach (array_chunk($resi, 500) as $grup) {
            $in = implode(',', array_map(array($this->db, 'escape'), $grup));
            foreach ($this->_skema('tblbukaretur') as $sk) {
                foreach ($this->db->query("SELECT id_bukaretur, resi_buka, status_detail_buka, qty FROM {$sk}.tblbukaretur
                    WHERE resi_buka IN ({$in}) AND {$kond}")->result() as $x) {
                    if (isset($dilihat[$x->id_bukaretur])) continue;
                    $dilihat[$x->id_bukaretur] = true;
                    $k = strtoupper((string) $x->resi_buka);
                    $st = trim((string) $x->status_detail_buka);
                    if ($st === '') $st = '-';
                    $out[$k][$st] = (isset($out[$k][$st]) ? $out[$k][$st] : 0) + (int) $x->qty;
                }
            }
        }
        return $out;
    }

    /**
     * Rincian tiap tahap untuk sekumpulan resi (kartu progres & Excel): tanggal-jam + petugas.
     * Dibaca langsung dari tabel sumber (prod + arsip), hanya untuk resi yang diminta.
     *   terima = scan Terima Retur PERTAMA (tblresiretur), buka = scan Buka Retur TERAKHIR (tblbukaretur),
     *   serah = cetak serah terima TERAKHIR (tblretur_serah_terima),
     *   verif = Verifikasi Retur (tblreturverifikasi); bila tidak ada, ACC Accounting > Returan Buka (tblbukaretur.status_acc).
     *
     * @return array resi(huruf besar) => array(terima|buka|serah|verif => array('t' => 'Y-m-d H:i:s', 'p' => 'NOABSEN - NAMA - ROLE') atau null)
     */
    public function detail_progress(array $resi, array $jenis)
    {
        $out = array();
        $resi = array_values(array_unique(array_map('strval', $resi)));
        if (!$resi) return $out;

        $kond = array();
        if (in_array(self::JENIS_BIASA, $jenis, true)) $kond[] = '(is_komplain IS NULL OR is_komplain = 0)';
        if (in_array(self::JENIS_KOMPLAIN, $jenis, true)) $kond[] = 'is_komplain = 1';
        $kond = $kond ? '(' . implode(' OR ', $kond) . ')' : '1=0';

        $mentah = array('terima' => array(), 'buka' => array(), 'acc' => array(), 'serah' => array(), 'serah_akhir' => array(), 'verif' => array());
        $serah_id = array();   // id_serah yang sudah dihitung (baris prod & arsip yang sama tidak dihitung dua kali)
        $simpan = function ($jenis_data, $resi_x, $t, $id, $teks = null, $pilih_awal = false) use (&$mentah) {
            $k = strtoupper((string) $resi_x);
            if ($t === null || $t === '') return;
            $lama = isset($mentah[$jenis_data][$k]) ? $mentah[$jenis_data][$k] : null;
            if ($lama === null || ($pilih_awal ? $t < $lama['t'] : $t > $lama['t'])) {
                $mentah[$jenis_data][$k] = array('t' => $t, 'id' => $id, 'teks' => $teks);
            }
        };
        $ada_serah = $this->db->table_exists('tblretur_serah_terima');

        foreach (array_chunk($resi, 500) as $grup) {
            $in = implode(',', array_map(array($this->db, 'escape'), $grup));
            foreach ($this->_skema('tblresiretur') as $sk) {
                foreach ($this->db->query("SELECT noresi, tanggal_resiretur t, id_pegawai p FROM {$sk}.tblresiretur WHERE noresi IN ({$in}) AND {$kond}")->result() as $x) {
                    $simpan('terima', $x->noresi, $x->t, $x->p, null, true);
                }
            }
            foreach ($this->_skema('tblbukaretur') as $sk) {
                foreach ($this->db->query("SELECT resi_buka, COALESCE(tanggal_buka_retur, created_at) t, id_pegawai p, status_acc, acc_by, updated_at FROM {$sk}.tblbukaretur WHERE resi_buka IN ({$in}) AND {$kond}")->result() as $x) {
                    $simpan('buka', $x->resi_buka, $x->t, $x->p);
                    if ((int) $x->status_acc === 1) $simpan('acc', $x->resi_buka, $x->updated_at, $x->acc_by);
                }
            }
            if ($ada_serah) {
                foreach ($this->_skema('tblretur_serah_terima') as $sk) {
                    foreach ($this->db->query("SELECT id_serah, no_resi, tanggal_serah t, id_pegawai p, petugas FROM {$sk}.tblretur_serah_terima WHERE no_resi IN ({$in})")->result() as $x) {
                        $simpan('serah', $x->no_resi, $x->t, $x->p, $x->petugas, true);         // cetak pertama = serah terima
                        $simpan('serah_akhir', $x->no_resi, $x->t, $x->p, $x->petugas);          // cetak terakhir
                        $serah_id[strtoupper((string) $x->no_resi)][(int) $x->id_serah] = true;
                    }
                }
            }
            foreach ($this->_skema('tblreturverifikasi') as $sk) {
                foreach ($this->db->query("SELECT no_resi, verified_at t, verified_by p FROM {$sk}.tblreturverifikasi WHERE no_resi IN ({$in}) AND verified = 1" . $this->_syarat_verif_arsip($sk, $sk . '.tblreturverifikasi.no_resi'))->result() as $x) {
                    $simpan('verif', $x->no_resi, $x->t, $x->p);
                }
            }
        }

        // Nama petugas (tbluser.id_user; kolom id_pegawai di tabel retur menyimpan id_user).
        $ids = array();
        foreach ($mentah as $per) foreach ($per as $d) if (!empty($d['id'])) $ids[(int) $d['id']] = true;
        $nama = array();
        if ($ids) {
            foreach ($this->db->query('SELECT id_user, name FROM tbluser WHERE id_user IN (' . implode(',', array_keys($ids)) . ')')->result() as $u) {
                $nama[(int) $u->id_user] = $this->format_petugas($u->name);
            }
        }
        $isi = function ($d) use ($nama) {
            if (!$d) return null;
            $p = ($d['teks'] !== null && $d['teks'] !== '') ? $d['teks'] : (isset($nama[(int) $d['id']]) ? $nama[(int) $d['id']] : null);
            return array('t' => $d['t'], 'p' => $p);
        };
        foreach ($resi as $r) {
            $k = strtoupper($r);
            $verif = isset($mentah['verif'][$k]) ? $mentah['verif'][$k] : (isset($mentah['acc'][$k]) ? $mentah['acc'][$k] : null);
            $serah = $isi(isset($mentah['serah'][$k]) ? $mentah['serah'][$k] : null);
            if ($serah) {
                $serah['n'] = isset($serah_id[$k]) ? count($serah_id[$k]) : 1;
                $serah['akhir'] = $isi(isset($mentah['serah_akhir'][$k]) ? $mentah['serah_akhir'][$k] : null);
            }
            $out[$k] = array(
                'terima' => $isi(isset($mentah['terima'][$k]) ? $mentah['terima'][$k] : null),
                'buka'   => $isi(isset($mentah['buka'][$k]) ? $mentah['buka'][$k] : null),
                'serah'  => $serah,
                'verif'  => $isi($verif),
            );
        }
        return $out;
    }

    /**
     * Detail lengkap SATU resi untuk drawer "klik baris" Daftar Retur Penjualan. Hanya membaca, dibaca langsung dari tabel
     * (tidak lewat cache daftar) sehingga selalu terbaru. Prod + arsip digabung (arsip superset; baris yang sama dibuang
     * berdasarkan primary key).
     *
     * @return array|null NULL bila resi tidak ada di tblreturjubelio maupun tabel scan retur
     */
    public function detail_resi($resi)
    {
        $resi = trim((string) $resi);
        if ($resi === '') return null;
        $e = $this->db->escape($resi);
        $jenis_semua = array(self::JENIS_BIASA, self::JENIS_KOMPLAIN);

        // 1. Baris pesanan dari Jubelio (barang yang diretur menurut marketplace).
        $jub = $this->db->query("SELECT sku, qty, amount, no_pesanan, marketplace, nama_toko, kurir, status_jubelio, status_retur, tanggal_retur
            FROM tblreturjubelio WHERE no_resi = {$e} ORDER BY id_jubelio")->result_array();

        // 2. Data resi asal (tblprintresi): tanggal pesan/kirim/retur/selesai + status pesanan.
        $cetak = null;
        foreach ($this->_skema('tblprintresi') as $sk) {
            $r = $this->db->query("SELECT status_pesanan, tanggal_pesan, tanggal_pengiriman, tanggal_retur, tanggal_selesai, tanggal_pencairan, nilai_pesanan, toko
                FROM {$sk}.tblprintresi WHERE noresi = {$e} LIMIT 1")->row_array();
            if ($r) { $cetak = $r; break; }
        }

        // 3. Scan Terima Retur, 4. Buka Retur per SKU (prod + arsip, dedupe PK), 5. serah terima, 6. verifikasi.
        $terima = array(); $buka = array(); $serah = array(); $verif = array();
        foreach ($this->_skema('tblresiretur') as $sk) {
            foreach ($this->db->query("SELECT id_resiretur, tanggal_resiretur, id_pegawai, is_komplain, status_detail, status_retur
                FROM {$sk}.tblresiretur WHERE noresi = {$e}")->result_array() as $x) {
                $terima[(int) $x['id_resiretur']] = $x;
            }
        }
        foreach ($this->_skema('tblbukaretur') as $sk) {
            foreach ($this->db->query("SELECT id_bukaretur, status_detail_buka, sku, qty, sku_pergantian, alasan_ditolak, harga, is_komplain, sumber_input,
                    hasil_scan_buka, COALESCE(tanggal_buka_retur, created_at) AS waktu, id_pegawai, status_acc, acc_by, updated_at
                FROM {$sk}.tblbukaretur WHERE resi_buka = {$e} ORDER BY id_bukaretur")->result_array() as $x) {
                $buka[(int) $x['id_bukaretur']] = $x;
            }
        }
        if ($this->db->table_exists('tblretur_serah_terima')) {
            foreach ($this->_skema('tblretur_serah_terima') as $sk) {
                foreach ($this->db->query("SELECT id_serah, tanggal_serah, id_pegawai, petugas, cetak_ke, is_ulang
                    FROM {$sk}.tblretur_serah_terima WHERE no_resi = {$e}")->result_array() as $x) {
                    $serah[(int) $x['id_serah']] = $x;
                }
            }
        }
        foreach ($this->_skema('tblreturverifikasi') as $sk) {
            foreach ($this->db->query("SELECT id, verified, catatan, verified_by, verified_at
                FROM {$sk}.tblreturverifikasi WHERE no_resi = {$e} AND verified = 1" . $this->_syarat_verif_arsip($sk, $sk . '.tblreturverifikasi.no_resi'))->result_array() as $x) {
                $verif[(int) $x['id']] = $x;
            }
        }

        if (!$jub && !$terima && !$buka) return null;

        // Nama petugas (kolom id_pegawai / acc_by / verified_by menyimpan tbluser.id_user).
        $ids = array();
        foreach ($terima as $x) $ids[(int) $x['id_pegawai']] = true;
        foreach ($buka as $x) { $ids[(int) $x['id_pegawai']] = true; if (!empty($x['acc_by'])) $ids[(int) $x['acc_by']] = true; }
        foreach ($serah as $x) $ids[(int) $x['id_pegawai']] = true;
        foreach ($verif as $x) if (!empty($x['verified_by'])) $ids[(int) $x['verified_by']] = true;
        unset($ids[0]);
        $nama = array();
        if ($ids) {
            foreach ($this->db->query('SELECT id_user, name FROM tbluser WHERE id_user IN (' . implode(',', array_keys($ids)) . ')')->result() as $u) {
                $nama[(int) $u->id_user] = $this->format_petugas($u->name);
            }
        }
        $orang = function ($id) use ($nama) { return ($id && isset($nama[(int) $id])) ? $nama[(int) $id] : null; };

        // Nama SKU + rak (tblsku.id_sku = kode SKU). Gabungan SKU dari Jubelio dan Buka Retur.
        $kode = array();
        foreach ($jub as $x) if ((string) $x['sku'] !== '') $kode[(string) $x['sku']] = true;
        foreach ($buka as $x) {
            if ((string) $x['sku'] !== '') $kode[(string) $x['sku']] = true;
            if ((string) $x['sku_pergantian'] !== '') $kode[(string) $x['sku_pergantian']] = true;
        }
        $info_sku = array();
        if ($kode) {
            $in = implode(',', array_map(array($this->db, 'escape'), array_keys($kode)));
            foreach ($this->db->query("SELECT id_sku, no_rak, link_foto, foto_lokal FROM tblsku WHERE id_sku IN ({$in})")->result_array() as $s) {
                $info_sku[strtoupper((string) $s['id_sku'])] = $s;
            }
        }
        $sku_info = function ($k) use ($info_sku) {
            $s = isset($info_sku[strtoupper((string) $k)]) ? $info_sku[strtoupper((string) $k)] : null;
            return array(
                'rak'  => $s ? (string) $s['no_rak'] : null,
                'foto' => $s ? foto_sku_img($s['link_foto'], $s['foto_lokal'], 'class="dd-foto" loading="lazy" alt=""') : '',
            );
        };

        // Barang yang diretur menurut Jubelio (jumlah qty per SKU).
        $barang_jub = array();
        foreach ($jub as $x) {
            $barang_jub[] = array(
                'sku' => (string) $x['sku'], 'rak' => $sku_info($x['sku'])['rak'], 'foto' => $sku_info($x['sku'])['foto'],
                'qty' => (int) $x['qty'], 'nilai' => (float) $x['amount'], 'status' => (string) $x['status_retur'], 'status_jubelio' => (string) $x['status_jubelio'],
            );
        }

        // Hasil Buka Retur per SKU: ke mana barangnya (KE_DISPLAY / BUKAN_RETUR / REJECT / dll).
        $hasil_buka = array();
        $rekap_status = array();   // status_detail_buka => total qty
        foreach ($buka as $x) {
            $st = (string) $x['status_detail_buka'];
            $rekap_status[$st] = (isset($rekap_status[$st]) ? $rekap_status[$st] : 0) + (int) $x['qty'];
            $si = $sku_info($x['sku']);
            $hasil_buka[] = array(
                'sku' => (string) $x['sku'], 'rak' => $si['rak'], 'foto' => $si['foto'],
                'qty' => (int) $x['qty'], 'status' => $st,
                'pergantian' => (string) $x['sku_pergantian'] !== '' ? (string) $x['sku_pergantian'] : null,
                'pergantian_foto' => (string) $x['sku_pergantian'] !== '' ? $sku_info($x['sku_pergantian'])['foto'] : '',
                'alasan' => (string) $x['alasan_ditolak'] !== '' ? (string) $x['alasan_ditolak'] : null,
                'harga' => $x['harga'] !== null ? (float) $x['harga'] : null,
                'jenis' => (int) $x['is_komplain'] === 1 ? self::JENIS_KOMPLAIN : self::JENIS_BIASA,
                'sumber' => (string) $x['sumber_input'],
                'waktu' => $x['waktu'], 'petugas' => $orang($x['id_pegawai']),
                'acc' => (int) $x['status_acc'] === 1, 'acc_oleh' => $orang($x['acc_by']), 'acc_waktu' => (int) $x['status_acc'] === 1 ? $x['updated_at'] : null,
            );
        }

        // Rincian tahap (pakai logika yang sama dengan kolom Progress).
        $pr = $this->detail_progress(array($resi), $jenis_semua);
        $pr = isset($pr[strtoupper($resi)]) ? $pr[strtoupper($resi)] : array('terima' => null, 'buka' => null, 'serah' => null, 'verif' => null);
        $tahap = $pr['verif'] ? 4 : ($pr['serah'] ? 3 : ($pr['buka'] ? 2 : ($pr['terima'] ? 1 : 0)));

        $scan_terima = array();
        foreach ($terima as $x) {
            $scan_terima[] = array(
                'waktu' => $x['tanggal_resiretur'], 'petugas' => $orang($x['id_pegawai']),
                'jenis' => (int) $x['is_komplain'] === 1 ? self::JENIS_KOMPLAIN : self::JENIS_BIASA,
                'status' => (string) $x['status_retur'], 'detail' => (string) $x['status_detail'],
            );
        }
        usort($scan_terima, function ($a, $b) { return strcmp((string) $a['waktu'], (string) $b['waktu']); });

        $cetak_serah = array();
        foreach ($serah as $x) {
            $cetak_serah[] = array('waktu' => $x['tanggal_serah'], 'petugas' => ($x['petugas'] !== null && $x['petugas'] !== '') ? (string) $x['petugas'] : $orang($x['id_pegawai']),
                'cetak_ke' => (int) $x['cetak_ke'], 'ulang' => (int) $x['is_ulang'] === 1);
        }
        usort($cetak_serah, function ($a, $b) { return strcmp((string) $a['waktu'], (string) $b['waktu']); });

        $verifikasi = array();
        foreach ($verif as $x) {
            $verifikasi[] = array('waktu' => $x['verified_at'], 'petugas' => $orang($x['verified_by']), 'catatan' => (string) $x['catatan']);
        }

        // Komplain CS yang terkait resi ini.
        $komplain = $this->db->query("SELECT id_complain, kategori_komplain, status_komplain, tgl_komplain, hasil_investigasi, nominal_total
            FROM tblcs_complain WHERE no_resi = {$e} AND is_deleted = 0 ORDER BY id_complain")->result_array();

        $j0 = $jub ? $jub[0] : array();
        $nilai = 0; $qty = 0;
        foreach ($jub as $x) { $nilai += (float) $x['amount']; $qty += (int) $x['qty']; }
        $stat = array();
        foreach ($jub as $x) if ((string) $x['status_retur'] !== '') $stat[(string) $x['status_retur']] = true;

        return array(
            'resi' => $resi,
            'no_pesanan' => isset($j0['no_pesanan']) ? (string) $j0['no_pesanan'] : '',
            'marketplace' => isset($j0['marketplace']) ? (string) $j0['marketplace'] : '',
            'toko' => isset($j0['nama_toko']) ? (string) $j0['nama_toko'] : ($cetak ? (string) $cetak['toko'] : ''),
            'kurir' => isset($j0['kurir']) ? (string) $j0['kurir'] : '',
            'status_jubelio' => array_keys($stat),
            'qty_total' => $qty, 'nilai_total' => $nilai,
            'tanggal' => array(
                'pesan' => $cetak ? $cetak['tanggal_pesan'] : null, 'kirim' => $cetak ? $cetak['tanggal_pengiriman'] : null,
                'retur' => $cetak ? $cetak['tanggal_retur'] : null, 'selesai' => $cetak ? $cetak['tanggal_selesai'] : null,
                'cair' => $cetak ? $cetak['tanggal_pencairan'] : null, 'retur_jubelio' => isset($j0['tanggal_retur']) ? $j0['tanggal_retur'] : null,
            ),
            'status_pesanan' => $cetak ? (string) $cetak['status_pesanan'] : null,
            'tahap' => $tahap, 'tahap_nama' => self::TAHAP_NAMA[$tahap],
            'progress' => $pr,
            'barang_jubelio' => $barang_jub,
            'hasil_buka' => $hasil_buka,
            'rekap_status' => $rekap_status,
            'scan_terima' => $scan_terima,
            'serah' => $cetak_serah,
            'verifikasi' => $verifikasi,
            'komplain' => $komplain,
        );
    }

    /**
     * Tanggal tahap untuk sekumpulan resi: 'terima' = scan Terima Retur PERTAMA, 'verif' = verifikasi accounting
     * (tblreturverifikasi.verified_at; bila tidak ada, ACC Returan Buka = tblbukaretur.updated_at saat status_acc = 1).
     * @return array resi(huruf besar) => 'Y-m-d H:i:s'
     */
    private function _peta_tanggal(array $resi, array $jenis, $untuk)
    {
        $peta = array();
        $resi = array_values(array_unique($resi));
        if (!$resi) return $peta;

        $kond = array();
        if (in_array(self::JENIS_BIASA, $jenis, true)) $kond[] = '(is_komplain IS NULL OR is_komplain = 0)';
        if (in_array(self::JENIS_KOMPLAIN, $jenis, true)) $kond[] = 'is_komplain = 1';
        $kond = $kond ? '(' . implode(' OR ', $kond) . ')' : '1=0';

        $isi = function (&$tujuan, $resi_x, $t, $awal) {
            $k = strtoupper((string) $resi_x);
            if ($t === null || $t === '') return;
            if (!isset($tujuan[$k]) || ($awal ? $t < $tujuan[$k] : $t > $tujuan[$k])) $tujuan[$k] = $t;
        };
        $acc = array();
        foreach (array_chunk($resi, 500) as $grup) {
            $in = implode(',', array_map(array($this->db, 'escape'), $grup));
            if ($untuk === 'terima') {
                foreach ($this->_skema('tblresiretur') as $sk) {
                    foreach ($this->db->query("SELECT noresi, MIN(tanggal_resiretur) t FROM {$sk}.tblresiretur WHERE noresi IN ({$in}) AND {$kond} GROUP BY noresi")->result() as $x) {
                        $isi($peta, $x->noresi, $x->t, true);
                    }
                }
            } else {
                foreach ($this->_skema('tblreturverifikasi') as $sk) {
                    foreach ($this->db->query("SELECT no_resi, MAX(verified_at) t FROM {$sk}.tblreturverifikasi WHERE no_resi IN ({$in}) AND verified = 1" . $this->_syarat_verif_arsip($sk, $sk . '.tblreturverifikasi.no_resi') . " GROUP BY no_resi")->result() as $x) {
                        $isi($peta, $x->no_resi, $x->t, false);
                    }
                }
                foreach ($this->_skema('tblbukaretur') as $sk) {
                    foreach ($this->db->query("SELECT resi_buka, MAX(updated_at) t FROM {$sk}.tblbukaretur WHERE resi_buka IN ({$in}) AND status_acc = 1 AND {$kond} GROUP BY resi_buka")->result() as $x) {
                        $isi($acc, $x->resi_buka, $x->t, false);
                    }
                }
            }
        }
        foreach ($acc as $k => $t) if (!isset($peta[$k])) $peta[$k] = $t;
        return $peta;
    }

    // ==================== CEK STATUS JUBELIO (tab Belum Terima & Sudah Verifikasi) ====================

    /** Tabel jejak perubahan status oleh cek_status_retur_jubelio (dibuat saat pertama dipakai; satu baris per resi+pesanan yang diubah). */
    private function _pastikan_tabel_log_cek()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tblretur_cek_status_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id VARCHAR(40) NOT NULL,
            waktu DATETIME NOT NULL,
            tab VARCHAR(30) NULL,
            no_resi VARCHAR(100) NOT NULL,
            no_pesanan VARCHAR(100) NOT NULL,
            status_jubelio_api VARCHAR(60) NULL,
            status_retur_lama VARCHAR(100) NULL,
            status_retur_baru VARCHAR(100) NULL,
            status_jubelio_lama VARCHAR(100) NULL,
            status_pesanan_lama VARCHAR(100) NULL,
            status_pesanan_baru VARCHAR(100) NULL,
            baris_retur_berubah INT NOT NULL DEFAULT 0,
            printresi_berubah TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_resi (no_resi),
            KEY idx_run (run_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
    }

    /**
     * Kandidat cek status Jubelio: pesanan pada tab Belum Terima (+ Hangus) dan Sudah Verifikasi yang masih BARANG RETUR.
     * Memakai get_list() supaya isi tab persis sama dengan yang dilihat user. BACA SAJA.
     *
     * @return array daftar array('no_resi','no_pesanan','tab','marketplace','nama_toko','status_pesanan')
     */
    public function kandidat_cek_status()
    {
        $jenis = array(self::JENIS_BIASA, self::JENIS_KOMPLAIN);
        $hasil = array();
        $pertama = true;
        foreach (array(self::POSISI_BELUM_DITERIMA, self::POSISI_BELUM_HANGUS, self::POSISI_SUDAH_VERIF) as $tab) {
            list($rows) = $this->get_list(array(
                'start' => '2000-01-01 00:00:00', 'end' => '2999-12-31 23:59:59', 'status' => $tab, 'search' => '',
                'segarkan' => $pertama, 'jenis' => $jenis, 'order' => 'umur', 'dir' => 'desc', 'offset' => 0, 'limit' => PHP_INT_MAX,
            ));
            $pertama = false;
            foreach ($rows as $r) $hasil[(string) $r->no_resi] = array('tab' => $tab, 'row' => $r);
        }
        if (!$hasil) return array();

        // Pesanan (bisa lebih dari satu per resi) yang masih BARANG RETUR + status_pesanan di tblprintresi.
        $out = array();
        foreach (array_chunk(array_keys($hasil), 500) as $potong) {
            $in = implode(',', array_fill(0, count($potong), '?'));
            $q = $this->db->query(
                "SELECT j.no_resi, j.no_pesanan, MAX(j.marketplace) mp, MAX(j.nama_toko) toko,
                        (SELECT p.status_pesanan FROM tblprintresi p WHERE p.noresi = CONVERT(j.no_resi USING latin1) LIMIT 1) st_p
                 FROM tblreturjubelio j
                 WHERE j.no_resi IN ($in) AND j.status_retur = 'BARANG RETUR' AND j.no_pesanan <> ''
                 GROUP BY j.no_resi, j.no_pesanan", $potong
            )->result();
            foreach ($q as $x) {
                $out[] = array(
                    'no_resi' => (string) $x->no_resi, 'no_pesanan' => (string) $x->no_pesanan,
                    'tab' => $hasil[(string) $x->no_resi]['tab'], 'marketplace' => (string) $x->mp, 'nama_toko' => (string) $x->toko,
                    'status_pesanan' => (string) $x->st_p,
                );
            }
        }
        return $out;
    }

    /**
     * Terapkan hasil cek Jubelio. Hanya pesanan yang di Jubelio COMPLETED yang diubah:
     *   - tblreturjubelio: baris resi+pesanan itu yang masih 'BARANG RETUR' -> 'SELESAI (PESANAN COMPLETED)' (status_jubelio -> COMPLETED).
     *     Baris yang sudah berstatus final (SELESAI / DITOLAK / SELESAI (PESANAN COMPLETED)) TIDAK disentuh.
     *   - tblprintresi.status_pesanan RETURNED -> COMPLETED, hanya bila setelah itu resi tidak punya baris BARANG RETUR lagi.
     * Status Jubelio selain COMPLETED (RETURNED dst.) tidak mengubah apa pun. Tiap perubahan dicatat di tblretur_cek_status_log.
     *
     * @param array  $items  tiap elemen: no_resi, no_pesanan, tab, status_jubelio (internal_status dari API)
     * @param bool   $kering true = hanya hitung, tidak menulis
     * @return array ringkasan + daftar perubahan
     */
    public function terapkan_cek_status(array $items, $run_id, $kering = true)
    {
        $this->_pastikan_tabel_log_cek();
        $now = date('Y-m-d H:i:s');
        $ringkas = array('diperiksa' => 0, 'completed' => 0, 'diubah' => 0, 'baris_retur' => 0, 'printresi' => 0, 'dilewati' => 0, 'perubahan' => array());
        foreach ($items as $it) {
            $resi = trim((string) (isset($it['no_resi']) ? $it['no_resi'] : ''));
            $psn  = trim((string) (isset($it['no_pesanan']) ? $it['no_pesanan'] : ''));
            $stj  = strtoupper(trim((string) (isset($it['status_jubelio']) ? $it['status_jubelio'] : '')));
            if ($resi === '' || $psn === '') continue;
            $ringkas['diperiksa']++;
            if ($stj !== 'COMPLETED') continue;
            $ringkas['completed']++;

            $lama = $this->db->query(
                "SELECT COUNT(*) n, MAX(status_jubelio) sj FROM tblreturjubelio WHERE no_resi = ? AND no_pesanan = ? AND status_retur = 'BARANG RETUR'",
                array($resi, $psn)
            )->row();
            if ((int) $lama->n === 0) { $ringkas['dilewati']++; continue; }   // sudah final / berubah sejak kandidat dibuat
            $p_lama = $this->db->query('SELECT status_pesanan FROM tblprintresi WHERE noresi = ? LIMIT 1', array($resi))->row();
            $st_lama = $p_lama ? (string) $p_lama->status_pesanan : null;

            $baris = (int) $lama->n;
            $print_ubah = 0;
            if (!$kering) {
                $this->db->trans_start();
                $this->db->query(
                    "UPDATE tblreturjubelio SET status_retur = ?, status_jubelio = 'COMPLETED'
                     WHERE no_resi = ? AND no_pesanan = ? AND status_retur = 'BARANG RETUR'",
                    array(self::STATUS_COMPLETED, $resi, $psn)
                );
                $baris = (int) $this->db->affected_rows();
                $sisa = $this->db->query("SELECT COUNT(*) n FROM tblreturjubelio WHERE no_resi = ? AND status_retur = 'BARANG RETUR'", array($resi))->row();
                if ((int) $sisa->n === 0 && $p_lama && strtoupper(trim((string) $st_lama)) === 'RETURNED') {
                    $this->db->query(
                        "UPDATE tblprintresi SET status_pesanan = 'COMPLETED', modified_at = ?, modified_by = 'cek_status_retur_jubelio'
                         WHERE noresi = ? AND UPPER(TRIM(status_pesanan)) = 'RETURNED'", array($now, $resi)
                    );
                    $print_ubah = (int) $this->db->affected_rows() > 0 ? 1 : 0;
                }
                $this->db->query(
                    "INSERT INTO tblretur_cek_status_log (run_id, waktu, tab, no_resi, no_pesanan, status_jubelio_api, status_retur_lama, status_retur_baru,
                        status_jubelio_lama, status_pesanan_lama, status_pesanan_baru, baris_retur_berubah, printresi_berubah)
                     VALUES (?, ?, ?, ?, ?, ?, 'BARANG RETUR', ?, ?, ?, ?, ?, ?)",
                    array($run_id, $now, isset($it['tab']) ? $it['tab'] : null, $resi, $psn, $stj, self::STATUS_COMPLETED,
                        $lama->sj, $st_lama, $print_ubah ? 'COMPLETED' : $st_lama, $baris, $print_ubah)
                );
                $this->db->trans_complete();
                if (!$this->db->trans_status()) { $ringkas['dilewati']++; continue; }
            }
            $ringkas['diubah']++;
            $ringkas['baris_retur'] += $baris;
            $ringkas['printresi'] += $print_ubah;
            $ringkas['perubahan'][] = array(
                'tab' => isset($it['tab']) ? $it['tab'] : '', 'no_resi' => $resi, 'no_pesanan' => $psn,
                'status_retur_lama' => 'BARANG RETUR', 'status_retur_baru' => self::STATUS_COMPLETED,
                'status_pesanan_lama' => $st_lama, 'status_pesanan_baru' => $print_ubah ? 'COMPLETED' : $st_lama, 'baris_retur' => $baris,
            );
        }
        return $ringkas;
    }
}
