# History batch Upload Resi Spesial + Update Picker Spesial

Menu TIM RESI → **Update Picker Spesial** (`picker/update-picker-spesial`), dibuat 8 Des 2026.

## Alur

1. Setiap klik **Simpan** di Upload Resi Spesial yang berhasil menyimpan minimal satu resi
   membuat satu **batch** (nomornya tampil di kartu "Tersimpan").
2. Di Update Picker Spesial, cari batch lewat rentang tanggal, atau kotak Cari
   (No Resi persis, nama picker, nama file, `#nomor`). Kotak Cari mengabaikan tanggal.
3. **Buka** batch → pilih picker baru (daftarnya sama dengan Upload Resi Spesial) → **Ganti Picker**.

## Aturan ganti picker

- Hanya `tblresiambilbarang.yangambil_pegawai` yang diubah. Tanggal, jam, admin, dan status
  performa tetap, supaya bonus picker dan laporan resi spesial tidak pindah hari.
  (Beda dengan menu Update Picker satuan, yang ikut memperbarui tanggal & admin.)
- Dilewati: resi yang sudah atas nama picker lain (mis. dikoreksi satuan), pesanan
  COMPLETED / CANCELED / batal, dan resi yang data pickernya sudah tidak ada.
- Setiap perubahan tercatat (dari, ke, jumlah, oleh, kapan) dan tampil di detail batch.

## Tabel

| Tabel | Isi |
|---|---|
| `tblresi_spesial_batch` | header: picker sekarang & awal, nama file, jumlah diminta, pembuat |
| `tblresi_spesial_batch_resi` | resi yang berhasil tersimpan di batch |
| `tblresi_spesial_batch_log` | riwayat ganti picker |

Kode: `models/Resi_spesial_batch_fcd.php`, method `*_batch_resi_spesial` di `controllers/Picker.php`,
view `picker/update_picker_spesial.php`. Hak akses awal disalin dari Upload Resi Spesial.

## Batasan

- Upload sebelum menu ini dipasang tidak punya history.
- Kalau pencatatan history gagal, resi tetap tersimpan dan layar memberi peringatan.
- Mode Arsip hanya membaca; tabel history baru ada di arsip setelah sinkron malam.
