# Optimasi Packer Webcam — Hasil Tahap 0 (ukur dulu)

Dikerjakan 9 Desember 2026, cabang `feature/optimasi-webcam-0`. Rancangan induk:
`docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md`. **Tahap 0 tidak mengubah perilaku produksi.**

## 1. Yang dibangun

| Komponen | Lokasi | Catatan |
|---|---|---|
| Catatan waktu respons | `Packer::pasang_catatan_waktu()` → `application/logs/waktu_packer.log` | **Mati bawaan**; nyalakan `'waktu_packer_aktif' => TRUE` di `secrets.php`. Mencatat `total_ms`, `boot_ms`, `mem_mb`, `query`, `http`, dan untuk unggahan `fase=` (kunci, sesi, tulis, slot, db, akhir) |
| Ringkas log waktu | `tests/optimasi/ringkas_waktu.py` | P50/P95/P99 per endpoint |
| Audit kelengkapan video (baca-saja) | `tests/optimasi/audit_video.py` | ffprobe durasi berkas vs acuan jam scan 2 (`tblpacking`); sampel acak; hanya SELECT |
| Seed data palsu | `tests/optimasi/seed_data_uji.py` | Hanya INSERT, hanya DB `iresis_uji_optimasi`; akun `ujiopt01..` dan resi `UJI-OPT-<putaran>-NNNNNN` |
| PC virtual | `tests/optimasi/vpc.py` | Siklus penuh scan1→potongan 2 dtk→scan2; ukur tiap request, keterlambatan unggah, integritas SHA-256 |
| Baseline bertahap | `tests/optimasi/jalankan_baseline.py` | Tingkat 5/10/15/30 PC kontinu, penjaga CPU (hentikan bila >90% 3 sampel) |

**Lingkungan uji** (di luar repo): worktree `C:\xampp\iresis-wt-optimasi`, Apache kedua `conf/httpd-uji.conf`
port **8090** (log `access-uji.log` dengan `%D`), DB `iresis_uji_optimasi` (struktur prod + tabel kecil, tanpa
tabel besar), video uji ke `C:\uji-video\`. Catatan: worktree wajib punya `application/cache/`, kalau tidak
migrasi bootstrap jalan di tiap request (membuat semua angka salah ±1 detik).

Menjalankan Apache uji: `C:\xampp\apache\bin\httpd.exe -f C:\xampp\apache\conf\httpd-uji.conf`.

## 2. Temuan (data nyata + uji)

**Produksi (baca-saja)**
- Audit 150 rekaman `SELESAI` 8 Des: **150/150 utuh**; berkas rata-rata ±8 dtk lebih panjang dari jam scan 2
  (ekor bekerja). fps efektif p05 17,3 / p50 17,9.
- Rekaman `TERPUTUS` 8 Des: 7 dari 12 benar-benar terpotong, 5 utuh (sisanya terputus tepat di ekor).
  Jadi "video terpotong" di produksi ≈ fraksi `TERPUTUS` (0,06–0,4%/hari), bukan masalah umum.
- MariaDB: `innodb_flush_log_at_trx_commit=1`, `innodb_flush_method=unbuffered`, datadir di **C:** (SSD yang
  sama dengan video cepat). Tiap `INSERT/UPDATE` otomatis commit + fsync.
- **Perbedaan collation**: `tblvideopacking.noresi` = `utf8mb4_general_ci`, `tblprintresi.noresi` =
  `latin1_swedish_ci`. Join/subquery antar keduanya tanpa `CONVERT` **tidak memakai indeks** (EXPLAIN:
  scan 837 rb baris per baris). Kena di skrip audit (dari >2 menit jadi 40 dtk); perlu dicek di kode CS/laporan.

**Uji (server uji :8090, mesin yang sama dengan produksi, siang hari, beban kecil)**

| Skenario | Hasil |
|---|---|
| 1 PC idle | izin p50 47 ms, upload p50 57 ms, scan2 71 ms; **bootstrap = ±41 ms per request** (izin: 97% dari waktunya, upload: 77%) |
| 8 PC kontinu (≈ 4 unggahan/dtk) | 16/16 siklus lulus, SHA-256 identik; izin p95 440 ms; **upload p95 1.471 ms, p99 1.996 ms**; scan2 p95 492 ms |
| Browser (Chrome, kamera canvas 1080p, alur normal B1) | scan1 → MEREKAM → scan2 → "Video tersimpan"; DB `SELESAI` durasi 45 dtk, `tblpacking` 1 baris, berkas H.264 1920×1080; log kejadian kosong |

**Fase unggahan** (`fase=`, uji 6 PC): `kunci` p50 41,5 ms (bootstrap), `tulis` p50 2,3 ms, **`db` p50 5,8 ms tetapi
p95 622 ms, maks 1.115 ms**; sekali `SELECT` sesi 772 ms dan sekali `tulis` 706 ms. Penulisan berkas murni
cepat (benchmark PHP: 1 MB append p50 0,7 ms). Artinya ekor lambat unggahan dikuasai **commit database
(fsync) yang berebut disk C:** — bukan CPU, bukan jaringan, bukan penulisan berkas. Ini menguatkan Tahap 1b
(kurangi `UPDATE` per potongan) dan 1a (buang bootstrap 41 ms).

## 3. Belum dikerjakan di Tahap 0

- **Baseline beban L1 (5/10/15/30 PC × 10 menit)**: sengaja ditunda ke luar jam kerja karena server uji berbagi
  CPU/disk dengan produksi. Jalankan setelah 22.00:
  `python tests\optimasi\jalankan_baseline.py --tingkat 5,10,15,30 --menit 10 --putaran C1`
  lalu `python tests\optimasi\ringkas_waktu.py` di folder worktree. Tabel hasil dilengkapi di sini.
- Nyalakan `waktu_packer_aktif` di **produksi** untuk mengukur angka asli: perlu persetujuan terpisah
  (menulis ke `application/logs/waktu_packer.log`, ±1 baris per request packer).
- Opsi konfigurasi MariaDB (`innodb_flush_log_at_trx_commit=2`) TIDAK diubah; keputusan ada pada Anda
  (risiko: sampai 1 dtk transaksi hilang bila Windows crash, bukan bila MariaDB saja yang mati).

| Tingkat | Upload p95 | Izin p95 | Scan2 p95 | CPU rata/maks | Lulus |
|---|---|---|---|---|---|
| 5 PC | _menunggu 22.00_ | | | | |
| 10 PC | | | | | |
| 15 PC | | | | | |
| 30 PC | | | | | |
