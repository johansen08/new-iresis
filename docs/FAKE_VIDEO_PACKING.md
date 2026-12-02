# Fake Video Packing

Menu **TIM CS → Fake Video Packing** (uri `fake-video-packing`, controller `Fake_video_packing`).
Dipakai kalau resi **sudah selesai di-packing** lewat Scan Resi Packer (Webcam) tetapi
**videonya hilang** (mis. terhapus tanpa sengaja). Packing diperagakan ulang di depan
kamera dan hasilnya disimpan sebagai `<noresi>-F.webm`.

Hak akses: webmaster (1), admin (2), client packer (4). Daftar yang sama dikunci di tiga
tempat dan harus sejalan: `MY_Controller::run_fake_video_packing_migration()` (hak menu),
`Fake_video_packing::ROLE_BOLEH`, dan `Packer::ROLE_BOLEH_FAKE_VIDEO` (penjaga endpoint unggah,
karena endpoint itu bisa dipanggil langsung).

## Alur

Sama dengan Scan Resi Packer (Webcam): scan pertama membuka rekaman, scan kedua (atau tombol
**Selesai Rekam**) menutupnya. Jeda minimum 5 detik, kamera wajib siap, resi lain ditolak selama
satu resi masih direkam, **Batal Scan** membuang rekaman yang sedang jalan.

Beda dengan menu packing biasa — semuanya disengaja:

| | Scan Resi Packer (Webcam) | Fake Video Packing |
|---|---|---|
| Syarat resi | belum di-packing, sudah di-picker, bukan batal/selesai | **sudah** pernah di-packing. Status pesanan (COMPLETED, CANCELED) tidak dipersoalkan, karena video dicari justru setelah komplain |
| Tulis ke `tblpacking` / KPI / monitoring packer | ya | **tidak sama sekali** |
| Tulis ke `tblbatalscanpacker` saat Batal Scan | ya | tidak |
| Check-in/istirahat packer | dicek | tidak dicek |
| Siklus scan di session | kunci `packer_double_scan_webcam` | kunci `fake_video_scan` (terpisah, tidak saling mengganggu) |
| Nama berkas | `<noresi>.webm`, `-2`, `-3` … | `<noresi>-F.webm`, `-F2`, `-F3` … |
| Tulis ke `tblvideopacking` | `jenis = NORMAL` | `jenis = FAKE` |

Satu-satunya tabel yang ditulis menu ini adalah `tblvideopacking` (lewat unggahan video).

## Keputusan rancangan

- **Tidak ada yang tertimpa.** Rekam ulang kedua untuk resi yang sama jadi `-F2`, ketiga `-F3`.
  Nomor juga dilewati kalau namanya dipegang resi lain (resi bernama `X-F`) atau berkasnya
  sudah ada di disk. Batas 20 rekaman ulang per resi (`Packer::MAKS_BAGIAN_VIDEO`).
- **Resi yang belum di-packing ditolak** (popup "Resi Belum Di-packing", suara error) dan
  diarahkan ke Scan Resi Packer (Webcam). Penjaga yang sama ada di endpoint unggah
  (`Packer::upload_video_packing` dengan `jenis=F`), jadi permintaan yang dirakit di luar halaman
  juga ditolak.
- **Penomoran rekaman asli tidak bergeser.** `Video_packing_fcd::bagian_berikutnya()` hanya
  menghitung `jenis = NORMAL`; rekaman ulang punya penomoran sendiri
  (`urutan_fake_berikutnya()`), disimpan di kolom `bagian`.
- **Tab mati di tengah rekam ulang**: halaman dibuka lagi → rekaman lanjut otomatis sebagai berkas
  `-F` berikutnya (sama seperti menu packing biasa; potongan WebM dari dua sesi tidak bisa disambung).
- **Batas durasi 90 menit**: rekaman berhenti, siklus ditutup lewat `fake-video-packing/tutup-batas`,
  tanpa menyimpan data packing.

## Tampilan CS (menu Video Packing)

