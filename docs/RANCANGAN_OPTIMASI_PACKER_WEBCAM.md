# Rancangan optimasi: Scan Resi Packer (Webcam) saat volume besar

Dibuat 9 Desember 2026. **Status: Tahap 0 dikerjakan (hasil di `docs/OPTIMASI_PACKER_WEBCAM_TAHAP0.md`); tahap 1-5 menunggu persetujuan.** Tiap tahap baru dikerjakan
setelah disetujui, dan tiap tahap lulus uji (§6) sebelum tahap berikutnya dimulai.
Rujukan fitur: `docs/VIDEO_PACKING.md`, `docs/PENYIMPANAN_VIDEO.md`.

## 1. Ringkasan

- Alur sekarang **sudah cukup kuat** (unggah idempoten per `seq`, batas waktu + watchdog, unggah paralel,
  penyimpanan SSD→HDD). Pada hari normal 99,9% rekaman utuh. Optimasi ini untuk **ruang gerak saat resi
  melonjak** dan untuk menutup jenis kegagalan yang masih tersisa, bukan perbaikan sistem yang rusak.
- Kegagalan nyata terakhir terjadi di hari volume tertinggi (7 Des: 7.573 video, HDD 100%): 237× antrean
  penuh, 121 potongan gagal, 25 rekaman `TERPUTUS`. Setelah SSD tingkat-1 dipasang (8 Des) kembali normal.
  Jadi risiko terbesar adalah **sumber daya server yang dipakai bersama** (disk, thread Apache, worker
  PHP), bukan kode perekam.
- Tiga hal yang bisa diperbaiki dengan risiko rendah dan hasil jelas:
  1. **Biaya per potongan di server** terlalu besar: tiap potongan 2 detik = 2 request penuh (izin + unggah),
     masing-masing melewati seluruh bootstrap `MY_Controller` + 5 model + ±6 query + 1 `UPDATE`.
  2. **Potongan yang gagal dibuang** (`sesiRusak`) dan antrean hanya di memori: begitu 4 percobaan gagal atau
     tab tertutup, bagian itu hilang selamanya. Tidak ada penyangga di disk.
  3. **Tidak ada ukuran waktu respons** (Apache tanpa `%D`, aplikasi tanpa log waktu), jadi "delay lambat"
     saat ini tidak bisa dibuktikan atau dibantah dengan angka. Tahap 0 menutup ini lebih dulu.

## 2. Alur sekarang (hasil telusur kode)

```
Browser packer (packer_video.js, hidup di window, tidak ikut diganti SPA)
  scan 1 ─ POST packer/scan-packer-webcam ─► Packer::scan_packer_webcam
            │   handle_double_scan_state_webcam: sesi/kamera/kelayakan (3 JOIN, terindeks)/detail resi
            │   render SELURUH view → JSON {view}; SPA mengganti .page-content-wrap (spinner)
            │   lalu DataTables meminta lagi packer/get-scan-packer-data/<resi>   (+1 request)
            └► PackerVideo.sinkron(noresi) → getUserMedia → MediaRecorder.start(2000 ms)
  tiap 2 dtk, 1 potongan ≈ 1,0–1,3 MB:
        POST packer/izin-unggah-video   (flock cache/slot_unggah_video.json, maks 3 slot)
        POST packer/upload-video-packing ─► kunci_sesi(GET_LOCK) → SELECT sesi → terapkan_potongan
              (baca spool status.json, file_get_contents + append ke berkas, tulis status.json)
              → UPDATE tblvideopacking (ukuran, durasi) → ubah_slot(lepas) → RELEASE_LOCK
        gagal: ulang ≤4× (timeout 40 dtk) ; antrean >60 potongan → rekaman DIHENTIKAN
  scan 2 (≥ jeda minimum) → tersimpan ke tblpacking → ekor adaptif 5–15 dtk → recorder.stop()
  Cron tiap menit: finalisasi (remux ffmpeg -c copy) ; 03.00–07.00: pindah SSD→HDD (SHA-1)
```

