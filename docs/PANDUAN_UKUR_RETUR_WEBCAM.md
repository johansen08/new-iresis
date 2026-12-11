# Panduan Ukur Scan Retur (Webcam) — Tahap 0 dan percobaan satu minggu

Tujuan: memastikan PC petugas Buka Retur siap, lalu mengukur durasi dan ukuran rekaman nyata selama **satu minggu** dengan **satu petugas** (rancangan §7 langkah 3), supaya angka K2 (kualitas), K4 (jeda 10 dtk), dan K5 (batas 15 mnt) bisa dikonfirmasi atau disesuaikan.

Menu: **Tim Retur → Scan Retur (Webcam)** (role 1, 2, 6). Menu **Scan Retur** lama tetap ada dan tidak berubah; itu jalur mundur kapan pun.

## A. Cek PC petugas (sekali, ±10 menit)

| # | Cek | Lulus bila |
|---|---|---|
| 1 | Buka Scan Retur (Webcam) di browser PC petugas (alamat yang sama dengan yang dipakai packer di PC itu: `http://localhost/...` atau HTTPS LAN) | Halaman terbuka, tidak ada pesan "izin kamera ditolak" |
| 2 | Kotak di atas halaman | Tertulis **Kamera: siap** (hijau). Bila kuning/merah, catat pesannya (mis. NotFoundError = kamera tidak terpasang, NotAllowedError = izin diblokir) |
| 3 | Panel kamera pojok kanan bawah | Gambar tampil, bisa pilih kamera bila ada lebih dari satu |
| 4 | Posisi kamera | Meja buka paket (kotak, isi paket, label resi) tampak jelas dari atas/samping |
| 5 | Browser | Chrome/Edge versi terbaru; tab Scan Retur (Webcam) tidak ditutup selama merekam |
| 6 | PC tidak sleep/layar mati | Pengaturan daya: tidak tidur saat dicolok listrik |

Catat hasilnya per PC: nama PC, kamera siap atau tidak, pesan galat bila ada. PC yang gagal cek 1–3 diperbaiki dulu (kamera/izin) sebelum percobaan.

## B. Cara petugas memakainya (tab **Buka Retur**)

1. **Scan resi sekali** → rekaman mulai (bilah merah "MEREKAM resi ...").
2. Buka paket dan periksa isinya sambil terekam.
3. **Scan resi yang sama sekali lagi** → rekaman berhenti dan tersimpan. Tunggu minimal **10 detik** sejak scan pertama; kalau terlalu cepat akan muncul popup, cukup scan lagi sesudahnya.
4. Isi **Proses Buka Retur** per SKU seperti biasa (tidak merekam lagi). Boleh scan resi yang sama lagi kapan saja untuk memuat tabel.
5. Satu resi hanya bisa direkam **satu kali**. Resi lain tidak bisa discan saat satu resi masih direkam (muncul popup "Selesaikan Resi X Dulu").
6. Jangan menutup tab saat merekam. Rekaman otomatis berhenti di menit ke-15 atau saat semua SKU sudah selesai diproses.
7. Resi yang sudah direkam lalu salah/terputus: **jangan diulang sendiri**; lapor ke webmaster (Buka Kunci Rekam).

Kamera mati/tidak siap tidak menghalangi kerja (mode peringatan): resi tetap bisa diproses, hanya tidak terekam dan kejadiannya dicatat.

## C. Mengukur hasil (webmaster, tiap hari selama seminggu)

**1. Tim Monitoring → Penyimpanan Video**
- Tabel **rekap per jenis**, baris *Buka Retur (-R)*: jumlah video, ukuran, **rata-rata per video**, 14 hari terakhir.
- Kotak **Kejadian Scan Retur (Webcam) hari ini**: `kamera_tidak_siap`, `selesai_tanpa_rekaman`, `ditutup_batas_durasi`, `siklus_kedaluwarsa`, `ditutup_jaring_sku_selesai`.
- Hitungan **rekaman macet**: harus 0.

**2. Durasi dan ukuran per rekaman** (hanya membaca; jalankan di folder produksi):

```powershell
C:\xampp\mysql\bin\mysql.exe -u root iresis_prod -e "SELECT DATE(mulai_at) tgl, COUNT(*) n, ROUND(AVG(durasi_detik)) rata_dtk, MAX(durasi_detik) maks_dtk, ROUND(AVG(ukuran_byte)/1048576,1) rata_mb, ROUND(MAX(ukuran_byte)/1048576,1) maks_mb, SUM(status='TERPUTUS') putus FROM tblvideopacking WHERE jenis='RETUR' GROUP BY DATE(mulai_at) ORDER BY tgl"
```

Sebaran durasi (untuk K4/K5):

```powershell
C:\xampp\mysql\bin\mysql.exe -u root iresis_prod -e "SELECT CASE WHEN durasi_detik<10 THEN '<10 dtk' WHEN durasi_detik<60 THEN '10-59 dtk' WHEN durasi_detik<300 THEN '1-5 mnt' WHEN durasi_detik<600 THEN '5-10 mnt' ELSE '>10 mnt' END kelompok, COUNT(*) n FROM tblvideopacking WHERE jenis='RETUR' AND status='SELESAI' GROUP BY kelompok"
```

**3. Kualitas video**: buka 5 rekaman lewat **CS → Video Packing** (cari resinya, judul "Video Retur (-R)"). Cek: isi paket dan label terbaca jelas, tidak patah-patah, suara/gambar tidak terpotong.

**4. Catatan petugas** (tanya di akhir minggu): ada kesulitan scan dua kali? popup mengganggu? kamera sering mati? berapa kali butuh Buka Kunci?

## D. Cara membaca hasil

| Temuan | Tindakan |
|---|---|
| Rata-rata ukuran ≤ ±1,5 MB/menit dan kualitas terbaca | Kualitas sekarang cukup; K2 tidak perlu diturunkan |
| Rata-rata ukuran besar (> packing per menit) | Turunkan kualitas retur (K2) — perubahan kecil di `packer_video.js` untuk jenis R |
| Banyak rekaman < 10 detik | Petugas men-scan terlalu cepat; pertahankan/naikkan jeda K4, ingatkan alur |
| Banyak rekaman > 10 menit atau `ditutup_batas_durasi` sering | Naikkan K5 (mis. 20 menit) atau cek apakah petugas lupa scan kedua |
| `kamera_tidak_siap` sering pada PC tertentu | Perbaiki PC itu; jangan lanjut Tahap 8 (penegakan) sebelum hampir nol |
| `TERPUTUS` > 0 | Cek koneksi/PC mati; setiap kasus butuh Buka Kunci Rekam bila harus diulang |
| Rekaman macet > 0 | Laporkan; cron `tutup_video_menggantung` seharusnya menutupnya dalam ≤ 15 menit |

Keputusan setelah seminggu: setujui perluasan ke semua petugas (K6 role 1, 2, 6), atau tunda dan perbaiki dulu.

## E. Mundur

- Hentikan percobaan: cabut hak akses menu Scan Retur (Webcam) dari role terkait, petugas kembali ke menu **Scan Retur** lama. Data retur tidak terpengaruh; video yang sudah terekam tetap tersimpan.
- Resi yang salah sistem dan butuh rekam ulang: webmaster memakai tombol **Buka Kunci Rekam** (alasan ≥ 10 karakter, tercatat; izin satu rekaman `-R2`). Daftar kunci dibuka bisa diaudit di CS → Video Packing (tautan di bawah halaman).
