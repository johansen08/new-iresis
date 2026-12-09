"""PC virtual: menjalankan siklus packing penuh (scan1 -> potongan 2 dtk -> scan2 -> ekor) terhadap server UJI.

  python vpc.py --pc 8 --siklus 3 --putaran A1
Hanya boleh ke server uji (port 8090). Mengukur waktu tiap request + keterlambatan unggah
(selesai unggah - saat potongan tersedia) + integritas berkas (SHA-256 == klip asal).
"""
import argparse, csv, hashlib, os, random, re, statistics, sys, threading, time
import requests

ap = argparse.ArgumentParser()
ap.add_argument('--url', default='http://127.0.0.1:8090/')
ap.add_argument('--pc', type=int, default=1)
ap.add_argument('--siklus', type=int, default=1)
ap.add_argument('--putaran', default='A1')
ap.add_argument('--klip', default='C:/uji-video/klip_uji.webm')
ap.add_argument('--potongan', type=int, default=14)
ap.add_argument('--sebelum-scan2', type=int, default=11, help='jumlah potongan sebelum scan 2')
ap.add_argument('--jeda', type=float, default=2.0, help='detik antar potongan (JEDA_CHUNK_MS)')
ap.add_argument('--pikir', type=float, default=3.0, help='detik antar resi')
ap.add_argument('--offset-resi', type=int, default=0)
ap.add_argument('--dup', type=float, default=0, help='peluang potongan dikirim dua kali')
ap.add_argument('--balik', type=float, default=0, help='peluang dua potongan berurutan dikirim terbalik')
ap.add_argument('--kbps', type=float, default=0, help='batasi laju unggah per PC (KB/dtk), 0=bebas')
ap.add_argument('--keluar', default='C:/uji-video/log/vpc_%d.csv' % int(time.time()))
ap.add_argument('--folder-hasil', default='C:/uji-video/ssd/')
ap.add_argument('--tanpa-izin', action='store_true')
a = ap.parse_args()
if ':8090' not in a.url:
    sys.exit('Hanya server uji :8090')

klip = open(a.klip, 'rb').read()
ukuran = len(klip) // a.potongan
bagian = [klip[i * ukuran:(i + 1) * ukuran if i < a.potongan - 1 else len(klip)] for i in range(a.potongan)]
sha_asal = hashlib.sha256(klip).hexdigest()
H = {'X-Requested-With': 'XMLHttpRequest'}
kunci = threading.Lock()
baris, hasil = [], []

def catat(pc, jenis, ms, kode, ket=''):
    with kunci:
        baris.append((time.strftime('%H:%M:%S'), pc, jenis, round(ms, 1), kode, ket))

class Throttle:
    def __init__(self, kbps): self.kbps = kbps
    def baca(self, data):
        if not self.kbps: return data
        def gen():
            for i in range(0, len(data), 16384):
                yield data[i:i + 16384]; time.sleep(16384 / (self.kbps * 1024))
        return gen()

