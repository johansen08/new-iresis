/*
 * Perekam video packing.
 *
 * Halaman Scan Resi Packer dimuat lewat SPA (isi .page-content-wrap diganti tiap
 * scan), jadi elemen apa pun di dalam view ikut hilang setiap kali packer scan.
 * Karena itu modul ini hidup di level window dan menempelkan panel kameranya
 * langsung ke <body>: MediaRecorder-nya selamat melewati pergantian isi halaman,
 * dan rekaman bisa membentang dari scan pertama sampai scan kedua.
 *
 * Alurnya mengikuti aturan double-scan yang sudah ada:
 *   scan ke-1 resi X  -> mulai merekam
 *   scan ke-2 resi X  -> resi tersimpan, rekaman jalan terus sampai ekor
 *                        adaptifnya terpenuhi, lalu ditutup dan diunggah
 *                        (lihat tutupDenganEkor())
 *
 * Rekaman dikirim per potongan (lihat JEDA_CHUNK_MS) supaya muat di batas
 * upload PHP bawaan XAMPP dan supaya bagian yang sudah naik tetap aman kalau
 * tab ditutup di tengah packing.
 */
(function (window, document) {
    'use strict';

    if (window.PackerVideo) {
        return;
    }

    // --- Setelan yang paling mungkin perlu disesuaikan di lapangan ----------
    // Diminta 1080p supaya label resi/SKU terbaca jelas saat video diputar
    // untuk cek komplain. Kualitas diutamakan di atas ukuran berkas (keputusan
    // 2026-10-01): dicoba dulu sebagai constraint KERAS (`min` + `ideal`) lewat
    // constraintKeras() di bawah, supaya webcam yang sanggup 1080p benar-benar
    // dipaksa ke 1080p, bukan sekadar "diminta". Kalau webcam-nya cuma 720p,
    // getUserMedia menolak constraint keras itu (OverconstrainedError) dan
    // bukaKamera() otomatis mencoba ulang pakai constraintLunak() (`ideal`
    // saja) supaya PC itu tetap bisa packing walau videonya di bawah 1080p.
    // Kalau ingin merekam penuh 2560x1440, cukup ubah dua angka ini -- tapi
    // beban encode CPU ikut naik.
    var LEBAR_IDEAL      = 1920;
    var TINGGI_IDEAL     = 1080;
    // Dinaikkan dari 15 ke 24 fps (12 Okt 2026) supaya gerakan tangan saat
    // packing lebih mulus. Beban encode CPU naik ±60% di PC tanpa encoder GPU.
    // Bitrate di bawah ikut dikalikan 24/15 = 1,6 supaya jatah bit per frame
    // sama dengan saat 15 fps. Kalau fps diubah lagi, bitrate ikut disesuaikan.
    //
    // Dinaikkan lagi ke 30 fps (27 Okt 2026) dan dikunci lewat `exact` di
    // constraintKeras(): webcam yang sanggup 1080p 30 fps tidak boleh
    // diam-diam diberi mode 15/24 fps. Bitrate ikut dikali 30/24 = 1,25.
    //
    // Diturunkan ke 24 fps untuk semua PC (28 Okt 2026) supaya encode lebih
    // ringan dan trafik ke server berkurang; bitrate tidak diubah, jadi jatah
    // bit per frame justru naik. Tetap dikunci `exact` di constraintKeras().
    // Diturunkan lagi ke 20 fps untuk SEMUA PC tanpa kecuali, termasuk PC berkamera
    // 2K/4K (28 Okt 2026). Dipasang sebagai batas `max` di kedua constraint, jadi
    // kamera yang hanya punya mode 30 fps tetap dibatasi 20 fps oleh browser.
    // Diturunkan ke 18 fps untuk SEMUA PC (8 Des 2026) atas permintaan user.
    // Diturunkan ke 16 fps untuk SEMUA PC (9 Des 2026) atas permintaan user.
    var FPS_IDEAL        = 16;
    // Bitrate dinaikkan jauh di atas minimum hemat-storage (dulu VP9 2,0 Mbps
    // / VP8 2,7 Mbps) karena kualitas sekarang diutamakan, bukan ukuran
    // berkas (keputusan 2026-10-01). Rekaman sudah lossy sejak keluar dari
    // encoder browser, jadi kompresi di server (zip, atau encode ulang "tanpa
    // mengurangi kualitas") tidak mengecilkannya -- diukur: gzip hemat 2,8%,
    // re-encode H.264 CRF 20-23 malah membesar 1,5-2,6x karena encoder ikut
    // menyimpan noise webcam. VP9 memberi kualitas visual setara VP8 pada
    // bitrate ~25-30% lebih rendah, jadi bitrate-nya dipisah per codec (lihat
    // KANDIDAT_CODEC).
    // Angka di bawah = setelan 15 fps (VP9 8, VP8/H.264 10 Mbps) x 1,6 untuk
    // 24 fps (12 Okt 2026):
    //   VP9 12,8 Mbps = ~96 MB per menit rekaman (~5,8 GB/jam per PC)
    //   VP8 16,0 Mbps = ~120 MB per menit rekaman (~7,2 GB/jam per PC)
    // PASTIKAN ruang disk server cukup untuk 16 PC packer merekam paralel
    // dengan angka ini sebelum dipakai produksi. Kalau resolusi diubah, kedua
    // bitrate harus ikut disesuaikan.
    // Angka di bawah sudah dikali 1,25 untuk 30 fps (27 Okt 2026):
    //   VP9 16 Mbps = ~120 MB per menit rekaman
    //   VP8/H.264 20 Mbps = ~150 MB per menit rekaman
    // Sejak 28 Okt 2026 SEMUA PC memakai 8 Mbps untuk ketiga codec. Diukur di
    // F19-04 dan F19-11 (1080p 20 fps): ukuran berkas hanya ±0,5-0,65 MB/s
    // (±1,8-2,3 GB/jam) karena encoder memakai bitrate di bawah batas ini.
    var BITRATE_VP9      = 8000000;
    var BITRATE_VP8      = 8000000;
    var BITRATE_H264     = 8000000;

    // Profil khusus per komputer packer (nama_pk = kolom nama_komputer), diisi
    // main.php lewat window.PACKER_VIDEO_KOMPUTER. PC yang tidak terdaftar di
    // sini memakai setelan 1080p 16 fps di atas.
    //
    // Uji penyimpanan 28 Okt 2026 selesai: peta DIKOSONGKAN, semua PC berwebcam
    // memakai 1080p 20 fps 8 Mbps (default di atas). Isi hanya kalau satu PC
    // perlu setelan berbeda; bentuk entri:
    //   'F19-XX': { lebar: 1920, tinggi: 1080, fps: 20,
    //                bitrateVp9: 8000000, bitrateVp8: 8000000, bitrateH264: 8000000 }
    var PROFIL_KOMPUTER = {};
    var profilPc = PROFIL_KOMPUTER[String(window.PACKER_VIDEO_KOMPUTER || '').toUpperCase()];
    if (profilPc) {
        LEBAR_IDEAL  = profilPc.lebar;
        TINGGI_IDEAL = profilPc.tinggi;
        FPS_IDEAL    = profilPc.fps;
        BITRATE_VP9  = profilPc.bitrateVp9;
        BITRATE_VP8  = profilPc.bitrateVp8;
        BITRATE_H264 = profilPc.bitrateH264;
    }
    var JEDA_CHUNK_MS    = 2000;    // potongan dikirim tiap 2 detik

    // Codec yang boleh dipakai. Yang terpilih ditentukan pilihCodecTerbaik():
    // codec yang punya encoder GPU di PC itu selalu didahulukan, urut sesuai
    // daftar ini.
    //
    // Alasannya diukur di produksi (2 Okt 2026, PC F19-11): VP9 1080p yang
    // di-encode CPU cuma menghasilkan 4-8 fps dari 15 fps yang diminta, dan
    // ujung rekaman hilang rata-rata 2-4 detik (sampai ±9 detik) -- frame yang
    // masih antre di encoder dibuang Chrome saat recorder.stop(). Rekaman 720p
    // VP8 di PC yang sama (16-19 Sep) utuh. Encoder GPU tidak membebani CPU,
    // jadi 1080p bisa tetap dipertahankan.
    //
    // `webcodecs` adalah string codec WebCodecs yang dipakai punyaEncoderGpu()
    // untuk menanyakan encoder GPU; H.264 ditanya dua profil karena encoder
    // GPU tertentu hanya menyediakan salah satunya.
    var KANDIDAT_CODEC = [
        { mime: 'video/webm;codecs=vp9',  label: 'VP9',   bitrate: BITRATE_VP9,
          webcodecs: ['vp09.00.40.08'] },
        { mime: 'video/webm;codecs=h264', label: 'H.264', bitrate: BITRATE_H264,
          webcodecs: ['avc1.640028', 'avc1.42E028'] },
        { mime: 'video/webm;codecs=vp8',  label: 'VP8',   bitrate: BITRATE_VP8,
          webcodecs: ['vp8'] }
    ];
    // Urutan kalau TIDAK ada satu pun encoder GPU: yang paling ringan di CPU
    // dulu. Diuji 2 Okt 2026 di Chromium 152 (PC server, kamera canvas 1080p
    // @ 15 fps): H.264 dan VP8 sama-sama ±14-15 fps, VP9 cuma ±1 fps. Di PC
    // packer belum diukur -- kalau ffprobe menunjukkan VP8 lebih lancar dari
    // H.264 di sana, tukar saja urutannya.
    var URUTAN_CPU = ['H.264', 'VP8', 'VP9'];

    // Setelah scan kedua, kamera merekam sekian lama lagi baru recorder.stop()
    // dipanggil. stop() membuang frame yang masih antre di encoder, jadi tanpa
    // ekor ini detik-detik penutup packing -- termasuk momen scan kedua yang
    // justru paling dibutuhkan CS -- tidak pernah masuk ke berkas.
    //
    // Ekor ini ADAPTIF (27 Okt 2026), bukan lagi 3 detik tetap. Di PC yang fps
    // efektifnya rendah, 3 detik hanya menghasilkan beberapa frame -- dan
    // frame yang masih antre di encoder dibuang saat stop() -- sehingga scan
    // kedua tidak muncul di video padahal sudah dilakukan. Ekor baru ditutup
    // setelah SEMUA ini terpenuhi: sudah EKOR_MIN_MS, kamera sudah mengirim
    // EKOR_MIN_FRAME frame sejak scan kedua, lalu EKOR_KURAS_MS lagi supaya
    // encoder sempat menuntaskan antreannya. EKOR_MAKS_MS adalah pagar kalau
    // fps jatuh sangat rendah.
    var EKOR_MIN_MS      = 5000;
    var EKOR_MIN_FRAME   = 60;      // ±3,75 detik gerakan pada 16 fps
    var EKOR_KURAS_MS    = 2000;
    var EKOR_MAKS_MS     = 15000;
    // Pengaman untuk resi yang ditinggalkan, BUKAN batas kerja normal. Packing
    // resi berisi ratusan sampai seribu barang yang harus dicek satu per satu
    // memang wajar memakan satu jam, jadi batasnya diberi kelonggaran di atas itu
    // -- kalau disamakan dengan satu jam, rekamannya mati tepat saat packing
    // selesai dan scan penutupnya tidak ikut terekam.
    //
    // Kalau diturunkan sementara untuk pengujian, BATAS_LANJUT_REKAM_DETIK di
    // application/controllers/Packer.php harus ikut diturunkan dan tetap lebih
    // besar dari angka ini.
    var MAKS_DURASI_DTK  = 5400;    // 90 menit
    // Rekaman Buka Retur (jenis R): jauh lebih pendek supaya rekaman tersangkut tidak menghabiskan penyimpanan
    // (docs/RANCANGAN_SCAN_RETUR_WEBCAM.md K5, pengaman #1). Server menolak potongan sesudah 20 menit.
    var MAKS_DURASI_RETUR_DTK = 900; // 15 menit
    var MAKS_PERCOBAAN   = 4;       // percobaan kirim ulang per potongan
    var JEDA_ULANG_MS    = 1500;    // jeda dasar antar percobaan (naik tiap gagal)
    // Menunggu giliran unggah (antrean lintas-PC di server, lihat
    // Packer::izin_unggah_video). Lewat batas ini potongan dikirim saja:
    // antrean cuma pengatur lalu lintas, bukan syarat merekam.
    var BATAS_TUNGGU_IZIN_MS = 10000;
    // Batas waktu SATU permintaan, termasuk membaca jawabannya. Tanpa ini, satu
    // permintaan yang menggantung (jalur jaringan macet, koneksi setengah mati,
    // tanpa error dan tanpa jawaban) menahan antrean unggah selamanya: tidak ada
    // potongan terkirim, antrean menumpuk sampai batas byte (MAKS_BYTE_*), dan SETIAP rekaman
    // berikutnya langsung terpotong sampai halaman dimuat ulang (F5). Aman
    // mengulang karena server menolak potongan duplikat (hasil=duplikat).
    var TIMEOUT_IZIN_MS   = 8000;
    var TIMEOUT_UNGGAH_MS = 40000;   // satu potongan ±1,3 MB; cukup untuk ±0,3 Mbps
    // Jaring pengaman kalau rantai unggah mati diam-diam (tanpa timeout pun):
    // tanpa perubahan tahap selama BATAS_MACET_MS, giliran dibatalkan dan potongan
    // yang sama dikirim ulang dari awal.
    var JEDA_PANTAU_UNGGAH_MS = 5000;
    var BATAS_MACET_MS        = 90000;
    // Izin giliran unggah (izin-unggah-video) adaptif, Tahap 1c: sebelumnya SETIAP potongan membuka
    // satu request izin dulu (di produksi unggah_slot_maks = 20, jadi hampir selalu langsung diberi) --
    // hampir separuh seluruh request video. Sekarang izin hanya diminta setelah server terasa lambat
    // (satu unggahan > BATAS_LAMBAT_IZIN_MS atau ada percobaan ulang) dan dimatikan lagi setelah
    // CEPAT_UNTUK_LEPAS_IZIN unggahan cepat beruntun. Isi PAKAI_IZIN_ADAPTIF = false untuk selalu
    // minta izin seperti dulu.
    var PAKAI_IZIN_ADAPTIF       = true;
    var BATAS_LAMBAT_IZIN_MS     = 3000;
    var CEPAT_UNTUK_LEPAS_IZIN   = 10;
    // Penyangga disk (Tahap 2a/2b, docs/OPTIMASI_PACKER_WEBCAM_TAHAP2.md): setiap potongan ditulis ke
    // IndexedDB SEBELUM dikirim dan dihapus setelah server mengakuinya. Potongan yang gagal terkirim
    // ditahan dan dicoba lagi (bukan dibuang), dan sisa penyangga dikirim ulang saat halaman dibuka lagi
    // (tab mati, listrik padam) -- server menyambung menurut seq dan menolak duplikat. Antrean dibatasi
    // BYTE, bukan jumlah potongan: selama disk lokal muat, server lambat tidak menghentikan rekaman.
    // Isi PENYANGGA_DISK = false untuk kembali ke antrean memori saja (batas MAKS_BYTE_MEMORI).
    var PENYANGGA_DISK         = true;
    var NAMA_DB_PENYANGGA      = 'iresis_packer_video';
    var NAMA_STORE_PENYANGGA   = 'potongan';
    var MAKS_BYTE_MEMORI       = 80 * 1048576;     // setara batas lama 60 potongan
    var MAKS_BYTE_DISK_BAWAAN  = 1536 * 1048576;   // ±25 menit rekaman 8 Mbps; dikecilkan menurut kuota
    var MAKS_UMUR_PENYANGGA_MS = 6 * 3600 * 1000;  // sisa lebih tua dibuang (sama dengan spool server)
    var MAKS_UMUR_TAHAN_MS     = 100 * 60 * 1000;  // sesi di server hangus ±105 menit
    var JEDA_TAHAN_MS          = [10000, 20000, 40000, 60000];
    var UMUR_PULIH_MIN_MS      = 5000;             // potongan yang baru ditulis (mungkin milik tab lain yang hidup) dilewati
    var JEDA_PULIH_ULANG_MS    = 45000;            // sekali lagi setelah halaman dimuat, menjemput yang tadi dilewati
    // Unggah paralel adaptif (AIMD): mulai 1 aliran, naik 1 tiap 2 sukses beruntun selagi ada antrean,
    // dibagi dua tiap percobaan ulang, turun 1 saat antrean kosong. Batas atasnya MAKS_PARALEL.
    var SUKSES_UNTUK_NAIK_PARALEL = 2;
    // Banyak permintaan unggah yang boleh berjalan bersamaan dari satu PC. Satu
    // koneksi TCP di jalur yang jauh/berloss (mis. 100.x lewat internet antar-ISP)
    // sering hanya mencapai sebagian kecil kapasitas jalur: PC 100.x hanya
    // mengirim ±10-15 potongan/menit padahal rekaman menghasilkan 30. Beberapa
    // koneksi sekaligus mengisi jalur lebih penuh. Aliran tambahan hanya terpakai
    // kalau ada antrean menunggu, jadi di jalur sehat (antrean ~0) tetap satu aliran.
    // Aman karena server menyambung potongan menurut seq dan menolak duplikat
    // (lihat docs/VIDEO_PACKING.md §3.3). Isi 1 untuk mematikan paralel.
    var MAKS_PARALEL     = 3;
    // Pemeriksa versi JS (Tahap 2d): server menyertakan js_versi di balasan unggah; kalau berbeda dengan ?v= skrip ini
    // dan PC sedang tidak merekam, halaman dimuat ulang sendiri supaya tidak tertinggal di JS lama.
    var JEDA_CEK_VERSI_MS  = 5000;
    var IDLE_UNTUK_MUAT_ULANG_MS = 20000;
    var KUNCI_KAMERA     = 'packer_video_device_id';
    // URI menu Scan Resi Packer (Webcam) di tabel menu; dititipkan di hash
    // #menu=... saat halaman dialihkan dari http ke https (dibaca plugins.js).
    var URI_MENU_WEBCAM  = 'packer/scan_packer_webcam';
    // URI menu Scan Resi Packer biasa (tanpa video): jalur darurat kalau kamera
    // di PC ini bermasalah. Tautannya hanya ditawarkan kalau menu itu memang
    // ada di sidebar pengguna, jadi hak akses per role tetap berlaku.
    var URI_MENU_BIASA   = 'packer/scan_packer';
    // Penanda root halaman Fake Video Packing (menu TIM CS), yang memakai perekam
    // ini juga untuk merekam ulang video resi yang sudah di-packing.
    var ID_ROOT_WEBCAM   = 'scan-packer-webcam-root';
    var ID_ROOT_FAKE     = 'fake-video-packing-root';
    // Penanda root halaman Scan Retur (Webcam) (menu TIM RETUR). Tahap 1: hanya kamera, belum merekam.
    var ID_ROOT_RETUR    = 'scan-retur-webcam-root';
    var JEDA_ALIH_HTTPS_MS = 2500; // beri waktu membaca pesan sebelum dialihkan
    // Dipakai pantauHalaman() di bawah untuk membedakan "packer pindah menu"
    // dari "sedang menunggu respons AJAX scan". plugins.js mengganti seluruh
    // .page-content-wrap (termasuk #scan-packer-webcam-root) dengan spinner
    // loading SETIAP submit scan, bukan cuma saat pindah menu -- dan satu
    // scan di server menjalankan beberapa query sekaligus (cek double-scan,
    // detail resi, detail picker, total scan), jadi responsnya bisa lebih
    // lambat dari perkiraan semula terutama kalau PC/jaringan sedang berat.
    // Ambang lama (3 x 2 detik = 4-6 detik) terbukti ketutup duluan sebelum
    // scan kedua yang sah sempat diproses -- rekaman berhenti dan kamera
    // mati padahal packing belum selesai. Dinaikkan jauh di atas waktu
    // respons AJAX yang wajar, supaya hanya pindah menu sungguhan (yang
    // elemen root-nya hilang TERUS, bukan cuma sekali muncul lagi) yang
    // mematikan kamera.
    var JEDA_PANTAU_HALAMAN_MS   = 2000;
    var AMBANG_HILANG_HALAMAN    = 12;   // 12 x 2 detik = 24 detik
    // Root hilang karena spinner "loading" atau panel galat muat (server lambat/macet, bukan
    // packer pindah menu): rekaman diberi waktu jauh lebih lama sebelum ditutup (3 menit).
    // Dulu semua keadaan memakai 24 detik, sehingga server yang tersendat bersamaan
    // memutus rekaman di beberapa PC sekaligus (log 15 Des 2026 18:35, tiga PC dalam satu detik).
    var AMBANG_MUAT_LAMA_HALAMAN = 90;   // 90 x 2 detik = 3 menit
    // Kamera beku (28 Des 2026: 14 resi selesai packing tanpa video, 14 lagi berlubang di tengah).
    // Trek kamera tetap 'live' tetapi tidak ada gambar, jadi tidak ada event apa pun dari browser.
    var BATAS_TANPA_DATA_MS   = 6000;   // merekam tetapi tidak ada potongan berisi selama ini = beku
    var BATAS_TANPA_FRAME_MS  = 3000;   // tidak ada frame baru: scan ditolak / ditahan
    var BATAS_PULIH_DIAM_MS   = 5000;   // tidak merekam dan beku selama ini: kamera dibuka ulang
    var BATAS_SIAPKAN_MS      = 10000;  // kamera tidak selesai dibuka: percobaan berikutnya
    var BUKTI_PULIH_MS        = 3000;   // data harus masih masuk selama ini sesudah dibuka ulang
    var MAKS_PULIH            = 2;      // setelah ini packer boleh memilih lanjut tanpa video
    var JEDA_BUNYI_BEKU_MS    = 5000;
    // -----------------------------------------------------------------------

    // Diisi PackerVideo.sinkron() dari halaman yang sedang aktif. jenisRekaman 'F'
    // = rekaman ulang dari menu Fake Video Packing: potongan dikirim dengan
    // jenis=F supaya server menamai berkasnya <noresi>-F dan tidak menyentuh
    // rekaman packing asli. Kosong = perilaku Scan Resi Packer (Webcam) yang lama.
    var jenisRekaman = '';
    var uriMenuAktif = URI_MENU_WEBCAM;
    // Potong rekaman otomatis (detik), diisi sinkron({potongDetik}); 0 = tidak dipotong.
    var potongDetik = 0;
    // TRUE sejak halaman ini pernah merekam dengan potong otomatis: antrean unggah
    // ditampilkan dan menutup tab minta konfirmasi.
    var jagaAntrean = false;
    var lencana = null;
    // Jalur darurat kamera bermasalah: menu pengganti tanpa video. Bawaan = Scan Resi Packer biasa;
    // halaman lain (Scan Retur Webcam) menimpanya lewat sinkron({menuDarurat}).
    var menuDarurat = null;

    var stream = null;
    // Dibaca halaman scan lewat PackerVideo.statusKamera() untuk memutuskan boleh
    // tidaknya sebuah resi baru dibuka: 'belum' | 'membuka' | 'siap' | 'gagal' |
    // 'tidak-didukung'. 'membuka' dipisahkan dari 'gagal' supaya scan yang datang
    // satu detik setelah halaman terbuka tidak dianggap kamera rusak.
    var statusKamera = 'belum';
    var recorder = null;
    var sesi = null;          // { kode, noresi, mulai, seq }
    var antrian = [];         // potongan yang menunggu giliran unggah
    var byteAntrian = 0;      // total ukuran potongan yang belum diakui server (antrean + berjalan + tertahan)
    var byteMemori  = 0;      // bagian yang blob-nya masih dipegang di memori
    var paralel = 1;          // jumlah aliran unggah saat ini (1..MAKS_PARALEL), diatur AIMD
    var suksesBeruntun = 0;
    var dbPenyangga = null;   // IDBDatabase, null = tidak tersedia
    var maksByteDisk = MAKS_BYTE_DISK_BAWAAN;
    var versiJsKlien = '';
    var versiJsBaru = '';
    var terakhirAktif = Date.now();
    var dikenal = {};         // id potongan yang sedang ditangani tab ini (supaya pemulihan tidak menggandakan)
    var sesiRusak = {};       // kode_sesi yang sudah kehilangan potongan
    // Unggahan yang sedang berjalan (maksimal MAKS_PARALEL). Tiap potongan yang
    // diambil dari antrean mendapat nomor (idUnggah); setiap callback permintaan
    // membawa nomornya dan DIABAIKAN kalau nomornya sudah tidak ada di `aktif`
    // (selesai, atau dibatalkan watchdog), supaya permintaan lama yang telat
    // selesai tidak menggeser antrean untuk kedua kalinya.
    var idUnggah = 0;
    var aktif = {};           // id -> { item, ctrl, progres, utama }
    var jumlahAktif = 0;
    // Potongan penutup tiap rekaman yang sudah masuk antrean: noresi + durasi.
    // "Video tersimpan" baru dikabarkan saat SERVER menjawab semua potongan
    // sampai penutup sudah tersambung (data.selesai), bukan saat potongan
    // penutup selesai terunggah -- dengan unggah paralel potongan penutup bisa
    // selesai lebih dulu daripada potongan sebelumnya.
    var penutup = {};
    var statUnggah = { n: 0, ms: 0, maks: 0, ulang: 0 };   // ringkasan per rekaman
    var antreanMaks = 0;
    var perluIzin = !PAKAI_IZIN_ADAPTIF;   // true = minta izin giliran sebelum tiap unggahan utama
    var cepatBeruntun = 0;
    var sudahLaporUlang = {}; // kode_sesi yang percobaan ulang pertamanya sudah dicatat

    /**
     * Resi yang rekamannya sudah mentok batas durasi.
     *
     * Tanpa catatan ini, batas durasinya bukan batas sungguhan: begitu rekaman
     * dihentikan, render ulang halaman berikutnya -- cukup satu salah scan yang
     * ditolak -- membuat sinkron() menyalakannya lagi sebagai bagian baru, dan
     * itu bisa berulang terus.
     *
     * Sengaja hilang kalau halaman dimuat ulang penuh, karena itu justru kasus
     * tab mati yang memang perlu melanjutkan rekaman.
     */
    var mentokBatas = {};
    var timerMaks = null;
    // Pengaman start ganda: mulai() async (kamera+codec), dua pemanggilan beruntun untuk resi yang sama
    // sebelum yang pertama selesai dulu menghasilkan DUA recorder; yang pertama jadi yatim dan tidak pernah berhenti.
    var tokenMulai = 0;
    var resiMenyiapkan = '';
    var timerDurasi = null;
    var timerEkor = null;     // ekor rekaman setelah scan kedua, lihat tutupDenganEkor()

    // Frame yang BENAR-BENAR sampai dari kamera (bukan yang diminta), dihitung
    // lewat requestVideoFrameCallback pada <video> panel. Dipakai ekor adaptif
    // dan ditampilkan di panel sebagai fps terukur.
    var hitungFrame = { total: 0, fps: 0, aktif: false, terakhir: 0 };

    // Resi packing yang SEHARUSNYA sedang direkam: { noresi, awal, data, coba, sejak, beku, tanpaVideo }.
    // data = waktu potongan berisi terakhir (0 = belum ada satu pun). Dipantau pantauKamera().
    var wajib = null;

    // Hasil pilihCodecTerbaik(): { mime, label, bitrate, gpu }. gpu bernilai
    // true/false, atau null kalau browser tidak bisa ditanya.
    var codecAktif = null;
    var codecDicari = null;   // Promise deteksi, supaya cuma jalan sekali
    var uploadUrl = null;
    var izinUrl = null;

    /**
     * Kirim catatan kejadian yang memutus/mengancam rekaman ke server
     * (Packer::catat_kejadian_video -> application/logs/kejadian_video.log),
     * supaya penyebab video terpotong bisa ditelusuri. sendBeacon dipakai
     * karena tetap terkirim saat tab ditutup. Tidak pernah melempar error.
     */
    function laporKejadian(jenis, detail, noresiLain) {
        try {
            if (!uploadUrl || !navigator.sendBeacon) return;

            // noresiLain: kejadian milik rekaman yang bukan sesi aktif (potongan
            // lama yang baru selesai diunggah, atau giliran macet milik resi lalu).
            var lain = (noresiLain !== undefined && noresiLain !== null);
            var fd = new FormData();
            fd.append('jenis', jenis);
            fd.append('noresi', lain ? noresiLain : (sesi ? sesi.noresi : ''));
            fd.append('durasi', (!lain && sesi) ? Math.round((Date.now() - sesi.mulai) / 1000) : 0);
            fd.append('detail', detail || '');
            navigator.sendBeacon(uploadUrl.replace(/upload-video-packing.*$/, 'catat-kejadian-video'), fd);
        } catch (e) { /* log gagal tidak boleh mengganggu rekaman */ }
    }

    /**
     * Rekaman berhenti di luar kehendak aplikasi (kamera lepas, recorder error).
     * Packer harus langsung tahu, bukan baru sadar saat video dicek CS.
     */
    function rekamanMatiTakTerduga(alasan) {
        var s = sesi;
        laporKejadian('mati_tak_terduga', alasan);
        if (!s) return;

        setStatus('REKAMAN BERHENTI', '#d9534f');
        setInfo('<span style="color:#d9534f">Rekaman resi ' + s.noresi +
            ' berhenti sendiri (' + alasan + '). Scan ulang resi ini.</span>');
        kabari({ jenis: 'rusak', noresi: s.noresi, seq: s.seq, alasan: alasan });
    }
    var panel = null;
    var el = {};

    /**
     * Satu-satunya jalan modul ini memberi kabar ke halaman.
     *
     * Panel kamera saja tidak cukup: letaknya di pojok, bisa dilipat, dan
     * tertutup popup (z-index 9997 lawan 9998). Kejadian yang paling perlu
     * diketahui packer -- rekaman terputus, durasi hampir habis -- justru yang
     * paling tidak terlihat di sana.
     *
     * Slotnya diisi ulang setiap sinkron(), jadi selalu menunjuk ke DOM halaman
     * yang sekarang dan tidak pernah menumpuk walau isi halaman diganti tiap
     * scan.
     */
    var pemberitahu = null;

    function kabari(info) {
        if (typeof pemberitahu !== 'function') return;

        // Kesalahan di halaman tidak boleh sampai menjatuhkan rekaman.
        try {
            pemberitahu(info);
        } catch (e) { /* diabaikan dengan sengaja */ }
    }

    function acak(panjang) {
        var huruf = 'abcdefghijklmnopqrstuvwxyz0123456789';
        var hasil = '';
        for (var i = 0; i < panjang; i++) {
            hasil += huruf.charAt(Math.floor(Math.random() * huruf.length));
        }
        return hasil;
    }

    function kodeSesiBaru() {
        var t = new Date();
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        return '' + t.getFullYear() + pad(t.getMonth() + 1) + pad(t.getDate()) +
            pad(t.getHours()) + pad(t.getMinutes()) + pad(t.getSeconds()) + acak(6);
    }

    function formatDurasi(detik) {
        var m = Math.floor(detik / 60);
        var s = detik % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function didukung() {
        return !!(navigator.mediaDevices &&
            navigator.mediaDevices.getUserMedia &&
            window.MediaRecorder);
    }

    /**
     * Alamat https untuk halaman yang sedang dibuka, atau null kalau tidak
     * relevan (sudah https, atau bukan http sama sekali).
     *
     * getUserMedia hanya tersedia di secure context, sedangkan klien LAN
     * terbiasa membuka aplikasi lewat http://IP. Apache di server ini sudah
     * melayani port 443 dengan sertifikat yang memuat IP LAN-nya, jadi cukup
     * pindah skema. Port eksplisit dibuang karena https memakai port bakunya.
     *
     * Navigasi SPA tidak mengubah URL, jadi menu yang sedang dibuka tidak ikut
     * terbawa -- URI-nya dititipkan di hash #menu=... yang dibaca plugins.js
     * saat halaman utama termuat ulang.
     */
    function alamatHttps() {
        if (window.location.protocol !== 'http:') {
            return null;
        }
        return 'https://' + window.location.hostname +
            window.location.pathname + window.location.search +
            '#menu=' + uriMenuAktif;
    }

    function alihkanKeHttps() {
        var tujuan = alamatHttps();
        if (tujuan) {
            window.location.replace(tujuan);
        }
    }

    // ---------------------------------------------------------------- panel

    function bangunPanel() {
        if (panel) {
            return;
        }

        panel = document.createElement('div');
        panel.id = 'packer-video-panel';
        panel.innerHTML =
            '<div class="pvp-head">' +
                '<span class="pvp-dot"></span>' +
                '<span class="pvp-status">Kamera siap</span>' +
                '<button type="button" class="pvp-toggle" title="Sembunyikan / tampilkan">&minus;</button>' +
            '</div>' +
            '<div class="pvp-body">' +
                '<video class="pvp-video" muted autoplay playsinline></video>' +
                '<div class="pvp-info">&nbsp;</div>' +
                '<div class="pvp-resolusi"></div>' +
                '<select class="pvp-kamera"></select>' +
            '</div>';

        document.body.appendChild(panel);

        el.status  = panel.querySelector('.pvp-status');
        el.dot     = panel.querySelector('.pvp-dot');
        el.video   = panel.querySelector('.pvp-video');
        el.info    = panel.querySelector('.pvp-info');
        el.resolusi = panel.querySelector('.pvp-resolusi');
        el.kamera  = panel.querySelector('.pvp-kamera');
        el.body    = panel.querySelector('.pvp-body');
        el.toggle  = panel.querySelector('.pvp-toggle');

        el.toggle.addEventListener('click', function () {
            var tersembunyi = el.body.style.display === 'none';
            el.body.style.display = tersembunyi ? '' : 'none';
            el.toggle.innerHTML = tersembunyi ? '&minus;' : '+';
        });

        el.kamera.addEventListener('change', function () {
            try {
                window.localStorage.setItem(KUNCI_KAMERA, el.kamera.value);
            } catch (e) { /* localStorage bisa diblokir; abaikan saja */ }

            // Ganti kamera hanya saat tidak merekam supaya rekaman berjalan
            // tidak terpotong di tengah.
            if (!sedangMerekam()) {
                tutupKamera();
                bukaKamera();
            }
        });
    }

    function setStatus(teks, warna) {
        if (!el.status) return;
        el.status.textContent = teks;
        el.dot.style.background = warna || '#bbb';
    }

    function setInfo(teks) {
        if (el.info) el.info.innerHTML = teks || '&nbsp;';
    }

    /**
     * Resolusi dan fps yang BENAR-BENAR diberikan kamera, bukan yang diminta.
     * LEBAR_IDEAL/TINGGI_IDEAL hanya permintaan; webcam yang tidak sanggup
     * diam-diam memberi resolusi terdekat, dan itu baru ketahuan di sini.
     * Diberi warna peringatan kalau di bawah yang diminta supaya PC yang
     * webcam-nya kurang bisa langsung dikenali dari panel.
     */
    function tampilkanResolusi() {
        if (!el.resolusi) return;
        if (!stream) {
            el.resolusi.textContent = '';
            return;
        }

        var track = stream.getVideoTracks()[0];
        var set   = (track && track.getSettings) ? track.getSettings() : {};
        // Beberapa browser lama tidak mengisi width/height di getSettings();
        // ukuran frame yang sudah dimuat elemen <video> dipakai sebagai cadangan.
        var lebar  = set.width  || (el.video && el.video.videoWidth)  || 0;
        var tinggi = set.height || (el.video && el.video.videoHeight) || 0;
        var fps    = set.frameRate ? Math.round(set.frameRate) : 0;

        if (!lebar || !tinggi) {
            el.resolusi.textContent = 'Resolusi: membaca...';
            el.resolusi.style.color = '';
            return;
        }

        var teks = 'Resolusi: ' + lebar + '×' + tinggi + (fps ? ' @ ' + fps + ' fps' : '') +
            labelCodec();
        if (hitungFrame.fps) {
            teks += ' · terukur ' + hitungFrame.fps.toFixed(1) + ' fps';
        }
        var kurang = lebar < LEBAR_IDEAL || tinggi < TINGGI_IDEAL;
        var fpsRendah = hitungFrame.fps > 0 && hitungFrame.fps < FPS_IDEAL * 0.9;
        // VP9 1080p di CPU terbukti tidak sanggup real-time (lihat
        // URUTAN_CPU): videonya patah-patah dan ujungnya terpotong. Ditandai
        // oranye supaya PC seperti ini cepat dikenali. H.264/VP8 di CPU tidak
        // ikut ditandai -- diuji tetap ±15 fps.
        var cpuBerat = !!(codecAktif && codecAktif.gpu === false &&
            codecAktif.label === 'VP9' && !kurang);

        if (kurang) {
            teks += ' (di bawah ' + LEBAR_IDEAL + '×' + TINGGI_IDEAL + ' yang diminta)';
        } else if (cpuBerat) {
            teks += ' (VP9 tanpa encoder GPU, video bisa patah-patah)';
        } else if (fpsRendah) {
            teks += ' (di bawah ' + FPS_IDEAL + ' fps, cek cahaya/USB/GPU)';
        }

        el.resolusi.textContent = teks;
        el.resolusi.style.color = (kurang || cpuBerat || fpsRendah) ? '#f0ad4e' : '';
    }

    /**
     * Hitung frame yang tiba dari kamera dan perbarui fps terukur tiap 2
     * detik. Callback-nya menempel di elemen <video>, jadi cukup dipasang
     * sekali dan ikut hidup lagi saat kamera dibuka ulang.
     */
    function mulaiHitungFrame() {
        var v = el.video;
        if (hitungFrame.aktif || !v || typeof v.requestVideoFrameCallback !== 'function') {
            return;
        }
        hitungFrame.aktif = true;

        var t0 = window.performance.now();
        var n0 = hitungFrame.total;

        var tik = function () {
            hitungFrame.total++;
            hitungFrame.terakhir = Date.now();

            var kini = window.performance.now();
            if (kini - t0 >= 2000) {
                hitungFrame.fps = (hitungFrame.total - n0) * 1000 / (kini - t0);
                t0 = kini;
                n0 = hitungFrame.total;
                tampilkanResolusi();
            }
            v.requestVideoFrameCallback(tik);
        };
        v.requestVideoFrameCallback(tik);
    }

    /** ' · VP9 (GPU)' dan semacamnya, atau '' kalau codec belum ditentukan. */
    function labelCodec() {
        if (!codecAktif || !codecAktif.label) return '';

        var encoder = codecAktif.gpu === true ? ' (GPU)'
            : (codecAktif.gpu === false ? ' (CPU)' : '');

        return ' · ' + codecAktif.label + encoder;
    }

    function tampilkanPanel(tampil) {
        if (panel) panel.style.display = tampil ? '' : 'none';
    }

    // ------------------------------------------------------- jalur darurat

    function tautanSidebarMenuBiasa() {
        var semua = document.querySelectorAll('a.link');
        for (var i = 0; i < semua.length; i++) {
            if (semua[i].getAttribute('href') === (menuDarurat ? menuDarurat.uri : URI_MENU_BIASA)) return semua[i];
        }
        return null;
    }

    /**
     * Potongan HTML "lanjutkan di menu biasa", atau '' kalau pengguna ini tidak
     * punya menu itu. Dipasang di pesan kamera gagal/tidak didukung supaya
     * packer tidak berhenti bekerja hanya karena kamera PC-nya bermasalah --
     * packing lewat menu biasa tersimpan ke tabel yang sama, cuma tanpa video.
     */
    function htmlJalurDarurat() {
        // Rekam ulang bukan packing: tidak ada "lanjutkan di menu biasa".
        if (jenisRekaman === 'F') return '';
        if (!tautanSidebarMenuBiasa()) return '';

        return '<br><a href="#" class="pvp-menu-biasa" style="font-weight:700">' +
            '&raquo; ' + (menuDarurat ? menuDarurat.label : 'Lanjutkan packing di menu Scan Resi Packer (tanpa video)') + '</a>';
    }

    function pasangKlikJalurDarurat() {
        var tautan = el.info ? el.info.querySelector('.pvp-menu-biasa') : null;
        if (!tautan) return;

        tautan.addEventListener('click', function (e) {
            e.preventDefault();
            var sidebar = tautanSidebarMenuBiasa();
            // Klik tautan sidebar aslinya supaya jalur navigasi SPA (plugins.js)
            // dan breadcrumb-nya sama persis dengan klik manual.
            if (sidebar) sidebar.click();
        });
    }

    // --------------------------------------------------------------- kamera

    function isiDaftarKamera() {
        if (!navigator.mediaDevices.enumerateDevices) return;

        navigator.mediaDevices.enumerateDevices().then(function (devices) {
            var tersimpan = '';
            try { tersimpan = window.localStorage.getItem(KUNCI_KAMERA) || ''; } catch (e) {}

            var kamera = devices.filter(function (d) { return d.kind === 'videoinput'; });
            el.kamera.innerHTML = '';

            kamera.forEach(function (d, i) {
                var opt = document.createElement('option');
                opt.value = d.deviceId;
                opt.textContent = d.label || ('Kamera ' + (i + 1));
                if (d.deviceId === tersimpan) opt.selected = true;
                el.kamera.appendChild(opt);
            });

            el.kamera.style.display = kamera.length > 1 ? '' : 'none';
        }).catch(function () { /* daftar kamera bukan hal kritis */ });
    }

    /**
     * Constraint video keras: `min` + `ideal` 1080p. `min` adalah constraint
     * sungguhan -- getUserMedia menolak (OverconstrainedError) kalau webcam
     * tidak sanggup, jadi ini dicoba dulu supaya webcam yang sebenarnya mampu
     * 1080p tidak diam-diam diberi mode lebih rendah oleh browser.
     */
    function constraintKeras(deviceId) {
        var video = {
            // `max` = kamera 2K/4K tidak boleh merekam di atas 1080p.
            width:     { min: LEBAR_IDEAL,  ideal: LEBAR_IDEAL,  max: LEBAR_IDEAL },
            height:    { min: TINGGI_IDEAL, ideal: TINGGI_IDEAL, max: TINGGI_IDEAL },
            // `max` = batas keras (fps tidak boleh lewat FPS_IDEAL, walau kamera
            // aslinya 30 fps), `ideal` = pilih mode terdekat di bawahnya.
            frameRate: { ideal: FPS_IDEAL, max: FPS_IDEAL }
        };
        if (deviceId) video.deviceId = { ideal: deviceId };
        return video;
    }

    /**
     * Constraint lunak: cuma `ideal`, selalu berhasil (browser memberi mode
     * terdekat yang disanggupi webcam). Jalur cadangan untuk webcam di bawah
     * 1080p -- lihat tampilkanResolusi() untuk tanda oranye kalau ini yang
     * terpakai.
     */
    function constraintLunak(deviceId) {
        var video = {
            width:     { ideal: LEBAR_IDEAL,  max: LEBAR_IDEAL },
            height:    { ideal: TINGGI_IDEAL, max: TINGGI_IDEAL },
            frameRate: { ideal: FPS_IDEAL, max: FPS_IDEAL }
        };
        if (deviceId) video.deviceId = { ideal: deviceId };
        return video;
    }

    function bukaKamera() {
        if (stream) {
            statusKamera = 'siap';
            return Promise.resolve(stream);
        }

        statusKamera = 'membuka';

        var pilihan = '';
        try { pilihan = window.localStorage.getItem(KUNCI_KAMERA) || ''; } catch (e) {}

        function pakaiStream(s) {
            // Pembukaan lama yang baru selesai setelah percobaan baru berhasil: buang.
            if (stream && stream !== s) {
                s.getTracks().forEach(function (t) { t.stop(); });
                return stream;
            }
            stream = s;
            hitungFrame.terakhir = Date.now();
            statusKamera = 'siap';
            el.video.srcObject = s;
            // Kamera lepas/mati (kabel USB, driver, Chrome mencabut izin) tidak
            // menghentikan MediaRecorder dengan error: rekaman berhenti diam-diam.
            // 'ended' tidak terpicu oleh track.stop() dari tutupKamera().
            s.getVideoTracks().forEach(function (t) {
                t.addEventListener('ended', function () {
                    if (stream !== s) return;
                    var merekam = sedangMerekam();
                    laporKejadian('kamera_ended', merekam ? 'saat merekam' : 'tidak merekam');
                    if (merekam) {
                        rekamanMatiTakTerduga('kamera terputus');
                        // Resinya tetap wajib direkam: pantauKamera() menyambung lagi begitu kamera kembali.
                        var masih = wajib;
                        hentikan();
                        wajib = masih;
                    }
                    tutupKamera(); // scan berikutnya membuka kamera lagi
                });
            });
            mulaiHitungFrame();
            setStatus('Kamera siap', '#5cb85c');
            tampilkanResolusi();
            // Dibaca ulang setelah frame pertama masuk: getSettings() bisa
            // masih kosong tepat setelah getUserMedia selesai.
            el.video.addEventListener('loadedmetadata', tampilkanResolusi, { once: true });
            isiDaftarKamera();
            // Codec ditentukan begitu kamera hidup, bukan menunggu scan
            // pertama, supaya panel sudah menampilkan GPU/CPU sejak awal.
            pilihCodecTerbaik().then(tampilkanResolusi);
            return s;
        }

        function gagalTotal(err) {
            statusKamera = 'gagal';
            setStatus('Kamera gagal: ' + (err.name || err.message), '#d9534f');
            // Halaman yang menyetel menuDarurat (Scan Retur Webcam, Tahap 1) belum menolak scan apa pun:
            // kamera hanya diuji. Pesan "DITOLAK" tetap khusus halaman packing.
            setInfo(menuDarurat
                ? '<span style="color:#d9534f">Kamera belum hidup. Izinkan akses kamera di browser, lalu buka ulang menu ini. ' +
                  'Scan Terima/Buka Retur tetap bisa dipakai.</span>' + htmlJalurDarurat()
                : '<span style="color:#d9534f">Scan resi baru DITOLAK sampai kamera hidup. ' +
                  'Izinkan akses kamera di browser, lalu buka ulang menu ini.</span>' +
                  htmlJalurDarurat());
            pasangKlikJalurDarurat();
            throw err;
        }

        // Sengaja tanpa audio: bukti packing cukup gambarnya, dan tanpa track
        // suara rekaman lebih ringan (tidak ada encode Opus, tidak minta izin
        // mikrofon). Sisi server (ffmpeg -an) mengasumsikan hal yang sama.
        return navigator.mediaDevices.getUserMedia({ video: constraintKeras(pilihan), audio: false })
            .then(pakaiStream)
            .catch(function (errKeras) {
                // Constraint keras ditolak -- kemungkinan besar webcam-nya
                // memang tidak sanggup 1080p. Coba lagi dengan constraint
                // lunak sebelum menyerah, supaya PC itu tetap bisa packing
                // (videonya di bawah 1080p, bukan gagal total).
                return navigator.mediaDevices.getUserMedia({ video: constraintLunak(pilihan), audio: false })
                    .then(pakaiStream)
                    .catch(gagalTotal);
            });
    }

    function tutupKamera() {
        if (!stream) return;
        stream.getTracks().forEach(function (t) { t.stop(); });
        stream = null;
        statusKamera = 'belum';
        if (el.video) el.video.srcObject = null;
        tampilkanResolusi();
    }

    // -------------------------------------------------------------- unggah


    // ------------------------------------------------------ penyangga disk

    function bukaPenyangga() {
        try {
            if (!PENYANGGA_DISK || !window.indexedDB) return Promise.resolve(null);
            if (navigator.storage) {
                if (navigator.storage.persist) navigator.storage.persist();
                if (navigator.storage.estimate) {
                    navigator.storage.estimate().then(function (e) {
                        if (e && e.quota) {
                            maksByteDisk = Math.max(0, Math.min(MAKS_BYTE_DISK_BAWAAN, Math.floor((e.quota - (e.usage || 0)) * 0.5)));
                        }
                    }, function () {});
                }
            }
        } catch (e) { return Promise.resolve(null); }

        return new Promise(function (resolve) {
            try {
                var rq = indexedDB.open(NAMA_DB_PENYANGGA, 1);
                rq.onupgradeneeded = function () { rq.result.createObjectStore(NAMA_STORE_PENYANGGA, { keyPath: 'id' }); };
                rq.onsuccess = function () {
                    var db = rq.result;
                    db.onversionchange = function () { db.close(); dbPenyangga = null; };
                    resolve(db);
                };
                rq.onerror = rq.onblocked = function () { resolve(null); };
            } catch (e) { resolve(null); }
        });
    }

    function idPotongan(item) { return item.kode + ':' + item.seq; }

    /** Tulis potongan ke disk. item.simpan = Promise<boolean>; item.disk = berhasil. */
    function simpanKePenyangga(item) {
        if (!dbPenyangga) { item.simpan = Promise.resolve(false); return; }

        item.simpan = new Promise(function (resolve) {
            try {
                var tx = dbPenyangga.transaction(NAMA_STORE_PENYANGGA, 'readwrite');
                tx.objectStore(NAMA_STORE_PENYANGGA).put({
                    id: idPotongan(item), kode: item.kode, seq: item.seq, noresi: item.noresi,
                    jenis: item.jenis || '', mime: item.mime || '', terakhir: item.terakhir,
                    durasi: item.durasi, ts: item.ts, blob: item.blob
                });
                tx.oncomplete = function () { resolve(true); };
                tx.onerror = tx.onabort = function () { resolve(false); };
            } catch (e) { resolve(false); }
        }).then(function (ok) {
            item.disk = ok;
            // Sudah aman di disk: kalau memori terisi melebihi batas, lepas blob-nya
            // (dibaca lagi dari disk saat giliran kirim).
            if (ok && !item.kirim && item.blob && byteMemori > MAKS_BYTE_MEMORI) {
                item.blob = null;
                if (item.dalamMemori) { byteMemori -= item.ukuran; item.dalamMemori = false; }
            }
            return ok;
        });
    }

    function hapusDariPenyangga(item) {
        if (!dbPenyangga || !item.simpan) return;
        item.simpan.then(function (ok) {
            if (!ok || !dbPenyangga) return;
            try {
                dbPenyangga.transaction(NAMA_STORE_PENYANGGA, 'readwrite').objectStore(NAMA_STORE_PENYANGGA).delete(idPotongan(item));
            } catch (e) { /* sisa dibersihkan oleh pemulihan berumur */ }
        });
    }

    /** Potongan tidak perlu dikirim lagi (diakui server, ditolak, atau sesinya rusak). Aman dipanggil berulang. */
    function selesaiItem(item) {
        if (item.beres) return;
        item.beres = true;
        delete dikenal[idPotongan(item)];
        byteAntrian -= item.ukuran;
        if (item.dalamMemori) { byteMemori -= item.ukuran; item.dalamMemori = false; }
        item.blob = null;
        hapusDariPenyangga(item);
    }

    /** Pastikan blob potongan ada di memori (baca dari disk bila sudah dilepas). */
    function muatBlob(item) {
        if (item.blob) return Promise.resolve(item.blob);

        return new Promise(function (resolve) {
            try {
                var rq = dbPenyangga.transaction(NAMA_STORE_PENYANGGA, 'readonly').objectStore(NAMA_STORE_PENYANGGA).get(idPotongan(item));
                rq.onsuccess = function () {
                    var b = rq.result && rq.result.blob ? rq.result.blob : null;
                    if (b) { item.blob = b; item.dalamMemori = true; byteMemori += item.ukuran; }
                    resolve(b);
                };
                rq.onerror = function () { resolve(null); };
            } catch (e) { resolve(null); }
        });
    }

    /**
     * Potongan gagal terkirim setelah semua percobaan. Kalau sudah aman di disk dan belum terlalu tua,
     * TAHAN dan coba lagi nanti (rekaman jalan terus) alih-alih menandai video terpotong.
     * @return boolean true bila ditahan
     */
    function tahanPotongan(item, alasan, g) {
        if (!item.disk || Date.now() - item.ts > MAKS_UMUR_TAHAN_MS) return false;

        item.tahan = (item.tahan || 0) + 1;

        if (item.tahan === 1) {
            laporKejadian('potongan_ditahan', 'seq=' + item.seq + ' ' + alasan, item.noresi);
        }

        setInfo('Koneksi bermasalah. Potongan ke-' + item.seq + ' disimpan di PC dan dikirim ulang otomatis.');

        // Lepas memori selama menunggu; dibaca lagi dari disk saat dicoba.
        if (item.blob) {
            item.blob = null;
            if (item.dalamMemori) { byteMemori -= item.ukuran; item.dalamMemori = false; }
        }
        item.kirim = false;

        selesaiUnggah(g);

        window.setTimeout(function () {
            if (item.beres) return;
            if (sesiRusak[item.kode]) { selesaiItem(item); return; }
            antrian.unshift(item);
            prosesAntrian();
        }, JEDA_TAHAN_MS[Math.min(item.tahan - 1, JEDA_TAHAN_MS.length - 1)]);

        return true;
    }

    /**
     * Saat halaman dimuat: kirim sisa penyangga milik sesi yang terputus (tab mati, listrik padam).
     * Potongan yang lebih tua dari MAKS_UMUR_PENYANGGA_MS dibuang; yang sangat baru dilewati
     * (bisa milik tab lain yang masih hidup; duplikat pun aman karena server idempoten).
     */
    var pesanPulih = '';

    function bangunkanPulih() {
        if (!uploadUrl || !antrian.length) return;
        if (pesanPulih) { laporKejadian('penyangga_dipulihkan', pesanPulih, ''); pesanPulih = ''; }
        prosesAntrian();
    }

    function pulihkanSisaPenyangga() {
        if (!dbPenyangga) return;

        var sisa = [];
        var rq;
        try {
            rq = dbPenyangga.transaction(NAMA_STORE_PENYANGGA, 'readonly').objectStore(NAMA_STORE_PENYANGGA).openCursor();
        } catch (e) { return; }

        rq.onsuccess = function () {
            var c = rq.result;
            if (c) { sisa.push(c.value); c.continue(); return; }

            var sekarang = Date.now(), n = 0;
            sisa.sort(function (a, b) { return a.kode < b.kode ? -1 : a.kode > b.kode ? 1 : a.seq - b.seq; });

            sisa.forEach(function (r) {
                var item = {
                    blob: r.blob, terakhir: !!r.terakhir, kode: r.kode, noresi: r.noresi, jenis: r.jenis || '',
                    mime: r.mime || '', seq: r.seq, durasi: r.durasi, ts: r.ts || 0, ukuran: r.blob ? r.blob.size : 0,
                    pulih: true, disk: true, simpan: Promise.resolve(true)
                };

                if (!r.blob || !item.ts || sekarang - item.ts > MAKS_UMUR_PENYANGGA_MS) {
                    hapusDariPenyangga(item);
                    return;
                }
                if (sekarang - item.ts < UMUR_PULIH_MIN_MS || dikenal[idPotongan(item)]) return;

                dikenal[idPotongan(item)] = true;

                byteAntrian += item.ukuran;
                antrian.push(item);
                n++;
            });

            if (n) {
                // uploadUrl baru diketahui saat sinkron() pertama; log dan kirim menunggu sampai itu.
                pesanPulih = 'potongan=' + n + ' kb=' + Math.round(byteAntrian / 1024);
                bangunkanPulih();
            }
        };
    }

    // ------------------------------------------------------ kotak hitam
    // Selama merekam, denyut tiap 2 detik ditulis ke localStorage. Rekaman yang berakhir wajar
    // menghapus catatannya; catatan yang tertinggal = browser/tab/PC mati tanpa sempat melapor
    // (GB-07, 25 Des 2026 14:06: diam total 110 detik, lalu halaman dimuat ulang), dan dilaporkan
    // saat halaman dibuka lagi. Denyut yang sama mendeteksi tab beku dan recorder macet.
    var AWALAN_HIDUP     = 'pv_hidup:';
    var JEDA_DENYUT_MS   = 2000;
    var DENYUT_BASI_MS   = 15000;              // lebih muda dari ini bisa milik tab lain yang masih hidup
    var BATAS_BEKU_MS    = 10000;
    var UMUR_CATATAN_MS  = 24 * 3600 * 1000;
    var BATAS_PERINGATAN_PUTUS_MS = 30 * 60 * 1000;
    var KUNCI_TAB        = 'pv_tab';
    var tabSebelumnya    = '';                 // id halaman sebelumnya di tab yang SAMA (sessionStorage)
    var halamanIni       = acak(8);
    var denyut           = null;               // catatan rekaman yang sedang berjalan
    var timerDenyut      = null;

    try {
        tabSebelumnya = window.sessionStorage.getItem(KUNCI_TAB) || '';
        window.sessionStorage.setItem(KUNCI_TAB, halamanIni);
    } catch (e) { /* tanpa sessionStorage: semua dianggap tab baru */ }

    function tulisDenyut() {
        try { window.localStorage.setItem(AWALAN_HIDUP + denyut.kode, JSON.stringify(denyut)); } catch (e) {}
    }

    function mulaiDenyut(s) {
        akhiriDenyut();
        if (!uploadUrl) return;

        var kini = Date.now();
        denyut = {
            kode: s.kode, noresi: s.noresi, mulai: s.mulai, t: kini, chunk: 0, seq: 0,
            tab: halamanIni, pergi: false, tersembunyi: !!document.hidden,
            jenis: s.jenis || '', fps: -1, fpsMin: -1, beku: 0, ram: -1, antre: 0,
            url: uploadUrl.replace(/upload-video-packing.*$/, 'catat-kejadian-video')
        };
        var macetDilaporkan = false;
        var frameLalu = hitungFrame.total;
        tulisDenyut();

        timerDenyut = window.setInterval(function () {
            if (!denyut) return;
            var sekarang = Date.now(), jeda = sekarang - denyut.t;
            var sejakChunk = sekarang - (denyut.chunk || denyut.mulai);

            if (jeda > BATAS_BEKU_MS) {
                // Timer tidak jalan selama itu: halaman/PC sempat beku lalu hidup lagi.
                laporKejadian('tab_beku', 'lama=' + Math.round(jeda / 1000) + 's tersembunyi=' +
                    (document.hidden ? 'ya' : 'tidak'), denyut.noresi);
            } else if (!macetDilaporkan && sejakChunk > BATAS_BEKU_MS && sedangMerekam()) {
                macetDilaporkan = true;
                var trek = stream && stream.getVideoTracks()[0];
                laporKejadian('rekaman_macet', 'tanpa_potongan=' + Math.round(sejakChunk / 1000) + 's seq=' + denyut.seq +
                    ' trek=' + (trek ? trek.readyState + (trek.muted ? ',muted' : '') : '-') +
                    ' fps=' + hitungFrame.fps, denyut.noresi);
            }

            // Keadaan terakhir sebelum halaman mati, ikut dilaporkan periksaSesiMati().
            // fps dihitung dari jumlah frame: hitungFrame.fps tidak berubah saat kamera beku.
            if (hitungFrame.aktif && jeda > 0 && jeda <= BATAS_BEKU_MS && !document.hidden) {
                denyut.fps = Math.round((hitungFrame.total - frameLalu) * 1000 / jeda);
                if (denyut.fpsMin < 0 || denyut.fps < denyut.fpsMin) denyut.fpsMin = denyut.fps;
                if (hitungFrame.total === frameLalu) denyut.beku++;
            }
            frameLalu = hitungFrame.total;
            var memori = window.performance.memory;
            denyut.ram = memori ? Math.round(memori.usedJSHeapSize / 1048576) : -1;
            denyut.antre = antrian.length;

            denyut.t = sekarang;
            denyut.tersembunyi = !!document.hidden;
            tulisDenyut();
        }, JEDA_DENYUT_MS);
    }

    function catatChunkDenyut() {
        if (!denyut) return;
        denyut.chunk = Date.now();
        denyut.seq++;
    }

    /** Rekaman berakhir wajar: catatannya dihapus. Saat halaman sedang pergi dibiarkan. */
    function akhiriDenyut(kode) {
        if (!denyut || (kode && denyut.kode !== kode) || denyut.pergi) return;
        window.clearInterval(timerDenyut);
        try { window.localStorage.removeItem(AWALAN_HIDUP + denyut.kode); } catch (e) {}
        denyut = null;
    }

    /** Potongan satu sesi yang masih tertahan di penyangga PC ini; -1 = tidak bisa dipastikan. */
    function hitungSisaPenyangga(kode, selesai) {
        if (!dbPenyangga) { selesai(-1); return; }
        try {
            var n = 0;
            var rq = dbPenyangga.transaction(NAMA_STORE_PENYANGGA, 'readonly').objectStore(NAMA_STORE_PENYANGGA).openCursor();
            rq.onsuccess = function () {
                var c = rq.result;
                if (!c) { selesai(n); return; }
                if (c.value.kode === kode) n++;
                c.continue();
            };
            rq.onerror = function () { selesai(-1); };
        } catch (e) { selesai(-1); }
    }

    var sedangDiperiksa = {};

    function periksaSesiMati() {
        var kunci = [];
        try {
            for (var i = 0; i < window.localStorage.length; i++) {
                var k = window.localStorage.key(i);
                if (k && k.indexOf(AWALAN_HIDUP) === 0) kunci.push(k);
            }
        } catch (e) { return; }

        kunci.forEach(function (k) {
            try {
                var c = JSON.parse(window.localStorage.getItem(k));
                var sekarang = Date.now();
                if (!c || !c.t || sekarang - c.t > UMUR_CATATAN_MS) { window.localStorage.removeItem(k); return; }
                if ((denyut && c.kode === denyut.kode) || sekarang - c.t < DENYUT_BASI_MS || sedangDiperiksa[k]) return;
                sedangDiperiksa[k] = true;
                hitungSisaPenyangga(c.kode, function (sisa) {
                    sedangDiperiksa[k] = false;
                    laporSesiMati(k, c, sisa);
                });
            } catch (e) { /* catatan rusak tidak boleh mengganggu rekaman */ }
        });
    }

    function laporSesiMati(k, c, sisa) {
        try {
            var sekarang = Date.now();
            var nav = window.performance.getEntriesByType ? window.performance.getEntriesByType('navigation')[0] : null;
            var jenis = c.pergi ? 'sesi_tertutup_tanpa_lapor'
                : document.wasDiscarded ? 'sesi_mati_dibuang'
                : (tabSebelumnya && tabSebelumnya === c.tab) ? 'sesi_mati_tab'
                : 'sesi_mati_browser';
            var chrome = /Chrom(?:e|ium)\/(\d+)/.exec(navigator.userAgent || '');
            var angka = function (v) { return (typeof v === 'number' && v >= 0) ? v : '-'; };

            var fd = new FormData();
            fd.append('jenis', jenis);
            fd.append('noresi', c.noresi);
            fd.append('durasi', Math.round((c.t - c.mulai) / 1000));
            // Server memotong detail di 200 karakter: sesi= dan sisa= dipakai server, taruh di depan.
            fd.append('detail', 'sesi=' + c.kode + ' sisa=' + angka(sisa) +
                ' diam=' + Math.round((sekarang - c.t) / 1000) + 's chunk_akhir=' +
                (c.chunk ? Math.round((c.chunk - c.mulai) / 1000) + 's' : '-') + ' seq=' + c.seq +
                ' muat=' + (nav ? nav.type : '-') + ' tersembunyi=' + (c.tersembunyi ? 'ya' : 'tidak') +
                ' fps=' + angka(c.fps) + ' fps_min=' + angka(c.fpsMin) + ' beku=' + angka(c.beku) +
                ' ram=' + angka(c.ram) + 'MB antre=' + angka(c.antre) + ' chrome=' + (chrome ? chrome[1] : '-'));
            // Dihapus hanya kalau browser menerima antrean kirimnya.
            if (!navigator.sendBeacon || !navigator.sendBeacon(c.url, fd)) return;
            window.localStorage.removeItem(k);

            // Beri tahu packer supaya bagian yang tidak terekam bisa ditunjukkan ulang. Hanya rekaman
            // packing yang baru saja putus; catatan lama cukup masuk log.
            if (c.jenis === '' && sekarang - c.t < BATAS_PERINGATAN_PUTUS_MS) {
                var sama = !!(sesi && sesi.noresi === c.noresi);
                var lanjut = sama || resiMenyiapkan === c.noresi;
                var detik = Math.max(1, Math.round(((sama ? sesi.mulai : sekarang) - (c.chunk || c.t)) / 1000));
                kabari({ jenis: 'sempat_putus', noresi: c.noresi, detik: detik, lanjut: lanjut });
            }
        } catch (e) { /* catatan rusak tidak boleh mengganggu rekaman */ }
    }

    // ------------------------------------------------------ versi JS

    function bacaVersiJsKlien() {
        try {
            var tag = document.querySelector('script[src*="packer_video.js"]');
            var m = tag && /[?&]v=([^&]+)/.exec(tag.getAttribute('src') || '');
            versiJsKlien = m ? m[1] : '';
        } catch (e) { versiJsKlien = ''; }
    }

    /** Dipanggil dengan isi `data` balasan server. */
    function periksaVersiJs(d) {
        var v = d && d.js_versi ? String(d.js_versi) : '';
        if (!v || !versiJsKlien || v === versiJsKlien || v === versiJsBaru) return;

        versiJsBaru = v;
        laporKejadian('versi_js_berbeda', 'klien=' + versiJsKlien + ' server=' + v, '');
        setInfo('Pembaruan program tersedia. Halaman dimuat ulang otomatis begitu tidak sedang merekam.');
    }

    function pantauVersiJs() {
        window.setInterval(function () {
            var sibuk = sedangMerekam() || !!sesi || !!resiMenyiapkan || jumlahAktif > 0 || antrian.length > 0;

            if (sibuk) { terakhirAktif = Date.now(); return; }
            if (!versiJsBaru || Date.now() - terakhirAktif < IDLE_UNTUK_MUAT_ULANG_MS) return;

            // Jangan membuang ketikan resi yang belum di-scan.
            var kolom = document.getElementById('noresi');
            if (kolom && kolom.value) return;

            // Satu muat ulang per versi: kalau cache menahan JS lama, jangan berulang tanpa henti.
            try {
                if (window.sessionStorage.getItem('pv_muat_ulang') === versiJsBaru) return;
                window.sessionStorage.setItem('pv_muat_ulang', versiJsBaru);
            } catch (e) { /* tanpa sessionStorage: tetap muat ulang sekali per halaman */ }

            laporKejadian('muat_ulang_versi', 'ke=' + versiJsBaru, '');
            window.location.reload();
        }, JEDA_CEK_VERSI_MS);
    }

    /**
     * Sesi dioper sebagai argumen, bukan dibaca dari variabel modul: potongan
     * terakhir baru sampai ke sini setelah recorder.stop(), saat sesi yang aktif
     * bisa jadi sudah diganti rekaman resi berikutnya (atau sudah dikosongkan).
     */
    function antreChunk(sesiRef, blob, terakhir) {
        if (!sesiRef) return;

        // Antrean yang terus menumpuk berarti unggahan tidak mengejar laju
        // rekaman -- server lambat, atau halaman sempat membeku lama sehingga
        // event potongan menggunung. Dibiarkan, potongan menumpuk di memori
        // tanpa batas. Lebih baik rekamannya dihentikan di sini: berkas yang
        // sudah naik tetap utuh dan bisa diputar.
        var ukuran = blob && blob.size ? blob.size : 0;
        var batas  = dbPenyangga ? Math.max(maksByteDisk, MAKS_BYTE_MEMORI) : MAKS_BYTE_MEMORI;

        if (byteAntrian + ukuran > batas) {
            // Dibedakan di log: "diam" besar = unggahan macet (tidak ada potongan
            // yang lolos); kecil = unggahan jalan tapi lebih lambat dari rekaman.
            laporKejadian('antrean_penuh',
                'antrean=' + antrian.length + ' byte=' + Math.round(byteAntrian / 1048576) + 'MB/' + Math.round(batas / 1048576) +
                'MB disk=' + (dbPenyangga ? 'ya' : 'tidak') +
                ' aktif=' + jumlahAktif + ' diam=' + (jumlahAktif ? diamTerlama() + 'dtk' : 'tidak_unggah') +
                ' rata=' + (statUnggah.n ? Math.round(statUnggah.ms / statUnggah.n) + 'ms' : '-'),
                sesiRef.noresi);

            tandaiRusak(sesiRef.kode, sesiRef.noresi, sesiRef.seq,
                'antrean unggah menumpuk');

            // Ditunda satu putaran supaya stop() tidak dipanggil dari dalam
            // penanganan event ondataavailable milik recorder yang sama.
            window.setTimeout(hentikan, 0);
            return;
        }

        var butir = {
            blob: blob,
            terakhir: !!terakhir,
            kode: sesiRef.kode,
            noresi: sesiRef.noresi,
            jenis: sesiRef.jenis,
            mime: sesiRef.mime,
            seq: sesiRef.seq++,
            durasi: Math.round((Date.now() - sesiRef.mulai) / 1000),
            ukuran: ukuran,
            ts: Date.now(),
            dalamMemori: true
        };
        byteAntrian += ukuran;
        byteMemori  += ukuran;
        dikenal[idPotongan(butir)] = true;
        simpanKePenyangga(butir);
        antrian.push(butir);

        if (antrian.length > antreanMaks) antreanMaks = antrian.length;

        if (terakhir) {
            penutup[sesiRef.kode] = { noresi: sesiRef.noresi, durasi: butir.durasi };
        }

        prosesAntrian();
    }

    /**
     * Ambil potongan dari antrean sampai ada MAKS_PARALEL unggahan berjalan.
     * Potongan dimulai menurut urutan, tapi boleh SELESAI tidak berurutan: server
     * menyambung menurut seq (menyimpan yang datang lebih awal, membuang duplikat).
     * Aliran tambahan hanya jalan kalau ada antrean, jadi di jalur sehat tetap
     * satu aliran.
     */
    function prosesAntrian() {
        while (jumlahAktif < paralel && antrian.length && uploadUrl) {
            var item = antrian.shift();

            // Begitu satu potongan hilang, sisa potongan sesi itu tidak ikut
            // dikirim: videonya sudah pasti tidak lengkap, jadi lebih baik berhenti
            // di titik itu dan barisnya tetap MEREKAM supaya CS melihat tanda
            // "rekaman terputus".
            if (sesiRusak[item.kode]) {
                selesaiItem(item);
                continue;
            }

            var g = ++idUnggah;
            // Aliran utama (tidak ada unggahan lain berjalan) minta izin giliran ke
            // server; aliran tambahan tidak, supaya slot server tidak terkuras oleh
            // PC yang sedang tertinggal.
            aktif[g] = { item: item, ctrl: null, progres: Date.now(), utama: jumlahAktif === 0 };
            jumlahAktif++;
            item.kirim = true;

            // Blob mungkin sudah dilepas dari memori (ada di disk): baca dulu.
            if (item.blob) {
                kirimPotongan(item, 1, g);
            } else {
                mulaiDariDisk(item, g);
            }
        }
    }

    function mulaiDariDisk(item, g) {
        muatBlob(item).then(function (b) {
            if (!aktif[g]) return;
            if (!b) {
                // Hilang dari disk (dibersihkan browser): tidak ada yang bisa dikirim.
                tandaiRusak(item.kode, item.noresi, item.seq, 'potongan hilang dari penyangga disk');
                selesaiItem(item);
                selesaiUnggah(g);
                return;
            }
            kirimPotongan(item, 1, g);
        });
    }

    /** Unggahan g selesai (berhasil atau menyerah): lepas tempatnya dan ambil berikutnya. */
    function selesaiUnggah(g) {
        if (aktif[g]) {
            delete aktif[g];
            jumlahAktif--;
        }
        prosesAntrian();
    }

    function tandaiProgres(g) {
        if (aktif[g]) aktif[g].progres = Date.now();
    }

    /** Detik sejak tahap terakhir berganti di unggahan yang paling lama diam. */
    function diamTerlama() {
        var terlama = 0;
        Object.keys(aktif).forEach(function (id) {
            var d = Math.round((Date.now() - aktif[id].progres) / 1000);
            if (d > terlama) terlama = d;
        });
        return terlama;
    }

    /**
     * fetch + baca JSON dengan batas waktu yang MENCAKUP pembacaan isi jawaban.
     * ref (opsional) menampung AbortController supaya watchdog bisa membatalkan.
     */
    function fetchJsonBatas(url, opsi, batasMs, ref) {
        var ctrl  = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        var timer = null;
        var habis = false;

        if (ctrl) {
            opsi.signal = ctrl.signal;
            if (ref) ref.ctrl = ctrl;
            timer = window.setTimeout(function () { habis = true; ctrl.abort(); }, batasMs);
        }

        function bersih() { if (timer) window.clearTimeout(timer); }

        return fetch(url, opsi)
            .then(function (r) { return r.json(); })
            .then(function (res) { bersih(); return res; }, function (e) {
                bersih();
                throw habis ? new Error('waktu habis (' + Math.round(batasMs / 1000) + ' detik)') : e;
            });
    }

    /**
     * Watchdog: unggahan yang berhenti berganti tahap selama BATAS_MACET_MS
     * dianggap macet. Unggahannya dibatalkan (callback lamanya diabaikan karena
     * nomornya dihapus dari `aktif`) dan potongannya dikirim ulang dari awal,
     * di depan antrean menurut urutan seq. Aman karena server menolak duplikat.
     */
    function pantauUnggahMacet() {
        window.setInterval(function () {
            var macet = [];

            Object.keys(aktif).forEach(function (id) {
                var a = aktif[id];
                if (Date.now() - a.progres >= BATAS_MACET_MS) macet.push({ id: id, a: a });
            });

            if (!macet.length) return;

            // seq terbesar dimasukkan dulu ke depan antrean, supaya yang terkecil
            // berada paling depan.
            macet.sort(function (x, y) { return y.a.item.seq - x.a.item.seq; });

            macet.forEach(function (m) {
                try { if (m.a.ctrl) m.a.ctrl.abort(); } catch (e) { /* sudah selesai */ }

                laporKejadian('antrean_macet_dipulihkan',
                    'seq=' + m.a.item.seq + ' diam=' + Math.round((Date.now() - m.a.progres) / 1000) +
                    'dtk antrean=' + antrian.length, m.a.item.noresi);

                delete aktif[m.id];
                jumlahAktif--;
                antrian.unshift(m.a.item);
            });

            prosesAntrian();
        }, JEDA_PANTAU_UNGGAH_MS);
    }

    function tandaiRusak(kode, noresi, seq, alasan) {
        // Satu sesi bisa ditandai rusak berkali-kali: saat antrean meluap,
        // setiap potongan yang datang sesudahnya lewat sini lagi. Menulis ulang
        // teks panel tidak apa-apa, tapi halaman hanya boleh dikabari sekali --
        // kalau tidak, packer dihujani popup dan suara yang sama puluhan kali
        // untuk satu kejadian.
        var pertamaKali = !sesiRusak[kode];

        sesiRusak[kode] = true;
        delete penutup[kode];
        setStatus('Video terpotong', '#d9534f');
        setInfo('<span style="color:#d9534f">Potongan ke-' + seq +
            ' gagal terkirim (' + alasan + '). Rekaman resi ' + noresi +
            ' tersimpan sebagian.</span>');

        if (pertamaKali) {
            laporKejadian('potongan_gagal', 'seq=' + seq + ' ' + alasan);
            kabari({ jenis: 'rusak', noresi: noresi, seq: seq, alasan: alasan });
        }
    }

    /** Perbarui mode izin dari hasil satu unggahan (ms, atau lambat=true bila gagal/ulang). */
    function catatKecepatanUnggah(ms, lambat) {
        if (!PAKAI_IZIN_ADAPTIF) return;

        if (lambat || ms > BATAS_LAMBAT_IZIN_MS) {
            cepatBeruntun = 0;
            if (!perluIzin) {
                perluIzin = true;
                laporKejadian('izin_aktif', 'unggah ' + (lambat ? 'bermasalah' : Math.round(ms) + 'ms'));
            }
            return;
        }

        if (perluIzin && ++cepatBeruntun >= CEPAT_UNTUK_LEPAS_IZIN) {
            perluIzin = false;
            cepatBeruntun = 0;
            laporKejadian('izin_dimatikan', 'unggah cepat beruntun');
        }
    }

    /**
     * Kirim satu potongan, dengan percobaan ulang untuk gangguan sesaat
     * (jaringan putus, server sibuk). Penolakan 4xx tidak diulang karena itu
     * masalah permintaan, bukan gangguan sementara.
     */
    function kirimPotongan(item, percobaan, g) {
        if (!aktif[g]) return;

        // Aliran tambahan (unggah paralel) dan mode izin mati (lihat PAKAI_IZIN_ADAPTIF) langsung
        // kirim tanpa izin giliran.
        if (!aktif[g].utama || !perluIzin) {
            kirimPotonganLangsung(item, percobaan, '', g);
            return;
        }

        mintaIzinUnggah(function (token) {
            if (!aktif[g]) return;
            kirimPotonganLangsung(item, percobaan, token, g);
        }, Date.now(), g);
    }

    /**
     * Minta giliran unggah ke server. Memanggil cb(token) begitu diizinkan;
     * token kosong berarti kirim tanpa izin (server lama, jaringan bermasalah,
     * atau sudah menunggu terlalu lama) -- tidak pernah menahan rekaman.
     */
    function mintaIzinUnggah(cb, mulaiMs, g) {
        if (!izinUrl) { cb(''); return; }

        tandaiProgres(g);
        var ref = aktif[g] || null;

        fetchJsonBatas(izinUrl, { method: 'POST', credentials: 'same-origin' }, TIMEOUT_IZIN_MS, ref)
            .then(function (res) {
                if (!aktif[g]) return;

                var d = res && res.data;

                if (!d) { cb(''); return; }
                if (d.izin) { cb(d.token || ''); return; }
                if (Date.now() - mulaiMs > BATAS_TUNGGU_IZIN_MS) { cb(''); return; }

                window.setTimeout(function () {
                    if (!aktif[g]) return;
                    mintaIzinUnggah(cb, mulaiMs, g);
                }, d.tunggu_ms || 400);
            }, function () {
                // Izin gagal/menggantung: antrean cuma pengatur lalu lintas,
                // jadi kirim saja tanpa izin.
                if (!aktif[g]) return;
                cb('');
            });
    }

    /**
     * Ringkasan kamera + encoder untuk log server (Packer::catat_kamera_pc):
     * resolusi dan fps yang diberikan kamera, fps yang benar-benar tiba, serta
     * encoder GPU/CPU. Dikirim bersama potongan penutup supaya PC yang fps-nya
     * di bawah target bisa dijelaskan penyebabnya dari log, tanpa harus
     * mendatangi PC-nya.
     */
    function ringkasKamera() {
        var track = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
        var set   = (track && track.getSettings) ? track.getSettings() : {};
        var enc   = codecAktif && codecAktif.label
            ? codecAktif.label + (codecAktif.gpu === true ? '/GPU' : (codecAktif.gpu === false ? '/CPU' : '/?'))
            : '-';

        return [
            (set.width || 0) + 'x' + (set.height || 0),
            'kamera=' + (set.frameRate ? Math.round(set.frameRate) : 0) + 'fps',
            'terukur=' + (hitungFrame.fps ? hitungFrame.fps.toFixed(1) : 0) + 'fps',
            'enc=' + enc,
            'bitrate=' + (codecAktif && codecAktif.bitrate ? Math.round(codecAktif.bitrate / 1000000) : 0) + 'Mbps'
        ].join(' ');
    }

    // ------------------------------------------------- pemantau jogging rekaman
    //
    // Bukti pembanding kalau ada komplain "video/layar packer patah-patah".
    // Selama merekam, tiap detik dihitung fps yang BENAR-BENAR tiba dari kamera
    // (hitungFrame) dan seberapa sibuk halaman (selisih jadwal timer + Long
    // Tasks). Fps di bawah ambang >= 2 detik berturut-turut = satu "episode lag";
    // saat episode berakhir dikirim satu baris `lag_rekaman` berisi mulai di
    // detik ke berapa dari video, lamanya, fps terendah, dan dugaan penyebab.
    // Di akhir tiap rekaman dikirim `lag_ringkas` (juga untuk rekaman yang
    // sehat), jadi "tidak ada lag" pun punya catatan. Disimpan server di
    // application/logs/lag_rekaman.log. Penjelasan: docs/CATAT_LAG_REKAMAN.md.
    var RASIO_FPS_LAG   = 0.65;   // fps terukur < 65% target = jogging
    var DETIK_MULAI_LAG = 2;      // 2 detik rendah berturut-turut = episode resmi
    var DETIK_AKHIR_LAG = 2;      // 2 detik normal berturut-turut = episode selesai
    var pantauLag = null;
    var tugasMaksJendela = 0;     // Long Task terpanjang (ms) sejak jendela 1 detik terakhir
    var pengamatTugas = null;

    function pasangPengamatTugas() {
        if (pengamatTugas || typeof window.PerformanceObserver !== 'function') return;
        try {
            pengamatTugas = new window.PerformanceObserver(function (daftar) {
                daftar.getEntries().forEach(function (e) {
                    if (e.duration > tugasMaksJendela) tugasMaksJendela = e.duration;
                });
            });
            pengamatTugas.observe({ entryTypes: ['longtask'] });
        } catch (e) { pengamatTugas = null; }
    }

    function catatChunkLag() {
        if (pantauLag) pantauLag.chunkAkhir = window.performance.now();
    }

    function episodeBaru() {
        return { n: 0, rendah: 0, resmi: false, mulaiMs: 0, fpsJumlah: 0, fpsMin: 9999, drift: 0, tugas: 0,
                 gap: 0, antrean: 0, unggahMaks: 0, unggahLambat: false, tersembunyi: false, mute: false,
                 heap: 0, kameraFps: 0 };
    }

    function tentukanPenyebab(ep) {
        if (ep.tersembunyi) return 'tab_tersembunyi';
        if (ep.mute) return 'kamera_mute';
        if (ep.drift >= 300 || ep.tugas >= 200) return 'browser_pc_sibuk';
        if (ep.fpsMin < 0.5) return 'kamera_beku_tanpa_frame';
        if (ep.gap > JEDA_CHUNK_MS * 2 + 1000) return 'encoder_tidak_mengejar';
        if (ep.antrean >= 4 || ep.unggahLambat) return 'diduga_unggah_jaringan';
        return 'kamera_lambat';
    }

    function detailLag(p, ep) {
        var track = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
        var set   = (track && track.getSettings) ? track.getSettings() : {};
        var enc   = codecAktif && codecAktif.label
            ? codecAktif.label + (codecAktif.gpu === true ? '/GPU' : (codecAktif.gpu === false ? '/CPU' : '/?'))
            : '-';
        return 'penyebab=' + tentukanPenyebab(ep) +
            ' dtk_video=' + Math.max(0, Math.round((ep.mulaiMs - p.s.mulai) / 1000)) +
            ' lama=' + ep.n + 's' +
            ' fps_min=' + (ep.fpsMin === 9999 ? 0 : ep.fpsMin.toFixed(1)) +
            ' fps_rata=' + (ep.n ? (ep.fpsJumlah / ep.n).toFixed(1) : 0) +
            ' target=' + FPS_IDEAL +
            ' drift_maks=' + Math.round(ep.drift) + 'ms' +
            ' tugas_maks=' + Math.round(ep.tugas) + 'ms' +
            ' jeda_chunk_maks=' + Math.round(ep.gap) + 'ms' +
            ' antrean=' + ep.antrean +
            ' unggah_maks=' + Math.round(ep.unggahMaks) + 'ms' +
            ' ram_js=' + ep.heap + 'MB' +
            ' cpu=' + (navigator.hardwareConcurrency || 0) +
            ' enc=' + enc +
            ' kamera=' + (set.frameRate ? Math.round(set.frameRate) : 0) + 'fps ' + (set.width || 0) + 'x' + (set.height || 0);
    }

    function tutupEpisodeLag(p) {
        var ep = p.ep;
        p.ep = null;
        if (!ep || !ep.resmi) return;
        p.total.episode++;
        p.total.lagDtk += ep.n;
        laporKejadian('lag_rekaman', detailLag(p, ep), p.s.noresi);
    }

    function jendelaLag(p, kini) {
        var lama = kini - p.tJendela;
        var fps  = (hitungFrame.total - p.frameAkhir) * 1000 / lama;
        var track = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
        var set   = (track && track.getSettings) ? track.getSettings() : {};
        var rendah = fps < FPS_IDEAL * RASIO_FPS_LAG;

        p.tJendela = kini;
        p.frameAkhir = hitungFrame.total;

        p.total.detik++;
        p.total.fpsJumlah += fps;
        if (fps < p.total.fpsMin) p.total.fpsMin = fps;
        if (p.driftJendela > p.total.drift) p.total.drift = p.driftJendela;

        if (rendah) {
            if (!p.ep) { p.ep = episodeBaru(); p.ep.mulaiMs = Date.now() - lama; }
            var ep = p.ep;
            ep.n++;
            ep.rendah++;
            ep.normal = 0;
            if (ep.rendah >= DETIK_MULAI_LAG) ep.resmi = true;
            ep.fpsJumlah += fps;
            if (fps < ep.fpsMin) ep.fpsMin = fps;
            ep.drift = Math.max(ep.drift, p.driftJendela);
            ep.tugas = Math.max(ep.tugas, tugasMaksJendela);
            ep.gap = Math.max(ep.gap, kini - p.chunkAkhir);
            ep.antrean = Math.max(ep.antrean, antrian.length);
            ep.unggahMaks = Math.max(ep.unggahMaks, statUnggah.maks || 0);
            if (perluIzin && statUnggah.maks > BATAS_LAMBAT_IZIN_MS) ep.unggahLambat = true;
            if (p.tersembunyiJendela) ep.tersembunyi = true;
            if (track && track.muted) ep.mute = true;
            if (window.performance && window.performance.memory) {
                ep.heap = Math.max(ep.heap, Math.round(window.performance.memory.usedJSHeapSize / 1048576));
            }
            ep.kameraFps = set.frameRate ? Math.round(set.frameRate) : 0;
        } else if (p.ep) {
            p.ep.normal = (p.ep.normal || 0) + 1;
            p.ep.rendah = 0;
            if (p.ep.normal >= DETIK_AKHIR_LAG) tutupEpisodeLag(p);
        }

        p.driftJendela = 0;
        p.tersembunyiJendela = false;
        tugasMaksJendela = 0;
    }

    function mulaiPantauLag(s) {
        try {
            akhiriPantauLag();
            pasangPengamatTugas();

            var kini = window.performance.now();
            var p = pantauLag = {
                s: s, timer: null, tTik: kini, tJendela: kini, frameAkhir: hitungFrame.total,
                chunkAkhir: kini, driftJendela: 0, tersembunyiJendela: false, ep: null,
                total: { detik: 0, fpsJumlah: 0, fpsMin: 9999, drift: 0, episode: 0, lagDtk: 0 }
            };
            tugasMaksJendela = 0;

            p.timer = window.setInterval(function () {
                try {
                    var t = window.performance.now();
                    var drift = (t - p.tTik) - 250;
                    p.tTik = t;
                    if (drift > p.driftJendela) p.driftJendela = drift;
                    if (document.hidden) p.tersembunyiJendela = true;
                    if (t - p.tJendela >= 1000) jendelaLag(p, t);
                } catch (e) { /* pemantau tidak boleh mengganggu rekaman */ }
            }, 250);
        } catch (e) { pantauLag = null; }
    }

    function akhiriPantauLag(s) {
        var p = pantauLag;
        if (!p || (s && p.s !== s)) return;
        pantauLag = null;
        try {
            window.clearInterval(p.timer);
            tutupEpisodeLag(p);
            if (p.total.detik >= 3) {
                laporKejadian('lag_ringkas',
                    'status=' + (p.total.episode ? 'ada_lag' : 'sehat') +
                    ' episode=' + p.total.episode +
                    ' lag_dtk=' + p.total.lagDtk +
                    ' fps_rata=' + (p.total.fpsJumlah / p.total.detik).toFixed(1) +
                    ' fps_min=' + p.total.fpsMin.toFixed(1) +
                    ' target=' + FPS_IDEAL +
                    ' drift_maks=' + Math.round(p.total.drift) + 'ms', p.s.noresi);
            }
        } catch (e) { /* diabaikan */ }
    }

    // Respons scan yang lambat (server/jaringan) -- dicatat dari sisi browser,
    // karena yang dirasakan packer adalah layar yang diam menunggu.
    var BATAS_SCAN_LAMBAT_MS = 2500;
    function pasangPantauScan() {
        if (!window.jQuery) return;
        window.jQuery(document).ajaxSend(function (e, xhr, opsi) { opsi.catatT0 = window.performance.now(); })
            .ajaxComplete(function (e, xhr, opsi) {
                try {
                    if (!opsi || !opsi.catatT0 || !document.getElementById(ID_ROOT_WEBCAM)) return;
                    var url = String(opsi.url || '');
                    if (url.indexOf('packer/') === -1 || /upload|izin|catat|batalkan|update_session|update-session/.test(url)) return;
                    var ms = Math.round(window.performance.now() - opsi.catatT0);
                    if (ms >= BATAS_SCAN_LAMBAT_MS) {
                        laporKejadian('lag_scan', 'endpoint=' + url.replace(/[?#].*$/, '').slice(-60) + ' respons=' + ms + 'ms' +
                            ' merekam=' + (sedangMerekam() ? 1 : 0) + ' antrean=' + antrian.length +
                            ' unggah_maks=' + (statUnggah.maks || 0) + 'ms');
                    }
                } catch (err) { /* diabaikan */ }
            });
    }
    pasangPantauScan();

    function kirimPotonganLangsung(item, percobaan, token, g) {
        var mulaiMs = Date.now();
        tandaiProgres(g);

        var fd = new FormData();
        if (item.terakhir) fd.append('kamera', ringkasKamera());
        fd.append('slot', token || '');
        fd.append('kode_sesi', item.kode);
        fd.append('noresi', item.noresi);
        if (item.jenis) fd.append('jenis', item.jenis);
        fd.append('seq', item.seq);
        fd.append('terakhir', item.terakhir ? 1 : 0);
        fd.append('durasi', item.durasi);
        // Codec rekaman dicatat server di tblvideopacking.mime_type, supaya
        // bisa ditelusuri PC mana yang merekam dengan codec apa. Remux dan
        // konversi MP4 sendiri membaca codec langsung dari berkasnya.
        fd.append('mime', item.mime || '');
        fd.append('chunk', item.blob, item.kode + '-' + item.seq + '.webm');

        var ulang = function (alasan) {
            if (!aktif[g]) return;

            statUnggah.ulang++;
            catatKecepatanUnggah(0, true);
            paralel = Math.max(1, Math.floor(paralel / 2));
            suksesBeruntun = 0;

            // Percobaan ulang pertama tiap rekaman dicatat ke server (alasannya,
            // termasuk "waktu habis"); mencatat semuanya terlalu ramai di jalur
            // yang memang lambat.
            if (!sudahLaporUlang[item.kode]) {
                sudahLaporUlang[item.kode] = true;
                laporKejadian('unggah_ulang', 'seq=' + item.seq + ' percobaan=' + percobaan + ' ' + alasan, item.noresi);
            }

            if (percobaan >= MAKS_PERCOBAAN) {
                // Ada penyangga disk: tahan dan coba lagi nanti, jangan menandai video terpotong.
                if (tahanPotongan(item, alasan, g)) return;

                if (!item.pulih) tandaiRusak(item.kode, item.noresi, item.seq, alasan);
                selesaiItem(item);
                selesaiUnggah(g);
                return;
            }

            setInfo('Koneksi bermasalah, mengirim ulang potongan ke-' + item.seq +
                ' (' + percobaan + '/' + (MAKS_PERCOBAAN - 1) + ')...');

            tandaiProgres(g);
            window.setTimeout(function () {
                if (!aktif[g]) return;
                kirimPotongan(item, percobaan + 1, g);
            }, JEDA_ULANG_MS * percobaan);
        };

        var ref = aktif[g] || null;

        fetchJsonBatas(uploadUrl, { method: 'POST', body: fd, credentials: 'same-origin' }, TIMEOUT_UNGGAH_MS, ref)
            .then(function (res) {
                if (!aktif[g]) return;

                var kode = res && res.code ? res.code : 0;

                if (kode >= 500 || !kode) {
                    ulang('server: ' + ((res && res.message) || 'tidak ada jawaban'));
                    return;
                }

                if (kode >= 400) {
                    if (item.pulih) {
                        laporKejadian('penyangga_ditolak', 'seq=' + item.seq + ' ' + ((res && res.message) || 'ditolak server'), item.noresi);
                    } else {
                        tandaiRusak(item.kode, item.noresi, item.seq,
                            (res && res.message) || 'ditolak server');
                    }
                    selesaiItem(item);
                    selesaiUnggah(g);
                    return;
                }

                periksaVersiJs(res && res.data);

                // Waktu unggah tiap potongan, dirangkum per rekaman. Hanya
                // rekaman yang bermasalah (lambat atau ada percobaan ulang) yang
                // dilaporkan, supaya log tetap berisi kejadian, bukan semua video.
                var ms = Date.now() - mulaiMs;
                statUnggah.n++;
                statUnggah.ms += ms;
                if (ms > statUnggah.maks) statUnggah.maks = ms;
                catatKecepatanUnggah(ms, false);

                // AIMD: tambah satu aliran tiap SUKSES_UNTUK_NAIK_PARALEL sukses beruntun selagi antrean
                // menumpuk; kurangi satu saat antrean kosong.
                if (antrian.length >= 2) {
                    if (paralel < MAKS_PARALEL && ++suksesBeruntun >= SUKSES_UNTUK_NAIK_PARALEL) { paralel++; suksesBeruntun = 0; }
                } else if (antrian.length === 0 && paralel > 1) {
                    paralel--;
                    suksesBeruntun = 0;
                }

                // Server mengakui potongan ini: penyangga disk boleh melepasnya.
                selesaiItem(item);

                // Baru di sinilah videonya benar-benar aman di server: server
                // menjawab semua potongan sampai penutup sudah tersambung. Scan
                // kedua sudah dijawab "tersimpan" beberapa detik sebelumnya,
                // padahal potongan penutupnya masih di jalan; dan dengan unggah
                // paralel, potongan penutup bisa selesai lebih dulu daripada
                // potongan sebelumnya -- jadi penandanya bukan item.terakhir.
                var lengkap = !!(res.data && res.data.selesai === true);
                var tutup   = penutup[item.kode];

                if (lengkap && tutup) {
                    delete penutup[item.kode];

                    setStatus('Video tersimpan', '#5cb85c');
                    setInfo('Resi ' + tutup.noresi + ' &middot; ' + formatDurasi(tutup.durasi));
                    kabari({ jenis: 'tersimpan', noresi: tutup.noresi, durasi: tutup.durasi });

                    var rata = Math.round(statUnggah.ms / statUnggah.n);
                    if (rata > 3000 || statUnggah.maks > 15000 || statUnggah.ulang > 0) {
                        laporKejadian('unggah_ringkas',
                            'n=' + statUnggah.n + ' rata=' + rata + 'ms maks=' + statUnggah.maks +
                            'ms ulang=' + statUnggah.ulang + ' antrean_maks=' + antreanMaks, tutup.noresi);
                    }
                    statUnggah = { n: 0, ms: 0, maks: 0, ulang: 0 };
                    antreanMaks = 0;
                    delete sudahLaporUlang[item.kode];
                }

                selesaiUnggah(g);
            })
            .catch(function (e) {
                // Termasuk jaringan putus dan jawaban yang bukan JSON.
                ulang(e && e.message ? e.message : 'koneksi gagal');
            });
    }

    // -------------------------------------------------------------- rekaman

    function sedangMerekam() {
        return !!(recorder && recorder.state === 'recording');
    }

    function salinCodec(k, gpu) {
        return { mime: k.mime, label: k.label, bitrate: k.bitrate, gpu: gpu };
    }

    /**
     * Apakah PC ini punya encoder GPU untuk codec ini di 1080p.
     *
     * Ditanyakan lewat WebCodecs (VideoEncoder.isConfigSupported dengan
     * hardwareAcceleration 'prefer-hardware'), yang hanya menjawab supported
     * kalau encoder hardware-nya memang ada. MediaRecorder memakai encoder GPU
     * yang sama, jadi ini dipakai sebagai penanda -- bukti akhirnya tetap fps
     * berkas hasil rekaman (ffprobe).
     *
     * Bukan MediaCapabilities.encodingInfo({type: 'record'}): Chrome terbaru
     * (diuji di Chrome 152) sudah menolak type 'record' dengan TypeError.
     *
     * @return Promise<boolean|null> null kalau browser tidak bisa ditanya.
     */
    function punyaEncoderGpu(k) {
        var VE = window.VideoEncoder;
        if (!VE || typeof VE.isConfigSupported !== 'function') {
            return Promise.resolve(null);
        }

        var tanya = k.webcodecs.map(function (codec) {
            return VE.isConfigSupported({
                codec:                codec,
                width:                LEBAR_IDEAL,
                height:               TINGGI_IDEAL,
                bitrate:              k.bitrate,
                framerate:            FPS_IDEAL,
                hardwareAcceleration: 'prefer-hardware'
            }).then(function (hasil) {
                return !!(hasil && hasil.supported);
            }).catch(function () {
                return null;
            });
        });

        return Promise.all(tanya).then(function (jawab) {
            if (jawab.indexOf(true) !== -1) return true;
            if (jawab.indexOf(false) !== -1) return false;
            return null;
        });
    }

    /**
     * Tentukan codec rekaman untuk PC ini, sekali saja per halaman.
     *
     * Codec yang punya encoder GPU didahulukan (urut KANDIDAT_CODEC); kalau tidak
     * ada, dipakai yang paling ringan di CPU (urut URUTAN_CPU). Semuanya WebM
     * dari sisi browser; H.264 di dalamnya sebenarnya kontainer Matroska, dan
     * sisi server (Video_ffmpeg) yang menyesuaikan format remux dan MP4-nya.
     *
     * Tidak pernah gagal: kalau deteksinya error, jatuh ke codec pertama yang
     * didukung, persis perilaku sebelum deteksi GPU ada.
     *
     * @return Promise<object> salinan kandidat + gpu (true/false/null).
     */
    function pilihCodecTerbaik() {
        if (codecDicari) return codecDicari;

        var didukung = KANDIDAT_CODEC.filter(function (k) {
            return MediaRecorder.isTypeSupported(k.mime);
        });

        if (!didukung.length) {
            // Browser yang tidak mengenal satu pun: biarkan MediaRecorder memilih
            // sendiri (mime kosong) seperti dulu.
            codecAktif = { mime: '', label: '', bitrate: BITRATE_VP8, gpu: null };
            codecDicari = Promise.resolve(codecAktif);
            return codecDicari;
        }

        codecDicari = Promise.all(didukung.map(punyaEncoderGpu)).then(function (gpu) {
            for (var i = 0; i < didukung.length; i++) {
                if (gpu[i] === true) return salinCodec(didukung[i], true);
            }

            // Tidak ada GPU. Kalau browser memang tidak bisa ditanya (null),
            // tetap pakai urutan CPU -- pilihan paling aman untuk PC packer.
            var bisaDitanya = gpu.some(function (g) { return g !== null; });
            for (var j = 0; j < URUTAN_CPU.length; j++) {
                for (var n = 0; n < didukung.length; n++) {
                    if (didukung[n].label === URUTAN_CPU[j]) {
                        return salinCodec(didukung[n], bisaDitanya ? false : null);
                    }
                }
            }

            return salinCodec(didukung[0], bisaDitanya ? false : null);
        }).catch(function () {
            return salinCodec(didukung[0], null);
        }).then(function (codec) {
            codecAktif = codec;
            return codec;
        });

        return codecDicari;
    }

    /**
     * Buat MediaRecorder dengan codec terpilih. Kalau browser menolak codec
     * itu saat dibuat (mis. encoder GPU-nya gagal disiapkan), codec lain
     * dicoba urut KANDIDAT_CODEC -- lebih baik rekaman jalan dengan codec
     * cadangan daripada packing tanpa video.
     */
    function buatRecorder() {
        var urutan = [codecAktif].concat(KANDIDAT_CODEC.filter(function (k) {
            return !codecAktif || k.mime !== codecAktif.mime;
        }));

        var errTerakhir = null;
        for (var i = 0; i < urutan.length; i++) {
            var k = urutan[i];
            if (!k) continue;
            if (k.mime && !MediaRecorder.isTypeSupported(k.mime)) continue;

            var opsi = { videoBitsPerSecond: k.bitrate };
            if (k.mime) opsi.mimeType = k.mime;

            try {
                var rec = new MediaRecorder(stream, opsi);
                if (k !== codecAktif) {
                    codecAktif = salinCodec(k, null);
                    tampilkanResolusi();
                }
                return rec;
            } catch (e) {
                errTerakhir = e;
            }
        }

        throw errTerakhir || new Error('MediaRecorder tidak bisa dibuat');
    }

    /** Penunjuk potongan yang belum diakui server; hanya untuk resi potong otomatis. */
    function sisaUnggah() { return antrian.length + jumlahAktif; }

    function segarkanLencana() {
        if (!jagaAntrean) return;
        if (!lencana) {
            lencana = document.createElement('div');
            lencana.id = 'pv-lencana-antrean';
            lencana.style.cssText = 'position:fixed;left:12px;bottom:12px;z-index:99999;padding:8px 14px;' +
                'border-radius:4px;color:#fff;font-weight:bold;font-size:14px;pointer-events:none;';
            document.body.appendChild(lencana);
        }
        var n = sisaUnggah();
        lencana.style.background = n > 5 ? '#d9534f' : (n ? '#f0ad4e' : '#5cb85c');
        lencana.textContent = n
            ? 'Belum terkirim: ' + n + ' potongan. Jangan tutup tab atau matikan PC.'
            : 'Semua video sudah terkirim.';
    }

    window.setInterval(segarkanLencana, 1000);

    // awalSiklus: waktu scan mulai; diteruskan ke potongan berikutnya supaya batas
    // durasi dihitung dari scan, bukan dari potongan terakhir.
    function jalankanRekaman(noresi, awalSiklus) {
        var rec;
        try {
            rec = buatRecorder();
        } catch (e) {
            setStatus('Rekam gagal: ' + e.message, '#d9534f');
            return;
        }

        var sesiIni = {
            kode:   kodeSesiBaru(),
            noresi: noresi,
            mulai:  Date.now(),
            seq:    0,
            jenis:  jenisRekaman,
            mime:   codecAktif ? codecAktif.mime : '',
            awal:   awalSiklus || Date.now(),
            potong: potongDetik
        };
        if (sesiIni.potong) jagaAntrean = true;
        // Jangan pernah menimpa recorder yang masih hidup: hentikan dulu supaya tidak jadi yatim.
        if (recorder && recorder.state !== 'inactive') {
            recorder.sengaja = true;
            try { recorder.stop(); } catch (e) {}
        }
        recorder = rec;
        sesi = sesiIni;
        rec.sesiPv = sesiIni;
        if (wajib && wajib.noresi === noresi) {
            wajib.awal = sesiIni.awal;
            wajib.sesi.push(sesiIni.kode);   // semua bagian siklus ini, dibuang bersama saat Batal Scan
        }

        rec.ondataavailable = function (e) {
            if (e.data && e.data.size && wajib && wajib.noresi === sesiIni.noresi) {
                wajib.data = Date.now();
            }
            if (!e.data || !e.data.size) {
                // Potongan penutup kosong tidak pernah dikirim, jadi server tidak tahu rekaman selesai
                // dan barisnya tetap MEREKAM sampai ditutup cron. Dicatat dulu untuk membuktikan
                // seberapa sering terjadi (kasus GB-13, 17 Des 2026).
                if (rec.state === 'inactive') {
                    laporKejadian('penutup_kosong', 'seq=' + sesiIni.seq + ' lama=' +
                        Math.round((Date.now() - sesiIni.mulai) / 1000) + 's', sesiIni.noresi);
                    // Tetap kirim penutup (berkas 0 byte) sebagai tanda selesai, kalau sebelumnya sudah ada
                    // potongan berisi: tanpa ini server tidak tahu rekaman selesai dan menandainya TERPUTUS.
                    if (sesiIni.seq > 0) antreChunk(sesiIni, e.data || new Blob([], { type: sesiIni.mime }), true);
                    // Tidak satu potongan pun terekam (kamera beku/tanpa gambar): resi ini TIDAK punya video.
                    // Packer harus tahu saat itu juga, bukan baru ketahuan saat ada komplain (GB-13, 20 Des 2026).
                    else if (Math.round((Date.now() - sesiIni.mulai) / 1000) >= 5 && !sesiIni.dilaporTanpaVideo && !sesiIni.dipulihkan) {
                        sesiIni.dilaporTanpaVideo = true;
                        laporKejadian('video_tidak_terekam', 'lama=' + Math.round((Date.now() - sesiIni.mulai) / 1000) + 's kamera tidak menghasilkan gambar', sesiIni.noresi);
                        setStatus('VIDEO TIDAK TEREKAM', '#d9534f');
                        setInfo('<span style="color:#d9534f">Resi ' + sesiIni.noresi + ' TIDAK punya video. Periksa kamera lalu scan ulang.</span>');
                        kabari({ jenis: 'tanpa_video', noresi: sesiIni.noresi });
                    }
                }
                return;
            }
            catatChunkLag();
            catatChunkDenyut();
            // stop() memindahkan state ke 'inactive' sebelum melepas potongan
            // sisanya, jadi state di sini yang menandai potongan penutup sesi.
            antreChunk(sesiIni, e.data, rec.state === 'inactive');
        };

        // Pembersihan ditunda sampai onstop, bukan langsung di hentikan():
        // potongan terakhir baru dilepas setelah stop() selesai diproses.
        // Penjaga identitas dipakai supaya recorder lama tidak menghapus
        // rekaman baru yang sudah keburu jalan (mis. packer ganti resi).
        rec.onerror = function (e) {
            var pesan = (e && e.error && (e.error.name || e.error.message)) || 'error recorder';
            if (sesi === sesiIni) rekamanMatiTakTerduga(pesan);
            else laporKejadian('recorder_error', pesan);
        };

        rec.onstop = function () {
            akhiriPantauLag(sesiIni);
            akhiriDenyut(sesiIni.kode);
            // Berhenti tanpa lewat hentikan()/penggantian recorder = bukan
            // kehendak aplikasi (kamera mati, Chrome menghentikan recorder).
            if (!rec.sengaja && sesi === sesiIni && !sesiRusak[sesiIni.kode]) {
                rekamanMatiTakTerduga('recorder berhenti sendiri');
            }
            if (recorder === rec) recorder = null;
            if (sesi === sesiIni) sesi = null;
        };

        rec.start(JEDA_CHUNK_MS);
        mulaiPantauLag(sesiIni);
        mulaiDenyut(sesiIni);

        setStatus('MEREKAM', '#d9534f');
        setInfo('Resi ' + noresi);

        // Tidak ada peringatan mendekati batas: batasnya sekarang jauh di atas
        // durasi packing yang wajar, jadi peringatan itu hanya akan muncul pada
        // resi yang memang sudah ditinggalkan -- dan popup di tengah menghitung
        // ratusan barang justru memotong konsentrasi packer.
        timerDurasi = window.setInterval(function () {
            if (!sesi) return;
            var detik = Math.round((Date.now() - sesi.mulai) / 1000);
            setInfo('Resi ' + sesi.noresi + ' &middot; ' + formatDurasi(detik));

            // Potong otomatis: rekaman lama ditutup dan yang baru langsung jalan.
            // Tidak dilakukan saat ekor penutup berjalan (packer sudah scan berhenti).
            if (sesi === sesiIni && sesiIni.potong && !timerEkor && detik >= sesiIni.potong) {
                bersihkanTimer();
                jalankanRekaman(sesiIni.noresi, sesiIni.awal);
            }
        }, 1000);

        // Pengaman kalau scan kedua tidak pernah datang (packer pindah kerjaan,
        // resi batal, dsb.) supaya kamera tidak merekam tanpa batas.
        var batasDtk = (sesiIni.jenis === 'R') ? MAKS_DURASI_RETUR_DTK : MAKS_DURASI_DTK;
        timerMaks = window.setTimeout(function () {
            var noresiIni = sesi ? sesi.noresi : noresi;
            var durasiIni = sesi ? Math.round((Date.now() - sesi.mulai) / 1000) : batasDtk;

            // Resi potong otomatis boleh direkam lagi: batas hanya mengakhiri rekaman, bukan resinya.
            if (!sesiIni.potong) mentokBatas[noresiIni] = true;
            // Hentikan recorder milik timer ini, bukan sembarang recorder yang kebetulan aktif.
            if (recorder === rec) {
                hentikan();
            } else {
                rec.sengaja = true;
                try { rec.stop(); } catch (e) {}
            }

            kabari({
                jenis:  'batas-habis',
                noresi: noresiIni,
                durasi: durasiIni,
                batas:  batasDtk
            });
        }, Math.max(1000, batasDtk * 1000 - (Date.now() - sesiIni.awal)));
    }

    /** Batalkan start yang masih menunggu kamera/codec (lihat tokenMulai di mulai()). */
    function batalkanStartTertunda() {
        tokenMulai++;
        resiMenyiapkan = '';
    }

    function bersihkanTimer() {
        if (timerMaks) { window.clearTimeout(timerMaks); timerMaks = null; }
        if (timerDurasi) { window.clearInterval(timerDurasi); timerDurasi = null; }
        if (timerEkor) { window.clearInterval(timerEkor); timerEkor = null; }
    }

    function mulai(noresi) {
        if (!didukung() || !noresi) return;

        // Resi yang sudah mentok batas tidak direkam lagi di halaman ini.
        if (mentokBatas[noresi]) return;

        bangunPanel();
        tampilkanPanel(true);

        if (sedangMerekam()) {
            if (sesi && sesi.noresi === noresi) {
                pastikanWajib(noresi);
                return; // sudah merekam resi yang sama, biarkan jalan
            }
            hentikan(); // resi berganti: tutup rekaman lama dulu
        }

        pastikanWajib(noresi);
        siapkanRekaman(noresi);
    }

    function pastikanWajib(noresi) {
        // Retur punya alur sendiri; hanya packing (termasuk rekam ulang CS) yang dijaga.
        if (jenisRekaman === 'R') { wajib = null; return; }
        if (!wajib || wajib.noresi !== noresi) {
            wajib = { noresi: noresi, awal: 0, data: 0, coba: 0, sejak: Date.now(), beku: false, tanpaVideo: false, sesi: [] };
            sembunyikanSpanduk();
        }
    }

    function siapkanRekaman(noresi, awalSiklus) {
        // Resi yang sama sedang disiapkan (kamera/codec belum siap): jangan mulai kedua kalinya.
        if (resiMenyiapkan === noresi) return;

        var token = ++tokenMulai;
        resiMenyiapkan = noresi;

        bukaKamera().then(function () {
            return pilihCodecTerbaik();
        }).then(function () {
            // Batal kalau sudah ada permintaan mulai yang lebih baru (resi lain).
            if (token !== tokenMulai) return;
            jalankanRekaman(noresi, awalSiklus);
        }).catch(function () { /* pesan error sudah ditampilkan di panel */ }).then(function () {
            if (token === tokenMulai) resiMenyiapkan = '';
        });
    }

    /**
     * Hentikan rekaman SEKARANG, tanpa ekor.
     *
     * Dipakai untuk semua penutupan yang bukan akhir packing: ganti resi,
     * Batal Scan, pindah menu, tab ditutup, batas durasi. Ekor yang sedang
     * berjalan ikut dipotong.
     */
    function hentikan() {
        bersihkanTimer();
        batalkanStartTertunda();
        wajib = null;
        sembunyikanSpanduk();

        if (!sedangMerekam()) {
            return;
        }

        setStatus('Menyimpan video...', '#f0ad4e');

        // Sisa buffer keluar sendiri sebagai potongan penutup lewat
        // ondataavailable; variabel recorder/sesi dibereskan di onstop.
        recorder.sengaja = true;
        try { recorder.stop(); } catch (e) {}
    }

    /**
     * Tutup rekaman di akhir packing (scan kedua / tombol Submit): kamera
     * dibiarkan merekam sampai ekor adaptifnya terpenuhi (lihat EKOR_MIN_MS
     * dan kawan-kawannya), baru hentikan().
     *
     * Kalau resi berikutnya keburu discan selama ekor berjalan, mulai()
     * memanggil hentikan() dan ekornya terpotong -- rekaman lama tetap
     * tertutup rapi, hanya lebih pendek.
     */
    function tutupDenganEkor() {
        // Packing sudah berakhir: tidak ada lagi yang wajib direkam.
        wajib = null;
        sembunyikanSpanduk();

        if (!sedangMerekam()) {
            bersihkanTimer();
            // Packing sudah berakhir sebelum kamera/codec sempat siap: jangan biarkan start yang tertunda
            // menyalakan rekaman baru yang tidak punya penutup.
            batalkanStartTertunda();
            return;
        }

        if (timerEkor) {
            return; // sudah dalam ekor; jangan diperpanjang
        }

        // Batas durasi tidak relevan lagi; resinya sudah ditutup server.
        if (timerMaks) { window.clearTimeout(timerMaks); timerMaks = null; }

        setStatus('Merekam penutup...', '#f0ad4e');

        var recIni      = recorder;
        var mulaiEkor   = Date.now();
        var frameAwal   = hitungFrame.total;
        var tercukupiPada = 0;

        timerEkor = window.setInterval(function () {
            // Recorder sudah berganti (resi baru) atau sudah berhenti sendiri:
            // tidak ada yang perlu ditutup lagi di sini.
            if (recorder !== recIni) {
                window.clearInterval(timerEkor);
                timerEkor = null;
                return;
            }

            var lalu  = Date.now() - mulaiEkor;
            var frame = hitungFrame.total - frameAwal;
            // Penghitung frame tidak jalan (browser tidak punya
            // requestVideoFrameCallback, atau <video> panel disembunyikan):
            // jangan menunggu frame yang tidak akan pernah terhitung.
            var tidakTerukur = lalu >= 2000 && frame === 0;

            if (!tercukupiPada && lalu >= EKOR_MIN_MS &&
                (frame >= EKOR_MIN_FRAME || tidakTerukur)) {
                tercukupiPada = Date.now();
            }

            var tuntas = tercukupiPada && (Date.now() - tercukupiPada) >= EKOR_KURAS_MS;
            if (tuntas || lalu >= EKOR_MAKS_MS) {
                hentikan(); // sekaligus membersihkan timerEkor
            }
        }, 250);
    }

    // Halaman Scan Resi Packer (Webcam) ditandai #scan-packer-webcam-root --
    // sengaja beda dari halaman scan packer biasa, supaya pindah ke menu itu
    // ikut mematikan kamera. Kalau penanda itu
    // hilang, packer sudah pindah menu: rekaman ditutup (bagian yang sudah
    // terekam tetap tersimpan) dan kamera dilepas supaya lampunya mati.
    //
    // Penanda juga hilang sesaat setiap kali SPA mengganti isi halaman -- saat
    // spinner "loading" tampil, termasuk selama submit scan menunggu respons
    // server. Karena itu baru dianggap benar-benar pindah menu setelah
    // AMBANG_HILANG_HALAMAN kali pemeriksaan berturut-turut gagal menemukan
    // penanda (lihat definisinya di atas untuk alasan angkanya), supaya
    // rekaman yang sedang jalan tidak ikut terpotong oleh jeda muat halaman
    // normal.
    // --------------------------------------------------------- kamera beku

    var spanduk = null;
    var popup = null;
    var bunyiTerakhir = 0;
    var pulihDiamTerakhir = 0;

    function bunyiGagal() {
        try { if (typeof window.suaraScan === 'function') window.suaraScan('audio-fail'); } catch (e) {}
    }

    /** Frame hanya bisa dihitung kalau tab dan panel kameranya sedang tampil. */
    function frameTerukur() {
        return !!(hitungFrame.aktif && stream && !document.hidden && el.body &&
            el.body.style.display !== 'none' && panel.style.display !== 'none');
    }

    function umurFrame() { return Date.now() - hitungFrame.terakhir; }

    function kameraBeku() { return frameTerukur() && umurFrame() > BATAS_TANPA_FRAME_MS; }

    /** Spanduk di atas layar. Menempel di <body> supaya tidak hilang saat halaman diganti tiap scan. */
    function tampilkanSpanduk(judul, pesan, warna, tombol, aksi) {
        if (!spanduk) {
            spanduk = document.createElement('div');
            spanduk.id = 'pv-spanduk-beku';
            spanduk.innerHTML = '<div class="pvs-judul"></div><div class="pvs-pesan"></div>' +
                '<button type="button" class="pvs-tombol"></button>';
            document.body.appendChild(spanduk);
        }
        var b = spanduk.querySelector('.pvs-tombol');
        spanduk.style.background = warna;
        spanduk.querySelector('.pvs-judul').textContent = judul;
        spanduk.querySelector('.pvs-pesan').textContent = pesan;
        b.textContent = tombol || '';
        b.style.display = tombol ? '' : 'none';
        b.onclick = function () {
            b.blur();
            if (aksi) aksi();
            fokusScan();
        };
        spanduk.style.display = '';
    }

    function sembunyikanSpanduk() {
        if (spanduk) spanduk.style.display = 'none';
    }

    function fokusScan() {
        var kolom = document.getElementById('noresi');
        if (kolom && !kolom.disabled) kolom.focus();
    }

    /**
     * Popup kabar video. Di <body>, bukan di dalam halaman scan: popup lama ikut
     * terhapus begitu resi berikutnya discan, sebelum sempat dibaca. Tombolnya
     * sengaja tidak diberi fokus supaya Enter dari scanner tidak menutupnya.
     */
    function tampilkanPeringatan(gaya) {
        if (!popup) {
            popup = document.createElement('div');
            popup.id = 'pv-popup';
            popup.innerHTML = '<div class="pvo-kotak"><div class="pvo-judul"></div><div class="pvo-daftar"></div>' +
                '<button type="button" class="btn btn-default pvo-tutup">Mengerti</button></div>';
            document.body.appendChild(popup);
            popup.querySelector('.pvo-tutup').onclick = function () {
                popup.style.display = 'none';
                popup.querySelector('.pvo-daftar').innerHTML = '';
                this.blur();
                fokusScan();
            };
        }
        var judul = popup.querySelector('.pvo-judul');
        judul.textContent = gaya.judul;
        judul.style.background = gaya.warna || '#d9534f';
        // Ditumpuk, tidak ditimpa: resi yang lebih dulu bermasalah tetap terbaca.
        var baris = document.createElement('p');
        baris.textContent = gaya.pesan;
        var daftar = popup.querySelector('.pvo-daftar');
        daftar.insertBefore(baris, daftar.firstChild);
        popup.style.display = '';
    }

    /** Lepas rekaman dan kamera yang beku, lalu buka lagi sebagai bagian baru. */
    function pulihkanKamera() {
        var w = wajib;
        if (!w) return;

        w.coba++;
        w.sejak = Date.now();
        bersihkanTimer();
        batalkanStartTertunda();

        if (recorder && recorder.state !== 'inactive') {
            recorder.sengaja = true;
            if (recorder.sesiPv) recorder.sesiPv.dipulihkan = true;
            try { recorder.stop(); } catch (e) {}
        }
        recorder = null;
        sesi = null;

        tutupKamera();
        siapkanRekaman(w.noresi, w.awal || undefined);
    }

    function lanjutTanpaVideo() {
        if (!wajib) return;
        wajib.tanpaVideo = true;
        laporKejadian('lanjut_tanpa_video', 'packer memilih lanjut, kamera tidak pulih coba=' + wajib.coba, wajib.noresi);
        sembunyikanSpanduk();
    }

    function periksaKamera() {
        var kini = Date.now();

        if (!wajib) {
            // Tidak sedang packing: kamera beku dibuka ulang sebelum resi berikutnya discan.
            if (jenisRekaman !== 'R' && !sedangMerekam() && !resiMenyiapkan && frameTerukur() &&
                umurFrame() > BATAS_PULIH_DIAM_MS && kini - pulihDiamTerakhir > 30000) {
                pulihDiamTerakhir = kini;
                laporKejadian('kamera_beku_diam', 'tanpa_frame=' + Math.round(umurFrame() / 1000) + 's, kamera dibuka ulang', '');
                tutupKamera();
                bukaKamera().catch(function () {});
            }
            return;
        }

        var w = wajib;
        if (w.tanpaVideo || document.hidden) return;

        var merekam = sedangMerekam();
        var acuan = Math.max(w.data, w.sejak);
        var bermasalah = merekam ? kini - acuan > BATAS_TANPA_DATA_MS : kini - w.sejak > BATAS_SIAPKAN_MS;

        if (!bermasalah) {
            // Unggahan bagian lama yang baru selesai tidak boleh menimpa status selagi belum pulih.
            if (w.beku) setStatus('KAMERA BEKU', '#d9534f');
            // Data masuk lagi setelah sempat beku. Kamera yang dibuka ulang bisa memberi satu
            // gambar lalu beku lagi, jadi baru dianggap pulih kalau datanya masih masuk.
            if (w.beku && merekam && w.data - w.sejak > BUKTI_PULIH_MS && !kameraBeku()) {
                w.beku = false;
                w.coba = 0;
                laporKejadian('kamera_pulih', 'perekaman lanjut', w.noresi);
                setStatus('MEREKAM', '#d9534f');
                tampilkanSpanduk('KAMERA PULIH - TUNJUKKAN ULANG ISI PAKET',
                    'Resi ' + w.noresi + ': tunjukkan lagi semua barang ke kamera, baru scan.',
                    '#e08e0b', 'Mengerti', sembunyikanSpanduk);
            }
            return;
        }

        if (!w.beku) {
            w.beku = true;
            laporKejadian('kamera_beku', 'tanpa_data=' + Math.round((kini - acuan) / 1000) + 's merekam=' +
                (merekam ? 'ya' : 'tidak') + ' ada_data=' + (w.data ? 'ya' : 'tidak') +
                ' umur_frame=' + Math.round(umurFrame() / 1000) + 's', w.noresi);
        }

        var menyerah = w.coba >= MAKS_PULIH;
        setStatus('KAMERA BEKU', '#d9534f');
        tampilkanSpanduk('KAMERA BEKU - JANGAN TUTUP PAKET',
            'Resi ' + w.noresi + ': kamera tidak menampilkan gambar. ' + (menyerah
                ? 'Cabut lalu colok lagi kabel kamera dan lapor IT.'
                : 'Sedang membuka ulang kamera...'),
            '#c9302c', menyerah ? 'Lanjut tanpa video' : '', lanjutTanpaVideo);

        if (kini - bunyiTerakhir >= JEDA_BUNYI_BEKU_MS) {
            bunyiTerakhir = kini;
            bunyiGagal();
        }

        // Setelah menyerah, percobaan tetap jalan lebih jarang (kabel dicolok ulang).
        if (kini - w.sejak > (menyerah ? 2 * BATAS_SIAPKAN_MS : BATAS_TANPA_DATA_MS)) {
            pulihkanKamera();
        }
    }

    /**
     * Dipanggil halaman SEBELUM mengirim scan atau Submit. Selama resi yang wajib
     * direkam belum punya gambar, kiriman ditahan supaya packing tidak tersimpan
     * tanpa video. @return string alasan ditahan, '' = boleh.
     */
    function alasanTahan() {
        var w = wajib;
        if (!w || w.tanpaVideo || !didukung()) return '';

        if (w.beku || (sedangMerekam() && (kameraBeku() || (w.data && Date.now() - w.data > BATAS_TANPA_DATA_MS)))) {
            return 'Kamera beku: resi ' + w.noresi + ' belum terekam. Tunggu kamera pulih, tunjukkan ulang isi paket, lalu scan lagi.';
        }
        if (!sedangMerekam() || !w.data) {
            return 'Video resi ' + w.noresi + ' belum mulai terekam. Tunggu 3 detik, lalu scan lagi.';
        }
        return '';
    }

    function pantauKamera() {
        var tikLalu = Date.now();

        window.setInterval(function () {
            var kini = Date.now();
            // Timer tertunda lama (halaman beku/tab tersembunyi): beri waktu dulu, jangan langsung memvonis.
            if (kini - tikLalu > 3000) {
                hitungFrame.terakhir = kini;
                if (wajib) wajib.sejak = kini;
            }
            tikLalu = kini;
            periksaKamera();
        }, 1000);

        document.addEventListener('visibilitychange', function () {
            hitungFrame.terakhir = Date.now();
            if (wajib) wajib.sejak = Date.now();
        });
    }

    /**
     * Apa yang sedang tampil di area halaman saat root halaman perekam hilang:
     * 'muat' = spinner loading plugins.js, 'galat' = panel gagal-muat, 'menu_lain' = menu lain sudah termuat.
     */
    function keadaanHalaman() {
        var area = document.querySelector('.page-content-wrap');
        if (area && area.querySelector('.jogger-wrap')) return 'muat';
        if (area && area.querySelector('.panel-danger')) return 'galat';
        return 'menu_lain';
    }

    function pantauHalaman() {
        var hilang = 0;

        window.setInterval(function () {
            if (document.getElementById(ID_ROOT_WEBCAM) || document.getElementById(ID_ROOT_FAKE) || document.getElementById(ID_ROOT_RETUR)) {
                hilang = 0;
                return;
            }

            if (!panel || panel.style.display === 'none') return;

            var keadaan = keadaanHalaman();
            var batas = keadaan === 'menu_lain' ? AMBANG_HILANG_HALAMAN : AMBANG_MUAT_LAMA_HALAMAN;
            if (++hilang < batas) return;

            if (sedangMerekam()) {
                laporKejadian('pindah_menu', 'rekaman dihentikan, halaman hilang ' + (hilang * JEDA_PANTAU_HALAMAN_MS / 1000) +
                    ' detik keadaan=' + keadaan + ' menu=' + String(window.location.hash || '').replace(/^#menu=/, ''));
            }
            hentikan();
            tutupKamera();
            tampilkanPanel(false);
        }, JEDA_PANTAU_HALAMAN_MS);
    }

    /**
     * Penjaga pindah menu: selama rekaman berjalan, klik menu sidebar (a.link) ke menu LAIN
     * ditahan dan packer ditanya dulu. Pindah menu diam-diam memutus rekaman di tengah packing
     * (jenis kejadian 'pindah_menu' di kejadian_video.log). Menu yang sama dengan halaman aktif
     * lolos. Pilihan packer dicatat: pindah_menu_sengaja / pindah_menu_dibatalkan. Listener di fase
     * capture di document, jadi jalan sebelum handler jQuery plugins.js.
     */
    function pasangPenjagaMenu() {
        var izin = false;

        document.addEventListener('click', function (e) {
            if (izin || !sedangMerekam()) return;

            var a = e.target && e.target.closest ? e.target.closest('a.link') : null;
            if (!a) return;

            var uri = a.getAttribute('href');
            if (!uri || uri === '#' || uri === uriMenuAktif) return;

            e.preventDefault();
            e.stopImmediatePropagation();

            var resi = sesi ? sesi.noresi : '';
            var dtk = sesi ? Math.round((Date.now() - sesi.mulai) / 1000) : 0;
            var yakin = window.confirm('Rekaman resi ' + resi + ' masih berjalan (' + dtk + ' detik).\n\n' +
                'Pindah menu sekarang akan menghentikan rekaman dan videonya terpotong.\n' +
                'Selesaikan packing dulu (scan kedua).\n\nTetap pindah menu?');

            if (!yakin) {
                laporKejadian('pindah_menu_dibatalkan', 'packer memilih tetap di halaman menu=' + uri);
                return;
            }

            laporKejadian('pindah_menu_sengaja', 'dikonfirmasi packer menu=' + uri);
            hentikan();
            izin = true;
            window.setTimeout(function () { a.click(); izin = false; }, 0);
        }, true);
    }

    /**
     * Logout ("Ya, keluar") saat merekam: tanya dulu, catat selagi sesi login masih ada, hentikan
     * rekaman, lalu beri jeda supaya potongan penutup sempat naik sebelum sesi dihapus.
     */
    function pasangPenjagaLogout() {
        document.addEventListener('click', function (e) {
            if (!sedangMerekam()) return;

            var a = e.target && e.target.closest ? e.target.closest('a[href="logout"]') : null;
            if (!a) return;

            e.preventDefault();
            e.stopImmediatePropagation();

            var resi = sesi ? sesi.noresi : '';
            var yakin = window.confirm('Rekaman resi ' + resi + ' masih berjalan.\n\n' +
                'Keluar sekarang akan menghentikan rekaman dan videonya terpotong.\n\nTetap keluar?');
            if (!yakin) {
                laporKejadian('logout_dibatalkan', 'packer memilih tetap di halaman');
                return;
            }

            laporKejadian('logout_saat_merekam', 'dikonfirmasi packer');
            hentikan();
            var tujuan = a.href;
            window.setTimeout(function () { window.location.href = tujuan; }, 1500);
        }, true);
    }

    window.PackerVideo = {
        /**
         * Dipanggil view scan packer setiap kali isinya dimuat ulang.
         * status = nilai scan_feedback.status dari server.
         */
        sinkron: function (opsi) {
            // Jenis rekaman dan menu aktif ditetapkan per halaman, sebelum apa pun.
            jenisRekaman = (opsi.jenis === 'F' || opsi.jenis === 'R') ? opsi.jenis : '';
            uriMenuAktif = opsi.uriMenu || URI_MENU_WEBCAM;
            potongDetik = opsi.potongDetik > 0 ? opsi.potongDetik : 0;
            menuDarurat = (opsi.menuDarurat && opsi.menuDarurat.uri) ? opsi.menuDarurat : null;

            uploadUrl = opsi.uploadUrl || uploadUrl;
            izinUrl = opsi.izinUrl || izinUrl;
            bangunkanPulih();

            if (typeof opsi.pemberitahu === 'function') {
                pemberitahu = opsi.pemberitahu;
            }

            if (!didukung()) {
                statusKamera = 'tidak-didukung';
                bangunPanel();
                tampilkanPanel(true);
                setStatus('Rekam video tidak tersedia', '#d9534f');

                var tujuanHttps = window.isSecureContext ? null : alamatHttps();
                if (tujuanHttps) {
                    // Dibuka lewat http://IP. Alihkan otomatis ke https; tautan
                    // disediakan kalau pengguna tidak mau menunggu jedanya.
                    setInfo('Perekaman butuh HTTPS. Mengalihkan ke alamat https&hellip; ' +
                        '<a href="' + tujuanHttps + '" class="pvp-alih-https">Buka sekarang</a>');
                    var tautan = el.info.querySelector('.pvp-alih-https');
                    if (tautan) {
                        tautan.addEventListener('click', function (e) {
                            e.preventDefault();
                            alihkanKeHttps();
                        });
                    }
                    window.setTimeout(alihkanKeHttps, JEDA_ALIH_HTTPS_MS);
                    return;
                }

                setInfo((window.isSecureContext
                    ? 'Browser ini tidak mendukung perekaman kamera.'
                    : 'Perekaman butuh HTTPS. Buka aplikasi lewat https://' +
                      window.location.host + ' atau localhost.') +
                    htmlJalurDarurat());
                pasangKlikJalurDarurat();
                return;
            }

            bangunPanel();
            tampilkanPanel(true);

            // Scan kedua mengakhiri rekaman apa pun hasil simpannya. Server
            // sudah mengosongkan hitungan double-scan begitu percobaan kedua
            // diproses -- termasuk saat ditolak (resi sudah di-packing, pesanan
            // batal, dsb.) -- jadi rekaman harus ikut ditutup supaya tidak
            // menyatu dengan percobaan berikutnya dan menggantung sampai batas
            // durasi. Ditutup dengan ekor supaya momen scan kedua ikut terekam.
            if (opsi.status === 'auto_save_success' || opsi.status === 'auto_save_failed') {
                tutupDenganEkor();
                return;
            }

            if (opsi.noresi) {
                mulai(opsi.noresi);
                return;
            }

            // Belum ada resi aktif: nyalakan kamera saja supaya scan pertama
            // langsung merekam tanpa menunggu kamera hidup.
            bukaKamera().catch(function () {});
        },

        /** Packing selesai lewat tombol Submit: ditutup dengan ekor, sama seperti scan kedua. */
        selesai: function () { tutupDenganEkor(); },

        /**
         * Buang rekaman yang sedang berjalan, bukan sekadar menutupnya.
         *
         * Dipakai tombol Batal Scan: packing-nya tidak jadi dikerjakan sekarang,
         * jadi rekaman setengah jalan itu tidak menunjukkan apa pun dan tidak
         * boleh ikut terhitung sebagai video resi tersebut.
         *
         * Sesi ditandai rusak lebih dulu supaya potongan yang masih mengantre --
         * termasuk potongan penutup dari stop() -- tidak jadi dikirim. Potongan
         * yang sudah telanjur naik dibereskan server lewat urlBatal.
         */
        batalkan: function (urlBatal) {
            // Bagian-bagian sebelumnya (kamera sempat dibuka ulang) ikut dibuang, bukan hanya yang berjalan.
            var daftar = (wajib && wajib.sesi) ? wajib.sesi.slice() : [];
            var noresi = wajib ? wajib.noresi : (sesi ? sesi.noresi : '');
            if (sesi && daftar.indexOf(sesi.kode) === -1) daftar.push(sesi.kode);

            daftar.forEach(function (kode) { sesiRusak[kode] = true; delete penutup[kode]; });
            hentikan();

            if (!daftar.length) return;

            setStatus('Rekaman dibatalkan', '#777');
            setInfo('Resi ' + noresi + ' &middot; rekaman dibuang');

            if (!urlBatal) return;

            daftar.forEach(function (kode) {
                var fd = new FormData();
                fd.append('kode_sesi', kode);
                fd.append('noresi', noresi);

                fetch(urlBatal, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .catch(function () {
                        setInfo('<span style="color:#d9534f">Gagal menghapus rekaman di server.</span>');
                    });
            });
        },

        aktif: function () { return sedangMerekam(); },

        /**
         * Lama rekaman berjalan dalam detik, atau null kalau tidak ada rekaman.
         * Dibaca bilah "menunggu scan kedua" untuk menampilkan penanda MEREKAM.
         */
        durasi: function () {
            return sesi ? Math.round((Date.now() - sesi.mulai) / 1000) : null;
        },

        /**
         * Kesiapan kamera, dikirim halaman bersama setiap scan. Server yang
         * memutuskan menolak atau tidak -- di sini cuma dilaporkan apa adanya.
         */
        statusKamera: function () {
            // Tidak sedang packing dan tidak ada gambar: server menolak scan pertama.
            if (statusKamera === 'siap' && jenisRekaman !== 'R' && !wajib && kameraBeku()) return 'beku';
            return statusKamera;
        },

        /** Alasan scan/Submit harus ditahan ('' = boleh); sekaligus membunyikan peringatan. */
        tahanScan: function () {
            var alasan = alasanTahan();
            if (alasan) {
                laporKejadian('scan_ditahan', wajib.data ? 'kamera beku' : 'belum ada data', wajib.noresi);
                bunyiGagal();
            }
            return alasan;
        },

        peringatan: tampilkanPeringatan
    };

    pantauHalaman();
    pantauKamera();
    pasangPenjagaMenu();
    pasangPenjagaLogout();
    pantauUnggahMacet();
    bacaVersiJsKlien();
    pantauVersiJs();
    // Sekali segera sesudah halaman siap, sekali lagi untuk catatan yang tadi masih terlalu muda.
    window.setTimeout(periksaSesiMati, 3000);
    window.setTimeout(periksaSesiMati, DENYUT_BASI_MS + 5000);

    bukaPenyangga().then(function (db) {
        dbPenyangga = db;
        pulihkanSisaPenyangga();
        window.setTimeout(pulihkanSisaPenyangga, JEDA_PULIH_ULANG_MS);
    });

    // Tab ditutup / di-refresh saat merekam: minta konfirmasi dulu. Di beforeunload rekaman TIDAK
    // dihentikan karena packer masih bisa memilih tetap di halaman; penghentian dan lognya baru di
    // pagehide (halaman benar-benar pergi). Potongan yang sudah terkirim tetap aman walau potongan
    // terakhir belum sempat naik. Antrean unggah juga dijaga bila resi potong otomatis.
    window.addEventListener('beforeunload', function (e) {
        if (sedangMerekam() || (jagaAntrean && sisaUnggah())) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    window.addEventListener('pagehide', function () {
        if (sedangMerekam()) {
            // Kalau beacon tab_ditutup tidak sampai, catatan ini tetap dilaporkan saat halaman dibuka lagi.
            if (denyut) { denyut.pergi = true; tulisDenyut(); }
            laporKejadian('tab_ditutup', 'halaman ditinggalkan saat merekam');
            hentikan();
        }
    });
})(window, document);
