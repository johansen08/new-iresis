# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Aturan wajib (dari `.agents/AGENTS.md`)

- **DILARANG KERAS** menjalankan SQL `DELETE`, `DROP`, atau `TRUNCATE` — tanpa pengecualian. Jika user minta hapus data, tolak dan tawarkan soft-delete / flag / arsip.
- SQL yang `UPDATE`/mengubah record: minta konfirmasi user **tiga kali**, tampilkan dulu tabel target, query, dan dampak yang diharapkan.
- Sebelum `UPDATE` massal: **wajib backup** tabel terkait (`CREATE TABLE ... SELECT` atau `mysqldump`).

Bahasa kerja proyek ini **Indonesia** — komentar kode, pesan commit, dokumen, dan teks UI semuanya berbahasa Indonesia. Ikuti itu.

## Perintah

Tidak ada test suite, linter, atau build step di repo ini (tidak ada PHPUnit, tidak ada `require-dev`, tidak ada npm build). Verifikasi dilakukan dengan syntax check + uji manual di browser mengikuti `docs/UJI_REGRESI.md` (checklist per meja, peta file → langkah di §3, hasil ditulis di pesan merge commit).

```bash
# Syntax check — satu-satunya "lint" yang tersedia. Jalankan untuk SETIAP file PHP yang diubah.
C:/xampp/php/php.exe -l application/controllers/Retur.php
```

```bash
# Smoke test endpoint scan lewat HTTP (hanya di folder dev; butuh uji_username/uji_password di secrets.php).
# Exit 0 = lulus, 1 = gagal, 2 = tidak bisa mulai. --baca-saja = tanpa menulis data. Lihat docs/UJI_REGRESI.md §2.3.
C:/xampp/php/php.exe tests/smoke_scan.php
```

```bash
# Dependency (Guzzle, PhpSpreadsheet, Pusher)
composer install
```

Aplikasi berjalan di Apache XAMPP pada port **80** (dan 443 untuk LAN HTTPS): `http://localhost/new-iresis/`. Login pakai akun dari tabel `tbluser`.

**Dua folder di PC yang sama (sejak 23 Sep 2026) — seharusnya:**
- `C:\xampp\htdocs\new-iresis` adalah **produksi**. Folder ini melayani 16 klien LAN, dan setiap simpan file langsung live. Jangan edit di sini; folder ini hanya menerima `git pull` (`docs/PANDUAN_PULL_PRODUKSI.md`).
- `C:\xampp\htdocs\iresis-dev` adalah tempat **pengembangan**: `http://localhost/iresis-dev/`, DB `iresis_dev` (salinan prod) lewat user MariaDB `iresis_dev` yang tidak punya akses ke `iresis_prod`. Cookie session, Pusher, dan folder video dipisah lewat `secrets.php`. Kerjakan dan uji di sini, merge, push, lalu pull di produksi. Detailnya di `docs/LINGKUNGAN_DEV.md`.

> **Kondisi aktual PC ini (dicek 1 Okt 2026): `iresis-dev` TIDAK ADA.** Mesin
> ini hanya punya `new-iresis`, dan itu dipakai sebagai PC produksi. Artinya
> working directory default untuk sesi Claude Code di PC ini **adalah folder
> produksi** — jangan asumsikan ada folder dev untuk diedit duluan. Sebelum
> mengedit kode di sini: buat branch (`feature/*`/`fix/*` dari `master`),
> jangan commit ke `master` langsung, dan beri tahu user bahwa checkout branch
> di working directory ini langsung mengubah apa yang disajikan ke 16 klien
> LAN (tidak ada isolasi dev). Kembalikan ke `master` sesegera mungkin setelah
> selesai diuji. Kalau user minta lingkungan dev dibuat ulang, ikuti
> `docs/LINGKUNGAN_DEV.md` §6.

```bash
"C:/xampp/mysql/bin/mysql.exe" -u root -e "SHOW DATABASES;"
```

```bash
# Endpoint cron — lewat HTTP butuh ?token= (= nilai `cron_token` di secrets.php); lewat CLI bebas token
C:/xampp/php/php.exe index.php cron finalisasi_video mp4
```

