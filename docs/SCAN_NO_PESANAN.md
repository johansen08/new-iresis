# Scan no pesanan di meja scan

Tiga meja menerima barcode **no resi** atau **no pesanan**:

| Menu | Controller |
|---|---|
| TIM PICKER → Scan Resi Picker | `Picker::save_scan_picker()` |
| TIM PACKER → Scan Resi Packer (Webcam) | `Packer::scan_packer_webcam()` |
| TIM HO → Scan Paket NDD New | `Scan_paket_ndd_new::save()` |

Aturannya ada di `Receipt_fcd::resi_dari_scan()`:

1. Cocok sebagai `tblprintresi.noresi` → dipakai apa adanya.
2. Kalau tidak, dicari sebagai `tbldetailprintresi.no_pesanan` (**persis**, termasuk
   awalan/akhiran seperti `SP-…` atau `TT-…-76823`).
   Kalau scan polos (tanpa tanda `-`) belum cocok, dicoba lagi dengan awalan Shopee `SP-`
   (barcode `261201NWTVE63Q` → `SP-261201NWTVE63Q`); dipakai untuk pesanan SPX Instant (`docs/SPX_INSTANT.md`).
3. Pesanan dengan lebih dari satu resi **ditolak**; petugas diminta scan no resi.
4. Tidak cocok dua-duanya → ditolak "tidak ditemukan" seperti biasa.

Konversi terjadi sebelum pemrosesan, jadi data, video, dan jejak paket cancel
tetap memakai no resi. Di packer, scan pertama boleh no pesanan dan scan kedua
no resi (atau sebaliknya).

Menu lain (Scan Paket NDD lama, picker preorder, dll.) tetap hanya menerima no resi.
