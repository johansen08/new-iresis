<div id="rsp-page">
<style>
#rsp-page{max-width:760px; margin:0 auto;}
#rsp-page .panel-body{padding:15px;}
#rsp-page .saran{max-height:260px; overflow-y:auto; margin:8px 0 0;}
#rsp-page .saran .list-group-item{display:flex; align-items:center; gap:10px;}
#rsp-page .saran .nm{flex:1;}
#rsp-page .mono{font-family:'Courier New',monospace; font-weight:700;}
#rsp-page td, #rsp-page th{vertical-align:middle !important;}
</style>

<?php if ($mode_arsip): ?>
  <div class="alert alert-warning">Mode Arsip hanya untuk membaca. Keluar dari Mode Arsip untuk mengelola daftar picker.</div>
<?php elseif (!$boleh): ?>
  <div class="alert alert-danger">Anda tidak punya akses ke menu Picker Resi Spesial.</div>
<?php else: ?>
  <div class="panel panel-default">
    <div class="panel-heading"><h3 class="panel-title">Tambah Picker Resi Spesial</h3></div>
    <div class="panel-body">
      <p>Pegawai berjabatan PICKER sudah muncul otomatis di Upload Resi Spesial. Tambahkan di sini hanya pegawai dari jabatan lain.</p>
      <input type="text" class="form-control" id="rsp_cari" placeholder="Ketik nama atau no. absen…" autocomplete="off">
      <ul class="list-group saran" id="rsp_saran"></ul>
    </div>
  </div>

  <div class="panel panel-default">
    <div class="panel-heading"><h3 class="panel-title">Daftar Tambahan (<span id="rsp_jumlah">0</span>)</h3></div>
    <div class="panel-body table-responsive">
      <table class="table table-striped">
        <thead><tr><th>No. Absen</th><th>Nama</th><th>Jabatan</th><th>Ditambahkan</th><th></th></tr></thead>
        <tbody id="rsp_baris"></tbody>
      </table>
    </div>
  </div>
<?php endif; ?>
</div>

<script type="text/javascript">
(function(){
  var DAFTAR = <?= json_encode($daftar, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var KANDIDAT = <?= json_encode($kandidat, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var KETERANGAN = {
    SUDAH: 'sudah di daftar',
    OTOMATIS: 'PICKER, sudah otomatis',
    BELUM_MASTER: 'belum ada di Master Picker'
  };
  var sibuk = false;

  function esc(s){ return $('<div>').text(s == null ? '' : String(s)).html(); }
  function pesan(teks, tipe){ noty({ text: esc(teks), layout: 'topRight', type: tipe, timeout: 4000 }); }

  function gambarDaftar(){
    $('#rsp_jumlah').text(DAFTAR.length);
    $('#rsp_baris').html($.map(DAFTAR, function(p){
      return '<tr><td class="mono">' + esc(p.no_absen) + '</td>' +
        '<td><b>' + esc(p.nama) + '</b>' + (p.tampil ? '' : ' <span class="label label-warning" title="Tidak aktif di Master Picker / data pegawai">tidak tampil</span>') + '</td>' +
        '<td>' + esc(p.role) + '</td>' +
        '<td><small>' + esc(p.waktu) + '<br>' + esc(p.oleh) + '</small></td>' +
        '<td class="text-right"><button type="button" class="btn btn-danger btn-sm rsp-keluar" data-id="' + esc(p.id_pegawai) + '">Keluarkan</button></td></tr>';
    }).join('') || '<tr><td colspan="5" class="text-center text-muted">Belum ada tambahan</td></tr>');
  }

  function gambarSaran(){
    var q = $.trim($('#rsp_cari').val() || '').toLowerCase();
    if (q === '') { $('#rsp_saran').empty(); return; }
    var hasil = $.grep(KANDIDAT, function(p){
      return p.nama.toLowerCase().indexOf(q) !== -1 || p.no_absen.indexOf(q) !== -1;
    });
    // Yang bisa ditambahkan ditaruh paling atas supaya tidak terpotong.
    hasil.sort(function(a, b){ return (a.status === 'BISA' ? 0 : 1) - (b.status === 'BISA' ? 0 : 1); });
    $('#rsp_saran').html($.map(hasil.slice(0, 10), function(p){
      var aksi = p.status === 'BISA'
        ? '<button type="button" class="btn btn-primary btn-sm rsp-tambah" data-id="' + esc(p.id_pegawai) + '">Tambah</button>'
        : '<small class="text-muted">' + KETERANGAN[p.status] + '</small>';
      return '<li class="list-group-item"><span class="mono">' + esc(p.no_absen) + '</span>' +
        '<span class="nm"><b>' + esc(p.nama) + '</b> <small class="text-muted">' + esc(p.role) + '</small></span>' + aksi + '</li>';
    }).join('') || '<li class="list-group-item text-muted">Tidak ada yang cocok</li>');
  }

  function kirim(url, id, sesudah){
    if (sibuk) return;
    sibuk = true;
    $('#rsp-page button').prop('disabled', true);
    $.ajax({
      url: url,
      type: 'post',
      data: { id_pegawai: id },
      dataType: 'json',
      timeout: 60000,
      success: function(res){
        if (!res || res.code !== 200) {
          pesan((res && (res.message || '')) || 'Gagal menyimpan', 'error');
          return;
        }
        DAFTAR = res.data.daftar;
        KANDIDAT = res.data.kandidat;
        pesan(res.message, 'success');
        if (sesudah) sesudah();
      },
      error: function(xhr){
        pesan('Gagal menghubungi server (' + xhr.status + ')', 'error');
      },
      complete: function(){
        sibuk = false;
        gambarDaftar();
        gambarSaran();
      }
    });
  }

  $('#rsp_cari').on('input', gambarSaran);
  $('#rsp_saran').on('click', '.rsp-tambah', function(){
    kirim('picker/tambah-resi-spesial-picker', $(this).attr('data-id'), function(){ $('#rsp_cari').val(''); });
  });
  $('#rsp_baris').on('click', '.rsp-keluar', function(){
    var id = $(this).attr('data-id');
    var p = $.grep(DAFTAR, function(x){ return String(x.id_pegawai) === id; })[0];
    if (!p || !confirm('Keluarkan ' + p.nama + ' dari pilihan Upload Resi Spesial?')) return;
    kirim('picker/keluarkan-resi-spesial-picker', id);
  });

  gambarDaftar();
})();
</script>