Script diagnostik sekali pakai **tidak di-commit** — `.gitignore` sudah membuang `dev_tools/`, `scratch/`, dan pola root seperti `check_*.php`, `describe_*.php`, `dump_db*.php`, `debug_*.php`. Taruh script investigasi di sana, bukan di `application/`.

## Arsitektur

CodeIgniter 3 + MySQL, PHP 7.4 secara nominal (`composer.json` pin platform `7.4.33`) tapi sudah dijalankan di PHP 8.2 — lihat commit `e48446d` untuk tambalan kompatibilitasnya. `ENVIRONMENT` di `index.php` default **`development`**, jadi `display_errors` menyala di mesin ini.

### Aplikasi ini SPA semu lewat AJAX — ini sumber bug paling sering

Navigasi menu tidak reload halaman. `assets/js/plugins.js` mem-fetch URL controller, lalu menaruh `data.view` ke `.page-content-wrap`. Sisi server: `MY_Controller::show()` merender view jadi string dan membalas **JSON** `{"view": "<html>", "message": ...}`.

Konsekuensinya: **satu byte output nyasar merusak seluruh halaman** — spasi sebelum tag PHP, PHP Warning, atau halaman error HTML CodeIgniter akan tercampur ke JSON, jQuery gagal parse, dan body mentah tampil sebagai teks di layar. Dua pertahanan yang sudah ada, jangan dibongkar:

- `application/core/MY_Controller.php` → `make_ajax_response($code, $message, $data)`: menghabiskan **semua** level output buffer (`while (ob_get_level() > 0) ob_end_clean()`), selalu kirim HTTP 200 dan sampaikan status di body JSON — karena `set_status_header(4xx)` di CI menghasilkan halaman HTML yang merusak parsing. Pakai helper ini untuk semua respon AJAX.
- `application/core/MY_Output.php`: memastikan `CI_Output::$final_output` berupa string, bukan NULL, supaya `str_replace()` di `_display()` tidak memicu *Deprecated* PHP 8.1+ yang ikut tercetak setelah JSON. Ini menutup controller yang tidak turun dari `MY_Controller` (`Cron`, `Login`).

Endpoint DataTables server-side membalas `{"data": [[...]]}` berisi **array string HTML yang sudah dirender di PHP** (termasuk tombol aksi dengan `onclick`), bukan data mentah — lihat `Qc_return::get_data()` sebagai contoh polanya.

### Bootstrap migrasi ter-gate versi

`MY_Controller::jalankan_bootstrap_sekali()` menjalankan deretan `run_*_migrations()` (DDL + auto-create menu + hak akses) **sekali per versi**, dijaga konstanta `BOOTSTRAP_VERSI` dan penanda file `application/cache/bootstrap_migrasi.txt`. Dulu blok ini jalan di setiap request dan memakan ~98 query + DDL (228 ms) bahkan di endpoint scan.

**Kalau Anda menambah migrasi atau menu baru di file itu, WAJIB naikkan `BOOTSTRAP_VERSI`** (format `YYYY-MM-DD.n`) — itu satu-satunya pemicu agar migrasi jalan ulang di server, sekaligus membuang cache pohon menu semua user.

### Menu & hak akses

Menu disimpan di tabel `menu`/`tblmenu` dengan `uri` + `parentid`, hak akses di `tblroleaccess` per `hakakses` (role id di session). `ambil_menu_tree()` membangun HTML menu via `application/helpers/menu_helper.php` dan **men-cache-nya di session** dengan kunci `BOOTSTRAP_VERSI|role` — jadi perubahan menu/role tidak terlihat user sampai versi dinaikkan atau session diperbarui. Pengecekan role per-tombol sering dilakukan manual di controller (`$this->data['user']['hakakses']`), bukan terpusat: `MY_Controller::validate()` saat ini praktis no-op.

### Routing

