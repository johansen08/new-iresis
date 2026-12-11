# Scan Resi Kurangan (TIM CS)

Menu anak grup **CS**, sejajar dengan *Manajemen Komplain CS New* (`scan-resi-kurangan`).
Dipakai untuk mencatat resi paket yang **kurang** dengan scan barcode; yang salah scan bisa diedit
atau dihapus dari daftar.

## Alur di layar

- Bagian atas: kolom scan, kursor **terkunci** di sana. Setiap Enter dari scanner langsung
  mengosongkan kolom (scan baru tidak ter-append) dan resi dikirim ke server lewat antrean berurutan.
- Banner hasil: hijau *Berhasil ditambahkan*, kuning *Double — sudah tercatat* (menyebut kapan dan oleh siapa),
  merah untuk gagal. Setiap hasil memutar suara yang sama dengan menu scan lain (`suaraScan`).
- Bawah: tabel **No. Resi / Tanggal & Waktu Scan / Scan By / Aksi**, urut terbaru. Baris yang baru discan
  disorot hijau sebentar. Pencarian (resi atau nama scanner), urut kolom, dan paging berjalan di server.
- *Scan By* memakai format kolom Input Manajemen Komplain CS New: `NO.ABSEN - NAMA` (kapital), dipecah
  dari nama akun (`Cs_new::_pecah_nama_user`, salinannya di model).
- Aksi: **Edit** (ganti nomor resi lewat modal; waktu & scanner tetap) dan **Hapus** (konfirmasi dulu).

## SKU kurang (11 Des 2026)

Saat resi discan, server mencari resinya di `tblprintresi` + `tbldetailprintresi` (digabung per SKU; resi lama yang
tidak ada di data live dicari lewat `pastikan_resi_live`) dan menyimpan SKU yang kurang di `tblresi_kurangan.sku` (hanya kode SKU; qty dan nama produk tidak ditampilkan maupun disimpan lagi sejak 11 Des 2026):

- **Satuan / spesial (tepat 1 SKU)**: SKU disimpan otomatis. Banner menyebut SKU-nya.
- **Kombinasi (>1 SKU)**: scan **belum disimpan**; server menjawab `data.kode = pilih` + `data.opsi` (hanya sku) dan layar
  menampilkan daftar SKU. Satu klik pada SKU (atau ketik nomor urutnya / kode SKU di kolom scan lalu Enter) menyimpan resi
  (POST `/scan` dengan `noresi` + `sku`; SKU divalidasi harus ada di resi itu), panel hilang, kolom scan kosong lagi.
  **Esc** / tombol Batal = tidak menyimpan. Scan resi lain saat panel terbuka masuk antrean dan diproses setelahnya.
- **Resi tidak ditemukan**: tetap tersimpan seperti dulu, tanpa SKU (banner memberi tahu).
- Resi yang sudah tercatat langsung dijawab *Double* tanpa menampilkan pilihan SKU.
- **Edit nomor resi** menghitung ulang SKU: 1 SKU otomatis; kombinasi / tidak ditemukan dikosongkan.
- Tidak menyentuh `tbldetailprintresi.status_kurangan` (alur Kurangan Picker/CS tidak terpengaruh).
- Kolom **SKU Kurang** (kode saja) di tabel dan Export Excel; pencarian ikut mencari SKU.
- **Data lama**: migrasi `BOOTSTRAP_VERSI` 2026-12-11.1 menambah kolom `sku`, mencadangkan tabel ke
  `tblresi_kurangan_bak_20261211`, lalu sekali jalan mengisi resi lama yang tepat 1 SKU (`lengkapi_sku_lama()`); resi kombinasi
  dan yang tidak ditemukan dibiarkan kosong (strip di tabel). Di prod: 164 diisi, 30 kombinasi dibiarkan.

## Filter tanggal

