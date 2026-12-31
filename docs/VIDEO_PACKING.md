# Rekaman Video Packing (Scan Resi Packer Webcam)

Rilis awal 19 September 2026 (resolusi 1080p + VP9); kualitas rekaman
dinaikkan lagi 1 Oktober 2026, lalu 2 Oktober 2026 codec dipilih per PC
(encoder GPU didahulukan) dan rekaman diberi ekor setelah scan kedua supaya
ujungnya tidak terpotong (lihat §4.1 dan §7). Dokumen ini rujukan utama fitur
rekaman video packing — `HANDOFF.md` §2 dan `docs/ANALISIS_PROGRAM.md` hanya
menunjuk ke sini.

## 1. Tujuan fitur

**Masalah yang diselesaikan:** saat pelanggan komplain "barang yang diterima
salah/kurang/rusak", tim CS selama ini hanya punya kata packer vs. kata
pelanggan — tidak ada bukti objektif tentang apa yang sebenarnya dimasukkan
ke paket saat packing.

**Solusi:** setiap packing di menu **Scan Resi Packer (Webcam)** direkam
videonya dari saat resi pertama kali di-scan sampai packing selesai (scan
kedua). Rekaman disimpan di server dan bisa ditonton tim CS kapan saja lewat
nomor resi, **tanpa perlu melibatkan packer atau mengandalkan ingatannya**.

Kegunaan untuk CS saat menangani komplain:

- **Verifikasi isi paket** — tonton ulang proses packing untuk resi yang
  dikomplain, cocokkan dengan klaim pelanggan (barang kurang, salah SKU,
  salah warna/ukuran, dus sudah rusak sebelum dikirim, dll).
- **Bukti ke pelanggan** — hasil konversi MP4 (lihat §5.3) bisa diunduh dan
  dikirim lewat WhatsApp sebagai bukti kalau komplain pelanggan tidak sesuai
  rekaman (barang sebenarnya sudah benar/lengkap saat dikemas).
- **Bukti ke internal** — kalau rekaman memang menunjukkan kesalahan packer
  (salah ambil, salah hitung qty), jadi dasar objektif untuk pembinaan/KPI,
  bukan tuduhan sepihak.
- **Mempersempit titik masalah** — karena rekaman dimulai tepat di scan
  pertama (bukan dari awal shift), CS bisa langsung melompat ke proses
  packing resi yang dikomplain tanpa menonton rekaman panjang yang tidak
  relevan.

Fitur ini **tidak** merekam proses picking (pengambilan barang dari rak) —
hanya proses packing. Kalau masalahnya diduga terjadi di picking, rujuk ke
`docs/LOST_SCAN.md` dan proses KPI picker, bukan video ini.

## 2. Akses — masih terbatas webmaster (uji coba)

**Penting:** per migrasi di `MY_Controller::run_video_packing_migration()`,
menu **Video Packing** (CS) dan **Scan Resi Packer (Webcam)** (packer)
**sengaja hanya diberi hak akses ke roleid 1 (webmaster)** selama fitur masih
uji coba. Tim CS/packer biasa **belum** bisa membuka menu ini sampai
roleaccess-nya ditambahkan secara eksplisit dan `BOOTSTRAP_VERSI` dinaikkan.

Kalau user melaporkan menu ini tidak muncul di sidebar, itu bukan bug —
cek dulu apakah fiturnya memang sudah waktunya dibuka untuk role mereka.

## 3. Alur kerja packer (sisi perekaman)

```
packer buka menu Scan Resi Packer (Webcam)
            │
   kamera otomatis dibuka (panel kecil di pojok kanan bawah)
            │
   scan resi pertama kali ──► kelayakan resi dicek dulu (sudah di-packing?
            │                 dibatalkan? belum di-picker? resi tidak dikenal?)
            │                 jika tidak layak → DITOLAK, kamera TIDAK mulai rekam
            ▼
      REKAM MULAI (status MEREKAM) ── bilah kuning "MEREKAM mm:ss"
            │
   packer mem-packing barang secara fisik (kamera terus merekam)
            │
            ├──► scan resi sama lagi, < jeda minimum  → DITOLAK "Packing dulu!"
            │     (rekaman TETAP jalan, bukti utuh scan 1 s/d scan sah)
            │
            ├──► scan resi LAIN                        → DITOLAK "Resi X belum
            │                                              selesai" (rekaman jalan)
            │
            ├──► tombol "Batal Scan"                   → rekaman DIBUANG, resi
            │                                              kembali seperti belum
            │                                              pernah di-scan
            │
            └──► scan resi sama lagi, ≥ jeda minimum   → tersimpan ke tblpacking,
                  kamera merekam terus sampai ekor adaptif terpenuhi (≥ 5 detik,
                  ≥ 60 frame dari kamera, +2 detik kuras encoder, maks. 15 detik),
                  lalu rekaman DIHENTIKAN & diunggah (status SELESAI)
```

Ekor adaptif (`EKOR_MIN_MS`, `EKOR_MIN_FRAME`, `EKOR_KURAS_MS`,
`EKOR_MAKS_MS`) juga berlaku untuk tombol Submit. Kalau resi
berikutnya keburu discan selama ekor berjalan, rekaman lama langsung ditutup
dan rekaman resi baru dimulai — tidak ada dua rekaman yang berjalan bersamaan.

Detail logika double-scan: `Packer::handle_double_scan_state_webcam()`
([application/controllers/Packer.php](../application/controllers/Packer.php)).

### 3.1 Kapan rekaman dianggap gagal/tidak lengkap

| Status di `tblvideopacking` | Artinya | Tetap bisa ditonton? |
|---|---|---|
| `MEREKAM` | Packing masih berlangsung saat ini | Ya, parsial |
| `SELESAI` | Ditutup normal oleh scan kedua yang sah | Ya, utuh |
| `TERPUTUS` | Tab packer tertutup / jaringan putus di tengah rekaman | Ya, sampai titik putus |
| `DIBATALKAN` | Packer menekan Batal Scan, atau potongan rusak sebelum sesi mulai | **Tidak** — berkas dihapus, baris jadi nisan |