`application/config/routes.php` memuat **392 route eksplisit** yang memetakan URL ber-tanda-hubung ke method ber-underscore (`receipt/save-receipt` → `receipt/save_receipt`), sering didaftarkan dalam dua ejaan sekaligus. Endpoint baru yang dipanggil dari JS perlu entri di sini. `index_page` kosong + rewrite di `.htaccess`, jadi URL tanpa `index.php`.

### Controller & model

39 controller, 41 model (13 controller mati bawaan template lama — email blast, webhook, verification, dsb. — dihapus 17 Sep 2026; kalau butuh, ada di git history sebelum branch `chore/bersih-bersih-kode-mati`). Model utama per domain bersuffix **`_fcd`** (`Retur_fcd`, `Receipt_fcd`, …), di-load di constructor controller. `Status_performa` dan `Picker_performance` berfungsi tapi tidak ada di menu — hanya via URL langsung. Controller terbesar: `Retur.php` (3088 baris), `Report.php`, `Cs.php`, `Accounting.php` — perubahan di sana perlu hati-hati karena banyak method berbagi tabel retur yang sama.

Alur bisnis inti: **Receipt → Picking → Packing → Handover → Shipped**, dengan jalur paralel **Retur → Buka Retur → QC/Repair/Reject → Restock/Display → Finance/Accounting**. Peta lengkap area → controller → model → tabel ada di `HANDOFF.md` §2; detail per-controller di `docs/ANALISIS_PROGRAM.md`, skema tabel di `docs/DATABASE_STRUCTURE.md`, diagram alur di `docs/WORKFLOW_DIAGRAM.md`, alur lost scan lintas meja (HO → packer → tim picker) di `docs/LOST_SCAN.md`, alur menu packer Salah Ambil Special (batch resi 1 SKU/1 qty salah ambil → `tblmasalahpicker`) di `docs/SALAH_AMBIL_SPECIAL.md`, alur paket cancel (scan ditolak karena `CANCELED` → `tblcancel_paket_tolak`/`tblcancel_paket` via `Cancel_paket_fcd::catat_tolak()` di 7 titik penolakan → tim retur → restock; tahap 1 live, 2–3 rancangan) di `docs/PAKET_CANCEL.md`, aturan "wajib keluar hari ini" (12.00 semua MP, TikTok 15.00 bila batas kirim ≤ besok, cancel keluar dari angka, SHIPPED tanpa scan HO = sudah keluar) + hitungan OT/perbantuan packer untuk menu Tim Monitoring **Pemenuhan Kirim Harian** di `docs/PEMENUHAN_KIRIM_HARIAN.md`., menu Tim Finance **Pencairan Dana** (pesanan Completed sudah/belum cair, kolom `tblprintresi.tanggal_pencairan` diisi dari upload Excel; kolom itu wajib ada di prod **dan** arsip) di `docs/PENCAIRAN_DANA.md`, cek barang gedung baru (menu **Scan Resi GD-BR** + **Rekap Resi GD-BR** di Tim Monitoring: tahap RESI → GEDUNG BARU → PACKER, tabel `tblgdbr_*`) di `docs/GDBR.md`, menu Tim HO **Terima Retur** (retur ekspedisi + retur komplain, scan beruntun, menulis `tblresiretur` dengan `is_komplain` 0/1) di `docs/TERIMA_RETUR_HO.md`. Menu Laporan **Bonus Tahunan** (rekap picking & packing setahun dari snapshot berkas + unduhan 2 Excel; `cron bonus_tahunan <tahun>`) di `docs/BONUS_TAHUNAN.md`. Menu TIM CS **Fake Video Packing** (rekam ulang video resi yang sudah di-packing tapi videonya hilang → berkas `<noresi>-F.webm`, `tblvideopacking.jenis = FAKE`, tanpa menulis data packing) di `docs/FAKE_VIDEO_PACKING.md`. Kolom **Progress** Daftar Retur Penjualan (Belum Terima → Sudah Terima → Sudah Buka → Sudah Serah Terima → Sudah Verifikasi, petugas + tanggal/jam tiap tahap, tabel `tblretur_serah_terima`) di `docs/PROGRESS_RETUR.md`. Pesanan di tab Belum Terima & Sudah Verifikasi dicek ke Jubelio 3x sehari (task 06.30/11.30/20.30, `scripts/cek_status_retur_jubelio.py`): yang ternyata COMPLETED jadi status retur final `SELESAI (PESANAN COMPLETED)` (tidak boleh ditimpa upload Excel) di `docs/CEK_STATUS_RETUR_JUBELIO.md`. Menu TIM CS **Scan Resi Kurangan** (scan resi paket kurang, daftar + edit + hapus soft-delete, `tblresi_kurangan` dengan UNIQUE `noresi_aktif`) di `docs/SCAN_RESI_KURANGAN.md`. History per batch Upload Resi Spesial + menu TIM RESI **Update Picker Spesial** (ganti picker satu batch, tabel `tblresi_spesial_batch*`) di `docs/UPDATE_PICKER_SPESIAL.md`. Menu TIM RESI **Input SPX Instant** (pesanan SPX Instant yang resinya sengaja belum diambil: scan no pesanan → data live dari Jubelio → resi sementara `INSTANT-<tanggaljam>`, diganti resi asli otomatis oleh `Receipt_fcd::ganti_resi_instant()` saat upload; tabel `tblspx_instant`) di `docs/SPX_INSTANT.md`. Scan Picker, Packer Webcam, dan NDD New juga menerima **no pesanan** (`Receipt_fcd::resi_dari_scan()`) di `docs/SCAN_NO_PESANAN.md`.

