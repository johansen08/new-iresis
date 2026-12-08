<div id="ups-page">
<?php if (!$boleh): ?>
  <div class="alert alert-warning">Anda tidak punya akses ke menu Update Picker Spesial.</div>
<?php else: ?>
<style>
#ups-page{max-width:960px; margin:0 auto; display:flex; flex-direction:column; gap:14px; color:#1c1f2a;}
#ups-page [hidden]{display:none!important;}
#ups-page h1{font-size:17px; font-weight:800; margin:0;}
#ups-page .card{background:#fff; border:1px solid #e2e4ea; border-radius:14px; padding:16px; display:flex; flex-direction:column; gap:12px; box-shadow:0 8px 24px -12px rgba(20,22,35,.12);}
#ups-page .baris{display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;}
#ups-page label{font-size:11px; font-weight:700; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; margin:0 0 5px; display:block;}
#ups-page .isian{border:1px solid #e2e4ea; background:#f8f9fb; border-radius:9px; padding:8px 10px; font-size:13.5px; height:38px; width:100%;}
#ups-page .isian:focus{outline:2px solid #4f46e5; outline-offset:-1px; background:#fff;}
#ups-page .tombol{border:none; border-radius:9px; padding:9px 14px; font-size:13px; font-weight:700; cursor:pointer; background:#4f46e5; color:#fff;}
#ups-page .tombol:disabled{opacity:.4; cursor:not-allowed;}
#ups-page .tombol.polos{background:#eef0ff; color:#4f46e5;}
#ups-page .tabel-wrap{overflow-x:auto;}
#ups-page table{width:100%; border-collapse:collapse; font-size:13px;}
#ups-page th{text-align:left; font-size:11px; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; padding:7px 8px; border-bottom:1px solid #e2e4ea; white-space:nowrap;}
#ups-page td{padding:8px; border-bottom:1px solid #eef0f4; vertical-align:middle;}
#ups-page .angka{font-family:'Courier New',monospace; font-weight:700;}
#ups-page .redup{color:#6b7280; font-size:12px;}
#ups-page .pil{display:inline-block; font-size:11px; font-weight:700; border-radius:99px; padding:3px 9px; white-space:nowrap;}
#ups-page .pil.ok{background:#e8f7ef; color:#16794f;}
#ups-page .pil.awas{background:#fef3e4; color:#92450d;}
#ups-page .combo{position:relative;}
#ups-page .combo-list{position:absolute; z-index:30; top:calc(100% + 4px); left:0; right:0; background:#fff; border:1px solid #e2e4ea; border-radius:10px; max-height:220px; overflow-y:auto; box-shadow:0 8px 24px -12px rgba(20,22,35,.25);}
#ups-page .combo-item{display:flex; gap:9px; padding:8px 10px; cursor:pointer; font-size:13px; font-weight:700;}
#ups-page .combo-item:hover{background:#eef0ff;}
#ups-page .combo-item .angka{color:#4f46e5; min-width:36px;}
</style>

<h1>Update Picker Spesial</h1>

<div class="card" id="ups_card_daftar">
  <div class="baris">
    <div><label for="ups_dari">Dari</label><input type="date" class="isian" id="ups_dari" value="<?= date('Y-m-d', strtotime('-6 days')) ?>"></div>
    <div><label for="ups_sampai">Sampai</label><input type="date" class="isian" id="ups_sampai" value="<?= date('Y-m-d') ?>"></div>
    <div style="flex:1; min-width:220px;"><label for="ups_cari">Cari (semua tanggal)</label><input type="text" class="isian" id="ups_cari" placeholder="No Resi, nama picker, nama file, atau #batch" autocomplete="off"></div>
    <button type="button" class="tombol" id="ups_btn_tampil">Tampilkan</button>
  </div>
  <div class="tabel-wrap">
    <table>
      <thead><tr><th>Batch</th><th>Waktu upload</th><th>Picker</th><th>Resi</th><th>File</th><th>Diupload oleh</th><th></th></tr></thead>
      <tbody id="ups_daftar"><tr><td colspan="7" class="redup">Memuat&hellip;</td></tr></tbody>
    </table>
  </div>
</div>

