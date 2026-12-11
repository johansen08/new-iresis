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