- **Rekaman terputus** (tab mati, jaringan putus): kalau packer scan ulang
  resi yang sama setelah itu, rekaman **bagian baru** dibuat (bukan
  menyambung bagian lama — WebM dari dua sesi `MediaRecorder` tidak bisa
  disatukan). CS akan melihat lebih dari satu video untuk satu resi,
  berurutan menurut nomor bagian — tonton semuanya secara berurutan.
- **Potongan gagal terkirim** (jaringan lemah, antrean unggah menumpuk):
  video tersimpan sebagian saja, ditandai ke packer lewat popup "Video
  Terpotong". CS tetap bisa menonton bagian yang berhasil naik.
- **Batas durasi 90 menit**: pengaman untuk resi yang ditinggalkan (packer
  pindah kerjaan, lupa scan kedua) — rekaman dihentikan paksa dan resi
  otomatis ditutup sebagai packing selesai. Ini **bukan** batas kerja
  normal; packing ratusan/ribuan barang yang wajar memakan waktu lama tetap
  aman di bawah batas ini.

### 3.2 Log penyebab video terpotong (sejak 2 Des 2026)

Temuan 2 Des 2026: ±0,1% rekaman per hari berstatus `TERPUTUS`; ±70% di
antaranya video benar-benar berhenti dini (packing selesai menit–jam
kemudian, packer scan ulang → bagian 2/3). Dulu penyebabnya tidak tercatat.
Sekarang browser melapor ke `Packer::catat_kejadian_video`
(`packer/catat-kejadian-video`) yang menulis
`application/logs/kejadian_video.log`: `waktu PC user=ID noresi dur=Ns jenis detail`.

| Jenis | Artinya |
|---|---|
| `kamera_ended` | Track kamera mati (kabel USB/driver/izin dicabut). Kalau sedang merekam: rekaman ditutup + popup "Video Terpotong" ke packer |
| `mati_tak_terduga` | Recorder berhenti/error di luar `hentikan()` (juga memunculkan popup ke packer) |
| `potongan_gagal` | Unggah potongan gagal 4x / ditolak server / antrean ≥60 |
| `tab_ditutup` | `beforeunload` saat merekam |
| `pindah_menu` | Halaman scan hilang 24 detik saat merekam |
| `unggah_ulang` | Percobaan ulang **pertama** tiap rekaman, beserta alasannya (`waktu habis`, `server: ...`, JSON salah/HTML login, koneksi gagal) |
| `unggah_ringkas` | Dilaporkan di akhir rekaman yang bermasalah saja (rata-rata unggah > 3 dtk, maks > 15 dtk, atau ada percobaan ulang): `n`, `rata`, `maks`, `ulang`, `antrean_maks` |
| `antrean_penuh` | Antrean 60 potongan penuh, rekaman dihentikan (`aktif=` = jumlah unggahan berjalan). `diam=` besar = unggahan macet total; kecil = jalan tapi lebih lambat dari laju rekam |
| `antrean_macet_dipulihkan` | Watchdog membatalkan giliran unggah yang tidak berganti tahap ≥ 90 dtk dan mengirim ulang potongan yang sama |

Potongan penutup tidak bisa dikirim dengan `fetch keepalive` (batas 64 KB,
potongan 2 detik ±1,3 MB), jadi `tab_ditutup` hanya dicatat, bukan dicegah.
Ringkas per jenis: `awk '{print $6}' application/logs/kejadian_video.log | sort | uniq -c`.

Sejak 2 Des 2026 (malam) setiap baris berakhir `ip=<alamat klien>`, dan server ikut mencatat
dua jenis dari sisinya sendiri: `potongan_duplikat` (potongan yang sudah pernah tersambung dikirim
ulang) dan `potongan_tertunda` (potongan datang lebih awal dari giliran). Ringkas per IP:
`awk '{print $NF}' application/logs/kejadian_video.log | sort | uniq -c`.

**Kotak hitam browser (26 Des 2026).** Kasus: SPXID06336766358C, GB-07, 25 Des 14:06 — potongan berhenti,
tidak ada satu request pun 110 detik, lalu halaman dimuat ulang; log hanya `petunjuk=tidak_ada_jejak`.
Sekarang denyut rekaman disimpan di localStorage PC tiap 2 detik dan dilaporkan saat halaman dibuka lagi:

| Jenis | Arti |
| --- | --- |
| `sesi_mati_tab` | tab yang sama dimuat lagi: tab crash/tidak merespons lalu di-refresh |
| `sesi_mati_browser` | tab baru: Chrome ditutup paksa/crash, PC restart/hang, listrik putus |
| `sesi_mati_dibuang` | tab dibuang Chrome (Memory Saver) |
| `sesi_tertutup_tanpa_lapor` | `pagehide` jalan tetapi beacon `tab_ditutup` tidak sampai |
| `tab_beku` | halaman hidup lagi setelah timer berhenti >10 detik |
| `rekaman_macet` | halaman hidup, recorder >10 detik tanpa potongan |

Kolom: `diam` = lama dari denyut terakhir sampai dibuka lagi, `chunk_akhir` = detik potongan terakhir.
Batas: Chrome yang memulihkan sesi setelah crash bisa membawa sessionStorage, sehingga tercatat
`sesi_mati_tab` (lihat `muat=`). Bila PC baru hidup setelah cron menandai TERPUTUS (±20 menit), baris
`terputus_*` sudah tertulis `tanpa_penutup`; baris `sesi_mati_*` tetap ada di log dengan `sesi=<kode_sesi>`.

**Tindak lanjut sesi mati (28 Des 2026).** Kasus: JX8019772619, GB-08, 27 Des 17:03 (tab macet, celah ±24 dtk).

- Laporan `sesi_mati_*` memuat `sisa=` (potongan yang masih di penyangga PC) serta keadaan terakhir:
  `fps`, `fps_min`, `beku` (jumlah denyut tanpa frame baru), `ram` (heap JS), `antre`, `chrome` (versi).
- Bila `sisa=0` dan rekamannya diam >= 15 dtk, server langsung menandai TERPUTUS
  (`terputus_sesi_mati_dilaporkan`), tidak menunggu cron ±10 menit. Bila masih ada sisa, dibiarkan
  supaya potongan susulan tersambung dulu.
