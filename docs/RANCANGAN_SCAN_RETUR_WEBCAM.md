# Rancangan pengembangan Scan Retur (Webcam)

Status: **RANCANGAN, belum ada yang diimplementasikan.** Dokumen ini untuk direview: tiap tahap
berdiri sendiri, bisa disetujui / ditolak / ditunda satu per satu. Menu dasarnya (salinan mandiri
Scan Retur, belum ada kamera) sudah live: `docs/SCAN_RETUR_WEBCAM.md`.

Acuan yang ditiru: **Scan Resi Packer (Webcam)** (`docs/VIDEO_PACKING.md`) dan, sebagai contoh
terdekat memakai ulang mesin rekaman itu untuk menu lain, **Fake Video Packing**
(`docs/FAKE_VIDEO_PACKING.md`).

## 1. Prinsip (tidak diubah antar tahap)

1. **Menu Scan Retur lama dan Scan Resi Packer (Webcam) tidak boleh berubah perilakunya.** Kode baru
   masuk ke berkas Scan Retur (Webcam). Yang terpaksa menyentuh kode bersama (unggah video, JS kamera)
   hanya berupa cabang kecil yang aktif bila parameter retur dikirim, persis pola `jenis=F` Fake Video.
2. **Data retur tidak berubah.** Tabel `tblresiretur` / `tblbukaretur` ditulis dengan aturan yang sama
   seperti sekarang. Video hanya menambah baris di `tblvideopacking`.
3. **Tanpa DELETE/TRUNCATE/DROP.** Rekaman yang dibatalkan memakai pola yang sudah ada (berkas dibuang,
   baris jadi `DIBATALKAN`).
4. Tiap tahap dirilis di branch sendiri, diuji dengan DB salinan, lalu dibuka bertahap per role/PC.

## 2. Apa yang sama dan apa yang harus beda dari menu packer

| Aspek | Scan Resi Packer (Webcam) | Scan Retur (Webcam) yang diusulkan |
|---|---|---|
| Satuan rekaman | 1 resi = 1 rekaman (scan 1 buka, scan 2 tutup) | **Buka Retur:** 1 resi = 1 rekaman. **Terima Retur:** scan beruntun banyak resi (±20–480/hari), tidak cocok 1 resi = 1 video panjang (lihat Tahap 4) |
| Titik mulai | Scan pertama lolos cek kelayakan | Resi masuk tab Buka Retur dan lolos gerbang yang sudah ada (`_cek_boleh_buka_retur`: wajib sudah Terima Retur, bukan retur komplain) |
| Titik selesai | Scan kedua (jeda ≥ 5 dtk) atau Submit | Semua SKU resi selesai diproses (sisa qty = 0), atau tombol **Selesai Rekam**. Tidak ada "scan kedua", karena alur Buka Retur sudah punya aksi penutup sendiri (Proses / Proses Massal) |
| Yang ditulis ke DB | `tblpacking`, KPI, monitoring packer | Tidak ada tulisan baru selain `tblvideopacking`; tulisan retur persis seperti menu sekarang |
| Cek kelayakan | Sudah di-picker, belum packing, tidak batal | Gerbang Buka Retur yang ada + resi balik kurir dipetakan (`resolusi_noresi_retur`) |
| Check-in / istirahat / status performa / modal Masalah Picker | Ada | **Tidak ada** (bukan alur retur) |
| Nama berkas | `<noresi>.webm`, `-2`, `-3` | `<noresi>-R.webm`, `-R2`, `-R3` (selalu resi Iresis hasil resolusi, bukan resi balik kurir) |
| Jenis di `tblvideopacking` | `NORMAL` | `RETUR` (nilai ENUM baru) |
| Role | webmaster 1, packer 4, 11 | Role pemakai Scan Retur sekarang: 2 dan 6 (+ 1). Dikunci di controller **dan** hak menu, seperti Fake Video |
| Nilai bukti | Isi paket keluar | Kondisi paket datang dan isi saat dibuka: bukti ke ekspedisi/marketplace bila retur kosong, tertukar, atau rusak |
| Siklus di session | `packer_double_scan_webcam` | Kunci session sendiri (`retur_webcam_scan`), tidak bentrok dengan menu lain |

## 3. Data dasar (diukur 11 Des 2026, read-only)

- Buka Retur: median ±280 resi/hari (14 hari terakhir: 14–796). Terima Retur biasa: 23–672/hari.
- Rekaman packing: rata-rata 14,7 MB per video, 22 detik (±0,67 MB/dtk). 194 ribu video SELESAI.
- **Perkiraan** rekaman buka retur 1–2 menit (belum terukur, ini asumsi): 40–80 MB per resi, jadi
  ±12–24 GB/hari (rata-rata) dan ±32–64 GB di hari puncak 800 resi. Ini angka terbesar yang perlu
  dikonfirmasi sebelum Tahap 2 (lihat Keputusan K2 dan Tahap 5).
