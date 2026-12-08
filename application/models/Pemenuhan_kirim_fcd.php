<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Pemenuhan Kirim Harian (menu Tim Monitoring).
 *
 * Menghitung, untuk satu tanggal D dan satu titik waktu "per jam" (sekarang
 * untuk hari ini, 23.59.59 untuk hari yang sudah lewat), berapa resi wajib
 * keluar hari itu dan sampai tahap mana resi-resi itu sudah diproses.
 * Aturan lengkap dan hasil verifikasinya ada di docs/PEMENUHAN_KIRIM_HARIAN.md.
 *
 * Ringkasnya (standar operasional = standar MP + tambahan TikTok). Batas kirim
 * MP menandai pembeli sudah bayar: pesanan pagi yang baru dibayar sore
 * batas kirimnya besok, jadi belum wajib hari ini.
 *  - Wajib keluar hari D = sisa hari sebelumnya yang batas kirimnya D (atau D-1,
 *      belum lewat 24 jam)
 *    + resi hari D yang batas kirim MP-nya ≤ D (semua MP)
 *    + pesanan TikTok 12.00–15.00 hari D yang batas kirim MP-nya D+1 dan resinya
 *      sudah masuk IRESIS paling lambat D 15.50 (bayar sesudah 15.00 → resi baru
 *      terproses sesudah itu → boleh besok).
 *    Resi tanpa batas kirim (Lazada, reseller): batas = hari pesan bila pesanan
 *    s/d 12.00, selain itu besoknya.
 *  - Resi yang lewat lebih dari 24 jam dari batas kirim (batas ≤ D-2) otomatis
 *    dibatalkan MP, jadi tidak dihitung sama sekali.
 *  - Cancel (CANCELED / REQUEST_CANCEL / batal = 1, atau tercatat di Daftar
 *    Cancel Order `tblcancelorder`) keluar dari semua angka.
 *  - Pesanan "kilat" Shopee (no_pesanan 22 karakter, bukan 17 seperti biasa)
 *    difulfill Shopee sendiri dan tidak pernah lewat picking IRESIS — keluar
 *    dari semua angka juga (sejak 1 Okt 2026).
 *  - "Sudah keluar" = ada scan HO, atau status MP SHIPPED / COMPLETED /
 *    RETURNED tanpa scan HO (status itu baru berubah sesudah HO).
 *  - Tahap bertingkat: yang sudah keluar pasti terhitung sudah packer dan
 *    picker; yang sudah packer pasti terhitung sudah picker.
 *
 * Hasil disimpan di berkas cache sebentar supaya banyak layar yang membuka
 * menu ini bersamaan tetap hanya memicu satu hitungan per menit.
 */
class Pemenuhan_kirim_fcd extends CI_Model
{
    /** Jendela resi sisa yang dibaca (resi lebih tua pasti sudah lewat 24 jam dari batas kirim). */
    const HARI_SISA = 7;

    const JAM_WAJIB_SEMUA_MP = '12:00:00';
    const JAM_WAJIB_TIKTOK   = '15:00:00';
    /**
     * Batas jam resi TikTok 12.00–15.00 masuk IRESIS (tanggal_printresi = jam
     * upload, bukan jam bayar/proses Jubelio). Pembeli yang bayar tepat 15.00
     * resinya terproses paling lambat 15.50 (standar operasional dari user).
     */
    const JAM_PROSES_TIKTOK  = '15:50:00';

    /** Status marketplace yang berarti paket sudah keluar gudang. */
    const STATUS_KELUAR = ['SHIPPED', 'COMPLETED', 'RETURNED'];
    /** Status marketplace yang dianggap cancel (sama dengan Cancel_order_fcd::STATUS_CANCEL). */
    const STATUS_CANCEL = ['CANCELED', 'REQUEST_CANCEL'];

    /**
     * Grup resi. Wajib keluar = KA + TA + TB.
     *  KA sisa kemarin berbatas kirim hari ini/kemarin · KB sisa berbatas kirim besok+ (belum wajib)
     *  TA resi hari ini berbatas kirim ≤ hari ini · TB TikTok 12.00–15.00 berbatas kirim besok
     *  TX TikTok s/d 15.00 lainnya (dibayar sore / batas lusa) · TC boleh besok
     *  KX lewat > 24 jam dari batas kirim (otomatis cancel MP)
     */
    const GRUP = ['KA', 'KB', 'TA', 'TB', 'TX', 'TC', 'KX'];

