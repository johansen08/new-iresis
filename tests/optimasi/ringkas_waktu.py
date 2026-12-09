"""Ringkas application/logs/waktu_packer.log: P50/P95/P99 per endpoint, rata boot vs kerja.
  python ringkas_waktu.py [berkas_log] [--sejak "YYYY-MM-DD HH:MM:SS"]"""
import re, sys, collections
sejak = sys.argv[sys.argv.index('--sejak') + 1] if '--sejak' in sys.argv else ''
args = [x for x in sys.argv[1:] if not x.startswith('--') and x != sejak]
log = args[0] if args else 'application/logs/waktu_packer.log'
d = collections.defaultdict(lambda: collections.defaultdict(list))
for l in open(log, encoding='utf8', errors='ignore'):
    m = re.match(r'(\S+ \S+) (\S+) (\S+) total_ms=([\d.]+) boot_ms=([\d.]+) mem_mb=([\d.]+) query=(\d+) http=(\d+)', l)
    if not m or m.group(1) < sejak: continue
    e = m.group(3)
    d[e]['total'].append(float(m.group(4))); d[e]['boot'].append(float(m.group(5)))
    d[e]['query'].append(int(m.group(7))); d[e]['http'].append(int(m.group(8)))
def p(x, q): x = sorted(x); return x[min(len(x) - 1, int(len(x) * q))]
print('%-22s %6s %8s %8s %8s %8s %8s %6s %5s' % ('endpoint', 'n', 'p50', 'p95', 'p99', 'max', 'boot50', 'query', 'non200'))
for e, v in sorted(d.items()):
    t = v['total']
    print('%-22s %6d %8.1f %8.1f %8.1f %8.1f %8.1f %6.1f %5d' % (e, len(t), p(t, .5), p(t, .95), p(t, .99), max(t), p(v['boot'], .5), sum(v['query']) / len(t), sum(1 for h in v['http'] if h != 200)))
