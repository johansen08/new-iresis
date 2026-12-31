# Dashboard Retur New

Menu **Retur → Dashboard Retur New** (`retur/dashboard-retur-new`, controller `Dashboard_retur_new`, model `Dashboard_retur_fcd`, view `views/dashboard_retur_new/index.php`). Hanya membaca data.

## Sumber angka

Tidak punya queri sendiri. `Dashboard_retur_fcd::ringkas()` memanggil `Daftar_retur_fcd::get_list()` dengan parameter tab **Semua** (semua status Jubelio, jenis B+K, tanpa batas baris), jadi definisi tahap, retur final Jubelio, lost scan, dan batas Hangus **sama persis** dengan Daftar Retur Penjualan. Total dashboard = isi tab Semua pada periode yang sama.

Rentang tanggal disaring dengan **tanggal tahap** (bukan tanggal pesan), sama seperti Daftar Retur. Preset: 7/30/90 hari, Tahun ini (default), Semua.

## Susunan halaman (urutan baca = urutan penting)

1. **Empat kartu rupiah**: Kerugian paket hangus (paling menonjol) → Belum diterima, masih bisa diselamatkan (+ tombol paket yang hangus dalam 5 hari, membuka daftarnya) → Di gudang, belum diverifikasi → Tuntas.
2. **Posisi paket**: 7 tahap, klik untuk menyaring.
3. **Satu tabel peringkat** dengan pilihan Toko / Marketplace / Kurir: 10 baris awal, bisa diurutkan, baris Total.

Nilai = `SUM(amount)` `tblreturjubelio`, yaitu **harga jual**, bukan modal (`tblsku.hpp` belum terisi). Resi tanpa nilai terhitung Rp 0 dan jumlahnya disebut di bawah kartu.

## Tahap

Belum Terima → Hangus (belum diterima > 30 hari) → Sudah Terima → Sudah Buka → Serah Terima → Sudah Verifikasi → Selesai (final di Jubelio). Satu retur masuk tepat satu tahap, jadi jumlah tujuh tahap = total. "Hangus dalam 5 hari" = Belum Terima berumur 25–30 hari.

## Daftar hampir hangus

Tombol peringatan di kartu kedua membuka daftar paketnya: no. resi, no. pesanan, toko, kurir, tanggal acuan umur, sisa waktu (30 − umur; 0 = hari terakhir), pcs, nilai. Paling mendesak di atas. Mengikuti saringan Toko/MP/Kurir. Bila tanggal retur belum ada, tanggalnya ditandai `tgl kirim` / `tgl pesan`.

## Peringkat

- Tanpa saring tahap, kolomnya: Paket retur, Belum diterima, Nilai belum diterima, Hangus, Kerugian hangus (+ porsi). Bila tahap disaring: Paket, Pcs, Nilai.
- Klik nama atau tahap menyaring seluruh halaman; kartu rupiah mengikuti saringan Toko/MP/Kurir, tidak mengikuti saringan tahap (kartu memang rincian per tahap).
- **Kurir** disatukan lewat aturan "mengandung" (`Dashboard_retur_fcd::$ATURAN_KURIR`): SPX, J&T, GoTo, JNE, Ninja, LEX ID; sisanya "Lainnya". Menambah kurir/varian = tambah kata kunci di aturan itu.

## Kriteria uji

- Kerugian hangus terlihat tanpa scroll di 1366×768 dan sama dengan penjumlahan tab Hangus Daftar Retur (selisih pembulatan Rp 1–2 wajar).
- Jumlah 7 tahap = total; baris Total tabel = kartu, untuk ketiga kelompok.
- Semua kontrol bisa dipakai lewat keyboard; tidak ada angka 0 palsu saat memuat; galat menyembunyikan angka lama.
- Lebar 1366, 1024, dan 375 tidak menggeser halaman ke samping (tabel menggeser di dalam kotaknya).

## Teknis

Server mengirim sel `[mp, kurir, nama_kurir_mentah, toko, tahap, paket, nilai, pcs, paket_segera, nilai_segera, paket_tanpa_nilai]` berkamus, plus `segera` `[resi, no_pesanan, mp, kurir, toko, tanggal, sumber_tanggal, umur, pcs, nilai]`; penyaringan silang dilakukan di browser. Hasil di-cache 120 detik di `application/cache/dashboard_retur_new3_*.json` (tombol **Segarkan** melewatinya). Kelas CSS berawalan `drb-` supaya tidak bentrok dengan tema. Hak akses menu disalin dari Daftar Retur Penjualan (migrasi `run_dashboard_retur_new_menu_migration`, `BOOTSTRAP_VERSI` 2026-11-25.1).
