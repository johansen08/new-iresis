# Optimasi Packer Webcam — Tahap 5 (penerimaan, pemantauan, dan kriteria mundur)

Disusun 10 Desember 2026. Induk: `docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md` §5 Tahap 5 dan §7.
Ini **prosedur**; belum ada yang dijalankan di luar yang tertulis "sudah" di §3.

## 1. Kondisi nyata: rencana kanari lama sudah terlampaui

Rancangan awal membayangkan rilis bertahap 2 → 6 → semua PC. Kenyataannya:

| Tahap | Merge ke `master` | Cara sampai ke PC packer |
|---|---|---|
| 0 pencatat waktu + alat uji | `467dfa9` | server, langsung |
| 1 `Video_unggah`, update baris tiap 10 potongan, izin adaptif | `d81fb42` | **server langsung untuk semua PC**; JS baru (izin adaptif) setelah F5 |
| 2 penyangga disk, antrean byte, AIMD, muat ulang versi | `b612003` | JS setelah F5; sesudahnya PC memuat ulang sendiri saat idle bila ada versi baru |
| 4 audit harian + peringatan dini | `ed70e38` | server, hanya tampilan webmaster |

Bukti sebagian besar PC packer sudah memakai JS baru: log `kejadian_video.log` hari ini berisi `izin_dimatikan`/`izin_aktif`
dari PC asli (GB-05, GB-08, GB-10). Tidak ada tombol "hanya 2 PC" untuk kode yang sudah live. Maka Tahap 5 menjadi:

1. **Pengesahan**: uji penerimaan yang belum dijalankan (§3).
2. **Pemantauan 5 hari kerja** terhadap baseline (§2, §4).
3. **Kriteria dan prosedur mundur** yang konkret (§5, §6).
4. **Kanari sungguhan hanya untuk perubahan berikutnya** (Tahap 2c potongan 4 dtk): memakai daftar PC di `secrets.php`
   (§7), bukan seluruh PC sekaligus.

## 2. Baseline (sebelum Tahap 1/2 live): audit retroaktif 1–9 Des 2026

Dihitung dengan `cron audit_video <tanggal>` (baca-saja). 9 Des adalah hari terakhir **sebelum** Tahap 1 (merge 10 Des pagi).
"Terpotong" = durasi berkas lebih pendek dari selisih jam scan 2 + 2 dtk lebih dari 3 dtk; "putus" = status `TERPUTUS`.

| Tanggal | Video | Dinilai | Terpotong | % | Putus | % |
|---|---|---|---|---|---|---|
| 1 Des | 5.634 | 5.564 | 7 | 0,13 | 7 | 0,12 |
| 2 Des | 4.995 | 4.556 | 6 | 0,13 | 21 | 0,42 |
| 3 Des | 5.020 | 5.001 | 6 | 0,12 | 3 | 0,06 |
| 4 Des | 4.824 | 4.803 | 10 | 0,21 | 5 | 0,10 |
| 5 Des | 4.464 | 4.434 | 7 | 0,16 | 5 | 0,11 |
| 6 Des | 1.566 | 1.561 | 2 | 0,13 | 1 | 0,06 |
| 7 Des | 7.491 | 6.046 | 4 | 0,07 | 25 | 0,33 |
| 8 Des | 5.532 | 5.445 | 2 | 0,04 | 12 | 0,22 |
| 9 Des | 5.082 | 4.992 | 2 | 0,04 | 11 | 0,22 |
| **Rentang** | | | | **0,04–0,21 (rata-rata ±0,12)** | | **0,06–0,42** |

Sampel disk (40 berkas/hari, 200 untuk 9 Des): 0 hilang, 0 tidak terbaca, 0 durasi beda — semua hari.
Catatan: 7 Des hanya 6.046 dari 7.491 yang dinilai karena sebagian video belum difinalisasi saat insiden HDD penuh;
`selisih_maks` 3.762 dtk (5 Des) dan 2.009 dtk (7 Des) adalah resi yang scan keduanya sangat telat (outlier acuan), bukan video rusak.

