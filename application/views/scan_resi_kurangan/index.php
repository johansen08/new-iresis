<?php
// TIM CS > Scan Resi Kurangan. Aturan dan data: docs/SCAN_RESI_KURANGAN.md
if (!empty($akses_ditolak)): ?>
<div class="alert alert-danger" style="margin:20px">Anda tidak punya akses ke menu Scan Resi Kurangan.</div>
<?php return; endif; ?>
<style>
  .rk { --primary: #4f46e5; --primary-light: rgba(79,70,229,.1); --slate: #f8fafc; --line: #e2e8f0; --txt: #334155; --muted: #64748b;
        font-family: 'Inter', 'Segoe UI', sans-serif; color: #1e293b; }
  .rk-card { background: #fff; border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0,0,0,.05); margin-bottom: 18px; }
  .rk-card-h { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px 24px; padding: 14px 20px; border-bottom: 1px solid var(--line); }
  .rk-title { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 16px; }
  .rk-tools { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; }
  .rk-card-h h2 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; font-family: 'Outfit', 'Inter', sans-serif; }
  .rk-card-b { padding: 18px 20px; }

  .rk-scan { width: 100%; height: 56px; padding: 0 16px; font-size: 22px; font-weight: 600; letter-spacing: .02em; border: 2px solid var(--primary); border-radius: 10px; color: #0f172a; background: #fff; box-sizing: border-box; }
  .rk-scan:focus { outline: none; box-shadow: 0 0 0 4px var(--primary-light); }
  .rk-hint { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 4px 20px; font-size: 12.5px; color: var(--muted); }
  .rk-hint li { display: flex; align-items: center; gap: 6px; }
  .rk-hint i { width: 14px; text-align: center; color: var(--primary); }

  .rk-res { display: flex; align-items: center; gap: 14px; margin-top: 14px; padding: 14px 16px; border-radius: 10px; border: 1px solid var(--line); background: var(--slate); min-height: 64px; }
  .rk-dot { flex: none; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 700; color: #fff; background: #94a3b8; }
  .rk-tt { font-size: 13px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .rk-rn { font-size: 18px; font-weight: 700; color: #0f172a; word-break: break-all; }
  .rk-msg { font-size: 13px; color: var(--txt); margin-top: 1px; }
  .rk-res.ok  { background: #ecfdf5; border-color: #6ee7b7; } .rk-res.ok .rk-dot { background: #10b981; } .rk-res.ok .rk-tt { color: #047857; }
  .rk-res.dbl { background: #fffbeb; border-color: #fcd34d; } .rk-res.dbl .rk-dot { background: #f59e0b; } .rk-res.dbl .rk-tt { color: #b45309; }
  .rk-res.err { background: #fef2f2; border-color: #fca5a5; } .rk-res.err .rk-dot { background: #ef4444; } .rk-res.err .rk-tt { color: #b91c1c; }
  .rk-res.wait .rk-dot { background: #6366f1; }
  .rk-res.pop { animation: rkpop .35s ease; }
  @keyframes rkpop { 0% { transform: scale(.97); } 60% { transform: scale(1.015); } 100% { transform: scale(1); } }

  .rk-stat { display: flex; gap: 8px; flex-wrap: wrap; }
  .rk-chip { display: inline-flex; align-items: center; gap: 6px; height: 28px; padding: 0 12px; box-sizing: border-box; border-radius: 999px; background: var(--slate); border: 1px solid var(--line); font-size: 12.5px; color: var(--muted); }
  .rk-chip b { color: #0f172a; font-size: 14px; font-variant-numeric: tabular-nums; }
  .rk-search { position: relative; width: 260px; max-width: 100%; }
  .rk-search i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #94a3b8; }
  .rk-search input { width: 100%; height: 36px; padding: 0 12px 0 32px; border: 1px solid var(--line); border-radius: 8px; font-size: 13.5px; box-sizing: border-box; }
  .rk-search input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); }

  .rk-periode { display: inline-flex; align-items: center; gap: 8px; height: 36px; margin: 0; padding: 0 12px; border: 1px solid var(--line); border-radius: 8px; background: #fff; cursor: pointer; }
  .rk-periode:hover { border-color: var(--primary); }
  .rk-periode input { width: 180px; border: 0; background: transparent; font-size: 13.5px; font-weight: 600; color: var(--txt); cursor: pointer; padding: 0; }
  .rk-periode input:focus { outline: none; }
  .rk-periode .fa-calendar { color: #94a3b8; }
  .rk-periode a { color: #94a3b8; } .rk-periode a:hover { color: #dc2626; }
  .rk-wrap { border: 1px solid var(--line); border-radius: 10px; overflow-x: auto; background: #fff; }
  table.rk-table { width: 100% !important; margin: 0 !important; border-collapse: separate; border-spacing: 0; table-layout: fixed; min-width: 720px; }
  .rk-table th:nth-child(1), .rk-table td:nth-child(1) { width: 26%; }
  .rk-table th:nth-child(2), .rk-table td:nth-child(2) { width: 20%; }
  .rk-table th:nth-child(3), .rk-table td:nth-child(3) { width: 22%; white-space: nowrap; }
  .rk-table th:nth-child(4), .rk-table td:nth-child(4) { width: 22%; }
  .rk-table td:nth-child(4) { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .rk-table > thead > tr > th { padding: 10px 14px; background: var(--slate); border-bottom: 1px solid var(--line); border-top: 0; font-size: 11.5px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); white-space: nowrap; }
  .rk-table > tbody > tr > td { padding: 10px 14px; border-top: 0; border-bottom: 1px solid #f1f5f9; font-size: 13.5px; color: var(--txt); vertical-align: middle; }
  .rk-table > tbody > tr:nth-child(even) > td { background: #fafbfd; }
  .rk-table > tbody > tr:hover > td { background: #f1f5ff; }
  .rk-table > tbody > tr:last-child > td { border-bottom: 0; }
  .rk-table > tbody > tr.rk-baru > td { animation: rkbaru 3s ease-out; }
  @keyframes rkbaru { 0%, 55% { background: #d1fae5; } 100% { background: transparent; } }
  .rk-resi { font-weight: 700; color: #0f172a; font-variant-numeric: tabular-nums; word-break: break-all; }
  .rk-tgl { font-weight: 600; color: #0f172a; margin-right: 8px; } .rk-jam { color: var(--muted); font-variant-numeric: tabular-nums; }
  .rk-oleh { font-weight: 600; color: #0f172a; }
  .rk-skus { display: flex; flex-wrap: wrap; gap: 4px 12px; }
  .rk-cp { display: inline-flex; align-items: center; gap: 6px; max-width: 100%; }
  .rk-salin { flex: none; width: 24px; height: 24px; padding: 0; border: 1px solid transparent; border-radius: 6px; background: transparent; color: #94a3b8; font-size: 13px; line-height: 1; cursor: pointer; opacity: .55; transition: opacity .15s, color .15s, background .15s; }
  tr:hover .rk-salin, .rk-salin:focus { opacity: 1; }
  .rk-salin:hover { color: var(--primary); background: var(--primary-light); }
  .rk-salin.ok { color: #059669; background: #ecfdf5; opacity: 1; }
  .rk-sku { font-weight: 700; color: #0f172a; word-break: break-all; }
  .rk-kosong { color: #cbd5e1; }
  .rk-res.pilih { background: #eef2ff; border-color: #a5b4fc; } .rk-res.pilih .rk-dot { background: #4f46e5; } .rk-res.pilih .rk-tt { color: #4338ca; }
  .rk-pilih { margin-top: 12px; padding: 14px 16px; border: 2px solid #a5b4fc; border-radius: 10px; background: #fff; display: none; }
  .rk-pilih-h { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px 16px; margin-bottom: 12px; font-size: 13px; color: var(--muted); }
  .rk-pilih-h b { color: #0f172a; font-size: 14px; }
  .rk-opsi { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; }
  .rk-opsi button { display: flex; align-items: center; gap: 12px; width: 100%; padding: 12px 14px; text-align: left; border: 1px solid var(--line); border-radius: 10px; background: var(--slate); cursor: pointer; font-family: inherit; }
  .rk-opsi button:hover, .rk-opsi button:focus { border-color: var(--primary); background: #eef2ff; outline: none; }
  .rk-opsi button[disabled] { opacity: .55; cursor: default; }
  .rk-opsi button.on { border-color: var(--primary); background: #eef2ff; box-shadow: inset 0 0 0 1px var(--primary); }
  .rk-opsi button.on .no { background: #059669; }
  .rk-pilih-a { flex: none; margin-left: auto; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .rk-multi { display: inline-flex; align-items: center; gap: 6px; margin: 0; padding: 0 10px; height: 32px; border: 1px solid var(--line); border-radius: 8px; background: #fff; font-size: 13px; font-weight: 600; color: var(--txt); cursor: pointer; user-select: none; }
  .rk-multi input { margin: 0; }
  .rk-eskus { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 4px; }
  .rk-eskus label { display: inline-flex; align-items: center; gap: 6px; margin: 0; font-weight: 600; font-size: 14px; cursor: pointer; }
  .rk-eskus input { margin: 0; }
  #rk-edit-skuwrap { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--line); display: none; }
  #rk-edit-skuwrap .rk-eh { display: flex; justify-content: space-between; align-items: center; font-size: 13px; color: var(--muted); }
  .rk-pilih-a .rk-btn { height: 32px; padding: 0 12px; }
  .rk-opsi .no { flex: none; width: 28px; height: 28px; border-radius: 50%; background: #4f46e5; color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; }
  .rk-opsi .sk { font-size: 16px; font-weight: 700; color: #0f172a; word-break: break-all; }
  .rk-opsi .nm { font-size: 12.5px; color: var(--txt); }
  .rk-opsi .q { margin-left: auto; flex: none; font-size: 12.5px; color: var(--muted); white-space: nowrap; }
  .rk-table th:last-child, .rk-table td:last-child { width: 84px; text-align: right; }
  .rk-aksi { display: flex; gap: 2px; justify-content: flex-end; }
  .rk-ibtn { width: 30px; height: 30px; border: 1px solid transparent; border-radius: 8px; background: transparent; color: #64748b; cursor: pointer; }
  .rk-ibtn:hover { background: #fff; border-color: var(--line); color: var(--primary); }
  .rk-ibtn.rk-hapus:hover { color: #dc2626; background: #fef2f2; border-color: #fecaca; }
  .rk-foot { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; padding: 10px 4px 0; font-size: 13px; color: var(--muted); }
  .rk-foot .dataTables_length label { margin: 0; font-weight: 400; display: flex; align-items: center; gap: 8px; white-space: nowrap; }
  .rk-pager { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
  .rk-foot .dataTables_length select { height: 30px; border: 1px solid #cbd5e1; border-radius: 8px; padding: 0 6px; background: #fff; }
  .rk-foot .dataTables_paginate { margin: 0; }
  .rk-tools .rk-btn { height: 36px; padding: 0 14px; font-size: 13.5px; white-space: nowrap; }
  .rk-btn { height: 38px; padding: 0 18px; border: 0; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; }
  .rk-btn-p { background: #4f46e5; color: #fff; } .rk-btn-p:hover { background: #4338ca; } .rk-btn-p[disabled] { opacity: .6; cursor: default; }
  .rk-btn-s { background: #fff; color: #334155; border: 1px solid #e2e8f0; }
  #rk-modal .form-control { height: 44px; font-size: 18px; font-weight: 600; }
</style>

<div class="rk" id="rk-root">
  <!-- Scan: kursor dikunci di sini -->
  <div class="rk-card">
    <div class="rk-card-h"><h2><i class="fa fa-barcode"></i> Scan Resi Kurangan</h2></div>
    <div class="rk-card-b">
      <input type="text" class="rk-scan" id="rk-scan" placeholder="Scan nomor resi di sini…" autocomplete="off" spellcheck="false" autofocus>
      <ul class="rk-hint">
        <li><i class="fa fa-lock"></i> Kursor terkunci di kolom scan; kolom otomatis kosong setelah Enter.</li>
        <li><i class="fa fa-cube"></i> Resi 1 SKU (satuan/spesial) langsung tersimpan beserta SKU kurangnya.</li>
        <li><i class="fa fa-cubes"></i> Resi kombinasi: klik SKU yang kurang (atau ketik nomornya di kolom scan).</li>
      </ul>

      <div class="rk-res" id="rk-res" aria-live="polite">
        <div class="rk-dot" id="rk-dot">·</div>
        <div>
          <div class="rk-tt" id="rk-tt">Siap scan</div>
          <div class="rk-rn" id="rk-rn">Scan resi paket yang kurang</div>
          <div class="rk-msg" id="rk-msg"></div>
        </div>
      </div>

      <!-- Resi kombinasi: pilih SKU yang kurang -->
      <div class="rk-pilih" id="rk-pilih">
        <div class="rk-pilih-h">
          <div>Klik SKU yang kurang atau ketik nomornya. Lebih dari 1 SKU: centang opsi, pilih semua, lalu Simpan (Enter di kolom kosong). <span id="rk-pilih-resi" style="display:none"></span></div>
          <div class="rk-pilih-a">
            <button type="button" class="rk-btn rk-btn-s" id="rk-pilih-semua" title="Tandai semua SKU pada resi ini sebagai kurang">Pilih semua</button>
            <label class="rk-multi" title="Centang kalau lebih dari 1 SKU pada resi ini yang kurang"><input type="checkbox" id="rk-multi"> Lebih dari 1 SKU kurang</label>
            <button type="button" class="rk-btn rk-btn-p" id="rk-pilih-simpan" style="display:none">Simpan (<span id="rk-n-pilih">0</span>)</button>
            <button type="button" class="rk-btn rk-btn-s" id="rk-pilih-batal">Batal (Esc)</button>
          </div>
        </div>
        <div class="rk-opsi" id="rk-opsi"></div>
      </div>
    </div>
  </div>

  <!-- Tabel resi kurangan -->
  <div class="rk-card">
    <div class="rk-card-h">
      <div class="rk-title">
        <h2>Daftar Resi Kurangan</h2>
        <div class="rk-stat">
          <span class="rk-chip">Hari ini <b id="rk-n-hari">&ndash;</b></span>
          <span class="rk-chip">Total <b id="rk-n-total">&ndash;</b></span>
        </div>
      </div>
      <div class="rk-tools">
        <label class="rk-periode" title="Filter tanggal scan"><i class="fa fa-calendar"></i><input type="text" id="rk-periode" readonly placeholder="Semua tanggal"><a href="javascript:void(0)" id="rk-periode-reset" title="Hapus filter tanggal" style="display:none"><i class="fa fa-times"></i></a></label>
        <div class="rk-search"><i class="fa fa-search"></i><input type="text" id="rk-cari" placeholder="Cari resi, SKU, atau scanner…" autocomplete="off"></div>
        <button type="button" class="rk-btn rk-btn-s" id="rk-export" title="Unduh daftar (sesuai periode &amp; pencarian yang aktif) sebagai Excel"><i class="fa fa-file-excel-o"></i> Export Excel</button>
      </div>
    </div>
    <div class="rk-card-b">
      <div class="rk-wrap">
        <table class="rk-table table" id="rk-table">
          <thead><tr><th>No. Resi</th><th>SKU Kurang</th><th>Tanggal &amp; Waktu Scan</th><th>Scan By</th><th style="text-align:right">Aksi</th></tr></thead>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Edit nomor resi (untuk salah scan) -->
<div class="modal fade" id="rk-modal" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
        <h4 class="modal-title">Edit Resi Kurangan</h4>
      </div>
      <div class="modal-body">
        <p style="margin-bottom:10px;color:#64748b">Ganti nomor resi kalau salah scan, atau ubah SKU yang kurang. Waktu scan dan nama scanner tidak berubah.</p>
        <input type="text" class="form-control" id="rk-edit-resi" autocomplete="off" spellcheck="false">
        <input type="hidden" id="rk-edit-id">
        <div id="rk-edit-skuwrap">
          <div class="rk-eh"><span>SKU yang kurang pada resi ini:</span><a href="javascript:void(0)" id="rk-edit-semua">Pilih semua</a></div>
          <div class="rk-eskus" id="rk-edit-skus"></div>
        </div>
        <div class="text-danger" id="rk-edit-err" style="margin-top:8px;display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="rk-btn rk-btn-s" data-dismiss="modal">Batal</button>
        <button type="button" class="rk-btn rk-btn-p" id="rk-edit-simpan">Simpan</button>
      </div>
    </div>
  </div>
</div>

<script type="text/javascript">
(function () {
    var URL_SCAN = '<?= base_url('scan-resi-kurangan/scan') ?>';
    var URL_DATA = '<?= base_url('scan-resi-kurangan/get-data') ?>';
    var URL_EDIT = '<?= base_url('scan-resi-kurangan/edit') ?>';
    var URL_EXPORT = '<?= base_url('scan-resi-kurangan/export') ?>';
    var URL_OPSI = '<?= base_url('scan-resi-kurangan/opsi-sku') ?>';
    var URL_HAPUS = '<?= base_url('scan-resi-kurangan/hapus') ?>';

    var SUARA = {pilih: 'audio-alexis', ok: 'audio-alexis', 'double': 'audio-sudah-scan', kosong: 'audio-wrong', gagal: 'audio-wrong', ditolak: 'audio-wrong'};
    var JUDUL = {pilih: 'Pilih SKU yang kurang', ok: 'Berhasil ditambahkan', 'double': 'Double — sudah tercatat', kosong: 'Resi kosong', gagal: 'Gagal menyimpan', ditolak: 'Tidak ada akses'};

    var NS = '.rkkurangan';
    $(document).off(NS);   // buka ulang menu: lepas handler dari pembukaan sebelumnya

    var $scan = $('#rk-scan');
    var antrian = [], sibuk = false, barusId = null, reloadTunda = null;
    var pilihan = null;   // resi kombinasi yang menunggu SKU dipilih: {resi, item, opsi}

    function hidup() { return document.getElementById('rk-scan') !== null; }   // false setelah pindah menu (SPA)
    function suara(id) {
        if (typeof suaraScan === 'function') { suaraScan(id); return; }
        var el = document.getElementById(id);
        if (el) { try { el.currentTime = 0; } catch (e) {} el.play(); }
    }
    function noty_(teks, tipe) { if (typeof noty === 'function') { noty({text: teks, layout: 'topRight', type: tipe || 'information', timeout: 3000}); } }
    function angka(n) { return Number(n).toLocaleString('id-ID'); }

    // ---------------------------------------------------------------- tabel
    var tabel = $('#rk-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: {url: URL_DATA, type: 'POST', data: function (d) { d.periode = $('#rk-periode').val(); }, dataSrc: function (j) {
            if (j && typeof j.hari_ini !== 'undefined') {
                $('#rk-n-hari').text(angka(j.hari_ini));
                $('#rk-n-total').text(angka(j.recordsTotal));
            }
            return j.data || [];
        }},
        columns: [{data: 0}, {data: 1}, {data: 2}, {data: 3}, {data: 4, orderable: false}],
        order: [[2, 'desc']],
        pageLength: 25,
        autoWidth: false,
        searching: true,
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
        dom: 't<"rk-foot"<"rk-info"i><"rk-pager"lp>>',
        language: {
            emptyTable: 'Belum ada resi kurangan. Scan resi di atas untuk menambahkan.',
            zeroRecords: 'Tidak ada resi yang cocok dengan pencarian.',
            info: 'Menampilkan _START_&ndash;_END_ dari _TOTAL_ resi',
            infoEmpty: 'Menampilkan 0 resi',
            infoFiltered: '',
            lengthMenu: 'Baris per halaman _MENU_',
            processing: 'Memuat...',
            paginate: {previous: '&lsaquo;', next: '&rsaquo;'}
        },
        drawCallback: function () {
            if (barusId) {   // sorot baris yang baru discan
                $('#rk-table .rk-resi[data-id="' + barusId + '"]').closest('tr').addClass('rk-baru');
                barusId = null;
            }
        }
    });

    var tundaCari = null;
    $('#rk-cari').on('input', function () {
        var v = this.value;
        clearTimeout(tundaCari);
        tundaCari = setTimeout(function () { tabel.search(v).draw(); }, 300);
    });

    function muatUlang() {   // balik ke halaman 1 supaya resi baru (urut terbaru) langsung kelihatan
        clearTimeout(reloadTunda);
        reloadTunda = setTimeout(function () { if (!hidup()) { return; }
            // Filter tanggal yang berakhir sebelum hari ini tidak akan menampilkan resi yang baru discan: lepas filternya.
            var akhir = ($('#rk-periode').val() || '').split(' - ')[1];
            if (akhir && akhir < moment().format('YYYY-MM-DD')) { setPeriode(null); } else { tabel.ajax.reload(null, true); } }, 120);
    }

    // ---------------------------------------------------------------- banner
    function banner(kls, titik, judul, resi, pesan) {
        var $r = $('#rk-res');
        $r.attr('class', 'rk-res ' + kls);
        void $r[0].offsetWidth;   // mulai ulang animasi
        $r.addClass('pop');
        $('#rk-dot').text(titik);
        $('#rk-tt').text(judul);
        $('#rk-rn').text(resi);
        $('#rk-msg').text(pesan || '');
    }

    function selesai(item, r) {
        var kode = r.kode || 'gagal';
        var kls = kode === 'ok' ? 'ok' : (kode === 'double' ? 'dbl' : (kode === 'pilih' ? 'pilih' : 'err'));
        if (hidup()) {
            var pesan = r.message || '';
            if (kode === 'ok' && r.scan_at) {
                pesan = 'Disimpan ' + r.scan_at.substr(11, 8) + ' oleh ' + (r.scan_by || '-')
                    + (r.sku ? ' · SKU kurang: ' + r.sku : ' · resi tidak ditemukan di data, tanpa SKU');
            }
            banner(kls, kls === 'ok' ? '✓' : (kls === 'dbl' ? '!' : (kls === 'pilih' ? '?' : '✕')), JUDUL[kode] || 'Gagal', r.noresi || item, pesan);
        }
        suara(SUARA[kode] || 'audio-wrong');
        if (kode === 'ok') { barusId = r.id; }
    }

    // Antrian berurutan: scan beruntun tidak saling tumpang tindih; kolom tetap langsung kosong.
    function proses() {
        if (sibuk || pilihan || !antrian.length) { return; }
        sibuk = true;
        var item = antrian.shift();
        $.ajax({
            url: URL_SCAN, type: 'post', dataType: 'json', cache: false, timeout: 15000, data: {noresi: item},
            success: function (res) {
                var d = (res && res.data) ? res.data : {};
                if (!d.kode) { d = {kode: 'gagal', noresi: item, message: (res && res.message) || 'Respons server tidak dikenal.'}; }
                if (!d.message) { d.message = (res && res.message) || ''; }
                if (d.kode === 'pilih' && d.opsi && d.opsi.length) { tampilPilih(item, d); return; }
                selesai(item, d);
            },
            error: function (xhr, status) {
                selesai(item, {kode: 'gagal', noresi: item,
                    message: status === 'timeout' ? 'Server tidak merespons. Scan ulang resi ini.' : 'Terjadi kesalahan jaringan/server. Scan ulang resi ini.'});
            },
            complete: function () {
                sibuk = false;
                if (pilihan) { return; }   // menunggu user memilih SKU; antrean ditahan
                if (antrian.length) { proses(); } else { muatUlang(); }
            }
        });
    }

    // ---------------------------------------------------------------- resi kombinasi: pilih SKU
    function tampilPilih(item, d) {
        pilihan = {resi: d.noresi || item, item: item, opsi: d.opsi, kirim: false, multi: false, dipilih: []};
        $('#rk-multi').prop('checked', false);
        ubahMode();
        var $o = $('#rk-opsi').empty();
        $.each(d.opsi, function (i, o) {
            var $b = $('<button type="button" class="rk-op"></button>').attr('data-sku', o.sku);
            $b.append($('<span class="no"></span>').text(i + 1));
            $b.append($('<span></span>').append($('<div class="sk"></div>').text(o.sku)));
            $o.append($b);
        });
        $('#rk-pilih-resi').text(pilihan.resi);
        $('#rk-pilih').show();
        banner('pilih', '?', JUDUL.pilih, pilihan.resi, d.message || '');
        suara('audio-alexis');
    }

    function tutupPilih() { pilihan = null; $('#rk-pilih').hide(); $('#rk-opsi').empty(); }

    function lanjutAntrian() { if (antrian.length) { proses(); } else { muatUlang(); } }

    // Mode "lebih dari 1 SKU": klik/angka = centang-lepas SKU, lalu Simpan. Mode biasa: satu klik langsung simpan.
    function ubahMode() {
        if (!pilihan) { return; }
        pilihan.multi = $('#rk-multi').is(':checked');
        pilihan.dipilih = [];
        $('#rk-opsi button').removeClass('on');
        $('#rk-pilih-simpan').toggle(pilihan.multi);
        $('#rk-n-pilih').text(0);
    }
    function tandaiSku(sku) {
        var i = $.inArray(sku, pilihan.dipilih);
        if (i >= 0) { pilihan.dipilih.splice(i, 1); } else { pilihan.dipilih.push(sku); }
        $('#rk-opsi button').each(function () { $(this).toggleClass('on', $.inArray($(this).attr('data-sku'), pilihan.dipilih) >= 0); });
        $('#rk-n-pilih').text(pilihan.dipilih.length);
    }
    function simpanPilihan() {
        if (!pilihan || pilihan.kirim) { return; }
        if (!pilihan.dipilih.length) { noty_('Pilih minimal satu SKU dulu.', 'warning'); return; }
        kirimSku(pilihan.dipilih.slice());
    }
    function pilihSku(sku) {
        if (!pilihan || pilihan.kirim) { return; }
        if (pilihan.multi) { tandaiSku(sku); return; }
        kirimSku(sku);
    }

    function kirimSku(sku) {
        if (!pilihan || pilihan.kirim) { return; }
        pilihan.kirim = true;
        var p = pilihan;
        $('#rk-opsi button, #rk-pilih-simpan').prop('disabled', true);
        $.ajax({
            url: URL_SCAN, type: 'post', dataType: 'json', cache: false, timeout: 15000, data: {noresi: p.item, sku: sku},
            success: function (res) {
                var d = (res && res.data) ? res.data : {};
                if (!d.kode) { d = {kode: 'gagal', noresi: p.resi, message: (res && res.message) || 'Respons server tidak dikenal.'}; }
                if (!d.message) { d.message = (res && res.message) || ''; }
                tutupPilih();
                selesai(p.item, d);
                lanjutAntrian();
            },
            error: function (xhr, status) {
                // Pilihan tetap terbuka supaya user bisa mencoba lagi
                p.kirim = false;
                $('#rk-opsi button, #rk-pilih-simpan').prop('disabled', false);
                if (hidup()) { banner('err', '✕', 'Gagal menyimpan', p.resi, status === 'timeout' ? 'Server tidak merespons. Coba lagi.' : 'Terjadi kesalahan jaringan/server. Coba lagi.'); }
                suara('audio-wrong');
            }
        });
    }

    function batalPilih() {
        if (!pilihan || pilihan.kirim) { return; }
        var resi = pilihan.resi;
        tutupPilih();
        banner('err', '✕', 'Dibatalkan', resi, 'Resi belum disimpan. Scan ulang kalau masih perlu dicatat.');
        lanjutAntrian();
        fokus();
    }

    $(document).on('click' + NS, '#rk-opsi .rk-op', function () { pilihSku($(this).attr('data-sku')); });
    $(document).on('click' + NS, '#rk-pilih-batal', function () { batalPilih(); });
    $(document).on('click' + NS, '#rk-pilih-simpan', function () { simpanPilihan(); });
    $(document).on('click' + NS, '#rk-pilih-semua', function () {   // aktifkan mode multi + tandai semua SKU
        if (!pilihan || pilihan.kirim) { return; }
        $('#rk-multi').prop('checked', true);
        ubahMode();
        $.each(pilihan.opsi, function (i, o) { tandaiSku(o.sku); });
        fokus();
    });
    $(document).on('change' + NS, '#rk-multi', function () { ubahMode(); fokus(); });
    $(document).on('keydown' + NS, function (e) {
        if (!hidup() || !pilihan) { return; }
        if (e.which === 27) { e.preventDefault(); batalPilih(); }
    });

    $scan.on('keydown', function (e) {
        if (e.which === 13) {   // Enter dari alat scan
            e.preventDefault();
            var v = $.trim(this.value);
            this.value = '';    // langsung bersih: scan berikutnya tidak ter-append
            if (!v) { if (pilihan && pilihan.multi) { simpanPilihan(); } return; }   // Enter di kolom kosong = simpan pilihan
            if (pilihan) {   // ada resi kombinasi menunggu: angka (1,2,..) atau kode SKU memilih; selain itu masuk antrean
                var o = null;
                if (/^[1-9]$/.test(v) && pilihan.opsi[+v - 1]) { o = pilihan.opsi[+v - 1]; }
                else { $.each(pilihan.opsi, function (i, x) { if (String(x.sku).toLowerCase() === v.toLowerCase()) { o = x; return false; } }); }
                if (o) { pilihSku(o.sku); return; }
                antrian.push(v);
                return;
            }
            banner('wait', '…', 'Memproses', v, '');
            antrian.push(v);
            proses();
        }
    });

    // ---------------------------------------------------------------- salin resi / SKU
    function salinLama(teks) {   // execCommand: jalan juga di http (LAN) dan saat Clipboard API ditolak
        return new Promise(function (ok, gagal) {
            var ta = document.createElement('textarea');
            ta.value = teks; ta.setAttribute('readonly', ''); ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
            document.body.appendChild(ta); ta.select();
            var berhasil = false;
            try { berhasil = document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            berhasil ? ok() : gagal();
        });
    }
    function salinTeks(teks) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(teks).catch(function () { return salinLama(teks); });
        }
        return salinLama(teks);
    }
    $(document).on('click' + NS, '#rk-table .rk-salin', function (e) {
        e.stopPropagation();
        var $b = $(this), teks = $b.attr('data-salin');
        salinTeks(teks).then(function () {
            $b.addClass('ok').find('i').attr('class', 'fa fa-check');
            setTimeout(function () { $b.removeClass('ok').find('i').attr('class', 'fa fa-copy'); }, 1200);
            noty_('Disalin: ' + teks, 'success');
        }, function () { noty_('Gagal menyalin. Blok teksnya lalu tekan Ctrl+C.', 'error'); });
        fokus();
    });

    // ---------------------------------------------------------------- edit
    // Filter tanggal (tanpa jam). Kosong = semua tanggal; terisi hanya setelah user memilih periode.
    function setPeriode(awal, akhir) {
        $('#rk-periode').val(awal ? awal.format('YYYY-MM-DD') + ' - ' + akhir.format('YYYY-MM-DD') : '');
        $('#rk-periode-reset').toggle(!!awal);
        tabel.ajax.reload();
    }
    $('#rk-periode').daterangepicker({
        locale: {format: 'YYYY-MM-DD', applyLabel: 'Terapkan', cancelLabel: 'Batal', customRangeLabel: 'Pilih Tanggal'},
        autoUpdateInput: false,
        opens: 'left',
        showDropdowns: true,
        startDate: moment().startOf('day'),
        endDate: moment().endOf('day'),
        maxDate: moment().endOf('day'),
        ranges: {
            'Semua Tanggal': [moment('2000-01-01'), moment()],
            'Hari Ini': [moment(), moment()],
            'Kemarin': [moment().subtract(1, 'days'), moment().subtract(1, 'days')],
            '7 Hari Terakhir': [moment().subtract(6, 'days'), moment()],
            '30 Hari Terakhir': [moment().subtract(29, 'days'), moment()],
            'Bulan Ini': [moment().startOf('month'), moment().endOf('month')],
            'Bulan Lalu': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]
        }
    });
    $('#rk-periode').on('apply.daterangepicker', function (ev, picker) {
        if (picker.chosenLabel === 'Semua Tanggal') { setPeriode(null); } else { setPeriode(picker.startDate, picker.endDate); }
    });
    // Popup picker bisa mendorong body bergeser ke samping di layar sempit: kembalikan ke posisi awal.
    $('#rk-periode').on('show.daterangepicker hide.daterangepicker apply.daterangepicker', function () {
        setTimeout(function () { document.body.scrollLeft = 0; document.documentElement.scrollLeft = 0; }, 0);
    });
    $('#rk-periode-reset').on('click', function (e) { e.stopPropagation(); e.preventDefault(); setPeriode(null); fokus(); });

    // Export: form tersembunyi ke iframe, halaman SPA tidak ikut berpindah. Class "nojs" supaya tidak dibajak plugins.js.
    $('#rk-export').on('click', function () {
        var $f = $('<form method="post" class="nojs" action="' + URL_EXPORT + '" target="rk-unduh" style="display:none"></form>');
        $f.append($('<input type="hidden" name="search_text">').val($('#rk-cari').val()));
        $f.append($('<input type="hidden" name="periode">').val($('#rk-periode').val()));
        if (!$('#rk-unduh').length) { $('body').append('<iframe name="rk-unduh" id="rk-unduh" style="display:none"></iframe>'); }
        $f.appendTo('body').submit();
        setTimeout(function () { $f.remove(); }, 1000);
        noty_('Menyiapkan file Excel…', 'information');
        fokus();
    });

    // Edit: buka modal
    $(document).on('click' + NS, '#rk-table .rk-edit', function () {
        $('#rk-edit-id').val($(this).data('id'));
        $('#rk-edit-resi').val($(this).attr('data-noresi'));
        $('#rk-edit-err').hide();
        muatSkuEdit(true);
        $('#rk-modal').modal('show');
    });

    // Pilihan SKU kurang di modal edit: hanya tampil untuk resi dengan lebih dari 1 SKU
    var skuEditSeq = 0, skuEditResi = '', tundaEdit = null;
    function muatSkuEdit(awal) {
        var seq = ++skuEditSeq, resi = $.trim($('#rk-edit-resi').val());
        $('#rk-edit-skuwrap').hide(); $('#rk-edit-skus').empty();
        if (!resi) { return; }
        $.ajax({url: URL_OPSI, type: 'post', dataType: 'json', cache: false, timeout: 15000, data: {noresi: resi, id: $('#rk-edit-id').val()},
            success: function (res) {
                if (seq !== skuEditSeq) { return; }   // jawaban basi (resi sudah diganti lagi)
                var d = (res && res.data) || {}, opsi = d.opsi || [], dipilih = d.dipilih || [];
                if (opsi.length < 2) { return; }
                var $w = $('#rk-edit-skus').empty();
                $.each(opsi, function (i, sku) {
                    var $l = $('<label></label>'), $c = $('<input type="checkbox" class="rk-es">').val(sku).prop('checked', $.inArray(sku, dipilih) >= 0);
                    $w.append($l.append($c).append(document.createTextNode(' ' + sku)));
                });
                skuEditResi = resi;
                $('#rk-edit-skuwrap').show();
            }});
    }
    $('#rk-edit-resi').on('input change', function () {
        $('#rk-edit-skuwrap').hide();   // resi berubah: pilihan lama tidak berlaku sampai opsi baru dimuat
        clearTimeout(tundaEdit);
        tundaEdit = setTimeout(function () { muatSkuEdit(false); }, 450);
    });
    $('#rk-edit-semua').on('click', function () { $('#rk-edit-skus .rk-es').prop('checked', true); });
    $('#rk-modal').on('shown.bs.modal', function () { $('#rk-edit-resi').focus().select(); })
                  .on('hidden.bs.modal', function () { fokus(); });
    $('#rk-edit-resi').on('keydown', function (e) { if (e.which === 13) { e.preventDefault(); $('#rk-edit-simpan').click(); } });

    function editData() {
        var d = {id: $('#rk-edit-id').val(), noresi: $('#rk-edit-resi').val()};
        if ($('#rk-edit-skuwrap').is(':visible') && skuEditResi === $.trim($('#rk-edit-resi').val())) {   // resi kombinasi: kirim SKU yang dicentang (boleh kosong)
            d.sku_ubah = 1;
            d.sku = $('#rk-edit-skus .rk-es:checked').map(function () { return this.value; }).get();
        }
        return d;
    }
    $('#rk-edit-simpan').on('click', function () {
        var $b = $(this).prop('disabled', true);
        $.ajax({
            url: URL_EDIT, type: 'post', dataType: 'json', cache: false, timeout: 15000,
            data: editData(),
            success: function (res) {
                if (res && res.code === 200) {
                    $('#rk-modal').modal('hide');
                    noty_(res.message, 'success');
                    tabel.ajax.reload(null, false);
                } else {
                    $('#rk-edit-err').text((res && res.message) || 'Gagal menyimpan.').show();
                }
            },
            error: function () { $('#rk-edit-err').text('Terjadi kesalahan jaringan/server.').show(); },
            complete: function () { $b.prop('disabled', false); }
        });
    });

    // ---------------------------------------------------------------- hapus
    $(document).on('click' + NS, '#rk-table .rk-hapus', function () {
        var id = $(this).data('id'), resi = $(this).attr('data-noresi');
        noty({
            text: 'Hapus resi <strong>' + $('<div>').text(resi).html() + '</strong> dari daftar resi kurangan?<br><small class="text-muted">Dipakai kalau resi ini salah scan (bukan kurangan). Data disembunyikan, bukan dihapus fisik.</small>',
            type: 'warning', layout: 'center', modal: true,
            buttons: [
                {addClass: 'btn btn-danger btn-clean', text: 'Ya, Hapus', onClick: function ($n) {
                    $n.close();
                    $.ajax({
                        url: URL_HAPUS, type: 'post', dataType: 'json', cache: false, timeout: 15000, data: {id: id},
                        success: function (res) {
                            if (res && res.code === 200) { noty_(res.message, 'success'); }
                            else { noty_((res && res.message) || 'Gagal menghapus.', 'error'); }
                            tabel.ajax.reload(null, false);
                        },
                        error: function () { noty_('Terjadi kesalahan jaringan/server.', 'error'); },
                        complete: fokus
                    });
                }},
                {addClass: 'btn btn-default btn-clean', text: 'Batal', onClick: function ($n) { $n.close(); fokus(); }}
            ]
        });
    });

    // ---------------------------------------------------------------- kunci kursor
    // Kursor selalu kembali ke kolom scan, kecuali sedang mengetik di kolom lain
    // (cari / edit) atau modal edit terbuka. Handler dilepas otomatis saat pindah menu.
    function fokus() {
        setTimeout(function () {
            if (!hidup()) { return; }
            if ($('#rk-modal').hasClass('in')) { return; }
            var a = document.activeElement;
            if (a && a !== document.body && a !== $scan[0] && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)) { return; }
            $scan.focus();
        }, 0);
    }
    $scan.on('blur', fokus);
    $(document).on('click' + NS, function () {
        if (!hidup()) { $(document).off(NS); return; }   // sudah pindah menu
        fokus();
    });

    $scan.focus();
})();
</script>