Semua endpoint (`izin`, `upload`, `catat-kejadian`, `scan`) ada di controller `Packer` yang memuat
`MY_Controller::__construct` penuh: baca berkas session (memuat `html_menu_tree`), `validate`, cek penanda
bootstrap, `ambil_menu_tree`, `terapkan_mode_arsip`, lalu 5 model.

## 3. Data produksi (diukur 9 Des 2026, read-only)

| Hari | Video | TERPUTUS | GB | PC |
|---|---|---|---|---|
| 30 Nov–5 Des (rata-rata) | ±4.950 | 3–21 (0,06–0,42%) | 74–86 | 11–17 |
| **7 Des (puncak + insiden HDD)** | **7.573** | **25 (0,33%)** | **121** | 10 |
| 8 Des (SSD tingkat-1 aktif) | 5.592 | 12 (0,21%) | 79 | 9 |

- **Koreksi (Tahap 0):** `unggah_slot_maks` di produksi = **20**, bukan 3. Dengan ±16 PC izin hampir selalu diberikan, jadi
  request `izin` nyaris murni biaya tambahan (Tahap 1c makin beralasan).
- Rata-rata durasi 27 dtk → ±14 potongan per video; ±16 MB per video; jam sibuk ±650 video/jam.
- Puncak unggahan hari ini **149 permintaan/menit (±2,5/dtk)**; 10:00–13:18: 13.886 `upload` dan
  12.893 `izin` (rasio 0,93, jadi izin hampir menggandakan jumlah request); semua balasan HTTP 200.
- Insiden 7 Des (`kejadian_video.log`): `potongan_tertunda` 7.371 (hari normal 250–340),
  `unggah_ulang` 587, `antrean_penuh` 237 (terbanyak GB-07/08/09), `potongan_gagal` 121. PC di LAN ikut
  gagal, jadi penyebabnya sisi server (disk), bukan jaringan klien.
- `kamera_pc.log` 7–9 Des: semua PC GB memakai **H.264 GPU**, fps terukur 17,7–19,1. Rekaman di bawah
  14,4 fps: 2–12% (tertinggi GB-07 11,8%, GB-05 7,5%). Beberapa PC GB masih 18 fps karena **belum F5**
  (JS baru hanya termuat saat halaman dimuat ulang penuh).
- Server: Xeon E5-2680 v4 (14 inti/28 thread), RAM 15,9 GB (MariaDB 2,8 GB, Apache 470 MB), SSD C: bebas
  321 GB (berbagi dengan MariaDB), D: bebas 1,6 TB. Apache MPM winnt `ThreadsPerChild 150`. Query scan
  semuanya terindeks (`tblprintresi.noresi` UNIQUE, `tblpacking(id_resi,tanggal_packing)`), jadi
  keterlambatan scan lebih mungkin dari bootstrap/render/request ekstra daripada dari database.
- Temuan sampingan: `access.log` 1,3 GB dan `ssl_request.log` 0,86 GB tanpa rotasi (di C: yang sama
  dengan video); `error.log` berisi 14.956 baris `VirtualProtect() failed [87]` (belum ditelusuri
  apakah masih baru).

## 4. Titik lemah, diurutkan menurut dampak saat volume naik