- Packer mendapat popup **Rekaman Sempat Putus** (lama putus dan ajakan menunjukkan ulang isi paket).
- Menu CS menampilkan "Bagian N terputus, jeda ±X tidak terekam".
- Monitoring > Penyimpanan Video: kolom **Tanpa pengganti** dan peringatan PC yang terputus >1 kali
  dalam 7 hari.

### 3.3 Penyambungan potongan di server (idempoten, tahan urutan)

Dulu `Packer::upload_video_packing` meng-*append* tiap potongan yang tiba tanpa melihat nomor
`seq`. Akibatnya potongan yang dikirim ulang (jawaban hilang padahal tulisannya berhasil)
**menggandakan isi berkas**, potongan `seq 0` yang terkirim ulang **menimpa berkas dari awal**, dan
potongan tidak bisa dikirim paralel. Sekarang `Video_packing_fcd::terapkan_potongan()`:

| Kondisi | Perlakuan |
|---|---|
| `seq` < nomor berikutnya | Sudah pernah tersambung: dibuang, jawabannya tetap sukses (`hasil=duplikat`) |
| `seq` = nomor berikutnya | Disambung ke berkas, lalu potongan tertunda yang sudah berurutan ikut disambung |
| `seq` > nomor berikutnya | Disimpan di spool sampai gilirannya (`hasil=ditunda`) |

- **Status urutan** per sesi ada di `<video_packing_dir>/_spool/<kode_sesi>/status.json`
  (`b` = nomor berikutnya, `a` = nomor potongan penutup, `d` = durasi terakhir) dan potongan
  tertunda di `<seq>-<durasi>.part`. Sengaja berupa berkas, **bukan kolom** di `tblvideopacking`:
  kolom baru membuat sinkron arsip melewati tabelnya sampai skema arsip disamakan.
- **Kunci per sesi** (`GET_LOCK('vp_<kode_sesi>')` MariaDB) membuat kirim ulang atau unggahan
  paralel dari sesi yang sama berjalan satu per satu. Dilepas otomatis saat koneksi ditutup.
- **Status `SELESAI` baru ditulis kalau semua potongan sampai penutup sudah tersambung**, bukan
  sekadar karena potongan penutup tiba. Potongan yang tiba untuk sesi yang sudah `SELESAI` atau
  `DIBATALKAN` diabaikan.
- Sesi yang sudah berjalan **sebelum** rilis ini (tidak punya `status.json`) diterima apa adanya
  seperti dulu, lalu otomatis memakai mekanisme baru.
- Spool dihapus saat sesi lengkap atau dibatalkan; sisa rekaman yang mati di tengah jalan dibuang
  `Cron::tutup_video_menggantung` (tiap 15 menit) setelah 6 jam tanpa sentuhan.
- Respons unggah kini memuat `hasil` (`ditulis`/`ditunda`/`duplikat`) dan `berikut` (nomor yang
  ditunggu server) dan `selesai` (true hanya kalau semua potongan sampai penutup sudah tersambung) — dasar
  untuk batas waktu unggah (§3.4) dan unggah paralel (§3.5).
- Folder `_spool/` ada di dalam `video_packing_dir`; tidak ada kode lain yang memindai folder itu.

### 3.4 Batas waktu unggah dan pemulihan antrean di browser (sejak 2 Des 2026)

Temuan 2 Des 2026 16:04–16:08: dua PC 100.x (F19-12, F19-14) berhenti mengirim apa pun, antreannya
terisi dari potongan lama, dan **setiap rekaman berikutnya langsung terpotong di potongan ke-1
sampai ke-10** sampai halaman dimuat ulang (F5). Dugaan kuat: satu permintaan `fetch` yang
menggantung tanpa error dan tanpa jawaban (kode lama tidak punya batas waktu) menahan `sedangUnggah`
selamanya. Sekarang di `assets/js/packer_video.js`:

- `fetchJsonBatas()` memberi batas waktu pada **permintaan izin** (`TIMEOUT_IZIN_MS` 8 dtk → kirim tanpa
  izin) dan **permintaan unggah** (`TIMEOUT_UNGGAH_MS` 40 dtk, termasuk membaca jawaban → percobaan
  ulang, maksimal `MAKS_PERCOBAAN` = 4). Mengulang aman karena server menolak potongan duplikat (§3.3).
- **Nomor giliran** (`giliranUnggah`): tiap callback permintaan membawa nomor gilirannya dan diabaikan
  kalau sudah bukan giliran aktif, sehingga jawaban telat dari permintaan yang sudah ditinggalkan tidak
  menggeser antrean untuk kedua kalinya.
- **Watchdog** (`pantauUnggahMacet`, cek tiap 5 dtk): giliran yang tidak berganti tahap selama
  `BATAS_MACET_MS` (90 dtk) dibatalkan dan potongan yang sama dikirim ulang dari awal. Ini jaring
  pengaman kalau rantai unggah mati diam-diam walau sudah ada batas waktu.
- Uji: `docs/UJI_REGRESI.md` tidak mencakup ini; pengujian dilakukan dengan server tiruan di browser
  (potongan menggantung, izin menggantung, jawaban HTML login, gagal permanen, fetch yang mengabaikan
  abort, jawaban telat) — 8 skenario lulus.
- **Berlaku di PC packer setelah halaman dimuat ulang** (F5 atau login ulang): `packer_video.js` dimuat
  sekali per muat halaman penuh, bukan per pindah menu.

### 3.5 Unggah paralel per PC (sejak 2 Des 2026)

Jalur 100.x (internet antar-ISP, lewat Tailscale) hanya mencapai ±10–15 potongan/menit per PC padahal
rekaman menghasilkan 30 — satu koneksi TCP tidak mengisi jalur, jadi antrean 60 potongan penuh dalam
±4 menit dan rekaman terpotong. `MAKS_PARALEL` (3) di `packer_video.js` memperbolehkan sampai 3
permintaan unggah berjalan bersamaan dari satu PC:

- **Hanya terpakai saat ada antrean menunggu.** Di jalur sehat antrean ~0, jadi tetap satu aliran.
- Potongan **dimulai** menurut urutan seq tapi boleh **selesai** tidak berurutan; server menyambung
  menurut seq (§3.3: yang datang lebih awal disimpan di spool, duplikat dibuang).
- Aliran utama minta izin giliran (`izin-unggah-video`); aliran tambahan tidak, supaya slot server
  (`unggah_slot_maks`) tidak terkuras oleh PC yang sedang tertinggal.
- **"Video tersimpan" tidak lagi ditandai oleh potongan penutup.** Dengan paralel potongan penutup bisa
  selesai lebih dulu daripada potongan sebelumnya, jadi popup/kabar `tersimpan` baru muncul saat server
  menjawab `data.selesai = true` (semua potongan sampai penutup tersambung).
- Watchdog dan batas waktu (§3.4) berlaku per unggahan; watchdog mengembalikan potongan yang macet ke
  depan antrean menurut urutan seq.
- Matikan dengan `MAKS_PARALEL = 1`.
- Uji (server tiruan di browser): 12 potongan @1 dtk selesai ±4 dtk dengan 3 aliran (±12 dtk dengan
  satu aliran), konkurensi puncak di server tepat 3, penutup selesai lebih dulu → `tersimpan` menunggu,
  potongan menggantung di tengah aliran paralel pulih.
- **Berlaku di PC packer setelah halaman dimuat ulang** (F5 atau login ulang).

### 3.6 Unggah ringan, izin adaptif, update baris berkala (Tahap 1 optimasi, Des 2026)

Rancangan dan angka: `docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md`, `docs/OPTIMASI_PACKER_WEBCAM_TAHAP1.md`.

- **Controller `Video_unggah`** (`application/controllers/Video_unggah.php`) melayani `packer/upload-video-packing`,
  `packer/izin-unggah-video`, `packer/catat-kejadian-video` (routes.php; alamat lama tidak berubah). Turunan
  `CI_Controller`, bukan `MY_Controller`: tanpa bootstrap migrasi, menu, mode arsip, dan lima model. Session
  dilepas segera. `batalkan-video-packing` tetap di `Packer`.
- **Update baris `tblvideopacking` tidak lagi tiap potongan**: hanya potongan pertama (INSERT), tiap
  `POTONGAN_PER_UPDATE_DB` (10) potongan, dan potongan penutup. Progres per potongan ada di `_spool/<kode>/status.json`.
  Akibatnya `ukuran_byte`/`durasi_detik` baris `MEREKAM` bisa tertinggal sampai 10 potongan (±20 dtk); cron finalisasi
  menulis ulang keduanya dari ffprobe untuk `SELESAI`/`TERPUTUS`.
- **Izin unggah adaptif** (`PAKAI_IZIN_ADAPTIF` di `packer_video.js`): izin hanya diminta setelah satu unggahan > 3 dtk
  atau ada percobaan ulang, dimatikan lagi setelah 10 unggahan cepat beruntun. Dicatat di `kejadian_video.log` sebagai
  `izin_aktif` / `izin_dimatikan`. Isi `false` untuk selalu minta izin seperti dulu.
- **Catatan waktu** (`waktu_packer_aktif` di secrets.php, mati bawaan): `application/helpers/waktu_packer_helper.php`.

### 3.7 Penyangga disk, antrean byte, versi JS (Tahap 2 optimasi, Des 2026)

Detail dan hasil uji: `docs/OPTIMASI_PACKER_WEBCAM_TAHAP2.md`. Potongan disimpan di IndexedDB (`iresis_packer_video`) sampai
diakui server; gagal 4× = ditahan dan dicoba lagi (bukan terpotong); sisa penyangga dikirim ulang saat halaman dimuat
(`penyangga_dipulihkan` di `kejadian_video.log`). Antrean dibatasi byte, bukan jumlah potongan. Balasan unggah memuat `js_versi`;
beda dengan skrip di halaman → muat ulang otomatis saat idle. Sakelar: `PENYANGGA_DISK` di `packer_video.js`.

### 3.8 Audit video harian dan peringatan dini (Tahap 4 optimasi, Des 2026)

`cron audit_video` (task 07.20) menilai kelengkapan semua video kemarin dari database (durasi vs jam scan kedua) dan mencek sampel
berkas di disk; hasil di `logs/audit_video/`. Menu Penyimpanan Video menampilkan peringatan dini (sisa SSD, rekaman putus,
kejadian browser, audit, pemindahan). Rincian: `docs/OPTIMASI_PACKER_WEBCAM_TAHAP4.md`.

### 3.10 Kamera beku: deteksi, pemulihan, dan penahanan scan (31 Des 2026)

Kasus 28 Des 2026: 14 resi (GB-07, GB-15) selesai packing tanpa video dan 14 rekaman "SELESAI" berlubang >= 10 detik.
Trek kamera tetap `live` tetapi tidak ada gambar, sehingga tidak ada event dari browser; peringatan lama baru
muncul sesudah packing tersimpan. Berlaku untuk Scan Resi Packer (Webcam) dan Fake Video Packing; Scan Retur
(Webcam) tidak diubah. Semua di `assets/js/packer_video.js`.

| Keadaan | Perlakuan |
|---|---|
| Tidak ada frame baru >= 3 dtk saat tidak packing | `statusKamera()` = `beku`, server menolak scan pertama; >= 5 dtk kamera dibuka ulang (`kamera_beku_diam`) |
| Merekam, tidak ada potongan berisi >= 6 dtk | Spanduk merah + bunyi, kamera dibuka ulang sebagai bagian baru (`kamera_beku`, lalu `kamera_pulih`) |
| Scan kedua / Submit saat belum ada data atau sedang beku | Ditahan di browser (`scan_ditahan`) |
| 2 kali dibuka ulang tetap beku | Tombol **Lanjut tanpa video** (`lanjut_tanpa_video`) |

