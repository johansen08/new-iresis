# Rancangan pengembangan Scan Retur (Webcam)

Status: **RANCANGAN DISETUJUI (11 Des 2026): keputusan K1–K12 final, belum ada tahap yang diimplementasikan.** Dokumen ini untuk direview: tiap tahap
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

## 2. Alur yang diusulkan (revisi: scan dua kali)

### 2.1 Aturan scan di tab Buka Retur

Satu resi punya satu "hak rekam". Setelah dipakai, tidak bisa direkam lagi.

| Kejadian | Hasil |
|---|---|
| **Scan 1** resi A (lolos gerbang Buka Retur, belum pernah direkam, kamera siap) | Rekaman MULAI, bilah merah "MEREKAM A mm:ss", tabel SKU tampil |
| **Scan 2** resi A, sudah lewat jeda minimum | Rekaman BERHENTI (setelah ekor singkat) dan diunggah. Resi A ditandai **sudah direkam**. Petugas lanjut mengisi Proses Buka Retur |
| **Scan 2 terlalu cepat** (< jeda minimum) | Ditolak dengan pesan "Buka paketnya dulu". Rekaman terus jalan, penghitung jeda tidak diulang, scan itu tidak dianggap |
| Scan resi A lagi **sebelum** kamera benar-benar merekam (belum ada frame) | Ditolak, "Tunggu kamera mulai merekam". Ini yang mencegah video kosong dari scan beruntun |
| **Scan 3** resi A (sudah direkam, mis. proses Buka Retur belum selesai) | **Diizinkan**: tabel SKU dimuat lagi untuk melanjutkan proses. **Tidak merekam**. Banner "Resi ini sudah direkam (selesai 12:03, 1m42d)" |
| Resi A sedang direkam, lalu **scan resi B** | **Popup**: "Selesaikan resi A dulu." Tombol: Selesaikan A (sama dengan scan 2 A, tetap kena jeda minimum) dan Tutup. Resi B tidak diproses, rekaman A jalan |
| Resi A sedang direkam, lalu scan resi B yang **sudah direkam** | Popup yang sama (satu aturan: selama ada rekaman jalan, tidak ada resi lain yang dibuka di tab ini) |
| Scan resi yang sudah direkam, tidak ada rekaman jalan | Seperti scan 3: boleh lanjut proses, tidak merekam |
| Mengisi Proses Buka Retur (satuan/massal) | Boleh kapan saja, **tidak** memulai atau menghentikan rekaman. Hanya pengaman §2.3 yang bisa menghentikan rekaman bila scan 2 terlupa |
| Tab Terima Retur | Tidak merekam dan tidak terkena aturan di atas. Scan di tab Terima tidak pernah dihitung sebagai scan 2 |

Hak rekam habis bila rekaman SELESAI **atau TERPUTUS**, dan dicek di **server** (bukan hanya JS): resi yang sudah punya rekaman `RETUR` berstatus SELESAI
ditolak untuk sesi baru (status `SELESAI` maupun `TERPUTUS`), juga bila permintaan unggah dirakit di luar halaman.

### 2.2 Pencegah scan beruntun yang menghasilkan video kosong

Berlapis, semuanya sisi server + JS:

1. **Debounce scanner:** dua masukan resi sama dalam < 1,5 detik dianggap satu (double-Enter scanner), diabaikan diam-diam.
2. **Kamera harus benar-benar merekam:** scan 1 baru "sah" setelah recorder mengirim potongan pertama dan jumlah frame minimum
   (sama dengan `EKOR_MIN_FRAME` packer). Scan 2 sebelum itu ditolak.
3. **Jeda minimum scan 1 ke scan 2** (usulan **10 detik**, packer 5 detik; membuka paket lebih lama dari menutup). Dijaga di
   session server dan JS, sama seperti `sisa_jeda_scan` packer.
4. **Durasi minimum hasil rekaman:** rekaman < 3 detik menurut kamera (bukan jam dinding) tidak dianggap rekaman sah: berkas dibuang,
   resi tetap **belum direkam** dan petugas diminta scan 1 lagi. Ini jaring terakhir bila kamera macet diam-diam.
5. Scan 2 yang ditolak tidak mengubah waktu mulai, jadi menekan scanner berkali-kali tidak memperpendek rekaman.

### 2.3 Pengaman rekaman tersangkut (hemat penyimpanan)

