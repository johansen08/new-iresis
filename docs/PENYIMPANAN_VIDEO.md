# Penyimpanan Video (Tim Monitoring)

Menu `monitoring/penyimpanan-video` memantau HDD backup tempat rekaman video packing disimpan (`video_packing_dir` di `secrets.php`, saat ini `D:/video-packing/`).

- **Rekap per tanggal**: dari `tblvideopacking` (status selain `DIBATALKAN`), dikelompokkan `DATE(mulai_at)`: total video, `ukuran_byte` (WebM), `mp4_ukuran_byte`, total, rata-rata per video, kumulatif. Hanya video yang berkasnya MASIH ADA yang dihitung (lihat "Hanya berkas yang ada" di bawah).
- **Kartu atas** (urut kepentingan): perkiraan penuh, sisa ruang drive (`disk_free_space`/`disk_total_space`), dan video tersimpan.
- **Estimasi penuh**: sisa ruang ÷ rata-rata byte/hari dari 14 hari terakhir (hari ini tidak ikut, belum selesai; hari tanpa rekaman ikut dihitung). Merah "Kritis" ≤ 30 hari, kuning "Waspada" ≤ 90 hari, selebihnya "Aman" (hanya di kartu, tanpa banner). Ambang ada di konstanta `Penyimpanan_video_fcd`.
- Drive tidak terbaca (HDD belum terpasang) → alert merah.
- **Wajib hapus video lama**: sisa ruang drive ≤ 200 GB (`Penyimpanan_video_fcd::BATAS_WAJIB_HAPUS_BYTE`, satuan Windows) → blok merah pekat di paling atas halaman dan kartu Space tersisa jadi merah. Terpisah dari alert estimasi; hilang sendiri begitu sisa ruang kembali di atas batas (Recycle Bin harus dikosongkan). Penghapusan dilakukan manual di drive; menu ini tidak menghapus apa pun. Berkas yang dibuang manual tetap terhitung di rekap sampai barisnya ditandai `berkas_dihapus` (lihat di bawah).
- Hanya webmaster (role 1): menu disembunyikan dari sidebar role lain (`MY_Controller::ambil_menu_tree`) dan `Monitoring::penyimpanan_video[_data]` menolak role selain 1. Tampilan mengikuti Retur → Daftar Retur Penjualan.
- File: `Monitoring::penyimpanan_video[_data]`, `models/Penyimpanan_video_fcd.php`, `views/monitoring/penyimpanan_video.php`.
- **Rekaman macet**: status `MEREKAM` lebih dari 120 menit (`Penyimpanan_video_fcd::MACET_MENIT`, sejajar ambang `Cron::tutup_video_menggantung`) = sesi tidak pernah ditutup. Muncul di kotak peringatan (jumlah + ukuran) dan kolom **Macet** di tab Per hari (kolom disembunyikan bila tidak ada). Ukurannya ikut dihitung di rata-rata pertumbuhan, jadi bisa mempercepat estimasi penuh.
- **Penutup rekaman macet**: task Windows `IRESIS - Tutup video menggantung` (tiap 15 menit, `scripts/daftar_task_tutup_video.ps1` → `scripts/tutup_video_menggantung_senyap.vbs` → `Cron::tutup_video_menggantung`, log `logs/cron_tutup_video_menggantung.log`) mengubah label MEREKAM > 120 menit menjadi TERPUTUS; berkas tidak disentuh. Run pertama 24 Nov 2026 menandai 114 rekaman (94,1 GB); backup tabel sebelum itu: `tblvideopacking_bak_20261124`. Setelah TERPUTUS, cron finalisasi video me-remux berkasnya.
- **Penyebab rekaman macet (diperiksa 24 Nov 2026)**: `mulai()` di `packer_video.js` async (buka kamera + pilih codec). Dua pemanggilan beruntun untuk resi yang sama membuat DUA MediaRecorder; yang pertama kehilangan referensi (yatim) dan tidak pernah dihentikan timer 90 menit maupun scan kedua. Buktinya: pada semua resi macet ada dua sesi dengan `mulai_at` sama detik (bagian 2 macet, bagian 3 normal). Perbaikan: penjaga start ganda (`tokenMulai`/`resiMenyiapkan`), recorder lama dihentikan sebelum ditimpa, timer 90 menit menghentikan recorder miliknya sendiri, dan server (`Packer::MAKS_UMUR_SESI_DTK` = 105 menit) menolak potongan dari sesi yang lebih tua serta menandainya TERPUTUS. JS baru terpakai di PC packer setelah halaman dimuat ulang (F5).
- **Berkas dibuang manual** (`tblvideopacking.berkas_dihapus`, `berkas_dihapus_at`; migrasi di `run_video_packing_migration`): baris tetap ada sebagai jejak, tetapi tidak ikut hitungan menu ini, daftar video CS (`get_by_resi`), detail resi, dan antrean finalisasi. Dipakai pertama kali 24 Nov 2026 untuk `SPXID06439377324B-2` (29,4 GB, recorder yatim) dan `-3`; berkasnya di Recycle Bin drive D. Cara membatalkan: kembalikan berkas dari Recycle Bin lalu set `berkas_dihapus = 0` pada barisnya. Backup sebelum perubahan: `tblvideopacking_bak_20261124b`.
- **Satuan**: tampilan memakai konvensi Windows Explorer (1 TB = 1024 GB, tiga angka bermakna, dipotong). Drive D: 4.000.768.323.584 B tampil "3,63 TB" (sama dengan properti drive), bukan "4 TB". Angka byte di database/server tidak berubah.
- **Kolom tabel Per hari**: Tanggal, Video, Ukuran (WebM + MP4), Rata-rata (ukuran per video), Kumulatif, Macet.