- Penghitung frame hanya dipakai saat tab dan panel kamera tampil; saat dilipat hanya data potongan yang dinilai.
- Batal Scan membuang semua bagian rekaman siklus itu.
- Popup kabar video kini menempel di `<body>`, tidak hilang saat resi berikutnya discan.
- Setelan: `BATAS_TANPA_DATA_MS`, `BATAS_TANPA_FRAME_MS`, `MAKS_PULIH`.
- Penahanan hanya di browser; penolakan scan kedua di server belum ada (Tahap 2).
- Diuji dengan kamera tiruan (canvas yang dihentikan), belum dengan webcam yang benar-benar beku.

## 4. Spesifikasi teknis rekaman

| Setelan | Nilai | Keterangan |
|---|---|---|
| Resolusi | 1920×1080 (1080p), dipaksa lewat constraint `min`+`ideal` | Jatuh ke mode terbaik webcam (ditandai oranye di panel) kalau webcam tidak sanggup 1080p |
| Profil per PC | Peta `PROFIL_KOMPUTER` di `packer_video.js` (kunci = `nama_pk`, diteruskan `main.php` lewat `window.PACKER_VIDEO_KOMPUTER`) **kosong sejak 28 Okt 2026**: semua PC berwebcam memakai 1080p 16 fps 8 Mbps. Isi hanya untuk PC yang perlu setelan khusus | Uji penyimpanan 28 Okt 2026 (F19-04/11/13/16/05) selesai; hasil dibaca dari berkas (ffprobe), bukan dari fps yang diminta |
| Frame rate | 16 fps untuk SEMUA PC (9 Des 2026; sebelumnya 18 fps sejak 8 Des 2026, 20 fps sejak 28 Okt 2026, 24 fps `exact`, 27 Okt 30 fps `exact`, sebelum itu 24 fps `ideal`, sebelum 12 Okt 15 fps). Dikunci lewat `frameRate: {ideal, max}` | `max` membatasi walau kamera aslinya 30 fps. Panel menampilkan fps terukur dari frame yang benar-benar tiba |
| Codec | Dipilih per PC: yang punya encoder GPU dulu (VP9 → H.264 → VP8); tanpa GPU: H.264 → VP8 → VP9 | Lihat §4.1. Tercatat di `tblvideopacking.mime_type` (`video/webm;codecs=…`) |
| Bitrate | VP9 8 Mbps / H.264 8 Mbps / VP8 8 Mbps untuk semua PC (sejak 28 Okt 2026; sebelumnya 16 / 20 / 20, sebelum 27 Okt 12,8 / 16 / 16, sebelum 12 Okt 8 / 10 / 10) | Terukur di 1080p 20 fps: ±0,5 MB/s (F19-04, ±16 fps) sampai ±0,65 MB/s (F19-11, ±20 fps), ±1,8–2,3 GB per jam rekam |
| Ekor setelah scan kedua | Adaptif (sejak 27 Okt 2026; sebelumnya 3 detik tetap): minimal 5 detik **dan** 60 frame dari kamera, lalu 2 detik kuras encoder, maksimal 15 detik | `recorder.stop()` membuang frame yang masih antre di encoder; di PC ber-fps rendah 3 detik tetap tidak cukup untuk memunculkan scan kedua |
| Audio | **Tidak ada** | Sejak awal tidak pernah ada track audio — bukti packing cukup gambarnya |
| Potongan unggah | Tiap 2 detik | Supaya muat batas upload PHP dan bagian yang sudah naik tetap aman kalau tab ditutup mendadak |

### 4.1 Kenapa codec dipilih per PC (temuan 2 Okt 2026)

Data produksi PC F19-11 sejak rilis 1080p VP9 (21 Sep) menunjukkan rekaman
**tidak utuh sampai akhir**:

| Periode | Setelan | Rata-rata detik hilang per video |
|---|---|---|
| 16–19 Sep | 720p VP8 1,2 Mbps | 0,1–0,3 |
| 21–28 Sep | 1080p VP9 2 Mbps | 1,7–1,8 |
| 1–2 Okt | 1080p dipaksa, VP9 8 Mbps | 2,3–2,6 (maks. ±9) |

"Detik hilang" = (jam scan kedua − jam potongan pertama diterima + 2 detik)
− durasi berkas menurut ffprobe. Frame rate efektif berkasnya hanya 4–8 fps
dari 15 yang diminta, dengan pola khas encoder kewalahan: ±8 frame pertama
rapat (15 fps), sesudahnya renggang 0,25–1 detik. VP9 1080p yang di-encode
CPU tidak sanggup real-time; frame yang masih antre dibuang saat
`recorder.stop()`.

Supaya 1080p tetap dipertahankan, `pilihCodecTerbaik()` di
`packer_video.js` menanyakan encoder GPU lewat WebCodecs
(`VideoEncoder.isConfigSupported` dengan `hardwareAcceleration:
'prefer-hardware'`). **Bukan** `MediaCapabilities.encodingInfo({type:
'record'})` — Chrome 152 sudah menolak type itu. Panel kamera menampilkan
hasilnya, mis. `Resolusi: 1920×1080 @ 15 fps · H.264 (GPU)`. Hanya `VP9 (CPU)`
yang ditandai oranye: uji 2 Okt 2026 di Chromium 152 (kamera canvas 1080p @
15 fps, CPU yang sama) memberi H.264 ±14–15 fps, VP8 ±14–15 fps, VP9 ±1 fps —
dan rekaman VP9 itu tetap kehilangan ±2 detik ujungnya walau sudah diberi
ekor. Jadi pemilihan codec adalah perbaikan utamanya; ekor hanya pengaman.

Rekaman H.264 berkontainer Matroska (tetap bernama `.webm`). Sisi server
membaca codec dari berkasnya (`Video_ffmpeg::codec_video()`): remux memakai
`-f matroska` untuk H.264 (`-f webm` ditolak ffmpeg), dan MP4 untuk CS cukup
disalin tanpa encode ulang (hitungan detik, kualitas asli). Chrome memutar
berkas ini lewat halaman CS seperti WebM biasa.