Pelajaran 24 Nov 2026 (recorder yatim memakan 29 GB) dibawa langsung ke rancangan ini. Lapisan, dari yang paling dekat
ke yang paling jauh:

| # | Pengaman | Nilai usulan | Bila terpicu |
|---|---|---|---|
| 1 | **Batas durasi rekaman retur** di browser | **15 menit** (packer 90 menit) | Rekaman berhenti sendiri, status SELESAI + tanda "ditutup otomatis" |
| 2 | **Peringatan bertahap** | 5 menit banner kuning, 10 menit popup + bunyi | Petugas diingatkan "scan lagi resi A bila sudah selesai membuka" |
| 3 | **Jaring proses**: semua SKU resi sudah sisa 0 saat rekaman masih jalan | otomatis | Rekaman ditutup (dengan ekor), tanda "ditutup otomatis" |
| 4 | **Penjaga start ganda** (`tokenMulai`) dan recorder lama dihentikan sebelum ditimpa | memakai yang sudah ada | Mencegah recorder yatim |
| 5 | **Tab/halaman ditinggalkan** (`pantauHalaman`) | otomatis | Rekaman ditutup, status TERPUTUS; berkas utuh sampai titik putus |
| 6 | **Tanda hidup di server**: tak ada potongan masuk | **2 menit** | Server menandai TERPUTUS |
| 7 | **Umur sesi maksimum** di server menolak potongan | **20 menit** (`MAKS_UMUR_SESI_DTK` packer 105 menit) | Potongan ditolak, sesi TERPUTUS |
| 8 | **Ukuran berkas maksimum** | 250 MB per rekaman retur | Potongan berikutnya ditolak, sesi ditutup |
| 9 | **Satu rekaman aktif per user** di session | otomatis | Mencegah dua rekaman paralel |
| 10 | **Penutup cron** (`tutup_video_menggantung`) dengan ambang khusus jenis RETUR | **30 menit** (bukan 120) | MEREKAM berumur > ambang menjadi TERPUTUS |
| 11 | **Banner di Penyimpanan Video**: rekaman retur macet + ukurannya | otomatis | Terlihat Tim Monitoring |

Pengaman 1, 6, 7, 8, 10 membatasi kerugian terburuk (satu rekaman) pada ≈ 250 MB, bukan puluhan GB.

### 2.4 Tidak ada Batal Scan (diputuskan: versi ketat, K9)

Packer punya tombol Batal Scan yang membuang rekaman; di retur tombol itu **tidak ada**, karena bisa dipakai menghapus bukti.
Konsekuensi yang disengaja:

- Salah scan resi: tutup dengan scan 2 (setelah jeda minimum). Resi itu tercatat sudah direkam dan hak rekamnya habis.
- Rekaman tidak pernah dibuang oleh petugas. Satu-satunya yang membuang berkas hanyalah pembuang rekaman rusak otomatis
  (§2.2 poin 4, rekaman < 3 detik), yang tidak bisa dipicu petugas.

### 2.5 Rekaman terputus = hak rekam habis (diputuskan: versi ketat, K8)

Tab mati / jaringan putus di tengah buka paket: rekaman berstatus TERPUTUS dengan berkas parsial. **Resi itu tidak bisa direkam lagi**,
sama dengan resi SELESAI. Berkas sampai titik putus tetap menjadi bukti. Petugas tetap bisa melanjutkan Proses Buka Retur (scan 3 tanpa rekam).

**Jalan keluar terkontrol (DIPUTUSKAN: diambil, K12):** karena aturan ini tidak punya ampun, perlu satu jalur untuk
kasus yang memang salah sistem (mis. PC mati listrik sebelum satu byte pun terkirim). Tombol **Buka Kunci Rekam** hanya untuk webmaster (role 1):
mencatat alasan, petugas, dan waktu, lalu mengizinkan **satu** rekaman baru sebagai `-R2`. Berkas lama tidak dihapus.

Rincian:
- Hanya role 1, dikunci di controller **dan** hak menu/tombol (URL bisa dibuka langsung).
- Alasan wajib diisi (min. 10 karakter). Satu kunci hanya berlaku untuk satu rekaman baru; setelah dipakai (SELESAI atau TERPUTUS lagi) hak habis lagi dan perlu dibuka ulang.
- Hanya INSERT ke tabel log `tblvideo_retur_buka_kunci` (resi, id_videopacking yang dibuka, alasan, petugas, waktu, `dipakai_at`). Tidak ada UPDATE/DELETE pada `tblvideopacking`; penjaga server membaca log ini: kunci yang belum dipakai = izin satu sesi baru.
- Hanya untuk resi yang SUDAH punya rekaman SELESAI/TERPUTUS (tidak untuk resi belum pernah direkam).
- Tampil di Tahap 6 sebagai daftar "kunci yang dibuka" agar bisa diaudit.