Baseline lain (uji lokal, data palsu, sebelum/sesudah Tahap 1): request per video 28 → 14; upload p95 297 → 114 ms (5 PC)
dan 730 → 231 ms (10 PC). Baseline produksi 10 Des 09.18–09.27: scan p95 351 ms, `get_scan_packer_data` p95 53 ms,
unggah p95 522 ms (termasuk waktu terima isi lewat LAN).

## 3. Uji penerimaan (pengesahan)

Status dari dokumen Tahap 0–4. "Belum" dikerjakan **hanya** di luar jam kerja atau di server uji.

| Kode | Skenario | Status | Lulus bila |
|---|---|---|---|
| L1 | Beban 5/10/15/30 PC × 10 menit, kode baru, perbandingan dengan lama | 5 & 10 PC sudah (3 menit, jam kerja); **15 & 30 PC belum** | 0 gagal, SHA-256 identik, p95 unggah ≤ 1,5 dtk, CPU < 90% |
| L2 | Duplikat, urutan terbalik | **sudah** (Tahap 1) | hasil identik |
| L3 | Klien lambat (±1 Mbps) dan klien hilang lalu lanjut | **belum** (`vpc.py --kbps` ada; lanjut-setelah-hilang sudah lewat uji tab mati di browser) | berkas lengkap, tanpa bagian ke-2 |
| L4 | Disk server tersendat (salin besar di folder uji) | **belum** | tanpa status GAGAL, antrean klien pulih |
| L5 | Restart Apache uji saat unggahan | **belum** | klien mengirim ulang, berkas utuh |
| L6 | Scan bersamaan beban unggah | **belum** (uji siang menunjukkan scan p95 ≈ baseline) | p95 scan ≤ 120% baseline (≤ 420 ms) |
| L7 | Sesi > 90 dtk, 1.000 potongan, batal saat potongan di jalan | **belum** (sesi 177 dtk sudah) | perilaku sama seperti sebelum Tahap 1 |
| L8 | Route lama dan baru | **sudah** (URL tidak berubah) | kompatibel |
| B1 | Alur normal di browser | **sudah** | video SELESAI, CS memutar |
| B2 | Scan ganda cepat | **belum** | satu rekaman, tanpa bagian ke-2 |
| B3 | Jaringan putus 30/90/300 dtk lalu pulih | **sebagian** (±160 dtk, 177 dtk video utuh); 300 dtk belum | video utuh |
| B4 | Tab mati lalu dibuka lagi | **sudah** | sisa penyangga terkirim, video utuh |
| B5 | Server 500/timeout/halaman login | **belum** | tidak ada video rusak; pesan jelas |
| B6 | Kamera dicabut | **belum** | `mati_tak_terduga` tercatat, pesan ke packer |
| B7 | Ganti resi di tengah rekaman | **belum** | rekaman lama tertutup rapi |
| B8 | Batal Scan | **belum** | baris DIBATALKAN, berkas terhapus, penyangga bersih |
| B9 | 8–16 tab paralel | **belum** (butuh keputusan Playwright atau cukup beberapa tab manual) | tidak ada potongan hilang |
| B10 | Versi JS lama lalu baru | **sudah** (Tahap 2) | muat ulang hanya saat idle |
| B11 | Tab disembunyikan 10 menit | **belum** | rekaman utuh (throttling timer) |
| CS | CS memutar video hasil (Range/seek) pada video berpenyangga | **belum** | putar dan loncat tanpa error |
| – | `php -l` semua PHP yang berubah, `tests/smoke_scan.php` | `php -l` sudah; smoke_scan **belum** (butuh folder dev) | lulus |

Jadwal usulan: L1 15/30 PC + L4 + L5 + L7 dalam satu malam setelah 22.00 (±90 menit, sesi harus terbuka);
B2/B5–B8/B11/CS dalam satu sesi siang di server uji (±60 menit). Hasil ditulis ke bagian "Hasil" di dokumen ini.

## 4. Pemantauan 5 hari kerja (setelah semua PC memakai JS baru)

Catat tiap hari kerja sekitar 08.00 (audit 07.20 sudah jalan) dan sekali lagi sekitar 16.00:

| Sumber | Yang dibaca |
|---|---|
| Menu Penyimpanan Video → Peringatan dini (webmaster) | semua peringatan bahaya/waspada |
| `logs/audit_video/audit_<kemarin>.json` | % terpotong, % putus, hilang/tak terbaca, per-PC |
| `application/logs/kejadian_video.log` hari ini | hitungan `antrean_penuh`, `potongan_gagal`, `potongan_ditahan`, `penyangga_ditolak`, `mati_tak_terduga` |
| `application/logs/waktu_packer.log` (pencatat waktu, bila masih menyala) | p95 scan, p95 unggah (`tests/optimasi/ringkas_waktu.py`) |

Tabel catatan (diisi harian):

| Tanggal | Video | % terpotong | % putus | hilang/rusak | antrean_penuh | potongan_gagal | ditahan | p95 scan | Catatan |
|---|---|---|---|---|---|---|---|---|---|
| 11 Des | | | | | | | | | |
| 12 Des | | | | | | | | | |
| 13 Des (Sabtu) | | | | | | | | | |
| 15 Des | | | | | | | | | |
| 16 Des | | | | | | | | | |

Pencatat waktu: dinyalakan 10 Des atas persetujuan; matikan setelah hari ke-3 pemantauan (sudah cukup merekam jam sibuk),
sambil menyimpan ringkasannya di dokumen ini. Log-nya tumbuh ±1 MB per jam kerja.

## 5. Kriteria mundur

Dihitung terhadap baseline §2. Evaluasi tiap hari dari audit kemarin dan pemantauan hari ini.

| # | Kondisi | Tindakan |
|---|---|---|
| M1 | Satu berkas uji penerimaan tidak identik/rusak, atau CS gagal memutar video | **Mundur penuh** (§6, level 2–3), tidak menunggu hari berikutnya |
| M2 | % terpotong harian **> 0,40%** (3× rata-rata baseline) dengan ≥ 3 video, atau **> 0,25%** dua hari kerja beruntun | Mundur level 1, lalu selidiki per PC (`terpotong_per_pc`) |
| M3 | % putus harian **> 0,60%** (di atas puncak baseline 0,42%), atau > 1,0% satu hari | Mundur level 1; cek penyebab (jaringan, disk, listrik) dulu |
| M4 | Berkas hilang atau tidak terbaca pada sampel audit > 0 (baseline 0) | Selidiki segera (disk/pemindahan); mundur bila terkait penulisan baris/berkas baru |
| M5 | P95 scan produksi **> 420 ms** (1,2× baseline 351 ms) bertahan ≥ 2 jam kerja, atau p95 unggah > 1,5 dtk bertahan ≥ 2 jam | Mundur level 2–3 bila penyebab ada di kode baru; bila beban/disk, tangani itu |
| M6 | `antrean_penuh` atau `potongan_gagal` ≥ 1 dari ≥ 2 PC berbeda dalam satu hari, atau `penyangga_ditolak` bermunculan | Mundur level 1 (`PENYANGGA_DISK=false` dulu) |
| M7 | Error PHP baru di `error.log`/`application/logs` dari `Video_unggah` atau `Audit_video_fcd` | Perbaiki cepat; mundur level 3 bila mempengaruhi unggahan |
| M8 | Packer melaporkan halaman memuat ulang sendiri saat sedang bekerja (mengganggu) atau kamera hidup-mati | Mundur level 1 (matikan muat ulang otomatis: `JEDA_CEK_VERSI_MS` → nonaktif lewat konstanta) |

Satu kejadian di atas ambang bukan otomatis mundur penuh: pilih level terkecil yang menghilangkan penyebab (§6).

## 6. Prosedur mundur (bertingkat)

**Catatan penting — arah mundur JS.** Tahap 2d membuat PC memuat ulang sendiri bila `js_versi` dari server berbeda. `js_versi`
dikirim oleh `Video_unggah` (Tahap 1/2). Jadi **JANGAN `git revert` merge Tahap 2 untuk menarik JS kembali**: itu menghapus
`js_versi` dari server sekaligus JS yang bisa memuat ulang, sehingga PC tertinggal di JS Tahap 2 sampai F5 manual. Mundur JS
dilakukan **maju** (ubah konstanta, commit baru), yang membuat mtime berubah dan semua PC memuat ulang sendiri saat idle (≤ 25 dtk
sejak tidak merekam).