**Cara memastikan di lapangan:** fps efektif berkas =
`jumlah frame ÷ durasi` dari ffprobe
(`ffprobe -v error -select_streams v:0 -count_packets -show_entries
stream=nb_read_packets -of csv=p=0 <berkas>` dibagi `format=duration`).
Target ≥ 21 fps (dulu ≥ 13 fps saat masih 15 fps; uji codec di atas
dilakukan pada 15 fps dan belum diulang di 24 fps). Kalau PC tanpa GPU masih jauh di bawah itu, tukar urutan
`URUTAN_CPU` atau turunkan resolusi khusus PC tersebut.

Sumber: [assets/js/packer_video.js](../assets/js/packer_video.js). Riwayat
perubahan setelan bitrate/resolusi ada di
[docs/PANDUAN_PULL_PRODUKSI.md](PANDUAN_PULL_PRODUKSI.md) bagian **E** (rilis
1080p+VP9 pertama) dan **N** (kenaikan bitrate untuk kualitas maksimal).

## 5. Sisi CS — mencari dan menonton rekaman

### 5.1 Menu

**TIM CS → Video Packing** (`cs/video-packing`). Scan atau ketik nomor resi,
tekan Enter — daftar video untuk resi itu langsung tampil
([application/views/cs/video_packing.php](../application/views/cs/video_packing.php),
endpoint `Cs::get_video_packing()`).

- Resi dari arsip lama otomatis ditarik balik ke prod dulu lewat
  `pastikan_resi_live()` sebelum dicari — CS tidak perlu tahu resinya lama
  atau baru.
- Kalau satu resi punya lebih dari satu rekaman (karena rekaman sempat
  terputus — lihat §3.1), semuanya ditampilkan berurutan menurut nomor
  bagian, bukan terbaru dulu.
- Baris yang berkasnya hilang dari disk (mis. dihapus manual saat
  bersih-bersih) tidak ditampilkan, supaya player tidak gagal diam-diam.

### 5.2 Memutar video (WebM)

Video diputar langsung di halaman lewat `Cs::putar_video_packing()`, yang
mengalirkan isi berkas dari folder penyimpanan (di luar document root — lihat
§6) dengan dukungan `Range` request supaya bisa melompat ke tengah video
tanpa menunggu seluruh berkas terunduh. Login diperiksa `MY_Controller`,
jadi video hanya bisa diputar pengguna yang sudah masuk — tidak bisa diakses
langsung lewat URL tanpa login.

### 5.3 Menyiapkan MP4 untuk dikirim ke pelanggan

WebM tidak bisa diputar di iPhone dan tidak diterima WhatsApp sebagai video.
Tombol **Siapkan MP4** di halaman CS memicu konversi H.264 (~15 detik per
menit video):

1. CS tekan **Siapkan MP4** → permintaan masuk antrian (`mp4_status =
   ANTRI`), worker langsung dipicu di latar belakang supaya tidak menunggu
   putaran cron berikutnya (`Cs::minta_video_mp4()`).
2. Halaman CS memantau statusnya otomatis tiap beberapa detik
   (`get_video_packing`) sampai `mp4_status = SIAP`.
3. Tombol **Unduh MP4** muncul begitu siap (`Cs::unduh_video_mp4()`) — selalu
   diunduh sebagai attachment, karena tujuannya memang dikirim ke pelanggan.

MP4 hanya bisa disiapkan untuk rekaman yang sudah selesai (`SELESAI` /
`TERPUTUS`) — rekaman yang masih `MEREKAM` ditolak dengan pesan jelas.
Kalau proses konversi menunggu lebih dari 60 menit (cron mati / ffmpeg tidak
terpasang), ditandai "terlalu lama" ke CS.

## 6. Penyimpanan & siklus hidup berkas

- **Lokasi**: `C:/video-packing/` (bisa diubah lewat `video_packing_dir` di
  `secrets.php`, dipakai supaya folder dev dan produksi di PC yang sama tidak
  saling menimpa) — **sengaja di luar document root** supaya berkas besarnya
  tidak ikut ter-backup bersama kode dan tidak bisa diunduh langsung lewat
  URL tanpa login.
- **Nama berkas**: nomor resi apa adanya (karakter di luar huruf/angka/titik/
  strip/garis-bawah diganti `_`), bukan kode sesi acak — supaya CS/IT bisa
  menelusuri folder manual kalau perlu. Bagian 2+ (akibat rekaman terputus)
  mendapat akhiran `-2`, `-3`, dst.
- **Finalisasi otomatis** (`Cron::finalisasi_video`, task scheduler tiap
  menit): WebM mentah dari `MediaRecorder` tidak punya durasi/cues, jadi
  tombol seek di player bisa gagal untuk rekaman panjang. Cron me-remux
  kontainernya (`-c copy`, tanpa encode ulang) begitu status rekaman
  `SELESAI`/`TERPUTUS`.