### Kredensial

Tidak ada kredensial di file config. `application/config/secrets.php` (gitignored) mengembalikan array, dibaca lewat `iresis_secret('nama')` dari `secrets_load.php`; `database.php`, `pusher.php`, dan constructor `Cron` memanggil fungsi itu. Mesin baru: salin `secrets.php.example` → `secrets.php`. Aplikasi `exit()` dengan pesan jelas kalau file atau key-nya belum ada.

### Integrasi eksternal

- **Pusher** (notifikasi realtime): `models/Notification.php::send()` → `libraries/Pusher_lib.php`.
- **Jubelio**: tidak ada API stabil untuk unduh laporan (Telerik Report Server hanya bisa dipicu dari flow "Cetak" di UI-nya), jadi jalurnya browser automation Python di `scripts/*.py` yang lalu POST ke endpoint `cron/auto_upload_*`. Lihat `docs/AUTO_UPLOAD_RESI.md` dan `docs/AUTO_UPLOAD_RETUR_JUBELIO.md`. Task harian 22.00 **"IRESIS - Upload penjualan pesanan 3 bulan"** (`scripts/auto_upload_penjualan_pesanan.py`, unduh Daftar Penjualan 90 hari per potongan 7 hari → `cron/auto_upload_resi`, memperbarui status pesanan + tanggal/waktu retur; riwayat BERHASIL/GAGAL + alasan di `logs/riwayat_penjualan_pesanan*.csv`) dijelaskan di `docs/AUTO_UPLOAD_PENJUALAN_PESANAN.md`.
- **`Cron.php`**: auth via `?token=` yang dicocokkan ke `cron_token` di secrets, atau bebas token saat `is_cli()`. Isinya sekarang hanya `auto_upload_*` (dipanggil `scripts/*.py`), `check_resi_status`, `fix_resi_detail`, `tutup_video_menggantung`, `finalisasi_video` (task scheduler, tiap menit), dan `sinkron_foto_sku` (task harian 23.00: salin foto produk ke `C:oto-produk\` + isi `tblsku.foto_lokal`; browser pakai URL asli dulu, lokal cadangan lewat `assets/js/foto_sku.js`; Apache `Alias /foto-produk/`; helper `foto_sku_img()`/`foto_sku_lokal_url()`), dan `arsip_harian` (task 01.00 "IRESIS - Arsip harian": salin prod → `iresis_arsip` sebagai superset via `REPLACE INTO … SELECT` per batch dengan watermark di `iresis_arsip._arsip_status`; logika di `models/Arsip_fcd.php`, setelan `config/arsip.php`; job ini **tidak pernah** DELETE/UPDATE di prod). **Mode Arsip**: menu `arsip` (akses = roleaccess) memasang session `mode_arsip`; `MY_Controller::terapkan_mode_arsip()` di **akhir** constructor meng-`db_select` ke arsip + `SET SESSION TRANSACTION READ ONLY` — kalau menambah kode di constructor yang harus menyentuh prod, letakkan **sebelum** pemanggilan itu. Helper autoload `pastikan_resi_live($noresi)` (→ `Arsip_fcd::tarik_balik`, peta tabel `keluarga_resi` di config) dipanggil di pintu masuk retur/CS/detail resi/cancel order — kalau menambah alur baru yang mencari resi lama by `noresi`, panggil itu dulu. Backup arsip: task 02.30 via `scripts/backup_arsip_senyap.vbs`. **Purna** (`Cron::arsip_purna`, aktif di putaran malam sejak 21 Sep 2026 lewat `purna_aktif`) adalah satu-satunya kode yang menghapus di prod — per batch REPLACE → verifikasi PK di arsip → DELETE, dengan gerbang backup/sinkron ≤ 36 jam. `Cron::optimasi_tabel` (task 22.30 tgl 1) mengembalikan ruang disk. Seluruh alur di `docs/ARSIP_DATA.md`.
- **WhatsApp gateway & ngrok sudah dihapus** (17 Sep 2026, commit di branch `chore/hapus-wa-gateway-ngrok`). Kalau perlu lagi, sumbernya ada di git history sebelum commit itu.

## Standar coding (ringkas dari `docs/DEVELOPMENT_STANDARDS.md`)

- Respon AJAX: selalu bersihkan output buffer total sebelum kirim JSON (pakai `make_ajax_response()`).
- Operasi berat (upload SKU, export massal): `ini_set('memory_limit', '3072M')` dan `set_time_limit(0)` di awal method; sisi JS pakai `timeout: 600000`.
- Operasi DB krusial: matikan `$this->db->db_debug` sementara agar error tidak mencetak halaman HTML CI yang merusak JSON, lalu pulihkan nilainya. Selalu pakai `trans_start()`/`trans_complete()`.
- Upload: tampilkan urutan kolom Excel (A, B, C…) eksplisit di layar, sediakan progress tracking, dan tampilkan raw response saat parsing JSON gagal.

## Alur git

Branch utama **`master`** (branch `development` sudah dihapus 2026-09-12). Satu branch per pekerjaan lahir dari `master` (`feature/*` atau `fix/*`), pesan commit `tipe(modul): deskripsi` dalam bahasa Indonesia (`feat`, `fix`, `docs`, `chore`), merge balik dengan `--no-ff`, hapus branch dengan `-d` (jangan `-D`). Detailnya di `docs/DEVELOPMENT_STANDARDS.md` §6. Aset pihak ketiga wajib lokal, dilarang CDN (§5 dokumen yang sama).

Remote `origin` = `https://github.com/johansen08/new-iresis.git` (sejak 2026-09-12). Setelah merge ke `master`, `git push origin master`. Prosedur menarik perubahan ke PC produksi ada di `docs/PANDUAN_PULL_PRODUKSI.md`.

## Risiko yang sudah diketahui (jangan dianggap temuan baru)

Password user MD5 tanpa salt; `csrf_protection` dan `global_xss_filtering` keduanya `FALSE` di `config.php`; `enable_hooks` `FALSE`. `README.md` kosong. Konteks lengkapnya di `HANDOFF.md` §4.

`.htaccess` root adalah **whitelist**: hanya `index.php`, `assets/`, dan `favicon.ico` yang boleh diakses langsung dari browser; `.git`, `scripts/`, `docs/`, `dev_tools/`, `logs/`, `sql_migrations/`, `vendor/`, dan file root ber-ekstensi md/bat/ps1/sql/py/json/lock/xml/log/txt dijawab 403 (sejak 17 Sep 2026 — sebelumnya kredensial di `scripts/` dan seluruh `.git` bisa diunduh dari LAN). File yang memang harus bisa diunduh user taruh di bawah `assets/`.
