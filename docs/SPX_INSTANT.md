# Input SPX Instant (TIM RESI)

Pesanan SPX Instant sengaja **belum diambil resinya** di marketplace supaya kurir tidak langsung menjemput.
Akibatnya pesanan itu tidak ada di laporan Jubelio dan tidak ikut upload otomatis, padahal harus sudah
diproses di iresis (picker → packer). Menu **TIM RESI → Input SPX Instant** (`spx-instant`) menutup celah itu.

## Alur

1. User scan **no pesanan** (`26121992AKK9C3` atau lengkap `SP-26121992AKK9C3`).
2. `Spx_instant_fcd::tambah()` memanggil `Jubelio_stok::pesanan_untuk_iresis()`: cari
   `GET core-api/sales/v2/orders/?q=<no>&sku_filter=false&sort_by=transaction_date&sort_direction=DESC` (parameter sama
   dengan kotak cari v2.jubelio.com, hasil sniff 19 Des 2026; cocok bila `salesorder_no`, `ref_no`, atau `salesorder_no`
   tanpa awalan sama dengan yang discan; harus persis satu pesanan), lalu `GET sales/orders/{id}` untuk SKU/qty,
   batas kirim, no picklist. Hanya membaca; tanpa cache.
3. Ditolak bila: tidak ketemu di Jubelio, sudah ada di iresis (`tbldetailprintresi.no_pesanan`), Jubelio sudah punya
   `tracking_no` (resi asli sudah ada), status bukan `PROCESSING`, kurir bukan Instant, atau tanpa rincian SKU.
4. Lolos → resi sementara `INSTANT-YYYYMMDDHHMMSS` (bila detik itu terpakai, maju satu detik), disimpan lewat
   `Receipt_fcd::insert_receipt()` (jalur yang sama dengan upload resi), dicatat di `tblspx_instant`.
5. Paket berjalan seperti biasa memakai resi sementara (scan picker, packer, video, dst.).

## Penggantian resi asli (otomatis lewat upload)

`Receipt_fcd::ganti_resi_instant()` dipanggil di awal `insert_receipt()` — dipakai upload otomatis API
(`cron/auto_upload_resi_api`), upload "penjualan pesanan 3 bulan", dan upload Excel manual. Untuk tiap baris file
yang `no_pesanan`-nya ada di `tblspx_instant` (belum diganti) dan membawa resi asli:

- `tblprintresi.noresi` diganti di tempat. `id_printresi` **tetap**, jadi rincian SKU dan semua tabel berkunci
  `id_resi` (packing, scan picker/NDD, resi keluar, dst.) ikut otomatis, tanpa baris dobel.
- Tabel yang menyimpan resi sebagai teks (`Receipt_fcd::$TABEL_RESI_TEKS`: video packing, lost scan, masalah picker/packer,
  cancel, retur, komplain, dst.) diperbarui `UPDATE IGNORE` dalam transaksi yang sama.
- Baris itu lalu diperlakukan sebagai resi lama: status/tanggal diperbarui seperti biasa.
- `tblspx_instant.noresi_asli` + `diganti_at` terisi; pesan hasil upload memuat "Resi INSTANT diganti resi asli: N".

Dilewati (dicatat di log, resi sementara dibiarkan): resi asli sudah ada di `tblprintresi`, atau satu no pesanan
membawa lebih dari satu resi di file.

**Berkas video tidak diganti namanya**: `tblvideopacking.noresi` ikut berganti, tapi `nama_file` dan berkas di disk
tetap `INSTANT-….webm` (lokasi dibaca dari `nama_file`).

## Data

`tblspx_instant` (dibuat `MY_Controller::run_spx_instant_migration()`): `no_pesanan` UNIQUE, `noresi_instant` UNIQUE,
`noresi_asli`, `id_printresi`, `dibuat_oleh/nama/at`, `diganti_at`. Menu `spx-instant` di TIM RESI (hak akses
disalin dari Upload Resi).

## Catatan operasional

- Butuh akses ke `open.jubelio.com` dari PC server (kredensial `jubelio_email`/`jubelio_password` di `secrets.php`,
  sama dengan Cek Top Level). Bila jaringan/Jubelio mati, menu menjawab "…jaringan internet sedang mati" dan tidak
  menyimpan apa pun.
- Resi sementara belum punya resi asli → laporan yang memfilter format resi (mis. kurir/marketplace) memakai
  `id_kurir` dari teks kurir Jubelio ("SPX Instant …" → Instant/Sameday).
- Diuji 19 Des 2026 di salinan DB: input pesanan nyata `SP-26121992AKK9C3` (2 SKU), input ulang ditolak (dobel),
  no pesanan salah ditolak, upload dengan resi asli mengganti noresi (id sama, 2 rincian tetap 2, video ikut).