- Pemakai Buka Retur 14 hari terakhir: 3 akun (role 2 dan 6). Kebutuhan webcam di PC mereka belum dicek.

## 4. Keputusan yang saya butuhkan dari Anda

| # | Pertanyaan | Rekomendasi saya |
|---|---|---|
| K1 | Rekam di tab mana? | **Buka Retur saja dulu** (nilai bukti tertinggi, 1 resi = 1 rekaman). Terima Retur opsional (Tahap 4) |
| K2 | Kualitas rekaman retur | Satu tingkat di bawah packing (mis. 720p, bitrate lebih rendah) untuk menekan ±12–24 GB/hari. Perlu 1 hari uji ukur |
| K3 | Kamera wajib atau boleh dilewati? | Mulai dari **mode peringatan** (kamera mati: muncul peringatan, scan tetap jalan, kejadian dicatat). Menjadi wajib hanya setelah Tahap 6 disetujui |
| K4 | Penutup rekaman | Otomatis saat semua SKU selesai + tombol **Selesai Rekam**; batas pengaman 90 menit seperti packer |
| K5 | Hak akses | Role 1, 2, 6 saja. Role lain tidak melihat menu |
| K6 | Retur komplain | Tidak ikut. Menu ini hanya retur biasa; komplain bisa jadi salinan terpisah kelak |
| K7 | Kebijakan penyimpanan | Samakan dengan video packing (manual, dipantau di Penyimpanan Video), atau tetapkan masa simpan retur sendiri |

## 5. Tahap

Urutan = ketergantungan. Tahap 1 dan 2 inti; 3 sampai 7 dapat dipilih.

### Tahap 0 — Pengukuran dan cek perangkat (tanpa kode produk)
- Cek PC petugas retur: ada webcam, browser (Chrome/Edge), HTTPS/localhost agar `getUserMedia` jalan
  (packer sudah memakai LAN HTTPS port 443).
- Rekam 5–10 contoh membuka retur dengan alat packer yang ada untuk mengukur durasi dan ukuran nyata.
- Hasil menetapkan K2 dan perkiraan penyimpanan.
- Risiko ke menu lain: nol. **Rekomendasi: wajib.**

### Tahap 1 — Panel kamera tanpa merekam
- Panel kamera pojok kanan bawah seperti packer, indikator "kamera siap / tidak siap", pilih kamera.
- Belum ada rekaman, belum ada berkas, belum ada perubahan DB.
- Tujuan: petugas dan IT menguji kamera di PC retur lebih dulu; sekaligus uji `packer_video.js`
  mengenali penanda halaman baru (`scan-retur-webcam-root`).
- Berkas: `views/scan_retur_webcam/index.php`; `assets/js/packer_video.js` (hanya mengenali satu penanda
  halaman baru; tanpa penanda itu perilakunya sama persis).
- Risiko ke packer: kecil (satu konstanta penanda). Uji regresi packer wajib di akhir tahap.
- **Rekomendasi: ya.**

### Tahap 2 — Rekam Buka Retur (inti)
- Rekaman mulai saat resi lolos gerbang Buka Retur dan tabel SKU tampil; berhenti saat sisa qty semua SKU = 0,
  tombol Selesai Rekam, atau resi dibatalkan/diganti. Resi lain ditolak selama satu resi masih direkam
  (sama dengan packer).
- Batal: rekaman dibuang, resi kembali ke kondisi sebelum discan. Data retur yang sudah tersimpan per SKU
  **tidak** ikut dibatalkan (video dan data retur dipisah; hanya video yang dibuang).
- Rekaman berhenti dini (tab mati/jaringan putus): halaman dibuka lagi, rekaman bagian baru `-R2`
  (WebM dua sesi tidak bisa disambung), sama dengan packer.
- Data: migrasi menambah `RETUR` ke ENUM `tblvideopacking.jenis`; penomoran bagian khusus retur
  (seperti `urutan_fake_berikutnya()`), jadi nomor bagian packing tidak bergeser.
- Unggah: memakai `video_unggah/upload_video_packing` dengan `jenis=R`, ditambah penjaga role dan penjaga
  "resi sudah Terima Retur" (permintaan yang dirakit di luar halaman ditolak), seperti penjaga `jenis=F`.
- Setelah deploy: sinkronkan skema arsip (`cron arsip_harian cek_skema`) supaya salin/tarik-balik
  `tblvideopacking` tidak gagal (pelajaran Fake Video).
- Berkas: `Scan_retur_webcam` (+ `selesai`, `batal-scan`, `tutup-batas`), `Scan_retur_webcam_fcd`,
  view, `video_unggah`, `Video_packing_fcd`, `packer_video.js`, migrasi di `MY_Controller`, route.
