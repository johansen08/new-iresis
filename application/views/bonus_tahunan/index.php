<?php
// View menu Laporan -> Bonus Tahunan. Dimuat lewat AJAX (SPA); semua selector
// diawali #bt-root. Rekap disaring di browser, detail resi dan kesalahan disaring
// & dihalamankan di server. Dasar tata letak: docs/UIUX_BONUS_TAHUNAN.md.
if (!empty($akses_ditolak)) : ?>
<div class="row"><div class="col-md-12"><div class="panel panel-default">
  <div class="panel-heading"><h3 class="panel-title"><strong>Bonus Tahunan</strong></h3></div>
  <div class="panel-body"><div class="alert alert-danger" style="margin-bottom:0;">
    <i class="fa fa-lock"></i> Role akun Anda tidak punya akses ke menu ini. Minta admin membukanya lewat menu Access.
  </div></div>
</div></div></div>
<?php return; endif; ?>
<style>
  #bt-root { --line:#dde3ea; --muted:#4f5d6e; --brand:#1f4e78; --soft:#eaf1f8; --gold:#fff6c2; --goldline:#d9c233; --red:#a61b12; --h:34px; color:#17212d; padding:2px 0 8px; font-size:13px; }
  #bt-root * { box-sizing:border-box; }
  #bt-root button { font-family:inherit; }
  #bt-root :focus-visible { outline:3px solid #f59f00; outline-offset:1px; }
  #bt-root .sr { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
  #bt-root .card { background:#fff; border:1px solid var(--line); border-radius:10px; }
  #bt-root .info { font-size:12px; color:var(--muted); }
  #bt-root .push { margin-left:auto; }
  #bt-root .btn2 { display:inline-flex; align-items:center; justify-content:center; gap:6px; min-height:var(--h); min-width:var(--h); border:1px solid var(--line); background:#fff; border-radius:8px; padding:0 12px; font-weight:600; font-size:13px; cursor:pointer; color:#17212d; text-decoration:none; }
  #bt-root .btn2:hover { background:var(--soft); }
  #bt-root .btn2.pri { background:var(--brand); border-color:var(--brand); color:#fff; }
  #bt-root .btn2.on { border-color:var(--brand); color:var(--brand); }
  #bt-root .btn2:disabled { opacity:.45; cursor:not-allowed; }
  #bt-root .link { display:inline-flex; align-items:center; border:0; background:none; padding:0 4px; min-height:32px; min-width:32px; color:var(--brand); font-weight:700; cursor:pointer; text-align:left; }
  #bt-root .ctl { min-height:var(--h); border:1px solid #c3ccd6; border-radius:8px; padding:0 10px; font-size:13px; background:#fff; color:#17212d; }
  #bt-root .badge2 { display:inline-block; min-width:18px; padding:1px 5px; border-radius:99px; background:var(--brand); color:#fff; font-size:11px; font-weight:700; line-height:16px; text-align:center; }

  /* kepala & ringkasan */
  #bt-root .head { display:flex; flex-wrap:wrap; align-items:center; gap:8px 10px; margin-bottom:8px; }
  #bt-root .head h2 { margin:0; font-size:19px; font-weight:700; }
  #bt-root .sum { display:grid; grid-template-columns:1.25fr 1fr 1fr .6fr; margin-bottom:8px; overflow:hidden; }
  #bt-root .sum > div { padding:6px 16px; border-left:1px solid var(--line); }
  #bt-root .sum > div:first-child { border-left:0; background:var(--gold); box-shadow:inset 4px 0 0 var(--goldline); }
  #bt-root .sum span.judul { display:block; font-size:11px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; color:var(--muted); }
  #bt-root .sum b.angka { display:block; font-size:19px; line-height:1.3; font-variant-numeric:tabular-nums; }
  #bt-root .sum div:first-child b.angka { font-size:28px; line-height:1.15; }
  #bt-root .sum small { display:block; font-size:12px; color:var(--muted); }
  #bt-root .minus { color:var(--red); }

  /* tab */
  #bt-root .bt-tabs { display:flex; gap:2px; overflow-x:auto; margin:0; padding:0 0 0 2px; }
  #bt-root .bt-tabs button { flex:0 0 auto; min-height:36px; border:1px solid var(--line); border-bottom:0; background:#e9eef3; padding:0 14px; border-radius:8px 8px 0 0; font-weight:600; color:var(--muted); cursor:pointer; }
  #bt-root .bt-tabs button[aria-selected=true] { background:#fff; color:var(--brand); box-shadow:inset 0 3px 0 var(--brand); }
  #bt-root .panel2 { border-top-left-radius:0; }

  /* toolbar */
  #bt-root .bar { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:8px 10px; border-bottom:1px solid var(--line); }
  #bt-root .cari { flex:1 1 220px; max-width:320px; }
  #bt-root .seg { display:inline-flex; flex-wrap:wrap; border:1px solid var(--line); border-radius:8px; overflow:hidden; }
  #bt-root .seg button { border:0; border-left:1px solid var(--line); background:#fff; min-height:32px; padding:0 11px; font-size:12.5px; font-weight:600; cursor:pointer; color:#17212d; }
  #bt-root .seg button:first-child { border-left:0; }
  #bt-root .seg button[aria-pressed=true] { background:var(--brand); color:#fff; }
  #bt-root .chips { display:flex; flex-wrap:wrap; gap:6px; }
  #bt-root .chips:not(:empty) { padding:6px 10px; border-bottom:1px solid var(--line); }
  #bt-root .chip { min-height:32px; border:0; background:var(--soft); color:var(--brand); border-radius:99px; padding:0 12px; font-size:12px; font-weight:600; cursor:pointer; }
  #bt-root .chip.semua { background:none; text-decoration:underline; }

  /* panel melayang: filter, periode, unduhan */
  #bt-root .anchor { position:relative; }
  #bt-root .pop { position:absolute; z-index:40; top:calc(100% + 4px); left:0; background:#fff; border:1px solid #c3ccd6; border-radius:12px; box-shadow:0 14px 36px rgba(16,24,40,.22); text-align:left; }
  #bt-root .pop.kanan { left:auto; right:0; }
  #bt-root .pop-head { display:flex; align-items:center; justify-content:space-between; padding:6px 10px 6px 12px; border-bottom:1px solid var(--line); font-weight:700; }
  #bt-root .pop-foot { display:flex; gap:8px; justify-content:flex-end; padding:8px 10px; border-top:1px solid var(--line); }
  #bt-root .pop-foot .kiri { margin-right:auto; }
  #bt-root .fpanel { width:540px; }
  #bt-root .fbody { display:flex; height:260px; }
  #bt-root .fkat { flex:0 0 190px; overflow:auto; background:#f5f7fa; border-right:1px solid var(--line); padding:6px; }
  #bt-root .fkat button { display:flex; width:100%; min-height:36px; align-items:center; justify-content:space-between; gap:6px; border:0; background:none; border-radius:8px; padding:0 10px; text-align:left; font-weight:600; cursor:pointer; color:#17212d; }
  #bt-root .fkat button[aria-selected=true] { background:#fff; color:var(--brand); box-shadow:0 1px 3px rgba(16,24,40,.12); }
  #bt-root .fops { flex:1; overflow:auto; padding:8px 10px; }
  #bt-root .fops .ctl { width:100%; margin-bottom:6px; }
  #bt-root .fops label.opsi { display:flex; gap:9px; align-items:center; min-height:32px; margin:0; padding:2px 6px; border-radius:6px; font-weight:400; cursor:pointer; }
  #bt-root .fops label.opsi:hover { background:var(--soft); }
  #bt-root .fops input[type=checkbox], #bt-root .fops input[type=radio] { width:17px; height:17px; margin:0; flex:0 0 auto; }
  #bt-root .ppanel { width:320px; }
  #bt-root .pintas { display:flex; flex-wrap:wrap; gap:6px; padding:8px 10px 0; }
  #bt-root .kisi { display:grid; grid-template-columns:repeat(4,1fr); gap:6px; padding:8px 10px; }
  #bt-root .kisi button, #bt-root .kal button { min-height:34px; border:1px solid var(--line); background:#fff; border-radius:7px; font-size:12.5px; cursor:pointer; color:#17212d; }
  #bt-root .kisi button small { display:block; font-size:10px; color:var(--muted); line-height:1.1; }
  #bt-root .kisi button[aria-pressed=true], #bt-root .kal button[aria-pressed=true] { background:var(--brand); border-color:var(--brand); color:#fff; }
  #bt-root .kisi button[aria-pressed=true] small { color:#dbe7f3; }
  #bt-root .kal { display:grid; grid-template-columns:repeat(7,1fr); gap:3px; padding:0 10px 8px; }
  #bt-root .kal i { font-style:normal; text-align:center; font-size:11px; font-weight:700; color:var(--muted); }
  #bt-root .kal button { min-height:32px; padding:0; }
  #bt-root .kal button.antara { background:var(--soft); border-color:var(--soft); }
  #bt-root .kal button:disabled { opacity:.3; cursor:not-allowed; }
  #bt-root .sub { padding:6px 12px 4px; border-top:1px solid var(--line); font-size:12px; color:var(--muted); }
  #bt-root .upanel { width:360px; }
  #bt-root .berkas { display:flex; gap:10px; align-items:center; padding:10px 12px; border-bottom:1px solid var(--line); }
  #bt-root .berkas div { flex:1; }

  /* dialog */
  #bt-root .tirai { position:fixed; top:0; right:0; bottom:0; left:0; z-index:1100; background:rgba(16,24,40,.45); display:flex; align-items:center; justify-content:center; padding:16px; }
  #bt-root .tirai[hidden], #bt-root .pop[hidden], #bt-root .badge2[hidden] { display:none; }
  #bt-root .dialog { width:420px; max-width:100%; background:#fff; border-radius:12px; padding:18px; }
  #bt-root .dialog h3 { margin:0 0 8px; font-size:16px; font-weight:700; }

  /* tabel */
  #bt-root .wrap { overflow:auto; min-height:240px; }
  #bt-root table { width:100%; border-collapse:separate; border-spacing:0; font-size:12.5px; }
  #bt-root th { position:sticky; top:0; z-index:2; height:32px; background:var(--brand); color:#fff; text-transform:uppercase; font-size:11px; padding:0 7px; white-space:nowrap; text-align:left; }
  #bt-root thead tr:nth-child(2) th { top:32px; }
  #bt-root th.grup { text-align:center; border-left:1px solid rgba(255,255,255,.4); }
  #bt-root th.r { text-align:right; }
  #bt-root th button { border:0; background:none; color:inherit; font:inherit; text-transform:inherit; min-height:32px; min-width:32px; padding:0; cursor:pointer; }
  #bt-root td { height:34px; padding:1px 7px; border-bottom:1px solid var(--line); white-space:nowrap; vertical-align:middle; }
  #bt-root td.sku { white-space:normal; min-width:170px; max-width:260px; }
  #bt-root td small { display:block; color:var(--muted); font-size:11px; }
  #bt-root td .link small { display:inline; }
  #bt-root .r { text-align:right; font-variant-numeric:tabular-nums; }
  #bt-root .g { border-left:1px solid var(--line); }
  #bt-root .nol { color:#66758a; }
  #bt-root tbody tr:hover td { background:#f3f7fb; }
  #bt-root td.bersih { background:#fffbe3; font-weight:700; }
  #bt-root tfoot td { position:sticky; bottom:0; background:var(--gold); font-weight:700; border-top:1px solid var(--goldline); z-index:1; }
  #bt-root .kunci { position:sticky; left:0; background:#fff; z-index:1; box-shadow:1px 0 0 var(--line); }
  #bt-root th.kunci { background:var(--brand); z-index:4; }
  #bt-root tfoot td.kunci { background:var(--gold); z-index:3; }
  #bt-root .salah { color:var(--red); text-decoration:underline; justify-content:flex-end; }
  #bt-root .tag { display:inline-block; border-radius:5px; padding:1px 7px; font-size:11px; font-weight:700; }
  #bt-root .tag.ya { background:#ddf3e5; color:#0f5c30; }
  #bt-root .tag.tdk { background:#eceff3; color:#445163; }
  #bt-root .kosong { text-align:center; padding:36px 16px; color:var(--muted); white-space:normal; }
  #bt-root .ket td { white-space:normal; height:auto; padding:7px 10px; }
  #bt-root .ket td:first-child { width:230px; font-weight:700; }
  #bt-root .skel td span { display:block; height:11px; border-radius:6px; background:#e8edf3; }
  #bt-root .kaki { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:6px 10px; border-top:1px solid var(--line); }
  #bt-root .kaki .hal { margin-left:auto; display:flex; flex-wrap:wrap; gap:4px; align-items:center; }
  #bt-root .muat { opacity:.45; pointer-events:none; }
  #bt-root .proses { padding:8px 14px; margin-bottom:8px; }
  #bt-root .progres { height:8px; background:var(--soft); border-radius:99px; overflow:hidden; margin:5px 0 2px; }
  #bt-root .progres i { display:block; height:100%; width:0; background:var(--brand); transition:width .4s; }
  #bt-root .galat { background:#fdecec; border:1px solid #f0b4b4; color:#84160f; border-radius:10px; padding:8px 14px; margin-bottom:8px; }

  @media (pointer:coarse) { #bt-root { --h:44px; } #bt-root .link, #bt-root .chip { min-height:40px; } }
  @media (max-width:768px) {
    #bt-root .sum { grid-template-columns:1fr 1fr; }
    #bt-root .sum > div:nth-child(3) { border-left:0; border-top:1px solid var(--line); }
    #bt-root .sum > div:nth-child(4) { border-top:1px solid var(--line); }
    #bt-root .push { margin-left:0; }
    #bt-root .pop { position:fixed; left:8px; right:8px; top:auto; bottom:8px; width:auto; max-height:85vh; overflow:auto; }
    #bt-root .fkat { flex-basis:132px; }
    #bt-root .kaki .hal { margin-left:0; }
  }
</style>

<div id="bt-root">
  <div class="head">
    <h2><i class="fa fa-trophy" aria-hidden="true"></i> Bonus Tahunan</h2>
    <label class="sr" for="bt-tahun">Tahun</label>
    <select class="ctl" id="bt-tahun">
      <?php foreach ($daftar_tahun as $t) : ?><option value="<?= (int) $t ?>">Tahun <?= (int) $t ?></option><?php endforeach; ?>
    </select>
    <span class="info" id="bt-info"></span>
    <span class="push"></span>
    <button type="button" class="btn2" id="bt-proses"><i class="fa fa-refresh" aria-hidden="true"></i> Proses Data</button>
    <div class="anchor">
      <button type="button" class="btn2 pri" id="bt-export" data-pop="unduh" aria-haspopup="dialog" aria-expanded="false" disabled><i class="fa fa-download" aria-hidden="true"></i> Unduh Excel <i class="fa fa-caret-down" aria-hidden="true"></i></button>
      <div class="pop kanan upanel" id="pop-unduh" role="dialog" aria-label="Unduh Excel" hidden></div>
    </div>
  </div>

  <div class="card proses" id="bt-jalan" style="display:none" role="status">
    <strong id="bt-tahap">Menyiapkan</strong> <span class="info" id="bt-waktu"></span>
    <div class="progres"><i id="bt-bar"></i></div>
    <div class="info">Halaman boleh ditinggal. Data lama tetap dapat dipakai sampai proses selesai.</div>
  </div>
  <div class="galat" id="bt-galat" style="display:none" role="alert"></div>

  <div class="card kosong" id="bt-kosong"><div id="bt-kosong-teks">Memuat…</div></div>

  <div id="bt-isi" style="display:none">
    <div class="card sum" aria-live="polite">
      <div><span class="judul">Total Bersih</span><b class="angka" id="k-bersih">0</b><small id="k-bersih-s"></small></div>
      <div><span class="judul">Picking Bersih</span><b class="angka" id="k-pick">0</b><small id="k-pick-s"></small></div>
      <div><span class="judul">Packing Bersih</span><b class="angka" id="k-pack">0</b><small id="k-pack-s"></small></div>
      <div><span class="judul">Karyawan</span><b class="angka" id="k-orang">0</b><small id="k-orang-s"></small></div>
    </div>

    <div class="bt-tabs" role="tablist" aria-label="Tampilan laporan">
      <button type="button" role="tab" data-tab="rekap">Rekap</button>
      <button type="button" role="tab" data-tab="bulan">Rekap per Bulan</button>
      <button type="button" role="tab" data-tab="salah">Kesalahan</button>
      <button type="button" role="tab" data-tab="detail">Detail Resi</button>
      <button type="button" role="tab" data-tab="ket">Keterangan</button>
    </div>
    <div class="card panel2" role="tabpanel">
      <div class="bar" id="bt-toolbar">
        <label class="sr" for="bt-cari">Cari</label>
        <input type="search" class="ctl cari" id="bt-cari">
        <div class="anchor">
          <button type="button" class="btn2" id="bt-tfilter" data-pop="filter" aria-haspopup="dialog" aria-expanded="false"><i class="fa fa-filter" aria-hidden="true"></i> Filter <span class="badge2" id="bt-nfilter" hidden></span></button>
          <div class="pop fpanel" id="pop-filter" role="dialog" aria-label="Filter" hidden></div>
        </div>
        <div class="anchor">
          <button type="button" class="btn2" id="bt-tperiode" data-pop="periode" aria-haspopup="dialog" aria-expanded="false"><i class="fa fa-calendar" aria-hidden="true"></i> <span id="bt-lperiode">Setahun</span> <i class="fa fa-caret-down" aria-hidden="true"></i></button>
          <div class="pop ppanel" id="pop-periode" role="dialog" aria-label="Pilih periode" hidden></div>
        </div>
        <span class="push info" id="bt-lmode">Tampilkan</span>
        <div class="seg" id="bt-mode" role="group" aria-label="Angka yang ditampilkan">
          <button type="button" data-mode="bersih">Bersih</button><button type="button" data-mode="kotor">Kotor</button><button type="button" data-mode="pick">Picking</button><button type="button" data-mode="pack">Packing</button><button type="button" data-mode="salah">Kesalahan</button>
        </div>
      </div>
      <div class="chips" id="bt-chips"></div>
      <div class="wrap" id="bt-wrap"><table id="bt-tabel"></table></div>
      <div class="kaki" id="bt-kaki">
        <span id="bt-jumlah" role="status"></span>
        <span class="hal">
          <label class="sr" for="bt-per">Baris per halaman</label>
          <select class="ctl" id="bt-per"><option value="25">25 baris</option><option value="50" selected>50 baris</option><option value="100">100 baris</option><option value="200">200 baris</option></select>
          <button type="button" class="btn2" data-hal="awal" aria-label="Halaman pertama">&laquo;</button>
          <button type="button" class="btn2" data-hal="mundur" aria-label="Halaman sebelumnya">&lsaquo;</button>
          <span id="bt-hal"></span>
          <button type="button" class="btn2" data-hal="maju" aria-label="Halaman berikutnya">&rsaquo;</button>
          <button type="button" class="btn2" data-hal="akhir" aria-label="Halaman terakhir">&raquo;</button>
        </span>
      </div>
    </div>
  </div>

  <div class="tirai" id="bt-tirai" hidden>
    <div class="dialog" role="alertdialog" aria-modal="true" aria-labelledby="bt-djudul" aria-describedby="bt-disi">
      <h3 id="bt-djudul">Proses ulang data?</h3>
      <p id="bt-disi"></p>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" class="btn2" id="bt-dbatal">Batal</button>
        <button type="button" class="btn2 pri" id="bt-djalan">Jalankan</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var $root = $('#bt-root');
  var URL = '<?= base_url('bonus-tahunan') ?>';
  var BULAN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  var SGKT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  var CARI = { rekap: 'Cari nama atau no absen…', bulan: 'Cari nama atau no absen…', salah: 'Cari no resi, no pesanan, SKU…', detail: 'Cari no resi, no pesanan, SKU…' };

  var rekap = null, ket = [], berkas = {}, proses = {}, POIN = 50;
  var tab = 'rekap', mode = 'bersih', urut = { k: 'absen', d: 1 }, per = 50, nHal = 1;
  var xhr = null, tunda = null, jamProses = null, popAktif = null;
  var cari, hal, filter, bulan, rentang, draf, kategori;

  function awal() {
    cari = { rekap: '', salah: '', detail: '' };
    hal = { rekap: 1, bulan: 1, salah: 1, detail: 1 };
    filter = { rekap: kosongFilter('rekap'), salah: kosongFilter('salah'), detail: kosongFilter('detail') };
    bulan = { rekap: [], salah: 0, detail: 12 };
    rentang = { dari: 0, sampai: 0 };
  }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function num(n) { return Number(n).toLocaleString('id-ID'); }
  function dua(n) { return (n < 10 ? '0' : '') + n; }
  function hidup() { return $.contains(document.documentElement, $root[0]); }   // FALSE bila sudah pindah menu
  function tanggal(s) { return s ? s.substr(8, 2) + '/' + s.substr(5, 2) + '/' + s.substr(0, 4) : ''; }
  function jam(s) { return s ? s.substr(11, 5) : ''; }
  function mb(b) { return b > 1048576 ? num(Math.round(b / 1048576)) + ' MB' : num(Math.round(b / 1024)) + ' KB'; }
  function galat(teks) { $('#bt-galat').text(teks || '').toggle(!!teks); }
  function kunci() { return tab === 'bulan' ? 'rekap' : tab; }   // Rekap & Rekap per Bulan berbagi filter

  // ------------------------------------------------------------ definisi filter
  function opsiOrang() { return rekap.orang.map(function (o) { return [o.nama + '|' + o.absen, o.nama + ' (' + o.absen + ')']; }); }
  function sama(a) { return a.map(function (s) { return [s, s]; }); }
  var DEF = {
    rekap: [
      { k: 'jab', j: 'Jabatan', t: 'banyak', o: function () { var u = {}; rekap.orang.forEach(function (o) { o.jab.split(' / ').forEach(function (x) { if (x) { u[x] = 1; } }); }); return sama(Object.keys(u).sort()); } },
      { k: 'peran', j: 'Kontribusi', t: 'satu', o: function () { return [['', 'Semua'], ['keduanya', 'Picking dan packing'], ['pick', 'Hanya picking'], ['pack', 'Hanya packing']]; } },
      { k: 'ada', j: 'Kesalahan', t: 'satu', o: function () { return [['', 'Semua'], ['ada', 'Ada kesalahan'], ['bersih', 'Tanpa kesalahan']]; } },
      { k: 'min', j: 'Minimal bersih', t: 'angka' }
    ],
    salah: [
      { k: 'orang', j: 'Karyawan', t: 'banyak', o: opsiOrang },
      { k: 'jenis', j: 'Jenis', t: 'satu', o: function () { return [['', 'Picker dan packer'], ['PICKER', 'Picker'], ['PACKER', 'Packer']]; } },
      { k: 'tipe', j: 'Tipe kesalahan', t: 'banyak', o: function () { return sama(rekap.tipe_kesalahan); } },
      { k: 'dipotong', j: 'Status potongan', t: 'satu', o: function () { return [['', 'Semua'], ['YA', 'Dipotong'], ['TIDAK', 'Tidak dipotong']]; } }
    ],
    detail: [
      { k: 'orang', j: 'Karyawan', t: 'banyak', o: opsiOrang },
      { k: 'peran', j: 'Peran karyawan', t: 'satu', o: function () { return [['', 'Picker atau packer'], ['pick', 'Sebagai picker'], ['pack', 'Sebagai packer']]; } },
      { k: 'status_pick', j: 'Status picking', t: 'banyak', o: function () { return sama(rekap.status.pick); } },
      { k: 'status_pack', j: 'Status packing', t: 'banyak', o: function () { return sama(rekap.status.pack); } },
      { k: 'hitung', j: 'Dihitung', t: 'banyak', o: function () { return [['pick', 'Dihitung picking'], ['pack', 'Dihitung packing'], ['tidak', 'Tidak dihitung']]; } },
      { k: 'sku', j: 'Jumlah SKU', t: 'satu', o: function () { return [['', 'Semua'], ['1', '1 SKU'], ['multi', 'Lebih dari 1 SKU']]; } }
    ]
  };
  function kosongFilter(t) {
    var f = {};
    ({ rekap: ['jab', 'peran:', 'ada:', 'min:'], salah: ['orang', 'jenis:', 'tipe', 'dipotong:'], detail: ['orang', 'peran:', 'status_pick', 'status_pack', 'hitung', 'sku:'] })[t].forEach(function (k) {
      if (k.slice(-1) === ':') { f[k.slice(0, -1)] = ''; } else { f[k] = []; }
    });
    return f;
  }
  function defDari(k, nama) { return DEF[k].filter(function (x) { return x.k === nama; })[0]; }
  function terpakai(def, v) { return def.t === 'banyak' ? v.length : (v === '' ? 0 : 1); }

  // ------------------------------------------------------------ muat data
  function muat() {
    galat('');
    $('#bt-isi').addClass('muat');
    $.ajax({ url: URL + '/get-data', data: { tahun: $('#bt-tahun').val() }, dataType: 'json', cache: false })
      .done(function (res) {
        if (!hidup()) { return; }
        $('#bt-isi').removeClass('muat');
        if (res.code !== 200) { $('#bt-kosong').hide(); galat(res.message); return; }
        rekap = res.data.rekap || null; ket = res.data.ket || []; berkas = res.data.berkas || {}; proses = res.data.proses || {};
        tampilkan();
        pantau(proses);
      })
      .fail(function () {
        if (!hidup()) { return; }
        $('#bt-isi').removeClass('muat'); $('#bt-kosong').hide();
        galat('Data gagal dimuat. Periksa koneksi atau masuk ulang, lalu buka menu ini lagi.');
      });
  }

  function tampilkan() {
    var ada = !!rekap;
    $('#bt-isi').toggle(ada); $('#bt-kosong').toggle(!ada);
    $('#bt-export').prop('disabled', !(ada && berkas.lengkap && berkas.rekap));
    if (!ada) {
      $('#bt-kosong-teks').html('Data tahun ' + esc($('#bt-tahun').val()) + ' belum diproses.<br>Klik <b>Proses Data</b> di kanan atas. Sebaiknya di luar jam sibuk.');
      $('#bt-info').text('');
      return;
    }
    POIN = rekap.poin;
    awal();
    rekap.jumlah_detail.forEach(function (c, i) { if (c) { bulan.detail = i + 1; } });
    $('#bt-info').text('Tanggal pesan ' + tanggal(rekap.dari) + ' – ' + tanggal(rekap.sampai) + ' · diproses ' + tanggal(rekap.dibuat) + ' ' + jam(rekap.dibuat));
    gambar();
  }

  // ------------------------------------------------------------ hitungan rekap
  function jumlah(a) { var t = 0, i; for (i = 0; i < 12; i++) { if (!bulan.rekap.length || bulan.rekap.indexOf(i + 1) > -1) { t += a[i]; } } return t; }
  function hitung(o) {
    var x = { nama: o.nama, absen: o.absen, jab: o.jab, o: o, pick: jumlah(o.pick), sp: jumlah(o.salah_pick), pack: jumlah(o.pack), sk: jumlah(o.salah_pack) };
    x.mp = x.sp * POIN; x.mk = x.sk * POIN;
    x.bp = x.pick - x.mp; x.bk = x.pack - x.mk;
    x.kotor = x.pick + x.pack; x.minus = x.mp + x.mk; x.bersih = x.kotor - x.minus;
    return x;
  }
  var KOLOM = [['pick', 'Resi'], ['sp', 'Salah'], ['mp', 'Minus'], ['bp', 'Bersih'], ['pack', 'Resi'], ['sk', 'Salah'], ['mk', 'Minus'], ['bk', 'Bersih'], ['kotor', 'Kotor'], ['minus', 'Minus'], ['bersih', 'Bersih']];
  var AWAL_GRUP = { pick: 1, pack: 1, kotor: 1 };
  function total(list) {
    var t = {};
    KOLOM.forEach(function (c) { t[c[0]] = 0; });
    list.forEach(function (x) { KOLOM.forEach(function (c) { t[c[0]] += x[c[0]]; }); });
    return t;
  }
  function tersaring() {
    var f = filter.rekap, q = cari.rekap.toLowerCase(), min = parseInt(f.min, 10);
    var list = rekap.orang.map(hitung).filter(function (x) {
      if (q && x.nama.toLowerCase().indexOf(q) < 0 && x.absen.indexOf(q) < 0) { return false; }
      if (f.jab.length && !x.jab.split(' / ').some(function (j) { return f.jab.indexOf(j) > -1; })) { return false; }
      if (f.peran === 'keduanya' && !(x.pick > 0 && x.pack > 0)) { return false; }
      if (f.peran === 'pick' && !(x.pick > 0 && x.pack === 0)) { return false; }
      if (f.peran === 'pack' && !(x.pack > 0 && x.pick === 0)) { return false; }
      if ((f.ada === 'ada' && !(x.sp + x.sk)) || (f.ada === 'bersih' && (x.sp + x.sk))) { return false; }
      return isNaN(min) || x.bersih >= min;
    });
    var k = urut.k, d = urut.d;
    list.sort(function (a, b) {
      var va, vb;
      if (/^b\d+$/.test(k)) { va = nilaiBulan(a, +k.slice(1)); vb = nilaiBulan(b, +k.slice(1)); }
      else if (k === 'absen') { va = parseInt(a.absen, 10) || 1e9; vb = parseInt(b.absen, 10) || 1e9; }
      else { va = a[k]; vb = b[k]; }
      return va < vb ? -d : (va > vb ? d : a.nama.localeCompare(b.nama));
    });
    return list;
  }
  function nilaiBulan(x, m) {
    var o = x.o;
    if (mode === 'pick') { return o.pick[m]; }
    if (mode === 'pack') { return o.pack[m]; }
    if (mode === 'kotor') { return o.pick[m] + o.pack[m]; }
    if (mode === 'salah') { return o.salah_pick[m] + o.salah_pack[m]; }
    return o.pick[m] + o.pack[m] - POIN * (o.salah_pick[m] + o.salah_pack[m]);
  }

  // ------------------------------------------------------------ bagian tabel
  function th(k, teks, kelas, extra) {
    var aktif = urut.k === k;
    return '<th class="' + (kelas || '') + '"' + (extra || '') + (aktif ? ' aria-sort="' + (urut.d > 0 ? 'ascending' : 'descending') + '"' : '') + '><button type="button" data-urut="' + k + '" title="Urutkan">' + teks +
      (aktif ? ' <i class="fa fa-caret-' + (urut.d > 0 ? 'up' : 'down') + '" aria-hidden="true"></i>' : '') + '</button></th>';
  }
  function namaSel(x) { return '<button type="button" class="link nama" data-orang="' + esc(x.nama + '|' + x.absen) + '" title="Lihat detail resi">' + esc(x.nama) + '</button>'; }
  function salahSel(x, n, jenis) {
    return n ? '<button type="button" class="link salah" data-orang="' + esc(x.nama + '|' + x.absen) + '" data-jenis="' + jenis + '" title="Lihat daftar kesalahan">' + num(n) + '</button>' : '<span class="nol">–</span>';
  }
  function angka(v, kosongkan) { return kosongkan && !v ? '<span class="nol">–</span>' : num(v); }
  function barisKosong(kolom, teks) {
    return '<tr><td colspan="' + kolom + '" class="kosong">' + teks + '<br><button type="button" class="btn2" data-bersihkan="1">Hapus pencarian dan filter</button></td></tr>';
  }
  function potong(list) {
    var n = Math.max(1, Math.ceil(list.length / per));
    if (hal[tab] > n) { hal[tab] = n; }
    var a = (hal[tab] - 1) * per;
    kaki(list.length, n, a, Math.min(a + per, list.length), rekap.orang.length, 'karyawan');
    return { a: a, baris: list.slice(a, a + per) };
  }
  function kaki(total_, n, a, b, semua, satuan) {
    nHal = n;
    $('#bt-jumlah').text(total_ ? num(a + 1) + '–' + num(b) + ' dari ' + num(total_) + ' ' + satuan + (total_ !== semua ? ' (disaring dari ' + num(semua) + ')' : '') : 'Tidak ada ' + satuan);
    $('#bt-hal').text('Hal. ' + num(hal[tab]) + ' / ' + num(n));
    $root.find('[data-hal=awal],[data-hal=mundur]').prop('disabled', hal[tab] <= 1);
    $root.find('[data-hal=maju],[data-hal=akhir]').prop('disabled', hal[tab] >= n);
  }
  // Tabel mengisi sisa tinggi layar supaya hanya ada satu gulir dan pagination selalu terlihat.
  function pas() {
    var el = document.getElementById('bt-wrap');
    if (!el || !el.offsetParent) { return; }
    var kakiT = $('#bt-kaki').is(':visible') ? $('#bt-kaki').outerHeight() : 0;
    var atas = el.getBoundingClientRect().top + window.pageYOffset;
    el.style.height = Math.max(240, innerHeight - atas - kakiT - 14) + 'px';
  }
  function isiTabel(h) { $('#bt-tabel').html(h); $('#bt-wrap').removeClass('muat').scrollTop(0); pas(); }

  function gambarRekap(list, t) {
    var p = potong(list);
    var h = '<thead><tr><th rowspan="2">No</th>' + th('nama', 'Nama', 'kunci', ' rowspan="2"') + th('absen', 'Absen', '', ' rowspan="2"') + th('jab', 'Jabatan', '', ' rowspan="2"') +
      '<th class="grup" colspan="4">Picking</th><th class="grup" colspan="4">Packing</th><th class="grup" colspan="3">Total</th></tr><tr>' +
      KOLOM.map(function (c) { return th(c[0], c[1], 'r' + (AWAL_GRUP[c[0]] ? ' g' : '')); }).join('') + '</tr></thead><tbody>';
    h += p.baris.map(function (x, i) {
      return '<tr><td>' + (p.a + i + 1) + '</td><td class="kunci">' + namaSel(x) + '</td><td>' + esc(x.absen) + '</td><td>' + esc(x.jab) + '</td>' + KOLOM.map(function (c) {
        var k = c[0], kelas = 'r' + (AWAL_GRUP[k] ? ' g' : ''), isi, minus = /^(mp|mk|minus)$/.test(k);
        if (k === 'sp') { isi = salahSel(x, x.sp, 'PICKER'); }
        else if (k === 'sk') { isi = salahSel(x, x.sk, 'PACKER'); }
        else {
          isi = angka(x[k], minus);
          if (minus && x[k]) { kelas += ' minus'; }
          if (/^(bp|bk|bersih)$/.test(k)) { kelas += ' bersih'; }
        }
        return '<td class="' + kelas + '">' + isi + '</td>';
      }).join('') + '</tr>';
    }).join('') || barisKosong(15, 'Tidak ada karyawan yang sesuai.');
    h += '</tbody><tfoot><tr><td></td><td class="kunci">TOTAL</td><td colspan="2">' + num(list.length) + ' karyawan</td>' +
      KOLOM.map(function (c) { return '<td class="r">' + num(t[c[0]]) + '</td>'; }).join('') + '</tr></tfoot>';
    isiTabel(h);
  }

  function gambarBulan(list) {
    var p = potong(list), salah = mode === 'salah';
    var bln = SGKT.map(function (b, i) { return i; }).filter(function (i) { return !bulan.rekap.length || bulan.rekap.indexOf(i + 1) > -1; });
    var kt = { bersih: 'bersih', kotor: 'kotor', pick: 'pick', pack: 'pack' }[mode];
    var judul = { bersih: 'Total Bersih', kotor: 'Total Kotor', pick: 'Total Picking', pack: 'Total Packing' }[mode];
    var h, dalam = salah ? ' rowspan="2"' : '';
    h = '<thead><tr>' + th('nama', 'Nama', 'kunci', dalam) + th('absen', 'Absen', '', dalam);
    if (salah) {
      h += bln.map(function (m) { return '<th class="grup" colspan="2">' + SGKT[m] + '</th>'; }).join('') + '<th class="grup" colspan="2">Total</th></tr><tr>' +
        bln.map(function () { return '<th class="r g">Picker</th><th class="r">Packer</th>'; }).join('') + th('sp', 'Picker', 'r g') + th('sk', 'Packer', 'r');
    } else {
      h += bln.map(function (m) { return th('b' + m, SGKT[m], 'r'); }).join('') + th(kt, judul, 'r g');
    }
    h += '</tr></thead><tbody>';
    h += p.baris.map(function (x) {
      var r = '<tr><td class="kunci">' + namaSel(x) + '</td><td>' + esc(x.absen) + '</td>';
      bln.forEach(function (m) {
        r += salah ? '<td class="r g">' + angka(x.o.salah_pick[m], true) + '</td><td class="r">' + angka(x.o.salah_pack[m], true) + '</td>' : '<td class="r">' + angka(nilaiBulan(x, m), true) + '</td>';
      });
      return r + (salah ? '<td class="r g">' + salahSel(x, x.sp, 'PICKER') + '</td><td class="r">' + salahSel(x, x.sk, 'PACKER') + '</td>' : '<td class="r g bersih">' + num(x[kt]) + '</td>') + '</tr>';
    }).join('') || barisKosong(3 + bln.length * (salah ? 2 : 1) + (salah ? 1 : 0), 'Tidak ada karyawan yang sesuai.');
    h += '</tbody><tfoot><tr><td class="kunci">TOTAL</td><td></td>';
    var gp = 0, gk = 0, grand = 0;
    bln.forEach(function (m) {
      var pc = 0, pk = 0, v = 0;
      list.forEach(function (x) { pc += x.o.salah_pick[m]; pk += x.o.salah_pack[m]; v += nilaiBulan(x, m); });
      h += salah ? '<td class="r g">' + num(pc) + '</td><td class="r">' + num(pk) + '</td>' : '<td class="r">' + num(v) + '</td>';
      gp += pc; gk += pk; grand += v;
    });
    isiTabel(h + (salah ? '<td class="r g">' + num(gp) + '</td><td class="r">' + num(gk) + '</td>' : '<td class="r g">' + num(grand) + '</td>') + '</tr></tfoot>');
  }

  function ringkasan(list, t) {
    var disaring = list.length !== rekap.orang.length || bulan.rekap.length;
    $('#k-bersih').text(num(t.bersih));
    $('#k-bersih-s').html('Kotor ' + num(t.kotor) + ' − minus <span class="minus">' + num(t.minus) + '</span>' + (disaring ? ' · <strong>sesuai filter</strong>' : ''));
    $('#k-pick').text(num(t.bp)); $('#k-pick-s').html(num(t.pick) + ' − <span class="minus">' + num(t.mp) + '</span> (' + num(t.sp) + ' salah)');
    $('#k-pack').text(num(t.bk)); $('#k-pack-s').html(num(t.pack) + ' − <span class="minus">' + num(t.mk) + '</span> (' + num(t.sk) + ' salah)');
    $('#k-orang').text(num(list.length)); $('#k-orang-s').text(list.length !== rekap.orang.length ? 'dari ' + num(rekap.orang.length) : 'seluruhnya');
  }

  // ------------------------------------------------------------ toolbar, chip, gambar
  function labelPeriode() {
    var t = rekap.tahun;
    if (tab === 'detail') {
      var m = bulan.detail;
      return rentang.dari ? (rentang.dari === rentang.sampai ? rentang.dari : rentang.dari + '–' + rentang.sampai) + ' ' + SGKT[m - 1] + ' ' + t : BULAN[m - 1] + ' ' + t;
    }
    if (tab === 'salah') { return bulan.salah ? BULAN[bulan.salah - 1] + ' ' + t : 'Setahun'; }
    var b = bulan.rekap;
    if (!b.length) { return 'Setahun'; }
    if (b.length === 1) { return BULAN[b[0] - 1] + ' ' + t; }
    var urutan = b.every(function (v, i) { return !i || v === b[i - 1] + 1; });
    return urutan ? SGKT[b[0] - 1] + '–' + SGKT[b[b.length - 1] - 1] + ' ' + t : b.length + ' bulan';
  }

  function chips() {
    var k = kunci(), c = [], n = 0;
    if (DEF[k]) {
      DEF[k].forEach(function (d) {
        var v = filter[k][d.k];
        if (!terpakai(d, v)) { return; }
        n++;
        var ops = d.o ? d.o() : [];
        (d.t === 'banyak' ? v : [v]).forEach(function (x) {
          var teks = d.t === 'angka' ? '≥ ' + num(x) : x;
          ops.forEach(function (o) { if (o[0] === x) { teks = o[1]; } });
          c.push('<button type="button" class="chip" data-k="' + d.k + '" data-v="' + esc(x) + '" aria-label="Hapus filter ' + esc(d.j + ' ' + teks) + '">' + esc(d.j + ': ' + teks) + ' &times;</button>');
        });
      });
    }
    if (c.length > 1) { c.push('<button type="button" class="chip semua" data-bersihkan="1">Hapus semua</button>'); }
    $('#bt-chips').html(c.join(''));
    $('#bt-nfilter').text(n).prop('hidden', !n);
    $('#bt-tfilter').toggleClass('on', !!n);
  }

  function gambar() {
    if (!rekap) { return; }
    tutup();
    if (xhr) { xhr.abort(); xhr = null; }
    $root.find('.bt-tabs [role=tab]').each(function () {
      var aktif = $(this).data('tab') === tab;
      $(this).attr({ 'aria-selected': aktif, tabindex: aktif ? 0 : -1 });
    });
    $('#bt-toolbar, #bt-kaki').toggle(tab !== 'ket');
    $('#bt-mode, #bt-lmode').toggle(tab === 'bulan');
    $('#bt-mode button').each(function () { $(this).attr('aria-pressed', $(this).data('mode') === mode); });
    if (tab !== 'ket') {
      $('#bt-cari').attr('placeholder', CARI[tab]);
      if ($('#bt-cari').val().trim() !== cari[kunci()]) { $('#bt-cari').val(cari[kunci()]); }
      $('#bt-lperiode').text(labelPeriode());
    }
    var list = tersaring(), t = total(list);
    ringkasan(list, t);
    chips();
    if (tab === 'rekap') { gambarRekap(list, t); }
    else if (tab === 'bulan') { gambarBulan(list); }
    else if (tab === 'ket') {
      isiTabel('<thead><tr><th>Keterangan</th><th>Penjelasan</th></tr></thead><tbody class="ket">' + ket.map(function (k) { return '<tr><td>' + esc(k[0]) + '</td><td>' + esc(k[1]) + '</td></tr>'; }).join('') + '</tbody>');
    } else { muatServer(); }
  }

  // ------------------------------------------------------------ tab yang dihitung server
  function skeleton() {
    var b = '';
    for (var i = 0; i < 8; i++) { b += '<tr><td><span style="width:30px"></span></td><td><span style="width:' + (140 + (i % 3) * 60) + 'px"></span></td><td><span></span></td></tr>'; }
    return '<tbody class="skel">' + b + '</tbody>';
  }
  function muatServer() {
    var t = tab, f = filter[t], diminta = hal[t], data = { tahun: $('#bt-tahun').val(), q: cari[t], halaman: diminta, per: per };
    $.extend(data, f);
    if (t === 'salah') { data.bulan = bulan.salah; }
    else {
      data.bulan = bulan.detail;
      if (rentang.dari) {
        var awalan = rekap.tahun + '-' + dua(bulan.detail) + '-';
        data.dari = awalan + dua(rentang.dari); data.sampai = awalan + dua(rentang.sampai);
      }
    }
    isiTabel(skeleton());
    $('#bt-jumlah').html('<i class="fa fa-spinner fa-spin" aria-hidden="true"></i> Memuat…');
    var x = xhr = $.ajax({ url: URL + (t === 'salah' ? '/kesalahan' : '/detail'), dataType: 'json', cache: false, data: data })
      .done(function (res) {
        if (!hidup() || x !== xhr || tab !== t) { return; }
        xhr = null;
        if (res.code !== 200) { isiTabel(''); $('#bt-jumlah').text(''); galat(res.message); return; }
        galat('');
        var d = res.data, n = Math.max(1, Math.ceil(d.total / per));
        if (diminta > n) { hal[t] = n; muatServer(); return; }
        var a = (diminta - 1) * per;
        kaki(d.total, n, a, a + d.baris.length, d.semua, t === 'salah' ? 'kesalahan' : 'resi');
        if (t === 'salah') { gambarSalah(d, a); } else { gambarDetail(d, a); }
      })
      .fail(function (r, st) {
        if (st === 'abort' || !hidup()) { return; }
        isiTabel(''); $('#bt-jumlah').text(''); galat('Data gagal dimuat. Coba ulangi.');
      });
  }
  function tag(s) { return '<span class="tag ' + (s === 'YA' ? 'ya' : 'tdk') + '">' + esc(s) + '</span>'; }
  function gambarSalah(d, a) {
    var h = '<thead><tr><th>No</th><th class="kunci">No Resi / Pesanan</th><th>Tgl Pesan</th><th>SKU</th><th>Jenis</th><th>Tipe</th><th>Nama</th><th>Tgl Lapor</th><th>Dipotong</th><th>Alasan</th></tr></thead><tbody>';
    h += d.baris.map(function (v, i) {
      return '<tr><td>' + num(a + i + 1) + '</td><td class="kunci">' + esc(v[2]) + '<small>' + esc(v[3]) + '</small></td><td>' + (tanggal(v[0]) || '–') + '</td><td class="sku">' + esc(v[4]) + '</td><td>' + esc(v[5]) +
        '</td><td>' + esc(v[6]) + '</td><td>' + (v[7] ? esc(v[7]) + '<small>' + esc(v[8]) + '</small>' : '–') + '</td><td>' + tanggal(v[9]) + '</td><td>' + tag(v[10]) + '</td><td>' + esc(v[11]) + '</td></tr>';
    }).join('') || barisKosong(10, 'Tidak ada kesalahan yang sesuai.');
    isiTabel(h + '</tbody>');
  }
  function gambarDetail(d, a) {
    function sub(siapa) { return '<th class="g">' + siapa + '</th><th>Waktu</th><th>Status</th><th>Hitung</th>'; }
    var h = '<thead><tr><th rowspan="2">No</th><th rowspan="2" class="kunci">No Resi / Pesanan</th><th rowspan="2">Tgl Pesan</th><th rowspan="2">SKU</th><th class="grup" colspan="4">Picking</th><th class="grup" colspan="4">Packing</th></tr><tr>' +
      sub('Picker') + sub('Packer') + '</tr></thead><tbody>';
    function meja(v, i, hit) {
      return '<td class="g">' + (v[i + 1] ? esc(v[i + 1]) + '<small>' + esc(v[i + 2]) + '</small>' : '–') + '</td><td>' + (v[i] ? tanggal(v[i]).substr(0, 5) + '<small>' + jam(v[i]) + '</small>' : '–') +
        '</td><td>' + esc(v[i + 3]).replace(' (CATATAN HARIAN)', '<small>catatan harian</small>') + '</td><td>' + tag(v[hit]) + '</td>';
    }
    h += d.baris.map(function (v, i) {
      return '<tr><td>' + num(a + i + 1) + '</td><td class="kunci">' + esc(v[2]) + '<small>' + esc(v[1]) + '</small></td><td>' + tanggal(v[0]).substr(0, 5) + '<small>' + jam(v[0]) + '</small></td><td class="sku">' + esc(v[3]) +
        '<small>' + esc(v[4]) + ' SKU · ' + esc(v[5]) + ' pcs</small></td>' + meja(v, 6, 14) + meja(v, 10, 15) + '</tr>';
    }).join('') || barisKosong(12, 'Tidak ada resi yang sesuai pada periode ini.');
    isiTabel(h + '</tbody>');
  }

  // ------------------------------------------------------------ panel melayang
  function tutup(kembali) {
    if (!popAktif) { return; }
    var tombol = $root.find('[data-pop=' + popAktif + ']');
    $('#pop-' + popAktif).prop('hidden', true);
    tombol.attr('aria-expanded', 'false');
    popAktif = null;
    if (kembali) { tombol.trigger('focus'); }
  }
  function buka(nama) {
    if (popAktif === nama) { tutup(true); return; }
    tutup();
    popAktif = nama;
    if (nama === 'filter') { draf = $.extend(true, {}, filter[kunci()]); kategori = DEF[kunci()][0].k; panelFilter(); }
    else if (nama === 'periode') {
      var b = tab === 'detail' ? bulan.detail : (tab === 'salah' ? bulan.salah : bulan.rekap.slice());
      draf = { bulan: b, dari: rentang.dari, sampai: rentang.sampai, mulai: 0 };
      panelPeriode();
    } else { panelUnduh(); }
    var $p = $('#pop-' + nama).prop('hidden', false).css('transform', '');
    $root.find('[data-pop=' + nama + ']').attr('aria-expanded', 'true');
    // Jepit ke layar bila tombolnya dekat tepi.
    var r = $p[0].getBoundingClientRect();
    if (r.right > document.documentElement.clientWidth - 8) { $p.css('transform', 'translateX(' + (document.documentElement.clientWidth - 8 - r.right) + 'px)'); }
    $p.find('input,button,a').not('[data-tutup]').first().trigger('focus');
  }
  function kepalaPanel(j) { return '<div class="pop-head"><span>' + j + '</span><button type="button" class="btn2" data-tutup="1" aria-label="Tutup">&times;</button></div>'; }
  function kakiPanel() { return '<div class="pop-foot"><button type="button" class="btn2 kiri" data-aksi="reset">Reset</button><button type="button" class="btn2" data-tutup="1">Batal</button><button type="button" class="btn2 pri" data-aksi="terapkan">Terapkan</button></div>'; }

  function isiKategori(d) {
    var n = terpakai(d, draf[d.k]);
    return esc(d.j) + (n ? ' <span class="badge2">' + n + '</span>' : ' <i class="fa fa-angle-right" aria-hidden="true"></i>');
  }
  function panelFilter() {
    var kat = DEF[kunci()].map(function (d) {
      return '<button type="button" role="tab" aria-selected="' + (d.k === kategori) + '" data-kat="' + d.k + '">' + isiKategori(d) + '</button>';
    }).join('');
    $('#pop-filter').html(kepalaPanel('Filter') + '<div class="fbody"><div class="fkat" role="tablist" aria-orientation="vertical">' + kat + '</div><div class="fops" id="bt-fops"></div></div>' + kakiPanel());
    panelOpsi();
  }
  function panelOpsi() {
    var d = defDari(kunci(), kategori), h = '';
    if (d.t === 'angka') {
      h = '<label for="bt-fmin">Total bersih paling sedikit</label><input type="number" class="ctl" id="bt-fmin" value="' + esc(draf[d.k]) + '" placeholder="Contoh: 10000">';
    } else {
      var ops = d.o();
      if (ops.length > 10) { h = '<input type="search" class="ctl" id="bt-fsaring" placeholder="Cari ' + esc(d.j.toLowerCase()) + '…" aria-label="Cari pilihan">'; }
      h += ops.map(function (o) {
        var c = d.t === 'banyak' ? draf[d.k].indexOf(o[0]) > -1 : draf[d.k] === o[0];
        return '<label class="opsi"><input type="' + (d.t === 'banyak' ? 'checkbox' : 'radio') + '" name="bt-ops" value="' + esc(o[0]) + '"' + (c ? ' checked' : '') + '><span>' + esc(o[1]) + '</span></label>';
      }).join('');
    }
    $('#bt-fops').html(h).scrollTop(0);
  }

  function hariDalam(m) {
    return +rekap.sampai.substr(5, 2) === m ? +rekap.sampai.substr(8, 2) : new Date(rekap.tahun, m, 0).getDate();
  }
  function panelPeriode() {
    var banyak = tab === 'rekap' || tab === 'bulan', h = kepalaPanel(tab === 'detail' ? 'Periode tanggal pesan' : 'Bulan tanggal pesan');
    function tb(data, teks) { return '<button type="button" class="btn2" data-pintas="' + data + '">' + teks + '</button>'; }
    if (banyak) { h += '<div class="pintas">' + tb('', 'Setahun') + tb('1,2,3', 'Q1') + tb('4,5,6', 'Q2') + tb('7,8,9', 'Q3') + tb('10,11,12', 'Q4') + tb('1,2,3,4,5,6', 'Smt 1') + tb('7,8,9,10,11,12', 'Smt 2') + '</div>'; }
    if (tab === 'salah') { h += '<div class="pintas">' + tb('', 'Setahun') + '</div>'; }
    h += '<div class="kisi">' + SGKT.map(function (s, i) {
      var m = i + 1, c = banyak ? draf.bulan.indexOf(m) > -1 : draf.bulan === m;
      return '<button type="button" data-bulan="' + m + '" aria-pressed="' + c + '">' + s + (tab === 'detail' ? '<small>' + num(Math.round(rekap.jumlah_detail[i] / 1000)) + ' rb</small>' : '') + '</button>';
    }).join('') + '</div>';
    if (tab === 'detail') {
      var m = draf.bulan, geser = (new Date(rekap.tahun, m - 1, 1).getDay() + 6) % 7, i;
      h += '<div class="sub">' + (draf.mulai ? 'Klik tanggal akhir.' : (draf.dari ? 'Terpilih ' + draf.dari + '–' + draf.sampai + ' ' + BULAN[m - 1] + '.' : 'Sebulan penuh. Klik tanggal awal lalu tanggal akhir.')) + '</div><div class="kal">';
      h += ['Sn', 'Sl', 'Rb', 'Km', 'Jm', 'Sb', 'Mg'].map(function (x) { return '<i>' + x + '</i>'; }).join('');
      for (i = 0; i < geser; i++) { h += '<span></span>'; }
      for (i = 1; i <= new Date(rekap.tahun, m, 0).getDate(); i++) {
        var ujung = i === draf.dari || i === draf.sampai, antara = draf.dari && i > draf.dari && i < draf.sampai;
        h += '<button type="button" data-hari="' + i + '" aria-pressed="' + ujung + '" class="' + (antara ? 'antara' : '') + '"' + (i > hariDalam(m) ? ' disabled' : '') + ' aria-label="' + i + ' ' + BULAN[m - 1] + '">' + i + '</button>';
      }
      h += '</div>';
    }
    $('#pop-periode').html(h + kakiPanel());
  }

  function panelUnduh() {
    var t = $('#bt-tahun').val();
    function satu(j, judul, b, isi) {
      return '<div class="berkas"><div><b>' + judul + '</b> <span class="info">' + mb(b.ukuran) + '</span><br><span class="info">' + isi + '</span></div>' +
        '<a class="btn2" href="' + URL + '/unduh/' + j + '?tahun=' + t + '" aria-label="Unduh ' + esc(b.nama) + '"><i class="fa fa-download" aria-hidden="true"></i></a></div>';
    }
    $('#pop-unduh').html(kepalaPanel('Unduh Excel ' + esc(t)) + satu('rekap', 'Rekap saja', berkas.rekap, 'Sheet REKAP berupa angka. Ringan dibuka.') +
      (berkas.bulan ? satu('bulan', 'Rekap + Rekap per Bulan', berkas.bulan, 'Sheet REKAP dan REKAP PER BULAN. Ringan dibuka.') : '') +
      satu('lengkap', 'Lengkap', berkas.lengkap, 'Semua sheet, rumus, dan detail resi. Perlu komputer ber-RAM besar.') +
      '<div class="sub">Berisi data setahun penuh, tidak mengikuti filter.</div><div class="pop-foot"><button type="button" class="btn2 pri" data-aksi="semua">Unduh semua</button></div>');
  }
  function unduhSemua() {
    var t = $('#bt-tahun').val();
    ['rekap', 'bulan', 'lengkap'].filter(function (j) { return berkas[j]; }).forEach(function (j, i) {
      setTimeout(function () {
        var a = document.createElement('a');
        a.href = URL + '/unduh/' + j + '?tahun=' + t; a.download = '';
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
      }, i * 1200);
    });
  }

  // ------------------------------------------------------------ proses data
  function pantau(s) {
    proses = s || {};
    clearTimeout(jamProses);
    var jalan = proses.status === 'jalan' || proses.status === 'menunggu';
    $('#bt-jalan').toggle(jalan);
    $('#bt-proses').prop('disabled', jalan);
    if (proses.status === 'gagal') { galat('Proses data terakhir gagal: ' + (proses.pesan || '')); }
    if (!jalan) { return; }
    $('#bt-tahap').text(proses.tahap + ' — ' + proses.persen + '%');
    $('#bt-waktu').text('berjalan ' + Math.floor(proses.detik / 60) + ' mnt ' + (proses.detik % 60) + ' dtk');
    $('#bt-bar').css('width', proses.persen + '%');
    jamProses = setTimeout(function () {
      if (!hidup()) { return; }
      $.ajax({ url: URL + '/status', data: { tahun: $('#bt-tahun').val() }, dataType: 'json', cache: false })
        .done(function (res) {
          if (!hidup() || res.code !== 200) { return; }
          if (res.data.status === 'selesai') { $('#bt-jalan').hide(); $('#bt-proses').prop('disabled', false); muat(); } else { pantau(res.data); }
        })
        .fail(function () { if (hidup()) { pantau(proses); } });
    }, 2000);
  }
  function dialog(tampil) {
    $('#bt-tirai').prop('hidden', !tampil);
    $(tampil ? '#bt-dbatal' : '#bt-proses').trigger('focus');
  }

  // ------------------------------------------------------------ kejadian
  function ulang() { hal[tab] = 1; if (tab === 'rekap') { hal.bulan = 1; } if (tab === 'bulan') { hal.rekap = 1; } gambar(); }
  function bersihkan() { var k = kunci(); filter[k] = kosongFilter(k); cari[k] = ''; $('#bt-cari').val(''); ulang(); }

  $('#bt-tahun').on('change', function () { rekap = null; tutup(); $('#bt-isi').hide(); $('#bt-kosong').show(); $('#bt-kosong-teks').text('Memuat…'); muat(); });
  $('#bt-cari').on('input', function () {
    clearTimeout(tunda);
    var v = this.value.trim(), k = kunci();
    tunda = setTimeout(function () { if (hidup() && kunci() === k && cari[k] !== v) { cari[k] = v; ulang(); } }, 350);
  });
  $('#bt-per').on('change', function () { per = +this.value; hal = { rekap: 1, bulan: 1, salah: 1, detail: 1 }; gambar(); });
  $root.on('click', '[data-pop]', function () { buka($(this).data('pop')); });
  $root.on('click', '[data-tutup]', function () { tutup(true); });
  $root.on('click', '[data-kat]', function () { kategori = $(this).data('kat'); panelFilter(); $('#pop-filter [data-kat=' + kategori + ']').trigger('focus'); });
  $root.on('change', '#bt-fops input[name=bt-ops]', function () {
    var d = defDari(kunci(), kategori);
    draf[d.k] = d.t === 'banyak' ? $('#bt-fops input:checked').map(function () { return this.value; }).get() : this.value;
    $('#pop-filter [data-kat=' + d.k + ']').html(isiKategori(d));
  });
  $root.on('input', '#bt-fmin', function () { draf.min = this.value.trim(); });
  $root.on('input', '#bt-fsaring', function () {
    var q = this.value.toLowerCase();
    $('#bt-fops label.opsi').each(function () { $(this).toggle($(this).text().toLowerCase().indexOf(q) > -1); });
  });
  $root.on('click', '[data-pintas]', function () {
    var v = String($(this).attr('data-pintas'));
    draf.bulan = tab === 'salah' ? 0 : (v ? v.split(',').map(Number) : []);
    panelPeriode();
    $('#pop-periode [data-pintas="' + v + '"]').trigger('focus');
  });
  $root.on('click', '[data-bulan]', function () {
    var m = +$(this).attr('data-bulan');
    if (tab === 'rekap' || tab === 'bulan') {
      var i = draf.bulan.indexOf(m);
      if (i > -1) { draf.bulan.splice(i, 1); } else { draf.bulan.push(m); draf.bulan.sort(function (a, b) { return a - b; }); }
    } else {
      if (draf.bulan !== m) { draf.dari = draf.sampai = draf.mulai = 0; }
      draf.bulan = m;
    }
    panelPeriode(); $('#pop-periode [data-bulan=' + m + ']').trigger('focus');
  });
  $root.on('click', '[data-hari]', function () {
    var d = +$(this).attr('data-hari');
    if (!draf.mulai) { draf.mulai = d; draf.dari = draf.sampai = d; }
    else { draf.dari = Math.min(draf.mulai, d); draf.sampai = Math.max(draf.mulai, d); draf.mulai = 0; }
    panelPeriode(); $('#pop-periode [data-hari=' + d + ']').trigger('focus');
  });
  $root.on('click', '[data-aksi]', function () {
    var aksi = $(this).data('aksi');
    if (aksi === 'semua') { unduhSemua(); tutup(true); return; }
    var p = popAktif, k = kunci();
    if (aksi === 'reset') {
      if (p === 'filter') { draf = kosongFilter(k); panelFilter(); }
      else { draf = { bulan: tab === 'detail' ? draf.bulan : (tab === 'salah' ? 0 : []), dari: 0, sampai: 0, mulai: 0 }; panelPeriode(); }
      $('#pop-' + p + ' [data-aksi=reset]').trigger('focus');
      return;
    }
    if (p === 'filter') { filter[k] = draf; }
    else if (tab === 'detail') { bulan.detail = draf.bulan; rentang = { dari: draf.dari, sampai: draf.sampai }; }
    else if (tab === 'salah') { bulan.salah = draf.bulan; }
    else { bulan.rekap = draf.bulan.length === 12 ? [] : draf.bulan; }
    tutup(true); ulang();
  });
  $root.on('click', '.chip[data-k]', function () {
    var k = kunci(), nama = $(this).data('k'), v = String($(this).attr('data-v'));
    filter[k][nama] = $.isArray(filter[k][nama]) ? filter[k][nama].filter(function (x) { return x !== v; }) : '';
    ulang();
    $('#bt-tfilter').trigger('focus');
  });
  $root.on('click', '[data-bersihkan]', function () { bersihkan(); $('#bt-cari').trigger('focus'); });
  $root.on('click', '.bt-tabs [role=tab]', function () { tab = $(this).data('tab'); galat(''); gambar(); });
  $root.on('keydown', '.bt-tabs [role=tab]', function (e) {
    var geser = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
    if (!geser) { return; }
    var $t = $root.find('.bt-tabs [role=tab]'), i = ($t.index(this) + geser + $t.length) % $t.length;
    e.preventDefault(); $t.eq(i).trigger('click').trigger('focus');
  });
  $root.on('click', '#bt-mode button', function () { mode = $(this).data('mode'); urut = { k: 'absen', d: 1 }; gambar(); });
  $root.on('click', '[data-urut]', function () {
    var k = $(this).data('urut');
    urut = urut.k === k ? { k: k, d: -urut.d } : { k: k, d: /^(nama|absen|jab)$/.test(k) ? 1 : -1 };
    ulang();
    $root.find('[data-urut=' + k + ']').trigger('focus');
  });
  $root.on('click', '[data-hal]', function () {
    var a = $(this).data('hal');
    hal[tab] = a === 'awal' ? 1 : (a === 'akhir' ? nHal : Math.min(nHal, Math.max(1, hal[tab] + (a === 'maju' ? 1 : -1))));
    gambar();
  });
  $root.on('click', '.nama', function () {
    filter.detail = kosongFilter('detail'); filter.detail.orang = [String($(this).attr('data-orang'))];
    cari.detail = ''; rentang = { dari: 0, sampai: 0 };
    if (bulan.rekap.length) { bulan.detail = bulan.rekap[0]; }
    tab = 'detail'; hal.detail = 1; gambar();
  });
  $root.on('click', '.salah', function () {
    filter.salah = kosongFilter('salah'); filter.salah.orang = [String($(this).attr('data-orang'))];
    filter.salah.jenis = $(this).data('jenis'); filter.salah.dipotong = 'YA';
    cari.salah = ''; bulan.salah = bulan.rekap.length === 1 ? bulan.rekap[0] : 0;
    tab = 'salah'; hal.salah = 1; gambar();
  });
  $root.on('click', '#bt-proses', function () {
    $('#bt-disi').text('Data tahun ' + $('#bt-tahun').val() + ' dihitung ulang dari seluruh pemindaian. Lama proses sekitar 8 menit; jalankan di luar jam sibuk.');
    dialog(true);
  });
  $('#bt-dbatal').on('click', function () { dialog(false); });
  $('#bt-tirai').on('keydown', function (e) {   // fokus tidak keluar dari dialog
    if (e.key !== 'Tab') { return; }
    e.preventDefault();
    $(document.activeElement.id === 'bt-dbatal' ? '#bt-djalan' : '#bt-dbatal').trigger('focus');
  });
  $('#bt-djalan').on('click', function () {
    var thn = $('#bt-tahun').val();
    dialog(false);
    var $b = $('#bt-proses').prop('disabled', true);
    galat('');
    $.ajax({ url: URL + '/mulai-proses', type: 'POST', data: { tahun: thn }, dataType: 'json' })
      .done(function (res) {
        if (!hidup()) { return; }
        if (res.code !== 200) { $b.prop('disabled', false); galat(res.message); return; }
        pantau({ status: 'menunggu', persen: 0, tahap: 'Menunggu proses dimulai', detik: 0 });
      })
      .fail(function () { $b.prop('disabled', false); galat('Proses gagal dimulai.'); });
  });

  // Penangan tingkat dokumen dipasang ulang tiap menu dibuka, jadi dilepas dulu.
  $(document).off('.bonustahunan').on('keydown.bonustahunan', function (e) {
    if (e.key !== 'Escape' || !hidup()) { return; }
    if (!$('#bt-tirai').prop('hidden')) { dialog(false); } else { tutup(true); }
  }).on('mousedown.bonustahunan', function (e) {
    // Klik di luar panel menutupnya.
    if (popAktif && document.contains(e.target) && !$(e.target).closest('#bt-root .anchor').length) { tutup(); }
  });
  $(window).off('.bonustahunan').on('resize.bonustahunan', function () { if (hidup()) { pas(); } });

  awal();
  muat();
})();
</script>