### 2.6 Perbedaan lain dari menu packer

| Aspek | Scan Resi Packer (Webcam) | Scan Retur (Webcam) |
|---|---|---|
| Titik mulai / selesai | Scan 1 / scan 2 | **Sama** (scan 1 / scan 2) pada tab Buka Retur |
| Setelah scan 2 | Resi tersimpan ke `tblpacking` | Hanya video yang selesai. Data retur diisi lewat Proses Buka Retur seperti sekarang |
| Scan resi yang sama setelah selesai | Ditolak (sudah di-packing) | Diizinkan untuk lanjut proses, tanpa rekam |
| Resi lain saat merekam | Ditolak | Ditolak dengan popup "selesaikan resi A" |
| Cek kelayakan | Sudah di-picker, belum packing, tidak batal | Gerbang Buka Retur yang ada (wajib Terima Retur, bukan komplain) + resi balik kurir dipetakan |
| Check-in / istirahat / status performa / Masalah Picker | Ada | Tidak ada |
| Nama berkas | `<noresi>.webm`, `-2` | `<noresi>-R.webm`, `-R2` (resi Iresis hasil resolusi, bukan resi balik kurir) |
| Jenis `tblvideopacking` | `NORMAL` | `RETUR` (nilai ENUM baru) |
| Role | 1, 4, 11 | 1, 2, 6 (dikunci di controller dan hak menu) |
| Batas durasi | 90 menit | 15 menit |
| Session | `packer_double_scan_webcam` | `retur_webcam_scan` (sendiri) |

## 3. Data dasar (diukur 11 Des 2026, read-only)

- Buka Retur: median ±280 resi/hari (14 hari terakhir: 14–796). Terima Retur biasa: 23–672/hari. Dengan batas 15 menit dan 250 MB, rekaman retur terburuk dibatasi ±250 MB per resi.
- Rekaman packing: rata-rata 14,7 MB per video, 22 detik (±0,67 MB/dtk). 194 ribu video SELESAI.
- **Perkiraan** rekaman buka retur 1–2 menit (belum terukur, ini asumsi): 40–80 MB per resi, jadi
  ±12–24 GB/hari (rata-rata) dan ±32–64 GB di hari puncak 800 resi. Ini angka terbesar yang perlu
  dikonfirmasi sebelum Tahap 2 (lihat Keputusan K2 dan Tahap 7).
- Pemakai Buka Retur 14 hari terakhir: 3 akun (role 2 dan 6). Kebutuhan webcam di PC mereka belum dicek.

## 4. Keputusan (K1–K12 disetujui 11 Des 2026)

Semua kolom "Rekomendasi saya" di bawah **disetujui apa adanya**, kecuali baris yang sudah bertanda DIPUTUSKAN (K8, K9, K12: versi ketat dan K12 diambil).
Angka K2 (kualitas), K4 (jeda 10 dtk), dan K5 (batas 15 mnt) adalah nilai awal; dikonfirmasi/disesuaikan oleh hasil ukur Tahap 0 tanpa perlu keputusan ulang kecuali bergeser jauh.

| # | Pertanyaan | Rekomendasi saya |
|---|---|---|
| K1 | Rekam di tab mana? | **Buka Retur saja dulu**. Terima Retur opsional (Tahap 5) |
| K2 | Kualitas rekaman retur | Satu tingkat di bawah packing (mis. 720p) untuk menekan penyimpanan. Perlu 1 hari uji ukur |
| K3 | Kamera wajib atau boleh dilewati? | Mulai dari **mode peringatan** (kamera mati: peringatan, scan tetap jalan, kejadian dicatat). Wajib hanya setelah Tahap 8 disetujui |
| K4 | Jeda minimum scan 1 ke scan 2 | **10 detik** (diubah jadi **5 detik**, 15 Des 2026) |
| K5 | Batas durasi rekaman retur | **15 menit** (ditutup otomatis) |
| K6 | Hak akses | Role 1, 2, 6 |
| K7 | Retur komplain | Tidak ikut (menu ini retur biasa) |
| K8 | Rekaman TERPUTUS (tab mati) boleh dilanjut? | **DIPUTUSKAN: versi ketat.** Tidak boleh; resi TERPUTUS sama dengan SELESAI (§2.5) |
| K9 | Batal Scan | **DIPUTUSKAN: versi ketat.** Tombol Batal Scan tidak ada (§2.4) |
| K12 | Jalan keluar kasus salah sistem | **DIPUTUSKAN: diambil.** Tombol **Buka Kunci Rekam** khusus webmaster, tercatat, izin satu rekaman `-R2` (§2.5) |
| K10 | Rekaman otomatis ditutup bila semua SKU sudah sisa 0 | Ya (jaring pengaman, Tahap 3) |
| K11 | Kebijakan penyimpanan | Samakan dengan video packing (manual, dipantau), atau tetapkan masa simpan retur sendiri |

