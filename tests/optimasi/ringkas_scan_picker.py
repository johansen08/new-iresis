"""Ringkas application/logs/scan_picker_lambat.log: jumlah scan lambat per penyebab.
  python ringkas_scan_picker.py [berkas_log] [--sejak "YYYY-MM-DD HH:MM:SS"]"""
import sys, json, collections

sejak = sys.argv[sys.argv.index('--sejak') + 1] if '--sejak' in sys.argv else ''
args = [x for x in sys.argv[1:] if not x.startswith('--') and x != sejak]
log = args[0] if args else 'application/logs/scan_picker_lambat.log'

data = []
for baris in open(log, encoding='utf8', errors='ignore'):
    try:
        d = json.loads(baris)
    except ValueError:
        continue
    if d['waktu'] >= sejak:
        data.append(d)

if not data:
    sys.exit('Belum ada scan lambat tercatat.')


def median(x):
    return sorted(x)[len(x) // 2]


kelompok = collections.defaultdict(list)
for d in data:
    kelompok[d['kode']].append(d)

print('%d scan di atas 100 ms, %s s/d %s\n' % (len(data), data[0]['waktu'], data[-1]['waktu']))
print('%-16s %6s %6s %9s %9s' % ('penyebab', 'jumlah', '%', 'median', 'maks'))
for kode, v in sorted(kelompok.items(), key=lambda x: -len(x[1])):
    t = [d['total_ms'] for d in v]
    print('%-16s %6d %5.1f%% %9.1f %9.1f' % (kode, len(v), 100.0 * len(v) / len(data), median(t), max(t)))
    print('    ' + v[-1]['penyebab'])
    for q in v[-1]['query_top'][:1]:
        print('    contoh query %.1f ms: %s' % (q['ms'], q['sql'][:140]))

print('\nPer jam (jumlah scan lambat):')
for jam, n in sorted(collections.Counter(d['waktu'][:13] for d in data).items()):
    print('  %s:00  %d' % (jam, n))
