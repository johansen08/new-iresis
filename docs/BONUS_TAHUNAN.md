# Laporan → Bonus Tahunan

Rekap picking & packing setahun per karyawan untuk bonus tahunan, dengan detail
per resi dan unduhan 2 berkas Excel. URL `bonus-tahunan`, akses awal hanya
webmaster (role 1); role lain dibuka dengan menambah id-nya di
`Bonus_tahunan::ROLE_BOLEH` **dan** `MY_Controller::run_bonus_tahunan_migration()`.

## Alur

1. **Proses Data** (konfirmasi dulu) menjalankan `php index.php cron bonus_tahunan <tahun>`
   di latar. Halaman menampilkan bilah progres; boleh ditinggal. Hanya satu proses
   boleh jalan (kunci berkas `proses.lock`).
2. Proses membaca prod + arsip (**baca-saja**, per potongan 40.000 `id_resi`) dan
   menulis snapshot ke `application/cache/bonus_tahunan/<tahun>/<putaran>/`.
   `aktif.txt` baru dipindah setelah semuanya berhasil, jadi data lama tetap
   terpakai selama proses dan bila proses gagal. Putaran lama dihapus otomatis.
3. Halaman hanya membaca snapshot; tidak ada query hitung saat halaman dibuka.

Jalankan **di luar jam sibuk**: beberapa menit, membaca jutaan baris, dan butuh
± 5 GB ruang disk sementara (snapshot jadi ± 1 GB per tahun).

Bisa juga dijalankan manual:

```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\new-iresis\index.php cron bonus_tahunan 2026
```

## Tampilan

| Tab | Isi | Filter |
|---|---|---|
| Rekap | Total picking, packing, semua per karyawan | cari nama/absen, jabatan, bulan (total ikut dihitung ulang), kontribusi, minimal total |
| Rekap per Bulan | Kolom per bulan: Total / Picking / Packing / keduanya | sama dengan Rekap |
| Detail Resi | Satu baris per resi, per bulan tanggal pesan, dihalamankan di server | cari resi/pesanan/SKU, karyawan, peran, status picking, status packing, dihitung, jumlah SKU, rentang tanggal |
| Keterangan | Aturan hitung | — |

Klik nama karyawan untuk membuka detail resinya.

## Export Excel (2 berkas)

Selalu seluruh data tahun itu (tidak mengikuti filter), dibuat saat Proses Data:

- `Rekap_Bonus_Picker_Packer_<tahun>.xlsx` — REKAP, REKAP PER BULAN (rumus
  COUNTIFS), DETAIL JAN…DES, KETERANGAN. Ratusan MB; berat dibuka.
- `Rekap_Bonus_Picker_Packer_<tahun> (REKAP ONLY).xlsx` — sheet REKAP saja, berupa angka.

## Aturan hitung

- Periode: tanggal pesan 1 Januari – 25 Desember.
- Picking = pegawai pada scan picker; packing = akun pada scan packing pertama.
- Scan prod diutamakan; arsip melengkapi. Scan yang menempel di ID resi lama
  dipulihkan lewat nomor pesanan bila pasangannya 1:1.
- Resi > 1 SKU dihitung semua. Resi 1 SKU dihitung kecuali ditandai
  **1 SKU (SPESIAL) di picking** (tidak dihitung untuk picker maupun packer).
- Tidak dihitung: akun trainee/trainer/fake/testing, akun IRESIS, picker ID 134
  (pola `Bonus_tahunan_gen::DIKECUALIKAN`).
- Nama digabung menurut nama + no absen (angka di ujung `NAMA - JABATAN - NOABSEN`).

## Berkas

`controllers/Bonus_tahunan.php`, `models/Bonus_tahunan_fcd.php`,
`libraries/Bonus_tahunan_gen.php` + `Xlsx_alir.php`, `views/bonus_tahunan/`,
`config/bonus_tahunan.php` (lokasi PHP CLI), `Cron::bonus_tahunan`.