    /**
     * Kategori resi. Tiga bagian di layar:
     *  Spesial   = 1 SKU dan discan picker dengan status 1_SKU_PICKER  → 0
     *  Satuan    = 1 SKU, status scan normal (atau belum discan)       → 1 Qty 1, 2 Qty 2–9, 3 Qty > 9
     *  Kombinasi = lebih dari 1 SKU                                    → 4 Qty ≤ 9, 5 Qty > 9
     *  6 tanpa rincian SKU.
     * Satuan dan Kombinasi dipecah per qty hanya untuk perkiraan menit OT
     * (DETIK_PACKING); di layar tetap dijumlahkan per bagian.
     */
    const JUMLAH_KATEGORI = 7;

    /**
     * Rata-rata detik packing per paket per kategori, dari jeda antar-scan tiap
     * packer 16–23 Sep 2026 (scan SYNC_FROM_PICKER tidak dihitung, jeda > 10 menit
     * dibuang). Hanya dipakai untuk mengubah kelebihan paket menjadi menit OT.
     */
    const DETIK_PACKING = [0, 38, 43, 218, 50, 218, 0];

    /** Nilai bawaan bila baris tb_config_operasional belum ada. */
    const SETELAN_BAWAAN = [
        'pkh_jam_selesai_packer' => '18:00',
        'pkh_default_packer'     => '8',
        'pkh_batas_per_packer'   => '120',
    ];

    /** Naikkan bila bentuk hasil snapshot()/daftar_belum() berubah, supaya cache lama tidak terbaca. */
    const VERSI_CACHE = 10;

    const ISTIRAHAT_MULAI   = '12:00';
    const ISTIRAHAT_SELESAI = '13:00';

    /** Umur cache (detik): hari ini diperbarui tiap menit, hari lewat jarang berubah. */
    const CACHE_HARI_INI = 55;
    const CACHE_HARI_LEWAT = 600;

    /**
     * Seluruh angka untuk menu ini pada tanggal $tanggal (Y-m-d).
     * Mengembalikan array siap di-json_encode, atau NULL kalau query gagal.
     */
    public function snapshot($tanggal)
    {
        $hari_ini = ($tanggal === date('Y-m-d'));
        $per_jam  = $hari_ini ? date('Y-m-d H:i:s') : $tanggal . ' 23:59:59';

        // Nama database ikut jadi kunci: Mode Arsip membaca DB lain.
        $kunci = 'snap' . self::VERSI_CACHE . '_' . md5($this->db->database . '|' . $tanggal);
        $umur  = $hari_ini ? self::CACHE_HARI_INI : self::CACHE_HARI_LEWAT;

        return $this->hitung_sekali($kunci, $umur, function () use ($tanggal, $hari_ini, $per_jam) {
            $grup = $this->hitung_grup($tanggal, $per_jam);
            if ($grup === NULL) {
                return NULL;
            }
            return [
                'tanggal'         => $tanggal,
                'label_tanggal'   => $this->label_tanggal($tanggal),
                'hari_ini'        => $hari_ini,
                'jam_data'        => substr($per_jam, 11, 5),
                'grup'            => $grup['grup'],
                'cancel_hari_ini' => $grup['cancel'],
                'kilat_hari_ini'  => $grup['kilat'],
                'packer_aktif'    => $this->packer_aktif($per_jam),
                'setelan'         => $this->setelan(),
                'detik_kategori'  => self::DETIK_PACKING,
            ];
        });
    }

