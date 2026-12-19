<?php
// TIM RESI > Input SPX Instant. Aturan dan alur penggantian resi: docs/SPX_INSTANT.md
if (!empty($akses_ditolak)): ?>
<div class="alert alert-danger" style="margin:20px">Anda tidak punya akses ke menu Input SPX Instant.</div>
<?php return; endif; ?>
<style>
  .sx { --primary: #4f46e5; --primary-light: rgba(79,70,229,.1); --slate: #f8fafc; --line: #e2e8f0; --txt: #334155; --muted: #64748b;
        font-family: 'Inter', 'Segoe UI', sans-serif; color: #1e293b; }
  .sx-card { background: #fff; border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0,0,0,.05); margin-bottom: 18px; }
  .sx-card-h { display: flex; justify-content: space-between; align-items: center; padding: 14px 20px; border-bottom: 1px solid var(--line); }
  .sx-card-h h2 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; }
  .sx-card-b { padding: 18px 20px; }
  .sx-scan { width: 100%; height: 56px; padding: 0 16px; font-size: 22px; font-weight: 600; border: 2px solid var(--primary); border-radius: 10px; color: #0f172a; background: #fff; box-sizing: border-box; }
  .sx-scan:focus { outline: none; box-shadow: 0 0 0 4px var(--primary-light); }
  .sx-hint { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 4px 20px; font-size: 12.5px; color: var(--muted); }
  .sx-hint i { width: 14px; text-align: center; color: var(--primary); margin-right: 6px; }
  .sx-res { display: flex; align-items: center; gap: 14px; margin-top: 14px; padding: 14px 16px; border-radius: 10px; border: 1px solid var(--line); background: var(--slate); min-height: 64px; }
  .sx-dot { flex: none; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 700; color: #fff; background: #94a3b8; }
  .sx-tt { font-size: 13px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .sx-rn { font-size: 18px; font-weight: 700; color: #0f172a; word-break: break-all; }
  .sx-msg { font-size: 13px; color: var(--txt); margin-top: 1px; }
  .sx-res.ok  { background: #ecfdf5; border-color: #6ee7b7; } .sx-res.ok .sx-dot { background: #10b981; } .sx-res.ok .sx-tt { color: #047857; }
  .sx-res.dbl { background: #fffbeb; border-color: #fcd34d; } .sx-res.dbl .sx-dot { background: #f59e0b; } .sx-res.dbl .sx-tt { color: #b45309; }
  .sx-res.err { background: #fef2f2; border-color: #fca5a5; } .sx-res.err .sx-dot { background: #ef4444; } .sx-res.err .sx-tt { color: #b91c1c; }
  .sx-res.wait .sx-dot { background: #6366f1; }
  .sx-wrap { overflow-x: auto; }
  .sx-table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
  .sx-table th { text-align: left; padding: 8px 10px; border-bottom: 2px solid var(--line); color: var(--muted); font-size: 12px; text-transform: uppercase; letter-spacing: .04em; white-space: nowrap; }
  .sx-table td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
  .sx-tag { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #fef3c7; color: #92400e; }
  .sx-tag.asli { background: #d1fae5; color: #065f46; }
  .sx-cp { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; margin-left: 6px; padding: 0; vertical-align: middle; border: 1px solid var(--line); border-radius: 6px; background: #fff; color: var(--muted); font-size: 13px; cursor: pointer; }
  .sx-cp:hover { color: var(--primary); border-color: var(--primary); background: var(--primary-light); }
  .sx-cp.sudah { color: #047857; border-color: #6ee7b7; background: #ecfdf5; }
  .sx-salin { margin-top: 8px; display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 13px; color: var(--txt); }
  .sx-salin:empty { display: none; }
  .sx-salin span { display: inline-flex; align-items: center; }
  .sx-salin b { color: var(--muted); font-weight: 600; margin-right: 4px; }
  .sx-btn { height: 34px; padding: 0 14px; border: 1px solid var(--line); border-radius: 8px; background: #fff; color: #334155; font-weight: 600; font-size: 13px; cursor: pointer; }
</style>

<div class="sx" id="sx-root">
  <div class="sx-card">
    <div class="sx-card-h"><h2><i class="fa fa-bolt"></i> Input SPX Instant</h2></div>
    <div class="sx-card-b">
      <input type="text" class="sx-scan" id="sx-scan" placeholder="Scan no pesanan SPX Instant di sini…" autocomplete="off" spellcheck="false" autofocus>
      <ul class="sx-hint">
        <li><i class="fa fa-cloud-download"></i>Data pesanan diambil langsung dari Jubelio (1–3 detik).</li>
        <li><i class="fa fa-tag"></i>Resi sementara <b>INSTANT-TANGGALJAM</b> dibuat otomatis; diganti resi asli oleh upload otomatis.</li>
        <li><i class="fa fa-lock"></i>Kursor terkunci di kolom scan.</li>
      </ul>
      <div class="sx-res" id="sx-res" aria-live="polite">
        <div class="sx-dot" id="sx-dot">·</div>
        <div>
          <div class="sx-tt" id="sx-tt">Siap scan</div>
          <div class="sx-rn" id="sx-rn">Scan no pesanan SPX Instant</div>
          <div class="sx-msg" id="sx-msg"></div>
          <div class="sx-salin" id="sx-salin"></div>
        </div>
      </div>
    </div>
  </div>

  <div class="sx-card">
    <div class="sx-card-h"><h2>Input Terbaru</h2><button type="button" class="sx-btn" id="sx-muat"><i class="fa fa-refresh"></i> Muat ulang</button></div>
    <div class="sx-card-b">
      <div class="sx-wrap">
        <table class="sx-table">
          <thead><tr><th>No Pesanan</th><th>Resi</th><th>SKU</th><th>Status di iresis</th><th>Diinput oleh</th><th>Waktu input</th></tr></thead>
          <tbody id="sx-body"><tr><td colspan="6" style="color:#64748b">Memuat…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<script type="text/javascript">
(function () {
    var URL_SCAN = '<?= base_url('spx-instant/scan') ?>';
    var URL_DATA = '<?= base_url('spx-instant/get-data') ?>';
    var SUARA = {ok: 'audio-alexis', dobel: 'audio-sudah-scan', gagal: 'audio-wrong', ditolak: 'audio-wrong'};
    var JUDUL = {ok: 'Berhasil masuk', dobel: 'Sudah ada di iresis', gagal: 'Gagal', ditolak: 'Tidak ada akses'};
    var NS = '.spxinstant';
    $(document).off(NS);

    var $scan = $('#sx-scan');
    var antrian = [], sibuk = false;

    function hidup() { return document.getElementById('sx-scan') !== null; }   // false setelah pindah menu (SPA)
    function suara(id) {
        if (typeof suaraScan === 'function') { suaraScan(id); return; }
        var el = document.getElementById(id);
        if (el) { try { el.currentTime = 0; } catch (e) {} el.play(); }
    }
    function esc(t) { return $('<div>').text(t == null ? '' : String(t)).html(); }
    function fokus() { if (hidup()) { $scan.focus(); } }

    // ---------------------------------------------------------------- salin ke clipboard
    // navigator.clipboard hanya jalan di localhost/HTTPS dan bisa ditolak kebijakan browser; kalau gagal atau tidak ada,
    // dipakai cara cadangan (textarea + execCommand) yang jalan juga lewat http://IP-LAN.
    function salinCadangan(teks) {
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
            return navigator.clipboard.writeText(teks).catch(function () { return salinCadangan(teks); });
        }
        return salinCadangan(teks);
    }
    function tombolSalin(teks, judul) {
        if (!teks) { return ''; }
        return '<button type="button" class="sx-cp" data-salin="' + esc(teks).replace(/"/g, '&quot;') + '" title="Salin ' + esc(judul) + '"><i class="fa fa-clipboard"></i></button>';
    }

    function banner(kelas, dot, judul, rn, pesan) {
        $('#sx-res').attr('class', 'sx-res ' + kelas);
        $('#sx-dot').text(dot); $('#sx-tt').text(judul); $('#sx-rn').text(rn); $('#sx-msg').text(pesan || '');
    }

    function muatUlang() {
        $.ajax({url: URL_DATA, type: 'post', dataType: 'json', cache: false, timeout: 15000, success: function (res) {
            if (!hidup()) { return; }
            var b = (res && res.data && res.data.baris) ? res.data.baris : [];
            if (!b.length) { $('#sx-body').html('<tr><td colspan="6" style="color:#64748b">Belum ada input.</td></tr>'); return; }
            var h = '';
            $.each(b, function (_, r) {
                var resi = r.noresi_asli
                    ? '<span class="sx-tag asli">ASLI</span> ' + esc(r.noresi_asli) + '<br><small style="color:#64748b">dulu ' + esc(r.noresi_instant) + '</small>'
                    : '<span class="sx-tag">SEMENTARA</span> ' + esc(r.noresi_instant);
                var resiPakai = r.noresi_asli || r.noresi_instant;
                h += '<tr><td>' + esc(r.no_pesanan) + tombolSalin(r.no_pesanan, 'no pesanan') + '</td><td>' + resi + tombolSalin(resiPakai, 'no resi') + '</td><td>' + esc(r.sku) + tombolSalin(r.sku, 'SKU') + '</td><td>' + esc(r.status_pesanan) +
                     '</td><td>' + esc(r.dibuat_nama) + '</td><td>' + esc(r.dibuat_at) + '</td></tr>';
            });
            $('#sx-body').html(h);
        }});
    }

    function selesai(item, d) {
        if (!hidup()) { return; }
        var kode = d.kode || 'gagal';
        var kelas = kode === 'ok' ? 'ok' : (kode === 'dobel' ? 'dbl' : 'err');
        var pesan = d.message || '';
        banner(kelas, kode === 'ok' ? '✓' : (kode === 'dobel' ? '!' : '✕'), JUDUL[kode] || 'Gagal', d.no_pesanan || item, pesan);
        var h = '';
        if (d.no_pesanan) { h += '<span><b>No pesanan</b> ' + esc(d.no_pesanan) + tombolSalin(d.no_pesanan, 'no pesanan') + '</span>'; }
        if (d.noresi) { h += '<span><b>No resi</b> ' + esc(d.noresi) + tombolSalin(d.noresi, 'no resi') + '</span>'; }
        if (d.sku && d.sku.length) {
            var ts = $.map(d.sku, function (s) { return s[0] + ' x' + s[1]; }).join(', ');
            h += '<span><b>SKU</b> ' + esc(ts) + tombolSalin(ts, 'SKU') + '</span>';
        }
        $('#sx-salin').html(h);
        suara(SUARA[kode] || 'audio-wrong');
    }

    function proses() {
        if (sibuk || !antrian.length) { return; }
        sibuk = true;
        var item = antrian.shift();
        banner('wait', '…', 'Mengambil dari Jubelio', item, '');
        $('#sx-salin').empty();
        $.ajax({
            url: URL_SCAN, type: 'post', dataType: 'json', cache: false, timeout: 45000, data: {no_pesanan: item},
            success: function (res) {
                var d = (res && res.data) ? res.data : {};
                if (!d.kode) { d = {kode: 'gagal', message: (res && res.message) || 'Respons server tidak dikenal.'}; }
                if (!d.message) { d.message = (res && res.message) || ''; }
                selesai(item, d);
            },
            error: function (xhr, status) {
                selesai(item, {kode: 'gagal', message: status === 'timeout'
                    ? 'Server tidak merespons. Cek dulu di daftar bawah apakah pesanan sudah masuk sebelum scan ulang.'
                    : 'Terjadi kesalahan jaringan/server. Scan ulang no pesanan ini.'});
            },
            complete: function () {
                sibuk = false;
                if (antrian.length) { proses(); } else { muatUlang(); fokus(); }
            }
        });
    }

    $scan.on('keydown' + NS, function (e) {
        if (e.which !== 13) { return; }
        e.preventDefault();
        var v = $.trim($scan.val());
        $scan.val('');
        if (v) { antrian.push(v); proses(); }
    });
    $(document).on('click' + NS, '.sx-cp', function () {
        var $t = $(this), teks = $t.attr('data-salin');
        salinTeks(teks).then(function () {
            $t.addClass('sudah').find('i').attr('class', 'fa fa-check');
            if (typeof noty === 'function') { noty({text: 'Tersalin: ' + teks, layout: 'topRight', type: 'success', timeout: 1500}); }
            setTimeout(function () { $t.removeClass('sudah').find('i').attr('class', 'fa fa-clipboard'); }, 1500);
        }, function () {
            if (typeof noty === 'function') { noty({text: 'Gagal menyalin; blok teksnya lalu tekan Ctrl+C.', layout: 'topRight', type: 'error', timeout: 3000}); }
        }).then(fokus, fokus);   // kursor kembali ke kolom scan
    });
    $('#sx-muat').on('click' + NS, function () { muatUlang(); fokus(); });
    $(document).on('click' + NS, function (e) {
        if (hidup() && !$(e.target).closest('input, button, a, textarea, select').length) { fokus(); }
    });
    muatUlang();
    fokus();
})();
</script>
