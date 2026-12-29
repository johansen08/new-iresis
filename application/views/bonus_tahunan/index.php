<?php
// View menu Laporan -> Bonus Tahunan. Dimuat lewat AJAX (SPA); semua selector
// diawali #bt-root. Rekap disaring di browser (± ratusan baris), detail resi
// disaring & dihalamankan di server.
if (!empty($akses_ditolak)) : ?>
<div class="row"><div class="col-md-12"><div class="panel panel-default">
  <div class="panel-heading"><h3 class="panel-title"><strong>Bonus Tahunan</strong></h3></div>
  <div class="panel-body"><div class="alert alert-danger" style="margin-bottom:0;">
    <i class="fa fa-lock"></i> Role akun Anda tidak punya akses ke menu ini. Minta admin membukanya lewat menu Access.
  </div></div>
</div></div></div>
<?php return; endif; ?>
<style>
  #bt-root { --line:#e4e9ef; --muted:#66758a; --brand:#1f4e78; --soft:#eaf1f8; --gold:#fff3a3; --goldline:#e6cf3c; color:#1c2733; padding:4px 0 28px; }
  #bt-root * { box-sizing:border-box; }
  #bt-root .card { background:#fff; border:1px solid var(--line); border-radius:10px; box-shadow:0 1px 2px rgba(16,24,40,.05); }
  #bt-root .head { display:flex; flex-wrap:wrap; align-items:center; gap:8px 10px; margin-bottom:12px; }
  #bt-root .head h2 { margin:0; font-size:22px; font-weight:700; }
  #bt-root .info { font-size:12px; color:var(--muted); }
  #bt-root .push { margin-left:auto; }
  #bt-root .btn2 { border:1px solid var(--line); background:#fff; border-radius:8px; padding:7px 13px; font-weight:600; font-size:13px; cursor:pointer; color:#1c2733; }
  #bt-root .btn2:hover { background:var(--soft); }
  #bt-root .btn2.pri { background:var(--brand); border-color:var(--brand); color:#fff; }
  #bt-root .btn2.ok { background:#1d7a46; border-color:#1d7a46; color:#fff; }
  #bt-root .btn2:disabled { opacity:.5; cursor:not-allowed; }
  #bt-root .ctl { height:34px; border:1px solid var(--line); border-radius:8px; padding:0 9px; font-size:13px; background:#fff; color:#1c2733; }
  #bt-root .kpi { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:12px; }
  #bt-root .kpi > div { flex:1 1 180px; padding:12px 16px; background:var(--gold); border:1px solid var(--goldline); border-radius:10px; }
  #bt-root .kpi > div.plain { background:#fff; border-color:var(--line); }
  #bt-root .kpi span { display:block; font-size:11px; font-weight:700; letter-spacing:.04em; text-transform:uppercase; color:#5c5320; }
  #bt-root .kpi b { font-size:24px; }
  #bt-root .kpi small { display:block; color:var(--muted); font-size:11px; }
  #bt-root .proses { padding:14px 16px; margin-bottom:12px; }
  #bt-root .bar { height:10px; background:var(--soft); border-radius:99px; overflow:hidden; margin:8px 0 6px; }
  #bt-root .bar i { display:block; height:100%; width:0; background:var(--brand); transition:width .4s; }
  #bt-root .galat { background:#fdecec; border:1px solid #f3b9b9; color:#8f1d1d; border-radius:10px; padding:10px 14px; margin-bottom:12px; }
  #bt-root .kosong { text-align:center; padding:44px 16px; color:var(--muted); }
  #bt-root .kosong i { font-size:34px; display:block; margin-bottom:10px; }
  #bt-root .bt-tabs { display:flex; flex-wrap:wrap; gap:4px; margin-bottom:-1px; position:relative; z-index:1; }
  #bt-root .bt-tabs button { border:1px solid var(--line); border-bottom:0; background:#eef2f6; padding:9px 16px; border-radius:9px 9px 0 0; font-weight:600; font-size:13px; color:var(--muted); cursor:pointer; }
  #bt-root .bt-tabs button.on { background:#fff; color:var(--brand); box-shadow:inset 0 3px 0 var(--brand); }
  #bt-root .panel2 { border-top-left-radius:0; }
  #bt-root .filter { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:12px; border-bottom:1px solid var(--line); }
  #bt-root .filter .cari { min-width:230px; flex:1 1 230px; max-width:340px; }
  #bt-root .chips { padding:0 12px; }
  #bt-root .chip { display:inline-block; margin:8px 6px 0 0; background:var(--soft); color:var(--brand); border-radius:99px; padding:3px 10px; font-size:12px; font-weight:600; cursor:pointer; }
  /* pilihan ganda */
  #bt-root .multi { position:relative; }
  #bt-root .multi > button { min-width:140px; text-align:left; }
  #bt-root .multi > button.aktif { border-color:var(--brand); color:var(--brand); font-weight:700; }
  #bt-root .multi .drop { display:none; position:absolute; z-index:30; top:38px; left:0; width:270px; background:#fff; border:1px solid var(--line); border-radius:10px; box-shadow:0 10px 28px rgba(16,24,40,.18); padding:8px; }
  #bt-root .multi.buka .drop { display:block; }
  #bt-root .multi .drop input[type=text] { width:100%; margin-bottom:6px; }
  #bt-root .multi .opsi { max-height:240px; overflow:auto; }
  #bt-root .multi label { display:flex; gap:8px; align-items:flex-start; font-weight:400; margin:0; padding:5px 6px; border-radius:6px; cursor:pointer; font-size:12.5px; }
  #bt-root .multi label:hover { background:var(--soft); }
  /* tabel */
  #bt-root .wrap { overflow:auto; max-height:62vh; }
  #bt-root table { width:100%; border-collapse:separate; border-spacing:0; font-size:12.5px; }
  #bt-root th { position:sticky; top:0; z-index:2; background:var(--brand); color:#fff; text-transform:uppercase; font-size:11px; padding:8px 9px; white-space:nowrap; text-align:left; }
  #bt-root th.s { cursor:pointer; }
  #bt-root td { padding:6px 9px; border-bottom:1px solid var(--line); white-space:nowrap; vertical-align:top; }
  #bt-root td.sku { white-space:normal; min-width:220px; max-width:360px; }
  #bt-root .r { text-align:right; font-variant-numeric:tabular-nums; }
  #bt-root tbody tr:hover td { background:#f4f8fc; }
  #bt-root tfoot td { position:sticky; bottom:0; background:var(--gold); font-weight:700; border-top:1px solid var(--goldline); }
  #bt-root .lengket { position:sticky; left:0; background:#fff; z-index:1; }
  #bt-root th.lengket { background:var(--brand); z-index:3; }
  #bt-root tfoot td.lengket { background:var(--gold); z-index:3; }
  #bt-root .nama, #bt-root .salah { color:var(--brand); font-weight:700; cursor:pointer; }
  #bt-root .salah { color:#b42318; text-decoration:underline; }
  #bt-root .minus { color:#b42318; }
  #bt-root td.bersih { background:#fffbe0; font-weight:700; }
  #bt-root th.grup { text-align:center; border-left:1px solid rgba(255,255,255,.35); }
  #bt-root thead tr.kedua th { top:31px; }
  #bt-root .tag { display:inline-block; border-radius:5px; padding:1px 6px; font-size:11px; font-weight:700; }
  #bt-root .tag.ya { background:#e2f5e9; color:#146c39; }
  #bt-root .tag.tdk { background:#eef1f5; color:#66758a; }
  #bt-root .kaki { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:10px 12px; border-top:1px solid var(--line); font-size:12.5px; }
  #bt-root .kaki .hal { margin-left:auto; display:flex; gap:4px; align-items:center; }
  #bt-root .kaki .btn2 { padding:4px 10px; }
  #bt-root .muat { opacity:.45; pointer-events:none; }
  #bt-root .seg { display:inline-flex; border:1px solid var(--line); border-radius:8px; overflow:hidden; }
  #bt-root .seg button { border:0; background:#fff; padding:7px 11px; font-size:12.5px; font-weight:600; cursor:pointer; }
  #bt-root .seg button.on { background:var(--brand); color:#fff; }
  #bt-root .ket td { white-space:normal; }
  @media (max-width:768px) { #bt-root .push { margin-left:0; } #bt-root .multi .drop { width:230px; } }
</style>

<div id="bt-root">
  <div class="head">
    <h2><i class="fa fa-trophy"></i> Bonus Tahunan</h2>
    <select class="ctl" id="bt-tahun" title="Tahun">
      <?php foreach ($daftar_tahun as $t) : ?><option value="<?= (int) $t ?>"><?= (int) $t ?></option><?php endforeach; ?>
    </select>
    <span class="info" id="bt-info"></span>
    <span class="push"></span>
    <button type="button" class="btn2" id="bt-proses" title="Hitung ulang dari data scan"><i class="fa fa-refresh"></i> Proses Data</button>
    <button type="button" class="btn2 ok" id="bt-export" disabled><i class="fa fa-file-excel-o"></i> Export Excel (2 file)</button>
  </div>

  <div class="card proses" id="bt-jalan" style="display:none">
    <strong id="bt-tahap">Menyiapkan</strong> <span class="info" id="bt-waktu"></span>
    <div class="bar"><i id="bt-bar"></i></div>
    <div class="info">Proses berjalan di server; halaman ini boleh ditinggal. Data lama tetap bisa dipakai sampai proses selesai.</div>
  </div>
  <div class="galat" id="bt-galat" style="display:none"></div>
  <div class="galat" id="bt-unduhan" style="display:none;background:var(--soft);border-color:#bcd2e8;color:var(--brand)"></div>

  <div class="card kosong" id="bt-kosong" style="display:none">
    <i class="fa fa-database"></i>
    <div id="bt-kosong-teks">Memuat…</div>
  </div>

  <div id="bt-isi" style="display:none">
    <div class="kpi">
      <div><span>Total Picking</span><b id="k-pick">0</b><small id="k-pick-s"></small></div>
      <div><span>Total Packing</span><b id="k-pack">0</b><small id="k-pack-s"></small></div>
      <div><span>Total Kotor</span><b id="k-semua">0</b><small id="k-semua-s"></small></div>
      <div class="plain"><span>Total Minus Poin</span><b id="k-minus" class="minus">0</b><small id="k-minus-s"></small></div>
      <div><span>Total Bersih</span><b id="k-bersih">0</b><small id="k-bersih-s"></small></div>
      <div class="plain"><span>Karyawan</span><b id="k-orang">0</b><small id="k-orang-s"></small></div>
    </div>

    <div class="bt-tabs">
      <button type="button" data-tab="rekap" class="on">Rekap</button>
      <button type="button" data-tab="bulan">Rekap per Bulan</button>
      <button type="button" data-tab="detail">Detail Resi</button>
      <button type="button" data-tab="salah">Kesalahan</button>
      <button type="button" data-tab="ket">Keterangan</button>
    </div>
    <div class="card panel2">
      <!-- filter rekap (dipakai tab Rekap & Rekap per Bulan) -->
      <div class="filter" id="f-rekap">
        <input type="search" class="ctl cari" id="r-cari" placeholder="Cari nama / no absen…">
        <div class="multi" data-nama="jab" data-judul="Jabatan"></div>
        <div class="multi" data-nama="bln" data-judul="Bulan"></div>
        <select class="ctl" id="r-peran">
          <option value="">Semua kontribusi</option>
          <option value="keduanya">Picking dan packing</option>
          <option value="pick">Hanya picking</option>
          <option value="pack">Hanya packing</option>
        </select>
        <select class="ctl" id="r-salah"><option value="">Dengan / tanpa kesalahan</option><option value="ada">Ada kesalahan</option><option value="bersih">Tanpa kesalahan</option></select>
        <input type="number" class="ctl" id="r-min" placeholder="Minimal bersih" style="width:140px">
        <div class="seg" id="r-mode" style="display:none">
          <button type="button" data-mode="bersih" class="on">Bersih</button><button type="button" data-mode="kotor">Kotor</button><button type="button" data-mode="pick">Picking</button><button type="button" data-mode="pack">Packing</button><button type="button" data-mode="salah">Kesalahan</button>
        </div>
        <button type="button" class="btn2" data-reset="rekap"><i class="fa fa-undo"></i> Reset</button>
      </div>
      <!-- filter detail -->
      <div class="filter" id="f-detail" style="display:none">
        <select class="ctl" id="d-bulan" title="Bulan tanggal pesan"></select>
        <input type="search" class="ctl cari" id="d-cari" placeholder="Cari no resi / no pesanan / SKU…">
        <div class="multi" data-nama="orang" data-judul="Karyawan"></div>
        <select class="ctl" id="d-peran"><option value="">Sebagai picker / packer</option><option value="pick">Sebagai picker</option><option value="pack">Sebagai packer</option></select>
        <div class="multi" data-nama="spick" data-judul="Status picking"></div>
        <div class="multi" data-nama="spack" data-judul="Status packing"></div>
        <div class="multi" data-nama="hit" data-judul="Dihitung"></div>
        <select class="ctl" id="d-sku"><option value="">Semua jumlah SKU</option><option value="1">1 SKU</option><option value="multi">Lebih dari 1 SKU</option></select>
        <input type="date" class="ctl" id="d-dari" title="Tanggal pesan dari">
        <input type="date" class="ctl" id="d-sampai" title="Tanggal pesan sampai">
        <button type="button" class="btn2" data-reset="detail"><i class="fa fa-undo"></i> Reset</button>
      </div>
      <!-- filter kesalahan -->
      <div class="filter" id="f-salah" style="display:none">
        <select class="ctl" id="s-bulan" title="Bulan tanggal pesan"></select>
        <input type="search" class="ctl cari" id="s-cari" placeholder="Cari no resi / no pesanan / SKU…">
        <div class="multi" data-nama="sorang" data-judul="Karyawan"></div>
        <select class="ctl" id="s-jenis"><option value="">Picker dan packer</option><option value="PICKER">Picker</option><option value="PACKER">Packer</option></select>
        <div class="multi" data-nama="stipe" data-judul="Tipe kesalahan"></div>
        <select class="ctl" id="s-potong"><option value="">Dipotong dan tidak</option><option value="YA">Dipotong</option><option value="TIDAK">Tidak dipotong</option></select>
        <button type="button" class="btn2" data-reset="salah"><i class="fa fa-undo"></i> Reset</button>
      </div>
      <div class="chips" id="bt-chips"></div>
      <div class="wrap" id="bt-wrap"><table id="bt-tabel"></table></div>
      <div class="kaki" id="bt-kaki">
        <span id="bt-jumlah"></span>
        <span class="hal">
          <select class="ctl" id="bt-per" title="Baris per halaman"><option>25</option><option selected>50</option><option>100</option><option>200</option></select>
          <button type="button" class="btn2" data-hal="awal" title="Halaman pertama">&laquo;</button>
          <button type="button" class="btn2" data-hal="mundur" title="Sebelumnya">&lsaquo;</button>
          <span id="bt-hal"></span>
          <button type="button" class="btn2" data-hal="maju" title="Berikutnya">&rsaquo;</button>
          <button type="button" class="btn2" data-hal="akhir" title="Halaman terakhir">&raquo;</button>
        </span>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var $root = $('#bt-root');
  var URL = '<?= base_url('bonus-tahunan') ?>';
  var BULAN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember (1-25)'];
  var rekap = null, ket = [], berkas = {}, proses = {}, tab = 'rekap', mode = 'bersih', POIN = 50;
  var urut = { k: 'absen', d: 1 }, hal = { rekap: 1, bulan: 1, detail: 1, salah: 1 }, per = 50;
  var pilih = { jab: [], bln: [], orang: [], spick: [], spack: [], hit: [], sorang: [], stipe: [] };
  var xhrDetail = null, tunda = null, jamProses = null;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function num(n) { return Number(n).toLocaleString('id-ID'); }
  function hidup() { return $.contains(document.documentElement, $root[0]); }   // FALSE bila sudah pindah menu
  function tanggal(s) { return s ? s.substr(8, 2) + '/' + s.substr(5, 2) + '/' + s.substr(0, 4) + s.substr(10, 6) : ''; }
  function mb(b) { return b > 1048576 ? num(Math.round(b / 1048576)) + ' MB' : num(Math.round(b / 1024)) + ' KB'; }
  function jumlah(a) { var t = 0, i; for (i = 0; i < 12; i++) { if (!pilih.bln.length || pilih.bln.indexOf(String(i + 1)) > -1) { t += a[i]; } } return t; }
  function galat(teks) { $('#bt-galat').html('<i class="fa fa-exclamation-triangle"></i> ' + esc(teks)).toggle(!!teks); }

  // ------------------------------------------------------------ muat data
  function muat() {
    galat('');
    $('#bt-isi').addClass('muat');
    if (!rekap) { $('#bt-kosong').show(); $('#bt-kosong-teks').text('Memuat…'); }
    $.ajax({ url: URL + '/get-data', data: { tahun: $('#bt-tahun').val() }, dataType: 'json', cache: false })
      .done(function (res) {
        if (!hidup()) { return; }
        $('#bt-isi').removeClass('muat');
        if (res.code !== 200) { galat(res.message); return; }
        rekap = res.data.rekap || null; ket = res.data.ket || []; berkas = res.data.berkas || {}; proses = res.data.proses || {};
        tampilkan();
        pantau(proses);
      })
      .fail(function () {
        if (!hidup()) { return; }
        $('#bt-isi').removeClass('muat'); $('#bt-kosong').hide();
        galat('Data gagal dimuat. Periksa koneksi atau login ulang, lalu buka menu ini lagi.');
      });
  }

  function tampilkan() {
    var ada = !!rekap;
    $('#bt-isi').toggle(ada); $('#bt-kosong').toggle(!ada);
    $('#bt-export').prop('disabled', !(ada && berkas.lengkap && berkas.rekap));
    if (!ada) {
      $('#bt-kosong-teks').html('Data tahun ' + esc($('#bt-tahun').val()) + ' belum diproses.<br>Klik <b>Proses Data</b> untuk menghitungnya. Sebaiknya di luar jam sibuk scan.');
      $('#bt-info').text('');
      return;
    }
    $('#bt-info').html('Tanggal pesan ' + tanggal(rekap.dari) + ' – ' + tanggal(rekap.sampai) + ' · data diproses <b>' + tanggal(rekap.dibuat) + '</b>');
    POIN = rekap.poin;
    pilih = { jab: [], bln: [], orang: [], spick: [], spack: [], hit: [], sorang: [], stipe: [] };
    hal = { rekap: 1, bulan: 1, detail: 1, salah: 1 };
    isiPilihan();
    var bln = 0;
    rekap.jumlah_detail.forEach(function (c, i) { if (c) { bln = i; } });
    $('#d-bulan').html(BULAN.map(function (b, i) { return '<option value="' + (i + 1) + '">' + b + ' (' + num(rekap.jumlah_detail[i]) + ')</option>'; }).join('')).val(bln + 1);
    $('#s-bulan').html('<option value="0">Semua bulan</option>' + BULAN.map(function (b, i) { return '<option value="' + (i + 1) + '">' + b + '</option>'; }).join(''));
    gambar();
  }

  // ------------------------------------------------------------ pilihan ganda
  function daftarOpsi(nama) {
    var u = {};
    if (nama === 'jab') { rekap.orang.forEach(function (o) { o.jab.split(' / ').forEach(function (j) { if (j) { u[j] = 1; } }); }); return Object.keys(u).sort().map(function (j) { return [j, j]; }); }
    if (nama === 'bln') { return BULAN.map(function (b, i) { return [String(i + 1), b]; }); }
    if (nama === 'stipe') { return rekap.tipe_kesalahan.map(function (s) { return [s, s]; }); }
    if (nama === 'orang' || nama === 'sorang') { return rekap.orang.map(function (o) { return [o.nama + '|' + o.absen, o.nama + ' (' + o.absen + ')']; }); }
    if (nama === 'spick') { return rekap.status.pick.map(function (s) { return [s, s]; }); }
    if (nama === 'spack') { return rekap.status.pack.map(function (s) { return [s, s]; }); }
    return [['pick', 'Dihitung picking'], ['pack', 'Dihitung packing'], ['tidak', 'Tidak dihitung']];
  }
  function isiPilihan() {
    $root.find('.multi').each(function () {
      var nama = $(this).data('nama'), ops = daftarOpsi(nama);
      $(this).html('<button type="button" class="ctl"></button><div class="drop">' +
        (ops.length > 10 ? '<input type="text" class="ctl saring" placeholder="Ketik untuk mencari…">' : '') +
        '<div class="opsi">' + ops.map(function (o) { return '<label><input type="checkbox" value="' + esc(o[0]) + '"><span>' + esc(o[1]) + '</span></label>'; }).join('') + '</div></div>');
      labelPilihan($(this));
    });
  }
  function labelPilihan($m) {
    var n = pilih[$m.data('nama')].length;
    $m.children('button').toggleClass('aktif', n > 0).html(esc($m.data('judul')) + (n ? ' (' + n + ')' : '') + ' <i class="fa fa-caret-down"></i>');
  }
  function centang() {
    $root.find('.multi').each(function () {
      var nama = $(this).data('nama');
      $(this).find('input[type=checkbox]').each(function () { this.checked = pilih[nama].indexOf(this.value) > -1; });
      labelPilihan($(this));
    });
  }

  // ------------------------------------------------------------ rekap
  function hitung(o) {
    var x = { nama: o.nama, absen: o.absen, jab: o.jab, o: o, pick: jumlah(o.pick), sp: jumlah(o.salah_pick), pack: jumlah(o.pack), sk: jumlah(o.salah_pack) };
    x.mp = x.sp * POIN; x.mk = x.sk * POIN;
    x.bp = x.pick - x.mp; x.bk = x.pack - x.mk;
    x.kotor = x.pick + x.pack; x.minus = x.mp + x.mk; x.bersih = x.kotor - x.minus;
    return x;
  }
  var KOLOM = [['pick', 'Picking'], ['sp', 'Salah'], ['mp', 'Minus'], ['bp', 'Bersih Picking'], ['pack', 'Packing'], ['sk', 'Salah'], ['mk', 'Minus'],
    ['bk', 'Bersih Packing'], ['kotor', 'Total Kotor'], ['minus', 'Total Minus'], ['bersih', 'Total Bersih']];
  function total(list) {
    var t = {};
    KOLOM.forEach(function (c) { t[c[0]] = 0; });
    list.forEach(function (x) { KOLOM.forEach(function (c) { t[c[0]] += x[c[0]]; }); });
    return t;
  }
  function tersaring() {
    var q = $.trim($('#r-cari').val()).toLowerCase(), peran = $('#r-peran').val(), ada = $('#r-salah').val(), min = parseInt($('#r-min').val(), 10);
    var list = rekap.orang.map(hitung).filter(function (x) {
      if (q && x.nama.toLowerCase().indexOf(q) < 0 && x.absen.indexOf(q) < 0) { return false; }
      if (pilih.jab.length && !x.jab.split(' / ').some(function (j) { return pilih.jab.indexOf(j) > -1; })) { return false; }
      if (peran === 'keduanya' && !(x.pick > 0 && x.pack > 0)) { return false; }
      if (peran === 'pick' && !(x.pick > 0 && x.pack === 0)) { return false; }
      if (peran === 'pack' && !(x.pack > 0 && x.pick === 0)) { return false; }
      if ((ada === 'ada' && !(x.sp + x.sk)) || (ada === 'bersih' && (x.sp + x.sk))) { return false; }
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
  function th(k, teks, kelas, extra) {
    return '<th class="s ' + (kelas || '') + '" data-urut="' + k + '"' + (extra || '') + '>' + teks + (urut.k === k ? ' <i class="fa fa-caret-' + (urut.d > 0 ? 'up' : 'down') + '"></i>' : '') + '</th>';
  }
  function namaSel(x) { return '<span class="nama" data-orang="' + esc(x.nama + '|' + x.absen) + '" title="Lihat detail resinya">' + esc(x.nama) + '</span>'; }
  function salahSel(x, n, jenis) {
    return n ? '<span class="salah" data-orang="' + esc(x.nama + '|' + x.absen) + '" data-jenis="' + jenis + '" title="Lihat daftar kesalahannya">' + num(n) + '</span>' : '0';
  }

  function potong(list) {
    var n = Math.max(1, Math.ceil(list.length / per));
    if (hal[tab] > n) { hal[tab] = n; }
    var a = (hal[tab] - 1) * per;
    kaki(list.length, n, a, Math.min(a + per, list.length), rekap.orang.length, 'karyawan');
    return { a: a, baris: list.slice(a, a + per) };
  }

  function selRekap(x, k) {
    if (k === 'sp') { return '<td class="r">' + salahSel(x, x.sp, 'PICKER') + '</td>'; }
    if (k === 'sk') { return '<td class="r">' + salahSel(x, x.sk, 'PACKER') + '</td>'; }
    var kelas = /^(mp|mk|minus)$/.test(k) && x[k] ? ' minus' : (/^(bp|bk|bersih)$/.test(k) ? ' bersih' : '');
    return '<td class="r' + kelas + '">' + num(x[k]) + '</td>';
  }
  function gambarRekap(list, t) {
    var p = potong(list);
    var h = '<thead><tr><th>No</th>' + th('nama', 'Nama', 'lengket') + th('absen', 'No Absen') + th('jab', 'Jabatan') +
      KOLOM.map(function (c) { return th(c[0], c[1], 'r'); }).join('') + '</tr></thead><tbody>';
    h += p.baris.map(function (x, i) {
      return '<tr><td>' + (p.a + i + 1) + '</td><td class="lengket">' + namaSel(x) + '</td><td>' + esc(x.absen) + '</td><td>' + esc(x.jab) + '</td>' +
        KOLOM.map(function (c) { return selRekap(x, c[0]); }).join('') + '</tr>';
    }).join('') || '<tr><td colspan="15" class="kosong">Tidak ada karyawan yang cocok dengan filter.</td></tr>';
    h += '</tbody><tfoot><tr><td></td><td class="lengket">TOTAL</td><td colspan="2">' + num(list.length) + ' karyawan</td>' +
      KOLOM.map(function (c) { return '<td class="r">' + num(t[c[0]]) + '</td>'; }).join('') + '</tr></tfoot>';
    $('#bt-tabel').html(h);
  }

  function gambarBulan(list) {
    var p = potong(list), dua = mode === 'salah';
    var bln = BULAN.map(function (b, i) { return i; }).filter(function (i) { return !pilih.bln.length || pilih.bln.indexOf(String(i + 1)) > -1; });
    var kunci = { bersih: 'bersih', kotor: 'kotor', pick: 'pick', pack: 'pack' }[mode];
    var h = '<thead><tr>' + th('nama', 'Nama', 'lengket') + th('absen', 'No Absen');
    bln.forEach(function (m) {
      h += dua ? '<th class="r">' + BULAN[m].substr(0, 3) + ' Picker</th><th class="r">' + BULAN[m].substr(0, 3) + ' Packer</th>' : th('b' + m, BULAN[m].substr(0, 3), 'r');
    });
    h += (dua ? th('sp', 'Total Picker', 'r') + th('sk', 'Total Packer', 'r') : th(kunci, 'Total ' + mode, 'r')) + '</tr></thead><tbody>';
    h += p.baris.map(function (x) {
      var r = '<tr><td class="lengket">' + namaSel(x) + '</td><td>' + esc(x.absen) + '</td>';
      bln.forEach(function (m) {
        r += dua ? '<td class="r">' + num(x.o.salah_pick[m]) + '</td><td class="r">' + num(x.o.salah_pack[m]) + '</td>' : '<td class="r">' + num(nilaiBulan(x, m)) + '</td>';
      });
      return r + (dua ? '<td class="r">' + salahSel(x, x.sp, 'PICKER') + '</td><td class="r">' + salahSel(x, x.sk, 'PACKER') + '</td>' : '<td class="r"><b>' + num(x[kunci]) + '</b></td>') + '</tr>';
    }).join('') || '<tr><td class="kosong" colspan="28">Tidak ada karyawan yang cocok dengan filter.</td></tr>';
    h += '</tbody><tfoot><tr><td class="lengket">TOTAL</td><td></td>';
    var gp = 0, gk = 0, grand = 0;
    bln.forEach(function (m) {
      var pc = 0, pk = 0, v = 0;
      list.forEach(function (x) { pc += x.o.salah_pick[m]; pk += x.o.salah_pack[m]; v += nilaiBulan(x, m); });
      h += dua ? '<td class="r">' + num(pc) + '</td><td class="r">' + num(pk) + '</td>' : '<td class="r">' + num(v) + '</td>';
      gp += pc; gk += pk; grand += v;
    });
    $('#bt-tabel').html(h + (dua ? '<td class="r">' + num(gp) + '</td><td class="r">' + num(gk) + '</td>' : '<td class="r">' + num(grand) + '</td>') + '</tr></tfoot>');
  }

  function kartu(list, t) {
    var T = total(rekap.orang.map(hitung));
    var disaring = list.length !== rekap.orang.length;
    function ket2(semua) { return disaring ? 'dari ' + num(semua) + ' seluruhnya' : (pilih.bln.length ? pilih.bln.length + ' bulan dipilih' : 'setahun'); }
    $('#k-pick').text(num(t.pick)); $('#k-pick-s').text(ket2(T.pick));
    $('#k-pack').text(num(t.pack)); $('#k-pack-s').text(ket2(T.pack));
    $('#k-semua').text(num(t.kotor)); $('#k-semua-s').text(ket2(T.kotor));
    $('#k-minus').text(t.minus ? '−' + num(t.minus) : '0'); $('#k-minus-s').text(num(t.sp) + ' salah picker · ' + num(t.sk) + ' salah packer');
    $('#k-bersih').text(num(t.bersih)); $('#k-bersih-s').text(ket2(T.bersih));
    $('#k-orang').text(num(list.length)); $('#k-orang-s').text(disaring ? 'dari ' + num(rekap.orang.length) : 'semua karyawan');
  }

  var FILTER = { rekap: '#f-rekap', bulan: '#f-rekap', detail: '#f-detail', salah: '#f-salah' };
  function chips() {
    var c = [];
    $(FILTER[tab] || []).find('.multi').each(function () {
      var $m = $(this), nama = $m.data('nama');
      pilih[nama].forEach(function (v) {
        var teks = $m.find('input[type=checkbox]').filter(function () { return this.value === v; }).next().text();
        c.push('<span class="chip" data-nama="' + nama + '" data-nilai="' + esc(v) + '">' + esc($m.data('judul')) + ': ' + esc(teks) + ' &times;</span>');
      });
    });
    $('#bt-chips').html(c.join(''));
  }

  function gambar() {
    if (!rekap) { return; }
    $root.find('.bt-tabs button').removeClass('on').filter('[data-tab=' + tab + ']').addClass('on');
    $('#f-rekap').toggle(tab === 'rekap' || tab === 'bulan');
    $('#r-mode').toggle(tab === 'bulan');
    $('#f-detail').toggle(tab === 'detail');
    $('#f-salah').toggle(tab === 'salah');
    $('#bt-kaki').toggle(tab !== 'ket');
    var list = tersaring(), t = total(list);
    kartu(list, t);
    chips();
    $('#bt-wrap').removeClass('muat');
    if (tab === 'rekap') { gambarRekap(list, t); }
    else if (tab === 'bulan') { gambarBulan(list); }
    else if (tab === 'ket') {
      $('#bt-tabel').html('<thead><tr><th>Keterangan</th><th>Penjelasan</th></tr></thead><tbody class="ket">' + ket.map(function (k) { return '<tr><td><b>' + esc(k[0]) + '</b></td><td>' + esc(k[1]) + '</td></tr>'; }).join('') + '</tbody>');
    } else if (tab === 'salah') { muatSalah(); }
    else { muatDetail(); }
  }

  // ------------------------------------------------------------ daftar kesalahan
  function muatSalah() {
    if (xhrDetail) { xhrDetail.abort(); }
    $('#bt-wrap').addClass('muat');
    $('#bt-jumlah').html('<i class="fa fa-spinner fa-spin"></i> Mencari…');
    var diminta = hal.salah;
    var x = xhrDetail = $.ajax({
      url: URL + '/kesalahan', dataType: 'json', cache: false,
      data: {
        tahun: $('#bt-tahun').val(), bulan: $('#s-bulan').val(), q: $.trim($('#s-cari').val()), orang: pilih.sorang, jenis: $('#s-jenis').val(),
        tipe: pilih.stipe, dipotong: $('#s-potong').val(), halaman: diminta, per: per
      }
    }).done(function (res) {
      if (!hidup() || x !== xhrDetail || tab !== 'salah') { return; }
      $('#bt-wrap').removeClass('muat');
      if (res.code !== 200) { galat(res.message); return; }
      galat('');
      var d = res.data, n = Math.max(1, Math.ceil(d.total / per));
      if (diminta > n) { hal.salah = n; muatSalah(); return; }
      var a = (diminta - 1) * per;
      kaki(d.total, n, a, a + d.baris.length, d.semua, 'kesalahan');
      var h = '<thead><tr><th>No</th><th>Tanggal Pesan</th><th>No Resi</th><th>No Pesanan</th><th>SKU</th><th>Jenis</th><th>Tipe Kesalahan</th><th>Nama</th><th>Tanggal Lapor</th><th>Dipotong</th><th>Alasan</th></tr></thead><tbody>';
      h += d.baris.map(function (v, i) {
        return '<tr><td>' + num(a + i + 1) + '</td><td>' + (tanggal(v[0]) || '-') + '</td><td>' + esc(v[2]) + '</td><td>' + esc(v[3]) + '</td><td class="sku">' + esc(v[4]) + '</td><td>' + esc(v[5]) +
          '</td><td>' + esc(v[6]) + '</td><td>' + (v[7] ? esc(v[7]) + ' <span class="info">' + esc(v[8]) + '</span>' : '-') + '</td><td>' + tanggal(v[9]) +
          '</td><td><span class="tag ' + (v[10] === 'YA' ? 'ya' : 'tdk') + '">' + v[10] + '</span></td><td>' + esc(v[11]) + '</td></tr>';
      }).join('') || '<tr><td colspan="11" class="kosong">Tidak ada kesalahan yang cocok dengan filter.</td></tr>';
      $('#bt-tabel').html(h + '</tbody>');
      $('#bt-wrap').scrollTop(0);
    }).fail(function (xhr, st) {
      if (st === 'abort' || !hidup()) { return; }
      $('#bt-wrap').removeClass('muat'); $('#bt-jumlah').text(''); galat('Daftar kesalahan gagal dimuat.');
    });
  }

  // ------------------------------------------------------------ detail resi
  function muatDetail() {
    if (xhrDetail) { xhrDetail.abort(); }
    $('#bt-wrap').addClass('muat');
    $('#bt-jumlah').html('<i class="fa fa-spinner fa-spin"></i> Mencari…');
    var diminta = hal.detail;
    var x = xhrDetail = $.ajax({
      url: URL + '/detail', dataType: 'json', cache: false,
      data: {
        tahun: $('#bt-tahun').val(), bulan: $('#d-bulan').val(), q: $.trim($('#d-cari').val()), orang: pilih.orang, peran: $('#d-peran').val(),
        status_pick: pilih.spick, status_pack: pilih.spack, hitung: pilih.hit, sku: $('#d-sku').val(), dari: $('#d-dari').val(), sampai: $('#d-sampai').val(),
        halaman: diminta, per: per
      }
    }).done(function (res) {
      if (!hidup() || x !== xhrDetail || tab !== 'detail') { return; }
      $('#bt-wrap').removeClass('muat');
      if (res.code !== 200) { galat(res.message); return; }
      galat('');
      var d = res.data, n = Math.max(1, Math.ceil(d.total / per));
      if (diminta > n) { hal.detail = n; muatDetail(); return; }
      var a = (diminta - 1) * per;
      kaki(d.total, n, a, a + d.baris.length, d.semua, 'resi');
      var h = '<thead><tr><th>No</th><th>Tanggal Pesan</th><th>No Pesanan</th><th>No Resi</th><th>SKU</th><th>Jml SKU</th><th>Qty</th><th>Tanggal Picking</th><th>Picker</th><th>Status Picking</th><th>Tanggal Packing</th><th>Packer</th><th>Status Packing</th><th>Dihitung Picking</th><th>Dihitung Packing</th></tr></thead><tbody>';
      h += d.baris.map(function (v, i) {
        function ya(s) { return '<span class="tag ' + (s === 'YA' ? 'ya' : 'tdk') + '">' + s + '</span>'; }
        function org(nama, no) { return nama ? esc(nama) + ' <span class="info">' + esc(no) + '</span>' : '-'; }
        return '<tr><td>' + num(a + i + 1) + '</td><td>' + tanggal(v[0]) + '</td><td>' + esc(v[1]) + '</td><td>' + esc(v[2]) + '</td><td class="sku">' + esc(v[3]) + '</td><td class="r">' + esc(v[4]) + '</td><td class="r">' + esc(v[5]) + '</td><td>' +
          tanggal(v[6]) + '</td><td>' + org(v[7], v[8]) + '</td><td>' + esc(v[9]) + '</td><td>' + tanggal(v[10]) + '</td><td>' + org(v[11], v[12]) + '</td><td>' + esc(v[13]) + '</td><td>' + ya(v[14]) + '</td><td>' + ya(v[15]) + '</td></tr>';
      }).join('') || '<tr><td colspan="15" class="kosong">Tidak ada resi yang cocok dengan filter di bulan ini.</td></tr>';
      $('#bt-tabel').html(h + '</tbody>');
      $('#bt-wrap').scrollTop(0);
    }).fail(function (xhr, st) {
      if (st === 'abort' || !hidup()) { return; }
      $('#bt-wrap').removeClass('muat'); $('#bt-jumlah').text(''); galat('Detail gagal dimuat.');
    });
  }

  function kaki(total, n, a, b, semua, satuan) {
    $('#bt-jumlah').text(total ? 'Menampilkan ' + num(a + 1) + '–' + num(b) + ' dari ' + num(total) + ' ' + satuan + (total !== semua ? ' (disaring dari ' + num(semua) + ')' : '') : '0 ' + satuan);
    $('#bt-hal').text('Hal. ' + num(hal[tab]) + ' / ' + num(n)).data('n', n);
    $root.find('[data-hal=awal],[data-hal=mundur]').prop('disabled', hal[tab] <= 1);
    $root.find('[data-hal=maju],[data-hal=akhir]').prop('disabled', hal[tab] >= n);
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
    $('#bt-waktu').text('sudah ' + Math.floor(proses.detik / 60) + ' mnt ' + (proses.detik % 60) + ' dtk');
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

  // ------------------------------------------------------------ kejadian
  function ulang() { hal[tab] = 1; gambar(); }
  function ulangNanti() { clearTimeout(tunda); tunda = setTimeout(function () { if (hidup()) { ulang(); } }, 350); }

  $('#bt-tahun').on('change', function () { rekap = null; $('#bt-isi').hide(); muat(); });
  $('#bt-proses').on('click', function () {
    var thn = $('#bt-tahun').val();
    if (!window.confirm('Hitung ulang data tahun ' + thn + '?\n\nProses membaca jutaan baris scan dan menyusun Excel (beberapa menit). Sebaiknya dijalankan di luar jam sibuk.')) { return; }
    var $b = $(this).prop('disabled', true);
    galat('');
    $.ajax({ url: URL + '/mulai-proses', type: 'POST', data: { tahun: thn }, dataType: 'json' })
      .done(function (res) {
        if (!hidup()) { return; }
        if (res.code !== 200) { $b.prop('disabled', false); galat(res.message); return; }
        pantau({ status: 'menunggu', persen: 0, tahap: 'Menunggu proses dimulai', detik: 0 });
      })
      .fail(function () { $b.prop('disabled', false); galat('Proses gagal dimulai.'); });
  });
  $('#bt-export').on('click', function () {
    var thn = $('#bt-tahun').val();
    $('#bt-unduhan').html('<i class="fa fa-download"></i> Mengunduh 2 file: <a href="' + URL + '/unduh/rekap?tahun=' + thn + '">' + esc(berkas.rekap.nama) + '</a> (' + mb(berkas.rekap.ukuran) + ') dan <a href="' +
      URL + '/unduh/lengkap?tahun=' + thn + '">' + esc(berkas.lengkap.nama) + '</a> (' + mb(berkas.lengkap.ukuran) + '). Isinya seluruh data tahun ' + esc(thn) + ', tidak mengikuti filter. ' +
      'Bila browser hanya menyimpan satu, izinkan unduhan ganda atau klik nama filenya. File lengkap berat dibuka: gunakan komputer dengan RAM besar.').show();
    ['rekap', 'lengkap'].forEach(function (j, i) {
      setTimeout(function () {
        var a = document.createElement('a');
        a.href = URL + '/unduh/' + j + '?tahun=' + thn; a.download = '';
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
      }, i * 1200);
    });
  });
  $root.on('click', '.bt-tabs button', function () { tab = $(this).data('tab'); galat(''); if (xhrDetail) { xhrDetail.abort(); } gambar(); });
  $('#r-cari, #r-min, #d-cari, #s-cari').on('input', ulangNanti);
  $('#r-peran, #r-salah, #d-bulan, #d-peran, #d-sku, #d-dari, #d-sampai, #s-bulan, #s-jenis, #s-potong').on('change', ulang);
  $('#bt-per').on('change', function () { per = +this.value; hal = { rekap: 1, bulan: 1, detail: 1, salah: 1 }; gambar(); });
  $root.on('click', '[data-hal]', function () {
    var n = $('#bt-hal').data('n') || 1, a = $(this).data('hal');
    hal[tab] = a === 'awal' ? 1 : (a === 'akhir' ? n : Math.min(n, Math.max(1, hal[tab] + (a === 'maju' ? 1 : -1))));
    gambar();
  });
  $root.on('click', '#r-mode button', function () { mode = $(this).data('mode'); urut = { k: 'absen', d: 1 }; $(this).addClass('on').siblings().removeClass('on'); gambar(); });
  $root.on('click', 'th[data-urut]', function () {
    var k = $(this).data('urut');
    urut = urut.k === k ? { k: k, d: -urut.d } : { k: k, d: /^(nama|absen|jab)$/.test(k) ? 1 : -1 };
    ulang();
  });
  $root.on('click', '[data-reset]', function () {
    var apa = $(this).data('reset');
    if (apa === 'rekap') { $('#r-cari, #r-min').val(''); $('#r-peran, #r-salah').val(''); pilih.jab = []; pilih.bln = []; urut = { k: 'absen', d: 1 }; }
    else if (apa === 'salah') { resetSalah(); }
    else { $('#d-cari, #d-dari, #d-sampai').val(''); $('#d-peran, #d-sku').val(''); pilih.orang = []; pilih.spick = []; pilih.spack = []; pilih.hit = []; }
    centang(); ulang();
  });
  function resetSalah() { $('#s-cari').val(''); $('#s-jenis, #s-potong').val(''); $('#s-bulan').val('0'); pilih.sorang = []; pilih.stipe = []; }
  $root.on('click', '.salah', function () {
    resetSalah();
    pilih.sorang = [String($(this).attr('data-orang'))];
    $('#s-jenis').val($(this).data('jenis')); $('#s-potong').val('YA');
    if (pilih.bln.length === 1) { $('#s-bulan').val(pilih.bln[0]); }
    tab = 'salah'; hal.salah = 1; centang(); gambar();
  });
  $root.on('click', '.chip', function () {
    var nama = $(this).data('nama'), v = String($(this).attr('data-nilai'));
    pilih[nama] = pilih[nama].filter(function (x) { return x !== v; });
    centang(); ulang();
  });
  $root.on('click', '.nama', function () {
    var v = String($(this).attr('data-orang'));
    pilih.orang = [v]; pilih.spick = []; pilih.spack = []; pilih.hit = [];
    $('#d-cari, #d-dari, #d-sampai').val(''); $('#d-peran, #d-sku').val('');
    if (pilih.bln.length) { $('#d-bulan').val(pilih.bln[0]); }
    tab = 'detail'; hal.detail = 1; centang(); gambar();
  });
  $root.on('click', '.multi > button', function () { var $m = $(this).parent(), buka = !$m.hasClass('buka'); $root.find('.multi').removeClass('buka'); $m.toggleClass('buka', buka); $m.find('.saring').focus(); });
  $root.on('input', '.multi .saring', function () {
    var q = this.value.toLowerCase();
    $(this).next().children('label').each(function () { $(this).toggle($(this).text().toLowerCase().indexOf(q) > -1); });
  });
  $root.on('change', '.multi input[type=checkbox]', function () {
    var $m = $(this).closest('.multi');
    pilih[$m.data('nama')] = $m.find('input:checked').map(function () { return this.value; }).get();
    labelPilihan($m); ulangNanti();
  });
  $(document).off('.bonustahunan').on('click.bonustahunan keydown.bonustahunan', function (e) {
    if (e.type === 'keydown' ? e.key === 'Escape' : !$(e.target).closest('#bt-root .multi').length) { $('#bt-root .multi').removeClass('buka'); }
  });

  muat();
})();
</script>
