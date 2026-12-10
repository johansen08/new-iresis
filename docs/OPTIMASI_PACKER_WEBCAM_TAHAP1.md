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

## 5. Uji A/B pendek (10 Des 2026 pagi, jam kerja, 3 menit per tingkat, bergantian lama/baru)

Baseline malam 22.00 tidak jalan (sesi sebelumnya berakhir), jadi dipakai uji pendek. Angkanya lebih berisik
daripada baseline malam: produksi sedang dipakai (CPU server 4-9%). Log: `C:/uji-video/log/ab_pendek_20261210.txt`.

| Tingkat | Versi | Siklus lulus | Upload p50 | Upload p95 | Upload p99 | Request izin | Antrean maks | CPU maks |
|---|---|---|---|---|---|---|---|---|
| 5 PC | lama | 25/25 | 56 ms | 297 ms | 554 ms | 350 | 0 | 9% |
| 5 PC | baru | 25/25 | 55 ms | **114 ms** | 503 ms | **0** | 0 | 6% |
| 10 PC | lama | 50/50 | 57 ms | 730 ms | 1319 ms | 700 | 0 | 9% |
| 10 PC | baru | 50/50 | 58 ms | **231 ms** | 778 ms | **0** | 0 | 6% |

- Error HTTP 0 di semua tingkat; SHA-256 berkas hasil identik dengan klip sumber (dicek `vpc.py` per siklus).
- Unggahan per video tetap 14; request izin turun dari 14 menjadi 0 (-50% total request).
- Upload p95 turun 62% (5 PC) dan 68% (10 PC); p99 turun 9% dan 41%. Penurunan sebagian dari berkurangnya
  antrean di Apache dan commit DB, tetapi sebagian bisa derau; baseline malam 15/30 PC belum ada.
- **Belum terbukti:** perilaku pada 15 dan 30 PC serentak dan stall disk malam hari. Tetap dijadwalkan sebagai
  uji ulang bila ada jendela malam.

Keputusan: syarat merge (semua siklus lulus, error 0, p95 baru tidak lebih dari +20%, CPU < 90%) terpenuhi, merge ke `master`.

## 6. Keputusan 1d (10 Des 2026): hanya rotasi log, `ThreadsPerChild` tidak diubah

Pengukuran produksi tidak mendukung usulan 300: koneksi MariaDB tertinggi hanya 46 dari 151, dan insiden 7 Des disebabkan HDD
penuh, bukan thread habis. Karena tiap request membuka koneksi DB sendiri, 300 thread sibuk bisa melewati `max_connections`
(151) dan memunculkan "Too many connections". Dikerjakan hanya rotasi log: `scripts/rotasi_log_apache.ps1` (butuh PowerShell
administrator; jendela 12.10-13.00): `CustomLog` access dan ssl_request pindah ke `rotatelogs` (berganti harian), log lama
(1,3 GB + 0,84 GB) diarsipkan ke `D:\arsip-log-apache`. Sintaks `rotatelogs` diuji lebih dulu pada instance uji.
