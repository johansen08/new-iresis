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
| Rekap | Picking, packing, jumlah salah, minus poin, bersih, total kotor & bersih per karyawan | cari nama/absen, jabatan, bulan (total ikut dihitung ulang), kontribusi, ada/tanpa kesalahan, minimal bersih |
| Rekap per Bulan | Kolom per bulan: Bersih / Kotor / Picking / Packing / Kesalahan | sama dengan Rekap |
| Kesalahan | Satu baris per kesalahan picker / komplain QC, dipotong atau tidak beserta alasannya | bulan, cari resi/pesanan/SKU, karyawan, jenis, tipe, dipotong |
| Detail Resi | Satu baris per resi, per bulan tanggal pesan, dihalamankan di server | cari resi/pesanan/SKU, karyawan, peran, status picking, status packing, dihitung, jumlah SKU, rentang tanggal |
| Keterangan | Aturan hitung | — |

Klik nama karyawan untuk membuka detail resinya; klik angka kesalahan untuk membuka daftarnya.

Filter berada di satu tombol **Filter** (pilih kategori, lalu opsi, lalu
Terapkan); waktu dipilih di tombol **Periode** (pintasan, bulan, dan kalender
rentang tanggal pada Detail Resi). Urutan tab sama dengan urutan sheet Excel.
Temuan audit UI/UX dan kriteria verifikasinya: `docs/UIUX_BONUS_TAHUNAN.md`.

## Export Excel (3 berkas)

Tambahan **REKAP + PER BULAN**: hanya sheet REKAP dan REKAP PER BULAN. Dibuat
dari `rekap.json` saat pertama diunduh (tanpa Proses Data ulang), angka per
bulan berupa nilai, REKAP dan total berumus.

Selalu seluruh data tahun itu (tidak mengikuti filter), dibuat saat Proses Data:

- `Rekap_Bonus_Picker_Packer_<tahun>.xlsx` — REKAP, REKAP PER BULAN (rumus
  COUNTIFS), KESALAHAN, DETAIL JAN…DES, KETERANGAN. Ratusan MB; berat dibuka.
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

## Potongan kesalahan

Setiap kesalahan = **50 poin** (1 poin = 1 resi, `Bonus_tahunan_gen::POIN_KESALAHAN`).
Bersih = kotor − jumlah salah × 50, boleh minus.

- Picker: satu baris `tblmasalahpicker` (kecuali tipe 5 Reject Display dan
  6 Selisih Paket Cancel), dibebankan ke picker pada scan resinya.
- Packer: satu `tblcs_complain` berhasil investigasi `QC Salah` yang belum
  dihapus, dibebankan ke packer pada scan packing resinya (bukan nama yang
  diketik di komplain). Status di prod menimpa salinan arsip.
- **Hanya memotong bila resinya dihitung** (DIHITUNG = YA) di meja itu
  (keputusan 29 Des 2026). Resi 1 SKU spesial, akun yang dikecualikan, dan
  resi di luar periode tetap terdaftar di Kesalahan dengan DIPOTONG = TIDAK.
- Bulannya mengikuti tanggal pesan resi. Laporan yang masuk belakangan baru
  terhitung setelah **Proses Data** dijalankan lagi.
- Data masalah picker baru ada sejak 25 Maret 2026.

Angka di sini tidak sama dengan menu Bonus Picker / Bonus Packer: menu itu
bonus harian dengan aturan jam dan status sendiri.

## Berkas

`controllers/Bonus_tahunan.php`, `models/Bonus_tahunan_fcd.php`,
`libraries/Bonus_tahunan_gen.php` + `Xlsx_alir.php`, `views/bonus_tahunan/`,
`config/bonus_tahunan.php` (lokasi PHP CLI), `Cron::bonus_tahunan`.