<div class="card" id="ups_card_detail" hidden>
  <div class="baris" style="justify-content:space-between; align-items:center;">
    <div>
      <div style="font-weight:800; font-size:15px;" id="ups_judul"></div>
      <div class="redup" id="ups_subjudul"></div>
    </div>
    <button type="button" class="tombol polos" id="ups_btn_kembali">&larr; Kembali ke daftar</button>
  </div>

  <div>
    <span class="pil ok" id="ups_pil_bisa"></span>
    <span class="pil awas" id="ups_pil_lewat" hidden></span>
  </div>

  <?php if ($boleh_ubah): ?>
  <div class="baris">
    <div style="flex:1; min-width:240px;" class="combo">
      <label for="ups_picker_input">Picker baru</label>
      <input type="text" class="isian" id="ups_picker_input" placeholder="Ketik no. absen atau nama&hellip;" autocomplete="off">
      <div class="combo-list" id="ups_picker_list" hidden></div>
    </div>
    <button type="button" class="tombol" id="ups_btn_ganti" disabled>Ganti Picker</button>
  </div>
  <div class="redup">Hanya nama picker yang berubah. Tanggal dan jam scan tetap.</div>
  <?php else: ?>
  <div class="redup">Mode Arsip hanya untuk membaca.</div>
  <?php endif; ?>

  <div id="ups_box_riwayat" hidden>
    <label>Riwayat ganti picker</label>
    <div id="ups_riwayat" class="redup"></div>
  </div>

  <div class="tabel-wrap" style="max-height:360px; overflow-y:auto;">
    <table>
      <thead><tr><th>No</th><th>No Resi</th><th>Picker sekarang</th><th>Keterangan</th></tr></thead>
      <tbody id="ups_resi"></tbody>
    </table>
  </div>
</div>