Pemilih rentang di kepala tabel (Semua Tanggal, Hari Ini, Kemarin, 7/30 Hari Terakhir, Bulan Ini/Lalu, atau kustom;
tanggal masa depan dikunci). Kosong = semua tanggal. Mengirim `periode` = `YYYY-MM-DD - YYYY-MM-DD` (tanggal saja)
dan memfilter `scan_at` dengan rentang setengah terbuka `>= dari 00:00:00` dan `< sampai+1 hari` (jadi 23:59:59 ikut,
index `is_deleted, scan_at` terpakai). Mengikuti filter: tabel, kartu **Total** (jumlah pada periode; kartu *Hari ini*
selalu hari ini), dan **Export Excel** (keterangan Periode tercetak di file). Nilai tidak valid (format salah, 2026-02-31)
diabaikan = semua tanggal; rentang terbalik ditukar (`Scan_resi_kurangan_fcd::parse_periode`). Kalau resi baru discan
saat filter berakhir sebelum hari ini, filter dilepas otomatis supaya resi barunya terlihat.

## Export Excel

Tombol **Export Excel** di kepala tabel mengunduh `Resi_Kurangan_<tanggal>.xlsx` sesuai **kata kunci pencarian
yang sedang aktif** (kosong = semua, maks. 50.000 baris, terbaru dulu). Isi: judul + keterangan (pengunduh, jumlah,
pencarian), kolom No / No. Resi (teks, tidak diubah Excel jadi angka) / Tanggal Scan / Jam Scan (nilai tanggal & waktu
asli) / No. Absen / Scan By. Styling: header ungu, border tipis, zebra, kolom rata, freeze pane, autofilter, tanpa
gridline, A4 dengan header diulang tiap halaman. Endpoint `POST scan-resi-kurangan/export` (cek akses sama seperti
endpoint lain); dipicu lewat form tersembunyi ke iframe supaya halaman SPA tidak berpindah.

## Data

Tabel `tblresi_kurangan` (dibuat `MY_Controller::run_scan_resi_kurangan_migration`, `BOOTSTRAP_VERSI` 2026-12-10.1):

| Kolom | Isi |
|---|---|
| `noresi` | resi apa adanya (spasi/CRLF/zero-width dibuang), maks. 100 karakter |
| `noresi_aktif` | sama dengan `noresi` selama baris aktif, **NULL** setelah dihapus; kolom ini `UNIQUE` |
| `scan_at`, `scan_by`, `no_absen_input`, `nama_penginput` | waktu + id user + snapshot absen/nama penscan |
| `sku` (`qty_kurang` tidak dipakai lagi) | SKU yang kurang; NULL untuk kombinasi lama / resi tidak ditemukan |
| `updated_at/by` | terakhir diedit |
| `is_deleted`, `deleted_at/by` | soft-delete |

- Resi yang sama tidak bisa tercatat dua kali selama aktif — dijaga UNIQUE di MySQL (bukan SELECT-lalu-INSERT),
  jadi scan beruntun tidak bisa menembusnya. Pencocokan tidak membedakan huruf besar/kecil.
- **Tidak ada DELETE.** Hapus = `is_deleted = 1` + `noresi_aktif = NULL`; resi yang sudah dihapus boleh discan lagi
  (baris lama tetap ada sebagai jejak).
- Resi yang tidak ada di `tblprintresi` tetap dicatat (tanpa SKU); keberadaannya hanya dipakai untuk mengisi SKU.
- PHP 8.1+ melempar `mysqli_sql_exception` pada duplikat; model menangkapnya (`tulis()`) supaya tidak
  mencetak halaman error HTML ke JSON.

## Akses

Menu + `roleaccess` disalin dari Manajemen Komplain CS New (+ role 1 dan 2). Controller memeriksa
`roleaccess` di setiap endpoint (`boleh()`), bukan hanya sidebar. Mode Arsip: scan/edit/hapus ditolak dan daftar
dikosongkan (tabel ini tidak masuk `config/arsip.php`).

## Endpoint

`scan-resi-kurangan` (halaman), `/scan` (+ `sku` untuk resi kombinasi), `/get-data`, `/edit`, `/hapus` — semua POST kecuali halaman; respons
lewat `make_ajax_response` (status di `code`, hasil scan di `data.kode`: `ok|pilih|double|kosong|gagal|ditolak`).
