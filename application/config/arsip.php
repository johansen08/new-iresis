<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
| -------------------------------------------------------------------
| ARSIP DATA — setelan job malam `cron/arsip_harian`
| -------------------------------------------------------------------
| Skema: iresis_prod = jendela data hidup (retensi_hari terakhir);
|        iresis_arsip = SEMUA data sejak awal sampai putaran terakhir,
|        tabel & kolom persis sama dengan prod (superset, bukan sisa).
| Penjelasan lengkap di docs/ARSIP_DATA.md.
|
| Nama DB prod TIDAK diatur di sini — diambil dari koneksi aktif
| (secrets.php `db_database`) supaya tidak bisa salah arah.
*/

// Nama database arsip. Harus di server MariaDB yang sama dengan prod
// karena job memakai REPLACE INTO arsip.tabel SELECT * FROM prod.tabel.
$config['db_arsip'] = 'iresis_arsip';

// Retensi keluarga resi di prod (hari, dihitung dari aktivitas terakhir resi).
// Dipakai tahap purna (§4c dokumen) — aktif sejak 21 Sep 2026.
$config['retensi_hari'] = 60;

// Retensi khusus tabel yang BUKAN bagian keluarga resi (hari), diarsipkan tahap
// purna berdasarkan kolom tanggalnya sendiri. tblkpi = agregat per user/hari
// (dashboard KPI membandingkan bulan), notifications = lonceng di header.
$config['retensi_khusus'] = array(
	'tblkpi'        => array('hari' => 400, 'kolom' => 'tanggal'),
	'notifications' => array('hari' => 30,  'kolom' => 'created_at'),
);

/*
| -------------------------------------------------------------------
| PURNA — pindahkan keluarga resi > retensi dari prod (tahap 7)
| -------------------------------------------------------------------
| Satu-satunya bagian yang menjalankan DELETE di prod. Alurnya per batch:
| pilih calon → REPLACE keluarga ke arsip → verifikasi tiap PK ada di arsip →
| DELETE di prod (anak dulu, induk terakhir) dalam satu transaksi. Gagal
| verifikasi = berhenti tanpa menghapus. Rinciannya di docs/ARSIP_DATA.md §4c.
*/

// FALSE: putaran malam 01.00 hanya sinkron. TRUE: setelah sinkron, purna ikut
// jalan dengan sisa batas waktu. Nyalakan setelah eksekusi manual pertama
// (php index.php cron arsip_purna jalankan) terbukti bersih.
$config['purna_aktif'] = TRUE;  // dinyalakan 21 Sep 2026 14.15 setelah purna pertama bersih (1.902.185 resi)

// Jumlah resi per batch (panjang daftar IN). 2.000 resi ≈ 10-15 rb baris anak.
$config['purna_batch_resi'] = 2000;

// modified_at SEBELUM waktu ini tidak dianggap aktivitas saat memilih calon purna
// (tanda "masih terbuka" di tabel anak tetap berlaku). Sekali pakai: impor/koreksi
// bulan Jul 2025–Nov 2026 (Nov–Des 2026) membuat ±1,84 juta resi lama tertahan
// 60 hari lagi. Perubahan SESUDAH waktu ini tetap dihitung. Kosong = tidak dipakai.
$config['purna_abaikan_ubah_sebelum'] = '2026-12-30 00:00:00';

// Gerbang keselamatan: purna MENOLAK jalan kalau backup arsip terbaru lebih tua
// dari N jam, atau sinkron terakhir lebih tua dari N jam. Pola berkas mengikuti
// task "IRESIS - Backup arsip 02.30" (backup_db.ps1 -Database iresis_arsip).
$config['purna_backup_pola']     = 'C:/backup-db/otomatis/iresis_arsip_*.sql.gz';
$config['purna_backup_maks_jam'] = 36;
$config['purna_sinkron_maks_jam'] = 36;

// Tabel prod yang TIDAK disalin ke arsip: pola nama (substring, tanpa regex)
// untuk tabel sisa/backup yang tidak sengaja tertinggal di prod.
$config['kecuali_pola'] = array('_corrupt_', '_bak_', '_backup', '_dup_', 'tmp_', 'bak_', 'bk_');

// Tabel prod yang tidak disalin, disebut namanya satu per satu.
$config['kecuali_tabel'] = array();

// Tabel dengan jumlah baris <= ini (atau PK bukan integer) disalin PENUH tiap
// malam (REPLACE seluruh isi) — menutup update apa pun pada tabel master.
// Di atas itu disalin BERTAHAP: pk > watermark + baris yang berubah N hari terakhir.
$config['batas_penuh'] = 20000;

// Ukuran satu batch REPLACE INTO ... SELECT pada tabel bertahap (jumlah baris).
$config['batch'] = 50000;

// Jeda antar batch (milidetik) supaya I/O tidak menyedot disk saat muat awal.
$config['jeda_batch_ms'] = 100;

// Baris yang kolom-ubahnya >= NOW() - N hari disalin ulang tiap malam
// (menangkap UPDATE pada baris lama tanpa menunggu tahap purna).
$config['jendela_ubah_hari'] = 2;

// Nama kolom yang dianggap penanda "baris diubah" (dicocokkan berurutan,
// dipakai yang pertama ada dan bertipe datetime/timestamp).
$config['kolom_ubah'] = array('modified_at', 'updated_at', 'updated', 'tanggal_update', 'last_update');