Rekaman ulang tampil **setelah** rekaman asli, berjudul **Video Ulang (-F)** dengan peringatan
"Bukan rekaman packing asli", dan tidak ikut hitungan "Terbagi N bagian". Kolom `jenis` dikirim
`Cs::video_packing_data` sebagai `NORMAL`/`FAKE`.

## Perubahan teknis

- Tabel `tblvideopacking`: kolom `jenis ENUM('NORMAL','FAKE') NOT NULL DEFAULT 'NORMAL'`
  (migrasi bootstrap, `BOOTSTRAP_VERSI 2026-12-02.1`). Baris lama otomatis `NORMAL`.
- `assets/js/packer_video.js`: `PackerVideo.sinkron()` menerima `jenis: 'F'` dan `uriMenu`;
  potongan dikirim dengan `jenis=F`. Tanpa opsi itu perilakunya tidak berubah. Panel kamera
  mengenali dua penanda halaman: `scan-packer-webcam-root` dan `fake-video-packing-root`.
- Route di `config/routes.php`: `fake-video-packing`, `/selesai`, `/batal-scan`, `/tutup-batas`.
  Unggah potongan, izin antrean unggah, dan pembatalan rekaman memakai endpoint `packer/*` yang sudah ada.
- `Video_packing_fcd::punya_kolom_jenis()` melindungi `get_by_resi`/`bagian_berikutnya` kalau kolom
  belum ada (mis. Mode Arsip membaca `iresis_arsip` sebelum struktur arsip disinkronkan).

## Deploy ke produksi

1. `git pull` seperti biasa (`docs/PANDUAN_PULL_PRODUKSI.md`). Migrasi jalan sendiri di request pertama
   (kolom `jenis` + menu + hak akses 1, 2, 4).
2. Samakan struktur arsip supaya salin/tarik-balik `tblvideopacking` tidak gagal "Column count doesn't match":

```powershell
C:\xampp\php\php.exe index.php cron arsip_harian cek_skema
```

3. User yang sedang login perlu memuat ulang halaman agar menu baru muncul (cache menu per versi).

## Uji (hasil 2 Des 2026, DB salinan `iresis_prod_uji`, php -S, kamera palsu dari canvas)

| Skenario | Hasil |
|---|---|
| Resi belum di-packing | ditolak, popup "Resi Belum Di-packing", tidak ada siklus terbuka |
| Resi tidak ada | ditolak "Resi tidak ditemukan" |
| Resi sudah di-packing, scan 1 → scan 2 | rekaman `<noresi>-F.webm`, `jenis=FAKE`, `SELESAI`; `tblpacking` tidak berubah |
| Rekam ulang resi yang sama | `-F2`, berkas `-F` tidak berubah (ukuran sama) |
| Resi COMPLETED yang sudah di-packing | diterima |
| Resi lain discan saat satu masih direkam | ditolak `scan_beda_resi` |
| Tombol Selesai Rekam | menutup rekaman, tanpa tulisan packing |
| Batal Scan | berkas dibuang, baris `DIBATALKAN`, `tblbatalscanpacker` tidak bertambah |
| Reload halaman di tengah siklus | bilah "menunggu scan kedua" dan resi rekaman kembali |
| Role client picker (3) | halaman "Akses Ditolak"; unggah `jenis=F` → 403 |
| Role admin (2) dan client packer (4) | halaman terbuka, unggah `jenis=F` diterima |
| Unggah `jenis=F` untuk resi belum di-packing / tidak ada | 400 |
| Unggah normal (tanpa `jenis`) | tetap `NORMAL`, nama `<noresi>.webm`, bagian 1 |
| Resi asli yang sudah punya `-F` lalu direkam normal | tetap bagian 1 (rekaman ulang tidak menggeser) |
| Resi bernama `X-F` direkam normal saat `X-F.webm` milik rekaman ulang `X` | nama jadi `X-F-2.webm`, tidak menimpa |
| CS Video Packing | rekaman asli dulu, lalu "Video Ulang (-F)" dan "ke-2", "ke-3" dengan peringatan |
| Scan Resi Packer (Webcam) biasa | tidak berubah (popup penolakan, perekaman normal) |
| Migrasi dijalankan berulang | satu baris menu, tiga baris `roleaccess` |
