<?php
$BASE = rtrim(base_url(), '/') . '/';
?>
<style>
/* Dashboard Retur New. Urutan baca mengikuti urutan penting: (1) rupiah yang hilang / terancam, (2) posisi paket per tahap,
   (3) satu tabel peringkat (Toko / Marketplace / Kurir). Semua kelas berawalan drb- supaya tidak bentrok dengan Bootstrap/tema.
   Angka datang dari endpoint retur/get-dashboard-retur-new (sel hasil Daftar_retur_fcd::get_list). */
#drb { --fg:#111827; --muted:#5b6472; --line:#e5e7eb; --line2:#d1d5db; --soft:#f9fafb; --accent:#0f766e; --accent-d:#115e59; --accent-bg:#f0fdfa; --accent-bg2:#ccfbf1;
  --bahaya:#b91c1c; --awas:#92400e; font-size:13px; color:var(--fg); line-height:1.45; display:flex; flex-direction:column; gap:12px; padding:4px 0 16px; }
#drb * { box-sizing:border-box; }
#drb [hidden] { display:none !important; }
#drb .drb-num { font-variant-numeric:tabular-nums; }
#drb button { font-family:inherit; }
#drb button:focus-visible, #drb input:focus-visible, #drb a:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
#drb .drb-card { background:#fff; border-radius:8px; padding:14px 18px; min-width:0; }
#drb h2 { margin:0; font-size:14px; font-weight:700; }
#drb .drb-cap { color:var(--muted); font-size:12px; }

#drb .drb-head { display:flex; flex-wrap:wrap; align-items:center; gap:8px 14px; }
#drb .drb-head h1 { margin:0; font-size:17px; font-weight:700; }
#drb .drb-acts { margin-left:auto; display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
#drb .drb-seg { display:inline-flex; border:1px solid var(--line2); border-radius:6px; overflow:hidden; background:#fff; }
#drb .drb-seg button { white-space:nowrap; height:34px; border:0; border-right:1px solid var(--line2); background:transparent; color:var(--muted); font-size:13px; font-weight:600; padding:0 12px; cursor:pointer; }
#drb .drb-seg button:last-child { border-right:0; }
#drb .drb-seg button:hover { color:var(--accent); background:var(--accent-bg); }
#drb .drb-seg button.on { background:var(--accent); color:#fff; }
#drb .drb-btn { height:34px; padding:0 14px; border:1px solid var(--line2); border-radius:6px; background:#fff; color:var(--fg); font-size:13px; font-weight:600; cursor:pointer; }
#drb .drb-btn:hover { border-color:var(--accent); color:var(--accent); }
#drb .drb-btn[disabled] { opacity:.5; cursor:wait; }

#drb .drb-err { background:#fee2e2; color:#991b1b; border-radius:6px; padding:10px 14px; white-space:pre-wrap; word-break:break-word; }
#drb .drb-muatan { background:var(--accent-bg); color:var(--accent-d); border-radius:6px; padding:8px 14px; font-weight:600; }
#drb .drb-chips { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
#drb .drb-chip { display:inline-flex; align-items:center; gap:6px; height:28px; padding:0 4px 0 10px; border-radius:999px; background:var(--accent-bg2); color:var(--accent-d); font-weight:600; font-size:12px; }
#drb .drb-chip button { width:22px; height:22px; border:0; border-radius:50%; background:transparent; color:inherit; cursor:pointer; font-size:15px; padding:0; }
#drb .drb-chip button:hover { background:rgba(0,0,0,.12); }
#drb .drb-link { border:0; background:none; padding:0; color:var(--accent); font-weight:600; font-size:12px; cursor:pointer; text-decoration:underline; }
#drb.drb-muat .drb-isi { opacity:.45; pointer-events:none; }