### Level 1 — matikan fitur lewat konstanta (menit, tanpa menyentuh server)
Di `assets/js/packer_video.js`:
- `PENYANGGA_DISK = false` (kembali ke antrean memori; batas 80 MB),
- `PAKAI_IZIN_ADAPTIF = false` (selalu minta izin seperti dulu),
- muat ulang versi (Tahap 2d): jangan dimatikan kecuali M8 — itu mekanisme penyebar mundur.

```powershell
cd C:\xampp\htdocs\new-iresis
git status --short            # harus bersih
# ... ubah konstanta di assets/js/packer_video.js ...
git add assets/js/packer_video.js
git commit -m "fix(packer): mundur sementara fitur penyangga/izin adaptif (kriteria Mx Tahap 5)"
git push origin master
```
Verifikasi: tag `<script ... ?v=...>` berganti (`?v=<mtime baru>`), `kejadian_video.log` memuat `muat_ulang_versi` dari PC yang idle,
satu rekaman uji tersimpan.

### Level 2 — kembalikan sisi server Tahap 4 (pasif, aman)
`git revert -m 1 ed70e38` — hanya menghapus audit dan panel peringatan; tidak menyentuh jalur packing. Nonaktifkan task
"IRESIS - Audit video harian" bila dikembalikan.

### Level 3 — kembalikan controller unggah Tahap 1 (butuh kehati-hatian)
Hanya bila `Video_unggah` terbukti bermasalah. Urutan wajib karena Tahap 2 mengubah file yang sama:
```powershell
cd C:\xampp\htdocs\new-iresis
git status --short            # bersih
git revert -m 1 b612003 --no-edit      # Tahap 2 dulu (JS lama Tahap 1 kembali)
git revert -m 1 d81fb42 --no-edit      # lalu Tahap 1 (routes + Packer lama kembali)
C:/xampp/php/php.exe -l application/controllers/Packer.php
C:/xampp/php/php.exe -l application/config/routes.php
git push origin master
```
Konsekuensi: `js_versi` hilang dari server, jadi PC yang sudah memuat JS Tahap 2 **tidak** memuat ulang sendiri. Segera F5 terjadwal
di semua PC packer (umumkan; PC yang sedang tidak merekam). Sampai F5, JS Tahap 2 tetap berjalan terhadap server lama dan itu
kompatibel (URL sama), hanya tanpa balasan `js_versi`.
Verifikasi: `POST /packer/izin-unggah-video` dan `/packer/upload-video-packing` menjawab dari `Packer`, satu rekaman uji tersimpan
dan diputar CS, audit hari berikutnya normal.

### Setelah mundur
Catat di bagian "Hasil" (tanggal, kriteria yang memicu, level, hasil verifikasi), jangan hapus catatan pemantauan. Perbaikan lanjutan
dikerjakan di cabang baru dari `master`, diuji ulang dengan §3 sebelum merge.

## 7. Kanari sungguhan untuk perubahan berikutnya (mis. Tahap 2c potongan 4 dtk)

Belum ada mekanisme per-PC. Rancangan (dibangun hanya bila 2c disetujui): kunci `video_fitur_pc` di `secrets.php`
(daftar `nama_pk` yang mendapat fitur baru) dibaca `Video_unggah`; balasan unggah memuat `fitur` untuk PC itu dan JS memakainya
(JS yang sama untuk semua PC, perilaku berbeda per PC). Langkah: 2 PC → 6 PC → semua, tiap langkah ≥ 1 hari kerja dengan
kriteria §5 dihitung **per PC kanari** (`terpotong_per_pc`, `kejadian_video.log` per PC). Mundur = kosongkan daftar di
`secrets.php` (tanpa deploy).

## 8. Keputusan yang dibutuhkan

1. **Jadwal uji malam** (L1 15/30 PC, L4, L5, L7): malam mana? Sesi harus terbuka ±90 menit setelah 22.00.
2. **Playwright untuk B9** (8–16 tab): pasang di luar repo, atau cukup beberapa tab manual?
3. **Tahap 2c** (potongan 2 → 4 dtk): dikerjakan dengan kanari §7, atau tetap 2 dtk?
4. **Pencatat waktu**: matikan setelah hari ke-3 pemantauan (usulan) atau lebih awal?

## Hasil

(Diisi saat uji penerimaan dan pemantauan berjalan.)
