# Optimasi Packer Webcam — Tahap 1 (host: kurangi biaya per potongan)

Cabang `feature/optimasi-webcam-1`, 9 Desember 2026. Induk: `docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md`,
`docs/OPTIMASI_PACKER_WEBCAM_TAHAP0.md`.

## 1. Perubahan

| # | Perubahan | File |
|---|---|---|
| 1a | Controller `Video_unggah` (turunan `CI_Controller`) melayani unggah, izin, catat-kejadian; alamat lama dialihkan lewat routes (hyphen dan underscore). `batalkan-video-packing` tidak dipindah | `controllers/Video_unggah.php`, `config/routes.php`, `Packer.php` (metode dipindah) |
| 1b | `UPDATE tblvideopacking` hanya di potongan pertama (INSERT), tiap 10 potongan, dan penutup | `Video_unggah::POTONGAN_PER_UPDATE_DB` |
| 1c | Izin unggah adaptif di browser | `assets/js/packer_video.js` (`PAKAI_IZIN_ADAPTIF`) |
| – | Pencatat waktu dipindah ke helper bersama | `helpers/waktu_packer_helper.php` |
| 1d | **Usulan saja, belum diterapkan** (butuh restart Apache): lihat §4 | – |

Tidak ada perubahan skema database. Kompatibilitas: URL tidak berubah, jadi JS lama (belum F5) bekerja dengan server
baru, dan JS baru bekerja dengan server lama (izin tetap dilayani).

## 2. Pengujian (server uji :8091, DB `iresis_uji_optimasi`, data palsu)

| Uji | Hasil |
|---|---|
| `php -l` Video_unggah, Packer, routes, helper | lulus |
| 1 PC ×2 siklus (JS lama: izin + unggah) | 2/2 lulus, SHA-256 identik |
| 8 PC ×2 siklus tanpa izin (meniru JS baru) | 16/16 lulus, SHA-256 identik |
| Duplikat 30% + urutan terbalik 30% (4 PC ×2) | 8/8 lulus; DB `SELESAI`, bagian 1, durasi 28 |
| Tanpa login | `{"status":401,...}` (sama dengan perilaku `MY_Controller`) |
| Rekam ulang Fake (`jenis=F`): resi belum dipacking | ditolak 400 dengan pesan yang sama |
| Rekam ulang Fake: resi sudah dipacking | 201, berkas `<resi>-F.webm` terbentuk (jalur `packer_fcd` yang dimuat malas berfungsi) |
| `catat-kejadian-video`, `izin-unggah-video` | 200 |
| Browser, alur normal (kamera canvas 1080p, JS baru) | 20 unggahan, **0 request izin**, DB `SELESAI` 39 dtk, `tblpacking` 1 baris, H.264 1920×1080, 625 paket |
| Browser, server diperlambat (2 unggahan +3,6 dtk) | `izin_aktif` tercatat, 10 request izin, lalu `izin_dimatikan`; video utuh (51 dtk, SELESAI) |

## 3. Angka dan koreksi terhadap perkiraan

- **Request per video**: dari ±28 (14 izin + 14 unggah) menjadi ±14 pada kondisi normal (**−50%**, terukur di browser).
- **Penulisan DB per video**: dari ±14 commit menjadi ±3 (INSERT, update tiap 10, penutup). `query` rata-rata per unggahan 4,3 → 3,5.
- **Koreksi**: bootstrap ±32–41 ms per request ternyata BUKAN terutama `MY_Controller`. Pengukuran rinci: PHP+Apache kosong
  1,3 ms; CodeIgniter + autoload sampai controller ±32 ms, di dalamnya **koneksi MySQL ±10–15 ms** per request (127.0.0.1,
  tanpa pconnect) dan sisanya inisialisasi framework/session. Controller ringan hanya menghemat ±9 ms (≈22%), bukan
  97% seperti dugaan. Penghematan terbesar datang dari **mengurangi jumlah request** (1c) dan **jumlah commit** (1b).
- **Ekor lambat** (p95 unggah ±1,5–1,9 dtk di uji 8 PC) belum hilang di uji siang hari: fase `kunci`, `tulis`, dan `db`
  sama-sama sesekali berhenti 0,5–3,5 dtk, jadi pemicunya stall disk C: yang berbagi dengan produksi (video, MariaDB,
  log), bukan hanya commit. Perbandingan A/B yang adil perlu malam hari dengan beban sama (lihat §5).

## 4. Usulan 1d (belum dijalankan; perlu persetujuan jadwal)

1. `httpd-mpm.conf` `ThreadsPerChild` 150 → 300 (restart Apache di luar jam kerja). Syarat: `max_connections` MariaDB
   (151) ikut dinaikkan bila nanti memakai pconnect; **jangan** aktifkan `db_pconnect` sebelum itu (150 thread × 1 koneksi
   = melewati 151).
2. Opsi hemat 10–15 ms/request: `db_pconnect` — butuh `max_connections` ≥ 400 dan Mode Arsip menolak koneksi persisten
   (`terapkan_mode_arsip`), jadi perlu uji tersendiri. Tidak diusulkan sekarang.
3. Rotasi `access.log` (1,3 GB) dan `ssl_request.log` (0,86 GB) di C:.
4. `innodb_flush_log_at_trx_commit=2`: tetap keputusan Anda (risiko ≤1 dtk transaksi hilang bila Windows crash).

## 5. Sisa untuk menutup Tahap 1

- Uji A/B beban L1 pada tingkat sama dengan baseline Tahap 0 (5/10/15/30 PC), server :8091 vs :8090, malam hari.
- Merge ke `master` setelah A/B lulus dan di luar jam kerja (perubahan server langsung berlaku untuk semua PC;
  JS baru berlaku setelah F5 tiap PC).

| Tingkat | Upload p95 (lama) | Upload p95 (baru) | Request/video | Lulus |
|---|---|---|---|---|
| 5 PC | | | | |
| 10 PC | | | | |
| 15 PC | | | | |
| 30 PC | | | | |
