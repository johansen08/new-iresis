"""Seed data PALSU untuk uji optimasi packer webcam. HANYA INSERT, hanya DB uji.

  python seed_data_uji.py <jumlah_pc> <jumlah_resi> <awalan_putaran>

Membuat akun ujiNN (hakakses 4, password uji-opt-pass) dan resi `UJI-OPT-<putaran>-<n>`
(1-2 SKU, sudah 'di-picker') supaya lolos periksa_kelayakan_packing. Tidak pernah DELETE.
"""
import subprocess, sys, hashlib
DB = 'iresis_uji_optimasi'
MYSQL = ['C:/xampp/mysql/bin/mysql.exe', '-u', 'root', DB]
if DB != 'iresis_uji_optimasi':
    sys.exit('DB salah')

def sql(q):
    r = subprocess.run(MYSQL + ['-N'], input=q, capture_output=True, text=True)
    if r.returncode: sys.exit(r.stderr)
    return r.stdout

pc, resi, putaran = int(sys.argv[1]), int(sys.argv[2]), sys.argv[3]
md5 = hashlib.md5(b'uji-opt-pass').hexdigest()
v = []
for i in range(1, pc + 1):
    v.append(f"(900000+{i}, 'ujiopt{i:02d}', '{md5}', 'UJI-PC{i:02d}', 4, 900000+{i}, 'UJI Packer {i:02d}', 1)")
out = [f"INSERT IGNORE INTO tblpegawai (kode_pegawai, nama_pegawai, status_aktif) VALUES " +
       ",".join(f"(900000+{i}, 'UJI Packer {i:02d}', 'AKTIF')" for i in range(1, pc + 1)) + ";",
       "INSERT IGNORE INTO tbluser (id_user, username, password, nama_komputer, hakakses, id_pegawai, name, isactive) VALUES " + ",".join(v) + ";"]
sql("\n".join(out))

base = int(sql("SELECT IFNULL(MAX(id_printresi),0) FROM tblprintresi").strip()) + 1
skus = [l.strip() for l in sql("SELECT id_sku FROM tblsku LIMIT 20").splitlines() if l.strip()]
batch = 500
for s in range(0, resi, batch):
    pr, dr, ab = [], [], []
    for n in range(s, min(resi, s + batch)):
        rid = base + n
        no = f"UJI-OPT-{putaran}-{n+1:06d}"
        pr.append(f"({rid}, NOW(), 1, '{no}', 'UJI', '0', 'uji', 1, 1, 'READY_TO_SHIP')")
        for k in range(1 + n % 2):
            dr.append(f"({rid}, 'UJI-{rid}', '{skus[(n+k) % len(skus)]}', 'A-01', {1 + k})")
        ab.append(f"(NOW(), {rid}, 900001, 'N', 1)")
    sql("INSERT INTO tblprintresi (id_printresi,tanggal_printresi,id_marketplace,noresi,nomorpicklist,batal,keterangan,id_kurir,admin_pegawai,status_pesanan) VALUES " + ",".join(pr) + ";" +
        "INSERT INTO tbldetailprintresi (id_resi,no_pesanan,sku,no_rak,jumlah) VALUES " + ",".join(dr) + ";" +
        "INSERT INTO tblresiambilbarang (tanggal_resiambilbarang,id_resi,yangambil_pegawai,pending,admin_pegawai) VALUES " + ",".join(ab) + ";")
print(f"ok: {pc} akun, {resi} resi UJI-OPT-{putaran}-000001..{resi:06d}")