| # | Titik lemah | Bukti | Gejala bila volume ×3 |
|---|---|---|---|
| H1 | 2 request penuh per potongan, tiap request menanggung bootstrap CI + session file + 5 model | rasio izin:unggah 0,93; kode `Packer::__construct` | ±16 req/dtk hanya untuk video; CPU PHP naik, scan ikut antre |
| H2 | 1 `UPDATE tblvideopacking` + `SELECT` + `GET_LOCK` per potongan | `upload_video_packing` | tulis DB ±7/dtk; kunci menahan thread sampai 20 dtk |
| H3 | Thread Apache dipakai bersama: unggahan (timeout 40 dtk, ×3 aliran per PC) dan scan | `ThreadsPerChild 150` | 40 PC × 3 aliran = 120 thread; scan menunggu thread = "delay lambat" |
| H4 | SSD C: ±320 GB, dibatasi sisa minimum 100 GB | `video_packing_sisa_min_gb` | ×3 = ±240 GB/hari: 1 malam pindah gagal → rekaman jatuh ke HDD (kasus 7 Des) |
| C1 | Potongan gagal 4× → sesi ditandai rusak, sisanya dibuang; antrean hanya memori | `tandaiRusak`, `sesiRusak` | jaringan jelek sesaat = video terpotong permanen |
| C2 | Antrean >60 potongan → rekaman dihentikan | `MAKS_ANTRIAN` | server lambat 2 menit = semua PC berhenti merekam serentak (7 Des) |
| C3 | Tab ditutup/crash = potongan di memori hilang; tidak bisa dilanjutkan | `tab_ditutup` | kehilangan sampai 2 dtk terakhir + rekaman bagian-2 |
| C4 | Perbaikan JS hanya aktif setelah F5 per PC | PC GB masih 18 fps | perbaikan tidak merata, sulit membandingkan |
| S1 | Tiap scan: render seluruh view + spinner + 1 request DataTables | log: ±2.7 rb scan, ±2.7 rb `get-scan-packer-data` | scan terasa lambat saat server sibuk |
| O1 | Tidak ada pengukuran waktu respons dan tidak ada audit "video utuh" | Apache `combined` tanpa `%D` | masalah baru baru ketahuan setelah CS komplain |

## 5. Rancangan bertahap

Tiap tahap: **cabang sendiri** dari `master` (`feature/optimasi-webcam-N`), merge `--no-ff`, bisa
dibatalkan dengan revert. Tidak ada perubahan skema database tanpa persetujuan terpisah (kolom baru
memaksa sinkron arsip melewati tabel sampai skema arsip disamakan).

### Tahap 0 — Ukur dulu (tanpa mengubah perilaku)
- **Lingkungan uji** (§6.1) dan **generator data palsu** (§6.2).
- **Instrumentasi waktu**: `register_shutdown_function` di `Packer` mencatat `endpoint, waktu_ms, memori,
  jumlah query` ke `application/logs/waktu_packer.log` untuk `scan`, `upload`, `izin`, `get-scan-packer-data`
  (disampel 1:1 selama pengukuran). Tidak mengubah `httpd.conf`.
- **Audit kelengkapan video** (skrip baca-saja di `dev_tools/`): per berkas hari ini, ffprobe durasi
  vs `durasi_detik` laporan, fps efektif, jumlah frame. Hasil CSV, tanpa kolom baru.
- **Baseline beban** di salinan uji: 1×, 2×, 3× dari puncak nyata. Hasil jadi angka pembanding semua tahap.
- Keluaran: laporan `docs/` berisi P50/P95/P99 tiap endpoint, req/dtk, CPU, IO, titik patah.
- **Gerbang**: angka baseline disetujui; target tahap berikutnya ditetapkan dari angka, bukan tebakan.

### Tahap 1 — Host: kurangi biaya per potongan (sisi server)
- **1a.** Controller khusus `Video_unggah` (turunan `CI_Controller`, cek session + role saja, tanpa
  `ambil_menu_tree`, bootstrap, mode arsip, 5 model). Route lama (`packer/upload-video-packing`,
  `izin-unggah-video`, `catat-kejadian-video`, `batalkan-video-packing`) **tetap hidup sebagai alias**,
  jadi PC yang belum F5 tidak rusak.
- **1b.** `UPDATE tblvideopacking` hanya di potongan pertama, tiap ±10 potongan, dan penutup; progres
  per potongan cukup di `status.json`. Cron `tutup_video_menggantung` dibaca ulang supaya `TERPUTUS` tetap
  memakai durasi akurat (dari `status.json` bila DB tertinggal).
