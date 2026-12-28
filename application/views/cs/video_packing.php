<style>
  /* Video tetap terlihat saat daftar SKU / info di kanan digulir. */
  /* Ponsel/tablet: ringkasan resi, video + info packing, lalu daftar SKU.
     Desktop: video di kiri, ringkasan + SKU di kanan. */
  #vp-hasil .vp-layout { display: grid; gap: 0 15px; grid-template-columns: minmax(0, 1fr);
    grid-template-areas: "ring" "kiri" "sku"; }
  @media (min-width: 992px) {
    #vp-hasil .vp-layout { grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
      grid-template-areas: "kiri ring" "kiri sku"; grid-template-rows: auto 1fr; align-items: start; }
    #vp-hasil .vp-menempel { position: sticky; top: 10px; }
  }
  /* Tipografi menu ini. Font tetap Open Sans (sama dengan aplikasi); kode (resi,
     SKU) memakai monospace supaya 0/O dan 1/I mudah dibedakan saat dicocokkan.
     Warna: teks utama #111827, sekunder #374151, label #6b7280 (kontras >= 4.5:1;
     .text-muted bawaan tema #ccd0d9 terlalu pucat di atas putih). */
  .vp-root { --vp-teks: #111827; --vp-sedang: #374151; --vp-label: #6b7280;
    --vp-kode: Consolas, "Courier New", ui-monospace, monospace; font-size: 13px; color: var(--vp-teks); }
  .vp-root .text-muted { color: var(--vp-label); }
  #vp-noresi { font-family: var(--vp-kode); font-size: 17px; font-weight: 600; height: 46px; color: var(--vp-teks); letter-spacing: .02em; padding: 6px 54px 6px 48px; border-radius: 6px; }
  /* Ikon cari di dalam kolom (kiri), tombol info bulat di dalam kolom (kanan): sejajar tengah dan seukuran. */
  .vp-cari { position: relative; }
  #vp-status-cari, #vp-info-tombol { position: absolute; top: 50%; display: flex; align-items: center; justify-content: center; color: var(--vp-label); }
  #vp-status-cari { left: 0; width: 48px; height: 46px; margin-top: -23px; font-size: 18px; pointer-events: none; }
  #vp-noresi:focus ~ #vp-status-cari { color: #e91e63; }
  #vp-info-tombol { right: 8px; width: 34px; height: 34px; margin-top: -17px; border-radius: 50%; font-size: 20px; text-decoration: none; }
  #vp-info-tombol:hover, #vp-info-tombol:focus { background: #eef0f3; color: var(--vp-teks); }
  #vp-info { font-size: 13px; color: var(--vp-sedang); line-height: 1.5; }
  #vp-riwayat .label { font-size: 12px; font-weight: 600; padding: .3em .7em; }
  #vp-riwayat small { font-size: 12px; }
  .vp-root .label { font-size: 11px; font-weight: 600; letter-spacing: .02em; }
  .vp-root .btn-sm { font-size: 13px; }
  .vp-cap { font-size: 11px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--vp-label); margin-bottom: 6px; }
  .vp-lbl { font-size: 11px; font-weight: 600; color: var(--vp-label); }
  .vp-val { font-size: 14px; font-weight: 600; color: var(--vp-teks); }
  .vp-val strong { font-weight: 700; }
  .vp-resi { font-family: var(--vp-kode); font-size: 24px; font-weight: 700; line-height: 1.2; word-break: break-all; color: var(--vp-teks); }
  .vp-toko { font-size: 13px; color: var(--vp-sedang); margin-top: 4px; }
  .vp-total { font-size: 24px; font-weight: 700; line-height: 1.2; color: var(--vp-teks); }
  .vp-total-sub { font-size: 13px; color: var(--vp-sedang); }
  .vp-sku { font-family: var(--vp-kode); font-size: 14px; font-weight: 700; color: var(--vp-teks); }
  .vp-nama { font-size: 13px; color: var(--vp-sedang); line-height: 1.35; }
  .vp-nama strong { color: var(--vp-teks); }
  .vp-rak { font-size: 12px; color: var(--vp-label); }
  .vp-qty { font-size: 17px; font-weight: 700; }
  .vp-berkas { font-size: 12px; color: var(--vp-label); margin-top: 8px; word-break: break-all; }
  #vp-hasil .panel-heading { font-size: 14px; color: var(--vp-teks); }
  #vp-hasil th { font-size: 11px; font-weight: 600; color: var(--vp-label); text-transform: uppercase; letter-spacing: .06em; }
  .vp-foto-wrap { position: relative; display: block; width: 52px; height: 52px; border-radius: 4px; overflow: hidden; cursor: zoom-in; background: #eee; }
  .vp-foto, .vp-foto-kosong { width: 52px; height: 52px; object-fit: cover; background: #eee; display: block; border-radius: 4px; }
  .vp-foto-mata { position: absolute; right: 2px; bottom: 2px; width: 20px; height: 20px; line-height: 20px; text-align: center;
    font-size: 11px; color: #fff; background: rgba(17, 24, 39, .72); border-radius: 50%; transition: transform .12s, background .12s; }
  .vp-foto-wrap:hover .vp-foto-mata { background: #e91e63; transform: scale(1.15); }
  /* Pop up berada di luar .vp-root, jadi ukurannya mengikuti layar, bukan zoom menu. */
  #vp-foto-popup { position: fixed; inset: 0; z-index: 99999; background: rgba(0, 0, 0, .82); display: flex;
    align-items: center; justify-content: center; padding: 24px; cursor: zoom-out; }
  #vp-foto-popup .vp-foto-isi { max-width: 100%; text-align: center; cursor: default; }
  #vp-foto-popup img { min-width: min(440px, 92vw); max-width: 92vw; max-height: 80vh; object-fit: contain; background: #fff; border-radius: 6px; box-shadow: 0 8px 40px rgba(0,0,0,.5); }
  #vp-foto-popup .vp-foto-muat { color: #fff; font-size: 28px; padding: 40px; }
  #vp-foto-popup .vp-foto-judul { margin-top: 12px; color: #fff; font-size: 16px; }
  #vp-foto-popup .vp-foto-judul strong { font-family: Consolas, "Courier New", monospace; font-size: 18px; margin-right: 10px; }
  #vp-foto-popup .vp-foto-judul span { color: #d1d5db; }
  #vp-foto-popup .vp-foto-tutup { position: absolute; top: 14px; right: 18px; width: 44px; height: 44px; border: 0; border-radius: 50%;
    background: rgba(255,255,255,.18); color: #fff; font-size: 22px; cursor: pointer; }
  #vp-foto-popup .vp-foto-tutup:hover { background: rgba(255,255,255,.34); }
  @media (min-width: 2200px) { #vp-foto-popup img { max-height: 84vh; } #vp-foto-popup .vp-foto-judul { font-size: 22px; } }
  .vp-pemutar { background: #111827; border-radius: 4px; overflow: hidden; }
  .vp-panggung { position: relative; overflow: hidden; background: #000; line-height: 0; user-select: none; }
  .vp-video { width: 100%; max-height: calc(70vh / var(--vp-zoom, 1)); background: #000; display: block; transform-origin: 0 0; cursor: pointer; }
  .vp-panggung.vp-zoomed .vp-video { cursor: grab; }
  .vp-panggung.vp-geser .vp-video { cursor: grabbing; }
  .vp-bar { display: flex; align-items: center; gap: 6px; padding: 6px 8px; color: #fff; font-size: 12px; line-height: 1.2; flex-wrap: wrap; }
  .vp-bar button { border: 0; background: rgba(255,255,255,.14); color: #fff; min-width: 32px; height: 30px; border-radius: 4px; font-size: 14px; cursor: pointer; padding: 0 8px; }
  .vp-bar button:hover:not(:disabled) { background: rgba(255,255,255,.3); }
  .vp-bar button:disabled { opacity: .35; cursor: default; }
  .vp-bar .vp-seek { flex: 1 1 140px; min-width: 100px; margin: 0; }
  .vp-bar .vp-waktu { font-family: var(--vp-kode); min-width: 92px; text-align: center; }
  .vp-bar .vp-laju { font-family: var(--vp-kode); min-width: 44px; text-align: center; }
  .vp-bar .vp-skala { font-family: var(--vp-kode); min-width: 44px; text-align: center; }
  .vp-bar .vp-pisah { width: 1px; height: 20px; background: rgba(255,255,255,.25); margin: 0 2px; }
  .vp-pemutar:fullscreen { display: flex; flex-direction: column; border-radius: 0; }
  .vp-pemutar:fullscreen .vp-panggung { flex: 1; display: flex; align-items: center; justify-content: center; }
  .vp-pemutar:fullscreen .vp-video { max-height: 100%; height: 100%; object-fit: contain; }
  .vp-nomor + .vp-nomor { margin-top: 8px; }
  .vp-nilai { display: flex; align-items: center; gap: 8px; }
  .vp-nilai > span { min-width: 0; }
  .vp-pesanan { font-family: var(--vp-kode); font-size: 14px; font-weight: 700; color: var(--vp-teks); word-break: normal; }
  .vp-salin { border: 1px solid #d1d5db; background: #fff; color: var(--vp-sedang); width: 30px; height: 30px; border-radius: 4px; font-size: 14px; cursor: pointer; padding: 0; flex: none; }
  .vp-salin:hover { background: #f3f4f6; color: var(--vp-teks); }
  .vp-salin.vp-sudah { background: #16a34a; border-color: #16a34a; color: #fff; }

  /* Monitor besar (Full HD ke atas, QHD, 4K, TV): seluruh isi menu diperbesar
     bertahap menurut lebar layar supaya terbaca dari jarak meja/dinding. Pakai
     `zoom` agar font, jarak, foto SKU, dan video ikut membesar sebanding; tinggi
     video dibagi faktor zoom supaya tetap muat di layar tanpa menggulir. */
  .vp-root { zoom: var(--vp-zoom, 1); }
  @media (min-width: 1700px) { .vp-root { --vp-zoom: 1.2; } }
  @media (min-width: 2200px) { .vp-root { --vp-zoom: 1.5; } }
  @media (min-width: 3000px) { .vp-root { --vp-zoom: 2; } }
  @media (min-width: 3800px) { .vp-root { --vp-zoom: 2.6; } }
  #vp-riwayat { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
  #vp-hasil .vp-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px 14px; }
  @media (max-width: 575px) { #vp-hasil .vp-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
<?php $vp_retur = !empty($vp_retur); ?>
<div class="row vp-root">
  <div class="col-md-12">
    <div class="panel panel-default">
<?php if ($vp_retur): ?>
      <div class="panel-heading"><strong><i class="fa fa-video-camera"></i> Video Retur</strong>
        <small class="text-muted">&nbsp;rekaman Buka Retur dari Scan Retur (Webcam), file &lt;noresi&gt;-R.webm</small></div>
<?php endif; ?>

      <div class="panel-body">
        <!-- Sengaja bukan <form>: submit form di aplikasi ini dibajak SPA
             (plugins.js) dan hasilnya diperlakukan sebagai ganti halaman. -->
        <div class="row">
          <div class="col-md-12">
            <div class="vp-cari">
              <input
                type="text"
                class="form-control"
                id="vp-noresi"
                placeholder="Scan atau ketik nomor resi"
                autocomplete="off"
              />
              <span id="vp-status-cari"><i class="fa fa-search"></i></span>
              <a href="#" id="vp-info-tombol" title="Cara pakai">
                <i class="fa fa-info-circle"></i>
              </a>
            </div>
            <div id="vp-info" class="well well-sm" style="display: none; margin: 8px 0 0;">
              <strong>Cara pakai:</strong> scan atau tempel (<kbd>Ctrl</kbd>+<kbd>V</kbd>) nomor resi.
              Pencarian jalan otomatis dan video langsung diputar. Scan berikutnya otomatis
              menggantikan resi sebelumnya. Tekan <kbd>Esc</kbd> untuk mengosongkan kolom.
            </div>
            <div id="vp-riwayat" style="display: none; margin-top: 4px;"></div>
          </div>
        </div>
      </div>

      <div class="panel-body" id="vp-hasil" style="padding-top: 0;"></div>

      <div class="panel-footer" style="background: transparent;">
        <a href="#" id="vp-kunci-tombol" class="text-muted"><i class="fa fa-unlock-alt"></i> Kunci rekam retur yang dibuka (audit)</a>
        <div id="vp-kunci-isi" style="display: none; margin-top: 8px;"></div>
      </div>

    </div>
  </div>
</div>

<script type="text/javascript">
  (function () {
    var urlCari     = <?= json_encode(base_url($vp_retur ? 'retur/get-video-retur' : 'cs/get-video-packing')) ?>;
    var noresiAktif = '';
    var xhrCari = null;
    var KUNCI_RIWAYAT = <?= json_encode($vp_retur ? 'vr_riwayat' : 'vp_riwayat') ?>;
    var MAKS_RIWAYAT  = 3;

    function escapeHtml(teks) {
      return $('<div>').text(teks == null ? '' : teks).html();
    }

    function formatDurasi(detik) {
      detik = parseInt(detik, 10) || 0;
      if (detik <= 0) return 'tidak diketahui';
      var m = Math.floor(detik / 60);
      var s = detik % 60;
      return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    // MEREKAM  = packing masih berlangsung saat ini
    // TERPUTUS = rekaman mati di tengah jalan (tab tertutup, jaringan putus);
    //            berkasnya tetap bisa diputar sampai titik putus
    // SELESAI  = rekaman ditutup normal oleh scan kedua
    function labelStatus(status) {
      if (status === 'MEREKAM') {
        return ' <span class="label label-info">sedang merekam</span>';
      }
      if (status === 'TERPUTUS') {
        return ' <span class="label label-warning">rekaman terputus</span>';
      }
      return '';
    }

    function formatUkuran(byte) {
      byte = parseInt(byte, 10) || 0;
      if (byte < 1024 * 1024) {
        return (byte / 1024).toFixed(0) + ' KB';
      }
      return (byte / 1024 / 1024).toFixed(1) + ' MB';
    }

    // Riwayat resi terakhir: hanya kemudahan per browser, jadi gagal diam-diam
    // kalau localStorage diblokir.
    function bacaRiwayat() {
      try {
        var a = JSON.parse(localStorage.getItem(KUNCI_RIWAYAT) || '[]');
        return $.isArray(a) ? a.slice(0, MAKS_RIWAYAT) : [];
      } catch (e) { return []; }
    }

    function simpanRiwayat(noresi) {
      try {
        var a = bacaRiwayat().filter(function (x) { return x !== noresi; });
        a.unshift(noresi);
        localStorage.setItem(KUNCI_RIWAYAT, JSON.stringify(a.slice(0, MAKS_RIWAYAT)));
      } catch (e) {}
      gambarRiwayat();
    }

    function gambarRiwayat() {
      var a = bacaRiwayat();
      var box = $('#vp-riwayat');
      if (!a.length) { box.hide().empty(); return; }
      var html = '<small class="text-muted">Terakhir dicari:</small> ';
      a.forEach(function (r) {
        html += '<a href="#" class="label label-default vp-riwayat-item" data-resi="' + escapeHtml(r) +
          '">' + escapeHtml(r) + '</a>';
      });
      html += ' <a href="#" id="vp-riwayat-hapus" class="text-muted"><small>hapus</small></a>';
      box.html(html).show();
    }

    function pesan(tipe, teks) {
      $('#vp-hasil').html(
        '<div class="alert alert-' + tipe + '" style="margin-bottom: 0;">' + escapeHtml(teks) + '</div>'
      );
    }

    function tglIndo(s) {
      var p = String(s || '').split('-');
      return p.length === 3 ? p[2] + '-' + p[1] + '-' + p[0] : (s || '-');
    }

    // Judul kecil huruf kapital di atas tiap kelompok informasi: membuat urutan
    // baca jelas (resi -> isi resi -> rekaman) tanpa menambah garis dan kotak.
    function judulBagian(teks) {
      return '<div class="vp-cap">' +
        escapeHtml(teks) + '</div>';
    }

    // Satu sel pada grid info packing: label kecil di atas, nilai di bawahnya.
    function selInfo(label, nilaiHtml) {
      return '<div>' +
        '<div class="vp-lbl">' + escapeHtml(label) + '</div>' +
        '<div class="vp-val">' + nilaiHtml + '</div>' +
      '</div>';
    }

    // Isi resi: apa yang SEHARUSNYA ada di paket. Dipisah dari info rekaman supaya
    // CS bisa mencocokkan isi video dengan daftar ini sambil menonton.
    function gambarIsiResi(noresi, resi) {
      var html = '<div class="panel panel-default"><div class="panel-body">';

      html += '<div class="row"><div class="col-sm-8">' +
          '<div class="vp-nomor"><div class="vp-lbl">No resi</div><div class="vp-nilai">' +
            '<span class="vp-resi">' + escapeHtml(noresi) + '</span>' + tombolSalin(noresi, 'no resi') + '</div></div>';
      if (resi && resi.no_pesanan && resi.no_pesanan.length) {
        resi.no_pesanan.forEach(function (np) {
          html += '<div class="vp-nomor"><div class="vp-lbl">No pesanan</div><div class="vp-nilai">' +
            '<span class="vp-pesanan">' + escapeHtml(np) + '</span>' + tombolSalin(np, 'no pesanan') + '</div></div>';
        });
      } else if (resi) {
        html += '<div class="vp-nomor"><div class="vp-lbl">No pesanan</div><span class="text-muted">-</span></div>';
      }
      if (resi) {
        html += '<div class="vp-toko">' + escapeHtml(resi.toko || '-') +
          (resi.status_pesanan ? ' &middot; <span class="label label-default">' + escapeHtml(resi.status_pesanan) + '</span>' : '') +
          '</div>';
      }
      html += '</div>';

      if (resi) {
        html += '<div class="col-sm-4 text-right">' +
          judulBagian('Total isi paket') +
          '<div class="vp-total">' + resi.total_qty + ' pcs</div>' +
          '<div class="vp-total-sub">' + resi.total_sku + ' SKU</div>' +
        '</div>';
      }
      html += '</div>';

      html += '</div></div>';
      var ringkasan = html;

      // Info picking: format sama dengan Info packing (label kecil di atas, nilai tebal).
      var infoPicker = '';
      if (resi) {
        var pk = resi.picker || {};
        var ada = pk.nama && pk.nama !== '-';
        infoPicker = '<div class="panel panel-default"><div class="panel-body" style="padding: 10px 15px;">' +
          judulBagian('Info picking') +
          '<div class="vp-grid" style="grid-template-columns: repeat(2, minmax(0, 1fr));">' +
            selInfo('Picker', ada ? '<strong>' + escapeHtml(pk.nama) + '</strong>' : '<span class="text-muted">belum tercatat</span>') +
            selInfo('No absen', ada && pk.absen ? '<strong>' + escapeHtml(pk.absen) + '</strong>' : '<span class="text-muted">-</span>') +
          '</div></div></div>';
      }

      if (!resi || !resi.items || !resi.items.length) {
        return { ringkasan: ringkasan, picker: infoPicker, sku: '<div class="panel panel-default"><div class="panel-body text-muted">Daftar SKU untuk resi ini tidak ditemukan.</div></div>' };
      }

      // Panel kedua: daftar SKU, terpisah dari ringkasan supaya di ponsel bisa
      // diletakkan di bawah video (lihat .vp-layout).
      html = '<div class="panel panel-default"><div class="panel-body">' +
        judulBagian('SKU yang harus ada di resi ini') +
        '<div class="table-responsive"><table class="table table-condensed" style="margin-bottom: 0;">' +
        '<thead><tr>' +
          '<th style="width: 64px;"></th><th>SKU</th><th class="text-right" style="width: 64px;">Qty</th>' +
        '</tr></thead><tbody>';

      resi.items.forEach(function (it) {
        // Klik thumbnail (ikon mata) membuka gambar besar di pop up.
        var foto = it.foto
          ? '<a href="#" class="vp-foto-wrap" title="Lihat gambar lebih besar"' +
              ' data-foto="' + escapeHtml(it.foto) + '"' +
              ' data-lokal="' + escapeHtml(it.foto_lokal || '') + '"' +
              ' data-judul="' + escapeHtml(it.sku) + '"' +
              ' data-sub="' + escapeHtml([it.nama, it.variasi].filter(Boolean).join(' · ')) + '">' +
              '<img src="' + escapeHtml(it.foto) + '"' + (it.foto_lokal ? ' data-foto-lokal="' + escapeHtml(it.foto_lokal) + '"' : '') +
                ' alt="" class="vp-foto">' +
              '<span class="vp-foto-mata"><i class="fa fa-eye"></i></span>' +
            '</a>'
          : '<div class="vp-foto vp-foto-kosong"></div>';
        var qty = it.qty > 1
          ? '<span class="label label-warning vp-qty">' + it.qty + '</span>'
          : '<span class="vp-qty">' + it.qty + '</span>';
        var detail = [it.nama, it.variasi].filter(Boolean).join(' &middot; ');

        html += '<tr>' +
          '<td style="vertical-align: middle;">' + foto + '</td>' +
          '<td style="vertical-align: middle;"><strong class="vp-sku">' + escapeHtml(it.sku) + '</strong>' +
            (it.kurang > 0 ? ' <span class="label label-danger">kurang ' + it.kurang + '</span>' : '') +
            (detail ? '<div class="vp-nama">' + (it.nama ? escapeHtml(it.nama) : '') +
              (it.variasi ? (it.nama ? ' &middot; ' : '') + '<strong>' + escapeHtml(it.variasi) + '</strong>' : '') + '</div>' : '') +
            (it.rak ? '<div class="vp-rak"><i class="fa fa-map-marker"></i> Rak ' + escapeHtml(it.rak) + '</div>' : '') +
          '</td>' +
          '<td class="text-right" style="vertical-align: middle;">' + qty + '</td>' +
        '</tr>';
      });

      html += '</tbody></table></div></div></div>';
      return { ringkasan: ringkasan, picker: infoPicker, sku: html };
    }

    // Tombol salin satu klik di samping nomor.
    function tombolSalin(nilai, nama) {
      return '<button type="button" class="vp-salin" data-salin="' + escapeHtml(nilai) + '" title="Salin ' + escapeHtml(nama) + '">' +
        '<i class="fa fa-clipboard"></i></button>';
    }

    // total = jumlah rekaman packing ASLI (tanpa rekaman ulang). Rekaman ulang dari
    // menu Fake Video Packing (jenis FAKE, berkas <noresi>-F) diberi judul sendiri
    // dan tidak ikut hitungan bagian.
    function adalahRekamUlang(v) {
      return v.jenis === 'FAKE';
    }

    // Video Retur (-R): rekaman Buka Retur dari menu Scan Retur (Webcam). Bukan video packing, juga tidak
    // ikut hitungan "Terbagi N bagian".
    function adalahRetur(v) {
      return v.jenis === 'RETUR';
    }

    function bukanPackingAsli(v) {
      return adalahRekamUlang(v) || adalahRetur(v);
    }

    function judulRekaman(v, i, total) {
      if (adalahRetur(v)) {
        return 'Video Retur (-R)' + (v.bagian > 1 ? ' ke-' + v.bagian : '');
      }
      if (adalahRekamUlang(v)) {
        return 'Video Ulang (-F)' + (v.bagian > 1 ? ' ke-' + v.bagian : '');
      }
      return total > 1 ? 'Bagian ' + (v.bagian || (i + 1)) + ' dari ' + total : '';
    }

    // Kiri: pemutar video. Dipisah dari info packing supaya video langsung
    // terlihat di layar tanpa harus menggulir melewati daftar SKU.
    function gambarVideo(v, i, total) {
      var judul = judulRekaman(v, i, total);

      return '<div class="panel panel-default">' +
        (judul || v.status !== 'SELESAI'
          ? '<div class="panel-heading"><strong>' + escapeHtml(judul) + '</strong>' + labelStatus(v.status) + '</div>'
          : '') +
        (adalahRetur(v)
          ? '<div class="panel-body" style="padding: 8px 10px 0;"><div class="alert alert-info" style="margin: 0;">' +
              '<i class="fa fa-undo"></i> <strong>Rekaman Buka Retur, bukan video packing.</strong> ' +
              'Direkam petugas retur saat membuka paket yang dikembalikan.' +
            '</div></div>'
          : '') +
        (adalahRekamUlang(v)
          ? '<div class="panel-body" style="padding: 8px 10px 0;"><div class="alert alert-warning" style="margin: 0;">' +
              '<i class="fa fa-exclamation-triangle"></i> <strong>Bukan rekaman packing asli.</strong> ' +
              'Video ini direkam ulang karena video aslinya hilang; isinya peragaan ulang packing resi ini.' +
            '</div></div>'
          : '') +
        '<div class="panel-body" style="padding: 10px;">' +
          '<div class="vp-pemutar">' +
            '<div class="vp-panggung"><video src="' + escapeHtml(v.url) + '" playsinline ' +
              'preload="' + (i === 0 ? 'metadata' : 'none') + '" class="vp-video"></video></div>' +
            '<div class="vp-bar">' +
              '<button type="button" class="vp-putar" title="Putar / jeda"><i class="fa fa-play"></i></button>' +
              '<input type="range" class="vp-seek" min="0" max="1000" value="0" step="1" title="Geser untuk loncat waktu">' +
              '<span class="vp-waktu">0:00 / 0:00</span>' +
              '<button type="button" class="vp-laju-kecil" title="Perlambat 0,25x"><i class="fa fa-backward"></i></button>' +
              '<span class="vp-laju" title="Kecepatan putar">1x</span>' +
              '<button type="button" class="vp-laju-besar" title="Percepat 0,25x"><i class="fa fa-forward"></i></button>' +
              '<span class="vp-pisah"></span>' +
              '<button type="button" class="vp-zoom-kecil" title="Perkecil (Ctrl + roda mouse ke bawah)"><i class="fa fa-search-minus"></i></button>' +
              '<span class="vp-skala">100%</span>' +
              '<button type="button" class="vp-zoom-besar" title="Perbesar (Ctrl + roda mouse ke atas)"><i class="fa fa-search-plus"></i></button>' +
              '<button type="button" class="vp-zoom-reset" title="Ukuran semula (klik dua kali pada video)"><i class="fa fa-compress"></i></button>' +
              '<button type="button" class="vp-layar" title="Layar penuh"><i class="fa fa-expand"></i></button>' +
            '</div>' +
          '</div>' +
          '<div class="vp-galat text-danger" style="display: none; margin-top: 6px;"></div>' +
          '<div style="margin-top: 8px;">' +
            '<a href="' + escapeHtml(v.url) + '?unduh=1" class="btn btn-default btn-sm">' +
              '<i class="fa fa-download"></i> Unduh WebM</a>' +
          '</div>' +
        '</div>' +
      '</div>';
    }

    // Kanan: info packing satu rekaman.
    function gambarInfoPacking(v, i, total) {
      var p = v.packer || { nama: v.nama_packer || '-', jabatan: '', absen: '' };
      var judul = judulRekaman(v, i, total);
      var selesai = v.jam_selesai
        ? escapeHtml(v.jam_selesai)
        : '<span class="text-muted">' + (v.status === 'MEREKAM' ? 'masih merekam' : 'tidak tercatat') + '</span>';

      return '<div class="panel panel-default"><div class="panel-body" style="padding: 10px 15px;">' +
            judulBagian((adalahRetur(v) ? 'Info buka retur' : (adalahRekamUlang(v) ? 'Info rekam ulang' : 'Info packing')) + (judul ? ' - ' + judul : '')) +
            '<div class="vp-grid">' +
              selInfo(adalahRetur(v) ? 'Petugas retur' : 'Packer', '<strong>' + escapeHtml(p.nama) + '</strong>' +
                (p.jabatan ? ' <span class="label label-default">' + escapeHtml(p.jabatan) + '</span>' : '')) +
              selInfo('No absen', p.absen ? '<strong>' + escapeHtml(p.absen) + '</strong>' : '<span class="text-muted">-</span>') +
              selInfo('Komputer', '<strong>' + escapeHtml(v.nama_komputer || '-') + '</strong>') +
              selInfo('Tanggal', '<strong>' + escapeHtml(tglIndo(v.tanggal)) + '</strong>') +
              selInfo('Jam mulai - selesai', '<strong>' + escapeHtml(v.jam_mulai || '-') + '</strong> &ndash; <strong>' + selesai + '</strong>') +
              selInfo('Durasi', '<strong>' + escapeHtml(formatDurasi(v.durasi_detik)) + '</strong>') +
            '</div>' +
            '<div class="vp-berkas">' +
              escapeHtml(v.nama_file || '-') + ' &middot; ' + formatUkuran(v.ukuran_byte) +
            '</div>' +
      '</div></div>';
    }

    function formatWaktu(d) {
      d = isFinite(d) && d > 0 ? Math.floor(d) : 0;
      var m = Math.floor(d / 60), s = d % 60;
      return m + ':' + (s < 10 ? '0' : '') + s;
    }

    // Pemutar sendiri (bukan kontrol bawaan browser) karena kontrol bawaan ikut
    // membesar dan terpotong saat video di-zoom. Zoom: tombol, Ctrl + roda,
    // klik dua kali; saat diperbesar video bisa digeser dengan menyeret.
    function pasangPemutar($pm, v, durasiCatatan) {
      var $pg = $pm.find('.vp-panggung'), pg = $pg[0];
      var ZOOM_MIN = 1, ZOOM_MAKS = 4, ZOOM_LANGKAH = 0.25;
      var LAJU_MIN = 0.25, LAJU_MAKS = 4, LAJU_LANGKAH = 0.25;
      var skala = 1, tx = 0, ty = 0, seretMulai = null, bergeser = false;
      var $putar = $pm.find('.vp-putar'), $seek = $pm.find('.vp-seek'), $waktu = $pm.find('.vp-waktu');

      function terapkan() {
        var w = pg.clientWidth, h = pg.clientHeight;
        tx = Math.min(0, Math.max(w * (1 - skala), tx));
        ty = Math.min(0, Math.max(h * (1 - skala), ty));
        if (skala === 1) { tx = 0; ty = 0; }
        v.style.transform = skala === 1 ? '' : 'translate(' + tx + 'px,' + ty + 'px) scale(' + skala + ')';
        $pg.toggleClass('vp-zoomed', skala > 1);
        $pm.find('.vp-skala').text(Math.round(skala * 100) + '%');
        $pm.find('.vp-zoom-kecil').prop('disabled', skala <= ZOOM_MIN);
        $pm.find('.vp-zoom-besar').prop('disabled', skala >= ZOOM_MAKS);
        $pm.find('.vp-zoom-reset').prop('disabled', skala === 1);
      }
      // Zoom ke skala baru, titik (px, py) pada panggung tetap diam.
      function zoomKe(baru, px, py) {
        baru = Math.max(ZOOM_MIN, Math.min(ZOOM_MAKS, baru));
        if (px == null) { px = pg.clientWidth / 2; py = pg.clientHeight / 2; }
        var cx = (px - tx) / skala, cy = (py - ty) / skala;
        skala = baru; tx = px - cx * skala; ty = py - cy * skala;
        terapkan();
      }
      function langkah(arah) {
        return Math.round((skala + arah * ZOOM_LANGKAH) * 100) / 100;
      }
      // Rekaman WebM dari browser sering tanpa durasi di berkas (duration = Infinity),
      // jadi pakai durasi catatan database sebagai cadangan.
      function durasi() {
        return isFinite(v.duration) && v.duration > 0 ? v.duration : (parseFloat(durasiCatatan) || 0);
      }
      function segarkanWaktu() {
        var d = durasi();
        $waktu.text(formatWaktu(v.currentTime) + ' / ' + formatWaktu(d));
        if (d > 0 && !$seek.data('menggeser')) { $seek.val(Math.min(1000, Math.round(v.currentTime / d * 1000))); }
      }
      function putarJeda() {
        if (v.paused) { var pr = v.play(); if (pr && pr.catch) { pr.catch(function () {}); } } else { v.pause(); }
      }

      $putar.on('click', putarJeda);
      v.addEventListener('play', function () { $putar.html('<i class="fa fa-pause"></i>'); });
      v.addEventListener('pause', function () { $putar.html('<i class="fa fa-play"></i>'); });
      v.addEventListener('timeupdate', segarkanWaktu);
      v.addEventListener('loadedmetadata', segarkanWaktu);
      $seek.on('input', function () {
        $seek.data('menggeser', true);
        if (durasi() > 0) { v.currentTime = this.value / 1000 * durasi(); }
        segarkanWaktu();
      }).on('change', function () { $seek.data('menggeser', false); });
      function aturLaju(arah) {
        var baru = Math.round((v.playbackRate + arah * LAJU_LANGKAH) * 100) / 100;
        v.playbackRate = Math.max(LAJU_MIN, Math.min(LAJU_MAKS, baru));
        $pm.find('.vp-laju').text(String(v.playbackRate).replace('.', ',') + 'x');
        $pm.find('.vp-laju-kecil').prop('disabled', v.playbackRate <= LAJU_MIN);
        $pm.find('.vp-laju-besar').prop('disabled', v.playbackRate >= LAJU_MAKS);
      }
      $pm.find('.vp-laju-kecil').on('click', function () { aturLaju(-1); });
      $pm.find('.vp-laju-besar').on('click', function () { aturLaju(1); });
      aturLaju(0);
      $pm.find('.vp-zoom-kecil').on('click', function () { zoomKe(langkah(-1)); });
      $pm.find('.vp-zoom-besar').on('click', function () { zoomKe(langkah(1)); });
      $pm.find('.vp-zoom-reset').on('click', function () { zoomKe(1); });
      $pm.find('.vp-layar').on('click', function () {
        if (document.fullscreenElement) { document.exitFullscreen(); } else if ($pm[0].requestFullscreen) { $pm[0].requestFullscreen(); }
      });
      document.addEventListener('fullscreenchange', function () { if (document.body.contains(pg)) { terapkan(); } });

      // Ctrl + roda mouse = zoom ke titik kursor (tanpa Ctrl roda tetap menggulir halaman).
      pg.addEventListener('wheel', function (e) {
        if (!e.ctrlKey) { return; }
        e.preventDefault();
        var r = pg.getBoundingClientRect();
        zoomKe(langkah(e.deltaY < 0 ? 1 : -1), e.clientX - r.left, e.clientY - r.top);
      }, { passive: false });
      $pg.on('dblclick', function (e) {
        var r = pg.getBoundingClientRect();
        if (skala > 1) { zoomKe(1); } else { zoomKe(2, e.clientX - r.left, e.clientY - r.top); }
      });
      // Seret untuk menggeser saat diperbesar; klik biasa = putar/jeda.
      $pg.on('mousedown', function (e) {
        if (e.which !== 1) { return; }
        bergeser = false;
        seretMulai = { x: e.clientX, y: e.clientY, tx: tx, ty: ty };
        e.preventDefault();
      });
      $(document).on('mousemove.vpgeser', function (e) {
        if (!seretMulai || !document.body.contains(pg)) { return; }
        var dx = e.clientX - seretMulai.x, dy = e.clientY - seretMulai.y;
        if (!bergeser && Math.abs(dx) + Math.abs(dy) < 4) { return; }
        bergeser = true;
        if (skala > 1) {
          tx = seretMulai.tx + dx; ty = seretMulai.ty + dy;
          $pg.addClass('vp-geser');
          terapkan();
        }
      }).on('mouseup.vpgeser', function () {
        if (!seretMulai) { return; }
        var klikBiasa = !bergeser;
        seretMulai = null;
        $pg.removeClass('vp-geser');
        if (klikBiasa) { putarJeda(); }
      });
      terapkan();
    }

    // Salin ke papan klip. API clipboard butuh HTTPS; akses LAN lewat http
    // memakai cadangan execCommand.
    function salinTeks(teks) {
      var cadangan = function () { return new Promise(function (ok, gagal) {
        var ta = document.createElement('textarea');
        ta.value = teks;
        ta.setAttribute('readonly', '');
        ta.style.cssText = 'position: fixed; top: 0; left: 0; opacity: 0;';
        document.body.appendChild(ta);
        ta.select();
        var berhasil = false;
        try { berhasil = document.execCommand('copy'); } catch (err) {}
        document.body.removeChild(ta);
        if (berhasil) { ok(); } else { gagal(); }
      }); };
      if (navigator.clipboard && window.isSecureContext) {
        return navigator.clipboard.writeText(teks).catch(cadangan);
      }
      return cadangan();
    }

    // Jeda yang tidak terekam setelah tiap bagian yang terputus: [{dari, ke, detik}].
    function jedaBagian(list) {
      var waktu = function (s) { return Date.parse(String(s || '').replace(' ', 'T')); };
      var asli = list.filter(function (v) { return !bukanPackingAsli(v); })
        .sort(function (a, b) { return waktu(a.mulai_at) - waktu(b.mulai_at); });
      var hasil = [];
      for (var i = 1; i < asli.length; i++) {
        var lalu = asli[i - 1];
        if (lalu.status !== 'TERPUTUS') { continue; }
        var detik = Math.round((waktu(asli[i].mulai_at) - waktu(lalu.mulai_at)) / 1000 - lalu.durasi_detik);
        if (isNaN(detik)) { continue; }
        hasil.push({ dari: lalu.bagian || i, ke: asli[i].bagian || (i + 1), detik: Math.max(0, detik) });
      }
      return hasil;
    }

    function gambarHasil(noresi, list, resi) {
      // Dua kolom: video (kiri, menempel di atas saat menggulir) dan isi resi +
      // info packing (kanan). Di layar sempit kolom bertumpuk, video tetap dulu.
      var kiri = '';
      var isi = gambarIsiResi(noresi, resi);
      var ringkasan = isi.ringkasan;

      // Rekaman ulang (-F) tidak ikut hitungan bagian: hanya rekaman packing asli.
      var jumlahAsli = list.filter(function (v) { return !bukanPackingAsli(v); }).length;

      // Lebih dari satu bagian berarti rekamannya sempat terputus di tengah
      // packing -- biasanya tab packer mati. Bagiannya harus ditonton berurutan.
      if (jumlahAsli > 1) {
        ringkasan +=
          '<p class="text-warning"><strong>Terbagi ' + jumlahAsli + ' bagian</strong> ' +
            '<a href="#" class="vp-info-bagian text-muted" title="Penjelasan"><i class="fa fa-info-circle"></i></a></p>' +
          '<div class="well well-sm vp-info-bagian-isi" style="display: none;">' +
            'Rekaman sempat terputus di tengah packing (biasanya tab packer mati). Tonton berurutan ' +
            'dari Bagian 1; ada jeda beberapa detik antar bagian, yaitu saat rekamannya mati.' +
          '</div>';
        jedaBagian(list).forEach(function (j) {
          var lama = j.detik < 120 ? j.detik + ' detik' : Math.round(j.detik / 60) + ' menit';
          ringkasan += '<p class="text-warning">Bagian ' + escapeHtml(j.dari) + ' terputus, jeda &plusmn;' + lama +
            ' tidak terekam, dilanjutkan Bagian ' + escapeHtml(j.ke) + '.</p>';
        });
      }

      list.forEach(function (v, i) {
        // Info packing menempel tepat di bawah video bagiannya.
        kiri += gambarVideo(v, i, jumlahAsli) + gambarInfoPacking(v, i, jumlahAsli);
      });
      // Info picking tepat di bawah Info packing (sekali per resi, setelah rekaman terakhir).
      kiri += isi.picker || '';

      $('#vp-hasil').html(
        '<div class="vp-layout">' +
          '<div style="grid-area: ring;">' + ringkasan + '</div>' +
          '<div style="grid-area: kiri;"' + (list.length === 1 ? ' class="vp-menempel"' : '') + '>' + kiri + '</div>' +
          '<div style="grid-area: sku;">' + isi.sku + '</div>' +
        '</div>'
      );

      // Foto produk: URL asli dulu, salinan lokal bila gagal dimuat.
      $('#vp-hasil img.vp-foto').each(function () {
        var img = this;
        img.addEventListener('error', function () {
          var lokal = img.getAttribute('data-foto-lokal');
          if (lokal && img.src.indexOf(lokal) === -1) { img.src = lokal; }
        });
      });

      $('#vp-hasil video').each(function (i) {
        var el = this;
        var galat = $(el).closest('.panel-body').find('.vp-galat');
        pasangPemutar($(el).closest('.vp-pemutar'), el, list[i].durasi_detik);
        el.addEventListener('error', function () {
          galat.text('Video gagal dimuat. Coba cari ulang, atau pakai tombol Unduh WebM.').show();
        });
        // Scan + Enter adalah interaksi pengguna, jadi autoplay diizinkan browser.
        if (i === 0 && list[0].status !== 'MEREKAM') {
          var p = el.play();
          if (p && p.catch) { p.catch(function () {}); }
        }
      });
    }

    // Nomor resi tidak pernah memuat spasi: buang semua whitespace (spasi, tab,
    // CR/LF sisa scanner, NBSP, zero-width) bukan hanya di ujung.
    function bersihkanResi(teks) {
      return String(teks == null ? '' : teks).replace(/[\s ​-‍﻿]+/g, '');
    }

    var pencarianTertunda = null;
    // Setelah pencarian, isi kolom dianggap "bekas": karakter berikutnya (scan
    // atau ketik) menghapusnya dulu, jadi resi baru tidak ditempel di belakang lama.
    var siapGanti = false;

    function cari(noresiLangsung) {
      if (pencarianTertunda) { clearTimeout(pencarianTertunda); pencarianTertunda = null; }

      var noresi = bersihkanResi(typeof noresiLangsung === 'string' ? noresiLangsung : $('#vp-noresi').val());

      if (noresi === '') {
        $('#vp-noresi').val('');
        return;
      }
      $('#vp-noresi').val(noresi);
      siapGanti = true;

      // Scan beruntun: hasil pencarian lama tidak boleh menimpa yang baru.
      if (xhrCari) { xhrCari.abort(); }

      var ikon = $('#vp-status-cari i').attr('class', 'fa fa-spinner fa-spin');
      pesan('info', 'Mencari video untuk resi ' + noresi + '...');

      xhrCari = $.ajax({
        url: urlCari,
        method: 'POST',
        data: { noresi: noresi },
        dataType: 'json',
        success: function (res) {
          if (res && res.status === 401) {
            pesan('danger', 'Sesi login habis. Muat ulang halaman lalu login kembali.');
            return;
          }
          if (!res || res.code !== 200) {
            pesan('warning', res && res.message ? res.message : 'Video tidak ditemukan.');
            noresiAktif = '';
            return;
          }
          noresiAktif = noresi;
          simpanRiwayat(noresi);
          gambarHasil(noresi, res.data, res.resi);
        },
        error: function (xhr, status) {
          if (status === 'abort') return;
          pesan('danger', 'Gagal menghubungi server. Periksa koneksi lalu cari lagi.');
        },
        complete: function () {
          xhrCari = null;
          ikon.attr('class', 'fa fa-search');
        }
      });

      $('#vp-noresi').focus().select();
    }


    // ---- Pop up gambar SKU -------------------------------------------------
    // Tanpa library (aturan proyek: tidak ada CDN). Versi besar dicoba dulu
    // (nama berkas tanpa "_thumb"), lalu gambar yang sama dengan thumbnail,
    // lalu salinan lokal -- yang pertama berhasil dimuat yang dipakai.
    function tutupFoto() {
      $('#vp-foto-popup').remove();
      $(document).off('keydown.vpfoto');
    }

    function bukaFoto(a) {
      var asli  = String(a.data('foto') || '');
      var lokal = String(a.data('lokal') || '');
      var besar = asli.replace(/_thumb(\.[A-Za-z0-9]+)(\?.*)?$/, '$1$2');
      var urutan = [];
      [besar, asli, lokal].forEach(function (u) { if (u && urutan.indexOf(u) === -1) { urutan.push(u); } });

      tutupFoto();
      var sub = String(a.data('sub') || '');
      var $p = $(
        '<div id="vp-foto-popup" role="dialog" aria-modal="true">' +
          '<button type="button" class="vp-foto-tutup" title="Tutup (Esc)"><i class="fa fa-times"></i></button>' +
          '<div class="vp-foto-isi">' +
            '<div class="vp-foto-muat"><i class="fa fa-spinner fa-spin"></i></div>' +
            '<img alt="" style="display: none;">' +
            '<div class="vp-foto-judul"><strong></strong><span></span></div>' +
          '</div>' +
        '</div>'
      );
      $p.find('.vp-foto-judul strong').text(String(a.data('judul') || ''));
      $p.find('.vp-foto-judul span').text(sub);
      $('body').append($p);

      var img = $p.find('img')[0];
      var i = 0;
      function coba() {
        if (i >= urutan.length) {
          $p.find('.vp-foto-muat').text('Gambar tidak bisa dimuat.');
          return;
        }
        img.src = urutan[i++];
      }
      img.onload  = function () { $p.find('.vp-foto-muat').hide(); $(img).show(); };
      img.onerror = coba;
      coba();

      $p.on('click', function (e) {
        if (e.target === this || $(e.target).closest('.vp-foto-tutup').length) { tutupFoto(); }
      });
      $(document).on('keydown.vpfoto', function (e) {
        if (e.which === 27) { e.preventDefault(); tutupFoto(); }
      });
    }

    $('#vp-hasil').on('click', '.vp-salin', function (e) {
      e.preventDefault();
      var $b = $(this), asli = $b.html();
      salinTeks($b.attr('data-salin')).then(function () {
        $b.addClass('vp-sudah').html('<i class="fa fa-check"></i>');
      }, function () {
        $b.html('<i class="fa fa-times"></i>');
      }).then(function () {
        setTimeout(function () { $b.removeClass('vp-sudah').html(asli); }, 1500);
      });
    });

    $('#vp-hasil').on('click', '.vp-foto-wrap', function (e) {
      e.preventDefault();
      bukaFoto($(this));
    });

    $('#vp-info-tombol').on('click', function (e) {
      e.preventDefault();
      $('#vp-info').slideToggle(120);
    });

    $('#vp-hasil').on('click', '.vp-info-bagian', function (e) {
      e.preventDefault();
      $('#vp-hasil .vp-info-bagian-isi').slideToggle(120);
    });

    $('#vp-riwayat').on('click', '.vp-riwayat-item', function (e) {
      e.preventDefault();
      cari(String($(this).data('resi')));
    });

    $('#vp-riwayat').on('click', '#vp-riwayat-hapus', function (e) {
      e.preventDefault();
      try { localStorage.removeItem(KUNCI_RIWAYAT); } catch (err) {}
      gambarRiwayat();
    });

    // Scanner mengetik cepat lalu (biasanya) Enter. Karakter pertama setelah
    // pencarian menghapus isi lama dulu, jadi resi tidak pernah menumpuk.
    $('#vp-noresi').on('keydown', function (e) {
      if (e.which === 13) {
        e.preventDefault();
        cari();
      } else if (e.which === 27) {
        $(this).val('');
        siapGanti = false;
      } else if (siapGanti && e.key && e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        $(this).val('');
        siapGanti = false;
      }
    });

    // Tempel: gantikan seluruh isi (bukan menyisipkan di tengah), bersihkan, cari.
    $('#vp-noresi').on('paste', function (e) {
      var asli = e.originalEvent || e;
      var teks = asli.clipboardData ? asli.clipboardData.getData('text') : (window.clipboardData ? window.clipboardData.getData('Text') : '');
      e.preventDefault();
      cari(teks);
    });

    // Scanner tanpa suffix Enter, atau isian lain: cari otomatis begitu input
    // berhenti sebentar. Batas panjang mencegah mencari di tengah ketikan manual.
    $('#vp-noresi').on('input', function () {
      if (pencarianTertunda) { clearTimeout(pencarianTertunda); }
      var bersih = bersihkanResi($(this).val());
      if (bersih.length < 8) { return; }
      pencarianTertunda = setTimeout(function () { cari(); }, 350);
    });

    // Klik / fokus ke kolom memilih seluruh isi: ketikan berikutnya menggantikannya.
    $('#vp-noresi').on('focus click', function () { this.select(); });

    // Kursor harus selalu siap di kolom resi. Fokus dicoba beberapa kali saat
    // halaman baru dimuat (menu SPA kadang merebut fokus sesudah isinya terpasang),
    // tapi tidak mencuri fokus kalau user sudah mengetik di kolom isian lain.
    function fokusKolom() {
      var el = document.getElementById('vp-noresi');
      if (!el || document.activeElement === el) { return; }
      var a = document.activeElement;
      if (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)) { return; }
      el.focus();
    }
    [0, 100, 300, 700, 1500].forEach(function (t) { setTimeout(fokusKolom, t); });

    // Scanner mengetik ke elemen yang sedang fokus. Setelah CS mengklik video atau
    // tombol, fokus lepas dari kolom dan scan berikutnya hilang -- jadi ketikan
    // huruf/angka di luar kolom isian diarahkan kembali ke kolom (dan menggantikan
    // resi lama). Spasi dan tombol panah tidak diambil: dipakai kontrol video.
    $(document).off('keydown.vp').on('keydown.vp', function (e) {
      var el = document.getElementById('vp-noresi');
      if (!el) { $(document).off('keydown.vp'); return; }
      if (e.ctrlKey || e.metaKey || e.altKey || !e.key || e.key.length !== 1 || !/[A-Za-z0-9]/.test(e.key)) { return; }
      var a = document.activeElement;
      if (a === el || (a && (/^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) || a.isContentEditable))) { return; }
      if (siapGanti) { el.value = ''; siapGanti = false; }
      el.focus();
    });

    // Daftar Buka Kunci Rekam retur (K12): hanya baca, untuk audit siapa membuka kunci rekam resi mana dan kenapa.
    $('#vp-kunci-tombol').on('click', function (e) {
      e.preventDefault();
      var $isi = $('#vp-kunci-isi');
      if ($isi.is(':visible')) { $isi.slideUp(120); return; }
      $isi.html('<span class="text-muted">Memuat&hellip;</span>').slideDown(120);
      $.getJSON(<?= json_encode(base_url('cs/get-kunci-rekam-retur')) ?>).done(function (res) {
        var d = (res && res.data) || [];
        if (!d.length) { $isi.html('<span class="text-muted">Belum ada kunci rekam yang pernah dibuka.</span>'); return; }
        var h = '<div class="table-responsive"><table class="table table-condensed table-striped" style="margin:0;"><thead><tr>' +
          '<th>Waktu</th><th>Resi</th><th>Dibuka oleh</th><th>Alasan</th><th>Status</th></tr></thead><tbody>';
        d.forEach(function (k) {
          h += '<tr><td>' + escapeHtml(k.waktu) + '</td><td>' + escapeHtml(k.noresi) + '</td><td>' + escapeHtml(k.petugas) +
            '</td><td>' + escapeHtml(k.alasan) + '</td><td>' +
            (k.terpakai ? '<span class="label label-default">sudah dipakai</span>' : '<span class="label label-warning">belum dipakai</span>') +
            '</td></tr>';
        });
        $isi.html(h + '</tbody></table></div><small class="text-muted">200 terbaru.</small>');
      }).fail(function () { $isi.html('<span class="text-danger">Gagal memuat daftar.</span>'); });
    });

    gambarRiwayat();
    fokusKolom();
  })();
</script>