def pc_jalan(i):
    s = requests.Session()
    nama = 'UJI-PC%02d' % i
    t = time.time()
    r = s.post(a.url + 'auth', data=dict(username='ujiopt%02d' % i, password='uji-opt-pass', nama_pk=nama, status_performa='GTL'), allow_redirects=False, timeout=60)
    catat(i, 'login', (time.time() - t) * 1000, r.status_code)
    if r.status_code != 303: hasil.append((i, '-', 'LOGIN GAGAL')); return
    for k in range(a.siklus):
        n = a.offset_resi + k * a.pc + i
        resi = 'UJI-OPT-%s-%06d' % (a.putaran, n)
        kode = time.strftime('%Y%m%d%H%M%S') + ''.join(random.choices('abcdefghijklmnopqrstuvwxyz0123456789', k=6)) + '%02d' % i
        def post(jenis, path, **kw):
            t = time.time()
            try:
                r = s.post(a.url + path, timeout=40, **kw)
                ms = (time.time() - t) * 1000
                catat(i, jenis, ms, r.status_code, '')
                return r
            except Exception as e:
                catat(i, jenis, (time.time() - t) * 1000, 0, type(e).__name__)
                return None
        r1 = post('scan1', 'packer/scan-packer-webcam', data=dict(noresi=resi, kamera_status='siap'), headers=H)
        if r1 is None or 'need_second_scan' not in r1.text:
            hasil.append((i, resi, 'SCAN1 DITOLAK: ' + (r1.text[:80] if r1 is not None else 'tanpa jawaban'))); continue
        post('datatable', 'packer/get-scan-packer-data/' + resi, data=dict(draw=1, start=0, length=10), headers=H)
        t0 = time.time()
        gagal = False; antrean_maks = 0; terlambat = []
        urutan = list(range(a.potongan))
        for j in range(0, len(urutan) - 1):
            if random.random() < a.balik: urutan[j], urutan[j + 1] = urutan[j + 1], urutan[j]
        scan2_ok = None
        for pos, seq in enumerate(urutan):
            tersedia = t0 + (pos + 1) * a.jeda
            tunggu = tersedia - time.time()
            if tunggu > 0: time.sleep(tunggu)
            antrean_maks = max(antrean_maks, int((time.time() - tersedia) / a.jeda))
            for ulang in range(2 if random.random() < a.dup else 1):
                if not a.tanpa_izin:
                    post('izin', 'packer/izin-unggah-video')
                fd = dict(slot='', kode_sesi=kode, noresi=resi, seq=seq, terakhir=1 if seq == a.potongan - 1 else 0, durasi=(seq + 1) * 2, mime='video/webm;codecs=h264')
                for coba in range(4):
                    r = post('upload', 'packer/upload-video-packing', data=fd, files={'chunk': ('%s-%d.webm' % (kode, seq), Throttle(a.kbps).baca(bagian[seq]) if not a.kbps else b''.join(Throttle(a.kbps).baca(bagian[seq])))})
                    if r is not None and r.status_code == 200 and '"code":20' in r.text.replace(' ', '')[:40]: break
                    if r is not None and r.status_code == 200: break
                    time.sleep(1.5 * (coba + 1))
                else:
                    gagal = True
            terlambat.append(time.time() - tersedia)
            if pos + 1 == a.sebelum_scan2:
                r2 = post('scan2', 'packer/scan-packer-webcam', data=dict(noresi=resi, kamera_status='siap'), headers=H)
                scan2_ok = r2 is not None and 'auto_save_success' in r2.text
        # verifikasi berkas
        jalur = os.path.join(a.folder_hasil, resi + '.webm')
        ok = os.path.exists(jalur) and hashlib.sha256(open(jalur, 'rb').read()).hexdigest() == sha_asal
        hasil.append((i, resi, 'OK' if ok and scan2_ok and not gagal else 'GAGAL berkas=%s scan2=%s kirim_gagal=%s' % (ok, scan2_ok, gagal),
                      round(max(terlambat), 2), antrean_maks))
        time.sleep(a.pikir)

th = [threading.Thread(target=pc_jalan, args=(i,)) for i in range(1, a.pc + 1)]
mulai = time.time()
for t in th: t.start(); time.sleep(0.15)
for t in th: t.join()
with open(a.keluar, 'w', newline='') as f:
    csv.writer(f).writerows([('jam', 'pc', 'jenis', 'ms', 'kode', 'ket')] + baris)

def p(x, q): x = sorted(x); return x[min(len(x) - 1, int(len(x) * q))] if x else 0
print('PC=%d siklus=%d durasi=%.0fs  csv=%s' % (a.pc, a.siklus, time.time() - mulai, a.keluar))
for jenis in ('login', 'scan1', 'datatable', 'izin', 'upload', 'scan2'):
    v = [b[3] for b in baris if b[2] == jenis]
    err = sum(1 for b in baris if b[2] == jenis and b[4] != 200 and not (jenis == 'login' and b[4] == 303))
    if v: print('%-10s n=%-5d p50=%-7.0f p95=%-7.0f p99=%-7.0f max=%-7.0f err=%d' % (jenis, len(v), p(v, .5), p(v, .95), p(v, .99), max(v), err))
tot = len(hasil); lulus = sum(1 for h in hasil if h[2] == 'OK')
print('SIKLUS lulus=%d/%d ; keterlambatan unggah maks=%.1fs ; antrean maks=%d' % (lulus, tot, max([h[3] for h in hasil if len(h) > 3] or [0]), max([h[4] for h in hasil if len(h) > 4] or [0])))
for h in hasil:
    if h[2] != 'OK': print('  GAGAL', h)
sys.exit(0 if lulus == tot else 1)