// Batas waktu satu putaran (detik). Lewat batas → berhenti rapi di antara batch,
// putaran berikutnya melanjutkan dari watermark. Muat awal 3+ GB butuh beberapa putaran.
$config['maks_detik'] = 7200;

// Kunci supaya dua putaran tidak jalan bersamaan; dianggap basi setelah N detik.
$config['kunci_basi_detik'] = 6 * 3600;

/*
| -------------------------------------------------------------------
| OPTIMASI — kembalikan ruang disk setelah purna (tahap 8)
| -------------------------------------------------------------------
| DELETE tidak mengecilkan berkas .ibd (innodb_file_per_table). OPTIMIZE TABLE
| membangun ulang tabel (InnoDB: ALTER ... FORCE, online) — dijalankan
| Cron::optimasi_tabel lewat task "IRESIS - Optimasi tabel" (22.30, tanggal 1
| tiap bulan; pertama kali 21 Sep 2026). Ditolak di jam kerja kecuali dipaksa.
*/
$config['optimasi_tabel'] = array(
	'tblprintresi', 'tbldetailprintresi', 'tblresiambilbarang', 'tblpacking',
	'tblresikeluar', 'tblpacker_performance_logs', 'tblkpi', 'notifications',
);
// Jam kerja yang dilindungi (OPTIMIZE mengunci tabel beberapa menit).
$config['optimasi_jam_mulai']   = 7;
$config['optimasi_jam_selesai'] = 22;

/*
| -------------------------------------------------------------------
| KELUARGA RESI — tabel-tabel yang "ikut" satu resi
| -------------------------------------------------------------------
| Dipakai pastikan_resi_live() (tarik keluarga resi lama dari arsip ke prod
| saat alur retur/CS/cek resi membutuhkannya) dan nanti tahap purna (pindah
| keluarga resi > retensi). Urutan penting: induk dulu, tabel ber-FK setelah
| induknya (tblcs_complain sebelum tblcs_complain_detail).
|   kolom = kolom di tabel itu yang merujuk resi
|   pakai = 'id' (nilai = tblprintresi.id_printresi) atau 'noresi'
*/
$config['keluarga_resi'] = array(
	'tblprintresi'               => array('kolom' => 'id_printresi', 'pakai' => 'id'),
	'tbldetailprintresi'         => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblresiambilbarang'         => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblpacking'                 => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblresikeluar'              => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblpacker_performance_logs' => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblscan_ndd'                => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblresiretur'               => array('kolom' => 'id_resi',      'pakai' => 'id'),
	'tblbukaretur'               => array('kolom' => 'resi_buka',    'pakai' => 'noresi'),
	'tblreturjubelio'            => array('kolom' => 'no_resi',      'pakai' => 'noresi'),
	'tblreturverifikasi'         => array('kolom' => 'no_resi',      'pakai' => 'noresi'),
	'tblretur_serah_terima'      => array('kolom' => 'no_resi',      'pakai' => 'noresi'),
	'tblmasalahpicker'           => array('kolom' => 'noresi',       'pakai' => 'noresi'),
	'tbllostscanpacker'          => array('kolom' => 'noresi',       'pakai' => 'noresi'),
	'tblvideopacking'            => array('kolom' => 'noresi',       'pakai' => 'noresi'),
	'tblcancelorder'             => array('kolom' => 'noresi',       'pakai' => 'noresi'),
	'tblcs_complain'             => array('kolom' => 'no_resi',      'pakai' => 'noresi'),
	'tblcs_complain_detail'      => array('kolom' => 'no_resi',      'pakai' => 'noresi'),
	// 'komplain': dipilih lewat tblcs_complain.id_complain milik resi itu
	// (FK CASCADE di prod; disalin eksplisit supaya ikut ke arsip sebelum dihapus).
	'tblcs_complain_banding'     => array('kolom' => 'id_complain',  'pakai' => 'komplain'),
	'tblcs_complain_lampiran'    => array('kolom' => 'id_complain',  'pakai' => 'komplain'),
);

/*
| -------------------------------------------------------------------
| MODE ARSIP — user melihat iresis_arsip lewat aplikasi yang sama
| -------------------------------------------------------------------
| Diaktifkan per-session lewat menu "Mode Arsip" (uri `arsip`); siapa yang
| boleh = role yang punya akses menu itu di halaman Access (roleaccess).
| MY_Controller::terapkan_mode_arsip() memindahkan koneksi ke DB arsip
| (db_select) di akhir constructor, SETELAH bootstrap migrasi dan cache
| menu — jadi DDL bootstrap selalu jatuh ke prod.
*/

// FALSE (bawaan): sesi Mode Arsip dibuat READ ONLY di MariaDB
// (SET SESSION TRANSACTION READ ONLY) — INSERT/UPDATE/DELETE ditolak server,
// halaman laporan/KPI tetap jalan karena hanya membaca (diverifikasi 21 Sep 2026:
// tulisan di menu-menu itu semuanya aksi sengaja, bukan saat membuka halaman).
// TRUE: tulisan diizinkan masuk ke arsip. Hati-hati: baris BARU yang dibuat di
// arsip memakai id yang juga akan dipakai prod, dan malam berikutnya REPLACE
// dari prod menimpanya. Nyalakan hanya kalau memang ada kebutuhan yang jelas.
$config['mode_arsip_tulis'] = FALSE;
