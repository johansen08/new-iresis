<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Penyimpanan rekaman video packing.
 *
 * Satu baris tblvideopacking = satu sesi rekam (satu resi, satu kali packing).
 * Berkasnya sendiri ditulis bertahap oleh Packer::upload_video_packing karena
 * browser mengirim rekaman per potongan; model ini cuma mengurus metadatanya.
 */
class Video_packing_fcd extends CI_Model
{
    /**
     * Folder root tempat semua rekaman disimpan, kalau secrets.php tidak
     * menentukan lain (kunci 'video_packing_dir').
     *
     * Sengaja DI LUAR document root: berkasnya besar (±15-20 MB/menit pada
     * 1080p) dan tidak boleh ikut disalin/di-backup bersama kode, dan supaya
     * tidak bisa diunduh siapa pun yang tahu nomor resinya -- videonya hanya
     * bisa diputar lewat Cs::putar_video_packing() yang memeriksa login.
     * Konsekuensinya Apache tidak bisa menyajikan berkasnya langsung; lihat
     * url_video().
     */
    const ROOT_UPLOAD_DEFAULT = 'C:/video-packing/';

    /**
     * Folder root yang berlaku, selalu berakhiran '/'.
     *
     * Dibaca dari secrets.php supaya folder dev dan produksi di PC yang sama
     * tidak saling menimpa (folder dev diarahkan ke tempat lain).
     */
    public function root_upload()
    {
        if (!function_exists('iresis_secret')) {
            require_once APPPATH . 'config/secrets_load.php';
        }

        $root = (string) iresis_secret('video_packing_dir', self::ROOT_UPLOAD_DEFAULT);
        $root = str_replace('\\', '/', trim($root));

        if ($root === '') {
            $root = self::ROOT_UPLOAD_DEFAULT;
        }

        return rtrim($root, '/') . '/';
    }

    /**
     * Path absolut folder penyimpanan, dibuat kalau belum ada.
     *
     * Rekaman baru semuanya ditaruh langsung di folder root ($folder kosong):
     * satu resi satu berkas bernama nomor resinya, jadi tidak perlu dipisah per
     * tanggal lagi. Baris lama yang folder-nya masih berisi tanggal tetap
     * dilayani apa adanya supaya videonya tidak hilang.
     */
    public function folder_path($folder)
    {
        $path = $this->root_upload() . ($folder === '' || $folder === NULL ? '' : $folder . '/');

        if (!is_dir($path)) {
            mkdir($path, 0777, TRUE);
        }

        return $path;
    }

    /**
     * URL untuk memutar satu rekaman, dipakai sebagai src tag <video>.
     *
     * Bukan URL berkas langsung -- foldernya di luar document root -- melainkan
     * endpoint yang mengalirkan isinya (Cs::putar_video_packing). Kuncinya id
     * baris, bukan nama berkas, supaya path apa pun tidak pernah lewat URL.
     */
    public function url_video($row)
    {
        return base_url('cs/putar-video-packing/' . (int) $row->id_videopacking);
    }

    /** Path absolut berkas satu baris rekaman. */
    public function path_berkas($row)
    {
        return $this->root_upload() . $this->sub_path($row);
    }

    /** Subfolder di bawah root tempat hasil konversi MP4 disimpan. */
    const SUBFOLDER_MP4 = 'mp4';

    /**
     * Nama berkas MP4 untuk satu rekaman: nama WebM-nya dengan ekstensi .mp4.
     * Bagian 2+ ikut terbawa (TESTCAM03-2.webm -> TESTCAM03-2.mp4).
     */
    public function nama_mp4_untuk($row)
    {
        return preg_replace('/\.webm$/i', '', (string) $row->nama_file) . '.mp4';
    }

