"""Audit kelengkapan video packing (BACA-SAJA): durasi berkas (ffprobe) vs durasi_detik laporan, fps efektif.
  python audit_video.py --hari 2026-12-08 --maks 200 [--db iresis_prod] [--keluar hasil.csv]
Hanya SELECT. Contoh acak maks N berkas SELESAI supaya server produksi tidak terbebani. Tidak menulis ke DB/berkas video."""
import argparse, csv, os, random, subprocess, sys
ap = argparse.ArgumentParser()
ap.add_argument('--hari', required=True); ap.add_argument('--maks', type=int, default=200)
ap.add_argument('--db', default='iresis_prod'); ap.add_argument('--keluar', default='')
ap.add_argument('--status', default="'SELESAI','TERPUTUS'", help="daftar status SQL, mis. \"'TERPUTUS'\"")
ap.add_argument('--toleransi', type=float, default=2.0)
a = ap.parse_args()
MY = 'C:/xampp/mysql/bin/mysql.exe'; FP = 'C:/ffmpeg/bin/ffprobe.exe'
roots = ['C:/video-packing-cepat/', 'D:/video-packing/', 'C:/video-packing/']
q = ("SELECT id_videopacking, noresi, nama_file, IFNULL(folder,''), IFNULL(path_simpan,''), durasi_detik, ukuran_byte, status, nama_komputer, "
     "(SELECT TIMESTAMPDIFF(SECOND, v.mulai_at, MIN(pk.tanggal_packing)) FROM tblprintresi pr JOIN tblpacking pk ON pk.id_resi = pr.id_printresi WHERE pr.noresi = CONVERT(v.noresi USING latin1)) AS wall "
     "FROM tblvideopacking v WHERE mulai_at >= '%s' AND mulai_at < '%s' + INTERVAL 1 DAY AND status IN (%s) AND berkas_dihapus=0 ORDER BY RAND(1) LIMIT %d" % (a.hari, a.hari, a.status, a.maks))
out = subprocess.run([MY, '-u', 'root', a.db, '-N', '-B', '-e', q], capture_output=True, text=True, encoding='utf8')
if out.returncode: sys.exit(out.stderr)
rows = [l.rstrip('\r\n').split('\t') for l in out.stdout.splitlines() if l.strip()]
random.seed(1); random.shuffle(rows); rows = rows[:a.maks]
def cari(r):
    for p in [r[4]] + [os.path.join(x, r[3], r[2]) for x in roots]:
        if p and os.path.exists(p): return p
    return ''
hasil = []
for r in rows:
    p = cari(r)
    if not p: hasil.append(r[:2] + ['HILANG', '', '', '', '', r[7], r[8]]); continue
    pr = subprocess.run([FP, '-v', 'error', '-select_streams', 'v:0', '-count_packets', '-show_entries', 'stream=nb_read_packets:format=duration', '-of', 'csv=p=0', p], capture_output=True, text=True)
    try:
        vals = [x for x in pr.stdout.replace(',', '\n').split() if x]
        frames, dur = float(vals[0]), float(vals[1])
    except Exception:
        hasil.append(r[:2] + ['TAK_TERBACA', '', '', '', '', r[7], r[8]]); continue
    lapor = float(r[5] or 0)
    # Acuan sebenarnya: jam scan kedua (tblpacking) - jam potongan pertama diterima (+2 dtk potongan pertama).
    # durasi_detik laporan saja menyesatkan: untuk TERPUTUS ia berhenti di potongan terakhir yang naik.
    wall = float(r[9]) if len(r) > 9 and r[9] not in ('', 'NULL') else None
    selisih = (wall + 2 - dur) if wall is not None else (lapor - dur)
    status = 'UTUH' if selisih <= a.toleransi else 'TERPOTONG'
    hasil.append(r[:2] + [status, round(dur, 1), round(lapor, 1), round(selisih, 1), round(frames / dur, 1) if dur else 0, r[7], r[8]])
if a.keluar:
    with open(a.keluar, 'w', newline='') as f:
        csv.writer(f).writerows([('id', 'noresi', 'hasil', 'dur_berkas', 'dur_lapor', 'selisih', 'fps_efektif', 'status_db', 'pc')] + hasil)
from collections import Counter
c = Counter(h[2] for h in hasil); print('sampel=%d  %s' % (len(hasil), dict(c)))
ok = [h for h in hasil if h[2] in ('UTUH', 'TERPOTONG')]
if ok:
    fps = sorted(h[6] for h in ok); sel = sorted(h[5] for h in ok)
    print('fps efektif p05=%.1f p50=%.1f ; hilang(acuan-berkas) p50=%.1fs p95=%.1fs max=%.1fs' % (fps[int(len(fps)*.05)], fps[len(fps)//2], sel[len(sel)//2], sel[int(len(sel)*.95)], sel[-1]))
    per = Counter((h[8], h[2]) for h in ok if h[2] == 'TERPOTONG')
    for (pc, _), n in per.most_common(8): print('  TERPOTONG %-8s %d' % (pc, n))
