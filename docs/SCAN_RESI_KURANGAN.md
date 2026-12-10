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

## Data

Tabel `tblresi_kurangan` (dibuat `MY_Controller::run_scan_resi_kurangan_migration`, `BOOTSTRAP_VERSI` 2026-12-10.1):

| Kolom | Isi |
|---|---|
| `noresi` | resi apa adanya (spasi/CRLF/zero-width dibuang), maks. 100 karakter |
| `noresi_aktif` | sama dengan `noresi` selama baris aktif, **NULL** setelah dihapus; kolom ini `UNIQUE` |
| `scan_at`, `scan_by`, `no_absen_input`, `nama_penginput` | waktu + id user + snapshot absen/nama penscan |
| `updated_at/by` | terakhir diedit |
| `is_deleted`, `deleted_at/by` | soft-delete |

- Resi yang sama tidak bisa tercatat dua kali selama aktif — dijaga UNIQUE di MySQL (bukan SELECT-lalu-INSERT),
  jadi scan beruntun tidak bisa menembusnya. Pencocokan tidak membedakan huruf besar/kecil.
- **Tidak ada DELETE.** Hapus = `is_deleted = 1` + `noresi_aktif = NULL`; resi yang sudah dihapus boleh discan lagi
  (baris lama tetap ada sebagai jejak).
- Resi **tidak divalidasi** ke `tblprintresi`: yang discan langsung dicatat.
- PHP 8.1+ melempar `mysqli_sql_exception` pada duplikat; model menangkapnya (`tulis()`) supaya tidak
  mencetak halaman error HTML ke JSON.

## Akses

Menu + `roleaccess` disalin dari Manajemen Komplain CS New (+ role 1 dan 2). Controller memeriksa
`roleaccess` di setiap endpoint (`boleh()`), bukan hanya sidebar. Mode Arsip: scan/edit/hapus ditolak dan daftar
dikosongkan (tabel ini tidak masuk `config/arsip.php`).

## Endpoint

`scan-resi-kurangan` (halaman), `/scan`, `/get-data`, `/edit`, `/hapus` — semua POST kecuali halaman; respons
lewat `make_ajax_response` (status di `code`, hasil scan di `data.kode`: `ok|double|kosong|gagal|ditolak`).
