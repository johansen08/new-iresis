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
   Penulisan dengan/tanpa awalan Shopee `SP-` dianggap sama (`Receipt_fcd::varian_no_pesanan()`):
   `261201NWTVE63Q` cocok dengan `SP-261201NWTVE63Q` dan sebaliknya; dipakai untuk pesanan SPX Instant
   (`docs/SPX_INSTANT.md`). Aturan yang sama berlaku di menu Cari Detail Resi (`Detail_resi_fcd::resolve_noresi()`).
   Awalan marketplace lain (`TT-`, dst.) tidak ditebak.
3. Pesanan dengan lebih dari satu resi **ditolak**; petugas diminta scan no resi.
4. Tidak cocok dua-duanya → ditolak "tidak ditemukan" seperti biasa.

Konversi terjadi sebelum pemrosesan, jadi data, video, dan jejak paket cancel
tetap memakai no resi. Di packer, scan pertama boleh no pesanan dan scan kedua
no resi (atau sebaliknya).

Menu lain (Scan Paket NDD lama, picker preorder, dll.) tetap hanya menerima no resi.