- **1c.** Izin unggah **adaptif**: balasan upload memuat `perlu_izin` (false saat beban rendah); klien
  hanya minta izin bila baru lambat (>3 dtk) atau server bilang sibuk. Tujuan: ±−45% jumlah request.
- **1d.** Apache: `ThreadsPerChild` 150 → 300 dan `Timeout` ditinjau (butuh restart; di luar jam kerja;
  perubahan `httpd.conf` dicatat di `docs/`). Rotasi `access.log`/`ssl_request.log`.
- **Risiko**: konsumen `durasi_detik`/`ukuran_byte` baris `MEREKAM` (Penyimpanan Video, CS) —
  dicari dulu lewat grep sebelum 1b. **Rollback**: revert merge; route lama tidak pernah dihapus.
- **Target** (ditetapkan ulang dari Tahap 0): request/video ≤ −45%, P95 unggah ≤ 1,5 dtk, P95 scan tidak
  naik, tidak ada potongan hilang di uji kegagalan §6.4.

### Tahap 2 — Client: video tidak boleh terpotong
- **2a. Penyangga disk (IndexedDB)**: tiap potongan ditulis ke IndexedDB **sebelum** dikirim, dihapus
  setelah server mengakui (`selesai`/`ditulis`/`duplikat`). Potongan yang gagal 4× **ditahan** (bukan
  dibuang): dicoba lagi dengan backoff, dan saat halaman dibuka lagi sisa antrean dikirim dengan
  `kode_sesi` yang sama (server sudah idempoten menurut `seq`, §3.3 VIDEO_PACKING). Batas kuota +
  `navigator.storage.persist()`; bila IndexedDB tidak tersedia, jatuh ke perilaku sekarang.
- **2b.** `MAKS_ANTRIAN` 60 potongan diganti batas **byte** yang menghitung penyangga disk, sehingga
  server lambat tidak lagi menghentikan rekaman selama disk lokal masih muat. Tambahkan **AIMD**
  (paralel 1–3 naik/turun menurut RTT) menggantikan `MAKS_PARALEL` tetap.
- **2c.** Potongan 2 dtk → 4 dtk **hanya setelah 2a lulus** (request ÷2; risiko kehilangan potongan
  terakhir sudah ditutup penyangga). Ini keputusan terpisah, §8.
- **2d.** **Versi JS**: balasan unggah memuat `js_versi`; bila berbeda dan klien sedang tidak merekam,
  tampil spanduk "Muat ulang untuk pembaruan" lalu muat ulang sendiri saat idle. Menutup C4.
- **Risiko**: kuota/privasi IndexedDB, potongan lama menumpuk di PC yang jarang dibuka (dibatasi umur 6 jam
  sama seperti spool server). **Rollback**: sakelar `PENYANGGA_DISK=false` di JS + revert.

### Tahap 3 — Scan cepat (hanya bila Tahap 0 membuktikan perlu)
- Sertakan daftar SKU di JSON scan dan render di klien, **hapus request DataTables kedua**.
- Hindari penggantian seluruh `.page-content-wrap` + spinner saat scan; hanya bagian layar scan yang diperbarui.
- Perhatian: `PackerVideo.sinkron` dan `pantauHalaman` bergantung pada penanda root; ubah bersama dan uji
  bahwa kamera tidak mati. Hanya dikerjakan bila P95 scan baseline > 400 ms atau keluhan terbukti.

### Tahap 4 — Kapasitas dan pengawasan
- Audit kelengkapan terjadwal (dari Tahap 0) + ringkasan harian "video bermasalah" (durasi file < laporan − 2 dtk).
- Peringatan dini (Pusher/menu Penyimpanan Video) bila `antrean_penuh`, `potongan_gagal`, sisa SSD < ambang.
- Jendela pindah SSD→HDD diperluas atau jalan juga siang hari dengan batas laju, supaya ×3 muat.
- Opsional: instance Apache terpisah untuk unggahan (port lain, sertifikat sama). Hanya bila Tahap 1d
  tidak cukup menurut uji beban; ini perubahan operasional besar.

