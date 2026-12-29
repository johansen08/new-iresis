# Audit UI/UX — Laporan → Bonus Tahunan (29 Des 2026)

Dasar penilaian: heuristik Nielsen, hukum Hick (jumlah pilihan), hukum Fitts
(ukuran sasaran), prinsip Gestalt (pengelompokan), pengungkapan bertahap, dan
WCAG 2.1 AA. Diukur di browser pada viewport 1366×768.

## Temuan

| # | Temuan (kondisi sebelum) | Prinsip | Dampak | Perbaikan |
|---|---|---|---|---|
| T1 | 11 kontrol filter tampil sekaligus, dua baris (tab Detail) | Hick, pengungkapan bertahap | Sulit dipindai | Satu tombol ikon Filter → panel kategori → opsi |
| T2 | Tanggal berformat mm/dd/yyyy, dua kotak terpisah, plus pilihan bulan yang bisa bertentangan | Kecocokan dengan dunia nyata, pencegahan galat | Salah isi, hasil kosong | Satu tombol Periode: pintasan, kisi bulan, kalender rentang (format Indonesia) |
| T3 | 6 kartu ringkasan berbobot sama | Hierarki visual | Angka utama (Total Bersih) tenggelam | Total Bersih menonjol; picking/packing ditulis sebagai rumus kotor − minus |
| T4 | Tabel mulai di piksel 369 dari 768; pagination di piksel 900 (di bawah layar) | Visibilitas status sistem | Dua gulir bertumpuk | Ringkasan dipadatkan, tinggi tabel mengikuti layar |
| T5 | Kolom "Salah" dan "Minus" muncul dua kali tanpa pengelompokan | Gestalt | Tertukar picking/packing | Judul kolom bertingkat: Picking, Packing, Total |
| T6 | Tabel Detail selebar 1765 px | Beban kognitif | Banyak gulir mendatar | Gabung kolom berkaitan, judul bertingkat, kolom resi dikunci |
| T7 | 90 sasaran klik lebih kecil dari 32 px | Fitts, WCAG 2.5.8 | Salah klik | Tinggi minimal 32 px (44 px layar sentuh) |
| T8 | Judul urut, nama, dan angka salah tidak bisa dijangkau keyboard; tab tanpa peran ARIA; 21 isian tanpa label | WCAG 2.1.1, 4.1.2 | Tidak bisa dipakai tanpa tetikus / pembaca layar | Tombol asli, aria-sort, role tab + panah, label, fokus terlihat |
| T9 | Unduh Excel memicu 2 unduhan otomatis dengan spanduk yang tidak bisa ditutup | Kendali pengguna | Membingungkan | Panel unduhan: isi & ukuran tiap berkas, unduh satu atau keduanya |
| T10 | Konfirmasi Proses Data memakai dialog browser; tombolnya sejajar dengan Export | Pencegahan galat | Mudah terpicu | Dialog di halaman yang menjelaskan durasi; tombol sekunder |
| T11 | Tidak ada "hapus semua filter"; keadaan kosong tanpa jalan keluar | Pemulihan galat | Harus reset satu per satu | Chip filter + Hapus semua; tombol di keadaan kosong |
| T12 | Angka 0 memenuhi kolom kesalahan | Rasio data-tinta | Kesalahan nyata sulit terlihat | 0 kesalahan ditulis "–" pudar |
| T13 | Keterangan panjang, gaya tidak seragam | Bahasa jelas | Jarang dibaca | Istilah KAPITAL, penjelasan singkat dan formal (web & Excel) |
| T14 | Urutan tab web berbeda dari urutan sheet Excel; sheet tanpa pembeda | Konsistensi | Sulit mencari | Urutan disamakan; warna tab sheet |
| T15 | Ponsel: 6 kartu memenuhi satu layar | Tata letak adaptif | Harus gulir jauh | Ringkasan 2 kolom; panel filter selebar layar |

## Target dan kriteria verifikasi

| Target | Lulus bila | Hasil |
|---|---|---|
| G1 Filter satu pintu | Toolbar hanya berisi cari, Filter, Periode (+ opsi tampilan); panel menampilkan kategori lalu opsinya; jumlah filter aktif terlihat di tombol | Lulus. 3 kontrol di toolbar |
| G2 Periode mudah | Tidak ada isian mm/dd/yyyy; pintasan setahun/kuartal/semester; rentang tanggal dipilih dengan 2 klik di kalender; tanggal tampil format Indonesia | Lulus. Rentang 5–10 Des dicocokkan dengan server |
| G3 Hierarki | Total Bersih paling besar; rumus kotor − minus terbaca | Lulus. 28 px vs 19 px |
| G4 Proporsi 1366×768 | Tabel mulai ≤ 320 px; pagination terlihat tanpa menggulir halaman | Lulus. Mulai ±282 px di kelima tab |
| G5 Pengelompokan tabel | Rekap dan Detail punya judul kolom bertingkat; kolom nama/resi tetap terlihat saat digulir; Detail ≤ 1450 px | Lulus |
| G6 Sasaran klik | 0 kontrol menu dengan tinggi < 32 px | Lulus di kelima tab |
| G7 Aksesibilitas | Semua aksi bisa lewat keyboard; Esc menutup panel dan fokus kembali; 0 isian tanpa label; kontras teks ≥ 4,5:1 | Lulus. Belum diuji dengan pembaca layar |
| G8 Umpan balik | Chip + Hapus semua; keadaan kosong punya tombol pemulih; unduhan & proses lewat panel/dialog di halaman | Lulus |
| G9 Keterangan | Kolom istilah KAPITAL semua; tiap penjelasan ≤ 140 karakter; web = Excel | Lulus. 19 istilah, terpanjang 101 karakter |
| G10 Sheet & tab | Urutan tab = urutan sheet; tiap kelompok sheet berwarna | Lulus. REKAP emas, KESALAHAN merah, DETAIL biru, KETERANGAN hijau |
| G11 Ponsel 375 px | Tidak ada gulir mendatar halaman; panel filter muat di layar | Lulus di kelima tab |
| G12 Tidak ada regresi | Angka rekap, detail, dan kesalahan sama dengan sebelum perubahan; rumus Excel cocok | Lulus. Angka sama; 3.192 rumus hitungan + 3.120 COUNTIFS cocok |

Verifikasi 29 Des 2026: 61 pemeriksaan otomatis di browser lulus, ditambah
pemeriksaan visual panel Filter, Periode, Unduh, dan tampilan 375 px. Tombol
Proses Data dijalankan sampai selesai pada server uji. Pembaca layar, layar
sentuh fisik, dan uji bersama pengguna belum dilakukan.