/* 1. rupiah */
#drb .drb-kpis { display:grid; grid-template-columns:1.45fr 1fr 1fr 1fr; gap:12px; }
#drb .drb-kpi { border-top:3px solid var(--line2); display:flex; flex-direction:column; gap:3px; }
#drb .drb-kpi .lb { font-weight:700; font-size:12.5px; }
#drb .drb-kpi .rp { font-size:21px; font-weight:700; line-height:1.2; margin-top:2px; overflow-wrap:anywhere; }
#drb .drb-kpi .ket { color:var(--muted); font-size:12px; }
#drb .drb-kpi.hangus { border-top-color:var(--bahaya); background:#fef2f2; }
#drb .drb-kpi.hangus .lb, #drb .drb-kpi.hangus .rp { color:var(--bahaya); }
#drb .drb-kpi.hangus .rp { font-size:30px; }
#drb .drb-kpi.hangus .ket { color:#7f1d1d; }
#drb .drb-kpi.hangus a { margin-top:auto; padding-top:4px; font-size:12px; font-weight:600; color:var(--bahaya); text-decoration:underline; }
#drb .drb-kpi.risiko { border-top-color:#d97706; }
#drb .drb-segera { margin-top:auto; border:1px solid #fcd34d; text-align:left; background:#fef3c7; color:var(--awas); border-radius:6px; padding:5px 8px; font-size:12px; font-weight:600; cursor:pointer; }
#drb .drb-segera:hover { border-color:var(--awas); }
#drb .drb-segera u { white-space:nowrap; }
#drb .drb-catatan { margin-top:-6px; color:var(--muted); font-size:11.5px; }

/* daftar paket hampir hangus (dibuka dari kartu) */
#drb .drb-daftar { border-top:3px solid #d97706; }
#drb .drb-daftar .drb-tbar .drb-btn { margin-left:auto; }
#drb #drb_daftar_isi { max-height:420px; overflow:auto; }
#drb #drb_daftar_isi thead th { position:sticky; top:0; z-index:2; padding:8px 10px; }
#drb #drb_daftar_isi td.kritis { color:var(--bahaya); font-weight:700; }
#drb #drb_daftar_isi td small { white-space:nowrap; }

/* 2. tahap */
#drb .drb-tahap-h { display:flex; flex-wrap:wrap; justify-content:space-between; gap:2px 12px; margin-bottom:8px; }
#drb .drb-stages { display:grid; grid-template-columns:repeat(7, minmax(0,1fr)); gap:8px; }
#drb .drb-st { text-align:left; border:1px solid var(--line); border-radius:8px; background:#fff; padding:7px 10px; cursor:pointer; color:inherit; }
#drb .drb-st:hover { border-color:var(--c); background:var(--soft); }
#drb .drb-st.on { border-color:var(--accent); box-shadow:0 0 0 2px var(--accent); background:var(--accent-bg); }
#drb .drb-st .nm { display:flex; align-items:center; gap:6px; font-size:11.5px; color:var(--muted); font-weight:600; }
#drb .drb-st .dot { width:8px; height:8px; border-radius:50%; background:var(--c); flex:none; }
#drb .drb-st .v { display:block; font-size:17px; font-weight:700; margin-top:3px; }
#drb .drb-st .p { font-size:11.5px; color:var(--muted); }

/* 3. tabel peringkat */
#drb .drb-tbar { display:flex; flex-wrap:wrap; align-items:center; gap:8px 14px; margin-bottom:8px; }
#drb .drb-tbar input { margin-left:auto; height:34px; width:220px; max-width:100%; padding:0 10px; border:1px solid var(--line2); border-radius:6px; font-size:13px; font-family:inherit; color:var(--fg); }
#drb .drb-scroll { overflow-x:auto; }
#drb table { width:100%; border-collapse:collapse; }
#drb th, #drb td { padding:7px 10px; border-bottom:1px solid var(--line); text-align:right; white-space:nowrap; }
#drb thead th { background:var(--soft); font-size:11.5px; color:var(--muted); font-weight:700; padding:0; }
#drb thead th button { width:100%; border:0; background:transparent; color:inherit; font-size:inherit; font-weight:inherit; padding:8px 10px; text-align:inherit; cursor:pointer; }
#drb thead th button:hover { color:var(--accent); }
#drb thead th[aria-sort] { color:var(--fg); }
#drb thead th.no { padding:8px 10px; }
#drb th.kiri, #drb td.kiri { text-align:left; }
#drb .no { width:40px; color:var(--muted); }
#drb tbody tr:hover { background:var(--soft); }
#drb tbody tr.on { background:var(--accent-bg2); }
#drb .drb-nama { border:0; background:none; padding:0; font-size:13px; font-weight:600; color:var(--fg); cursor:pointer; text-align:left; white-space:normal; }
#drb .drb-nama:hover { color:var(--accent); text-decoration:underline; }
#drb td small { color:var(--muted); margin-left:6px; font-size:11.5px; }
#drb td.nol { color:#9ca3af; }
#drb td.rugi { color:var(--bahaya); font-weight:700; }
#drb .drb-porsi { display:inline-block; min-width:46px; margin-left:8px; color:var(--muted); font-size:11.5px; font-weight:500; }
#drb tfoot td { font-weight:700; border-bottom:0; border-top:2px solid var(--line2); }
#drb .drb-kaki { display:flex; flex-wrap:wrap; justify-content:space-between; gap:6px 14px; margin-top:8px; }
#drb .drb-kosong { padding:22px; text-align:center; color:var(--muted); }