### Tahap 5 — Penerimaan dan rilis bertahap
- Uji penerimaan penuh (§6) pada versi gabungan, lalu **kanari 2 PC → 6 PC → semua** dengan F5 terjadwal,
  tiap langkah dipantau dengan audit Tahap 0/4. Kriteria mundur di §7.

## 6. Strategi pengujian (data palsu, langsung dan lewat browser)

### 6.1 Lingkungan
- Mesin ini **tidak punya `iresis-dev`**; satu-satunya server juga melayani 16 klien. Maka: `git worktree`
  di luar `htdocs`, `secrets.php` salinan dengan DB `iresis_uji_optimasi` (user `iresis_app`),
  `video_packing_dir` + `video_packing_dir_cepat` ke folder uji (mis. `C:\uji-video\…`), `pusher_aktif=FALSE`,
  cookie session berbeda. Pola dari memori `reference_uji_browser_worktree`.
- Server uji = **instance Apache kedua** (port lain, konfigurasi sendiri, `ThreadsPerChild` sama dengan
  produksi) — `php -S` itu satu thread dan tidak bisa menguji konkurensi.
- **Uji beban hanya di luar jam kerja (setelah 22.00)**, dengan kenaikan beban bertahap dan tombol henti,
  karena berbagi CPU/disk dengan produksi. Uji fungsional kecil boleh kapan saja.
- DB uji dibuat dengan `CREATE DATABASE` + salinan struktur (dan irisan data kecil bila perlu) dari
  `iresis_prod`; produksi hanya dibaca.

### 6.2 Data palsu
- Akun uji (`tbluser`), pegawai, dan `nama_pk` per "PC virtual" lewat **INSERT** di DB uji.
- Resi palsu berawalan `UJI-OPT-NNNNNN`: `INSERT` ke `tblprintresi`, `tbldetailprintresi`,
  `tblresiambilbarang` sehingga lolos `periksa_kelayakan_packing`. Jumlah sesuai skenario (sampai 20.000).
- Video palsu: satu klip 1080p H.264/Matroska (±40 dtk) dibuat dengan ffmpeg dari pola uji; dipotong
  per byte menjadi potongan ±1 MB. Karena server hanya menyambung byte, **uji integritas = SHA-256 berkas
  hasil == SHA-256 klip asli** dan ffprobe durasi sama.
- **Tidak ada `DELETE`/`DROP`/`TRUNCATE`** (aturan proyek). Data uji dibiarkan; tiap putaran memakai
  awalan resi unik. Berkas uji di folder uji dibersihkan manual oleh pengguna bila perlu.

### 6.3 Uji langsung (tanpa browser): generator beban
Skrip di `dev_tools/` (tidak di-commit), memakai login nyata ke server uji dan memanggil endpoint yang
sama dengan browser, **N PC virtual paralel** yang menjalankan siklus penuh: scan 1 → unggah potongan
berjeda 2 dtk → scan 2 → ekor → verifikasi. Skenario:

| Kode | Skenario | Lulus bila |
|---|---|---|
| L1 | 1×, 2×, 3× puncak nyata, 30 menit tiap tingkat | 0 potongan hilang, 0 berkas tak identik, P95 sesuai target |
| L2 | Potongan duplikat, terbalik urutan, hilang-lalu-dikirim-ulang | hasil identik; `hasil` = duplikat/ditunda benar |
| L3 | Klien lambat (≈1 Mbps) dan klien hilang di tengah lalu lanjut (kode_sesi sama) | berkas lengkap setelah lanjut; tanpa bagian-2 |
| L4 | Server tersendat: lambatkan disk (salin besar di folder uji), `GET_LOCK` berebut | tidak ada `GAGAL`; antrean klien pulih |
| L5 | Restart Apache uji di tengah unggahan | klien mengirim ulang, berkas utuh |
| L6 | Scan berbarengan beban unggah (jalur scan diukur terpisah) | P95 scan tidak memburuk > 20% dari baseline |
| L7 | Batas: sesi >90 dtk, 1.000 potongan, sesi dibatalkan saat potongan di jalan | perilaku sama seperti sekarang |
| L8 | Semua skenario di atas dengan **route lama** (JS lama) dan **route baru** | kompatibel kedua arah |

