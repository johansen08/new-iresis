<?php
/*
 * Penyimpanan Video (Tim Monitoring, hanya webmaster). Dokumen: docs/PENYIMPANAN_VIDEO.md.
 * Data dari Penyimpanan_video_fcd::snapshot(). Gaya mengikuti Retur -> Daftar Retur Penjualan
 * (kontrol 38 px, teal #0f766e, tabel bersih 37 px/baris, paging DataTables). Selector diawali #pv_wrap.
 * Susunan: status -> 3 angka utama -> peringatan -> tab. Hanya SATU tabel terlihat pada satu waktu,
 * 10 baris per halaman, keterangan panjang dibuka saat diminta (docs/PENYIMPANAN_VIDEO.md).
 */
if (!empty($akses_ditolak)) : ?>
<div class="row"><div class="col-md-12">
  <div class="panel panel-default">
    <div class="panel-heading"><h3 class="panel-title"><strong>Penyimpanan Video</strong></h3></div>
    <div class="panel-body">
      <div class="alert alert-danger" style="margin-bottom:0;"><i class="fa fa-lock"></i> Menu ini hanya untuk webmaster.</div>
    </div>
  </div>
</div></div>
<?php return; endif; ?>
<style>
#pv_wrap { max-width:1280px; background:#fff; border-radius:8px; padding:14px 20px 12px; font-size:13px; color:#111827; }
#pv_wrap [hidden] { display:none !important; }
.pv-judul { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px 16px; margin-bottom:12px; }
.pv-judul h4 { margin:0; font-size:18px; font-weight:700; color:#111827; }
.pv-judul .sub { margin-top:2px; color:#6b7280; font-size:12.5px; }

.pv-btn { box-sizing:border-box; display:inline-flex; align-items:center; justify-content:center; gap:8px; height:36px; margin:0; padding:0 14px; border:1px solid #0f766e; border-radius:6px; background:#fff; color:#0f766e; font-size:13px; font-weight:600; line-height:1; cursor:pointer; white-space:nowrap; }
.pv-btn:hover { background:#f0fdfa; }
.pv-btn[disabled] { background:#f3f4f6; border-color:#d1d5db; color:#6b7280; cursor:progress; }

/* Status: hanya muncul bila perlu tindakan */
.pv-alert { display:flex; align-items:flex-start; gap:10px; margin-bottom:12px; padding:9px 14px; border-radius:8px; font-size:13px; font-weight:600; line-height:1.45; border:1px solid; }
.pv-alert i { flex:none; margin-top:2px; }
.pv-alert.bahaya { background:#fee2e2; border-color:#fecaca; color:#991b1b; }
.pv-alert.waspada { background:#fef3c7; border-color:#fde68a; color:#92400e; }
.pv-alert.tidak_tahu { background:#f3f4f6; border-color:#e5e7eb; color:#4b5563; }
.pv-wajib { display:flex; align-items:flex-start; gap:12px; margin-bottom:12px; padding:12px 16px; border-radius:8px; background:#b91c1c; color:#fff; line-height:1.5; }
.pv-wajib > i { flex:none; margin-top:2px; font-size:22px; }
.pv-wajib strong { display:block; font-size:15px; }

/* Tiga angka utama, urut kepentingan */
.pv-cards { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:12px; }
.pv-card { border:1px solid #e5e7eb; border-radius:8px; padding:10px 14px; background:#fff; }
.pv-card .lbl { display:flex; align-items:center; justify-content:space-between; gap:8px; font-size:12px; font-weight:600; color:#6b7280; }
.pv-card .angka { margin-top:2px; font-size:26px; font-weight:700; line-height:1.2; color:#111827; font-variant-numeric:tabular-nums; }
.pv-card .angka small { margin-left:4px; font-size:13px; font-weight:600; color:#6b7280; }
.pv-card .cat { color:#6b7280; font-size:12.5px; line-height:1.5; }
.pv-card .cat b { color:#111827; }
.pv-bar { height:6px; margin:4px 0 5px; background:#f1f5f9; border-radius:999px; overflow:hidden; }
.pv-bar i { display:block; height:100%; background:#0f766e; border-radius:999px; }
.pv-card.bahaya { border-color:#fca5a5; } .pv-card.bahaya .angka { color:#b91c1c; } .pv-card.bahaya .pv-bar i { background:#dc2626; }
.pv-card.waspada { border-color:#fcd34d; } .pv-card.waspada .angka { color:#b45309; } .pv-card.waspada .pv-bar i { background:#d97706; }

/* Lencana */
.pv-lencana { display:inline-block; padding:0 8px; border-radius:999px; background:#f3f4f6; color:#4b5563; font-size:11.5px; font-weight:700; line-height:20px; white-space:nowrap; }
.pv-lencana.bahaya { background:#fee2e2; color:#991b1b; }
.pv-lencana.waspada { background:#fef3c7; color:#92400e; }
.pv-lencana.aman { background:#ccfbf1; color:#115e59; }

/* Peringatan: satu baris ringkas, rincian dibuka bila perlu */
.pv-lipat { margin:0 0 12px; border:1px solid #e5e7eb; border-radius:8px; }
.pv-lipat > summary { display:flex; align-items:center; gap:8px; min-height:36px; padding:6px 14px; cursor:pointer; font-weight:600; list-style:none; }
.pv-lipat > summary::-webkit-details-marker { display:none; }
.pv-lipat > summary:after { content:"\f107"; font-family:FontAwesome; margin-left:auto; color:#6b7280; }
.pv-lipat[open] > summary:after { content:"\f106"; }
.pv-lipat .isi { padding:0 14px 8px; }
.pv-lipat .butir { display:flex; align-items:baseline; gap:8px; padding:6px 0; border-top:1px solid #f1f5f9; line-height:1.45; }
.pv-lipat .butir > .pv-lencana { flex:none; min-width:64px; text-align:center; }

/* Tab utama + sub-tampilan */
.pv-tabs { display:flex; gap:4px; flex-wrap:wrap; border-bottom:1px solid #e5e7eb; }
.pv-tabs button { display:inline-flex; align-items:center; gap:8px; height:40px; margin:0 0 -1px; padding:0 14px; border:0; border-bottom:3px solid transparent; background:transparent; color:#4b5563; font-size:13.5px; font-weight:600; cursor:pointer; }
.pv-tabs button:hover { color:#0f766e; }
.pv-tabs button[aria-selected="true"] { border-bottom-color:#0f766e; color:#0f766e; }
.pv-sub { display:flex; gap:6px; flex-wrap:wrap; padding:10px 0 0; }
.pv-sub button { display:inline-flex; align-items:center; gap:6px; height:32px; padding:0 12px; border:1px solid #d1d5db; border-radius:999px; background:#fff; color:#374151; font-size:12.5px; font-weight:600; cursor:pointer; }
.pv-sub button:hover { border-color:#0f766e; color:#0f766e; }
.pv-sub button[aria-selected="true"] { background:#0f766e; border-color:#0f766e; color:#fff; }
/* !important perlu: theme-fresh.css mematikan outline semua elemen. */
#pv_wrap button:focus-visible, #pv_wrap summary:focus-visible, #pv_wrap select:focus-visible, #pv_wrap a.paginate_button:focus-visible { outline:2px solid #0f766e !important; outline-offset:2px; }
.pv-ket { margin:10px 0 0; color:#4b5563; font-size:12.5px; line-height:1.6; }
.pv-ket b { color:#111827; }

/* Kotak cari */
.pv-filter { display:flex; align-items:center; gap:8px 10px; flex-wrap:wrap; padding:10px 0; }
.pv-filter .dataTables_filter { position:relative; height:36px; margin:0; padding:0; float:none; width:auto; text-align:left; flex:1 1 260px; min-width:0; max-width:380px; }
.pv-filter .dataTables_filter label { margin:0; padding:0; display:block; width:100%; height:36px; line-height:0; overflow:visible; }
.pv-filter .dataTables_filter input { box-sizing:border-box; display:block; width:100%; height:36px; margin:0; padding:0 40px 0 34px; border:1px solid #d1d5db; border-radius:6px; font-size:13px; line-height:34px; color:#111827;
  background:#fff url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round'><circle cx='11' cy='11' r='7'/><path d='M20 20l-3.5-3.5'/></svg>") no-repeat 12px center; }
.pv-filter .dataTables_filter input:focus { outline:0; border-color:#0f766e; box-shadow:0 0 0 3px rgba(15,118,110,.25); }
.pv-cari-x { display:none; position:absolute; right:2px; top:2px; width:32px; height:32px; padding:0; border:0; background:transparent; color:#4b5563; cursor:pointer; }
.pv-filter .dataTables_filter.terisi .pv-cari-x { display:block; }

/* Tabel */
.pv-gulir { overflow-x:auto; }
#pv_p_jenis .pv-gulir { margin-top:10px; }
#pv_wrap table.dataTable { float:none; clear:both; border:0; table-layout:fixed; width:100% !important; min-width:620px; margin:0; font-size:13px; }
#pv_wrap table.dataTable thead th { box-sizing:border-box; background:#f9fafb; color:#4b5563; font-weight:600; border:0; padding:9px 22px 9px 10px; font-size:12px; white-space:nowrap; text-align:left; box-shadow:0 1px 0 #e5e7eb; }
#pv_wrap table.dataTable tbody td { height:37px; border:0; border-bottom:1px solid #f1f5f9; padding:4px 22px 4px 10px; vertical-align:middle; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; text-align:left; font-variant-numeric:tabular-nums; }
#pv_wrap table.dataTable thead th.num, #pv_wrap table.dataTable tbody td.num { text-align:right; }
#pv_wrap table.dataTable tbody tr:hover td { background:#f8fafc; }
#pv_wrap table.dataTable tbody td.tebal { font-weight:700; }
#pv_wrap table.dataTable tbody td small { margin-left:6px; color:#6b7280; font-size:12px; font-weight:400; }
#pv_wrap table.dataTable tbody td .pv-lencana { margin-left:6px; }
.pv-merah { color:#b91c1c; font-weight:700; }
.pv-nol { color:#6b7280; }
.pv-buka { display:inline-flex; align-items:center; justify-content:center; width:32px; height:32px; margin:-2px 0; padding:0; border:1px solid #d1d5db; border-radius:6px; background:#fff; color:#0f766e; cursor:pointer; }
#pv_wrap table.dataTable tbody tr.pv-anak td, #pv_wrap table.dataTable tbody tr.pv-anak:hover td { height:auto; padding:8px 14px; background:#f9fafb; white-space:normal; text-align:left; line-height:1.6; color:#374151; overflow-wrap:anywhere; }

/* Bawah: info + baris per halaman + paging */
#pv_wrap .pv-bawah { clear:both; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px 18px; margin-top:8px; }
#pv_wrap .pv-bawah .dataTables_length, #pv_wrap .pv-bawah .dataTables_info, #pv_wrap .pv-bawah .dataTables_paginate { float:none; margin:0; padding:0; width:auto; min-width:0; }
#pv_wrap .pv-bawah .dataTables_info { color:#6b7280; font-size:12.5px; text-align:left; }
#pv_wrap .pv-kanan { display:flex; align-items:center; flex-wrap:wrap; gap:8px 18px; margin-left:auto; }
#pv_wrap .pv-bawah .dataTables_length label { margin:0; font-weight:400; color:#6b7280; white-space:nowrap; font-size:12.5px; display:inline-flex; align-items:center; gap:6px; }
#pv_wrap .pv-bawah .dataTables_length select { width:auto; display:inline-block; margin:0; height:32px; padding:0 8px; border:1px solid #d1d5db; border-radius:6px; background:#fff; color:#111827; font-weight:600; font-size:13px; }
#pv_wrap .dataTables_paginate, #pv_wrap .dataTables_paginate > span { display:flex; align-items:center; flex-wrap:wrap; gap:4px; }
#pv_wrap .dataTables_paginate .paginate_button { box-sizing:border-box; min-width:32px; height:32px; margin:0; padding:0 9px; display:inline-flex; align-items:center; justify-content:center; border:1px solid #e5e7eb; border-radius:6px; background:#fff; color:#374151; font-size:13px; font-weight:600; line-height:1; cursor:pointer; text-decoration:none; }
#pv_wrap .dataTables_paginate .paginate_button:hover:not(.current):not(.disabled) { border-color:#0f766e; background:#f0fdfa; color:#0f766e; }
#pv_wrap .dataTables_paginate .paginate_button.current, #pv_wrap .dataTables_paginate .paginate_button.current:hover { background:#0f766e; border-color:#0f766e; color:#fff; cursor:default; }
#pv_wrap .dataTables_paginate .paginate_button.disabled, #pv_wrap .dataTables_paginate .paginate_button.disabled:hover { background:#f9fafb; border-color:#f1f5f9; color:#9ca3af; cursor:not-allowed; }

/* Jenis & folder */
.pv-rinci { display:grid; grid-template-columns:200px minmax(0,1fr); gap:6px 16px; margin:14px 0 0; }
.pv-rinci dt { color:#6b7280; font-weight:600; }
.pv-rinci dd { margin:0; line-height:1.55; overflow-wrap:anywhere; }

@media (max-width:820px) { .pv-cards { grid-template-columns:minmax(0,1fr); } .pv-rinci { grid-template-columns:minmax(0,1fr); gap:2px; } .pv-rinci dd { margin-bottom:8px; }
  /* Kolom pertama tetap terlihat saat tabel digeser mendatar. */
  #pv_wrap table.dataTable tbody tr:not(.pv-anak) td:first-child, #pv_wrap table.dataTable thead th:first-child { position:sticky; left:0; z-index:1; box-shadow:1px 0 0 #e5e7eb; }
  #pv_wrap table.dataTable tbody tr:not(.pv-anak) td:first-child { background:#fff; }
}
@media (max-width:480px) { #pv_wrap { padding:12px 10px; } .pv-tabs button { padding:0 7px; font-size:12.5px; gap:5px; } .pv-panjang { display:none; } }
</style>

<div id="pv_wrap">
  <div class="pv-judul">
    <div>
      <h4>Penyimpanan Video</h4>
      <div class="sub" id="pv_sub"></div>
    </div>
    <button type="button" class="pv-btn" id="pv_muat" title="Hitung ulang dari data terbaru"><i class="fa fa-refresh"></i> Muat ulang</button>
  </div>

  <div class="pv-wajib" id="pv_wajib" role="alert" hidden></div>
  <div class="pv-alert" id="pv_alert" role="alert" hidden></div>

  <div class="pv-cards">
    <div class="pv-card" id="pv_c_est">
      <div class="lbl"><span>Perkiraan penuh</span><span class="pv-lencana" id="pv_est_status" hidden></span></div>
      <div class="angka" id="pv_est">-</div>
      <div class="cat" id="pv_est_cat"></div>
    </div>
    <div class="pv-card" id="pv_c_sisa">
      <div class="lbl"><span>Sisa ruang drive</span></div>
      <div class="angka" id="pv_sisa">-</div>
      <div class="pv-bar" aria-hidden="true"><i id="pv_bar" style="width:0"></i></div>
      <div class="cat" id="pv_sisa_cat"></div>
    </div>
    <div class="pv-card" id="pv_c_total">
      <div class="lbl"><span>Video tersimpan</span></div>
      <div class="angka" id="pv_total">-</div>
      <div class="cat" id="pv_total_cat"></div>
    </div>
  </div>

  <div id="pv_peringatan"></div>

  <div class="pv-tabs" role="tablist" aria-label="Rincian penyimpanan video">
    <button type="button" role="tab" id="pv_t_harian" aria-controls="pv_p_harian" data-tab="harian">Per hari</button>
    <button type="button" role="tab" id="pv_t_masalah" aria-controls="pv_p_masalah" data-tab="masalah">Video bermasalah <span class="pv-lencana" id="pv_n_masalah" hidden></span></button>
    <button type="button" role="tab" id="pv_t_jenis" aria-controls="pv_p_jenis" data-tab="jenis">Jenis &amp; folder</button>
  </div>

  <div role="tabpanel" id="pv_p_harian" aria-labelledby="pv_t_harian">
    <table class="table" id="dt_penyimpanan_video" style="width:100%;">
        <thead><tr>
          <th style="width:30%;">Tanggal</th>
          <th class="num">Video</th>
          <th class="num" title="WebM + MP4">Ukuran</th>
          <th class="num" title="Ukuran rata-rata per video">Rata-rata</th>
          <th class="num" title="Total ukuran dari hari pertama sampai tanggal ini">Kumulatif</th>
          <th class="num" title="Rekaman berstatus MEREKAM lebih dari 2 jam (sesi tidak pernah ditutup)">Macet</th>
        </tr></thead>
        <tbody></tbody>
      </table>
  </div>

  <div role="tabpanel" id="pv_p_masalah" aria-labelledby="pv_t_masalah" hidden>
    <div id="pv_masalah_kosong" class="pv-ket" hidden>Laporan video bermasalah tidak bisa dibaca. Coba Muat ulang.</div>
    <div id="pv_masalah_isi">
      <div class="pv-sub" role="tablist" aria-label="Jenis masalah video">
        <button type="button" role="tab" id="pv_s_ringkas" aria-controls="pv_v_ringkas" data-sub="ringkas">Ringkasan 14 hari</button>
        <button type="button" role="tab" id="pv_s_tanpa" aria-controls="pv_v_tanpa" data-sub="tanpa">Tanpa video <span id="pv_n_tanpa"></span></button>
        <button type="button" role="tab" id="pv_s_dini" aria-controls="pv_v_dini" data-sub="dini">Dihentikan dini <span id="pv_n_dini"></span></button>
        <button type="button" role="tab" id="pv_s_putus" aria-controls="pv_v_putus" data-sub="putus">Terputus &amp; solusi <span id="pv_n_putus"></span></button>
      </div>

      <div role="tabpanel" id="pv_v_ringkas" aria-labelledby="pv_s_ringkas">
        <p class="pv-ket" id="pv_ringkas_ket"></p>
        <table class="table" id="pv_dt_ringkas" style="width:100%;">
            <thead><tr>
              <th style="width:20%;">Tanggal</th>
              <th class="num">Rekaman</th>
              <th class="num">Terputus</th>
              <th class="num" title="Terputus dan resinya tidak punya rekaman selesai sesudahnya. Sisanya tersambung ke bagian berikutnya.">Tanpa pengganti</th>
              <th class="num" title="Resi dipacking tanpa satu pun potongan video (kamera beku/tanpa gambar)">Tanpa video</th>
              <th class="num" title="Rekaman dihentikan sebelum scan kedua, statusnya bukan Terputus">Dihentikan dini</th>
              <th style="width:84px;">Rincian</th>
            </tr></thead>
            <tbody></tbody>
          </table>
        <details class="pv-lipat" style="margin-top:12px;">
          <summary>Pola &amp; cara membaca</summary>
          <div class="isi pv-ket" id="pv_pola" style="margin:0;"></div>
        </details>
      </div>

      <div role="tabpanel" id="pv_v_tanpa" aria-labelledby="pv_s_tanpa" hidden>
        <p class="pv-ket" id="pv_tanpa_ket"></p>
        <table class="table" id="pv_dt_tanpa" style="width:100%;">
            <thead><tr><th>Waktu</th><th>PC</th><th style="width:40%;">No. resi</th><th class="num">Lama rekam</th></tr></thead>
            <tbody></tbody>
          </table>
      </div>

      <div role="tabpanel" id="pv_v_dini" aria-labelledby="pv_s_dini" hidden>
        <p class="pv-ket" id="pv_dini_ket"></p>
        <table class="table" id="pv_dt_dini" style="width:100%;">
            <thead><tr><th style="width:15%;">Waktu</th><th style="width:10%;">PC</th><th style="width:22%;">No. resi</th><th class="num" style="width:11%;">Terekam</th><th>Sebab</th><th style="width:84px;">Solusi</th></tr></thead>
            <tbody></tbody>
          </table>
      </div>

      <div role="tabpanel" id="pv_v_putus" aria-labelledby="pv_s_putus" hidden>
        <p class="pv-ket" id="pv_putus_ket"></p>
        <div id="pv_sebab" style="margin-top:10px;"></div>
        <table class="table" id="pv_dt_putus" style="width:100%;">
            <thead><tr><th style="width:15%;">Waktu</th><th style="width:10%;">PC</th><th style="width:24%;">No. resi</th><th>Penyebab</th><th style="width:84px;">Bukti</th></tr></thead>
            <tbody></tbody>
          </table>
      </div>
    </div>
  </div>

  <div role="tabpanel" id="pv_p_jenis" aria-labelledby="pv_t_jenis" hidden>
    <table class="table" id="pv_dt_jenis" style="width:100%;">
        <thead><tr><th style="width:26%;">Jenis</th><th class="num">Video</th><th class="num">Ukuran</th><th class="num">Rata-rata</th><th class="num" id="pv_th_n14">Video 14 hari</th><th class="num" id="pv_th_b14">Ukuran 14 hari</th></tr></thead>
        <tbody></tbody>
      </table>
    <dl class="pv-rinci" id="pv_rinci"></dl>
  </div>
</div>

<script>
(function () {
  var URL_DATA = <?= json_encode(base_url('monitoring/penyimpanan-video-data')) ?>;
  var DATA = <?= json_encode($snapshot) ?>;
  var HARI = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
  var BLN = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
  var T = {};   // tabel DataTables per nama

  function $e(id) { return document.getElementById(id); }
  function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function nf(n) { return Number(n).toLocaleString('id-ID'); }
  // Satuan sama dengan Windows Explorer: 1 KB = 1024 B (labelnya tetap KB/MB/GB/TB), tiga angka bermakna,
  // dipotong (bukan dibulatkan). Contoh: 4.000.768.323.584 B = "3,63 TB", sama seperti properti drive D.
  function ukuranParts(b) {
    var u = ['B','KB','MB','GB','TB'], i = 0, v = Number(b);
    while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
    var d = i === 0 ? 0 : (v < 10 ? 2 : (v < 100 ? 1 : 0));
    var f = Math.pow(10, d);
    var t = (Math.floor(v * f) / f).toLocaleString('id-ID', { minimumFractionDigits: d, maximumFractionDigits: d });
    return [t, u[i]];
  }
  function ukuran(b) { var x = ukuranParts(b); return x[0] + ' ' + x[1]; }
  function tgl(s) { var p = s.split('-'); return (+p[2]) + ' ' + BLN[+p[1] - 1] + ' ' + p[0]; }
  function tglPendek(s) { var p = s.split('-'); return (+p[2]) + ' ' + BLN[+p[1] - 1]; }
  function waktu(s) { return tglPendek(s.substr(0, 10)) + ' ' + s.substr(11, 5); }
  function hariNama(s) { var p = s.split('-'); return HARI[new Date(+p[0], +p[1] - 1, +p[2]).getDay()]; }
  function hariIni(s) {
    var h = new Date(), p = function (x) { return (x < 10 ? '0' : '') + x; };
    return s === h.getFullYear() + '-' + p(h.getMonth() + 1) + '-' + p(h.getDate());
  }
  function angka(id, b) { var x = ukuranParts(b); $e(id).innerHTML = esc(x[0]) + '<small>' + x[1] + '</small>'; }
  function banner(level, ikon, teks) {
    var a = $e('pv_alert'); a.className = 'pv-alert ' + level; a.hidden = false;
    a.innerHTML = '<i class="fa ' + ikon + '"></i><span>' + esc(teks) + '</span>';
  }
  // Path dari server bisa berbentuk "D:\\/video-retur/": rapikan hanya untuk tampilan.
  function jalur(p) { return esc(String(p).replace(/\\\/?/g, '/')); }
  // Daftar {nama: jumlah} menjadi "GB-13 190 · GB-07 46", terbanyak dulu.
  function daftar(o, ganti) {
    var k = Object.keys(o || {});
    if (!k.length) { return '-'; }
    k.sort(function (a, b) { return o[b] - o[a]; });
    return k.map(function (x) { return esc(ganti ? x.replace(/_/g, ' ') : x) + ' <b>' + nf(o[x]) + '</b>'; }).join(' &middot; ');
  }

  /* ---------- Status dan tiga angka utama ---------- */
  function isiKartu(d) {
    $e('pv_sub').textContent = 'HDD backup ' + d.folder + ' · dihitung pukul ' + d.dihitung_pada.substr(11, 5);
    angka('pv_total', d.terpakai_video);
    var hilang = d.berkas_hilang || {};
    $e('pv_total_cat').innerHTML = '<b>' + nf(d.total_video) + '</b> video'
      + (hilang.disk_dibaca === false ? ' · <span class="pv-merah">folder video tidak terbaca, angka dari catatan database</span>' : '');

    var est = d.perkiraan;
    $e('pv_c_est').className = 'pv-card ' + est.level;
    $e('pv_c_sisa').className = 'pv-card ' + est.level;
    $e('pv_alert').hidden = true;

    // Status ditulis dengan kata, bukan hanya warna.
    var KATA = { bahaya: 'Kritis', waspada: 'Waspada', aman: 'Aman' };
    var st = $e('pv_est_status');
    st.hidden = !KATA[est.level];
    st.className = 'pv-lencana ' + est.level;
    st.textContent = KATA[est.level] || '';

    if (!d.drive_ok) {
      $e('pv_sisa').textContent = '-';
      $e('pv_bar').style.width = '0';
      $e('pv_sisa_cat').textContent = 'Drive tidak terbaca.';
      banner('bahaya', 'fa-exclamation-triangle', 'Drive penyimpanan video tidak terbaca. Pastikan HDD backup terpasang dan folder ' + d.folder + ' bisa diakses.');
    } else {
      angka('pv_sisa', d.sisa);
      var pakai = Math.min(100, Math.round(d.terpakai_disk / d.kapasitas * 100));
      $e('pv_bar').style.width = pakai + '%';
      $e('pv_sisa_cat').innerHTML = 'terpakai <b>' + pakai + '%</b> dari ' + ukuran(d.kapasitas);
    }

    if (est.sisa_hari === null) {
      $e('pv_est').textContent = '-';
      $e('pv_est_cat').textContent = d.drive_ok ? 'Belum ada data pertumbuhan harian.' : 'Tidak bisa dihitung.';
      if (d.drive_ok) { banner('tidak_tahu', 'fa-info-circle', 'Estimasi belum bisa dihitung: belum ada data pertumbuhan harian.'); }
      return;
    }
    $e('pv_est').innerHTML = nf(est.sisa_hari) + '<small>hari lagi</small>';
    $e('pv_est_cat').innerHTML = 'sekitar <b>' + tgl(est.tanggal_penuh) + '</b> · tambah ' + ukuran(est.rata_harian_byte) + '/hari';
    // Banner hanya bila perlu tindakan; kondisi aman cukup terbaca di kartu.
    var t = tgl(est.tanggal_penuh), n = nf(est.sisa_hari);
    if (est.level === 'bahaya') { banner('bahaya', 'fa-exclamation-triangle', 'AWAS: HDD backup diperkirakan penuh dalam ' + n + ' hari (sekitar ' + t + '). Segera siapkan HDD tambahan atau arsipkan video lama.'); }
    else if (est.level === 'waspada') { banner('waspada', 'fa-exclamation-circle', 'Waspada: HDD backup diperkirakan penuh dalam ' + n + ' hari (sekitar ' + t + '). Mulai rencanakan penambahan kapasitas.'); }
  }

  // Sisa ruang <= batas (200 GB): tampil terus sampai ruang drive benar-benar bertambah.
  function isiWajibHapus(d) {
    var a = $e('pv_wajib');
    a.hidden = !d.wajib_hapus;
    if (!d.wajib_hapus) { return; }
    $e('pv_alert').hidden = true;   // satu pesan darurat saja
    $e('pv_c_sisa').className = 'pv-card bahaya';
    a.innerHTML = '<i class="fa fa-trash"></i><div><strong>WAJIB HAPUS VIDEO LAMA SEKARANG</strong>'
      + 'Sisa ruang HDD backup tinggal <b>' + ukuran(d.sisa) + '</b> (batas ' + ukuran(d.batas_wajib_hapus) + '). '
      + 'Segera hapus video-video lama di folder <b>' + esc(d.folder) + '</b>, lalu kosongkan Recycle Bin agar ruangnya benar-benar bebas.</div>';
  }

  /* ---------- Peringatan: satu kotak lipat (peringatan dini + rekaman macet) ---------- */
  function isiPeringatan(d) {
    var w = $e('pv_peringatan');
    var p = (d.peringatan || []).slice();
    var m = d.macet;
    if (m && m.jumlah) {
      // Gantikan peringatan "Rekaman macet" hari ini dengan total yang lebih lengkap.
      p = p.filter(function (x) { return x.judul !== 'Rekaman macet'; });
      p.push({ level: 'waspada', judul: 'Rekaman macet', detail: nf(m.jumlah) + ' rekaman berstatus Merekam lebih dari ' + (m.menit / 60) + ' jam memakai ' + ukuran(m.byte) + '. Ikut menaikkan rata-rata harian; lihat kolom Macet di tab Per hari.' });
    }
    if (!p.length) {
      w.innerHTML = '<p class="pv-ket" style="margin:0 0 10px;"><i class="fa fa-check-circle" style="color:#0f766e;"></i> Tidak ada peringatan video hari ini.</p>';
      return;
    }
    var URUT = { bahaya: 0, waspada: 1, info: 2 }, KATA = { bahaya: 'Bahaya', waspada: 'Waspada', info: 'Info' };
    p.sort(function (a, b) { return URUT[a.level] - URUT[b.level]; });
    var penting = p.filter(function (x) { return x.level !== 'info'; }).length;
    var judul = penting ? nf(penting) + ' peringatan perlu dicek' : nf(p.length) + ' catatan: ' + esc(p[0].judul);
    var kelas = p[0].level === 'info' ? '' : p[0].level;
    // Terbuka otomatis hanya bila ada bahaya.
    w.innerHTML = '<details class="pv-lipat"' + (p[0].level === 'bahaya' ? ' open' : '') + '><summary><span class="pv-lencana ' + kelas + '">' + KATA[p[0].level] + '</span><span>' + judul + '</span></summary><div class="isi">'
      + p.map(function (x) {
        return '<div class="butir"><span class="pv-lencana ' + (x.level === 'info' ? '' : x.level) + '">' + (KATA[x.level] || 'Info') + '</span><span><b>' + esc(x.judul) + '</b> &mdash; ' + esc(x.detail) + '</span></div>';
      }).join('') + '</div></details>';
  }

  /* ---------- Tabel ---------- */
  function buatTabel(id, opsi) {
    var cari = opsi.cari;
    var dt = $('#' + id).DataTable({
      autoWidth: false,
      data: [],
      dom: (cari ? "<'pv-filter'f>" : "") + "r<'pv-gulir't><'pv-bawah'i<'pv-kanan'lp>>",
      pageLength: 10,
      pagingType: 'simple_numbers',
      lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
      order: opsi.urut || [[0, 'desc']],
      columns: opsi.kolom,
      drawCallback: function () {
        // Paging dan "baris per halaman" tidak perlu bila isinya muat dalam satu halaman.
        var api = this.api(), $w = $(api.table().container()), n = api.page.info().recordsDisplay;
        $w.find('.dataTables_paginate').toggle(n > api.page.len());
        $w.find('.dataTables_length').toggle(api.page.info().recordsTotal > 10);
      },
      language: {
        emptyTable: opsi.kosong,
        zeroRecords: 'Tidak ada data yang cocok',
        search: '',
        searchPlaceholder: cari || '',
        lengthMenu: 'Baris per halaman _MENU_',
        info: 'Menampilkan _START_–_END_ dari _TOTAL_ ' + opsi.satuan,
        infoEmpty: 'Tidak ada data',
        infoFiltered: '',
        thousands: '.',
        paginate: { previous: '‹', next: '›' }
      }
    });
    if (cari) {
      var $f = $('#' + id + '_filter');
      var $in = $f.find('input').attr({ autocomplete: 'off', 'aria-label': cari });
      $f.find('label').append('<button type="button" class="pv-cari-x" title="Hapus pencarian" aria-label="Hapus pencarian"><i class="fa fa-times"></i></button>');
      $in.on('input keyup', function () { $f.toggleClass('terisi', $.trim($in.val()) !== ''); });
      $f.on('click', '.pv-cari-x', function () { $in.val('').trigger('keyup').focus(); });
    }
    return dt;
  }
  function isi(nama, baris) { T[nama].clear().rows.add(baris).draw(false); }

  // Kolom teks/angka: nilai asli untuk urut & cari, tampilan lewat fungsi.
  function kol(cls, tampil, nilai) {
    return { className: cls, render: function (v, t, r) { return t === 'display' ? tampil(v, r) : (nilai ? nilai(v, r) : v); } };
  }
  function teks(v) { return esc(v); }
  function hitung(v) { return v ? '<b>' + nf(v) + '</b>' : '<span class="pv-nol">0</span>'; }

  // Tombol buka/tutup baris rincian di bawah sebuah baris.
  function tombolBuka(label) { return '<button type="button" class="pv-buka" aria-expanded="false" aria-label="' + label + '" title="' + label + '"><i class="fa fa-chevron-down"></i></button>'; }
  function pasangBuka(nama, id, isiRinci) {
    $('#' + id + ' tbody').on('click', '.pv-buka', function () {
      var $b = $(this), row = T[nama].row($b.closest('tr'));
      var buka = !row.child.isShown();
      if (buka) { row.child(isiRinci(row.data()), 'pv-anak').show(); $b.closest('tr').next('tr').addClass('pv-anak'); }
      else { row.child.hide(); }
      $b.attr('aria-expanded', buka ? 'true' : 'false').find('i').attr('class', 'fa fa-chevron-' + (buka ? 'up' : 'down'));
    });
  }

  function siapkanTabel() {
    T.harian = buatTabel('dt_penyimpanan_video', {
      cari: 'Cari tanggal, mis. 2026-11 atau Senin', satuan: 'tanggal', kosong: 'Belum ada rekaman video',
      kolom: [
        kol('tebal', function (v) { return esc(tgl(v)) + '<small>' + hariNama(v) + '</small>' + (hariIni(v) ? '<span class="pv-lencana aman">Hari ini</span>' : ''); },
          function (v) { return v + ' ' + hariNama(v) + ' ' + tgl(v); }),
        kol('num', nf),
        kol('num tebal', ukuran),
        kol('num', function (v) { return v ? ukuran(v) : '-'; }),
        kol('num', ukuran),
        kol('num', function (v) { return v[0] ? '<span class="pv-lencana waspada" title="' + nf(v[0]) + ' rekaman macet, total ' + ukuran(v[1]) + '">' + nf(v[0]) + ' · ' + ukuran(v[1]) + '</span>' : '<span class="pv-nol">-</span>'; },
          function (v) { return v[1]; })
      ]
    });

    T.ringkas = buatTabel('pv_dt_ringkas', {
      satuan: 'hari', kosong: 'Belum ada rekaman',
      kolom: [
        kol('tebal', function (v, r) { return esc(tglPendek(v)) + (r[6].lonjakan ? '<span class="pv-lencana waspada">lonjakan</span>' : ''); }),
        kol('num', nf),
        kol('num', function (v, r) { return hitung(v) + (v ? '<small>' + String(r[6].pct).replace('.', ',') + '%</small>' : ''); }),
        kol('num', function (v, r) { return v ? '<span class="pv-merah" title="' + esc((r[6].tanpa_pengganti_resi || []).join(', ')) + '">' + nf(v) + '</span>' : hitung(0); }),
        kol('num', function (v) { return v ? '<span class="pv-merah">' + nf(v) + '</span>' : hitung(0); }),
        kol('num', hitung),
        { className: 'num', orderable: false, searchable: false, render: function () { return tombolBuka('Rincian PC dan penyebab'); } }
      ]
    });
    pasangBuka('ringkas', 'pv_dt_ringkas', function (r) {
      var h = r[6];
      return '<b>PC terputus:</b> ' + daftar(h.pc) + '<br><b>Jejak penyebab:</b> ' + daftar(h.petunjuk, true)
        + '<br><b>PC tanpa video:</b> ' + daftar(h.tanpa_video_pc)
        + '<br><b>Sebab dihentikan dini:</b> ' + daftar(h.dini_sebab, true);
    });

    T.tanpa = buatTabel('pv_dt_tanpa', {
      cari: 'Cari no. resi atau PC', satuan: 'resi', kosong: 'Tidak ada resi tanpa video. Semua packing terekam.',
      kolom: [kol('', function (v) { return esc(waktu(v)); }), kol('', teks), kol('tebal', teks), kol('num', function (v) { return nf(v) + ' dtk'; })]
    });

    T.dini = buatTabel('pv_dt_dini', {
      cari: 'Cari no. resi, PC, atau sebab', satuan: 'video', kosong: 'Tidak ada video yang dihentikan dini',
      kolom: [
        kol('', function (v) { return esc(waktu(v)); }), kol('', teks), kol('tebal', teks),
        kol('num', function (v) { return nf(v) + ' dtk'; }),
        kol('', function (v) { return '<span title="' + esc(v) + '">' + esc(v) + '</span>'; }),
        { orderable: false, searchable: false, render: function () { return tombolBuka('Lihat solusi'); } }
      ]
    });
    pasangBuka('dini', 'pv_dt_dini', function (r) { return '<b>' + esc(r[4]) + '</b><br>Solusi: ' + esc(r[5] || '-'); });

    T.putus = buatTabel('pv_dt_putus', {
      cari: 'Cari no. resi, PC, atau penyebab', satuan: 'video', kosong: 'Belum ada video terputus yang didiagnosis otomatis',
      kolom: [
        kol('', function (v) { return esc(waktu(v)); }), kol('', teks), kol('tebal', teks),
        kol('', function (v) { return '<span title="' + esc(v) + '">' + esc(v) + '</span>'; }),
        { orderable: false, searchable: false, render: function () { return tombolBuka('Lihat bukti teknis'); } }
      ]
    });
    pasangBuka('putus', 'pv_dt_putus', function (r) { return '<b>Bukti teknis:</b> ' + esc(String(r[4] || '-').replace(/,/g, ', ')); });

    var NAMA = { NORMAL: 'Video packing', FAKE: 'Rekam ulang (-F)', RETUR: 'Buka Retur (-R)' };
    T.jenis = $('#pv_dt_jenis').DataTable({
      autoWidth: false, data: [], dom: "<'pv-gulir't>", paging: false, ordering: false,
      columns: [
        kol('tebal', function (v) { return esc(NAMA[v] || v); }),
        kol('num', nf), kol('num tebal', ukuran), kol('num', function (v) { return v ? ukuran(v) : '-'; }), kol('num', nf), kol('num', ukuran)
      ],
      language: { emptyTable: 'Belum ada data' }
    });
  }

  function isiHarian(d) {
    // Kolom Macet disembunyikan bila tidak pernah ada rekaman macet. Diatur SEBELUM baris digambar,
    // supaya colspan baris "belum ada data" sesuai jumlah kolom yang tampak.
    T.harian.column(5).visible(d.hari.some(function (h) { return h.n_macet > 0; }), false);
    isi('harian', d.hari.map(function (h) {
      return [h.tanggal, h.total_video, h.byte_total, h.total_video ? h.byte_total / h.total_video : 0, h.kumulatif, [h.n_macet, h.byte_macet]];
    }));
  }

  /* ---------- Video bermasalah (Audit_video_fcd::laporan_terputus) ---------- */
  function isiMasalah(d) {
    var t = d.terputus;
    $e('pv_masalah_kosong').hidden = !!t;
    $e('pv_masalah_isi').hidden = !t;
    var n = $e('pv_n_masalah');
    if (!t) { n.hidden = true; return; }

    var tanpa = t.tanpa_video_daftar || [], dini = t.dini_daftar || [], dg = t.diagnosis || {}, putus = dg.daftar || [];
    n.hidden = !t.tanpa_video;
    n.className = 'pv-lencana bahaya';
    n.innerHTML = nf(t.tanpa_video) + '<span class="pv-panjang"> tanpa video</span>';
    n.title = nf(t.tanpa_video) + ' resi tanpa video';
    $e('pv_n_tanpa').textContent = '(' + nf(t.tanpa_video || 0) + ')';
    $e('pv_n_dini').textContent = '(' + nf(t.dini || 0) + ')';
    $e('pv_n_putus').textContent = '(' + nf(t.putus) + ')';

    $e('pv_ringkas_ket').innerHTML = t.hari_jendela + ' hari terakhir: <b>' + nf(t.total) + '</b> rekaman · <b>' + nf(t.putus) + '</b> terputus (' + String(t.pct).replace('.', ',') + '%) · <b>' + nf(t.tanpa_video || 0) + '</b> resi tanpa video.';
    isi('ringkas', t.hari.map(function (r) { return [r.tanggal, r.total, r.putus, r.tanpa_pengganti, r.tanpa_video, r.dini, r]; }));

    var jam = t.per_jam.map(function (x, i) { return [i, x]; }).filter(function (x) { return x[1] > 0; })
      .sort(function (a, b) { return b[1] - a[1]; }).slice(0, 3)
      .map(function (x) { return (x[0] < 10 ? '0' : '') + x[0] + '.00 <b>' + nf(x[1]) + '</b>'; }).join(' &middot; ');
    var pola = '<b>PC terbanyak terputus:</b> ' + daftar(t.per_pc) + '<br><b>Jam tersibuk:</b> ' + (jam || '-');
    if (t.pc_berulang && Object.keys(t.pc_berulang).length) {
      pola += '<br><span class="pv-lencana waspada">Periksa</span> <b>Terputus berulang dalam 7 hari</b> (Chrome, driver kamera/GPU, kabel USB): ' + daftar(t.pc_berulang);
    }
    if (t.gelombang && t.gelombang.length) {
      pola += '<br><span class="pv-lencana waspada">Serempak</span> <b>3 PC atau lebih berhenti dalam satu menit:</b> ' +
        t.gelombang.slice(0, 5).map(function (g) { return esc(waktu(g.waktu)) + ' &mdash; ' + g.pc + ' PC (' + esc(g.jenis.join(', ').replace(/_/g, ' ')) + ')'; }).join('; ');
    }
    pola += '<br>Hanya video packing. Lonjakan: ' + t.lonjakan_min + ' video atau lebih dan ' + String(t.lonjakan_pct).replace('.', ',') + '% atau lebih. Jejak penyebab tercatat sejak 16 Des 2026; &ldquo;tidak ada jejak&rdquo; = PC/jaringan mati tanpa sempat melapor.';
    $e('pv_pola').innerHTML = pola;

    $e('pv_tanpa_ket').innerHTML = t.tanpa_video
      ? '<b>Resi ini tidak punya bukti video.</b> Periksa kabel USB/colok ulang kamera, coba port lain, ganti kamera bila berulang di PC yang sama.<br>PC: ' + daftar(t.tanpa_video_pc)
        + (t.tanpa_video > tanpa.length ? '<br>Daftar berisi ' + nf(tanpa.length) + ' terbaru dari ' + nf(t.tanpa_video) + '.' : '')
      : '';
    isi('tanpa', tanpa.map(function (x) { return [x.waktu, x.pc, x.resi, x.dtk]; }));

    $e('pv_dini_ket').innerHTML = 'Dihentikan sebelum scan kedua, tetapi tidak berstatus Terputus.'
      + (t.dini > dini.length ? ' Daftar berisi ' + nf(dini.length) + ' terbaru dari ' + nf(t.dini) + '.' : '');
    isi('dini', dini.map(function (x) { return [x.waktu, x.pc, x.resi, x.dtk, x.sebab, x.solusi]; }));

    $e('pv_putus_ket').innerHTML = putus.length
      ? 'Penyebab dari ' + nf(putus.length) + ' video terbaru yang sudah didiagnosis otomatis. Klik penyebab untuk melihat solusinya.'
      : 'Diagnosis berlaku untuk video yang ditandai terputus sejak fitur diagnosis dirilis.';
    var STATUS = { sudah: ['Sudah dicegah di kode', 'aman'], sebagian: ['Dikurangi, bisa terjadi', 'waspada'], manual: ['Perlu tindakan IT/lokasi', 'bahaya'], selidik: ['Penyebab diselidiki', ''] };
    $e('pv_sebab').innerHTML = (dg.ringkas || []).map(function (x) {
      var s = STATUS[x.status] || ['-', ''];
      return '<details class="pv-lipat" style="margin-bottom:6px;"><summary><b>' + nf(x.n) + '×</b><span>' + esc(x.sebab) + '</span><span class="pv-lencana ' + s[1] + '">' + s[0] + '</span></summary>'
        + '<div class="isi" style="line-height:1.6;">' + esc(x.penjelasan) + '<br><b>Solusi:</b> ' + esc(x.solusi) + '</div></details>';
    }).join('');
    isi('putus', putus.map(function (x) { return [x.waktu, x.pc, x.resi, x.sebab, x.bukti]; }));
  }

  /* ---------- Jenis & folder ---------- */
  function isiJenis(d) {
    $e('pv_th_n14').textContent = 'Video ' + d.hari_perkiraan + ' hari';
    $e('pv_th_b14').textContent = 'Ukuran ' + d.hari_perkiraan + ' hari';
    isi('jenis', (d.per_jenis || []).map(function (r) { return [r.jenis, r.n, r.byte, r.n ? r.rata_byte : 0, r.n_14, r.byte_14]; }));

    var h = '', baris = function (k, v) { h += '<dt>' + k + '</dt><dd>' + v + '</dd>'; };
    baris('Folder video packing', '<b>' + jalur(d.folder) + '</b>');
    var f = d.folder_retur;
    if (f) {
      baris('Folder video retur', (f.cepat
          ? 'Ditulis dulu di <b>' + jalur(f.cepat) + '</b> (' + (f.menunggu_n ? nf(f.menunggu_n) + ' berkas menunggu dipindah, ' + ukuran(f.menunggu_byte) : 'tidak ada yang menunggu')
            + (f.sisa_cepat !== null ? '; sisa ' + ukuran(f.sisa_cepat) : '') + '), lalu dipindah malam hari ke '
          : 'Disimpan langsung di ')
        + '<b>' + jalur(f.utama) + '</b>' + (f.utama_ada ? '' : ' (folder belum dibuat: terbentuk saat rekaman retur pertama dipindah)')
        + (f.sisa_utama !== null ? ' (sisa ruang ' + ukuran(f.sisa_utama) + ')' : '') + '.');
    }
    var k = d.kejadian_retur || { total: 0, jumlah: {} };
    var ev = {};
    Object.keys(k.jumlah || {}).forEach(function (j) { ev[j.replace(/_/g, ' ')] = k.jumlah[j]; });
    baris('Scan Retur (Webcam) hari ini', k.total ? nf(k.total) + ' kejadian: ' + daftar(ev) : 'Tidak ada kejadian.');
    if (d.terpakai_disk !== null) { baris('Terpakai di drive', '<b>' + ukuran(d.terpakai_disk) + '</b> (semua data, termasuk selain video)'); }
    var x = d.berkas_hilang;
    if (x && x.n) { baris('Berkas sudah tidak ada', nf(x.n) + ' catatan database yang berkasnya sudah tidak ada di folder; tidak dihitung.'); }
    baris('Satuan', 'Sama dengan Windows: 1 TB = 1024 GB.');
    $e('pv_rinci').innerHTML = h;
  }

  /* ---------- Tab ---------- */
  // Pola tab WAI-ARIA: panah kiri/kanan, Home, End; hanya tab aktif yang masuk urutan Tab.
  function pasangTab(daftarEl) {
    var $b = $(daftarEl).children('[role=tab]');
    function pilih(el) {
      $b.each(function () {
        var on = this === el;
        $(this).attr({ 'aria-selected': on ? 'true' : 'false', tabindex: on ? 0 : -1 });
        $e(this.getAttribute('aria-controls')).hidden = !on;
      });
    }
    $b.on('click', function () { pilih(this); });
    $b.on('keydown', function (e) {
      var i = $b.index(this), n = $b.length;
      var k = { 37: (i + n - 1) % n, 39: (i + 1) % n, 36: 0, 35: n - 1 }[e.which];
      if (k === undefined) { return; }
      e.preventDefault();
      pilih($b[k]); $b[k].focus();
    });
    pilih($b[0]);
  }

  function tampilkan(d) {
    isiKartu(d); isiWajibHapus(d); isiPeringatan(d); isiHarian(d); isiMasalah(d); isiJenis(d);
  }

  function mulai() {
    siapkanTabel();
    $('#pv_wrap [role=tablist]').each(function () { pasangTab(this); });

    $('#pv_muat').on('click', function () {
      var $b = $(this).prop('disabled', true);
      $b.find('i').addClass('fa-spin');
      $.ajax({ url: URL_DATA, dataType: 'json', timeout: 120000 }).done(function (r) {
        if (r && r.code == 200 && r.data) { tampilkan(r.data); }
        else { banner('bahaya', 'fa-exclamation-triangle', (r && r.message) || 'Data gagal dimuat.'); }
      }).fail(function (x) {
        banner('bahaya', 'fa-exclamation-triangle', 'Data gagal dimuat (' + (x.status || 'tidak ada respon') + '). Coba lagi.');
      }).always(function () { $b.prop('disabled', false).find('i').removeClass('fa-spin'); });
    });

    if (DATA) { tampilkan(DATA); }
    else { banner('bahaya', 'fa-exclamation-triangle', 'Data penyimpanan gagal dihitung. Klik Muat ulang.'); }
  }

  mulai();
})();
</script>
