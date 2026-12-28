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

        $root = rtrim($root, '/') . '/';

        // Profil retur: folder terpisah (video-retur) di drive yang sama dengan folder utama video packing
        // kecuali video_retur_dir diisi di secrets.php.
        if ($this->profil_retur) {
            $retur = str_replace('\\', '/', trim((string) iresis_secret('video_retur_dir', '')));

            return $retur !== '' ? rtrim($retur, '/') . '/' : $this->saudara($root, 'video-retur');
        }

        return $root;
    }

    // ------------------------------------------------------------ profil retur

    /**
     * Folder video retur terpisah dari video packing, dengan alur yang sama: ditulis dulu di folder cepat (C:),
     * dipindah ke folder utama (D:) oleh Cron::pindah_video, path tercatat di tblvideopacking.path_simpan.
     *
     *   video packing : video_packing_dir_cepat (C:/video-packing-cepat/) -> video_packing_dir (D:/video-packing/)
     *   video retur   : video_retur_dir_cepat   (C:/video-retur-cepat/)   -> video_retur_dir   (D:/video-retur/)
     *
     * Kunci secrets video_retur_dir / video_retur_dir_cepat opsional; bila kosong diturunkan dari folder packing
     * (folder "video-retur" / "video-retur-cepat" di samping folder packing, jadi folder dev ikut terpisah).
     * Semua method path (root_*, cari_berkas, path_tulis, dir_spool, ...) mengikuti profil yang aktif.
     */
    private $profil_retur = FALSE;

    /** Pilih profil folder untuk pemanggilan berikutnya. Mengembalikan $this. */
    public function profil_retur($retur = TRUE)
    {
        $this->profil_retur = (bool) $retur;

        return $this;
    }

    /** Folder "$nama/" yang sejajar dengan $root (mis. D:/video-packing/ -> D:/video-retur/). */
    private function saudara($root, $nama)
    {
        $induk = dirname(rtrim($root, '/'));

        return ($induk === '.' || $induk === '' ? '' : rtrim($induk, '/') . '/') . $nama . '/';
    }

    /** Jalankan $f dengan profil sesuai jenis baris, lalu kembalikan profil semula. */
    private function dengan_profil_baris($row, callable $f)
    {
        $lama = $this->profil_retur;
        $this->profil_retur = (isset($row->jenis) && $row->jenis === self::JENIS_RETUR);
        try {
            return $f();
        } finally {
            $this->profil_retur = $lama;
        }
    }

    /** Path tulis (mis. MP4 hasil konversi) di folder yang sesuai jenis baris. */
    public function path_tulis_untuk($row, $sub)
    {
        return $this->dengan_profil_baris($row, function () use ($sub) {
            return $this->path_tulis($sub);
        });
    }

    /**
     * Bawaan sisa ruang minimum drive cepat (GB). Di bawah ini rekaman baru
     * langsung ditulis ke folder utama: drive cepat (C:) dipakai bersama data
     * MariaDB, jadi tidak boleh sampai penuh.
     */
    const SISA_MIN_CEPAT_GB = 100;

    /**
     * Folder penampungan cepat (SSD), kunci `video_packing_dir_cepat`. '' kalau
     * tidak diisi -- semua rekaman langsung ke root_upload() seperti biasa.
     *
     * Rekaman ditulis di sini dulu lalu dipindah ke root_upload() (HDD) di luar
     * jam kerja oleh Cron::pindah_video. Banyak PC menulis potongan 2 detik
     * sekaligus membuat HDD SMR macet (7 Des 2026). Pembaca tidak perlu tahu
     * berkasnya sedang di mana: lihat cari_berkas().
     */
    public function root_cepat()
    {
        if (!function_exists('iresis_secret')) {
            require_once APPPATH . 'config/secrets_load.php';
        }

        $root = str_replace('\\', '/', trim((string) iresis_secret('video_packing_dir_cepat', '')));
        $root = $root === '' ? '' : rtrim($root, '/') . '/';

        if ($this->profil_retur) {
            $retur = str_replace('\\', '/', trim((string) iresis_secret('video_retur_dir_cepat', '')));
            if ($retur !== '') {
                return rtrim($retur, '/') . '/';
            }

            return $root === '' ? '' : $this->saudara($root, 'video-retur-cepat');
        }

        return $root;
    }

    /** Root untuk berkas BARU: folder cepat bila ada dan masih longgar, selain itu folder utama. */
    public function root_tulis()
    {
        $cepat = $this->root_cepat();
        if ($cepat === '' || (!is_dir($cepat) && !@mkdir($cepat, 0777, TRUE) && !is_dir($cepat))) {
            return $this->root_upload();
        }

        $sisa    = @disk_free_space($cepat);
        $minimum = (float) iresis_secret('video_packing_sisa_min_gb', self::SISA_MIN_CEPAT_GB) * 1073741824;

        return ($sisa === FALSE || $sisa < $minimum) ? $this->root_upload() : $cepat;
    }

    /**
     * Lokasi berkas yang SUDAH ADA (path relatif terhadap root): folder cepat
     * dulu, lalu folder utama. '' kalau tidak ada di keduanya.
     */
    public function cari_berkas($sub)
    {
        $cepat = $this->root_cepat();
        if ($cepat !== '' && is_file($cepat . $sub)) {
            return $cepat . $sub;
        }

        $utama = $this->root_upload() . $sub;

        return is_file($utama) ? $utama : '';
    }

    /**
     * Path untuk menulis/menyambung berkas: tetap di tempatnya kalau sudah ada,
     * kalau belum ada dibuat di root_tulis().
     */
    public function path_tulis($sub)
    {
        $ada = $this->cari_berkas($sub);
        if ($ada !== '') {
            return $ada;
        }

        $path = $this->root_tulis() . $sub;
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, TRUE);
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
        if (!empty($row->path_simpan) && is_file($row->path_simpan)) {
            return $row->path_simpan;
        }

        return $this->dengan_profil_baris($row, function () use ($row) {
            // Rekaman lama (path_simpan kosong) atau berkasnya sudah dipindah tangan.
            $ada = $this->cari_berkas($this->sub_path($row));

            // Tidak ada di mana pun: kembalikan path folder utama, pemanggil
            // memeriksanya dengan is_file() seperti biasa.
            return $ada !== '' ? $ada : $this->root_upload() . $this->sub_path($row);
        });
    }

    /** Hapus berkas rekaman di kedua lokasi (pembatalan scan). */
    public function hapus_berkas($row)
    {
        $this->dengan_profil_baris($row, function () use ($row) {
            foreach (array_unique([$this->root_cepat(), $this->root_upload()]) as $root) {
                if ($root !== '' && is_file($root . $this->sub_path($row))) {
                    @unlink($root . $this->sub_path($row));
                }
            }
        });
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

        return $this->dengan_profil_baris($row, function () use ($nama) {
            $ada = $this->cari_berkas(self::SUBFOLDER_MP4 . '/' . $nama);

            return $ada !== '' ? $ada : $this->root_upload() . self::SUBFOLDER_MP4 . '/' . $nama;
        });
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

    private $ada_kolom_path = NULL;

    /** Kolom path_simpan sudah ada? (migrasi bootstrap sudah jalan) */
    public function punya_kolom_path()
    {
        if ($this->ada_kolom_path === NULL) {
            $this->ada_kolom_path = (bool) $this->db->field_exists('path_simpan', 'tblvideopacking');
        }

        return $this->ada_kolom_path;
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

    /** Rekaman Buka Retur dari menu Scan Retur (Webcam); namanya berakhiran -R. */
    const JENIS_RETUR = 'RETUR';

    /** Tanda hidup: rekaman retur MEREKAM yang tidak menerima potongan selama ini dianggap mati. */
    const RETUR_IDLE_DETIK = 120;

    /** Umur maksimum rekaman retur berstatus MEREKAM (batas browser 15 menit + sisa unggah). */
    const RETUR_UMUR_MAKS_DETIK = 1800;

    private $ada_jenis_retur = NULL;

    /** Apakah ENUM jenis sudah memuat 'RETUR' (migrasi bootstrap Scan Retur Webcam sudah jalan)? */
    public function punya_jenis_retur()
    {
        if ($this->ada_jenis_retur === NULL) {
            $this->ada_jenis_retur = FALSE;
            if ($this->punya_kolom_jenis()) {
                $kol = $this->db->query("SHOW COLUMNS FROM tblvideopacking LIKE 'jenis'")->row_array();
                $this->ada_jenis_retur = !empty($kol['Type']) && stripos($kol['Type'], "'RETUR'") !== FALSE;
            }
        }

        return $this->ada_jenis_retur;
    }

    /**
     * Nama berkas rekaman retur: "<noresi>-R.webm", lalu "-R2", "-R3" untuk rekaman
     * sesudah Buka Kunci Rekam. Pembersihan nomor resinya sama dengan nama_file_untuk().
     */
    public function nama_file_retur($noresi, $urutan = 1)
    {
        $dasar = $this->nama_file_untuk($noresi, 1);
        if ($dasar === '') {
            return '';
        }

        $dasar  = preg_replace('/\.webm$/i', '', $dasar);
        $urutan = max(1, (int) $urutan);

        return $dasar . '-R' . ($urutan > 1 ? $urutan : '') . '.webm';
    }

    /** Nomor urut rekaman retur berikutnya untuk sebuah resi (nisan DIBATALKAN tidak dihitung). */
    public function urutan_retur_berikutnya($noresi)
    {
        $row = $this->db
            ->select('MAX(bagian) AS terakhir')
            ->where('noresi', $noresi)
            ->where('status !=', 'DIBATALKAN')
            ->where('jenis', self::JENIS_RETUR)
            ->get('tblvideopacking')
            ->row();

        return ($row && $row->terakhir) ? ((int) $row->terakhir + 1) : 1;
    }

    /**
     * Hak rekam retur sebuah resi (docs/RANCANGAN_SCAN_RETUR_WEBCAM.md §2.1, §2.5).
     *
     * Satu resi hanya punya satu hak rekam: baris RETUR berstatus MEREKAM, SELESAI, ATAU TERPUTUS
     * sudah memakainya (K8 versi ketat). Hak kembali hanya bila rekamannya DIBATALKAN (dibuang
     * otomatis karena kosong) atau ada baris Buka Kunci Rekam (K12) yang lebih baru daripada
     * rekaman terakhir.
     *
     * @return array {boleh: bool, merekam: bool, baris: object|null (rekaman retur terakhir)}
     */
    public function status_rekam_retur($noresi)
    {
        $out = ['boleh' => TRUE, 'merekam' => FALSE, 'baris' => NULL];
        if (!$this->punya_jenis_retur()) {
            return $out;
        }

        $baris = $this->db
            ->select('v.*, u.name AS nama_petugas')
            ->from('tblvideopacking v')
            ->join('tbluser u', 'u.id_user = v.id_user', 'left')
            ->where('v.noresi', $noresi)
            ->where('v.jenis', self::JENIS_RETUR)
            ->where('v.status !=', 'DIBATALKAN')
            ->order_by('v.mulai_at', 'DESC')
            ->order_by('v.id_videopacking', 'DESC')
            ->limit(1)
            ->get()->row();

        if (!$baris) {
            return $out;
        }

        $out['baris']   = $baris;
        $out['merekam'] = ($baris->status === 'MEREKAM');
        $out['boleh']   = $this->kunci_rekam_terbuka($noresi, $baris->mulai_at);

        return $out;
    }

    /** Ada Buka Kunci Rekam untuk resi ini yang dibuat SESUDAH rekaman terakhir mulai? (belum terpakai) */
    public function kunci_rekam_terbuka($noresi, $mulai_rekaman_terakhir)
    {
        if (!$this->db->table_exists('tblvideo_retur_buka_kunci')) {
            return FALSE;
        }

        return (bool) $this->db
            ->where('noresi', $noresi)
            ->where('dibuka_at >', $mulai_rekaman_terakhir)
            ->limit(1)
            ->get('tblvideo_retur_buka_kunci')->row();
    }

    /**
     * Untuk Daftar Retur Penjualan: resi (huruf besar) => id rekaman retur terbaru yang berkasnya masih ada.
     * Satu query untuk satu halaman; kosong bila migrasi jenis RETUR belum jalan.
     */
    public function peta_video_retur(array $resi)
    {
        $resi = array_values(array_unique(array_filter(array_map('strval', $resi), 'strlen')));
        if (empty($resi) || !$this->punya_jenis_retur()) {
            return [];
        }

        $rows = $this->db->select('noresi, MAX(id_videopacking) AS id', FALSE)
            ->from('tblvideopacking')
            ->where('jenis', self::JENIS_RETUR)
            ->where('status !=', 'DIBATALKAN')
            ->where('berkas_dihapus', 0)
            ->where_in('noresi', $resi)
            ->group_by('noresi')
            ->get()->result();

        $peta = [];
        foreach ($rows as $r) {
            $peta[strtoupper($r->noresi)] = (int) $r->id;
        }

        return $peta;
    }

    /** Semua rekaman retur satu resi (untuk drawer Daftar Retur), terlama dulu. */
    public function daftar_video_retur($noresi)
    {
        if (!$this->punya_jenis_retur()) {
            return [];
        }

        return $this->db->select('v.id_videopacking, v.nama_file, v.status, v.mulai_at, v.selesai_at, v.durasi_detik, u.name AS nama_petugas')
            ->from('tblvideopacking v')
            ->join('tbluser u', 'u.id_user = v.id_user', 'left')
            ->where('v.noresi', $noresi)
            ->where('v.jenis', self::JENIS_RETUR)
            ->where('v.status !=', 'DIBATALKAN')
            ->where('v.berkas_dihapus', 0)
            ->order_by('v.mulai_at', 'ASC')
            ->get()->result();
    }

    /**
     * Daftar Buka Kunci Rekam (K12) untuk diaudit, terbaru dulu. "Terpakai" = ada rekaman retur resi itu yang
     * mulai sesudah kunci dibuka. Hanya membaca.
     */
    public function daftar_kunci_dibuka($batas = 200)
    {
        if (!$this->db->table_exists('tblvideo_retur_buka_kunci')) {
            return [];
        }

        $rows = $this->db->select('k.id_buka_kunci, k.noresi, k.alasan, k.dibuka_at, u.name AS nama_petugas', FALSE)
            ->select('(SELECT COUNT(*) FROM tblvideopacking v WHERE v.noresi = k.noresi AND v.jenis = ' . $this->db->escape(self::JENIS_RETUR)
                . ' AND v.mulai_at > k.dibuka_at) AS n_terpakai', FALSE)
            ->from('tblvideo_retur_buka_kunci k')
            ->join('tbluser u', 'u.id_user = k.dibuka_by', 'left')
            ->order_by('k.id_buka_kunci', 'DESC')
            ->limit((int) $batas)
            ->get()->result();

        return $rows;
    }

    /** Catat Buka Kunci Rekam (hanya INSERT; "terpakai" diturunkan dari rekaman yang lebih baru). */
    public function catat_buka_kunci($noresi, $alasan, $id_user, $id_video_asal)
    {
        return $this->db->insert('tblvideo_retur_buka_kunci', [
            'noresi'         => $noresi,
            'id_video_asal'  => $id_video_asal ?: NULL,
            'alasan'         => $alasan,
            'dibuka_by'      => (int) $id_user,
            'dibuka_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /** Rekaman retur MEREKAM milik user lain-resi ini (satu rekaman aktif per user). Mengembalikan baris atau NULL. */
    public function rekaman_retur_aktif_user($id_user, $kecuali_noresi = '')
    {
        if (!$this->punya_jenis_retur()) {
            return NULL;
        }

        $this->db->where('jenis', self::JENIS_RETUR)
            ->where('status', 'MEREKAM')
            ->where('id_user', (int) $id_user)
            ->where('mulai_at >', date('Y-m-d H:i:s', time() - self::RETUR_UMUR_MAKS_DETIK));
        if ($kecuali_noresi !== '') {
            $this->db->where('noresi !=', $kecuali_noresi);
        }

        return $this->db->limit(1)->get('tblvideopacking')->row() ?: NULL;
    }

    /**
     * Pengaman rekaman retur tersangkut (tahap 3): MEREKAM -> TERPUTUS bila umurnya melewati
     * RETUR_UMUR_MAKS_DETIK ATAU berkasnya tidak bertambah selama RETUR_IDLE_DETIK (tanda hidup
     * = mtime berkas; tiap potongan 2 detik menambahnya). Berkas tidak disentuh.
     *
     * @return int jumlah baris yang ditandai
     */
    public function tutup_retur_macet($noresi = '')
    {
        if (!$this->punya_jenis_retur()) {
            return 0;
        }

        $this->db->select('id_videopacking, mulai_at, path_simpan, nama_file, folder')
            ->where('jenis', self::JENIS_RETUR)
            ->where('status', 'MEREKAM');
        if ($noresi !== '') {
            $this->db->where('noresi', $noresi);
        }
        $kandidat = $this->db->limit(200)->get('tblvideopacking')->result();

        $n   = 0;
        $now = time();
        foreach ($kandidat as $r) {
            $mati = strtotime($r->mulai_at) < $now - self::RETUR_UMUR_MAKS_DETIK;

            if (!$mati) {
                $sub  = (!empty($r->folder) ? $r->folder . '/' : '') . $r->nama_file;
                $path = !empty($r->path_simpan) ? $r->path_simpan : $this->profil_retur(TRUE)->cari_berkas($sub);
                $this->profil_retur(FALSE);
                $mt   = ($path !== '' && $path !== NULL && is_file($path)) ? @filemtime($path) : FALSE;
                // Berkas belum ada sama sekali tidak dianggap mati selama masih muda (potongan pertama menyusul).
                $terakhir = $mt ?: strtotime($r->mulai_at);
                $mati = $terakhir < $now - self::RETUR_IDLE_DETIK;
            }

            if ($mati) {
                $this->db->update('tblvideopacking', ['status' => 'TERPUTUS', 'selesai_at' => date('Y-m-d H:i:s')], [
                    'id_videopacking' => (int) $r->id_videopacking,
                    'status'          => 'MEREKAM',
                ]);
                if ($this->db->affected_rows() > 0) {
                    $n++;
                    $umur_dtk = $now - strtotime($r->mulai_at);
                    $this->catat_terputus($r, $umur_dtk > self::RETUR_UMUR_MAKS_DETIK ? 'retur_umur' : 'retur_idle',
                        'umur=' . round($umur_dtk / 60) . 'mnt');
                }
            }
        }

        return $n;
    }

    /** Rekaman MEREKAM tanpa potongan baru selama ini (detik) ditutup cron; lihat tutup_macet_tanpa_tanda_hidup(). */
    const IDLE_TUTUP_DETIK = 600;

    /** Potongan terakhir harus lebih tua dari ini sebelum laporan sesi mati boleh menutup rekaman. */
    const DIAM_SESI_MATI_DTK = 15;

    /** Waktu (epoch) potongan terakhir satu rekaman: mtime berkas video atau status.json spool. */
    private function tanda_hidup($r)
    {
        $hidup = strtotime($r->mulai_at);
        clearstatcache();

        $berkas = $this->path_berkas($r);
        $mt     = ($berkas !== '' && is_file($berkas)) ? @filemtime($berkas) : FALSE;
        if ($mt && $mt > $hidup) {
            $hidup = $mt;
        }

        $dir = $this->dir_spool($r->kode_sesi);
        $ms  = $dir !== '' ? @filemtime($dir . 'status.json') : FALSE;
        if ($ms && $ms > $hidup) {
            $hidup = $ms;
        }

        return $hidup;
    }

    /**
     * Browser melaporkan halaman perekam mati: tandai TERPUTUS saat itu juga, tidak menunggu cron.
     * Pemanggil wajib memastikan tidak ada potongan tersisa di PC itu, karena baris TERPUTUS bisa
     * segera difinalisasi dan potongan susulannya lalu ditolak. Hanya rekaman packing biasa.
     *
     * @return bool TRUE kalau baris ditandai
     */
    public function tutup_sesi_mati($kode_sesi, $noresi, $ip = '-')
    {
        $r = $this->get_by_kode_sesi($kode_sesi);
        if (!$r || $r->status !== 'MEREKAM' || (string) $r->noresi !== (string) $noresi
            || (isset($r->jenis) && $r->jenis !== 'NORMAL')) {
            return FALSE;
        }

        // Masih menerima potongan = rekamannya hidup (mis. tab diduplikat): jangan disentuh.
        $diam = time() - $this->tanda_hidup($r);
        if ($diam < self::DIAM_SESI_MATI_DTK) {
            return FALSE;
        }

        $this->db->update('tblvideopacking', ['status' => 'TERPUTUS'], [
            'id_videopacking' => (int) $r->id_videopacking,
            'status'          => 'MEREKAM',
        ]);
        if ($this->db->affected_rows() < 1) {
            return FALSE;
        }
        $this->catat_terputus($r, 'sesi_mati_dilaporkan', 'diam=' . $diam . 's', $ip);

        return TRUE;
    }

    /**
     * Tutup rekaman packing (bukan retur) berstatus MEREKAM yang sudah tidak menerima potongan:
     * MEREKAM -> TERPUTUS bila umurnya lebih dari $idle_detik DAN tanda hidupnya (mtime berkas video
     * atau status.json spool, yang ditulis tiap potongan masuk, tiap 2 detik) lebih tua dari itu.
     * Berbeda dari penutup berumur 120 menit di Cron::tutup_video_menggantung: rekaman yang tab/PC-nya
     * mati ketahuan dalam ±10 menit, bukan 2 jam. Berkas tidak disentuh. Potongan yang datang
     * belakangan membuka kembali sesi selama belum difinalisasi (Video_unggah::upload_video_packing).
     * $idle_detik tidak boleh kurang dari 300: watchdog antrean browser baru memulihkan unggahan
     * setelah ±150 detik hening.
     *
     * @return int jumlah baris yang ditandai
     */
    public function tutup_macet_tanpa_tanda_hidup($idle_detik = self::IDLE_TUTUP_DETIK)
    {
        $idle_detik = max(300, (int) $idle_detik);
        $now        = time();

        $this->db->where('status', 'MEREKAM')
            ->where('mulai_at <', date('Y-m-d H:i:s', $now - $idle_detik));
        if ($this->punya_kolom_jenis()) {
            $this->db->where('jenis !=', self::JENIS_RETUR);
        }
        $kandidat = $this->db->limit(300)->get('tblvideopacking')->result();

        $n = 0;
        foreach ($kandidat as $r) {
            $hidup = $this->tanda_hidup($r);

            if ($hidup >= $now - $idle_detik) {
                continue;
            }

            $this->db->update('tblvideopacking', ['status' => 'TERPUTUS'], [
                'id_videopacking' => (int) $r->id_videopacking,
                'status'          => 'MEREKAM',
            ]);
            if ($this->db->affected_rows() > 0) {
                $n++;
                $this->catat_terputus($r, 'cron_tanpa_potongan',
                    'idle=' . round(($now - $hidup) / 60) . 'mnt umur=' . round(($now - strtotime($r->mulai_at)) / 60) . 'mnt');
            }
        }

        return $n;
    }

    /**
     * Satu baris di application/logs/kejadian_video.log setiap kali sebuah rekaman
     * ditandai TERPUTUS, supaya penyebabnya bisa ditelusuri tanpa menebak:
     *   tanggal jam PC user=ID resi dur=Ns terputus_<penyebab> <detail> diagnosis=<kode> bukti=<bukti> petunjuk=<jejak> ip=ALAMAT
     * Penyebab: cron_menggantung, batas_umur, retur_umur, retur_idle. `petunjuk` diambil dari
     * kejadian terakhir resi itu di log yang sama (tab_ditutup, pindah_menu, kamera_ended,
     * potongan_gagal, antrean_penuh, ...); `tidak_ada_jejak` berarti PC/jaringan mati tanpa
     * sempat melapor. Format kolom sama dengan Video_unggah::tulis_log_kejadian. Gagal menulis
     * log tidak boleh mengganggu penandaan status.
     *
     * @param object|array $baris  baris tblvideopacking (butuh noresi; nama_komputer, id_user, durasi_detik, ukuran_byte bila ada)
     * @param string       $ip     alamat PC bila diketahui (permintaan HTTP), '-' untuk cron
     */
    public function catat_terputus($baris, $penyebab, $detail = '', $ip = '-')
    {
        try {
            $b = (object) $baris;
            $bersih = function ($teks, $maks) {
                return preg_replace('/[^A-Za-z0-9 =x:\/._,()\-]/', '', substr((string) $teks, 0, $maks));
            };

            $noresi = $bersih(isset($b->noresi) ? $b->noresi : '', 100);
            $pc     = $bersih(!empty($b->nama_komputer) ? $b->nama_komputer : '-', 50);
            $user   = isset($b->id_user) ? (int) $b->id_user : 0;
            $durasi = isset($b->durasi_detik) ? (int) $b->durasi_detik : 0;
            $ukuran = isset($b->ukuran_byte) ? (int) $b->ukuran_byte : 0;
            $ip     = preg_replace('/[^0-9a-fA-F:.\-]/', '', (string) $ip);

            $detail = trim($detail . ' ukuran=' . $ukuran . 'B');
            $petunjuk = $this->petunjuk_dari_log($noresi);
            list($diagnosis, $bukti) = $this->diagnosa_terputus($b, (string) $penyebab, $petunjuk);

            @file_put_contents(
                APPPATH . 'logs/kejadian_video.log',
                date('Y-m-d H:i:s') . ' ' . ($pc !== '' ? $pc : '-') . ' user=' . $user . ' ' . $noresi
                    . ' dur=' . $durasi . 's terputus_' . $bersih($penyebab, 30) . ' ' . $bersih($detail, 150)
                    . ' diagnosis=' . $diagnosis . ' bukti=' . $bersih($bukti, 150)
                    . ' petunjuk=' . $petunjuk . ' ip=' . ($ip !== '' ? $ip : '-') . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (Throwable $e) {
            // log tidak boleh mengganggu
        }
    }


    /**
     * Katalog diagnosis video terputus: kode => [sebab, penjelasan, solusi, status].
     * status: 'sudah' = pencegahnya sudah ada di kode; 'sebagian' = dikurangi tetapi bisa terjadi;
     * 'manual' = butuh tindakan IT/lokasi; 'selidik' = penyebab dasar belum terbukti, bukti dikumpulkan.
     */
    public static function katalog_diagnosis()
    {
        return [
            'logout' => ['Packer logout saat merekam', 'Tombol Keluar ditekan selagi rekaman berjalan, sesi login dihapus sebelum potongan terakhir naik.',
                'Konfirmasi logout saat merekam (sejak 18 Des 2026) menahan klik dan menunda logout 1,5 detik. Ingatkan packer menyelesaikan scan kedua dulu.', 'sudah'],
            'tab_ditutup' => ['Tab ditutup atau di-refresh saat merekam', 'Halaman packer ditinggalkan (tutup tab, F5, Ctrl+W) sebelum scan kedua.',
                'Konfirmasi tutup tab (sejak 17 Des 2026). Pastikan PC packer sudah memuat JS terbaru (F5 saat tidak merekam).', 'sudah'],
            'pindah_menu' => ['Halaman hilang saat merekam', 'Area halaman packer diganti menu lain atau tertahan spinner/galat lebih dari batas (24 dtk menu lain, 3 menit galat/muat).',
                'Penjaga pindah menu dan toleransi muat lambat 3 menit sudah ada. Bila serempak di banyak PC, periksa server (listrik/UPS, Apache, MariaDB).', 'sudah'],
            'pindah_menu_sengaja' => ['Packer sengaja pindah menu saat merekam', 'Packer menekan menu lain dan memilih tetap pindah di dialog konfirmasi, sehingga rekaman dihentikan sebelum scan kedua.',
                'Ingatkan packer menyelesaikan scan kedua (atau Batal Scan) sebelum membuka menu lain; bila perlu menu lain, selesaikan resi yang sedang direkam dulu.', 'sudah'],
            'kamera_mati' => ['Kamera atau recorder berhenti sendiri', 'Kamera terlepas, driver macet, atau MediaRecorder error sehingga rekaman berhenti tanpa tindakan packer.',
                'Periksa kabel USB dan colok ulang kamera, coba port USB lain, tutup aplikasi lain yang memakai kamera, ganti kamera bila berulang di PC yang sama.', 'manual'],
            'unggah_lambat' => ['Unggahan tidak mengejar rekaman', 'Antrean potongan di browser penuh atau potongan gagal terkirim: jaringan atau server lambat/tersendat.',
                'Cek jaringan PC itu dan beban server; untuk PC 100.x ukur uplink lokasi. Slot unggah dan unggah paralel sudah dinaikkan; turunkan bitrate lewat PROFIL_KOMPUTER bila perlu.', 'sebagian'],
            'server_restart' => ['Server restart saat merekam', 'MariaDB/server menyala ulang selama rekaman berjalan (listrik putus atau PC server hang), potongan tidak bisa diterima.',
                'Pasang atau periksa UPS, kabel listrik, dan cari penyebab boot ulang di Event Viewer server. Potongan yang tertahan di PC dikirim ulang otomatis setelah server hidup.', 'manual'],
            'potongan_hilang' => ['Ada potongan di tengah yang tidak pernah sampai', 'Potongan bernomor tertentu tidak diterima server, potongan sesudahnya menunggu di spool sehingga berkas berhenti di titik itu.',
                'Bukti spool (b, a, tunggu) dicatat di log. Selidiki log unggah_ulang/izin_dimatikan pada PC dan waktu itu; resi biasanya direkam ulang sebagai bagian berikutnya.', 'selidik'],
            'penutup_kosong' => ['Potongan penutup kosong', 'Potongan terakhir berukuran 0 byte sehingga server tidak pernah diberi tahu rekaman selesai, padahal videonya lengkap.',
                'Klien kini mengirim potongan penutup kosong sebagai tanda selesai (sejak 18 Des 2026).', 'sudah'],
            'tanpa_penutup' => ['Rekaman berhenti tanpa potongan penutup', 'Potongan berhenti masuk tanpa ada kejadian dari browser: PC/browser mati mendadak, jaringan putus, atau penutup tidak terkirim.',
                'Periksa PC itu (Event Viewer: restart tak terduga, crash Chrome), kabel LAN, dan listrik. Bila videonya lengkap tetapi tidak bertanda selesai, curigai penutup kosong.', 'selidik'],
            'batas_umur' => ['Rekaman melewati batas umur sesi', 'Rekaman berjalan lebih dari 105 menit: resi ditinggalkan tanpa scan kedua atau recorder yatim.',
                'Ingatkan packer menyelesaikan atau Batal Scan resi yang ditinggalkan; recorder yatim sudah dicegah.', 'sudah'],
            'retur_macet' => ['Rekaman retur tersangkut', 'Rekaman Scan Retur (Webcam) tidak menerima potongan lagi atau melewati umur maksimum.',
                'Penutup otomatis retur (umur 30 menit / diam 2 menit) sudah ada; cek tab Scan Retur di PC itu.', 'sudah'],
            'sesi_mati_tab' => ['Tab Chrome macet atau crash saat merekam', 'Tab packer berhenti tanpa sempat melapor, lalu dimuat lagi di tab yang sama (halaman "Aw, Snap" atau tidak merespons lalu di-refresh).',
                'Catat PC dan jamnya; cek RAM, suhu, dan versi Chrome/driver GPU PC itu. Bila berulang di satu PC, periksa Event Viewer.', 'selidik'],
            'sesi_mati_browser' => ['Chrome atau PC mati mendadak saat merekam', 'Browser tidak sempat melapor dan halaman dibuka lagi sebagai tab baru: Chrome ditutup paksa/crash, PC restart, hang, atau listrik putus.',
                'Periksa Event Viewer PC itu pada jam tersebut (Kernel-Power 41, Application Error chrome.exe), kabel daya, dan UPS.', 'manual'],
            'sesi_mati_dibuang' => ['Chrome membuang tab saat merekam', 'Chrome menghapus tab dari memori (Memory Saver) sehingga rekaman hilang.',
                'Matikan Memory Saver atau masukkan alamat aplikasi ke daftar "selalu aktif" di Chrome PC itu.', 'manual'],
            'tab_beku' => ['Halaman packer sempat beku saat merekam', 'Halaman tidak berjalan lebih dari 10 detik (PC hang, tidur, atau beban berat) lalu hidup lagi.',
                'Periksa beban dan setelan tidur/daya PC itu; tutup aplikasi lain.', 'manual'],
            'rekaman_macet' => ['Recorder tidak mengeluarkan potongan', 'Halaman hidup tetapi recorder tidak menghasilkan potongan lebih dari 10 detik (kamera atau encoder macet).',
                'Lihat trek dan fps di log; periksa kabel/port USB kamera dan driver GPU.', 'selidik'],
            'tidak_diketahui' => ['Penyebab belum bisa ditentukan', 'Bukti di log dan spool tidak cukup untuk menunjuk satu penyebab.',
                'Lihat kolom bukti di log (kejadian_video.log) dan Event Viewer PC itu pada jam yang sama.', 'selidik'],
        ];
    }

    /** Status urutan spool satu sesi untuk diagnosis: b (potongan berikutnya), a (penutup), jumlah potongan menunggu, umur tertua. NULL bila spool tidak ada. */
    public function info_spool($kode_sesi)
    {
        $dir = $this->dir_spool($kode_sesi);
        if ($dir === '' || !is_dir($dir)) {
            return NULL;
        }

        $st = $this->baca_status_urutan($dir);
        if ($st === NULL) {
            return NULL;
        }

        $menunggu = 0;
        $tertua   = 0;
        foreach ((array) glob($dir . '*.part') as $f) {
            $menunggu++;
            $mt = @filemtime($f);
            if ($mt) {
                $tertua = max($tertua, time() - $mt);
            }
        }

        return ['b' => (int) $st['b'], 'a' => $st['a'], 'd' => (int) $st['d'], 'menunggu' => $menunggu, 'tertua' => $tertua];
    }

    /**
     * Tentukan penyebab satu rekaman yang baru ditandai TERPUTUS dari bukti yang ada: jejak di log
     * (petunjuk), status spool, uptime MariaDB, dan rekaman ulang resi yang sama.
     *
     * @return array [kode (kunci katalog_diagnosis), bukti (teks tanpa spasi)]
     */
    private function diagnosa_terputus($b, $penyebab, $petunjuk)
    {
        $bukti = [];
        $spool = !empty($b->kode_sesi) ? $this->info_spool($b->kode_sesi) : NULL;
        if ($spool !== NULL) {
            $bukti[] = 'spool_b:' . $spool['b'];
            $bukti[] = 'spool_a:' . ($spool['a'] === NULL ? '-' : $spool['a']);
            $bukti[] = 'menunggu:' . $spool['menunggu'];
            if ($spool['menunggu'] > 0) {
                $bukti[] = 'tertua:' . $spool['tertua'] . 'dtk';
            }
        } else {
            $bukti[] = 'spool:tidak_ada';
        }

        // Query diagnosis tidak boleh menghentikan penandaan TERPUTUS (db_debug CI akan exit saat query gagal).
        $db_debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;

        $restart = FALSE;
        $q = $this->db->query("SHOW GLOBAL STATUS LIKE 'Uptime'");
        if ($q && ($r = $q->row_array()) && isset($r['Value']) && !empty($b->mulai_at)) {
            $boot = time() - (int) $r['Value'];
            $restart = $boot >= strtotime($b->mulai_at) - 60;
            if ($restart) {
                $bukti[] = 'boot_db:' . date('H:i', $boot);
            }
        }

        if (!empty($b->noresi) && !empty($b->mulai_at)) {
            $lain = $this->db->query("SELECT COUNT(*) AS n FROM tblvideopacking WHERE noresi = ? AND status = 'SELESAI' AND mulai_at > ?",
                [$b->noresi, $b->mulai_at]);
            if ($lain && ($rl = $lain->row_array()) && (int) $rl['n'] > 0) {
                $bukti[] = 'direkam_ulang:ya';
            }
        }

        $this->db->db_debug = $db_debug;

        $kode = 'tidak_diketahui';
        if ($penyebab === 'batas_umur') {
            $kode = 'batas_umur';
        } elseif ($petunjuk === 'logout_saat_merekam') {
            $kode = 'logout';
        } elseif (in_array($petunjuk, ['tab_ditutup', 'sesi_tertutup_tanpa_lapor'], TRUE)) {
            $kode = 'tab_ditutup';
        } elseif ($petunjuk === 'pindah_menu_sengaja') {
            $kode = 'pindah_menu_sengaja';
        } elseif ($petunjuk === 'pindah_menu') {
            $kode = 'pindah_menu';
        } elseif (in_array($petunjuk, ['kamera_ended', 'mati_tak_terduga'], TRUE)) {
            $kode = 'kamera_mati';
        } elseif (in_array($petunjuk, ['sesi_mati_tab', 'sesi_mati_browser', 'sesi_mati_dibuang', 'tab_beku', 'rekaman_macet'], TRUE)) {
            $kode = $petunjuk;
        } elseif ($restart) {
            $kode = 'server_restart';
        } elseif ($spool !== NULL && $spool['menunggu'] > 0) {
            $kode = 'potongan_hilang';
        } elseif (in_array($petunjuk, ['potongan_gagal', 'potongan_ditahan', 'antrean_penuh', 'antrean_macet_dipulihkan'], TRUE)) {
            $kode = 'unggah_lambat';
        } elseif ($petunjuk === 'penutup_kosong') {
            $kode = 'penutup_kosong';
        } elseif (strncmp((string) $penyebab, 'retur_', 6) === 0) {
            $kode = 'retur_macet';
        } elseif ($spool !== NULL && $spool['a'] === NULL) {
            $kode = 'tanpa_penutup';
        }

        return [$kode, implode(',', $bukti)];
    }

    /**
     * Jenis kejadian terakhir resi ini di kejadian_video.log (hanya jenis yang menandai
     * rekaman berhenti), dibaca dari ±1 MB ujung berkas. 'tidak_ada_jejak' bila tidak ada.
     */
    private function petunjuk_dari_log($noresi)
    {
        $berkas = APPPATH . 'logs/kejadian_video.log';
        if ($noresi === '' || !is_file($berkas)) {
            return 'tidak_ada_jejak';
        }

        $ukuran = @filesize($berkas);
        $fp     = @fopen($berkas, 'rb');
        if (!$fp) {
            return 'tidak_ada_jejak';
        }
        $baca = 1048576;
        if ($ukuran > $baca) {
            fseek($fp, -$baca, SEEK_END);
            fgets($fp); // buang baris pertama yang terpotong
        }
        $isi = (string) stream_get_contents($fp);
        fclose($fp);

        $penanda = ['tab_ditutup', 'pindah_menu_sengaja', 'pindah_menu', 'potongan_ditahan', 'kamera_ended', 'potongan_gagal', 'antrean_penuh',
            'antrean_macet_dipulihkan', 'mati_tak_terduga', 'selesai_tanpa_rekaman', 'retur_batas_ukuran',
            'penutup_kosong', 'logout_saat_merekam', 'video_tidak_terekam',
            'tab_beku', 'rekaman_macet', 'sesi_mati_tab', 'sesi_mati_browser', 'sesi_mati_dibuang', 'sesi_tertutup_tanpa_lapor'];
        $hasil = 'tidak_ada_jejak';

        foreach (explode("\n", $isi) as $baris) {
            if (strpos($baris, ' ' . $noresi . ' dur=') === FALSE) {
                continue;
            }
            foreach ($penanda as $p) {
                if (strpos($baris, 's ' . $p . ' ') !== FALSE) {
                    $hasil = $p; // baris terakhir yang cocok menang
                    break;
                }
            }
        }

        return $hasil;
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

        $sub = self::SUBFOLDER_SPOOL . '/' . $kode_sesi . '/';

        // Sesi yang spoolnya sudah ada diteruskan di tempat yang sama.
        foreach ([$this->root_cepat(), $this->root_upload()] as $root) {
            if ($root !== '' && is_dir($root . $sub)) {
                return $root . $sub;
            }
        }

        return $this->root_tulis() . $sub;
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
        $lama = $this->profil_retur;
        $n = 0;
        foreach ([FALSE, TRUE] as $retur) {
            $this->profil_retur = $retur;
            $n += $this->bersihkan_spool_lama_profil($umur_detik);
        }
        $this->profil_retur = $lama;

        return $n;
    }

    private function bersihkan_spool_lama_profil($umur_detik)
    {
        $batas   = time() - (int) $umur_detik;
        $dibuang = 0;

        foreach (array_unique([$this->root_cepat(), $this->root_upload()]) as $root) {
            if ($root === '' || !is_dir($root . self::SUBFOLDER_SPOOL)) {
                continue;
            }

            foreach ((array) glob($root . self::SUBFOLDER_SPOOL . '/*', GLOB_ONLYDIR) as $dir) {
                $acuan = @filemtime($dir . '/status.json');
                if ($acuan === FALSE) {
                    $acuan = @filemtime($dir);
                }

                if ($acuan !== FALSE && $acuan < $batas) {
                    $this->hapus_spool(basename($dir));
                    $dibuang++;
                }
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
    public function get_by_resi($noresi, $sertakan_retur = FALSE)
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
            // Rekaman Buka Retur (-R) hanya ikut bila diminta (menu CS Video Packing, Tahap 6); pemanggil lain
            // (Fake Video Packing, dsb.) tidak boleh mencampurnya sebagai "bagian" video packing.
            if ($sertakan_retur === 'SAJA') {
                $this->db->where('v.jenis', self::JENIS_RETUR);   // halaman Retur -> Video Retur
            } elseif (!$sertakan_retur) {
                $this->db->where('v.jenis !=', self::JENIS_RETUR);
            }
            // Urutan: packing asli, rekaman ulang -F, lalu Video Retur (-R) paling akhir.
            $this->db->order_by("(CASE v.jenis WHEN 'FAKE' THEN 1 WHEN 'RETUR' THEN 2 ELSE 0 END)", 'ASC', FALSE);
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

    // ------------------------------------------------------- pindah ke HDD

    /** Berkas yang baru saja disentuh dibiarkan dulu (mungkin masih disambung). */
    const PINDAH_UMUR_MIN_DETIK = 900;

    /**
     * Banyak data yang disalin sebelum diperiksa ulang. Sengaja besar (setara RAM
     * server) supaya pemeriksaan membaca dari piringan HDD, bukan dari cache.
     */
    const PINDAH_BATCH_BYTE = 17179869184;

    /**
     * Pindahkan rekaman dari folder cepat ke folder utama. Per kelompok:
     *
     *   1. SALIN    sambil menghitung SHA-1 sumber (satu per satu, tulis berurutan);
     *   2. CEK      baca ulang salinan di HDD, ukuran dan SHA-1 harus sama;
     *   3. DATABASE catat path_simpan = lokasi baru (prod dan arsip);
     *   4. HAPUS    baru sumber di SSD dibuang.
     *
     * Gagal di tahap mana pun = sumber di SSD tetap utuh dan dicoba lagi besok.
     *
     * @param  callable|null $lanjut  dipanggil sebelum menyalin tiap berkas; FALSE = berhenti menyalin
     *                                (yang sudah tersalin tetap diselesaikan).
     * @param  callable|null $catat   function(array $baris_log)
     * @param  callable|null $periksa function($path): TRUE video terbaca, FALSE tidak, NULL tidak diperiksa
     * @return array ringkasan
     */
    public function pindahkan_ke_utama($lanjut = null, $catat = null, $periksa = null)
    {
        $hasil = ['ditemukan' => 0, 'dipindah' => 0, 'byte' => 0, 'dilewati' => 0, 'gagal' => 0,
                  'konflik' => 0, 'peringatan' => 0, 'sisa' => 0];
        $cepat = $this->root_cepat();
        $utama = $this->root_upload();

        if ($cepat === '' || !is_dir($cepat) || !is_dir($utama) || realpath($cepat) === realpath($utama)) {
            return $hasil;
        }

        $log = function ($tahap, $status, $sub, array $info = []) use ($catat) {
            if ($catat !== null) {
                call_user_func($catat, ['tahap' => $tahap, 'hasil' => $status, 'berkas' => $sub] + $info);
            }
        };

        // Sisa salinan setengah jadi dari putaran yang mati (PC mati, proses dibunuh).
        foreach (array_merge((array) glob($utama . '*.pindah.tmp'),
                             (array) glob($utama . self::SUBFOLDER_MP4 . '/*.pindah.tmp')) as $sisa) {
            @unlink($sisa);
            $log('BERSIH', 'OK', basename($sisa), ['keterangan' => 'salinan setengah jadi dari putaran sebelumnya']);
        }

        $peta = $this->peta_rekaman();

        $daftar = array_merge(
            (array) glob($cepat . '*.{webm,mp4}', GLOB_BRACE),
            (array) glob($cepat . self::SUBFOLDER_MP4 . '/*.mp4')
        );
        $hasil['ditemukan'] = count($daftar);

        $batch = [];
        $isi_batch = 0;

        foreach ($daftar as $i => $path) {
            if ($lanjut !== null && !call_user_func($lanjut)) {
                $hasil['sisa'] = count($daftar) - $i;
                $log('SALIN', 'DITUNDA', '', ['keterangan' => 'jam pemindahan habis, ' . $hasil['sisa'] . ' berkas menunggu besok']);
                break;
            }

            $item = $this->salin_satu(str_replace('\\', '/', $path), $cepat, $utama, $peta, $periksa, $hasil, $log);
            if ($item === NULL) {
                continue;
            }

            $batch[] = $item;
            $isi_batch += $item['ukuran'];

            if ($isi_batch >= self::PINDAH_BATCH_BYTE) {
                $this->selesaikan_batch($batch, $hasil, $log);
                $batch = [];
                $isi_batch = 0;
            }
        }

        $this->selesaikan_batch($batch, $hasil, $log);

        return $hasil;
    }

    /** Tahap SALIN. NULL kalau berkasnya dilewati atau gagal (sudah dicatat). */
    private function salin_satu($sumber, $cepat, $utama, array $peta, $periksa, array &$hasil, $log)
    {
        $sub = substr($sumber, strlen($cepat));

        clearstatcache(TRUE, $sumber);
        if (!is_file($sumber)) {
            return NULL;
        }

        $r    = isset($peta[strtolower($sub)]) ? $peta[strtolower($sub)] : NULL;
        $item = [
            'sub'    => $sub,
            'sumber' => $sumber,
            'tujuan' => $utama . $sub,
            'ukuran' => filesize($sumber),
            'waktu'  => filemtime($sumber),
            'kode'   => $r ? $r['kode'] : NULL,
            'ids'    => $r ? $r['ids'] : [],
            'mp4'    => strpos($sub, self::SUBFOLDER_MP4 . '/') === 0,
        ];
        $info = ['id_videopacking' => implode(';', $item['ids']), 'noresi' => $r ? $r['noresi'] : '',
                 'ukuran_byte' => $item['ukuran']];
        $item['info'] = $info;

        $lewati = NULL;
        if ($r && $r['sibuk']) {
            $lewati = 'masih direkam atau sedang diproses';
        } elseif ($item['waktu'] > time() - self::PINDAH_UMUR_MIN_DETIK) {
            $lewati = 'baru diubah kurang dari ' . (self::PINDAH_UMUR_MIN_DETIK / 60) . ' menit lalu';
        } elseif ($item['kode'] !== NULL && !$this->kunci_sesi($item['kode'], 0)) {
            $lewati = 'sesi sedang dikunci unggahan';
        }

        if ($lewati !== NULL) {
            $hasil['dilewati']++;
            $log('SALIN', 'DILEWATI', $sub, $info + ['keterangan' => $lewati]);

            return NULL;
        }

        $mulai   = microtime(TRUE);
        $catatan = [];

        if (!$r) {
            $catatan[] = 'tidak ada baris di database';
        } elseif (!$item['mp4'] && $r['ukuran_db'] > 0 && $r['ukuran_db'] !== $item['ukuran']) {
            $catatan[] = 'ukuran berbeda dengan database (' . $r['ukuran_db'] . ')';
        }
        if ($periksa !== null && call_user_func($periksa, $sumber) === FALSE) {
            $catatan[] = 'VIDEO TIDAK TERBACA ffprobe sejak di SSD';
        }

        $status = $this->salin_dengan_sidik($item);

        if ($item['kode'] !== NULL) {
            $this->lepas_kunci_sesi($item['kode']);
        }

        $info['sha1']  = isset($item['sha1']) ? $item['sha1'] : '';
        $info['detik'] = round(microtime(TRUE) - $mulai, 2);
        $item['info']  = $info;

        if ($status !== 'OK') {
            $hasil[$status === 'KONFLIK' ? 'konflik' : 'gagal']++;
            $log('SALIN', $status, $sub, $info + ['keterangan' => $item['sebab']]);

            return NULL;
        }

        if ($catatan) {
            $hasil['peringatan']++;
        }
        $log('SALIN', $catatan ? 'PERINGATAN' : 'OK', $sub, $info + ['keterangan' => implode('; ', $catatan)]);

        return $item;
    }

    /** @return string 'OK' | 'GAGAL' | 'KONFLIK'; mengisi $item['sha1'] atau $item['sebab']. */
    private function salin_dengan_sidik(array &$item)
    {
        $sumber = $item['sumber'];
        $tujuan = $item['tujuan'];
        error_clear_last();
        $sebab = function ($awal) {
            $e = error_get_last();

            return $awal . ($e ? ': ' . $e['message'] : '');
        };

        if (!is_dir(dirname($tujuan)) && !@mkdir(dirname($tujuan), 0777, TRUE) && !is_dir(dirname($tujuan))) {
            $item['sebab'] = $sebab('folder tujuan tidak bisa dibuat');

            return 'GAGAL';
        }

        // Tujuan sudah ada: sisa putaran yang terhenti sebelum sumbernya dihapus.
        // Diteruskan hanya kalau isinya sama; selain itu dibiarkan untuk diperiksa.
        if (is_file($tujuan)) {
            $item['sha1'] = (string) @sha1_file($sumber);
            if ($item['sha1'] !== '' && $item['sha1'] === @sha1_file($tujuan)) {
                return 'OK';
            }
            $item['sebab'] = 'tujuan sudah ada dengan isi berbeda, tidak ditimpa: ' . $tujuan;

            return 'KONFLIK';
        }

        $sementara = $tujuan . '.pindah.tmp';
        $in  = @fopen($sumber, 'rb');
        $out = $in ? @fopen($sementara, 'wb') : FALSE;
        $ok  = $in && $out;
        $hash = hash_init('sha1');
        $tersalin = 0;

        while ($ok && !feof($in)) {
            $blok = fread($in, 4194304);
            if ($blok === FALSE) {
                $ok = FALSE;
                break;
            }
            hash_update($hash, $blok);
            $n  = @fwrite($out, $blok);
            $ok = ($n === strlen($blok));
            $tersalin += (int) $n;
        }

        if ($in) { fclose($in); }
        if ($out) { $ok = fflush($out) && $ok; $ok = fclose($out) && $ok; }

        clearstatcache();
        if (!$ok || $tersalin !== $item['ukuran']) {
            $item['sebab'] = $sebab('penyalinan terputus (' . $tersalin . ' dari ' . $item['ukuran'] . ' byte, sisa HDD '
                . (int) @disk_free_space(dirname($tujuan)) . ' byte)');
        } elseif (filesize($sumber) !== $item['ukuran'] || filemtime($sumber) !== $item['waktu']) {
            $item['sebab'] = 'sumber berubah saat disalin';
        } else {
            @touch($sementara, $item['waktu']); // tanggal berkas tetap tanggal rekam
            if (@rename($sementara, $tujuan)) {
                $item['sha1'] = hash_final($hash);

                return 'OK';
            }
            $item['sebab'] = $sebab('salinan tidak bisa diberi nama akhir');
        }

        @unlink($sementara);

        return 'GAGAL';
    }

    /** Tahap CEK, DATABASE, HAPUS untuk satu kelompok yang sudah tersalin. */
    private function selesaikan_batch(array $batch, array &$hasil, $log)
    {
        foreach ($batch as $item) {
            $mulai = microtime(TRUE);
            $sub   = $item['sub'];

            clearstatcache();
            $cocok = is_file($item['tujuan']) && filesize($item['tujuan']) === $item['ukuran']
                && @sha1_file($item['tujuan']) === $item['sha1'];

            if (!$cocok) {
                @unlink($item['tujuan']); // salinan rusak; sumber di SSD masih utuh
                $hasil['gagal']++;
                $log('CEK', 'GAGAL', $sub, $item['info'] + ['keterangan' => 'salinan di HDD tidak sama dengan sumber (periksa kesehatan HDD)']);
                continue;
            }

            if ($item['kode'] !== NULL && !$this->kunci_sesi($item['kode'], 5)) {
                $hasil['dilewati']++;
                $log('CEK', 'DILEWATI', $sub, $item['info'] + ['keterangan' => 'sesi dikunci unggahan, diteruskan besok']);
                continue;
            }

            $status = 'dipindah';
            $tahap  = 'SELESAI';
            $ket    = '';

            clearstatcache();
            if (filesize($item['sumber']) !== $item['ukuran'] || filemtime($item['sumber']) !== $item['waktu']) {
                @unlink($item['tujuan']);
                list($status, $tahap, $ket) = ['gagal', 'CEK', 'sumber berubah setelah disalin'];
            } elseif (!$item['mp4'] && $item['ids'] && ($err = $this->catat_lokasi($item['ids'], $item['tujuan'], date('Y-m-d H:i:s'))) !== '') {
                list($status, $tahap, $ket) = ['gagal', 'DATABASE', $err];
            } elseif (!@unlink($item['sumber'])) {
                $e = error_get_last();
                if (!$item['mp4'] && $item['ids']) {
                    $this->catat_lokasi($item['ids'], $item['sumber'], NULL);
                }
                @unlink($item['tujuan']);
                list($status, $tahap, $ket) = ['gagal', 'HAPUS', 'sumber di SSD tidak bisa dihapus' . ($e ? ': ' . $e['message'] : '')];
            }

            if ($item['kode'] !== NULL) {
                $this->lepas_kunci_sesi($item['kode']);
            }

            $hasil[$status]++;
            if ($status === 'dipindah') {
                $hasil['byte'] += $item['ukuran'];
            }
            $log($tahap, $status === 'dipindah' ? 'OK' : 'GAGAL', $sub,
                ['detik' => round(microtime(TRUE) - $mulai, 2)] + $item['info'] + ['keterangan' => $ket !== '' ? $ket : $item['tujuan']]);
        }
    }

    /** Nama database arsip ('' kalau tidak disetel). */
    private function db_arsip()
    {
        $this->config->load('arsip', TRUE);

        return (string) $this->config->item('db_arsip', 'arsip');
    }

    /**
     * Catat lokasi berkas di prod dan arsip (arsip harian pukul 01.00 sudah
     * menyalin barisnya sebelum pemindahan, jadi harus ikut diperbarui).
     *
     * @return string '' kalau berhasil, pesan kesalahan kalau gagal.
     */
    protected function catat_lokasi(array $ids, $path, $dipindah_at)
    {
        $daftar = implode(',', array_map('intval', $ids));
        $debug  = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $pesan = '';

        foreach (array_filter([$this->db->database, $this->db_arsip()]) as $nama_db) {
            $ok = $this->db->query("UPDATE `{$nama_db}`.`tblvideopacking` SET path_simpan = ?, dipindah_at = ?
                WHERE id_videopacking IN ({$daftar})", [$path, $dipindah_at]);
            if (!$ok) {
                $e = $this->db->error();
                $pesan = $nama_db . ': ' . $e['code'] . ' ' . $e['message'];
                break;
            }
        }

        $this->db->db_debug = $debug;

        return $pesan;
    }

    /**
     * Rekaman 30 hari terakhir menurut nama berkas: kode sesi, id baris, ukuran,
     * dan apakah masih dipakai. Sekali query lewat index mulai_at.
     */
    protected function peta_rekaman()
    {
        $rows = $this->db
            ->select('id_videopacking, noresi, kode_sesi, folder, nama_file, mp4_nama_file, status, finalisasi, mp4_status, ukuran_byte')
            ->where('mulai_at >=', date('Y-m-d H:i:s', time() - 30 * 86400))
            ->order_by('id_videopacking', 'ASC')
            ->get('tblvideopacking')
            ->result();

        $peta = [];
        foreach ($rows as $r) {
            $nama = [strtolower($this->sub_path($r))];
            if (!empty($r->mp4_nama_file)) {
                $nama[] = strtolower(self::SUBFOLDER_MP4 . '/' . $r->mp4_nama_file);
            }
            foreach ($nama as $n) {
                if (!isset($peta[$n])) {
                    $peta[$n] = ['kode' => NULL, 'ids' => [], 'noresi' => $r->noresi, 'sibuk' => FALSE, 'ukuran_db' => 0];
                }
                if ($r->status === 'DIBATALKAN') {
                    continue; // nisan: berkasnya sudah dibuang saat dibatalkan
                }
                $peta[$n]['kode']      = $r->kode_sesi;
                $peta[$n]['ids'][]     = (int) $r->id_videopacking;
                $peta[$n]['noresi']    = $r->noresi;
                $peta[$n]['ukuran_db'] = (int) $r->ukuran_byte;
                if ($r->status === 'MEREKAM' || $r->finalisasi === 'PROSES' || $r->mp4_status === 'PROSES') {
                    $peta[$n]['sibuk'] = TRUE;
                }
            }
        }

        return $peta;
    }

    /** Baris yang menurut database masih berada di folder cepat. */
    protected function baris_di_cepat()
    {
        return $this->db
            ->select('id_videopacking, noresi, folder, nama_file, path_simpan, status')
            ->like('path_simpan', $this->root_cepat(), 'after')
            ->where('berkas_dihapus', 0)
            ->where_not_in('status', ['DIBATALKAN', 'MEREKAM'])
            ->get('tblvideopacking')
            ->result();
    }

    /**
     * Cross check setelah pemindahan: setiap rekaman yang tercatat di SSD harus
     * punya berkas. Yang ternyata sudah ada di HDD dibetulkan catatannya; yang
     * tidak ada di mana pun dilaporkan HILANG.
     */
    public function rekonsiliasi($catat = null)
    {
        $hasil = ['masih_di_ssd' => 0, 'catatan_dibetulkan' => 0, 'hilang' => 0];
        if ($this->root_cepat() === '') {
            return $hasil;
        }

        foreach ($this->baris_di_cepat() as $r) {
            clearstatcache();
            if (is_file($r->path_simpan)) {
                $hasil['masih_di_ssd']++;
                continue;
            }

            $utama = $this->root_upload() . $this->sub_path($r);
            $ada   = is_file($utama);
            if ($ada) {
                $this->catat_lokasi([$r->id_videopacking], $utama, date('Y-m-d H:i:s'));
            }
            $hasil[$ada ? 'catatan_dibetulkan' : 'hilang']++;

            if ($catat !== null) {
                call_user_func($catat, ['tahap' => 'CROSSCHECK', 'hasil' => $ada ? 'DIBETULKAN' : 'HILANG',
                    'berkas' => $this->sub_path($r), 'id_videopacking' => $r->id_videopacking, 'noresi' => $r->noresi,
                    'keterangan' => $ada ? 'sudah ada di HDD, catatan lokasi diperbarui' : 'tidak ada di SSD maupun HDD: ' . $r->path_simpan]);
            }
        }

        return $hasil;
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
            // Sesi yang dibuka kembali oleh potongan terlambat (status MEREKAM lagi) tidak boleh difinalisasi.
            ->where_in('status', ['SELESAI', 'TERPUTUS'])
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