<script type="text/javascript">
(function(){
  var ROSTER = <?= json_encode($roster, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var $page = $('#ups-page');
  var batchAktif = null;   // {id, picker, namaPicker, jumlahBisa}
  var pickerBaru = null;
  var urutanDaftar = 0;    // abaikan balasan pencarian yang sudah basi

  function esc(s){ return $('<div>').text(s == null ? '' : String(s)).html(); }
  function waktu(s){
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(s || '');
    return m ? m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] + '.' + m[5] : '-';
  }
  function pesan(teks, tipe){ noty({ text: esc(teks), layout: 'topRight', type: tipe, timeout: 5000 }); }

  function kirim(url, data, sukses, selesai){
    $.ajax({
      url: url, type: 'post', data: data, timeout: 600000,
      success: function(res){
        if (typeof res === 'string') { try { res = JSON.parse(res); } catch(e) {} }
        if (!res || (res.code !== 200 && res.code !== 201)) {
          pesan((res && res.message) || 'Permintaan gagal (sesi mungkin habis, muat ulang halaman)', 'error');
          return;
        }
        sukses(res.data || {}, res);
      },
      error: function(){ pesan('Gagal menghubungi server', 'error'); },
      complete: selesai
    });
  }

  // ---- daftar batch ----
  function muatDaftar(){
    var urutan = ++urutanDaftar;
    var $tb = $('#ups_daftar').html('<tr><td colspan="7" class="redup">Memuat&hellip;</td></tr>');
    kirim('picker/data-batch-resi-spesial', {
      dari: $('#ups_dari').val(), sampai: $('#ups_sampai').val(), cari: $.trim($('#ups_cari').val())
    }, function(d){
      if (urutan !== urutanDaftar) return;
      var rows = d.batch || [];
      if (!rows.length) {
        $tb.html('<tr><td colspan="7" class="redup">Tidak ada batch. History tercatat untuk upload sejak menu ini dipasang.</td></tr>');
        return;
      }
      $tb.html($.map(rows, function(r){
        var lain = parseInt(r.jumlah_resi, 10) - parseInt(r.masih_picker_ini, 10);
        return '<tr>' +
          '<td class="angka">#' + esc(r.id_batch) + '</td>' +
          '<td>' + esc(waktu(r.created_at)) + '</td>' +
          '<td><b>' + esc(r.nama_pegawai || '-') + '</b>' + (r.updated_at ? '<div class="redup">diganti ' + esc(waktu(r.updated_at)) + '</div>' : '') + '</td>' +
          '<td><span class="angka">' + esc(r.jumlah_resi) + '</span>' + (lain > 0 ? ' <span class="pil awas">' + lain + ' nama lain</span>' : '') + '</td>' +
          '<td class="redup">' + esc(r.nama_file || '-') + '</td>' +
          '<td>' + esc(r.dibuat_oleh || '-') + '</td>' +
          '<td style="text-align:right;"><button type="button" class="tombol polos ups-buka" data-id="' + esc(r.id_batch) + '">Buka</button></td>' +
        '</tr>';
      }).join(''));
    });
  }

  $('#ups_btn_tampil').on('click', muatDaftar);
  $('#ups_cari').on('keydown', function(e){ if (e.which === 13) { e.preventDefault(); muatDaftar(); } });

  // ---- detail batch ----
  function tampilkanDetail(d){
    var b = d.batch, bisa = 0, lewat = 0;
    var baris = $.map(d.resi || [], function(r, i){
      if (r.kode === 'BISA') bisa++; else lewat++;
      return '<tr><td>' + (i + 1) + '</td><td class="angka">' + esc(r.noresi) + '</td><td>' + esc(r.nama_pegawai || '-') + '</td>' +
        '<td>' + (r.kode === 'BISA' ? '<span class="pil ok">Ikut diubah</span>' : '<span class="pil awas">' + esc(r.keterangan) + '</span>') + '</td></tr>';
    }).join('');

    batchAktif = { id: b.id_batch, picker: b.id_pegawaipicker, namaPicker: b.nama_pegawai, jumlahBisa: bisa };
    $('#ups_judul').text('Batch #' + b.id_batch + ' · ' + b.nama_pegawai);
    $('#ups_subjudul').text(waktu(b.created_at) + (b.nama_file ? ' · ' + b.nama_file : ''));
    $('#ups_pil_bisa').text(bisa + ' resi bisa diubah');
    $('#ups_pil_lewat').text(lewat + ' dilewati').attr('hidden', lewat === 0);
    $('#ups_resi').html(baris);

    var riwayat = d.riwayat || [];
    $('#ups_riwayat').html($.map(riwayat, function(l){
      return '<div>' + esc(waktu(l.changed_at)) + ' — ' + esc(l.dari || '-') + ' &rarr; <b>' + esc(l.ke || '-') + '</b>: ' +
        esc(l.jumlah_diubah) + ' resi' + (parseInt(l.jumlah_dilewati, 10) ? ', ' + esc(l.jumlah_dilewati) + ' dilewati' : '') +
        ' (oleh ' + esc(l.oleh || '-') + ')</div>';
    }).join(''));
    $('#ups_box_riwayat').attr('hidden', riwayat.length === 0);

    kosongkanPicker();
    $('#ups_card_daftar').attr('hidden', true);
    $('#ups_card_detail').attr('hidden', false);
  }

  $page.on('click', '.ups-buka', function(){
    var $b = $(this).prop('disabled', true);
    kirim('picker/detail-batch-resi-spesial', { id_batch: $b.attr('data-id') }, tampilkanDetail, function(){ $b.prop('disabled', false); });
  });

  $('#ups_btn_kembali').on('click', function(){
    batchAktif = null;
    $('#ups_card_detail').attr('hidden', true);
    $('#ups_card_daftar').attr('hidden', false);
    muatDaftar();
  });

  // ---- pilih picker baru ----
  var $input = $('#ups_picker_input');
  var $list = $('#ups_picker_list');
  var saran = [];

  function cekSiap(){
    $('#ups_btn_ganti').prop('disabled', !(batchAktif && batchAktif.jumlahBisa > 0 && pickerBaru));
  }
  function kosongkanPicker(){
    pickerBaru = null;
    $input.val('');
    $list.attr('hidden', true);
    cekSiap();
  }
  function cariPicker(q){
    q = $.trim(q).toLowerCase();
    var angka = /^\d+$/.test(q) ? parseInt(q, 10) : null;
    var persis = [], lain = [];
    $.each(ROSTER, function(_, p){
      if (batchAktif && String(p.id_pegawai) === String(batchAktif.picker)) return;
      if (angka !== null && parseInt(p.no_absen, 10) === angka) persis.push(p);
      else if (angka !== null ? p.no_absen.indexOf(q) !== -1 : p.nama.toLowerCase().indexOf(q) !== -1) lain.push(p);
    });
    return persis.concat(lain).slice(0, 8);
  }
  function renderSaran(){
    saran = cariPicker($input.val());
    $list.html($.map(saran, function(p, i){
      return '<div class="combo-item" data-i="' + i + '"><span class="angka">' + esc(p.no_absen) + '</span><span>' + esc(p.nama) + '</span></div>';
    }).join('') || '<div class="combo-item redup">Tidak ada yang cocok</div>').attr('hidden', false);
  }

  $input.on('focus', renderSaran);
  $input.on('input', function(){ pickerBaru = null; cekSiap(); renderSaran(); });
  $input.on('blur', function(){ setTimeout(function(){ $list.attr('hidden', true); }, 150); });
  $list.on('mousedown', '.combo-item', function(e){
    var p = saran[$(this).data('i')];
    if (!p) return;
    e.preventDefault();
    pickerBaru = p;
    $input.val(p.no_absen + ' - ' + p.nama);
    $list.attr('hidden', true);
    cekSiap();
  });

  // ---- ganti picker ----
  $('#ups_btn_ganti').on('click', function(){
    if (!batchAktif || !pickerBaru) return;
    if (!confirm('Pindahkan ' + batchAktif.jumlahBisa + ' resi Batch #' + batchAktif.id + ' dari ' + batchAktif.namaPicker + ' ke ' + pickerBaru.nama + '?')) return;

    var $b = $(this).prop('disabled', true).text('Menyimpan...');
    kirim('picker/ganti-picker-batch-resi-spesial', {
      id_batch: batchAktif.id, picker_lama: batchAktif.picker, id_pegawaipicker: pickerBaru.id_pegawai
    }, function(d, res){
      pesan(res.message, 'success');
      tampilkanDetail(d);
    }, function(){ $b.text('Ganti Picker'); cekSiap(); });
  });

  muatDaftar();
})();
</script>
<?php endif; ?>
</div>