- **Laporan video terputus (Tahap 2, 16 Des 2026)**: tab **Video bermasalah**, 14 hari terakhir, dari `Audit_video_fcd::laporan_terputus()` (masuk `snapshot()['terputus']`, baca-saja, hanya jenis NORMAL). Per tanggal: rekaman (SELESAI+TERPUTUS), terputus, %, PC terbanyak, jejak penyebab; baris kuning "lonjakan" bila >= 3 video dan >= 0,2% (`LONJAKAN_MIN/LONJAKAN_PCT`). Di bawahnya PC terbanyak, 3 jam tersibuk, dan "kejadian serempak" (>= 3 PC berbeda berhenti pada menit yang sama dari `kejadian_video.log`, tanda gangguan bersama). Jejak penyebab dibaca dari baris `terputus_*` yang ditulis `Video_packing_fcd::catat_terputus()` (Tahap 1), jadi kosong untuk tanggal sebelum 16 Des 2026; `tidak_ada_jejak` = PC/jaringan mati tanpa sempat melapor.
- **Dihentikan dini**: rekaman yang dihentikan sebelum scan kedua (`pindah_menu_sengaja`, `pindah_menu`, `tab_ditutup`, `mati_tak_terduga` di `kejadian_video.log`) tetapi statusnya bukan TERPUTUS (biasanya SELESAI). Kolom per tanggal + daftar 30 terbaru di blok laporan terputus; satu per resi per tanggal. Hanya dari log (tanpa kolom database), jadi terbatas pada ujung log yang dibaca (`BACA_LOG_BYTE`) dan belum ditandai di daftar video CS.

- **Hanya berkas yang ada (18 Des 2026)**: rekap (kartu, kolom tabel, per jenis) hanya menghitung baris yang berkasnya benar-benar ada di folder video (cepat C: + utama D:, plus `mp4/`, dan profil retur). Keberadaan dicek dengan satu `scandir` per folder (±0,2 dtk per 190 ribu berkas; mengukur ukuran tiap berkas ke disk ±35 dtk, jadi ukuran tetap dari database). Baris yang berkasnya sudah dibuang manual tanpa ditandai `berkas_dihapus` tidak dihitung dan dilaporkan di kartu ("N catatan berkasnya sudah tidak ada"; 18 Des: 2.947 baris, 4,2 GB). Bila folder utama tidak terbaca (HDD belum terpasang), angka kembali memakai database dan kartu memberi tahu. Hasil rekap di-cache 90 dtk (`application/cache/penyimpanan_video_rekap.json`); membuka menu dari cache ±0,6 dtk, tombol Muat ulang selalu menghitung ulang (±1,5-2 dtk).