- **Retensi**: dokumen ini tidak menetapkan kebijakan hapus otomatis —
  lihat `docs/PANDUAN_PULL_PRODUKSI.md` §N.1 soal kapasitas disk dan
  kebutuhan menyepakati kebijakan retensi manual (`C:\video-packing\` satu
  drive dengan MariaDB di produksi).
- **Pembatalan** (`Packer::batalkan_video_packing`): menghapus berkas dari
  disk dan menandai baris `DIBATALKAN` — bukan soft-delete biasa, berkasnya
  benar-benar hilang karena memang tidak merekam packing yang jadi (lihat
  §3, tombol Batal Scan).

## Penyimpanan dua tingkat: SSD dulu, HDD malam hari

Latar: 7 Des 2026 HDD D: (SMR) sibuk 100% saat banyak PC merekam, potongan antre sampai 20 detik dan
sebagian gagal tersimpan.

- `video_packing_dir_cepat` (secrets.php, mis. `C:/video-packing-cepat/`): rekaman baru, spool potongan,
  dan MP4 ditulis di sini. `video_packing_dir` tetap tempat akhir. Kunci kosong = perilaku lama.
- Kolom `tblvideopacking.path_simpan` (lokasi berkas WebM sekarang) dan `dipindah_at`, di prod **dan** arsip
  (migrasi bootstrap `2026-12-08.1`). `NULL` = rekaman lama sebelum fitur ini, berada di folder utama.
  Pembaca memakai `path_simpan`, lalu mencari di folder cepat dan folder utama bila tidak ketemu.
- `video_packing_sisa_min_gb` (bawaan 100): kalau sisa drive cepat di bawah ini, rekaman baru langsung ke
  folder utama. Drive C: dipakai bersama MariaDB. Dengan sisa 351 GB muat sekitar 3 hari rekaman.
- `Cron::pindah_video` (task "IRESIS - Pindah video ke HDD", 03.15; hanya jalan 03.00-07.00, tidak mulai
  menyalin setelah 06.45). Per kelompok 16 GB:
  1. SALIN sambil menghitung SHA-1 sumber;
  2. CEK baca ulang salinan di HDD, ukuran dan SHA-1 harus sama;
  3. DATABASE perbarui `path_simpan` (prod dan arsip);
  4. HAPUS sumber di SSD.
  Gagal di tahap mana pun, sumber di SSD tetap ada dan dicoba lagi besok. Sesudahnya cross check: setiap
  rekaman yang tercatat di SSD harus punya berkas; spool lama dibersihkan.
- Yang diperiksa ffprobe hanya keterbacaan video di SSD; video yang tidak terbaca tetap dipindah apa adanya
  dan dicatat `PERINGATAN`. MP4 ikut dipindah tetapi lokasinya tidak dicatat di database.
- Uji: `php tests/uji_video_cepat.php`.

### Melacak masalah

`logs\pindah_video\pindah_YYYY-MM-DD.csv` (satu baris per berkas per tahap: waktu, putaran, tahap, hasil,
berkas, id, resi, ukuran, SHA-1, detik, keterangan). Ringkasan: `logs\cron_pindah_video.log`.

| hasil | arti | tindakan |
|---|---|---|
| `GAGAL` tahap SALIN | penyalinan terputus; keterangan memuat pesan Windows dan sisa HDD | cek ruang/kabel/HDD D: |
| `GAGAL` tahap CEK | isi salinan tidak sama dengan sumber | periksa kesehatan HDD D: |
| `GAGAL` tahap DATABASE | path tidak tercatat; keterangan memuat kode error | cek MariaDB |
| `GAGAL` tahap HAPUS | berkas SSD masih dibuka program lain | biasanya beres besok |
| `KONFLIK` | di D: sudah ada berkas bernama sama dengan isi berbeda | bandingkan manual, tidak ditimpa |
| `HILANG` | tercatat di SSD tapi tidak ada di mana pun | telusuri resinya |
| `DITUNDA` / `DILEWATI` | jam habis / berkas masih dipakai | diteruskan besok |
| `TERHENTI` | proses mati di tengah | baca pesan error di baris itu |

Baris `AKHIR` berisi total; `ditemukan` = `dipindah` + `dilewati` + `gagal` + `konflik` + `sisa`.

**Pasang** (di luar jam packing):
1. Merge ke `master` / tarik ke folder produksi.
2. Tambahkan `'video_packing_dir_cepat' => 'C:/video-packing-cepat/',` di `secrets.php`.
3. `powershell -ExecutionPolicy Bypass -File scripts\daftar_task_pindah_video.ps1`
4. Buka aplikasi sekali (menjalankan migrasi kolom).
5. Rekam satu resi uji: berkasnya harus muncul di folder cepat, `path_simpan` terisi, dan bisa diputar CS.
6. Esok pagi setelah 07.00 baca baris `AKHIR` di log dan putar lagi resi uji (sekarang dari D:).

**Mematikan**: jangan langsung menghapus kunci `video_packing_dir_cepat` -- video yang masih di C: jadi tidak
terbaca. Isi `video_packing_sisa_min_gb` dengan angka sangat besar (rekaman baru ke D:), jalankan
`php index.php cron pindah_video paksa` sampai folder cepat kosong, baru hapus kuncinya (atau kembalikan kode).

## 7. Riwayat perubahan setelan kualitas

| Tanggal | Resolusi | Codec/Bitrate | Catatan |
|---|---|---|---|
| 15 Sep 2026 | 1280×720 | VP8 1,2 Mbps | Setelan awal, diturunkan dari 1080p karena kapasitas disk |
| 19 Sep 2026 | 1920×1080 (`ideal` saja) | VP9 2,0 Mbps / VP8 2,7 Mbps | Rilis 1080p+VP9 pertama |
| 1 Okt 2026 | 1920×1080 (`min`+`ideal`, dipaksa) | VP9 8,0 Mbps / VP8 10,0 Mbps | Kualitas diutamakan di atas ukuran berkas atas permintaan user |
| 2 Okt 2026 | 1920×1080 (tetap) | Encoder GPU didahulukan (VP9/H.264/VP8), H.264 10,0 Mbps; ekor 3 detik | Ujung rekaman terpotong karena encoder CPU tidak sanggup 1080p VP9 (§4.1) |
| 28 Okt 2026 | 1920×1080, 20 fps | VP9 / VP8 / H.264 8 Mbps untuk semua PC | Hasil uji penyimpanan: ±0,5–0,65 MB/s per video (±1,8–2,3 GB/jam); bitrate lama 16–20 Mbps ±2,5× lebih besar |
| 8 Des 2026 | 1920×1080, 18 fps | Tetap 8 Mbps | Frame rate diturunkan atas permintaan user |
| 9 Des 2026 | 1920×1080, 16 fps | Tetap 8 Mbps | Frame rate diturunkan atas permintaan user |

Detail lengkap tiap rilis (termasuk estimasi kapasitas disk) ada di
`docs/PANDUAN_PULL_PRODUKSI.md` bagian **B.6**, **E**, dan **N**.

## 8. Rujukan kode

| Area | File |
|---|---|
| Perekam sisi browser (kamera, `MediaRecorder`, unggah bertahap) | [assets/js/packer_video.js](../assets/js/packer_video.js) |
| View menu packer | [application/views/packer/scan_packer_webcam.php](../application/views/packer/scan_packer_webcam.php) |
| Controller packer (double-scan, batal, batas durasi) | [application/controllers/Packer.php](../application/controllers/Packer.php) |
| Unggah potongan, izin, catat kejadian (ringan) | [application/controllers/Video_unggah.php](../application/controllers/Video_unggah.php) |
| Model metadata rekaman | [application/models/Video_packing_fcd.php](../application/models/Video_packing_fcd.php) |
| Pembungkus ffmpeg (remux + konversi MP4) | [application/libraries/Video_ffmpeg.php](../application/libraries/Video_ffmpeg.php) |
| Controller CS (cari, putar, minta MP4, unduh) | [application/controllers/Cs.php](../application/controllers/Cs.php) |
| View menu CS | [application/views/cs/video_packing.php](../application/views/cs/video_packing.php) |
| Cron finalisasi (remux + antrian MP4) | [application/controllers/Cron.php](../application/controllers/Cron.php) |
| Migrasi tabel `tblvideopacking` + menu | `MY_Controller::run_video_packing_migration()` di [application/core/MY_Controller.php](../application/core/MY_Controller.php) |
- **Penjaga pindah menu (Tahap 3 analisis terputus, 16 Des 2026)**: `packer_video.js` menahan klik menu sidebar (`a.link`) ke menu LAIN selama rekaman berjalan dan menanyakan packer (confirm); pilihannya masuk `kejadian_video.log` sebagai `pindah_menu_sengaja` / `pindah_menu_dibatalkan`. Kejadian `pindah_menu` (rekaman dihentikan karena root halaman hilang) kini mencatat `keadaan=` (`muat` = spinner plugins.js, `galat` = panel gagal-muat, `menu_lain`) dan `menu=`; untuk `muat`/`galat` ambangnya 3 menit (`AMBANG_MUAT_LAMA_HALAMAN`), hanya `menu_lain` yang tetap 24 detik, supaya server yang tersendat tidak memutus rekaman beberapa PC sekaligus (pola 15 Des 2026 18:35). Berlaku di PC packer setelah F5.
- **Penutup rekaman macet lebih cepat (Tahap 4 analisis terputus, 16 Des 2026)**: `Cron::tutup_video_menggantung` kini juga memanggil `Video_packing_fcd::tutup_macet_tanpa_tanda_hidup()`: rekaman packing (bukan retur) berstatus MEREKAM yang umurnya > 10 menit DAN tanda hidupnya (mtime berkas video atau `status.json` spool, ditulis tiap potongan masuk) lebih tua dari 10 menit ditandai TERPUTUS (log `terputus_cron_tanpa_potongan`). Argumen CLI kedua = menit idle (`cron tutup_video_menggantung 120 10`), minimum 5 menit. Penutup umur 120 menit tetap ada sebagai jaring terakhir. Karena penutupan kini bisa mendahului PC yang hanya lambat/terputus sebentar, `Video_unggah::upload_video_packing` membuka kembali sesi TERPUTUS (menjadi MEREKAM, log `rekaman_dibuka_kembali`) bila potongan susulan tiba sebelum difinalisasi; setelah `finalisasi` bukan BELUM potongan ditolak (`potongan_ditolak_tertutup`) supaya berkas hasil remux tidak disambung lagi. `klaim_finalisasi()` hanya mengklaim baris berstatus SELESAI/TERPUTUS, sehingga sesi yang baru dibuka kembali tidak difinalisasi. Selang task Windows menentukan ketepatan: penutupan terjadi 10 menit + sisa selang task setelah potongan terakhir.
- **Konfirmasi tutup tab (17 Des 2026)**: selama rekaman berjalan, `beforeunload` meminta konfirmasi browser; rekaman baru dihentikan dan dicatat `tab_ditutup` di `pagehide`, jadi packer yang memilih tetap di halaman tidak kehilangan rekaman. Berlaku di PC packer setelah muat ulang JS.
- **Log penutup kosong & penjaga logout (18 Des 2026)**: `packer_video.js` mencatat `penutup_kosong` bila potongan penutup berukuran 0 byte (belum dikirim ke server; baru pembuktian dugaan). Klik "Ya, keluar" saat merekam diminta konfirmasi (`logout_dibatalkan` / `logout_saat_merekam`), lalu logout ditunda 1,5 detik supaya potongan penutup sempat naik.
- **Diagnosis otomatis video terputus (18 Des 2026)**: setiap penandaan TERPUTUS menulis `diagnosis=<kode>` dan `bukti=` (status spool b/a/menunggu, boot MariaDB, rekaman ulang resi) di `kejadian_video.log`. Kode, penjelasan, solusi, dan status dikelola di `Video_packing_fcd::katalog_diagnosis()`; aturan penentuannya di `diagnosa_terputus()` (urutan: batas umur > logout > tab ditutup > pindah menu > kamera mati > server restart > potongan hilang di spool > unggah lambat > penutup kosong > retur > tanpa penutup). Tampil di Penyimpanan Video bagian "Penyebab & solusi video terputus". Klien juga mengirim potongan penutup 0 byte (bila sebelumnya sudah ada potongan berisi) supaya server tahu rekaman selesai.
- **Peringatan "Video Tidak Terekam" (21 Des 2026)**: bila rekaman berhenti setelah >=5 detik tanpa satu potongan pun (kamera beku/tanpa gambar; log `penutup_kosong seq=0` + `video_tidak_terekam`), packer langsung mendapat popup merah dan status "VIDEO TIDAK TEREKAM" supaya resi di-scan ulang. Latar: 20 Des 2026 GB-13 memacking ~190 resi tanpa video (`kamera_beku_tanpa_frame` di `lag_rekaman.log`), tanpa ada yang tahu. Berlaku di Scan Packer Webcam, Fake Video Packing, dan Scan Retur Webcam.
- **Laporan "Tanpa video" (21 Des 2026)**: Monitoring > Penyimpanan Video menghitung per hari dan per PC resi yang dipacking tanpa satu pun potongan video (log `video_tidak_terekam`, atau `penutup_kosong seq=0` >= 5 dtk untuk log sebelum peringatan ada), lengkap dengan daftar 30 terbaru dan solusi (cek kabel/kamera). Kolom baru di tabel 14 hari, berlatar merah bila ada.