- Risiko ke packer/Fake: menyentuh endpoint unggah bersama (cabang `jenis=R`). Mitigasi: uji regresi
  packer dan Fake Video, dan rilis hanya setelah lolos.
- **Rekomendasi: ya (inti fitur).**

### Tahap 3 — Penanda waktu per SKU di dalam video
- Tiap kali satu SKU diproses (Proses / Proses Massal), waktu relatif dari awal rekaman dicatat
  (`detik`, SKU, status detail). Pemutar menampilkan daftar "SKU A — 00:42, Reject", klik untuk lompat.
- Tabel baru kecil `tblvideo_retur_penanda` (hanya INSERT). Tidak mengubah `tblbukaretur`.
- Nilai: CS tidak perlu menonton 2 menit untuk mencari barang tertentu.
- **Rekomendasi: opsional, ya bila Tahap 2 dipakai untuk bukti klaim.**

### Tahap 4 — Rekam Terima Retur (opsional)
Masalah: scan Terima Retur beruntun dan cepat, tidak ada "satu resi satu proses".
Dua opsi (pilih salah satu atau tidak sama sekali):
- **A. Klip pendek per resi** (±5 detik sejak scan, jeda minimum 3 detik antar scan). Bukti kondisi luar paket
  saat diterima. Ukuran kecil (±3 MB), tetapi jumlah berkas banyak.
- **B. Satu rekaman per sesi (shift)** dengan penanda waktu tiap resi (pola Tahap 3). Satu berkas panjang,
  rawan terpotong; tidak disarankan.
- **Rekomendasi: tunda.** Nilai bukti utama ada di Buka Retur; tinjau lagi setelah Tahap 2 berjalan 2 minggu.

### Tahap 5 — Tampilan untuk CS dan Tim Retur
- Menu CS **Video Packing**: video retur tampil setelah video packing, judul **Video Retur (-R)**,
  tidak ikut hitungan "Terbagi N bagian" (pola Video Ulang -F).
- Daftar Retur Penjualan: ikon video di baris resi yang punya rekaman retur; kolom Progress tidak berubah.
- Unduh MP4 memakai antrean konversi yang ada.
- Perubahan sisi baca saja, tidak mengubah data.
- **Rekomendasi: ya (tanpa ini video tidak ada yang menonton).**

### Tahap 6 — Kapasitas dan pengawasan
- Penyimpanan Video: rekap dipecah per jenis (NORMAL / FAKE / RETUR) supaya pertumbuhan retur terlihat.
- Penutup rekaman menggantung (`Cron::tutup_video_menggantung`) dan finalisasi MP4 dipastikan jenis-agnostik.
- Penyesuaian bitrate/resolusi sesuai K2; slot unggah bersama dihitung ulang agar PC retur tidak menghambat packer
  (`SLOT_UNGGAH_BAWAAN`).
- Laporan kejadian kamera (kamera mati, putus) ikut `catat_kejadian_video`.
- **Rekomendasi: ya, paling lambat bersamaan rilis penuh Tahap 2.**

### Tahap 7 — Penegakan (opsional, setelah K3 disetujui)
- Buka Retur tanpa kamera siap: ditolak (bukan lagi peringatan).
- Laporan harian untuk Tim Retur: resi Buka Retur yang **tidak** punya video, per petugas.
- **Rekomendasi: tunda** sampai Tahap 2 stabil dan pemakaian kamera sudah terbiasa.

## 6. Strategi uji (per tahap)

- DB salinan + `php -S` di worktree terpisah (cara yang sama dengan uji optimasi webcam), kamera palsu dari canvas,
  akun uji lewat INSERT, bukan menyentuh data produksi.
- Regresi wajib tiap tahap yang menyentuh kode bersama: Scan Resi Packer (Webcam) satu siklus penuh,
  Fake Video Packing satu siklus, Scan Retur lama Terima + Buka satu resi (`docs/UJI_REGRESI.md`).
- Tahap 2 tambahan: skenario tab mati, jaringan putus, batal scan, resi balik kurir, retur komplain ditolak,
  resi belum Terima Retur ditolak, double submit.

## 7. Rilis bertahap dan mundur

1. Tahap 0 selesai, K1–K7 diputuskan.
2. Rilis Tahap 1 untuk webmaster saja, lalu satu PC retur.
3. Rilis Tahap 2 mode peringatan ke satu petugas selama 1 minggu, ukur ukuran/durasi, baru ke semua.
4. **Mundur:** menyembunyikan menu (hak akses dicabut) atau kembali ke Scan Retur lama kapan pun tanpa
   kehilangan data retur; video yang sudah terekam tetap tersimpan.