## Susunan halaman & kriteria UI/UX (31 Des 2026)

**Masalah tampilan lama** (diukur di 1366×768): tinggi 3.250 px, 7 tabel tampil sekaligus (101 baris, ±1.150 kata), kartu ringkasan dan tabel utama baru muncul di y≈2.670 px (hierarki terbalik), daftar 30 baris tanpa cari/paging, istilah teknis (`spool_b:17`) terbuka di tabel.

**Susunan sekarang**: judul + Muat ulang → banner (hanya bila perlu tindakan) → 3 kartu → kotak peringatan lipat (terbuka otomatis bila ada bahaya) → tab:

| Tab | Isi |
|---|---|
| Per hari | tabel penyimpanan harian (cari, urut, 10 baris) |
| Video bermasalah | sub-tampilan: Ringkasan 14 hari · Tanpa video · Dihentikan dini · Terputus & solusi |
| Jenis & folder | rekap per jenis, folder, pemakaian drive, catatan berkas hilang |

Prinsip yang dipakai: *overview first, details on demand* (Shneiderman); tampilan minimalis, status sistem terlihat, dan bahasa pengguna (Nielsen); hukum Hick/pemecahan informasi (satu tabel per tampilan); status ditulis dengan kata, bukan warna saja; pola tab WAI-ARIA.

**Kriteria lulus** (uji ulang bila halaman ini diubah):

1. 1366×768 tanpa gulir: status, kartu, tab, dan ≥ 5 baris tabel utama terlihat (data normal; saat blok "wajib hapus" + banyak peringatan tampil, baris yang terlihat lebih sedikit).
2. Maksimal 1 tabel terlihat, ≤ 10 baris per halaman, ≤ 7 kolom; angka rata kanan.
3. Tinggi halaman awal ≤ 1.100 px dan ≤ 300 kata.
4. Tanpa gulir mendatar halaman di 1366/1024/768/375 px (di ponsel hanya tabel yang bergulir, kolom pertama menempel).
5. Tab bisa dipakai keyboard (panah, Home, End) dengan fokus terlihat; tab aktif bertahan saat Muat ulang. `theme-fresh.css` memakai `html * { outline:none !important }`, jadi gaya fokus wajib `!important`.
6. Kontras teks ≥ 4,5:1; target klik ≥ 32 px.
7. Variasi aman / wajib hapus / drive tak terbaca / kosong / gagal muat tampil benar tanpa error konsol.

## Hapus video lama (`scripts/hapus_video_lama.php`, 31 Des 2026)

Dipakai saat drive hampir penuh. **Penghapusan permanen** (tidak lewat Recycle Bin). Bawaannya simulasi; database hanya dibaca.

```powershell
C:/xampp/php/php.exe scripts/hapus_video_lama.php --sampai=2026-11-25
```

1. Simulasi mencetak jumlah, ukuran, dan menulis daftar ke `logs/hapus_video_<waktu>_simulasi.csv`. Periksa dulu.
2. Opsional, salin ke HDD eksternal (tidak menghapus): tambahkan `--salin=E:/cadangan-video`.
3. Hapus: tambahkan `--hapus --yakin=<jumlah berkas dari simulasi>`. Angka yang tidak cocok ditolak.

Selalu dipertahankan: resi yang ada di `tblresiretur` (prod + arsip) atau `tblresi_kurangan`, video 30 hari terakhir, folder `_spool` dan `video-retur`. Tanggal berkas memakai waktu ubah berkas. Bila daftar retur gagal dibaca, skrip berhenti. Database tidak diubah: menu ini dan halaman CS sudah melewati video yang berkasnya tidak ada.

Rutin mingguan (±70 GB/hari, drive 3,63 TB): hapus video berumur lebih dari 36 hari, `--sampai=<hari ini − 36>`.