### 6.4 Uji lewat browser (alur sebenarnya)
- Chrome nyata dengan **kamera tiruan** (canvas `captureStream`, cara yang sudah terbukti 24 Nov di
  `docs/UJI_VIDEO_RECORDER_YATIM.md`) dipicu lewat panel Browser; pemadaman/penurunan jaringan lewat
  proxy tipis (jeda/jatuhkan request) atau throttling DevTools.
- Skenario: B1 alur normal (scan → rekam → scan 2 → tersimpan → CS memutar); B2 scan ganda cepat;
  B3 jaringan putus 30/90/300 detik lalu pulih (video harus utuh bila penyangga aktif); B4 tab ditutup
  lalu dibuka lagi (sisa potongan terkirim); B5 server 500/timeout/HTML login; B6 kamera dicabut;
  B7 ganti resi di tengah rekaman; B8 Batal Scan; B9 8–16 tab/konteks paralel; B10 versi JS lama lalu
  baru (spanduk muat-ulang); B11 tab disembunyikan/diminimalkan 10 menit (throttling timer).
- Tiap skenario dicek: layar, `kejadian_video.log`, baris `tblvideopacking`, ffprobe + SHA-256 berkas,
  konsol browser tanpa error, dan CS bisa memutar video (Range/seek).

### 6.5 Bukti yang disimpan
Satu berkas hasil per tahap di `docs/` (tabel skenario, angka sebelum/sesudah, log ringkas), ditulis di
pesan merge commit seperti kebiasaan `docs/UJI_REGRESI.md`. Jalankan juga `php -l` tiap PHP yang berubah
dan `tests/smoke_scan.php`.

## 7. Target dan kriteria mundur

| Ukuran | Sekarang | Target akhir |
|---|---|---|
| Rekaman `TERPUTUS` per hari | 0,06–0,42% (puncak 0,33%) | ≤ 0,05% dan 0 pada uji L1–L5 |
| Video utuh (durasi berkas ≥ laporan − 2 dtk) | belum diukur | ≥ 99,9% |
| Request per video | ±32 | turun ≥ 45% (Tahap 1) lalu ÷2 bila 2c disetujui |
| P95 unggah per potongan | belum diukur | ≤ 1,5 dtk pada 3× puncak |
| P95 scan (server) | belum diukur | tidak lebih buruk dari baseline; sasaran ditetapkan setelah Tahap 0 |
| Potongan hilang pada uji kegagalan | n/a | 0 |

**Mundur** bila: ada satu berkas uji tak identik, kanari menaikkan `TERPUTUS` atau P95 scan > 20% dari
baseline, atau CS gagal memutar video. Mundur = revert merge + F5 terjadwal; route lama selalu tersedia.

## 8. Keputusan yang saya butuhkan dari Anda

1. **Setujui Tahap 0** (pengukuran + lingkungan uji) sebagai langkah pertama?
2. **Jam uji beban**: setuju hanya setelah 22.00 karena server uji berbagi mesin dengan produksi?
3. **Alat uji browser paralel**: cukup panel Browser + kamera canvas, atau boleh memasang `playwright`
   (pustaka dev di luar repo, memakai Chrome yang sudah ada) untuk menjalankan 8–16 tab sekaligus?
   Rekomendasi saya: pasang, hanya untuk uji B9.
4. **Potongan 2 → 4 detik** (Tahap 2c): dikerjakan setelah penyangga disk lulus uji, atau tetap 2 detik?
5. **Perubahan `httpd.conf`** (Tahap 1d, butuh restart Apache di luar jam kerja): boleh dikerjakan terpisah
   dengan persetujuan jadwal Anda?
