"""Baseline beban bertahap (L1) terhadap server UJI :8090, dengan penjaga CPU.
  python jalankan_baseline.py --tingkat 5,10,15,30 --menit 10 --putaran C1 [--batas-cpu 90]
Tiap tingkat = jumlah PC virtual yang merekam TERUS-MENERUS (pikir 0). 1x puncak nyata ~ 5 PC kontinu
(149 unggahan/menit = 2,5/dtk). CPU server diambil dengan typeperf; bila CPU total > batas selama 3 sampel
beruntun, tingkat dihentikan dan putaran berikutnya dibatalkan. JALANKAN DI LUAR JAM KERJA (setelah 22.00).
"""
import argparse, subprocess, sys, threading, time, statistics, os
ap = argparse.ArgumentParser()
ap.add_argument('--tingkat', default='5,10,15,30'); ap.add_argument('--menit', type=float, default=10)
ap.add_argument('--putaran', default='C1'); ap.add_argument('--batas-cpu', type=float, default=90)
ap.add_argument('--siklus-detik', type=float, default=34, help='perkiraan lama satu siklus (untuk hitung jumlah siklus)')
ap.add_argument('--tambahan', nargs=argparse.REMAINDER, default=[])
a = ap.parse_args()
here = os.path.dirname(os.path.abspath(__file__))
offset = 1
for tk in [int(x) for x in a.tingkat.split(',')]:
    siklus = max(1, int(a.menit * 60 / a.siklus_detik))
    cpu, stop = [], threading.Event()
    def pantau():
        p = subprocess.Popen(['typeperf', r'\Processor(_Total)\% Processor Time', '-si', '5'], stdout=subprocess.PIPE, text=True)
        tinggi = 0
        for l in p.stdout:
            try: v = float(l.split(',')[1].strip().strip('"'))
            except Exception: continue
            cpu.append(v); tinggi = tinggi + 1 if v > a.batas_cpu else 0
            if tinggi >= 3: print('!! CPU > %.0f%% 3 sampel, hentikan' % a.batas_cpu); stop.set(); vp.kill(); break
            if stop.is_set(): break
        p.kill()
    keluar = 'C:/uji-video/log/baseline_%s_x%d.csv' % (a.putaran, tk)
    cmd = [sys.executable, os.path.join(here, 'vpc.py'), '--pc', str(tk), '--siklus', str(siklus), '--putaran', a.putaran,
           '--pikir', '0', '--offset-resi', str(offset), '--keluar', keluar] + a.tambahan
    print('\n=== tingkat %d PC kontinu, %d siklus (~%.0f menit) ===' % (tk, siklus, a.menit), flush=True)
    t0 = time.strftime('%Y-%m-%d %H:%M:%S')
    vp = subprocess.Popen(cmd)
    th = threading.Thread(target=pantau, daemon=True); th.start()
    vp.wait(); stop.set(); th.join(timeout=8)
    if cpu: print('CPU server: rata=%.0f%% maks=%.0f%% (n=%d)  mulai=%s' % (statistics.mean(cpu), max(cpu), len(cpu), t0))
    offset += tk * siklus
    if max(cpu or [0]) > a.batas_cpu: print('Dibatalkan: batas CPU'); sys.exit(2)
