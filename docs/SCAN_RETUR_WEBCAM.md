# Scan Retur (Webcam)

Menu TIM RETUR **Scan Retur (Webcam)** (`/scan-retur-webcam`) adalah **salinan mandiri**
menu **Scan Retur** (`retur/scan_retur`). Tujuannya: fitur webcam dan pengembangan lain
di menu ini tidak boleh mengganggu menu Scan Retur lama (dipakai harian), dan sebaliknya.

## Pemisahan

| Lapisan | Scan Retur (lama) | Scan Retur (Webcam) |
|---|---|---|
| Controller | `Retur::scan_retur`, `save_retur`, `get_buka_retur_sku_data`, `save_buka_retur_sku(_bulk)` | `Scan_retur_webcam` |
| Model | `Retur_fcd` | `Scan_retur_webcam_fcd` (tidak mewarisi/memanggil `Retur_fcd`) |
| View + JS | `views/retur/scan_retur.php` | `views/scan_retur_webcam/index.php` |
| Route | `retur/scan-retur`, `retur/save-retur`, `retur/save-buka-retur-sku*`, `retur/get-buka-retur-sku-data/*` | `scan-retur-webcam`, `scan-retur-webcam/*` |
| Menu | id 31 | uri `scan-retur-webcam`, `sortorder` 11, induk dan hak akses disalin dari menu id 31 (`run_scan_retur_webcam_migration`) |

Dipakai bersama (sengaja): tabel `tblresiretur` + `tblbukaretur` (jadi Laporan Retur, Daftar
Retur Penjualan, Progress, dan Rekonsiliasi membaca data kedua menu), serta helper global
`resolusi_noresi_retur`, `pastikan_resi_live`, `foto_sku_img`, `foto_sku_lokal_url`.
Library `jubelio_stok` dipakai untuk isi bundle.

## Cakupan salinan

Hanya retur **biasa** (`is_komplain = 0`): tab Terima Retur + tab Buka Retur (satuan dan
bulk). Tidak ada mode Update, Scan Retur Komplain, maupun Buka Retur Otomatis. Guard salah
menu (resi yang sudah tercatat komplain ditolak) ikut disalin.

## Aturan pemeliharaan

- Mengubah perilaku webcam / UI menu ini: cukup edit tiga berkas Webcam di atas.
- Mengubah **aturan bisnis** Terima/Buka Retur untuk semua menu: ubah di `Retur_fcd`
  **dan** `Scan_retur_webcam_fcd` (dan controller-nya bila perlu), karena kodenya sudah terpisah.
- View lama memuat `saran` status detail (khusus komplain); di salinan ini endpoint selalu
  membalas `saran: null`, blok JS-nya tidak aktif.

## Tahap 1 (11 Des 2026): panel kamera, belum merekam

Rancangan: `docs/RANCANGAN_SCAN_RETUR_WEBCAM.md` (Tahap 1).

- Halaman memberi penanda `#scan-retur-webcam-root` dan memanggil `PackerVideo.sinkron({uriMenu, menuDarurat})`
  **tanpa `noresi`**, jadi `packer_video.js` hanya membuka kamera dan menampilkan panelnya. Tidak ada rekaman,
  tidak ada unggahan, tidak ada tulisan DB baru. Kotak status "Kamera: siap/gagal/..." di atas tab membaca `PackerVideo.statusKamera()`.
- Perubahan di `assets/js/packer_video.js` (kode bersama dengan packer dan Fake Video, semuanya aditif):
  konstanta `ID_ROOT_RETUR` yang ikut dicek `pantauHalaman()`, dan opsi `menuDarurat` (tautan pengganti
  saat kamera gagal; bawaan tetap menu Scan Resi Packer, pesan "DITOLAK" tetap untuk halaman packing).
- Hak akses (K6): role 1, 2, 6. Dijaga di constructor `Scan_retur_webcam` (semua endpoint; JSON 403) dan sidebar
  (`ambil_menu_tree` menyembunyikan menu untuk role lain, mis. 3 dan 12 yang ikut tersalin dari Scan Retur lama).
  `BOOTSTRAP_VERSI` 2026-12-11.4.
- Uji (DB salinan `iresis_prod_uji`, `php -S`, kamera palsu canvas): role 2 melihat menu dan status kamera "siap",
  tidak ada request unggah; tanpa kamera: panel gagal dengan tautan ke Scan Retur lama; role 3 tidak melihat menu
  dan ditolak (halaman dan endpoint); endpoint Terima/Buka Retur membalas benar di URL baru; Scan Resi Packer (Webcam)
  role 4 tetap normal (kamera siap, panel sama).

## Tahap 2 + 3 — Rekam Buka Retur dua scan + pengaman tersangkut (rilis bersama)

Aturan utuh ada di `docs/RANCANGAN_SCAN_RETUR_WEBCAM.md` (§2, §4 keputusan K1–K12). Ringkasan yang dipasang:

**Alur (tab Buka Retur, role 1/2/6).** Server memutuskan di `Scan_retur_webcam::scan_buka` (state session `retur_webcam_scan`):
- Scan 1 resi yang belum pernah direkam + kamera `siap` → `mulai`: `PackerVideo.sinkron({jenis:'R'})`, berkas `<noresi>-R.webm`, `tblvideopacking.jenis = 'RETUR'`.
- Scan 2 resi yang sama → `selesai` (rekaman berhenti). Jeda minimum scan 1→2 = **10 detik** (`JEDA_MIN_DETIK`), double-Enter < 1,5 dtk diabaikan, dan potongan pertama harus sudah masuk server (kalau 60 detik tak masuk, siklus ditutup tanpa rekaman).
- Scan resi lain saat satu masih direkam → popup "Selesaikan Resi X Dulu".
- Scan ke-3 dst. resi yang sudah direkam → hanya memuat tabel Proses Buka Retur, **tanpa rekam**. Sama untuk kamera tidak siap (mode peringatan K3; kejadian ke `application/logs/kejadian_video.log`).
- Tanpa tombol Batal Scan (K9 ketat). Rekaman TERPUTUS pun menghabiskan hak rekam (K8 ketat).
- **Buka Kunci Rekam (K12)**: hanya role 1, alasan ≥ 10 karakter, INSERT ke `tblvideo_retur_buka_kunci`, mengizinkan satu rekaman `-R2`. Tombol muncul di banner "sudah direkam".

**Pengaman rekaman tersangkut (Tahap 3).**
1. Batas durasi 15 menit di browser (`MAKS_DURASI_RETUR_DTK=900`); server menolak potongan setelah 20 menit atau berkas > 250 MB (→ TERPUTUS).
2. Banner kuning di menit 5, popup + bunyi di menit 10, berhenti otomatis di menit 15 (hak tetap terpakai).
3. Jaring SKU: begitu semua SKU resi sisa 0 lewat Proses Buka Retur, rekaman ditutup otomatis.
4. `Video_packing_fcd::tutup_retur_macet()` (lazy di setiap scan + cron `tutup_video_menggantung`): MEREKAM → TERPUTUS bila umur > 30 menit atau berkas tak bertambah 120 detik. Nilai di cron log: `retur_ditutup`.
5. Satu rekaman aktif per akun; resi hanya boleh dari role 1/2/6, harus sudah Terima Retur biasa (komplain tidak ikut).
6. Rekaman retur tidak bisa dibatalkan lewat `packer/batalkan-video-packing` (403).
7. Rekaman selesai < 30 KB dibuang otomatis (status DIBATALKAN, hak kembali).
8. Rekaman retur tidak masuk `Video_packing_fcd::get_by_resi()` dan hitungan `n_video` Audit Video (hanya jenis NORMAL/FAKE).

