# Verifikasi data penjualan April 2026

Dikerjakan 3–4 Des 2026. Sumber valid: `APRIL-2026-PESANAN.xlsx` (non-Shopee) dan `APRIL-2026-FAKTUR.xlsx` (Shopee `SP-` dan lainnya), ekspor Jubelio. Keduanya saling konsisten (gabungan 237.873 pesanan).
Semua perubahan lewat staging dan cadangan di database `iresis_perbaikan`, 3 kali konfirmasi per tahap, tanpa `DELETE`/`DROP`/`TRUNCATE`.

## Hasil akhir

| Ukuran | Sebelum | Sesudah |
|---|---|---|
| Penjualan COMPLETED April (pcs, per `tanggal_pesan`, di luar Paket Hilang) | 24.670 | **343.873** (Excel: 343.872) |
| Status pesanan beda dengan Excel | ±209.000 | 0 |
| Marketplace TikTok | 14 resi | 120.143+ |
| Pesanan Excel yang belum ada di iresis | ±11.900 | 0 |

Hitungan Excel: per resi (PESANAN diutamakan, FAKTUR cadangan), status COMPLETED, tanggal pesan April, tanpa label `Paket Hilang`.

## Tahap

| Tahap | Isi | `modified_by` | Baris |
|---|---|---|---|
| 1 | Status dan tanggal selesai/retur/kirim | `perbaikan_status_apr26` | arsip 219.773 + prod 11 |
| 2 | Qty rincian diubah, rincian baru (ID 7.400.038–7.400.116) | — | 152 + 1 qty, 79 rincian |
| 3 | 255 resi Lazada `LXAD` diganti nomor Jubelio (nomor lama di `keterangan`), 36 resi dobel `RESI DIGANTI`; tabel retur/lost scan ikut | `ganti_resi_apr26`, `tandai_resi_dobel_apr26` | 255 + 36 |
| 4 | Marketplace Tokopedia→TikTok (120.129), batas kirim, tanggal kirim, toko | `samakan_kolom_apr26` | arsip 120.533 + prod 19 |
| 5A | Header lama yang `tanggal_pesan`-nya kosong dilengkapi; 45 rincian hilang ditambah (ID 7.400.117–7.400.161) | `lengkapi_header_apr26` | arsip 271 + prod 1 |
| 5B | Pesanan baru lewat **produksi** (ID otomatis; sinkron 01.00 menyalin ke arsip) | `lengkapi_cancel_apr26`, `lengkapi_pesanan_apr26` | 11.573 cancel + 46 lain; 12.829 rincian |
| 6 | Label `Paket Hilang` (72 resi, 92 pcs) | `label_paket_hilang_apr26` | arsip 72 + prod 1 |
| 7 | 17 resi konflik COMPLETED↔RETURNED mengikuti Excel | `putuskan_konflik_apr26` | 17 |

Skrip tiap tahap: `logs/verifikasi_april_2026/langkah1.sql` … `langkah7.sql` (folder di-gitignore). Tabel `bak_apr_t*` dan `stg_apr_t*` di `iresis_perbaikan` jangan di-`DROP`.

## Catatan teknis dan temuan

- **April ada di arsip.** Upload 22.00 hanya menyentuh prod dan melewati resi yang sudah di arsip, sehingga status di arsip tertinggal (lihat memori status arsip tertinggal). Sinkron 01.00 menyalin prod→arsip per id.
- **Filter tanggal menyesatkan.** Ekspor pembanding yang memfilter `tanggal_pesan` April melewatkan 318 resi yang header-nya sudah ada tapi `tanggal_pesan` kosong. Bila membandingkan bulan lain, cocokkan juga berdasarkan `noresi`, bukan hanya rentang tanggal.
- **Cancel tanpa resi:** `noresi` = `no_pesanan`, `tanggal_printresi` nol, `status_wms` CANCELED, label `Canceled`. SO tanpa resi: `noresi` = nomor SO tanpa awalan `SO-`, kurir 17.
- **Kurir** baru ditentukan dengan aturan yang sama seperti `Receipt_fcd::insert_receipt` (`detectCourier`, JNT menurut tanggal).
- **17 resi konflik:** tidak ada barang retur yang masuk gudang (`tblresiretur`, `tblbukaretur`, serah terima kosong) dan semuanya sudah scan keluar. 14 resi Shopee/TikTok (Excel COMPLETED dengan tanggal retur terisi) jadi COMPLETED; 3 resi Lazada jadi RETURNED (cocok dengan `tblreturjubelio` BARANG RETUR).
- **Dibiarkan:** marketplace INTERNAL/SO (RESELLER id 6) tidak diubah ke marketplace asal; 54 Shopee CANCELED lama dan 36 Lazada `RESI DIGANTI` hanya ada di iresis; 1 rincian dengan qty beda.
- **Pembatalan:** baris yang ditambahkan tidak bisa dihapus (aturan proyek). Caranya `UPDATE status_pesanan='CANCELED'` pada baris bertanda `modified_by`; tahap UPDATE dipulihkan dari tabel `bak_apr_t*`. Semuanya lewat aturan konfirmasi.
- **Kesalahan kecil yang pernah terjadi:** `LOAD DATA` dengan terminator baris keliru memuat 1 baris sampah ke `stg_apr_t6` (tabel diabaikan; yang dipakai `stg_apr_t6b`). Tabel staging harus `latin1` agar join ke `tblprintresi` memakai indeks (utf8mb4 membuat kueri berjam-jam).
