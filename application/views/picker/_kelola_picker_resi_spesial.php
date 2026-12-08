<div class="card fade-in" id="urs_card_kelola" hidden>
<style>
#urs-page .rsp-item{display:flex; align-items:center; gap:10px; padding:6px 2px; border-bottom:1px solid var(--urs-border); font-size:13px;}
#urs-page .rsp-item:last-child{border-bottom:none;}
#urs-page .rsp-item .nm{flex:1; min-width:0;}
#urs-page .rsp-item small{color:var(--urs-muted);}
#urs-page .rsp-item .jejak{display:block; font-size:11px;}
#urs-page .rsp-item .rsp-keluar{color:var(--urs-danger); padding:6px 8px;}
#urs-page .rsp-item .rsp-tambah{padding:6px 12px;}
</style>

  <div class="card-head"><div class="card-title">Daftar Picker Tambahan (<span id="rsp_jumlah">0</span>)</div></div>
  <div style="font-size:12.5px; color:var(--urs-muted);">Pegawai berjabatan PICKER sudah muncul otomatis. Tambahkan di sini hanya pegawai dari jabatan lain.</div>
  <div>
    <input type="text" class="form-control" id="rsp_cari" placeholder="Tambah: ketik nama atau no. absen…" autocomplete="off">
    <div id="rsp_saran"></div>
  </div>
  <div id="rsp_baris" style="max-height:320px; overflow-y:auto;"></div>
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
      return '<div class="rsp-item"><span class="mono">' + esc(p.no_absen) + '</span>' +
        '<span class="nm"><b>' + esc(p.nama) + '</b> <small>' + esc(p.role) + '</small>' +
          (p.tampil ? '' : ' <span class="label label-warning" title="Tidak aktif di Master Picker / data pegawai">tidak tampil</span>') +
          '<small class="jejak">' + esc(p.waktu) + ' &middot; ' + esc(p.oleh) + '</small></span>' +
        '<button type="button" class="btn btn-ghost rsp-keluar" data-id="' + esc(p.id_pegawai) + '">Keluarkan</button></div>';
    }).join('') || '<div class="rsp-item">Belum ada tambahan</div>');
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
        ? '<button type="button" class="btn btn-primary rsp-tambah" data-id="' + esc(p.id_pegawai) + '">Tambah</button>'
        : '<small class="text-muted">' + KETERANGAN[p.status] + '</small>';
      return '<div class="rsp-item"><span class="mono">' + esc(p.no_absen) + '</span>' +
        '<span class="nm"><b>' + esc(p.nama) + '</b> <small>' + esc(p.role) + '</small></span>' + aksi + '</div>';
    }).join('') || '<div class="rsp-item">Tidak ada yang cocok</div>');
  }

  function kirim(url, id, sesudah){
    if (sibuk) return;
    sibuk = true;
    $('#urs_card_kelola button').prop('disabled', true);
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
        $('#urs-page').trigger('rsp:berubah', [res.data.roster]);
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
