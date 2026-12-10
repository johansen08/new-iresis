# Optimasi Packer Webcam — Tahap 4 (pengawasan: audit video dan peringatan dini)

Cabang `feature/optimasi-webcam-4`, 10 Desember 2026. Induk: `docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md`.

## 1. Isi

| # | Perubahan | Tempat |
|---|---|---|
| 4a | **Audit video harian** `php index.php cron audit_video [Y-m-d] [sampel]` (bawaan: kemarin, 200 berkas). **Seluruh** video hari itu dinilai dari database tanpa menyentuh disk: video terpotong bila `durasi_detik` (ffprobe, sudah akurat setelah finalisasi) lebih pendek dari selisih jam mulai rekam dan scan kedua di `tblpacking` + 2 dtk lebih dari 3 dtk. Resi dengan lebih dari satu rekaman, atau tanpa acuan scan, tidak dinilai (dihitung terpisah). Sampel acak berkas dicek ke disk: hilang, tidak terbaca, durasi ffprobe beda > 5 dtk dari database. Baca-saja; hasil di `logs/audit_video/audit_YYYY-MM-DD.json` (ringkasan, per PC, maks 300 rincian) | `models/Audit_video_fcd.php`, `Cron::audit_video` |
| 4b | **Peringatan dini** di menu Tim Monitoring → Penyimpanan Video (khusus webmaster), ikut tombol Muat ulang: sisa SSD (<200 GB waspada, <100 GB bahaya); rekaman TERPUTUS hari ini ≥ 3 dan ≥ 1% (≥ 3% bahaya); rekaman macet; dari `kejadian_video.log` hari ini: `antrean_penuh`, `potongan_gagal` (bahaya), `mati_tak_terduga`, `potongan_ditahan` ≥ 5 (waspada) lengkap dengan PC teratas; audit terakhir (terpotong ≥ 3 dan ≥ 1%, berkas hilang/rusak, audit tidak jalan ≥ 2 hari); hasil pemindahan SSD→HDD terakhir bila ada gagal/konflik/terhenti. Tanpa masalah: pita hijau "Tidak ada peringatan" | `Audit_video_fcd::peringatan`, `Penyimpanan_video_fcd::snapshot`, `views/monitoring/penyimpanan_video.php` |
| 4c | Jendela pindah SSD→HDD **tidak diubah** (alasan di §3) | – |
| – | Task terjadwal **"IRESIS - Audit video harian"** 07.20 (`scripts/audit_video_senyap.vbs`) | Task Scheduler |
| – | Notifikasi Pusher **tidak** dibuat: peringatan dilihat di menu Penyimpanan Video | – |

Tidak ada perubahan skema database dan tidak ada migrasi (`BOOTSTRAP_VERSI` tidak dinaikkan).

## 2. Pengujian (server uji :8093, DB `iresis_uji_optimasi`, data palsu)

| Uji | Hasil |
|---|---|
| `php -l` semua file | lulus |
| Finalisasi data uji lalu `cron audit_video 2026-12-09 100` | 58 video, 55 dinilai: 54 utuh, 1 terpotong (video uji 28 dtk yang scan keduanya ±37 dtk — memang kurang), 2 belum final, 1 tanpa acuan; sampel disk 56 berkas: 0 hilang, 0 rusak, 0 durasi beda; 4,1 dtk |
| Temuan uji: sampel disk menandai video yang belum difinalisasi sebagai "tidak terbaca" | diperbaiki: sampel hanya untuk `finalisasi = SELESAI` |
| Peringatan dengan skenario bermasalah (SSD diarahkan ke drive 14 GB, kejadian palsu, 4 rekaman TERPUTUS, log pindah dengan gagal 2) | 4 bahaya + 3 waspada muncul dengan PC teratas yang benar; baris log tanggal lama tidak ikut dihitung |
| Browser: menu Penyimpanan Video (akun webmaster uji) | semua peringatan tampil berwarna; tombol Muat ulang memperbarui |
| Skenario normal (log kosong, SSD cukup, TERPUTUS 4 dari 672 = 0,6%) | pita hijau "Tidak ada peringatan video hari ini" (ditemukan: ambang awal hanya melihat jumlah ≥ 3, tanpa persen, sehingga 11 putus dari 5.071 video kemarin akan tetap memperingatkan; diperbaiki dengan syarat ≥ 1%) |

## 3. Kapasitas pemindahan SSD→HDD (dasar keputusan 4c)

Data log `logs/pindah_video/` produksi: 9 Des 3.375 video / 50,6 GB selesai 04.09 (1 jam 9 mnt); 10 Des 5.082 video / 75,6 GB selesai 04.40 (1 jam 40 mnt) → ±3 video/dtk. Jendela 03.00–06.45 (3 jam 45 mnt) muat ±11.000 video per malam pada laju itu, jadi kapasitas ±2,2× volume tertinggi (5.082; 7.573 pada 7 Des tetap muat). Sisa SSD saat mulai 278–303 GB, turun ±25 GB/hari karena sisa belum terhapus: pantau lewat peringatan SSD. Pemindahan siang **tidak** dipakai: SSD (C:) juga disk MariaDB, dan commit `fsync` database sudah terbukti paling peka terhadap beban tulis/baca di disk itu (Tahap 1). Bila volume mendekati 11 ribu/malam, langkah berikutnya: perlebar jendela mulai 02.00 (ubah `PINDAH_JAM_MULAI` dan jadwal task), bukan siang hari.

## 4. Batasan

- Peringatan hanya terlihat saat webmaster membuka menu Penyimpanan Video; tidak ada notifikasi aktif.
- Audit menilai kelengkapan terhadap jam scan kedua; rekaman yang sengaja diperpanjang ekor (adaptif) tidak dianggap bermasalah (video lebih panjang tidak dihitung).
- Resi yang di-packing ulang (lebih dari satu rekaman) dan Fake Video Packing tidak dinilai.
- Log `kejadian_video.log` dibaca dari 6 MB terakhir; cukup untuk satu hari ramai (±1,7 MB / 16 ribu baris).