## 5. Tahap

Urutan = ketergantungan. **Tahap 2 dan 3 harus dirilis bersamaan** (alur rekam tanpa pengaman tersangkut tidak boleh live).
Tahap 4 sampai 8 dapat dipilih.

### Tahap 0 — Pengukuran dan cek perangkat (tanpa kode produk)
- Cek PC petugas retur: webcam, browser, HTTPS/localhost agar `getUserMedia` jalan.
- Rekam 5–10 contoh buka retur dengan alat packer untuk mengukur durasi dan ukuran nyata; hasilnya menetapkan K2, K4, K5.
- Risiko ke menu lain: nol. **Rekomendasi: wajib.**

### Tahap 1 — Panel kamera tanpa merekam
- Panel kamera pojok kanan bawah seperti packer, indikator kamera siap/tidak siap, pilih kamera. Belum ada rekaman atau perubahan DB.
- `packer_video.js` hanya perlu mengenali penanda halaman baru (`scan-retur-webcam-root`); tanpa penanda itu perilakunya sama persis.
- Risiko ke packer: kecil. Uji regresi packer di akhir tahap. **Rekomendasi: ya.**

### Tahap 2 — Alur rekam dua scan di Buka Retur (inti)
- Mesin status per resi (di session server + `tblvideopacking`): `BELUM` → `MEREKAM` → `SUDAH_DIREKAM`.
- Seluruh aturan §2.1 dan pencegah scan beruntun §2.2: scan 1 mulai, scan 2 selesai, scan 3+ boleh lanjut proses tanpa rekam,
  popup "selesaikan resi A dulu", jeda minimum, durasi minimum, debounce.
- Data: migrasi menambah `RETUR` ke ENUM `tblvideopacking.jenis`; penomoran bagian khusus retur (seperti `urutan_fake_berikutnya()`),
  jadi nomor bagian packing tidak bergeser. Tabel `tblresiretur`/`tblbukaretur` tidak berubah.
- Unggah lewat `video_unggah/upload_video_packing` dengan `jenis=R`, ditambah penjaga role, penjaga "resi sudah Terima Retur", dan
  penjaga hak rekam (resi SUDAH_DIREKAM menolak sesi baru), seperti penjaga `jenis=F`.
- Endpoint di `Scan_retur_webcam`: `selesai` dan `tutup-batas` (tidak ada `batal-scan`); session `retur_webcam_scan`. Endpoint pembatalan rekaman bersama (`packer/batalkan-video-packing`) ditolak untuk `jenis=R`.
- Sesudah deploy: `cron arsip_harian cek_skema` agar skema arsip sejalan (pelajaran Fake Video).
- Berkas: `Scan_retur_webcam`, `Scan_retur_webcam_fcd`, view, `video_unggah`, `Video_packing_fcd`, `packer_video.js`, migrasi `MY_Controller`, route.
- Risiko ke packer/Fake: cabang `jenis=R` di endpoint unggah bersama; mitigasi uji regresi keduanya.
- **Rekomendasi: ya.**

### Tahap 3 — Pengaman rekaman tersangkut (wajib bersama Tahap 2)
- Seluruh tabel §2.3: batas 15 menit, peringatan 5/10 menit, jaring SKU sisa 0, tanda hidup 2 menit, umur sesi 20 menit di server,
  batas ukuran 250 MB, satu rekaman aktif per user, ambang cron khusus RETUR (30 menit), banner macet di Penyimpanan Video.
