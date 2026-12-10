# Optimasi Packer Webcam — Tahap 2 (klien: video tidak boleh terpotong)

Cabang `feature/optimasi-webcam-2`, 10 Desember 2026. Induk: `docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md`.

## 1. Perubahan

| # | Perubahan | Tempat |
|---|---|---|
| 2a | **Penyangga disk (IndexedDB `iresis_packer_video`)**: tiap potongan ditulis ke disk sebelum/selama dikirim dan dihapus setelah server mengakui. Potongan yang gagal 4× **ditahan** (bukan membuat video "terpotong"), dicoba lagi dengan jeda 10/20/40/60 dtk sampai umur 100 menit (sesi server hangus ±105 menit). Saat halaman dimuat, sisa penyangga (tab mati/listrik padam) dikirim ulang dengan `kode_sesi` yang sama; dicoba dua kali (segera dan 45 dtk kemudian). Sisa lebih tua 6 jam dibuang. Tanpa IndexedDB jatuh ke perilaku lama | `assets/js/packer_video.js` |
| 2b | Batas antrean **byte** (disk: min(1,5 GB, 50% kuota tersisa); tanpa disk: 80 MB) menggantikan 60 potongan. Blob di atas 80 MB dilepas dari memori dan dibaca lagi dari disk saat giliran kirim. **AIMD** unggah paralel: mulai 1 aliran, +1 per 2 sukses beruntun selagi antrean ≥ 2 (maks 3), dibagi dua tiap percobaan ulang, −1 saat antrean kosong | `packer_video.js` |
| 2c | Potongan 2 → 4 dtk: **tidak dikerjakan** (keputusan tersendiri, Anda belum memutuskan) | – |
| 2d | Balasan unggah memuat `js_versi` (mtime `packer_video.js`, sama dengan `?v=` di main.php). Beda dengan skrip yang dimuat → log `versi_js_berbeda`, lalu halaman dimuat ulang sendiri setelah PC idle 20 dtk (tidak merekam, tidak ada unggahan/antrean, kolom resi kosong), sekali per versi | `Video_unggah.php`, `packer_video.js` |

Sakelar mundur: `PENYANGGA_DISK = false` di `packer_video.js` (kembali ke antrean memori), `PAKAI_IZIN_ADAPTIF` (Tahap 1c) tetap terpisah.
Tidak ada perubahan skema database.

## 2. Pengujian (server uji :8092, DB `iresis_uji_optimasi`, browser dengan kamera canvas 1080p, data palsu)

| Uji | Hasil |
|---|---|
| B1 alur normal | Video 27 dtk `SELESAI`; penyangga kosong setelah selesai (potongan dihapus setelah diakui) |
| Gagal jaringan (6 unggahan ditolak) | video 46 dtk lengkap (739 paket = 46 dtk × 16 fps) |
| Gagal 8× beruntun (memicu **tahan**) | log `potongan_ditahan seq=0,1`; potongan dikirim ulang otomatis; video 45 dtk lengkap (723 paket); server mencatat `potongan_tertunda` lalu tersambung |
| **Tab mati**: server diblokir total, rekaman selesai, halaman di-reload | 12 potongan dipulihkan otomatis (`penyangga_dipulihkan`); 6 potongan terakhir yang masih "muda" dijemput lewat pemulihan kedua → video **SELESAI 35 dtk, 562 paket** (35 × 16 = 560). Sebelum perbaikan jeda umur 30 dtk, 6 potongan tertinggal — ditemukan di uji ini dan diperbaiki (jeda 5 dtk + pemulihan ulang 45 dtk) |
| **Server tak terjangkau ±160 dtk** saat merekam 177 dtk (kasus yang dulu terpotong di 120 dtk karena `MAKS_ANTRIAN` 60) | antrean maks 76 potongan; setelah server pulih, video **SELESAI 177 dtk, 2831 paket** (177 × 16 = 2832); 71 percobaan ulang, tanpa "Video terpotong" |
| 2d: file JS diubah saat halaman terbuka | `versi_js_berbeda` tercatat saat merekam, **tidak** memuat ulang selama merekam; 20 dtk setelah video tersimpan halaman dimuat ulang sekali (`muat_ulang_versi`); video 33 dtk `SELESAI` |
| Regresi server (vpc 6 PC × 2 siklus, duplikat 30%, urutan terbalik 30%) | 12/12 lulus, error 0, upload p95 126 ms |
| `php -l` | lulus |

## 3. Batasan yang perlu diketahui

- Penyangga ada **per browser/profil**: sisa penyangga di PC lain tidak ikut terkirim; pemulihan baru jalan saat halaman packer dimuat di PC itu lagi.
- Bila browser membersihkan data situs, sisa hilang; potongan yang hilang dari disk saat giliran kirim menandai video terpotong seperti dulu.
- Dua tab di PC yang sama: pemulihan bisa mengirim potongan milik tab lain (aman — server idempoten); potongan yang berumur < 5 dtk dilewati.
- Tahap ini belum diuji pada beban 15/30 PC serentak (Tahap 2 hanya mengubah sisi klien; tiap PC tidak menambah request).
- JS baru aktif di tiap PC setelah F5 pertama; PC yang sudah terbuka akan memuat ulang sendiri saat idle (mekanisme 2d berlaku mulai versi ini, jadi untuk Tahap 3 dan seterusnya).
