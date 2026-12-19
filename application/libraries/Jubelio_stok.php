<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Klien baca-saja ke Jubelio core-api untuk menu Cek Top Level: stok live per gudang dan history transfer.
 *
 * Kredensial dari secrets.php: `jubelio_email`, `jubelio_password`; `jubelio_base` opsional (default
 * https://open.jubelio.com/core-api, dipakai juga untuk mengarahkan uji ke server tiruan).
 * Token hasil login disimpan di application/cache/jubelio/token.json dan dipakai ulang sampai hampir
 * kedaluwarsa; kalau Jubelio menjawab 401, login diulang satu kali.
 *
 * Kecepatan (hasil ukur 4 Nov 2026: jaringan <50 ms; server Jubelio ~0,9 dtk untuk stok, ~1 dtk untuk history, tapi
 * history SKU berstok besar seperti AKS27-RDM sampai ~5 dtk dan tidak bisa dipercepat lewat parameter):
 *  - stok() dan history() dipisah. Browser memanggil keduanya bersamaan; kartu stok tampil ~1 dtk tanpa menunggu history;
 *  - item_id SKU (stabil) disimpan di application/cache/jubelio/item_id.json, jadi history() tidak perlu mencari ulang;
 *  - hasil per SKU dan per bagian di-cache singkat (`jubelio_cache_detik` di secrets.php, default 20 dtk, 0 = mati);
 *    tombol Muat ulang memakai $segar = true dan melewati cache;
 *  - handshake TLS: dengan bundel CA bawaan XAMPP (135 sertifikat) OpenSSL 3 memakan ~450 ms di SETIAP koneksi baru
 *    (PHP tidak bisa memakai ulang koneksi antar request); dengan jubelio_ca.pem berisi hanya ISRG Root X1/X2 (akar
 *    Let's Encrypt, penerbit sertifikat *.jubelio.com) turun jadi ~50 ms. Verifikasi sertifikat tetap penuh. Bila Jubelio
 *    suatu hari pindah penerbit sertifikat dan verifikasi gagal, otomatis dicoba ulang dengan bundel bawaan (dan dicatat
 *    di log), jadi fitur tidak mati; perbarui jubelio_ca.pem setelah itu.
 *  - timeout 4 dtk sambung / 15 dtk total supaya Jubelio yang macet tidak menahan proses PHP lama.
 *
 * Semua kegagalan dilempar sebagai RuntimeException berpesan Indonesia yang aman ditampilkan ke user
 * (tidak memuat kredensial maupun token).
 */
class Jubelio_stok
{
    const BASE_DEFAULT = 'https://open.jubelio.com/core-api';
    const WIB = 25200; // UTC+7 dalam detik
    const PAGE_STOK = 2000; // /inventory/v2/ menerima sampai >= 20.000
    const PAGE_RAK = 200;   // /variations/v2/ maksimum 200 (lebih dari itu galat 500)

    /** Urutan gudang yang ditampilkan: id lokasi Jubelio => nama. */
    private static $LOKASI = array(
        -1 => 'Display Barang (F19&F19A)',
        1  => 'Gudang Utama (F16)',
        0  => 'Transit',
    );

    private $base;
    private $dir;
    private $token_file;
    private $ttl;
    private $token = null;
    private $ca_mini = true; // false setelah verifikasi dengan bundel mini gagal sekali

    public function __construct()
    {
        $this->base = rtrim((string) iresis_secret('jubelio_base', self::BASE_DEFAULT), '/');
        $this->dir = APPPATH . 'cache/jubelio/';
        $this->token_file = $this->dir . 'token.json';
        $this->ttl = max(0, (int) iresis_secret('jubelio_cache_detik', 20));
    }

    /**
     * Stok live per gudang untuk satu SKU.
     *
     * @param bool $segar true = lewati cache hasil (tombol Muat ulang)
     * @return array {sku, item_id, lokasi: [{id, nama, on_hand, on_order, reserved, available}], waktu}
     */
    public function stok($sku, $segar = false)
    {
        $sku = $this->bersih($sku);
        if (!$segar && ($hit = $this->cache_baca('stok', $sku)) !== null) {
            return $hit;
        }
        $s = $this->baca_stok($this->get($this->path_stok($sku)), $sku);
        $this->item_id_simpan($sku, $s['item_id']);
        $hasil = array('sku' => $s['sku'], 'item_id' => $s['item_id'], 'lokasi' => $s['lokasi'], 'waktu' => date('H.i.s'));
        $this->cache_tulis('stok', $sku, $hasil);
        return $hasil;
    }

    /**
     * History transfer (2 tanggal terakhir) untuk satu SKU. item_id diambil dari cache; bila belum ada, dicari lewat stok().
     *
     * @return array {item_id, history: [{tanggal, diubah, lokasi, qty, sisa, keterangan}]}
     */
    public function history($sku, $segar = false)
    {
        $sku = $this->bersih($sku);
        if (!$segar && ($hit = $this->cache_baca('hist', $sku)) !== null) {
            return $hit;
        }
        $item_id = $this->item_id_cache($sku);
        if (!$item_id) {
            $item_id = $this->stok($sku, true)['item_id'];
        }
        $hasil = array('item_id' => $item_id, 'history' => $this->baca_history($this->get($this->path_history($item_id))));
        $this->cache_tulis('hist', $sku, $hasil);
        return $hasil;
    }

    /**
     * Isi bundle satu SKU dari Jubelio (field `bundles` pada /inventory/items/{item_id}). Komposisi bundle jarang berubah,
     * jadi hasilnya di-cache 6 jam (tombol Muat ulang tidak memakai ini). Tidak mengubah data apa pun.
     *
     * @return array daftar {sku, qty, nama}; array kosong bila SKU bukan bundle
     * @throws RuntimeException bila Jubelio tidak bisa dihubungi / SKU tidak ditemukan
     */
    public function komponen($sku)
    {
        $sku = $this->bersih($sku);
        $berkas = $this->berkas_hasil('komp', $sku);
        $f = @file_get_contents($berkas);
        $c = $f ? json_decode($f, true) : null;
        if (is_array($c) && isset($c['exp'], $c['data']) && $c['exp'] > time()) {
            return $c['data'];
        }

        $item_id = $this->item_id_cache($sku);
        if (!$item_id) {
            $item_id = $this->stok($sku, true)['item_id'];
        }
        $j = $this->get('/inventory/items/' . (int) $item_id);
        $out = array();
        foreach ((isset($j['bundles']) && is_array($j['bundles'])) ? $j['bundles'] : array() as $b) {
            if (empty($b['item_code'])) {
                continue;
            }
            $out[] = array(
                'sku'  => trim((string) $b['item_code']),
                'qty'  => max(1, (int) round((float) (isset($b['qty']) ? $b['qty'] : 1))),
                'nama' => isset($b['item_name']) ? (string) $b['item_name'] : '',
            );
        }
        $this->siapkan_dir();
        @file_put_contents($berkas, json_encode(array('exp' => time() + 21600, 'data' => $out)), LOCK_EX);
        return $out;
    }

    /**
     * Cari satu pesanan di Jubelio lewat no pesanan (menu Input SPX Instant, docs/SPX_INSTANT.md) dan kembalikan
     * barisnya dalam format kolom A-W yang sama dengan scripts/auto_upload_resi_api.py (build_rows_for_order),
     * siap masuk Receipt_fcd::insert_receipt(). Hanya membaca; tidak mengubah data Jubelio. Tanpa cache: yang
     * dicari justru status terkini (resi sudah diambil atau belum).
     *
     * @param string $no_pesanan no pesanan apa adanya ("SP-26121992AKK9C3") atau tanpa awalan ("26121992AKK9C3")
     * @return array {no_pesanan, salesorder_id, tracking_no, status, marketplace, kurir, rows: [..]}
     * @throws RuntimeException bila tidak ditemukan / ambigu / Jubelio tidak bisa dihubungi
     */
    public function pesanan_untuk_iresis($no_pesanan)
    {
        $no = trim((string) $no_pesanan);
        if ($no === '' || strlen($no) > 80 || !preg_match('/^[A-Za-z0-9._\-]+$/', $no)) {
            throw new RuntimeException('No pesanan tidak valid.');
        }
        // Parameter sama dengan kotak cari di v2.jubelio.com (hasil sniff 19 Des 2026): sku_filter=false supaya
        // yang dicari no pesanan, bukan SKU; urut transaction_date DESC.
        $j = $this->get('/sales/v2/orders/?q=' . rawurlencode($no)
            . '&page=1&page_size=25&sku_filter=false&sort_by=transaction_date&sort_direction=DESC');
        $cocok = array();
        foreach ((isset($j['data']) && is_array($j['data'])) ? $j['data'] : array() as $o) {
            $sn = isset($o['salesorder_no']) ? (string) $o['salesorder_no'] : '';
            $ref = isset($o['ref_no']) ? (string) $o['ref_no'] : '';
            // persis, persis setelah awalan marketplace ("SP-", "TT-", ...), atau sama dengan ref_no
            // (no pesanan asli marketplace, mis. "26121992AKK9C3" untuk "SP-26121992AKK9C3")
            if (strcasecmp($sn, $no) === 0 || ($ref !== '' && strcasecmp($ref, $no) === 0)
                || (($p = strpos($sn, '-')) !== false && strcasecmp(substr($sn, $p + 1), $no) === 0)) {
                $cocok[] = $o;
            }
        }
        if (!$cocok) {
            throw new RuntimeException('Pesanan ' . $no . ' tidak ditemukan di Jubelio.');
        }
        if (count($cocok) > 1) {
            throw new RuntimeException('No pesanan ' . $no . ' cocok dengan lebih dari satu pesanan di Jubelio; ketik no pesanan lengkap beserta awalannya.');
        }
        $o = $cocok[0];
        $d = $this->get('/sales/orders/' . (int) $o['salesorder_id']);

        $wib = function ($iso) {
            $t = $iso ? strtotime((string) $iso . (substr((string) $iso, -1) === 'Z' ? '' : 'Z')) : false;
            return $t === false ? array('', '') : array(gmdate('Y-m-d', $t + self::WIB), gmdate('H:i:s', $t + self::WIB));
        };
        list($d_pesan, $t_pesan)     = $wib(isset($o['transaction_date']) ? $o['transaction_date'] : null);
        list($d_batas, $t_batas)     = $wib(isset($d['due_date']) ? $d['due_date'] : null);
        list($d_selesai, $t_selesai) = $wib(isset($d['completed_date']) ? $d['completed_date'] : null);

        $picked = isset($d['picked_in']) ? $d['picked_in'] : '';
        $picklist = in_array($picked, array(null, '', 0, '0'), true) ? '' : (string) $picked;
        $rows = array();
        foreach ((isset($d['items']) && is_array($d['items'])) ? $d['items'] : array() as $it) {
            $sku = isset($it['item_code']) ? trim((string) $it['item_code']) : '';
            if ($sku === '' || !empty($it['is_canceled_item'])) {
                continue;
            }
            $rows[] = array(
                'A' => (string) $o['salesorder_no'], 'B' => '', 'C' => $picklist,
                'D' => $d_pesan, 'E' => $t_pesan, 'H' => $d_batas, 'I' => $t_batas,
                'J' => '', 'K' => '', 'L' => $d_selesai, 'M' => $t_selesai,
                'N' => isset($o['channel_name']) ? (string) $o['channel_name'] : '',
                'P' => $sku, 'Q' => (int) round((float) (isset($it['qty']) ? $it['qty'] : 0)),
                'R' => '', 'S' => isset($o['shipper']) ? (string) $o['shipper'] : '',
                'T' => isset($o['internal_status']) ? (string) $o['internal_status'] : '',
                'U' => '', 'V' => '',
                'W' => isset($d['wms_status']) ? (string) $d['wms_status'] : (isset($o['wms_status']) ? (string) $o['wms_status'] : ''),
            );
        }
        $tracking = trim((string) (isset($o['tracking_no']) ? $o['tracking_no'] : ''));
        // detail kadang membawa resi lebih dulu daripada daftar
        foreach (array('tracking_no', 'tracking_number') as $k) {
            if ($tracking === '' && !empty($d[$k])) {
                $tracking = trim((string) $d[$k]);
            }
        }
        return array(
            'no_pesanan'    => (string) $o['salesorder_no'],
            'salesorder_id' => (int) $o['salesorder_id'],
            'tracking_no'   => $tracking,
            'status'        => isset($o['internal_status']) ? strtoupper(trim((string) $o['internal_status'])) : '',
            'marketplace'   => isset($o['channel_name']) ? (string) $o['channel_name'] : '',
            'kurir'         => isset($o['shipper']) ? (string) $o['shipper'] : '',
            'rows'          => $rows,
        );
    }

    /**
     * Ubah satu item /inventory/v2/ jadi baris stok lengkap. Empat angka per gudang: On Hand, On Order, Reserved, Available.
     * Display Barang = lokasi -1, Gudang Utama = lokasi 1, Total = total_stocks (jumlah semua lokasi); Transit (lokasi 0)
     * hanya angka On Available, sama dengan kartu Transit di Cek Top Level.
     */
    private function baca_item_stok(array $d)
    {
        $per = array();
        foreach ((isset($d['location_stocks']) && is_array($d['location_stocks'])) ? $d['location_stocks'] : array() as $ls) {
            $per[(int) (isset($ls['location_id']) ? $ls['location_id'] : 99)] = $ls;
        }
        $n = function ($arr, $k) {
            return (int) round((float) (is_array($arr) && isset($arr[$k]) ? $arr[$k] : 0));
        };
        $jumlah = 0;
        foreach ($per as $ls) {
            $jumlah += (float) (isset($ls['on_hand']) ? $ls['on_hand'] : 0);
        }
        $tot = (isset($d['total_stocks']) && is_array($d['total_stocks'])) ? $d['total_stocks'] : array('on_hand' => $jumlah);
        $dsp = isset($per[-1]) ? $per[-1] : array();
        $gud = isset($per[1]) ? $per[1] : array();
        $trn = isset($per[0]) ? $per[0] : array();
        return array(
            'sku' => trim((string) $d['item_code']), 'item_id' => (int) $d['item_id'],
            'stok_total' => $n($tot, 'on_hand'), 'tot_order' => $n($tot, 'on_order'), 'tot_reserved' => $n($tot, 'reserved'), 'tot_available' => $n($tot, 'available'),
            'stok_display' => $n($dsp, 'on_hand'), 'disp_order' => $n($dsp, 'on_order'), 'disp_reserved' => $n($dsp, 'reserved'), 'disp_available' => $n($dsp, 'available'),
            'stok_gudang' => $n($gud, 'on_hand'), 'gud_order' => $n($gud, 'on_order'), 'gud_reserved' => $n($gud, 'reserved'), 'gud_available' => $n($gud, 'available'),
            'stok_transit' => $n($trn, 'available'),
        );
    }

    /**
     * Ambil stok SELURUH item sekaligus (baca-saja) untuk menu Cabut SKU, tanpa cache.
     *
     * Hemat request: /inventory/v2/ menerima page_size besar (diuji sampai 20.000), jadi dipakai 2.000 per halaman (~6 request
     * untuk ~11.700 item). /variations/v2/ (pemilik rack_no) menolak page_size > 200 dengan galat 500, jadi tetap 200.
     * Semua halaman sisa diminta paralel (curl_multi, jendela $paralel), halaman 1 dulu untuk tahu jumlah total.
     *
     * @return array {total, stok: [baris dari baca_item_stok], rak: [{sku, item_id, rak}]}
     */
    public function ambil_semua($paralel = 24)
    {
        $ps_stok = self::PAGE_STOK;
        $ps_rak  = self::PAGE_RAK;
        $url = function ($path, $hal, $ukuran, $extra) {
            return $path . '?' . http_build_query(array_merge(array(
                'page' => $hal, 'page_size' => $ukuran, 'sort_direction' => 'NONE', 'q' => '',
            ), $extra));
        };
        $lok = array('location_ids' => array_keys(self::$LOKASI));

        $p1 = $this->multi(array(
            's1' => $url('/inventory/v2/', 1, $ps_stok, $lok),
            'r1' => $url('/variations/v2/', 1, $ps_rak, array()),
        ), 2);
        $total = (int) (isset($p1['s1']['totalCount']) ? $p1['s1']['totalCount'] : 0);

        $sisa = array();
        for ($h = 2, $maks = (int) ceil($total / $ps_stok); $h <= $maks; $h++) {
            $sisa['s' . $h] = $url('/inventory/v2/', $h, $ps_stok, $lok);
        }
        $total_r = (int) (isset($p1['r1']['totalCount']) ? $p1['r1']['totalCount'] : 0);
        for ($h = 2, $maks = (int) ceil($total_r / $ps_rak); $h <= $maks; $h++) {
            $sisa['r' . $h] = $url('/variations/v2/', $h, $ps_rak, array());
        }
        // halaman stok (berat) didahulukan di antrean supaya selesai bersamaan dengan halaman rak yang ringan
        $hasil = $p1 + ($sisa ? $this->multi($sisa, $paralel) : array());

        $stok = array();
        $rak = array();
        foreach ($hasil as $kunci => $j) {
            foreach ((isset($j['data']) && is_array($j['data'])) ? $j['data'] : array() as $d) {
                if (empty($d['item_code'])) {
                    continue;
                }
                if ($kunci[0] === 's') {
                    $stok[] = $this->baca_item_stok($d);
                } else {
                    $r = isset($d['rack_no']) ? trim((string) $d['rack_no']) : '';
                    $rak[] = array('sku' => trim((string) $d['item_code']), 'item_id' => (int) $d['item_id'], 'rak' => $r === '' ? null : $r);
                }
            }
        }
        return array('total' => $total, 'stok' => $stok, 'rak' => $rak);
    }

    /**
     * GET banyak path sekaligus lewat curl_multi dengan jendela $paralel. 401 -> login ulang sekali; 429 / 5xx / galat jaringan
     * diulang (maks 4 kali per path, jeda bertahap). Hasil ber-kunci sama dengan $daftar_path.
     *
     * @throws RuntimeException bila satu path tetap gagal
     */
    private function multi(array $daftar_path, $paralel)
    {
        $this->cek_offline();
        $token = $this->token();
        $antre = $daftar_path;
        $hasil = array();
        $coba = array();
        $aktif = array();
        $sudah_login_ulang = false;
        $mh = curl_multi_init();
        try {
            while ($antre || $aktif) {
                while ($antre && count($aktif) < $paralel) {
                    $kunci = key($antre);
                    $path = array_shift($antre);
                    $c = curl_init($this->base . $path);
                    $o = $this->opsi('GET', null, $token);
                    $o[CURLOPT_TIMEOUT] = 90; // halaman 2.000 item bisa ~10 dtk saat banyak request berjalan bersamaan
                    curl_setopt_array($c, $o);
                    curl_multi_add_handle($mh, $c);
                    $aktif[spl_object_id($c)] = array($kunci, $c, $path);
                }
                do {
                    $st = curl_multi_exec($mh, $jalan);
                } while ($st === CURLM_CALL_MULTI_PERFORM);
                if ($jalan) {
                    curl_multi_select($mh, 1.0);
                }
                while (($info = curl_multi_info_read($mh)) !== false) {
                    $c = $info['handle'];
                    list($kunci, , $path) = $aktif[spl_object_id($c)];
                    unset($aktif[spl_object_id($c)]);
                    $kode = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
                    $isi = (string) curl_multi_getcontent($c);
                    $galat = (int) $info['result'];
                    curl_multi_remove_handle($mh, $c);
                    curl_close($c);

                    if (($galat === 60 || $galat === 77) && $this->ca_mini) {
                        $this->ca_mini = false; // bundel CA mini tidak dikenali: ulangi dengan bundel bawaan
                        $antre[$kunci] = $path;
                        continue;
                    }
                    if ($galat === 0 && $kode >= 200 && $kode < 300) {
                        $j = json_decode($isi, true);
                        if (!is_array($j)) {
                            throw new RuntimeException('Jawaban Jubelio tidak bisa dibaca.');
                        }
                        $hasil[$kunci] = $j;
                        continue;
                    }
                    if ($kode === 401 && !$sudah_login_ulang) {
                        $sudah_login_ulang = true;
                        $this->hapus_token();
                        $token = $this->login();
                        $antre[$kunci] = $path;
                        continue;
                    }
                    if ($galat !== 0 && $kode === 0) {
                        // tidak ada jawaban sama sekali (DNS gagal, koneksi ditolak, timeout): internet mati, jangan diulang
                        $this->tandai_offline();
                        throw new RuntimeException(self::PESAN_OFFLINE, self::KODE_OFFLINE);
                    }
                    $coba[$kunci] = isset($coba[$kunci]) ? $coba[$kunci] + 1 : 1;
                    if (($kode === 429 || $kode >= 500 || $galat !== 0) && $coba[$kunci] <= 4) {
                        usleep(400000 * $coba[$kunci]);
                        $antre[$kunci] = $path;
                        continue;
                    }
                    if ($kode === 429) {
                        throw new RuntimeException('Jubelio sedang membatasi permintaan. Tunggu beberapa detik, lalu coba lagi.');
                    }
                    throw new RuntimeException('Jubelio menjawab galat ' . $kode . '.');
                }
            }
        } finally {
            foreach ($aktif as $a) {
                curl_multi_remove_handle($mh, $a[1]);
                curl_close($a[1]);
            }
            curl_multi_close($mh);
        }
        return $hasil;
    }

    private function bersih($sku)
    {
        $sku = trim((string) $sku);
        if ($sku === '') {
            throw new RuntimeException('SKU kosong.');
        }
        return $sku;
    }

    // ------------------------------------------------------------ stok & history

    private function path_stok($sku)
    {
        return '/inventory/v2/?' . http_build_query(array(
            'page' => 1, 'page_size' => 25, 'sort_direction' => 'NONE', 'q' => $sku,
            'location_ids' => array_keys(self::$LOKASI),
        ));
    }

    private function path_history($item_id)
    {
        return '/inventory/activity/?' . http_build_query(array(
            'page' => 1, 'page_size' => 50, 'sort_by' => 'transaction_date', 'sort_direction' => 'DESC',
            'itemId' => $item_id, 'source' => 'TRANSFER', 'q' => '',
        ));
    }

    private function baca_stok($j, $sku)
    {
        $item = null;
        foreach ((isset($j['data']) && is_array($j['data'])) ? $j['data'] : array() as $d) {
            if (isset($d['item_code']) && strcasecmp(trim($d['item_code']), $sku) === 0) {
                $item = $d;
                break;
            }
        }
        if (!$item) {
            throw new RuntimeException('SKU ' . $sku . ' tidak ditemukan di Jubelio.');
        }

        $per_lokasi = array();
        foreach ((isset($item['location_stocks']) && is_array($item['location_stocks'])) ? $item['location_stocks'] : array() as $ls) {
            $per_lokasi[(int) $ls['location_id']] = $ls;
        }
        $lokasi = array();
        foreach (self::$LOKASI as $id => $nama) {
            $ls = isset($per_lokasi[$id]) ? $per_lokasi[$id] : array();
            $lokasi[] = array(
                'id'        => $id,
                'nama'      => $nama,
                'on_hand'   => (int) (isset($ls['on_hand']) ? $ls['on_hand'] : 0),
                'on_order'  => (int) (isset($ls['on_order']) ? $ls['on_order'] : 0),
                'reserved'  => (int) (isset($ls['reserved']) ? $ls['reserved'] : 0),
                'available' => (int) (isset($ls['available']) ? $ls['available'] : 0),
            );
        }
        return array('item_id' => (int) $item['item_id'], 'sku' => $item['item_code'], 'lokasi' => $lokasi);
    }

    /** Transaksi sumber TRANSFER halaman 1, dipotong ke 2 tanggal (WIB) terbaru. */
    private function baca_history($j)
    {
        $out = array();
        $tanggal = array();
        foreach ((isset($j['activities']) && is_array($j['activities'])) ? $j['activities'] : array() as $a) {
            if (isset($a['source']) && strtoupper($a['source']) !== 'TRANSFER') {
                continue; // jaga-jaga bila filter sumber diabaikan Jubelio
            }
            $ts = strtotime(isset($a['transaction_date']) ? $a['transaction_date'] : '');
            if (!$ts) {
                continue;
            }
            $hari = gmdate('Y-m-d', $ts + self::WIB);
            if (!in_array($hari, $tanggal, true)) {
                if (count($tanggal) >= 2) {
                    break; // urutan DESC: sisanya lebih lama
                }
                $tanggal[] = $hari;
            }
            $dibuat = !empty($a['created_date']) ? strtotime($a['created_date']) : 0;
            $out[] = array(
                'tanggal'    => $this->tgl($ts, false),
                'diubah'     => $dibuat ? $this->tgl($dibuat, true) : '',
                'lokasi'     => isset($a['location_name']) ? (string) $a['location_name'] : '',
                'qty'        => (int) round((float) (isset($a['qty']) ? $a['qty'] : 0)),
                'sisa'       => (int) round((float) (isset($a['balance']) ? $a['balance'] : 0)),
                'keterangan' => isset($a['description']) ? trim((string) $a['description']) : '',
            );
        }
        return $out;
    }

    private function tgl($ts, $dengan_jam)
    {
        $bln = array('', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des');
        $w = $ts + self::WIB;
        $s = gmdate('d', $w) . ' ' . $bln[(int) gmdate('n', $w)];
        return $dengan_jam ? $s . ' ' . gmdate('H.i', $w) : $s . ' ' . gmdate('Y', $w);
    }

    // ------------------------------------------------------------ cache (berkas kecil di application/cache/jubelio/)

    private function siapkan_dir()
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    private function berkas_hasil($bagian, $sku)
    {
        return $this->dir . 'hasil_' . $bagian . '_' . md5(strtoupper($sku)) . '.json';
    }

    private function cache_baca($bagian, $sku)
    {
        if ($this->ttl <= 0) {
            return null;
        }
        $f = @file_get_contents($this->berkas_hasil($bagian, $sku));
        $c = $f ? json_decode($f, true) : null;
        return (is_array($c) && isset($c['exp'], $c['data']) && $c['exp'] > time()) ? $c['data'] : null;
    }

    private function cache_tulis($bagian, $sku, $hasil)
    {
        if ($this->ttl <= 0) {
            return;
        }
        $this->siapkan_dir();
        @file_put_contents($this->berkas_hasil($bagian, $sku), json_encode(array('exp' => time() + $this->ttl, 'data' => $hasil)), LOCK_EX);
        if (mt_rand(1, 40) === 1) { // sesekali buang berkas hasil yang sudah basi supaya folder tidak menumpuk
            foreach ((array) glob($this->dir . 'hasil_*.json') as $b) {
                // berkas isi bundle (hasil_komp_*) berumur 6 jam; sisanya 10 menit
                $umur = strpos(basename($b), 'hasil_komp_') === 0 ? 25200 : 600;
                if (@filemtime($b) < time() - $umur) {
                    @unlink($b);
                }
            }
        }
    }

    private function item_id_cache($sku)
    {
        $f = @file_get_contents($this->dir . 'item_id.json');
        $m = $f ? json_decode($f, true) : null;
        $k = strtoupper($sku);
        return (is_array($m) && !empty($m[$k])) ? (int) $m[$k] : 0;
    }

    private function item_id_simpan($sku, $item_id)
    {
        $this->siapkan_dir();
        $h = @fopen($this->dir . 'item_id.json', 'c+');
        if (!$h) {
            return;
        }
        if (flock($h, LOCK_EX)) {
            $m = json_decode((string) stream_get_contents($h), true);
            $m = is_array($m) ? $m : array();
            $m[strtoupper($sku)] = (int) $item_id;
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, json_encode($m));
            fflush($h);
            flock($h, LOCK_UN);
        }
        fclose($h);
    }

    // ------------------------------------------------------------ HTTP & token

    /** Satu GET ber-token. Bila dijawab 401, token dibuang dan permintaan diulang satu kali dengan login baru. */
    private function get($path, $ulang = true)
    {
        $r = $this->http('GET', $this->base . $path, null, $this->token());
        if ($r['kode'] === 401 && $ulang) {
            $this->hapus_token();
            return $this->get($path, false);
        }
        return $this->hasil($r);
    }

    private function hasil($r)
    {
        if ($r['kode'] === 429) {
            throw new RuntimeException('Jubelio sedang membatasi permintaan. Tunggu beberapa detik, lalu coba lagi.');
        }
        if ($r['kode'] < 200 || $r['kode'] >= 300) {
            throw new RuntimeException('Jubelio menjawab galat ' . $r['kode'] . '.');
        }
        $j = json_decode($r['isi'], true);
        if (!is_array($j)) {
            throw new RuntimeException('Jawaban Jubelio tidak bisa dibaca.');
        }
        return $j;
    }

    private function token()
    {
        if ($this->token !== null) {
            return $this->token;
        }
        $f = @file_get_contents($this->token_file);
        $t = $f ? json_decode($f, true) : null;
        if (is_array($t) && !empty($t['token']) && !empty($t['exp']) && $t['exp'] > time() + 300) {
            return $this->token = $t['token'];
        }
        return $this->login();
    }

    private function login()
    {
        $email = (string) iresis_secret('jubelio_email', '');
        $sandi = (string) iresis_secret('jubelio_password', '');
        if ($email === '' || $sandi === '') {
            throw new RuntimeException('Akun Jubelio belum diisi di server (jubelio_email dan jubelio_password di secrets.php).');
        }
        $r = $this->http('POST', $this->base . '/login', json_encode(array('email' => $email, 'password' => $sandi)), null);
        if ($r['kode'] >= 400 && $r['kode'] !== 429) {
            // Jubelio menjawab 500 (bukan 401) untuk password salah, jadi semua galat selain 429 dianggap login ditolak.
            throw new RuntimeException('Login Jubelio ditolak (kode ' . $r['kode'] . '). Periksa jubelio_email dan jubelio_password di secrets.php.');
        }
        $j = $this->hasil($r);
        if (empty($j['token'])) {
            throw new RuntimeException('Login Jubelio tidak mengembalikan token.');
        }
        $this->token = (string) $j['token'];
        $this->simpan_token($this->token);
        return $this->token;
    }

    /** Waktu kedaluwarsa dari klaim exp pada JWT; bila tidak terbaca, anggap 1 jam. */
    private function simpan_token($token)
    {
        $exp = time() + 3600;
        $bagian = explode('.', $token);
        if (count($bagian) === 3) {
            $p = json_decode(base64_decode(strtr($bagian[1], '-_', '+/')), true);
            if (is_array($p) && !empty($p['exp'])) {
                $exp = (int) $p['exp'];
            }
        }
        $this->siapkan_dir();
        @file_put_contents($this->token_file, json_encode(array('token' => $token, 'exp' => $exp)), LOCK_EX);
    }

    private function hapus_token()
    {
        $this->token = null;
        @unlink($this->token_file);
    }

    private function opsi($metode, $badan, $token)
    {
        $h = array('Accept: application/json', 'Origin: https://v2.jubelio.com', 'Referer: https://v2.jubelio.com/');
        if ($token) {
            $h[] = 'Authorization: ' . $token;
        }
        $o = array(
            CURLOPT_CUSTOMREQUEST  => $metode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) iresis',
        );
        if ($badan !== null) {
            $h[] = 'Content-Type: application/json';
            $o[CURLOPT_POSTFIELDS] = $badan;
        }
        $o[CURLOPT_HTTPHEADER] = $h;
        $ca = __DIR__ . '/jubelio_ca.pem';
        if ($this->ca_mini && is_file($ca)) {
            $o[CURLOPT_CAINFO] = $ca;
        }
        return $o;
    }

    /** Kode RuntimeException untuk "internet mati / Jubelio tidak terjangkau" (dibedakan dari galat jawaban Jubelio). */
    const KODE_OFFLINE = 599;
    const PESAN_OFFLINE = 'Data stok Jubelio tidak tersedia karena jaringan internet sedang mati.';
    /** Setelah gagal terhubung, request berikutnya langsung gagal selama sekian detik (tanpa menunggu timeout lagi). */
    const JEDA_OFFLINE_DETIK = 15;

    /** Lempar galat offline bila koneksi baru saja gagal (tanpa menunggu timeout lagi). */
    private function cek_offline()
    {
        $t = @filemtime($this->dir . 'offline.txt');
        if ($t !== false && (time() - $t) < self::JEDA_OFFLINE_DETIK) {
            throw new RuntimeException(self::PESAN_OFFLINE, self::KODE_OFFLINE);
        }
    }

    private function tandai_offline()
    {
        $this->siapkan_dir();
        @file_put_contents($this->dir . 'offline.txt', date('c'));
    }

    private function http($metode, $url, $badan, $token)
    {
        $tanda = $this->dir . 'offline.txt';
        $this->cek_offline();
        $c = curl_init($url);
        curl_setopt_array($c, $this->opsi($metode, $badan, $token));
        $isi = curl_exec($c);
        $kode = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $galat = curl_errno($c);
        curl_close($c);
        // 60/77 = sertifikat tidak dikenali oleh bundel CA yang dipakai: coba sekali lagi dengan bundel bawaan.
        if (($galat === 60 || $galat === 77) && $this->ca_mini) {
            $this->ca_mini = false;
            function_exists('log_message') && log_message('error', 'Jubelio_stok: verifikasi TLS gagal dengan jubelio_ca.pem (errno ' . $galat . '); pakai bundel bawaan. Perbarui jubelio_ca.pem.');
            return $this->http($metode, $url, $badan, $token);
        }
        if ($isi === false || $galat) {
            $this->tandai_offline();
            throw new RuntimeException(self::PESAN_OFFLINE, self::KODE_OFFLINE);
        }
        if (is_file($tanda)) {
            @unlink($tanda);
        }
        return array('kode' => $kode, 'isi' => (string) $isi);
    }
}