    /**
     * Daftar resi wajib keluar yang BELUM keluar pada tanggal $tanggal, untuk
     * popup "Lihat detail" dan unduhan Excel. Memakai subquery yang sama dengan
     * angka kotak (sql_per_resi), jadi resi di daftar = resi yang dihitung
     * "belum". Satu baris per resi, kunci dipendekkan supaya JSON-nya kecil:
     *   id, r no resi, p no pesanan, mp, k kurir,
     *   sku [[sku, qty]], j jenis (1 = Spesial, 2 = Satuan, 3 = Kombinasi, 0 = tanpa rincian),
     *   g grup, up masuk IRESIS, ps jam pesan, bk batas kirim,
     *   pk jam pick ('' belum, '-' terlewat tapi sudah packing), pn picker, pc jam packing, pcn packer,
     *   st status pesanan MP sekarang (mis. READY_TO_SHIP, SHIPPED) untuk badge di kolom MP —
     *   status ini bisa sudah SHIPPED meski baris tetap muncul di "belum" (lihat §3 docs:
     *   untuk tanggal lalu status memakai kondisi sekarang, bukan riwayat per tanggal).
     * Belum picker = pk ''; belum packer = pc ''; belum HO = semua baris.
     */
    public function daftar_belum($tanggal)
    {
        $hari_ini = ($tanggal === date('Y-m-d'));
        $per_jam  = $hari_ini ? date('Y-m-d H:i:s') : $tanggal . ' 23:59:59';
        $kunci = 'belum' . self::VERSI_CACHE . '_' . md5($this->db->database . '|' . $tanggal);
        $umur  = $hari_ini ? self::CACHE_HARI_INI : self::CACHE_HARI_LEWAT;

        return $this->hitung_sekali($kunci, $umur, function () use ($tanggal, $hari_ini, $per_jam) {
            $q = $this->db->query("
                SELECT z.id, z.grup, z.kat, z.pick_at, z.pack_at, z.picker_c, z.printed_at, z.masuk, z.btk, z.st
                FROM (" . $this->sql_per_resi($tanggal, $per_jam) . ") z
                WHERE z.batal = 0 AND z.grup IN ('KA', 'TA', 'TB') AND z.keluar_at IS NULL
                ORDER BY z.printed_at, z.id
            ");
            if (!$q) {
                log_message('error', 'Pemenuhan_kirim_fcd::daftar_belum gagal: ' . json_encode($this->db->error()));
                return NULL;
            }
            $inti = $q->result_array();
            $rinci = $this->rincian_resi(array_column($inti, 'id'));
            if ($rinci === NULL) {
                return NULL;
            }

            $jam = function ($t) { return $t ? substr($t, 0, 16) : ''; };
            $rows = [];
            foreach ($inti as $z) {
                $id = (int) $z['id'];
                $r  = isset($rinci[$id]) ? $rinci[$id] : ['r' => '', 'p' => '', 'mp' => '-', 'k' => '-', 'pn' => '', 'pcn' => '', 'sku' => []];
                $kat = (int) $z['kat'];
                $rows[] = [
                    'id'  => $id,
                    'r'   => $r['r'],
                    'p'   => $r['p'],
                    'mp'  => $r['mp'],
                    'k'   => $r['k'],
                    'sku' => $r['sku'],
                    'j'   => $this->jenis_dari_kategori($kat),
                    'g'   => $z['grup'],
                    'up'  => $jam($z['printed_at']),
                    'ps'  => $jam($z['masuk']),
                    'bk'  => $z['btk'] ? substr($z['btk'], 0, 10) : '',
                    'pk'  => $z['pick_at'] ? $jam($z['pick_at']) : ($z['picker_c'] ? '-' : ''),
                    'pn'  => $z['pick_at'] ? $r['pn'] : '',
                    'pc'  => $jam($z['pack_at']),
                    'pcn' => $z['pack_at'] ? $r['pcn'] : '',
                    'st'  => $z['st'],
                ];
            }
            return [
                'tanggal'       => $tanggal,
                'label_tanggal' => $this->label_tanggal($tanggal),
                'hari_ini'      => $hari_ini,
                'jam_data'      => substr($per_jam, 11, 5),
                'rows'          => $rows,
            ];
        });
    }

    /** Kategori (lihat JUMLAH_KATEGORI) → bagian: 1 Spesial, 2 Satuan, 3 Kombinasi, 0 tanpa rincian. */
    protected function jenis_dari_kategori($kat)
    {
        if ($kat === 0) {
            return 1;
        }
        if ($kat <= 3) {
            return 2;
        }
        return $kat <= 5 ? 3 : 0;
    }

    /**
     * No resi, no pesanan, marketplace, kurir, picker pertama, dan SKU per resi.
     * Dua query per 1.000 id (indeks PK dan id_resi). Kolom toko tidak diambil:
     * kosong di semua resi (dicek 24 Sep 2026). No rak dan tblkurir.jam_batas_kirim
     * juga tidak (user: rak tidak perlu; jam kurir tidak terverifikasi dan tidak
     * dipakai menu lain).
     */
    protected function rincian_resi(array $ids)
    {
        $hasil = [];
        foreach (array_chunk(array_map('intval', $ids), 1000) as $potong) {
            $daftar = implode(',', $potong);
            $q = $this->db->query("
                SELECT p.id_printresi AS id, p.noresi, m.nama_marketplace AS mp, k.nama_kurir AS kurir,
                       (SELECT g.nama_pegawai FROM tblresiambilbarang a JOIN tblpegawai g ON g.kode_pegawai = a.yangambil_pegawai
                        WHERE a.id_resi = p.id_printresi ORDER BY a.tanggal_resiambilbarang LIMIT 1) AS picker,
                       (SELECT g.nama_pegawai FROM tblpacking k2 JOIN tblpegawai g ON g.kode_pegawai = k2.packer_pegawai
                        WHERE k2.id_resi = p.id_printresi ORDER BY k2.tanggal_packing LIMIT 1) AS packer
                FROM tblprintresi p
                LEFT JOIN tblmarketplace m ON m.id_marketplace = p.id_marketplace
                LEFT JOIN tblkurir k ON k.id_kurir = p.id_kurir
                WHERE p.id_printresi IN ($daftar)
            ");
            $d = $this->db->query("
                SELECT id_resi, no_pesanan, sku, jumlah FROM tbldetailprintresi
                WHERE id_resi IN ($daftar) ORDER BY id_resi, id_detail_resi
            ");
            if (!$q || !$d) {
                log_message('error', 'Pemenuhan_kirim_fcd::rincian_resi gagal: ' . json_encode($this->db->error()));
                return NULL;
            }
            foreach ($q->result_array() as $r) {
                $hasil[(int) $r['id']] = [
                    'r'   => (string) $r['noresi'],
                    'p'   => '',
                    'mp'  => $r['mp'] ? ($r['mp'] === 'Tiktok' ? 'TikTok' : trim($r['mp'])) : '-',
                    'k'   => $r['kurir'] ?: '-',
                    // "AHMAD - PICKER - 0339" → "AHMAD"
                    'pn'  => $r['picker'] ? trim(explode(' - ', $r['picker'])[0]) : '',
                    'pcn' => $r['packer'] ? trim(explode(' - ', $r['packer'])[0]) : '',
                    'sku' => [],
                ];
            }
            $pesanan = [];
            foreach ($d->result_array() as $r) {
                $id = (int) $r['id_resi'];
                if (!isset($hasil[$id])) {
                    continue;
                }
                $hasil[$id]['sku'][] = [(string) $r['sku'], (int) $r['jumlah']];
                $pesanan[$id][$r['no_pesanan']] = TRUE;
            }
            foreach ($pesanan as $id => $p) {
                $hasil[$id]['p'] = implode(', ', array_keys($p));
                // TikTok dan Tokopedia sama-sama tercatat id_marketplace 3 (Tokopedia);
                // pembedanya awalan no pesanan: TT- = TikTok, TP- = Tokopedia.
                $awal = strtoupper(substr((string) array_key_first($p), 0, 3));
                if ($awal === 'TT-') {
                    $hasil[$id]['mp'] = 'TikTok';
                } elseif ($awal === 'TP-') {
                    $hasil[$id]['mp'] = 'Tokopedia';
                }
            }
        }
        return $hasil;
    }

    /**
     * Satu query: per grup × kategori → [diterima, sudah picker, sudah packer,
     * sudah keluar, keluar tanpa scan HO], plus jumlah cancel dan pesanan kilat hari itu.
     */
    protected function hitung_grup($tanggal, $per_jam)
    {
        $d = $this->db->escape($tanggal . ' 00:00:00');
        $sql = "
            SELECT z.grup, z.kat,
                   SUM(z.batal = 0)                                   AS dit,
                   SUM(z.batal = 0 AND z.picker_c IS NOT NULL)        AS pick,
                   SUM(z.batal = 0 AND z.packer_c IS NOT NULL)        AS pack,
                   SUM(z.batal = 0 AND z.keluar_at IS NOT NULL)       AS keluar,
                   SUM(z.batal = 0 AND z.keluar_at IS NOT NULL AND z.ho_at IS NULL) AS tanpa_ho,
                   SUM(z.batal = 1 AND z.kilat = 0 AND (z.printed_at >= $d OR z.modified_at >= $d OR z.cancel_catat >= $d)) AS cancel,
                   SUM(z.kilat = 1 AND (z.printed_at >= $d OR z.modified_at >= $d)) AS kilat_n
            FROM (" . $this->sql_per_resi($tanggal, $per_jam) . ") z
            GROUP BY z.grup, z.kat
        ";

        $q = $this->db->query($sql);
        if (!$q) {
            log_message('error', 'Pemenuhan_kirim_fcd::hitung_grup gagal: ' . json_encode($this->db->error()));
            return NULL;
        }

        $kosong = array_fill(0, self::JUMLAH_KATEGORI, [0, 0, 0, 0, 0]);
        $grup = array_fill_keys(self::GRUP, $kosong);
        $cancel = 0;
        $kilat = 0;
        foreach ($q->result_array() as $r) {
            $cancel += (int) $r['cancel'];
            $kilat += (int) $r['kilat_n'];
            if (!isset($grup[$r['grup']])) {
                continue;
            }
            $grup[$r['grup']][(int) $r['kat']] = [
                (int) $r['dit'], (int) $r['pick'], (int) $r['pack'], (int) $r['keluar'], (int) $r['tanpa_ho'],
            ];
        }
        return ['grup' => $grup, 'cancel' => $cancel, 'kilat' => $kilat];
    }

    /**
     * Subquery satu baris per resi yang relevan untuk hari D, dengan kolom:
     * id, printed_at, modified_at, cancel_catat, masuk, btk, batal, grup, kat,
     * pick_at/pack_at/ho_at/keluar_at (s/d $per_jam), picker_c/packer_c (tahap bertingkat).
     * Dipakai hitung_grup() (angka kotak) dan daftar_belum() (popup) supaya
     * keduanya selalu sepakat soal resi mana yang "belum".
     *
     * Tiga hal yang membuatnya cepat (±1 dtk, sebelumnya 10 dtk), jangan
     * dibongkar tanpa mengukur ulang:
     *  - LIMIT di subquery "x" memaksa MariaDB menyimpannya dulu, sehingga
     *    subquery scan picker/packer/HO dihitung sekali per resi. Tanpa itu
     *    subquery diulang di setiap kolom yang memakainya (diukur 8 Des 2026:
     *    ±1,85 dtk → ±1,74 dtk untuk rekap tanggal lalu, ±0,95 → ±0,80 dtk hari ini).
     *  - Resi sisa D-7..D-1 disaring lebih dulu lewat status: yang statusnya
     *    sudah keluar/cancel sebelum hari D tidak perlu dicek scan HO-nya.
     *  - Scan HO/packer/picker dibaca lewat subquery skalar per resi (indeks
     *    id_resi). NOT EXISTS ke tblresikeluar membuat MariaDB 10.4 memindai
     *    seluruh tabel itu (±660 rb baris) lewat materialization.
     */
    protected function sql_per_resi($tanggal, $per_jam)
    {
        $d      = $this->db->escape($tanggal . ' 00:00:00');
        $d_hari = $this->db->escape($tanggal);
        $d_1    = $this->db->escape(date('Y-m-d', strtotime($tanggal . ' -1 day')));
        $d1     = $this->db->escape(date('Y-m-d', strtotime($tanggal . ' +1 day')));
        $d7     = $this->db->escape(date('Y-m-d', strtotime($tanggal . ' -' . self::HARI_SISA . ' day')) . ' 00:00:00');
        $d12    = $this->db->escape($tanggal . ' ' . self::JAM_WAJIB_SEMUA_MP);
        $d15    = $this->db->escape($tanggal . ' ' . self::JAM_WAJIB_TIKTOK);
        $d1515  = $this->db->escape($tanggal . ' ' . self::JAM_PROSES_TIKTOK);
        $per    = $this->db->escape($per_jam);
        $cancel = $this->daftar_sql(self::STATUS_CANCEL);
        $keluar = $this->daftar_sql(self::STATUS_KELUAR);
        $selesai_lama = $this->daftar_sql(array_merge(self::STATUS_KELUAR, self::STATUS_CANCEL));

        $id_pick = $this->id_status_performa('1_SKU_PICKER');

        return "
                SELECT y.*,
                       COALESCE(y.pick_at, y.pack_at, y.keluar_at) AS picker_c,
                       COALESCE(y.pack_at, y.keluar_at)            AS packer_c,
                       CASE
                           -- lewat > 24 jam dari batas kirim: otomatis dibatalkan MP, tidak dihitung
                           WHEN y.btk_ef < $d_1 THEN 'KX'
                           -- sisa kemarin: wajib bila batas kirimnya hari ini (atau kemarin, belum lewat 24 jam)
                           WHEN y.printed_at < $d AND y.btk_ef <= $d_hari THEN 'KA'
                           WHEN y.printed_at < $d THEN 'KB'
                           -- semua MP: batas kirim hari ini = pembeli sudah bayar (biasanya pesanan 00.00–12.00)
                           WHEN y.btk_ef <= $d_hari THEN 'TA'
                           -- tambahan operasional: TikTok 12.00–15.00 yang batas kirimnya besok
                           -- dan resinya masuk IRESIS s/d 15.50 (masuk sesudahnya = dibayar sesudah 15.00)
                           WHEN y.tt = 1 AND y.masuk > $d12 AND y.masuk <= $d15 AND y.btk_ef = $d1
                                AND y.printed_at <= $d1515 THEN 'TB'
                           -- TikTok s/d 15.00 lainnya: dibayar sore (pesanan pagi berbatas besok, atau resi
                           -- 12.00–15.00 yang baru masuk sesudah 15.50), atau batas lusa
                           WHEN y.tt = 1 AND y.masuk <= $d15 THEN 'TX'
                           ELSE 'TC'
                       END AS grup,
                       CASE
                           WHEN y.u = 0 THEN 6
                           -- kombinasi: lebih dari 1 SKU
                           WHEN y.u > 1 THEN IF(y.q <= 9, 4, 5)
                           -- spesial: 1 SKU dan status scan picker 1_SKU_PICKER (satu scan picker per resi)
                           WHEN (SELECT COUNT(*) FROM tblresiambilbarang a2 WHERE a2.id_resi = y.id AND a2.status_performa_id = $id_pick) > 0 THEN 0
                           -- satuan: 1 SKU selebihnya
                           WHEN y.q <= 1 THEN 1
                           WHEN y.q <= 9 THEN 2
                           ELSE 3
                       END AS kat
                FROM (
                    SELECT x.*,
                           -- batas kirim efektif; tanpa batas kirim dari upload (Lazada, reseller):
                           -- hari pesan bila pesanan s/d 12.00, selain itu besoknya
                           COALESCE(DATE(x.btk), IF(TIME(x.masuk) <= '" . self::JAM_WAJIB_SEMUA_MP . "', DATE(x.masuk), DATE(x.masuk) + INTERVAL 1 DAY)) AS btk_ef,
                           IF(x.pick_min <= $per, x.pick_min, NULL) AS pick_at,
                           IF(x.pack_min <= $per, x.pack_min, NULL) AS pack_at,
                           IF(x.ho_min <= $per, x.ho_min, NULL)     AS ho_at,
                           -- keluar tanpa scan HO: status MP sudah keluar dan tidak ada scan HO sama sekali
                           COALESCE(IF(x.ho_min <= $per, x.ho_min, NULL),
                                    IF(x.ho_min IS NULL AND x.st IN ($keluar) AND COALESCE(x.modified_at, x.printed_at) <= $per,
                                       COALESCE(x.modified_at, x.printed_at), NULL)) AS keluar_at
                    FROM (
                        SELECT c.*,
                               IF(c.batal_status = 1 OR c.cancel_catat IS NOT NULL OR c.kilat = 1, 1, 0) AS batal,
                               (SELECT MIN(a.tanggal_resiambilbarang) FROM tblresiambilbarang a WHERE a.id_resi = c.id) AS pick_min,
                               (SELECT MIN(k.tanggal_packing) FROM tblpacking k WHERE k.id_resi = c.id)                 AS pack_min,
                               (SELECT MIN(h.tanggal_resikeluar) FROM tblresikeluar h WHERE h.id_resi = c.id)           AS ho_min
                        FROM (
                            SELECT p.id_printresi AS id, p.tanggal_printresi AS printed_at, p.modified_at,
                                   NULLIF(p.tanggal_bataskirim, '0000-00-00 00:00:00') AS btk,
                                   UPPER(TRIM(COALESCE(p.status_pesanan, ''))) AS st,
                                   -- dicatat cancel di Daftar Cancel Order (Scan Cek Cancel / sinkron Jubelio), indeks unik noresi;
                                   -- tidak NULL selama barisnya ada (dipakai juga untuk kolom batal di bawah)
                                   (SELECT COALESCE(co.created_at, co.tanggal_cancel, '1970-01-01') FROM tblcancelorder co
                                    WHERE co.noresi = p.noresi) AS cancel_catat,
                                   IF(UPPER(TRIM(COALESCE(p.status_pesanan, ''))) IN ($cancel) OR p.batal = '1', 1, 0) AS batal_status,
                                   COALESCE(NULLIF(p.tanggal_pesan, '0000-00-00 00:00:00'), p.tanggal_printresi) AS masuk,
                                   IF(p.id_marketplace = 5 OR MAX(d.no_pesanan LIKE 'TT-%') = 1, 1, 0) AS tt,
                                   -- Shopee 'pengiriman kilat': no_pesanan 22 karakter (SP-YYMMDD + kode 16 karakter),
                                   -- bukan 17 karakter seperti pesanan Shopee biasa. Tipe ini difulfill Shopee sendiri,
                                   -- tidak pernah masuk proses picking IRESIS (ditemukan 1 Okt 2026: ada yang nyangkut
                                   -- PROCESSING sejak Feb 2026 tanpa pernah di-scan picker) — dikeluarkan dari semua angka.
                                   IF(MAX(d.no_pesanan LIKE 'SP-%' AND LENGTH(d.no_pesanan) > 17) = 1, 1, 0) AS kilat,
                                   COUNT(DISTINCT d.sku) AS u,
                                   COALESCE(SUM(d.jumlah), 0) AS q
                            FROM tblprintresi p
                            LEFT JOIN tbldetailprintresi d ON d.id_resi = p.id_printresi
                            WHERE p.tanggal_printresi >= $d7
                              AND p.tanggal_printresi <= $per
                              -- resi sisa yang statusnya sudah keluar/cancel sebelum hari D bukan urusan hari ini
                              AND (p.tanggal_printresi >= $d
                                   OR NOT (UPPER(TRIM(COALESCE(p.status_pesanan, ''))) IN ($selesai_lama)
                                           AND COALESCE(p.modified_at, p.tanggal_printresi) < $d))
                            GROUP BY p.id_printresi
                        ) c
                        LIMIT 18446744073709551615   -- lihat catatan di atas: subquery scan dihitung sekali
                    ) x
                    -- resi sisa yang sudah di-HO sebelum hari D bukan beban hari ini
                    WHERE x.printed_at >= $d OR x.ho_min IS NULL OR x.ho_min >= $d
                ) y
        ";
    }

    /**
     * Cache berkas + gembok: $hitung dijalankan paling banyak sekali per $umur
     * detik untuk $kunci. Layar lain yang meminta bersamaan menunggu, lalu
     * memakai hasil yang baru ditulis (hitungannya ±1 dtk, jangan diulang).
     * $hitung mengembalikan array, atau NULL bila query gagal (tidak disimpan).
     */
    protected function hitung_sekali($kunci, $umur, callable $hitung)
    {
        $simpan = $this->cache_baca($kunci, $umur);
        if (is_array($simpan)) {
            return $simpan;
        }

        $gembok = @fopen(APPPATH . 'cache/pkh_' . $kunci . '.lock', 'c');
        if ($gembok) {
            @flock($gembok, LOCK_EX);
            $simpan = $this->cache_baca($kunci, $umur);
            if (is_array($simpan)) {
                @flock($gembok, LOCK_UN);
                @fclose($gembok);
                return $simpan;
            }
        }

        $debug_lama = $this->db->db_debug;
        $this->db->db_debug = FALSE;   // error query jangan mencetak halaman HTML di tengah JSON
        try {
            $hasil = $hitung();
            if (is_array($hasil)) {
                $this->cache_tulis($kunci, $hasil);
            }
        } finally {
            $this->db->db_debug = $debug_lama;
            if ($gembok) {
                @flock($gembok, LOCK_UN);
                @fclose($gembok);
            }
        }
        return is_array($hasil) ? $hasil : NULL;
    }

    /** Jumlah akun packer yang scan packing (bukan sinkron spesial) dalam 60 menit terakhir. */
    protected function packer_aktif($per_jam)
    {
        $per = $this->db->escape($per_jam);
        $row = $this->db->query("
            SELECT COUNT(DISTINCT k.packer_pegawai) AS n FROM tblpacking k
            WHERE k.tanggal_packing > $per - INTERVAL 60 MINUTE AND k.tanggal_packing <= $per
              AND COALESCE(k.keterangan, '') <> 'SYNC_FROM_PICKER'
        ");
        return $row ? (int) $row->row()->n : 0;
    }

    /** Setelan menu dari tb_config_operasional, dengan nilai bawaan. */
    public function setelan()
    {
        $nilai = self::SETELAN_BAWAAN;
        $q = $this->db->where_in('kunci', array_keys($nilai))->get('tb_config_operasional');
        if ($q) {
            foreach ($q->result() as $r) {
                if (trim((string) $r->nilai) !== '') {
                    $nilai[$r->kunci] = trim($r->nilai);
                }
            }
        }
        return [
            'jam_selesai'       => $nilai['pkh_jam_selesai_packer'],
            'default_packer'    => max(1, (int) $nilai['pkh_default_packer']),
            'default_batas'     => max(1, (int) $nilai['pkh_batas_per_packer']),
            'istirahat_mulai'   => self::ISTIRAHAT_MULAI,
            'istirahat_selesai' => self::ISTIRAHAT_SELESAI,
        ];
    }

    protected function id_status_performa($kode)
    {
        $row = $this->db->query(
            "SELECT id_statusperforma FROM tblmasterstatusperforma WHERE kode_status = " . $this->db->escape($kode) . " LIMIT 1"
        );
        return ($row && $row->row()) ? (int) $row->row()->id_statusperforma : 0;
    }

    protected function daftar_sql(array $nilai)
    {
        return implode(', ', array_map([$this->db, 'escape'], $nilai));
    }

    protected function label_tanggal($tanggal)
    {
        $hari  = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $t = strtotime($tanggal);
        return $hari[(int) date('w', $t)] . ', ' . (int) date('j', $t) . ' ' . $bulan[(int) date('n', $t)] . ' ' . date('Y', $t);
    }

    /*
     * Cache berkas sederhana di application/cache. Driver cache bawaan CI3 tidak
     * dipakai: di PHP 8.2 ia memicu "Creation of dynamic property CI_Cache::$file
     * is deprecated", dan dengan display_errors menyala pesan itu ikut tercetak
     * di tengah JSON.
     */
    protected function cache_baca($kunci, $umur_maks)
    {
        $berkas = APPPATH . 'cache/pkh_' . $kunci . '.json';
        if (!is_file($berkas) || (time() - (int) @filemtime($berkas)) >= $umur_maks) {
            return NULL;
        }
        $isi = json_decode((string) @file_get_contents($berkas), TRUE);
        return isset($isi['v']) ? $isi['v'] : NULL;
    }

    protected function cache_tulis($kunci, $nilai)
    {
        @file_put_contents(APPPATH . 'cache/pkh_' . $kunci . '.json', json_encode(['v' => $nilai]), LOCK_EX);
    }
}