@media (max-width:1200px) { #drb .drb-kpis { grid-template-columns:1fr 1fr; } #drb .drb-stages { grid-template-columns:repeat(4, minmax(0,1fr)); } }
@media (max-width:640px) { #drb .drb-kpis { grid-template-columns:1fr; } #drb .drb-stages { grid-template-columns:repeat(2, minmax(0,1fr)); }
  #drb .drb-acts { margin-left:0; } #drb .drb-seg button { padding:0 9px; } #drb .drb-tbar input { margin-left:0; width:100%; } #drb #drb_tabel th.kiri, #drb #drb_tabel td.kiri { position:sticky; left:0; background:#fff; white-space:normal; min-width:130px; }
  #drb #drb_daftar_isi th.resi, #drb #drb_daftar_isi td.resi { position:sticky; left:0; background:#fff; } #drb #drb_daftar_isi th.resi { z-index:3; background:var(--soft); } }
</style>

<div id="drb" class="drb-muat">
  <div class="drb-card drb-head">
    <div>
      <h1>Dashboard Retur New</h1>
      <div class="drb-cap" id="drb_sub">Memuat periode…</div>
    </div>
    <div class="drb-acts">
      <div class="drb-seg" id="drb_periode" role="group" aria-label="Periode">
        <button type="button" data-v="7" aria-pressed="false">7 hari</button>
        <button type="button" data-v="30" aria-pressed="false">30 hari</button>
        <button type="button" data-v="90" aria-pressed="false">90 hari</button>
        <button type="button" data-v="tahun" class="on" aria-pressed="true">Tahun ini</button>
        <button type="button" data-v="semua" aria-pressed="false">Semua</button>
      </div>
      <button type="button" class="drb-btn" id="drb_segar" title="Hitung ulang dari data terbaru">Segarkan</button>
    </div>
  </div>

  <div class="drb-muatan" id="drb_muatan" role="status">Menghitung data retur… pemuatan pertama bisa memakan waktu hingga 1 menit.</div>
  <div class="drb-err" id="drb_err" role="alert" hidden></div>
  <div class="drb-chips" id="drb_chips" hidden></div>

  <div class="drb-isi drb-kpis" aria-live="polite">
    <section class="drb-card drb-kpi hangus">
      <div class="lb">Kerugian paket hangus</div>
      <div class="rp drb-num" id="k_hangus_rp">–</div>
      <div class="ket" id="k_hangus_ket">–</div>
      <a class="link" href="retur/daftar-retur-penjualan">Lihat paketnya: Daftar Retur Penjualan, tab Hangus</a>
    </section>
    <section class="drb-card drb-kpi risiko">
      <div class="lb">Belum diterima, masih bisa diselamatkan</div>
      <div class="rp drb-num" id="k_belum_rp">–</div>
      <div class="ket" id="k_belum_ket">–</div>
      <button type="button" class="drb-segera" id="k_segera" aria-expanded="false" aria-controls="drb_daftar" hidden></button>
    </section>
    <section class="drb-card drb-kpi">
      <div class="lb">Di gudang, belum diverifikasi</div>
      <div class="rp drb-num" id="k_proses_rp">–</div>
      <div class="ket" id="k_proses_ket">–</div>
    </section>
    <section class="drb-card drb-kpi">
      <div class="lb">Tuntas</div>
      <div class="rp drb-num" id="k_tuntas_rp">–</div>
      <div class="ket" id="k_tuntas_ket">–</div>
    </section>
  </div>
  <div class="drb-catatan" id="drb_catatan"></div>

  <section class="drb-card drb-daftar" id="drb_daftar" aria-labelledby="drb_daftar_judul" hidden>
    <div class="drb-tbar">
      <h2 id="drb_daftar_judul" tabindex="-1">Paket hampir hangus</h2>
      <span class="drb-cap" id="drb_daftar_ket"></span>
      <button type="button" class="drb-btn" id="drb_daftar_tutup">Tutup</button>
    </div>
    <div id="drb_daftar_isi" tabindex="0" role="region" aria-label="Daftar paket hampir hangus"></div>
  </section>

  <section class="drb-isi drb-card">
    <div class="drb-tahap-h">
      <h2>Posisi paket</h2>
      <div class="drb-cap">Total <b class="drb-num" id="drb_tot">–</b> paket · klik tahap untuk menyaring</div>
    </div>
    <div class="drb-stages" id="drb_stages"></div>
  </section>

  <section class="drb-isi drb-card">
    <div class="drb-tbar">
      <h2>Peringkat</h2>
      <div class="drb-seg" id="drb_dim" role="group" aria-label="Kelompokkan menurut">
        <button type="button" data-v="toko" class="on" aria-pressed="true">Toko</button>
        <button type="button" data-v="mp" aria-pressed="false">Marketplace</button>
        <button type="button" data-v="kurir" aria-pressed="false">Kurir</button>
      </div>
      <span class="drb-cap">Klik nama untuk menyaring seluruh halaman.</span>
      <input type="search" id="drb_q" placeholder="Cari nama toko…" aria-label="Cari nama" autocomplete="off">
    </div>
    <div class="drb-scroll" id="drb_tabel"></div>
    <div class="drb-kaki">
      <button type="button" class="drb-link" id="drb_semua" hidden></button>
      <span class="drb-cap" id="drb_ket"></span>
    </div>
  </section>
</div>

<script type="text/javascript">
$(document).ready(function () {
    var BASE = '<?= $BASE ?>';
    // Urutan sama dengan Dashboard_retur_fcd::TAHAP.
    var TAHAP = [
        { n: 'Belum Terima',       c: '#f59e0b' },
        { n: 'Hangus',             c: '#b91c1c' },
        { n: 'Sudah Terima',       c: '#0ea5e9' },
        { n: 'Sudah Buka',         c: '#3b82f6' },
        { n: 'Serah Terima',       c: '#8b5cf6' },
        { n: 'Sudah Verifikasi',   c: '#14b8a6' },
        { n: 'Selesai',            c: '#15803d' }
    ];
    var BELUM = 0, HANGUS = 1;
    var DIMS = { toko: 'Toko', mp: 'Marketplace', kurir: 'Kurir' };
    var LIMIT = 10;
    var cells = [], segera = [], daftarBuka = false, tokoMp = {}, info = { hangus: 30, segera: 25 };
    var F = { mp: null, kurir: null, toko: null, stage: null };
    var dim = 'toko', cari = '', semua = false, urut = null, naik = false, periode = 'tahun', reqAktif = null, sudahAda = false;

    var $d = function (id) { return document.getElementById(id); };
    var fmt = function (n) { return Math.round(n).toLocaleString('id-ID'); };
    var rp = function (n) { return 'Rp ' + fmt(n); };
    var persen = function (n, t) {
        var p = t ? n / t * 100 : 0;
        if (p > 0 && p < 0.1) return '<0,1%';
        return p.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
    };
    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function tgl(d) { var m = d.getMonth() + 1, h = d.getDate(); return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (h < 10 ? '0' : '') + h; }

    function rentang() {
        var now = new Date(), a = new Date();
        if (periode === 'tahun') a = new Date(now.getFullYear(), 0, 1);
        else if (periode === 'semua') a = new Date(2000, 0, 1);
        else a.setDate(a.getDate() - (parseInt(periode, 10) - 1));
        return { start: tgl(a), end: tgl(now) };
    }

    // ---------------------------------------------------------------- data
    function muat(segarkan) {
        var r = rentang();
        if (reqAktif) reqAktif.abort();
        $('#drb').addClass('drb-muat');
        $d('drb_err').hidden = true;
        $d('drb_muatan').hidden = false;
        $('#drb_segar').prop('disabled', true).text('Menghitung…');
        var req = reqAktif = $.ajax({
            url: BASE + 'retur/get-dashboard-retur-new', type: 'POST', dataType: 'text', timeout: 600000,
            data: { start_date: r.start, end_date: r.end, segarkan: segarkan ? '1' : '0' }
        });
        req.done(function (txt) {
            var j;
            try { j = JSON.parse(txt); } catch (e) { return galat('Balasan server bukan JSON. Balasan mentah:\n' + String(txt).substring(0, 1500)); }
            if (!j.ok) return galat(j.error || 'Gagal memuat dashboard.');
            var K = j.kamus;
            cells = j.sel.map(function (c) {
                return { mp: K.mp[c[0]], kurir: K.kurir[c[1]], raw: K.raw[c[2]], toko: K.toko[c[3]], st: c[4],
                         n: c[5], nilai: c[6], pcs: c[7], sn: c[8], snilai: c[9], tn: c[10] };
            });
            segera = j.segera.map(function (s) {
                return { resi: s[0], pesanan: s[1], mp: s[2], kurir: s[3], toko: s[4], tanggal: s[5], sumber: s[6], umur: s[7], pcs: s[8], nilai: s[9] };
            });
            tokoMp = {};
            cells.forEach(function (c) { if (!(c.toko in tokoMp)) tokoMp[c.toko] = c.mp; });
            info = { hangus: j.hangus_hari, segera: j.segera_hari };
            $d('drb_sub').textContent = 'Tanggal tahap ' + j.start.split('-').reverse().join('/') + ' – ' + j.end.split('-').reverse().join('/') + ' · dihitung pukul ' + j.waktu;
            // buang filter yang tidak ada lagi di data periode ini
            Object.keys(DIMS).forEach(function (k) { if (F[k] && !cells.some(function (c) { return c[k] === F[k]; })) F[k] = null; });
            sudahAda = true;
            render();
        }).fail(function (xhr, st) {
            if (st === 'abort') return;
            galat('Gagal menghubungi server (' + st + '). ' + (xhr.responseText ? String(xhr.responseText).substring(0, 800) : ''));
        }).always(function () {
            if (req !== reqAktif) return;   // permintaan lama yang dibatalkan: yang baru masih berjalan
            $d('drb_muatan').hidden = true;
            if (sudahAda) $('#drb').removeClass('drb-muat');
            $('#drb_segar').prop('disabled', false).text('Segarkan');
        });
    }
    function galat(pesan) {
        // Angka periode lama tidak boleh tampil seolah milik periode yang baru diminta.
        cells = []; segera = []; sudahAda = false;
        $('#drb .drb-isi, #drb_catatan, #drb_chips, #drb_daftar').prop('hidden', true);
        $d('drb_sub').textContent = 'Data belum berhasil dimuat';
        $('#drb_err').text(pesan).prop('hidden', false);
    }

    // abaikan = dimensi filter yang tidak ikut diterapkan (daftar pilihannya harus tetap lengkap)
    function rows(abaikan) {
        return cells.filter(function (c) {
            for (var k in DIMS) if (abaikan !== k && F[k] && c[k] !== F[k]) return false;
            return abaikan === 'stage' || F.stage === null || c.st === F.stage;
        });
    }
    function rekap(list) {
        var a = { n: 0, nilai: 0, pcs: 0, sn: 0, snilai: 0, tn: 0, belum: 0, belumRp: 0, hangus: 0, hangusRp: 0 };
        list.forEach(function (c) {
            a.n += c.n; a.nilai += c.nilai; a.pcs += c.pcs; a.sn += c.sn; a.snilai += c.snilai; a.tn += c.tn;
            if (c.st === BELUM) { a.belum += c.n; a.belumRp += c.nilai; }
            if (c.st === HANGUS) { a.hangus += c.n; a.hangusRp += c.nilai; }
        });
        return a;
    }

    // ---------------------------------------------------------------- 1. kartu rupiah & 2. tahap
    function renderKartu() {
        var list = rows('stage');
        var per = TAHAP.map(function (s, i) { return rekap(list.filter(function (c) { return c.st === i; })); });
        var all = rekap(list);
        function gabung(idx) { return idx.reduce(function (a, i) { a.n += per[i].n; a.nilai += per[i].nilai; return a; }, { n: 0, nilai: 0 }); }
        var h = per[HANGUS], b = per[BELUM], pr = gabung([2, 3, 4]), tu = gabung([5, 6]);

        $d('k_hangus_rp').textContent = rp(h.nilai);
        $d('k_hangus_ket').textContent = fmt(h.n) + ' paket · ' + fmt(h.pcs) + ' pcs · belum diterima lebih dari ' + info.hangus + ' hari, hilang bila tidak kembali';
        $d('k_belum_rp').textContent = rp(b.nilai);
        $d('k_belum_ket').textContent = fmt(b.n) + ' paket · ' + fmt(b.pcs) + ' pcs masih ditunggu';
        $d('k_segera').hidden = !b.sn;
        $d('k_segera').innerHTML = fmt(b.sn) + ' paket (' + rp(b.snilai) + ') hangus dalam ' + (info.hangus - info.segera) + ' hari · <u>' + (daftarBuka ? 'tutup daftar' : 'lihat daftar') + '</u>';
        $d('k_segera').setAttribute('aria-expanded', daftarBuka);
        $d('k_proses_rp').textContent = rp(pr.nilai);
        $d('k_proses_ket').textContent = fmt(pr.n) + ' paket sudah diterima / dibuka / serah terima';
        $d('k_tuntas_rp').textContent = rp(tu.nilai);
        $d('k_tuntas_ket').textContent = fmt(tu.n) + ' paket (' + persen(tu.n, all.n) + ') terverifikasi atau selesai';
        $d('drb_catatan').textContent = 'Nilai = harga jual barang menurut Jubelio (bukan modal/HPP).' +
            (all.tn ? ' ' + fmt(all.tn) + ' paket tidak punya nilai, terhitung Rp 0.' : '');

        $d('drb_tot').textContent = fmt(all.n);
        var box = $d('drb_stages');
        if (!box.children.length) TAHAP.forEach(function (s, i) {
            var el = document.createElement('button');
            el.type = 'button'; el.className = 'drb-st'; el.style.setProperty('--c', s.c);
            el.onclick = function () { F.stage = F.stage === i ? null : i; urut = null; render(); };
            box.appendChild(el);
        });
        TAHAP.forEach(function (s, i) {
            var el = box.children[i];
            el.classList.toggle('on', F.stage === i);
            el.setAttribute('aria-pressed', F.stage === i);
            el.innerHTML = '<span class="nm"><span class="dot"></span>' + s.n + '</span><span class="v drb-num">' + fmt(per[i].n) +
                '</span><span class="p drb-num">' + persen(per[i].n, all.n) + '</span>';
        });
    }

    // ---------------------------------------------------------------- daftar paket hampir hangus
    function renderDaftar() {
        // Saringan Toko / Marketplace / Kurir sama dengan kartu; saringan tahap tidak berlaku (isinya selalu Belum Terima).
        var list = segera.filter(function (s) { for (var k in DIMS) if (F[k] && s[k] !== F[k]) return false; return true; });
        $d('drb_daftar').hidden = !daftarBuka || !list.length;
        if ($d('drb_daftar').hidden) return;
        list.sort(function (x, y) { return y.umur - x.umur || y.nilai - x.nilai || x.resi.localeCompare(y.resi); });
        var total = list.reduce(function (a, s) { a.pcs += s.pcs; a.nilai += s.nilai; return a; }, { pcs: 0, nilai: 0 });
        $d('drb_daftar_ket').textContent = fmt(list.length) + ' paket belum diterima, yang paling mendesak di atas.';
        var asal = { KIRIM: 'tgl kirim', ORDER: 'tgl pesan' };
        var html = '<table><thead><tr><th scope="col" class="no">#</th><th scope="col" class="kiri resi">No. resi</th><th scope="col" class="kiri">No. pesanan</th>' +
            '<th scope="col" class="kiri">Toko</th><th scope="col" class="kiri">Kurir</th><th scope="col">Dihitung sejak</th><th scope="col">Sisa waktu</th><th scope="col">Pcs</th><th scope="col">Nilai</th></tr></thead><tbody>';
        list.forEach(function (s, i) {
            var sisa = info.hangus - s.umur;
            html += '<tr><td class="no drb-num">' + (i + 1) + '</td><td class="kiri resi drb-num">' + esc(s.resi) + '</td><td class="kiri drb-num">' + esc(s.pesanan) + '</td>' +
                '<td class="kiri">' + esc(s.toko) + '<small>' + esc(s.mp) + '</small></td><td class="kiri">' + esc(s.kurir) + '</td>' +
                '<td class="drb-num">' + esc(s.tanggal.split('-').reverse().join('/')) + (asal[s.sumber] ? '<small title="Tanggal retur belum ada, umur dihitung dari tanggal ini">' + asal[s.sumber] + '</small>' : '') + '</td>' +
                '<td class="' + (sisa <= 1 ? 'kritis' : '') + '">' + (sisa <= 0 ? 'hari terakhir' : sisa + ' hari lagi') + '</td>' +
                '<td class="drb-num">' + fmt(s.pcs) + '</td><td class="drb-num">' + rp(s.nilai) + '</td></tr>';
        });
        html += '</tbody><tfoot><tr><td></td><td class="kiri resi">Total</td><td colspan="5"></td><td class="drb-num">' + fmt(total.pcs) + '</td><td class="drb-num">' + rp(total.nilai) + '</td></tr></tfoot></table>';
        $d('drb_daftar_isi').innerHTML = html;
    }

    // ---------------------------------------------------------------- 3. tabel
    function kolom() {
        // Tanpa saring tahap: kolom berfokus pada yang perlu ditindak. Disaring tahap: cukup angka tahap itu.
        if (F.stage === null) return [
            { k: 'n', t: 'Paket retur' }, { k: 'belum', t: 'Belum diterima' }, { k: 'belumRp', t: 'Nilai belum diterima', rp: true },
            { k: 'hangus', t: 'Hangus' }, { k: 'hangusRp', t: 'Kerugian hangus', rp: true, rugi: true }
        ];
        return [ { k: 'n', t: 'Paket' }, { k: 'pcs', t: 'Pcs' }, { k: 'nilai', t: 'Nilai', rp: true, rugi: F.stage === HANGUS } ];
    }

    function renderTabel() {
        var list = rows(dim), grup = {};
        list.forEach(function (c) { (grup[c[dim]] = grup[c[dim]] || []).push(c); });
        var kol = kolom();
        var kunci = urut === 'nama' || kol.some(function (x) { return x.k === urut; }) ? urut : (F.stage === null ? 'hangusRp' : 'nilai');
        var data = Object.keys(grup).map(function (nm) {
            var a = rekap(grup[nm]); a.nama = nm;
            var v = {}; grup[nm].forEach(function (c) { v[c.raw] = 1; }); a.varian = Object.keys(v);
            return a;
        });
        data.sort(function (x, y) {
            var s = kunci === 'nama' ? x.nama.localeCompare(y.nama) : x[kunci] - y[kunci] || x.n - y.n;
            return (naik ? s : -s) || x.nama.localeCompare(y.nama);
        });
        data.forEach(function (x, i) { x.rank = i + 1; });

        var q = cari.trim().toLowerCase();
        var cocok = q ? data.filter(function (x) { return x.nama.toLowerCase().indexOf(q) > -1; }) : data;
        var tampil = (q || semua) ? cocok : cocok.slice(0, LIMIT);
        // baris yang sedang dipakai menyaring tidak boleh tersembunyi
        if (F[dim] && !q) data.forEach(function (x) { if (x.nama === F[dim] && tampil.indexOf(x) < 0) tampil = tampil.concat(x); });

        var total = rekap(list);
        function th(k, label, kelas) {
            var aktif = kunci === k;
            return '<th scope="col" class="' + (kelas || '') + '"' + (aktif ? ' aria-sort="' + (naik ? 'ascending' : 'descending') + '"' : '') +
                '><button type="button" data-k="' + k + '">' + label + (aktif ? (naik ? ' ▲' : ' ▼') : '') + '</button></th>';
        }
        function sel(x, c, isTotal) {
            var v = x[c.k], kelas = 'drb-num' + (!v ? ' nol' : (c.rugi ? ' rugi' : ''));
            var isi = c.rp ? rp(v) : fmt(v);
            // porsi: bagian baris ini dari total kerugian hangus
            if (c.rugi) isi += '<span class="drb-porsi" title="Porsi dari total">' + (isTotal || !v ? '' : persen(v, total[c.k])) + '</span>';
            return '<td class="' + kelas + '">' + isi + '</td>';
        }
        var html = '<table><thead><tr><th scope="col" class="no">#</th>' + th('nama', DIMS[dim], 'kiri') +
            kol.map(function (c) { return th(c.k, c.t); }).join('') + '</tr></thead><tbody>';
        tampil.forEach(function (x) {
            var sub = '';
            if (dim === 'toko' && tokoMp[x.nama]) sub = '<small>' + esc(tokoMp[x.nama]) + '</small>';
            if (dim === 'kurir' && x.varian.length > 1) sub = '<small title="' + esc(x.varian.join(', ')) + '">' + x.varian.length + ' varian nama</small>';
            var on = F[dim] === x.nama;
            html += '<tr' + (on ? ' class="on"' : '') + '><td class="no drb-num">' + x.rank + '</td><td class="kiri"><button type="button" class="drb-nama" aria-pressed="' + on + '" data-n="' + esc(x.nama) + '">' +
                esc(x.nama) + '</button>' + sub + '</td>' + kol.map(function (c) { return sel(x, c); }).join('') + '</tr>';
        });
        html += '</tbody><tfoot><tr><td></td><td class="kiri">Total (' + data.length + ' ' + DIMS[dim].toLowerCase() + ')</td>' +
            kol.map(function (c) { return sel(total, c, true); }).join('') + '</tr></tfoot></table>';

        var box = $d('drb_tabel');
        var fokus = box.contains(document.activeElement) ? document.activeElement : null;
        var ingat = fokus ? (fokus.hasAttribute('data-k') ? ['data-k', fokus.getAttribute('data-k')] : ['data-n', fokus.getAttribute('data-n')]) : null;
        box.innerHTML = cocok.length ? html : '<div class="drb-kosong">' + (q ? 'Tidak ada nama yang memuat “' + esc(cari) + '”.' : 'Tidak ada retur untuk filter ini.') + '</div>';
        if (ingat) $(box).find('button').filter(function () { return this.getAttribute(ingat[0]) === ingat[1]; }).trigger('focus');

        var more = $d('drb_semua');
        more.hidden = !!q || data.length <= LIMIT;
        more.textContent = semua ? 'Tampilkan 10 teratas saja' : 'Tampilkan semua ' + data.length + ' ' + DIMS[dim].toLowerCase();
        $d('drb_ket').textContent = dim === 'kurir' ? 'Nama kurir yang memuat SPX, J&T, GoTo, JNE, Ninja, atau LEX ID digabung.'
            : (q ? cocok.length + ' cocok; nomor urut tetap peringkat keseluruhan.' : '');
    }

    function renderChips() {
        var box = $d('drb_chips'), items = [];
        if (F.stage !== null) items.push(['stage', 'Tahap: ' + TAHAP[F.stage].n]);
        Object.keys(DIMS).forEach(function (k) { if (F[k]) items.push([k, DIMS[k] + ': ' + F[k]]); });
        box.hidden = !items.length;
        box.innerHTML = '<span class="drb-cap">Disaring:</span>';
        items.forEach(function (it) {
            var c = document.createElement('span'); c.className = 'drb-chip';
            c.innerHTML = esc(it[1]) + '<button type="button" aria-label="Hapus filter ' + esc(it[1]) + '">×</button>';
            c.querySelector('button').onclick = function () { F[it[0]] = null; render(); };
            box.appendChild(c);
        });
        if (items.length) {
            var r = document.createElement('button'); r.type = 'button'; r.className = 'drb-link'; r.id = 'drb_reset'; r.textContent = 'Hapus semua filter';
            r.onclick = function () { F.mp = F.kurir = F.toko = F.stage = null; render(); };
            box.appendChild(r);
        }
    }

    function render() {
        $('#drb .drb-isi, #drb_catatan').prop('hidden', false);
        renderChips(); renderKartu(); renderDaftar(); renderTabel();
    }

    // ---------------------------------------------------------------- kendali
    function pilih(box, el) {
        $(box).find('button').removeClass('on').attr('aria-pressed', 'false');
        $(el).addClass('on').attr('aria-pressed', 'true');
    }
    $('#drb_periode button').on('click', function () {
        periode = $(this).data('v').toString(); pilih('#drb_periode', this); muat(false);
    });
    $('#drb_dim button').on('click', function () {
        dim = $(this).data('v'); cari = ''; semua = false; pilih('#drb_dim', this);
        $('#drb_q').val('').attr('placeholder', 'Cari nama ' + DIMS[dim].toLowerCase() + '…');
        if (sudahAda) renderTabel();
    });
    $('#drb_tabel').on('click', 'thead button', function () {
        var k = this.getAttribute('data-k');
        var aktif = $(this).parent().attr('aria-sort');
        naik = aktif ? aktif === 'descending' : k === 'nama';
        urut = k; renderTabel();
    });
    $('#drb_tabel').on('click', '.drb-nama', function () {
        var n = this.getAttribute('data-n'); F[dim] = F[dim] === n ? null : n; render();
    });
    $d('drb_q').oninput = function () { cari = this.value; if (sudahAda) renderTabel(); };
    $d('drb_semua').onclick = function () { semua = !semua; renderTabel(); };
    $d('drb_segar').onclick = function () { muat(true); };
    $d('k_segera').onclick = function () {
        daftarBuka = !daftarBuka; renderKartu(); renderDaftar();
        if (daftarBuka) { $d('drb_daftar').scrollIntoView({ block: 'nearest' }); $d('drb_daftar_judul').focus({ preventScroll: true }); }
    };
    $d('drb_daftar_tutup').onclick = function () { daftarBuka = false; renderKartu(); renderDaftar(); $d('k_segera').focus(); };

    muat(false);
});
</script>