- Tanpa Batal Scan (§2.4) dan hak rekam habis bagi rekaman terputus (§2.5). Buka Kunci Rekam (K12, diambil) khusus webmaster (tabel log `tblvideo_retur_buka_kunci`, hanya INSERT).
- Perubahan di kode bersama: `Cron::tutup_video_menggantung` (ambang per jenis, jenis lain tak berubah), `Penyimpanan_video_fcd` (banner), dan
  pemeriksaan umur sesi/ukuran di `Video_unggah` hanya untuk `jenis=R`.
- **Rekomendasi: wajib.**

### Tahap 4 — Penanda waktu per SKU di dalam video (opsional)
- Tiap SKU diproses (Proses / Massal), detik relatif dari awal rekaman dicatat. Catatan: karena proses boleh diisi setelah scan 2, banyak
  proses akan jatuh di luar durasi video. Penanda hanya dicatat untuk proses yang terjadi **saat rekaman jalan**; sisanya tidak bernilai.
  Karena itu manfaatnya lebih kecil dari rancangan awal.
- **Rekomendasi: tunda / kemungkinan dibatalkan.**

### Tahap 5 — Rekam Terima Retur (opsional)
Scan Terima Retur beruntun, tidak ada "satu resi satu proses". Opsi: (A) klip pendek ±5 detik per resi, (B) satu rekaman per sesi dengan penanda.
**Rekomendasi: tunda** sampai Tahap 2–3 berjalan 2 minggu.

### Tahap 6 — Tampilan untuk CS dan Tim Retur
- Menu CS **Video Packing**: video retur tampil setelah video packing, judul **Video Retur (-R)**, tidak ikut hitungan "Terbagi N bagian".
- Daftar Retur Penjualan: ikon video di baris resi yang punya rekaman retur. Unduh MP4 memakai antrean konversi yang ada.
- Daftar "kunci yang dibuka" (K12): resi, alasan, petugas, waktu, dipakai atau belum. Selain itu sisi baca saja. **Rekomendasi: ya.**

### Tahap 7 — Kapasitas dan pengawasan
- Penyimpanan Video: rekap per jenis (NORMAL / FAKE / RETUR).
- Bitrate/resolusi sesuai K2; slot unggah bersama dihitung ulang agar PC retur tidak menghambat packer.
- Laporan kejadian kamera lewat `catat_kejadian_video`.
- **Rekomendasi: ya, paling lambat bersama rilis penuh Tahap 2.**

### Tahap 8 — Penegakan (opsional, setelah K3)
- Buka Retur tanpa kamera siap ditolak; laporan harian resi Buka Retur yang tidak punya video per petugas.
- **Rekomendasi: tunda.**

## 6. Strategi uji (per tahap)

- DB salinan + `php -S` di worktree terpisah (cara yang sama dengan uji optimasi webcam), kamera palsu dari canvas,
  akun uji lewat INSERT, bukan menyentuh data produksi.
- Regresi wajib tiap tahap yang menyentuh kode bersama: Scan Resi Packer (Webcam) satu siklus penuh,
  Fake Video Packing satu siklus, Scan Retur lama Terima + Buka satu resi (`docs/UJI_REGRESI.md`).
- Tahap 2 dan 3, skenario wajib: scan 1 lalu scan 2 beruntun (<jeda), double-Enter scanner, scan 2 sebelum frame pertama, scan 3 resi
  yang sudah direkam (tanpa rekam), scan resi B saat A merekam (popup), Endpoint pembatalan rekaman dipanggil langsung untuk `jenis=R` (harus ditolak), tab mati lalu scan ulang resi yang sama (tidak boleh merekam), jaringan putus,
  scan 2 terlupa (batas 15 menit, jaring SKU sisa 0, cron), potongan melewati 250 MB/20 menit, resi balik kurir, komplain ditolak,
  belum Terima Retur ditolak, double submit, permintaan unggah dirakit di luar halaman untuk resi yang sudah direkam.

## 7. Rilis bertahap dan mundur

1. Tahap 0 selesai, K1–K7 diputuskan.
2. Rilis Tahap 1 untuk webmaster saja, lalu satu PC retur.
3. Rilis Tahap 2+3 (bersamaan) mode peringatan ke satu petugas selama 1 minggu, ukur ukuran/durasi, baru ke semua.
4. **Mundur:** menyembunyikan menu (hak akses dicabut) atau kembali ke Scan Retur lama kapan pun tanpa
   kehilangan data retur; video yang sudah terekam tetap tersimpan.