    /**
     * Path absolut hasil MP4. Dipisah ke subfolder mp4/ supaya folder utama
     * tetap satu resi satu berkas WebM, dan supaya bersih-bersih MP4 (yang bisa
     * dibuat ulang kapan saja) tidak perlu menyentuh rekaman aslinya.
     */
    public function path_mp4($row)
    {
        $nama = !empty($row->mp4_nama_file) ? $row->mp4_nama_file : $this->nama_mp4_untuk($row);

        return $this->root_upload() . self::SUBFOLDER_MP4 . '/' . $nama;
    }

    /** Apakah MP4 untuk baris ini sudah jadi dan berkasnya memang ada. */
    public function mp4_siap($row)
    {
        return isset($row->mp4_status) && $row->mp4_status === 'SIAP' && is_file($this->path_mp4($row));
    }

    /** URL unduh MP4 (Cs::unduh_video_mp4); dipakai tombol di halaman CS. */
    public function url_mp4($row)
    {
        return base_url('cs/unduh-video-mp4/' . (int) $row->id_videopacking);
    }

    public function get_by_id($id)
    {
        return $this->db->get_where('tblvideopacking', ['id_videopacking' => (int) $id])->row();
    }

    private function sub_path($row)
    {
        $folder = isset($row->folder) ? (string) $row->folder : '';

        return ($folder === '' ? '' : $folder . '/') . $row->nama_file;
    }

    /**
     * Nama berkas untuk sebuah resi.
     *
     * Nomor resi ikut jadi nama berkas, jadi harus dikunci sekeras kode sesi
     * dulu: apa pun di luar huruf, angka, titik, strip, dan garis bawah diganti
     * supaya tidak bisa dipakai keluar dari folder upload.
     *
     * Bagian 1 memakai nomor resinya apa adanya. Bagian 2 dan seterusnya diberi
     * akhiran -2, -3, dan seterusnya: namanya sengaja mirip supaya berurutan
     * bersebelahan waktu folder diurutkan, tapi tetap berkas terpisah karena
     * rekaman lanjutan setelah tab mati memang tidak bisa disatukan.
     *
     * @return string Nama berkas, atau '' kalau resinya tidak menyisakan nama
     *                yang aman sama sekali.
     */
    public function nama_file_untuk($noresi, $bagian = 1)
    {
        $bersih = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $noresi);
        $bersih = trim($bersih, '.');
        $bersih = substr($bersih, 0, 100);

        if ($bersih === '' || $bersih === '_') {
            return '';
        }

        $bagian = (int) $bagian;
        if ($bagian > 1) {
            $bersih .= '-' . $bagian;
        }

