# Catatan lag / jogging di Scan Resi Packer (Webcam)

Tujuan: punya data pembanding kalau ada komplain "video/layar packer patah-patah (jogging)".
Dicatat otomatis oleh `assets/js/packer_video.js` (blok "pemantau jogging rekaman"), dikirim lewat
`packer/catat-kejadian-video` (`Video_unggah::catat_kejadian_video`) dan disimpan di
`application/logs/lag_rekaman.log` (terpisah dari `kejadian_video.log`).

## Format satu baris

```
2026-12-16 10:41:38 GB-10 user=24 SPXID0634... dur=168s lag_rekaman penyebab=... dtk_video=95 lama=6s fps_min=2.0 ... ip=192.168.3.21
```

Kolom awal: tanggal-jam server (saat episode selesai), nama PC, id user, nomor resi, `dur` = detik
sejak rekaman dimulai (0 untuk catatan yang dikirim setelah rekaman tutup).

| Jenis | Kapan ditulis | Isi |
|---|---|---|
| `lag_rekaman` | Satu per episode lag: fps terukur < 65% target selama >= 2 detik berturut-turut | `dtk_video` = episode mulai di detik ke berapa dari video (buka videonya di detik itu untuk membandingkan), `lama`, `fps_min`, `fps_rata`, `target`, penyebab + bukti |
| `lag_ringkas` | Satu per rekaman (>= 3 detik), termasuk yang sehat | `status=sehat/ada_lag`, jumlah episode, total detik lag, fps rata-rata/terendah |
| `lag_scan` | Respons scan/simpan packer lambat (>= 2,5 detik) | endpoint, lama respons, status rekaman/antrean unggah |

`status=sehat` pada `lag_ringkas` = bukti bahwa PC itu tidak jogging selama rekaman tersebut.
Kalau resi tidak punya baris `lag_ringkas` sama sekali: rekaman < 3 detik, halaman/tab tertutup
mendadak, atau JS lama belum termuat di PC itu.

## Arti `penyebab` (dugaan otomatis, urutan pemeriksaan)

| Nilai | Bukti | Artinya |
|---|---|---|
| `tab_tersembunyi` | tab tidak terlihat selama episode | Chrome menahan halaman di latar; bukan masalah sistem |
| `kamera_mute` | track kamera berstatus mute | Webcam berhenti mengirim (kabel/USB/privasi) |
| `browser_pc_sibuk` | `drift_maks` >= 300ms atau `tugas_maks` >= 200ms | CPU PC/Chrome kewalahan (halaman macet) |
| `kamera_beku_tanpa_frame` | `fps_min` < 0.5 | Tidak ada frame sama sekali dari webcam (driver/USB hang) |
| `encoder_tidak_mengejar` | `jeda_chunk_maks` > 5 detik padahal halaman sehat | Encoder video tidak mengejar (lihat `enc=.../CPU`) |
| `diduga_unggah_jaringan` | `antrean` >= 4 atau unggah lambat | Unggahan potongan menumpuk/jaringan lambat |
| `kamera_lambat` | tidak ada bukti lain | Webcam sendiri mengirim frame lambat: cahaya redup (auto-exposure), USB, driver |

Ini dugaan dari data yang bisa diukur browser, bukan vonis; bukti angkanya ikut dicatat supaya bisa
ditafsirkan ulang. `cpu` = jumlah core PC, `ram_js` hanya terisi di Chrome.

## Cara membaca (PowerShell)

```powershell
# Semua episode lag hari ini, per PC
Select-String -Path application\logs\lag_rekaman.log -Pattern 'lag_rekaman' | Select-String (Get-Date -Format 'yyyy-MM-dd')

# Satu resi (bukti pembanding komplain)
Select-String -Path application\logs\lag_rekaman.log -Pattern 'NOMORRESI'

# Rekaman yang ada lag
Select-String -Path application\logs\lag_rekaman.log -Pattern 'lag_ringkas status=ada_lag'
```

Berkas tumbuh ±1 baris per rekaman; kalau sudah besar, boleh diarsipkan manual (ganti nama berkasnya,
berkas baru dibuat otomatis).