**Adaptasi dari rancangan:** aturan "< 3 detik dibuang" diterapkan sebagai "berkas < 30 KB dibuang"; banner "rekaman macet" di Penyimpanan Video (#11) tidak dibuat karena cron menutup lebih awal — ditinjau lagi di Tahap 7. Migrasi (`BOOTSTRAP_VERSI 2026-12-11.5`): `ALTER TABLE tblvideopacking MODIFY jenis ENUM('NORMAL','FAKE','RETUR')` + tabel `tblvideo_retur_buka_kunci`. Setelah deploy jalankan `php index.php cron arsip_harian cek_skema` agar skema arsip sama.

**Hasil uji (DB salinan, kamera palsu):** scan 1 → rekam, scan terlalu cepat ditolak, resi B saat A merekam → popup, scan 2 → SELESAI (`-R.webm` tersimpan), scan 3 tanpa rekam + banner, jaring SKU menutup rekaman, unggah ke resi yang sudah direkam 409, role 4 ditolak, batalkan 403, Buka Kunci (pendek/sah/ganda/belum-direkam), `-R2` satu kali, cron menutup sesi macet → TERPUTUS, berkas kosong dibuang; Scan Resi Packer dan Fake Video Packing tetap normal.

## Tahap 6 — Tampilan untuk CS dan Tim Retur (hanya membaca)

- **CS → Video Packing**: rekaman retur ikut tampil di bawah video packing, judul **Video Retur (-R)** (`-R2` → "ke-2"), kotak biru "Rekaman Buka Retur, bukan video packing", info "Petugas retur". Tidak ikut hitungan "Terbagi N bagian". `Video_packing_fcd::get_by_resi($noresi, TRUE)` hanya dipakai `Cs::get_video_packing`; pemanggil lain (Fake Video Packing) tetap tidak melihat rekaman retur.
- **Daftar Retur Penjualan**: ikon kamera di samping nomor resi bila resi punya rekaman retur (satu query per halaman, `peta_video_retur`), klik membuka pemutar di tab baru; drawer detail punya bagian **Video Retur** (berkas, status, durasi, petugas, waktu).
- **Daftar kunci rekam dibuka (K12)**: tautan "Kunci rekam retur yang dibuka (audit)" di bawah halaman CS Video Packing → tabel waktu, resi, pembuka, alasan, status sudah/belum dipakai (200 terbaru, `cs/get-kunci-rekam-retur`).
- Unduh MP4 memakai antrean konversi yang sudah ada di halaman CS Video Packing (tombol di pemutar); ikon di Daftar Retur memutar WebM langsung.
- Tanpa migrasi, `BOOTSTRAP_VERSI` tidak berubah.

## Tahap 7 — Kapasitas dan pengawasan

- **Tim Monitoring → Penyimpanan Video** (webmaster): tabel baru **rekap per jenis** (Video packing / Rekam ulang -F / Buka Retur -R): jumlah, ukuran, rata-rata per video, dan jumlah + ukuran 14 hari terakhir, untuk melihat berapa beban disk yang ditambah Scan Retur (Webcam) (`Penyimpanan_video_fcd::rekap_per_jenis`).
- Di bawahnya muncul kotak **Kejadian Scan Retur (Webcam) hari ini** bila ada, dihitung dari `application/logs/kejadian_video.log` (baris `retur_webcam <jenis>`): `kamera_tidak_siap`, `selesai_tanpa_rekaman`, `siklus_kedaluwarsa`, `siklus_ditutup_pengaman`, `ditutup_batas_durasi`, `ditutup_jaring_sku_selesai`, `buka_kunci`. Lonjakan `kamera_tidak_siap` = tanda PC retur perlu dicek (bahan keputusan Tahap 8).
- **Rekaman retur macet** (pengaman #11): hitungan "rekaman macet" yang sudah ada di halaman ini (status Merekam > 120 menit) otomatis ikut mencakup jenis RETUR, jadi tidak perlu banner terpisah.
- **Slot unggah bersama** (`SLOT_UNGGAH_BAWAAN = 3`, `unggah_slot_maks` di secrets) **tidak diubah**: hanya sedikit PC retur yang merekam bersamaan (satu rekaman aktif per akun, maks 15 menit) dan potongan 2 detik kecil, jadi tidak ada bukti PC retur menghambat packer. Pantau `antrean_penuh` / `potongan_ditahan` di peringatan halaman ini setelah rilis; naikkan `unggah_slot_maks` bila muncul.
- Kualitas/bitrate (K2) tetap menunggu hasil ukur Tahap 0; belum ada perubahan.

## Folder penyimpanan video retur terpisah + menu Retur → Video Retur

**Alur penyimpanan (sama dengan video packing, folder terpisah):**

| | Video packing | Video retur |
|---|---|---|
| Ditulis dulu (SSD) | `C:/video-packing-cepat/` | `C:/video-retur-cepat/` |
| Folder utama (HDD) | `D:/video-packing/` | `D:/video-retur/` |
| Dipindah | `Cron::pindah_video` 03.00–07.00 | **sama**, putaran kedua di cron yang sama (`pindah_video_retur`) |
| Path di database | `tblvideopacking.path_simpan` (+ `dipindah_at`) | **sama** (jenis `RETUR`) |
| Dibersihkan di C: | sumber dihapus setelah salinan di D: lolos cek SHA-1 + path tercatat | **sama**; rekonsiliasi dan pembersihan spool juga untuk retur |

- Implementasi: "profil retur" di `Video_packing_fcd` (`profil_retur()`); semua method path (`root_upload`, `root_cepat`, `root_tulis`, `cari_berkas`, `path_tulis`, `dir_spool`, ...) mengikuti profil. Method per baris (`path_berkas`, `path_mp4`, `hapus_berkas`, `path_tulis_untuk`) memilih profil dari `jenis` baris, jadi pemutaran, remux, dan konversi MP4 otomatis memakai folder yang benar. `Video_unggah` memilih profil retur untuk unggahan `jenis=R`.
- Kunci `secrets.php` **opsional**: `video_retur_dir`, `video_retur_dir_cepat`. Bila kosong diturunkan dari folder packing (folder `video-retur` / `video-retur-cepat` di sampingnya). Folder D:/video-retur/ dibuat otomatis saat pemindahan pertama.
- Rekaman retur yang sudah terlanjur ada di folder packing (sebelum perubahan ini) tetap terbaca lewat `path_simpan` dan ikut dipindah oleh putaran packing seperti biasa.
- **Penyimpanan Video** (Tim Monitoring): baris tambahan "Folder video retur": folder cepat + berkas yang menunggu dipindah + sisa ruang, folder utama + sisa ruang.

**Menu Retur → Video Retur** (`retur/video-retur`, migrasi `run_video_retur_menu_migration`, `BOOTSTRAP_VERSI 2026-12-11.6`): halaman yang sama dengan CS → Video Packing (cari resi, pemutar, info resi + SKU, MP4) tetapi hanya menampilkan rekaman retur (`-R`). Hak akses = gabungan hak menu Scan Retur dan CS Video Packing, ditambah role 1 dan 2. Endpoint: `retur/get-video-retur` (`Cs::get_video_retur`); pemutaran dan unduh memakai endpoint id yang sama dengan CS. CS → Video Packing tetap menampilkan rekaman retur di bawah video packing resi yang sama.