        return $bersih . '.webm';
    }

    /**
     * Nomor bagian untuk rekaman berikutnya dari sebuah resi.
     *
     * Nisan DIBATALKAN tidak dihitung: berkasnya sudah dibuang, jadi nomornya
     * boleh dipakai ulang dan resi yang batal lalu discan lagi tetap mulai dari
     * bagian 1.
     */
    public function bagian_berikutnya($noresi)
    {
        $this->db
            ->select('MAX(bagian) AS terakhir')
            ->where('noresi', $noresi)
            ->where('status !=', 'DIBATALKAN');

        // Rekaman ulang (Fake Video Packing) punya penomoran sendiri dan tidak
        // boleh menggeser nomor bagian rekaman packing asli.
        if ($this->punya_kolom_jenis()) {
            $this->db->where('jenis', self::JENIS_NORMAL);
        }

        $row = $this->db->get('tblvideopacking')->row();

        return ($row && $row->terakhir) ? ((int) $row->terakhir + 1) : 1;
    }

    /**
     * Apakah tabel yang sedang dipakai sudah punya kolom `jenis`.
     *
     * Kolom ini ditambah migrasi bootstrap di prod, sedangkan Mode Arsip membaca
     * iresis_arsip yang baru ikut punya kolomnya setelah sinkron struktur
     * (`cron arsip_harian cek_skema`). Tanpa pemeriksaan ini, CS yang membuka
     * Video Packing di Mode Arsip akan kena error SQL pada selang itu.
     */
    private $ada_kolom_jenis = NULL;

    public function punya_kolom_jenis()
    {
        if ($this->ada_kolom_jenis === NULL) {
            $this->ada_kolom_jenis = (bool) $this->db->field_exists('jenis', 'tblvideopacking');
        }

        return $this->ada_kolom_jenis;
    }

    /** Rekaman packing asli (Scan Resi Packer Webcam). */
    const JENIS_NORMAL = 'NORMAL';

    /** Rekaman ulang dari menu Fake Video Packing; namanya berakhiran -F. */
    const JENIS_FAKE = 'FAKE';

    /**
     * Nama berkas rekaman ulang: "<noresi>-F.webm", lalu "-F2", "-F3", dst.
     * kalau resinya direkam ulang lebih dari sekali -- rekaman ulang yang lama
     * tidak boleh tertimpa. Pembersihan nomor resinya sama dengan
     * nama_file_untuk() (lihat catatan di sana).
     *
     * @return string Nama berkas, atau '' kalau resinya tidak menyisakan nama aman.
     */
    public function nama_file_fake($noresi, $urutan = 1)
    {
        $dasar = $this->nama_file_untuk($noresi, 1);
        if ($dasar === '') {
            return '';
        }

        $dasar  = preg_replace('/\.webm$/i', '', $dasar);
        $urutan = max(1, (int) $urutan);

        return $dasar . '-F' . ($urutan > 1 ? $urutan : '') . '.webm';
    }

    /**
     * Nomor urut rekaman ulang berikutnya untuk sebuah resi. Nisan DIBATALKAN
     * tidak dihitung, sama seperti bagian_berikutnya().
     */
    public function urutan_fake_berikutnya($noresi)
    {
        $row = $this->db
            ->select('MAX(bagian) AS terakhir')
            ->where('noresi', $noresi)
            ->where('status !=', 'DIBATALKAN')
            ->where('jenis', self::JENIS_FAKE)
            ->get('tblvideopacking')
            ->row();

        return ($row && $row->terakhir) ? ((int) $row->terakhir + 1) : 1;
    }

    /**
     * Apakah nama berkas ini sudah dipakai resi LAIN.
     *
     * Akhiran bagian memakai karakter yang juga bisa muncul di nomor resi, jadi
     * resi bernama "X-2" menghasilkan nama yang sama dengan bagian 2 milik resi
     * "X". Jarang terjadi, tapi akibatnya video satu resi menimpa video resi
     * lain tanpa jejak -- jadi dicegat, bukan diharapkan tidak terjadi.
     */
    public function nama_dipakai_resi_lain($noresi, $nama_file)
    {
        return (bool) $this->db
            ->where('nama_file', $nama_file)
            ->where('noresi !=', $noresi)
            ->where('status !=', 'DIBATALKAN')
            ->get('tblvideopacking')
            ->row();
    }

    public function get_by_kode_sesi($kode_sesi)
    {
        return $this->db->get_where('tblvideopacking', ['kode_sesi' => $kode_sesi])->row();
    }

    /** Dipanggil saat potongan pertama masuk. */
    public function mulai_sesi($data)
    {
        $this->db->insert('tblvideopacking', $data);
        return $this->db->insert_id();
    }

    public function update_sesi($kode_sesi, $data)
    {
        $this->db->where('kode_sesi', $kode_sesi)->update('tblvideopacking', $data);
        return $this->db->affected_rows();
    }

    // ------------------------------------------------------- penyambungan potongan

    /** Subfolder di bawah root untuk status urutan + potongan yang datang lebih awal. */
    const SUBFOLDER_SPOOL = '_spool';

    /**
     * Folder spool satu sesi rekam, '' kalau kode sesinya tidak aman dipakai
     * sebagai nama folder. Tidak dibuat di sini.
     */
    public function dir_spool($kode_sesi)
    {
        if (!preg_match('/^[A-Za-z0-9]{10,40}$/', (string) $kode_sesi)) {
            return '';
        }

        return $this->root_upload() . self::SUBFOLDER_SPOOL . '/' . $kode_sesi . '/';
    }

    /**
     * Kunci per sesi rekam (kunci bernama MariaDB, milik koneksi ini). Potongan
     * satu sesi boleh tiba bersamaan (kirim ulang, atau nanti paralel), padahal
     * status urutan dan berkasnya baca-ubah-tulis. Kunci dilepas sendiri saat
     * koneksi ditutup, jadi exit di tengah request tidak menyisakan kunci.
     *
     * @return bool FALSE kalau kunci tidak didapat dalam $tunggu_detik.
     */
    public function kunci_sesi($kode_sesi, $tunggu_detik = 20)
    {
        $row = $this->db->query('SELECT GET_LOCK(?, ?) AS k', ['vp_' . $kode_sesi, (int) $tunggu_detik])->row();

        return $row && (int) $row->k === 1;
    }

    public function lepas_kunci_sesi($kode_sesi)
    {
        $this->db->query('SELECT RELEASE_LOCK(?)', ['vp_' . $kode_sesi]);
    }

    /** Hapus spool satu sesi (status + potongan yang tersisa). Aman dipanggil berulang. */
    public function hapus_spool($kode_sesi)
    {
        $dir = $this->dir_spool($kode_sesi);
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        foreach ((array) glob($dir . '*') as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }

        @rmdir($dir);
    }

    /**
     * Buang spool sesi yang sudah lama tidak disentuh (rekaman yang mati di
     * tengah jalan meninggalkan status dan potongan yatim). Umur diukur dari
     * berkas status, yang ditulis ulang setiap ada potongan masuk.
     *
     * @return int jumlah folder yang dibuang
     */
    public function bersihkan_spool_lama($umur_detik)
    {
        $induk = $this->root_upload() . self::SUBFOLDER_SPOOL . '/';
        if (!is_dir($induk)) {
            return 0;
        }

        $batas  = time() - (int) $umur_detik;
        $dibuang = 0;

        foreach ((array) glob($induk . '*', GLOB_ONLYDIR) as $dir) {
            $acuan = @filemtime($dir . '/status.json');
            if ($acuan === FALSE) {
                $acuan = @filemtime($dir);
            }

            if ($acuan !== FALSE && $acuan < $batas) {
                $this->hapus_spool(basename($dir));
                $dibuang++;
            }
        }

        return $dibuang;
    }

    /**
     * Baca status urutan sesi: b = nomor potongan berikutnya yang harus
     * disambung ke berkas, a = nomor potongan penutup (NULL kalau belum tiba),
     * d = durasi (detik) yang dilaporkan potongan terakhir yang sudah disambung.
     *
     * @return array|null NULL kalau belum ada atau rusak.
     */
    private function baca_status_urutan($dir)
    {
        $isi = @file_get_contents($dir . 'status.json');
        $st  = $isi === FALSE ? NULL : json_decode($isi, TRUE);

        if (!is_array($st) || !isset($st['b']) || !is_int($st['b']) || $st['b'] < 0) {
            return NULL;
        }

        return [
            'b' => $st['b'],
            'a' => (isset($st['a']) && is_int($st['a'])) ? $st['a'] : NULL,
            'd' => (isset($st['d']) && is_int($st['d'])) ? $st['d'] : 0,
        ];
    }

    private function tulis_status_urutan($dir, array $st)
    {
        return @file_put_contents($dir . 'status.json', json_encode($st)) !== FALSE;
    }

    /**
     * Sambung satu potongan ke berkas rekaman. Idempoten dan tahan urutan:
     *
     *  - seq < berikutnya  -> sudah pernah disambung (kirim ulang): dibuang;
     *  - seq = berikutnya  -> disambung, lalu potongan yang sempat datang lebih
     *                         awal dan sudah berurutan ikut disambung;
     *  - seq > berikutnya  -> disimpan di spool sampai gilirannya tiba.
     *
     * Dulu semua potongan langsung di-append: potongan yang dikirim ulang
     * (jawaban hilang padahal tulisannya berhasil) menggandakan isi berkas, dan
     * potongan seq 0 yang terkirim ulang menimpa berkas dari awal.
     *
     * Wajib dipanggil di bawah kunci_sesi().
     *
     * @param bool $sesi_ada baris sesi sudah ada di tabel. Kalau belum, sisa
     *                       status dari percobaan sebelumnya (baris gagal dibuat)
     *                       dibuang. Kalau sudah ada tapi statusnya tidak ada
     *                       (sesi yang berjalan sebelum mekanisme ini ada),
     *                       potongan diterima apa adanya seperti dulu.
     * @return array hasil: 'ditulis' | 'ditunda' | 'duplikat' | 'gagal';
     *               berikut = nomor potongan berikutnya yang ditunggu;
     *               selesai = semua potongan s.d. penutup sudah tersambung;
     *               durasi  = durasi terakhir yang tersambung (0 kalau belum ada).
     */
    public function terapkan_potongan($path, $kode_sesi, $seq, $tmp_file, $terakhir, $durasi, $sesi_ada)
    {
        $dir = $this->dir_spool($kode_sesi);
        if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0777, TRUE) && !is_dir($dir))) {
            return ['hasil' => 'gagal', 'berikut' => 0, 'selesai' => FALSE, 'durasi' => 0];
        }

        $st = $sesi_ada ? $this->baca_status_urutan($dir) : NULL;

        if ($st === NULL) {
            if (!$sesi_ada) {
                foreach ((array) glob($dir . '*.part') as $sisa) {
                    @unlink($sisa);
                }
            }

            $st = ['b' => $sesi_ada ? $seq : 0, 'a' => NULL, 'd' => 0];
        }

        if ($terakhir) {
            $st['a'] = $seq;
        }

        if ($seq < $st['b']) {
            $hasil = 'duplikat';
        } elseif ($seq === $st['b']) {
            $isi = file_get_contents($tmp_file);
            if ($isi === FALSE || file_put_contents($path, $isi, $seq === 0 ? 0 : FILE_APPEND) === FALSE) {
                return ['hasil' => 'gagal', 'berikut' => $st['b'], 'selesai' => FALSE, 'durasi' => $st['d']];
            }

            $st['b'] = $seq + 1;
            $st['d'] = $durasi > 0 ? (int) $durasi : $st['d'];
            $hasil   = 'ditulis';

            // Potongan yang datang lebih awal dan sekarang sudah berurutan.
            while (($cocok = glob($dir . $st['b'] . '-*.part', GLOB_NOSORT)) && isset($cocok[0])) {
                $in  = @fopen($cocok[0], 'rb');
                $out = @fopen($path, 'ab');
                $ok  = $in && $out && stream_copy_to_stream($in, $out) !== FALSE;

                if ($in) { fclose($in); }
                if ($out) { fclose($out); }

                if (!$ok) {
                    break; // potongan tetap di spool; dicoba lagi di potongan berikutnya
                }

                if (preg_match('/-(\d+)\.part$/', $cocok[0], $m) && (int) $m[1] > 0) {
                    $st['d'] = (int) $m[1];
                }

                @unlink($cocok[0]);
                $st['b']++;
            }
        } else {
            $tujuan = $dir . $seq . '-' . max(0, (int) $durasi) . '.part';
            $tersimpan = @move_uploaded_file($tmp_file, $tujuan) || @copy($tmp_file, $tujuan);

            if (!$tersimpan) {
                return ['hasil' => 'gagal', 'berikut' => $st['b'], 'selesai' => FALSE, 'durasi' => $st['d']];
            }

            $hasil = 'ditunda';
        }

        if ($hasil !== 'duplikat' || $terakhir) {
            $this->tulis_status_urutan($dir, $st);
        }

        return [
            'hasil'   => $hasil,
            'berikut' => $st['b'],
            'selesai' => ($st['a'] !== NULL && $st['b'] > $st['a']),
            'durasi'  => $st['d'],
        ];
    }

    /**
     * Rekaman untuk satu resi, diurutkan menurut nomor bagian.
     *
     * Normalnya cuma satu baris. Kalau tab packer sempat mati di tengah packing,
     * isinya beberapa bagian yang harus ditonton berurutan -- karena itu urutannya
     * menaik, bukan terbaru dulu.
     */
    public function get_by_resi($noresi)
    {
        $this->db->select('v.*, u.name AS nama_packer');
        $this->db->from('tblvideopacking v');
        $this->db->join('tbluser u', 'u.id_user = v.id_user', 'left');
        $this->db->where('v.noresi', $noresi);
        // Sesi yang dibatalkan hanya tersisa sebagai nisan tanpa berkas; jangan
        // ikut ditawarkan ke CS.
        $this->db->where('v.status !=', 'DIBATALKAN');
        // Berkasnya sudah dibuang manual (berkas_dihapus = 1): barisnya tinggal jejak, jangan ditawarkan ke CS.
        $this->db->where('v.berkas_dihapus', 0);
        // Rekaman asli dulu (menurut nomor bagian), rekaman ulang -F sesudahnya.
        if ($this->punya_kolom_jenis()) {
            $this->db->order_by("(v.jenis = 'FAKE')", 'ASC', FALSE);
        }
        $this->db->order_by('v.bagian', 'ASC');
        $this->db->order_by('v.mulai_at', 'ASC');

        return $this->db->get()->result();
    }

    /**
     * Isi resi yang direkam: toko, status pesanan, dan SKU beserta qty-nya.
     *
     * Dipakai CS untuk mencocokkan apa yang dimasukkan packer di video dengan
     * apa yang seharusnya ada di resi. Dua query kecil (resi lalu detailnya,
     * keduanya lewat index) -- tidak ada JOIN ke tabel besar lain.
     *
     * @return array|null null kalau resinya tidak ada di tblprintresi.
     */
    public function info_resi($noresi)
    {
        $resi = $this->db
            ->select('id_printresi, toko, status_pesanan')
            ->where('noresi', $noresi)
            ->limit(1)
            ->get('tblprintresi')
            ->row();

        if (!$resi) {
            return null;
        }

        // Picker yang mengambil barang resi ini (satu baris per resi, kolom id_resi UNIQUE).
        $picker = $this->db
            ->select('u.name')
            ->from('tblresiambilbarang rab')
            ->join('tbluser u', 'u.id_user = rab.yangambil_pegawai', 'left')
            ->where('rab.id_resi', (int) $resi->id_printresi)
            ->limit(1)
            ->get()
            ->row();

        $rows = $this->db
            ->select('d.sku, d.jumlah, d.no_rak, d.no_pesanan, d.status_kurangan, d.qty_kurang, s.nama_sku, s.variasi, s.link_foto, s.foto_lokal')
            ->from('tbldetailprintresi d')
            ->join('tblsku s', 's.id_sku = d.sku', 'left')
            ->where('d.id_resi', (int) $resi->id_printresi)
            ->order_by('d.id_detail_resi', 'ASC')
            ->get()
            ->result();

        $items = [];
        $pesanan = [];
        $total_qty = 0;
        foreach ($rows as $r) {
            $qty = (int) $r->jumlah;
            $np = trim((string) $r->no_pesanan);
            if ($np !== '' && !in_array($np, $pesanan, true)) {
                $pesanan[] = $np;
            }
            $total_qty += $qty;
            $lokal = foto_sku_lokal_url($r->link_foto, $r->foto_lokal);
            $items[] = [
                'sku'         => $r->sku,
                'nama'        => $r->nama_sku ? $r->nama_sku : '',
                'variasi'     => $r->variasi ? $r->variasi : '',
                'qty'         => $qty,
                'rak'         => $r->no_rak ? $r->no_rak : '',
                'foto'        => $r->link_foto ? $r->link_foto : $lokal,
                'foto_lokal'  => $r->link_foto ? $lokal : '',
                'kurang'      => ($r->status_kurangan && $r->status_kurangan !== 'Tidak') ? (int) $r->qty_kurang : 0,
            ];
        }

        return [
            'toko'           => $resi->toko ? $resi->toko : '',
            'status_pesanan' => $resi->status_pesanan ? $resi->status_pesanan : '',
            'no_pesanan'     => $pesanan,
            'nama_picker'    => ($picker && $picker->name) ? $picker->name : '',
            'items'          => $items,
            'total_sku'      => count($items),
            'total_qty'      => $total_qty,
        ];
    }

    // ------------------------------------------------------------ finalisasi

    /**
     * Berapa lama status PROSES remux boleh bertahan sebelum dianggap
     * ditinggalkan (cron mati di tengah ffmpeg) dan dikembalikan ke antrian.
     * (Antrian MP4 tidak memakai ambang waktu -- lihat pulihkan_mp4_terlantar().)
     */
    const PROSES_BASI_MENIT = 90;

    /**
     * Ambil satu rekaman yang belum di-remux dan tandai PROSES -- atomik.
     *
     * Klaimnya lewat UPDATE bersyarat, bukan SELECT lalu UPDATE: cron dijadwalkan
     * tiap menit dan transcode bisa lebih lama dari itu, jadi dua proses cron
     * bisa hidup bersamaan; tanpa ini keduanya me-remux berkas yang sama dan
     * saling menimpa. Hanya rekaman yang sudah selesai/terputus yang diambil --
     * yang masih MEREKAM berkasnya masih terus bertambah.
     *
     * @return object|null Baris yang berhasil diklaim.
     */
    public function klaim_finalisasi()
    {
        $this->lepas_proses_basi('finalisasi', 'BELUM');

        $kandidat = $this->db
            ->select('id_videopacking')
            ->where('finalisasi', 'BELUM')
            ->where('berkas_dihapus', 0)
            ->where_in('status', ['SELESAI', 'TERPUTUS'])
            ->order_by('selesai_at', 'ASC')
            ->order_by('id_videopacking', 'ASC')
            ->limit(1)
            ->get('tblvideopacking')
            ->row();

        if (!$kandidat) {
            return null;
        }

        $this->db
            ->set('finalisasi', 'PROSES')
            ->set('finalisasi_percobaan', 'finalisasi_percobaan + 1', FALSE)
            ->set('finalisasi_at', date('Y-m-d H:i:s'))
            ->where('id_videopacking', $kandidat->id_videopacking)
            ->where('finalisasi', 'BELUM')
            ->update('tblvideopacking');

        return $this->db->affected_rows() > 0 ? $this->get_by_id($kandidat->id_videopacking) : null;
    }

    /** Nama kunci MariaDB (GET_LOCK) yang dipegang proses yang sedang transcode MP4. */
    const KUNCI_TRANSCODE_MP4 = 'iresis_video_packing_transcode_mp4';

    /**
     * Pegang kunci "satu transcode MP4 pada satu waktu" di server.
     *
     * Transcode boleh dipicu dari dua arah -- cron tiap menit dan worker yang
     * dilepas Cs::minta_video_mp4 begitu CS menekan tombol -- jadi pembatasnya
     * tidak bisa lagi mengandalkan hitungan baris PROSES: dua proses yang
     * memeriksa bersamaan sama-sama melihat nol. Kunci bernama MariaDB melekat
     * pada koneksi, jadi otomatis lepas kalau proses pemegangnya mati di
     * tengah ffmpeg; tidak ada status "terkunci selamanya" yang harus dipulihkan.
     *
     * @param  int  $tunggu_detik Berapa lama menunggu kalau kunci sedang dipegang.
     * @return bool TRUE kalau kunci berhasil dipegang.
     */
    public function kunci_transcode_mp4($tunggu_detik = 0)
    {
        $row = $this->db->query(
            'SELECT GET_LOCK(?, ?) AS dapat',
            [self::KUNCI_TRANSCODE_MP4, (int) $tunggu_detik]
        )->row();

        return $row && (int) $row->dapat === 1;
    }

    public function lepas_kunci_transcode_mp4()
    {
        $this->db->query('SELECT RELEASE_LOCK(?)', [self::KUNCI_TRANSCODE_MP4]);
    }

    /**
     * Kembalikan ke antrian baris MP4 yang ditinggalkan proses yang mati.
     *
     * Hanya boleh dipanggil oleh pemegang kunci_transcode_mp4(): selama kunci
     * dipegang tidak ada transcode lain yang hidup, jadi setiap baris yang
     * masih PROSES pasti sisa proses yang terhenti (task dibunuh, PC restart).
     * Sebelumnya baris seperti ini memblokir seluruh antrian sampai tiga jam.
     *
     * @return int Jumlah baris yang dipulihkan.
     */
    public function pulihkan_mp4_terlantar()
    {
        $this->db
            ->where('mp4_status', 'PROSES')
            ->update('tblvideopacking', [
                'mp4_status' => 'ANTRI',
                'mp4_pesan'  => 'Proses sebelumnya terhenti di tengah; diulang.',
            ]);

        return $this->db->affected_rows();
    }

    /**
     * Ambil satu permintaan MP4 yang mengantre dan tandai PROSES -- atomik,
     * alasannya sama dengan klaim_finalisasi(). Rekaman yang remux-nya sedang
     * berjalan dilewati dulu: berkas sumbernya sebentar lagi diganti.
     * Pemanggil harus sudah memegang kunci_transcode_mp4().
     */
    public function klaim_mp4()
    {
        $kandidat = $this->db
            ->select('id_videopacking')
            ->where('mp4_status', 'ANTRI')
            ->where('finalisasi !=', 'PROSES')
            ->where('berkas_dihapus', 0)
            ->where_in('status', ['SELESAI', 'TERPUTUS'])
            ->order_by('mp4_diminta_at', 'ASC')
            ->order_by('id_videopacking', 'ASC')
            ->limit(1)
            ->get('tblvideopacking')
            ->row();

        if (!$kandidat) {
            return null;
        }

        $this->db
            ->set('mp4_status', 'PROSES')
            ->set('mp4_percobaan', 'mp4_percobaan + 1', FALSE)
            ->where('id_videopacking', $kandidat->id_videopacking)
            ->where('mp4_status', 'ANTRI')
            ->update('tblvideopacking');

        return $this->db->affected_rows() > 0 ? $this->get_by_id($kandidat->id_videopacking) : null;
    }

    /**
     * Kembalikan ke antrian baris remux yang terlalu lama di PROSES.
     * finalisasi_at diisi saat klaim, jadi ambangnya langsung dari situ.
     */
    private function lepas_proses_basi($kolom, $status_antri)
    {
        $this->db
            ->where('finalisasi_at <', date('Y-m-d H:i:s', time() - (self::PROSES_BASI_MENIT * 60)))
            ->where($kolom, 'PROSES')
            ->update('tblvideopacking', [$kolom => $status_antri]);
    }

    public function update_by_id($id, $data)
    {
        $this->db->where('id_videopacking', (int) $id)->update('tblvideopacking', $data);
        return $this->db->affected_rows();
    }

    /**
     * Catat permintaan MP4 dari CS. Hanya baris TIDAK/GAGAL yang boleh
     * dimasukkan ulang ke antrian; yang sudah ANTRI/PROSES/SIAP dibiarkan.
     *
     * @return bool TRUE kalau baris berhasil dimasukkan ke antrian.
     */
    public function minta_mp4($id, $id_user)
    {
        $this->db
            ->where('id_videopacking', (int) $id)
            ->where_in('mp4_status', ['TIDAK', 'GAGAL'])
            ->update('tblvideopacking', [
                'mp4_status'       => 'ANTRI',
                'mp4_percobaan'    => 0,
                'mp4_pesan'        => NULL,
                'mp4_diminta_at'   => date('Y-m-d H:i:s'),
                'mp4_diminta_oleh' => $id_user ? (int) $id_user : NULL,
            ]);

        return $this->db->affected_rows() > 0;
    }
}
