<?php
// Scan Retur (Webcam) -- salinan mandiri views/retur/scan_retur.php (jangan disatukan, lihat
// docs/SCAN_RETUR_WEBCAM.md). Tahap 1 (docs/RANCANGAN_SCAN_RETUR_WEBCAM.md): panel kamera
// dari assets/js/packer_video.js hanya DINYALAKAN dan dipantau statusnya; belum ada rekaman.
// Tahap 2+3: di tab Buka Retur, scan 1 memulai rekaman, scan 2 (resi sama) menghentikannya, scan 3+ hanya memuat
// resi tanpa merekam; keputusan dibuat server (Scan_retur_webcam::scan_buka), lihat docs/RANCANGAN_SCAN_RETUR_WEBCAM.md.
?>
<?php if (!empty($akses_ditolak)) : ?>
  <div class="row">
    <div class="col-md-12">
      <div class="panel panel-danger">
        <div class="panel-heading"><h3 class="panel-title"><strong>Akses Ditolak</strong></h3></div>
        <div class="panel-body">
          <p>Menu <strong>Scan Retur (Webcam)</strong> hanya bisa dibuka oleh role tertentu.</p>
          <p>Silakan pakai menu <strong>Scan Retur</strong> yang biasa.</p>
        </div>
      </div>
    </div>
  </div>
<?php return; ?>
<?php endif; ?>
<div class="row" id="scan-retur-webcam-root">
  <div class="col-md-12">

    <div id="retur-webcam-kamera" class="alert alert-info" style="padding:6px 12px;margin-bottom:10px;">
      <i class="fa fa-video-camera"></i> Kamera: <strong id="retur-webcam-kamera-status">memeriksa&hellip;</strong>
      <span class="text-muted" style="margin-left:8px;">Buka Retur direkam: scan resi sekali untuk mulai, scan lagi untuk selesai. Terima Retur tidak direkam.</span>
    </div>

    <div class="panel panel-default tabs">
      <ul class="nav nav-tabs nav-justified">
        <li class="<?= (!isset($active_tab) || $active_tab == 'terima-retur') ? 'active' : '' ?>"><a href="#tab-terima-retur" data-toggle="tab">Terima Retur</a></li>
        <li class="<?= (isset($active_tab) && $active_tab == 'buka-retur') ? 'active' : '' ?>"><a href="#tab-buka-retur" data-toggle="tab">Buka Retur</a></li>
        <?php if (!empty($is_komplain) && empty($is_update)): ?>
        <li><a href="#tab-buka-otomatis" data-toggle="tab">Buka Retur Otomatis</a></li>
        <?php endif; ?>
      </ul>
      <div class="panel-body tab-content">
          <!-- ==================== TAB 1: TERIMA RETUR ==================== -->
          <div class="tab-pane fade <?= (!isset($active_tab) || $active_tab == 'terima-retur') ? 'in active' : '' ?>" id="tab-terima-retur">
            <div class="row">
              <div class="col-md-6 center-block float-none">
                <form action="<?= base_url('scan-retur-webcam/save-retur') ?>" class="form-horizontal nojs" id="form_scan_terima_retur" autocomplete="off">
                  <div class="panel panel-default">
                    <div class="panel-body">

                      <div class="form-group">
                        <label class="col-md-4 col-xs-12 control-label">Total scan resi Anda hari ini</label>
                        <div class="col-md-8 col-xs-12">
                          <input type="text" id="total_scan_terima" value="<?= isset($total_scan_terima) ? $total_scan_terima : 0 ?>" class="form-control" disabled />
                        </div>
                      </div>

                      <div class="form-group">
                        <label class="col-md-4 col-xs-12 control-label">Status</label>
                        <div class="col-md-8 col-xs-12">
                          <input type="text" class="form-control" value="Terima Retur" readonly />
                        </div>
                      </div>

                      <div class="form-group">
                        <label class="col-md-4 col-xs-12 control-label">Resi</label>
                        <div class="col-md-8 col-xs-12">
                          <input type="text" name="hasil_scan" id="noresi_terima" class="form-control" />
                        </div>
                      </div>

                      <div class="tile tile-default" id="div_container_latest_receipt_terima">
                        <span id="span_latest_receipt_terima">-</span>
                        <p><small id="p_latest_receipt_message_terima">Nomor resi terakhir yang sudah di-scan</small></p>
                      </div>

                    </div>

                    <div class="panel-footer">
                      <button type="submit" class="btn btn-info">Submit</button>
                      <button type="reset" class="btn btn-primary pull-right">Reset</button>
                    </div>
                  </div>
                </form>
              </div>
            </div>
          </div>

          <!-- ==================== TAB 2: BUKA RETUR ==================== -->
          <div class="tab-pane fade <?= (isset($active_tab) && $active_tab == 'buka-retur') ? 'in active' : '' ?>" id="tab-buka-retur">
            <div class="row">
              <div class="col-md-12">
                <form action="" method="post" class="form-horizontal nojs" autocomplete="off" id="form-scan-buka-retur">
                  <div class="form-group">
                    <div class="col-md-12">
                      <div class="input-group">
                        <input type="text" class="form-control" name="noresi_buka" id="noresi_buka" placeholder="Nomor resi" value="<?= isset($noresi_buka) ? $noresi_buka : '' ?>" />
                        <span class="input-group-btn" id="button-group">
                          <button class="btn btn-default" type="submit">
                            <i class="fa fa-search"></i> Cari
                          </button>
                        </span>
                      </div>
                    </div>
                  </div>
                </form>

                <div id="bar-rekam-retur" style="display:none;background:#d9534f;color:#fff;padding:8px 14px;border-radius:3px;margin-bottom:10px;font-size:15px;">
                  <i class="fa fa-circle"></i> <strong>MEREKAM</strong> resi <strong id="bar-rekam-noresi"></strong>
                  &mdash; <span id="bar-rekam-durasi">00:00</span>
                  <span id="bar-rekam-hint" style="margin-left:8px;"></span>
                  <button type="button" class="btn btn-default btn-sm pull-right" id="btn-selesai-rekam" style="margin-top:-3px;">Selesai Rekam</button>
                  <div style="font-size:12px;opacity:.9;">Buka dan periksa paket, lalu scan resi yang sama sekali lagi untuk menghentikan rekaman.</div>
                </div>
                <div id="banner-rekam-retur" class="alert alert-info" style="display:none;padding:8px 14px;margin-bottom:10px;"></div>

                <?php if (isset($error_message_buka)): ?>
                <div class="alert alert-danger" role="alert">
                  <strong>Error!</strong> <?= $error_message_buka ?>
                </div>
                <?php endif; ?>

                <style>
                  #result-info-buka .info-resi { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 24px; padding:10px 16px; margin:0 0 12px; background:#f5f7fa; border:1px solid #e1e5eb; border-radius:4px; }
                  #result-info-buka .info-resi .label-resi { color:#6b7480; font-weight:600; margin-right:6px; }
                  #result-info-buka .info-resi .nilai-resi { color:#000; font-weight:700; font-size:16px; word-break:break-all; }
                  .datatable-buka-retur { table-layout:fixed; margin-bottom:0; min-width:900px; }
                  .datatable-buka-retur th { text-align:center; vertical-align:middle !important; white-space:nowrap; background:#f5f7fa; }
                  .datatable-buka-retur td { text-align:center; vertical-align:middle !important; word-wrap:break-word; }
                  .datatable-buka-retur td.kolom-nama { text-align:left; }
                  .datatable-buka-retur td.kolom-rak { text-align:left; }
                  .datatable-buka-retur .foto-preview { width:72px; height:72px; object-fit:contain; background:#fff; }
                  .datatable-buka-retur .rak-satu { display:inline-block; min-width:70px; padding:3px 10px; font-weight:700; background:#eef2f7; border-radius:3px; text-align:center; }
                  .rak-bundle { display:table; width:100%; border-collapse:collapse; }
                  .rak-bundle .rak-baris { display:table-row; }
                  .rak-bundle .rak-baris > span { display:table-cell; padding:3px 6px; border-bottom:1px dotted #d5dae1; vertical-align:middle; }
                  .rak-bundle .rak-baris:last-child > span { border-bottom:0; }
                  .rak-bundle .rak-sku { overflow-wrap:anywhere; min-width:90px; }
                  .rak-bundle .rak-qty { white-space:nowrap; text-align:center; width:48px; }
                  .rak-bundle .rak-qty b { display:inline-block; min-width:34px; padding:1px 6px; color:#000; font-weight:700; background:#e3e8ef; border-radius:10px; }
                  .rak-bundle .rak-nomor { white-space:nowrap; text-align:right; font-weight:700; }
                  .rak-bundle-judul { font-size:11px; text-transform:uppercase; letter-spacing:.4px; color:#6b7480; margin-bottom:2px; }
                  .datatable-buka-retur .badge-qty { display:inline-block; min-width:32px; padding:3px 10px; font-weight:700; font-size:14px; background:#eef2f7; border-radius:12px; }
                </style>
                <div class="col-md-12" id="result-info-buka" style="display: <?= isset($noresi_buka) ? 'block' : 'none' ?>;">
                  <div class="info-resi">
                    <div><span class="label-resi">No Resi:</span><span class="nilai-resi" id="display_noresi_buka"><?= isset($noresi_buka) ? $noresi_buka : '' ?></span></div>
                    <div><span class="label-resi">Total scan resi Anda hari ini:</span><span class="nilai-resi" id="total_scan_buka"><?= isset($total_scan_buka) ? $total_scan_buka : 0 ?></span></div>
                  </div>
                </div>
                <div class="panel-body" id="table-buka-retur-container" style="display: <?= isset($noresi_buka) ? 'block' : 'none' ?>;">
                  <div style="margin-bottom: 12px;">
                    <button type="button" class="btn btn-primary" id="btn-proses-bulk-buka" disabled>
                      <i class="fa fa-check-square-o"></i> Proses Buka Retur Terpilih (<span id="bulk-select-count">0</span>)
                    </button>
                  </div>
                  <div class="table-responsive" style="border:0;">
                  <table class="table table-striped table-bordered datatable-buka-retur" style="width: 100%;">
                    <colgroup>
                      <col style="width:4%;"><col style="width:9%;"><col style="width:25%;"><col style="width:13%;"><col style="width:24%;"><col style="width:8%;"><col style="width:17%;">
                    </colgroup>
                    <thead>
                      <tr>
                        <th><input type="checkbox" id="check-all-buka" /></th>
                        <th>Foto</th>
                        <th>Nama Barang</th>
                        <th>SKU</th>
                        <th>No. Rak</th>
                        <th>Qty</th>
                        <th>Aksi</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr>
                        <td colspan="7" class="text-center">Loading...</td>
                      </tr>
                    </tbody>
                  </table>
                  </div>
                </div>

              </div>
            </div>
      </div>
    </div>
    </div>
  </div>
</div>

<!-- Popup pesan rekaman retur (scan ditolak, rekaman dihentikan, dll.) -->
<div id="popupRetur" class="custom-popup-overlay" style="display:none;z-index:2000;">
  <div class="custom-popup-box col-md-4 center-block float-none" style="background:#fff;padding:24px;border-radius:5px;margin-top:120px;text-align:center;">
    <h4 id="popupReturJudul" style="font-weight:700;margin-top:0;"></h4>
    <p id="popupReturPesan" style="font-size:15px;"></p>
    <button type="button" class="btn btn-primary" id="popupReturOk">OK</button>
  </div>
</div>

<!-- Modal buat preview foto -->
<div id="fotoModal" class="custom-popup-overlay" style="display: none;">
  <div class="modal-content-custom">
    <button type="button" id="closeModal" class="close-button">&times;</button>
    <div class="modal-header">
      <h5 class="modal-title">Preview Foto</h5>
    </div>
    <div class="modal-body" style="text-align: center;">
      <img id="previewFoto" src="" style="max-width: 100%; max-height: 70vh;">
    </div>
  </div>
</div>

<!-- modal pop up untuk proses Buka Retur per SKU -->
<div id="bukaReturModal" class="custom-popup-overlay" style="display: none; z-index: 1050;">
  <div class="custom-popup-box col-md-6 center-block float-none" style="background: white; padding: 20px; border-radius: 5px; margin-top: 100px;">
    <form action="<?= base_url('scan-retur-webcam/save-buka-retur-sku') ?>" method="post" class="form-horizontal nojs" id="form_proses_buka_retur" autocomplete="off">
      <div class="panel panel-default">
        <div class="panel-heading">
          <h3 class="panel-title">
            <strong>Proses Buka Retur SKU</strong>
          </h3>
        </div>

        <div class="panel-body">
          <div class="row" style="margin-bottom: 20px; padding: 0 15px;">
            <div class="col-md-3 text-center">
              <img id="modal_foto" src="" style="max-width: 100%; max-height: 100px; display: none; border-radius: 4px; border: 1px solid #ddd; padding: 4px;" />
              <div id="modal_no_foto" style="display:none; height:100px; line-height:100px; background:#f5f5f5; border:1px solid #ddd; border-radius:4px; color:#aaa;">No Image</div>
            </div>
            <div class="col-md-9">
              <h4 id="modal_nama_barang" style="font-weight: bold; margin-top: 0; line-height: 1.4; font-size: 16px;"></h4>
              <p style="margin-bottom: 5px; font-size: 14px;">SKU: <span id="modal_sku_text" style="font-weight:bold;color:#333;"></span></p>
              <div style="margin-bottom: 5px; font-size: 14px;">No. Rak: <div id="modal_norak_text" style="font-weight:bold;color:#333; display:inline-block; vertical-align:top; min-width:60%;"></div></div>
              <input type="hidden" id="modal_sku" name="sku" />
            </div>
          </div>
          <hr style="margin-top:0; margin-bottom: 20px;">

          <div class="form-group">
            <label class="col-md-3 col-xs-12 control-label">Quantity</label>
            <div class="col-md-8 col-xs-12">
              <div class="input-group">
                <span class="input-group-btn">
                  <button type="button" class="btn btn-default btn-qty-minus"><i class="fa fa-minus"></i></button>
                </span>
                <input type="number" id="modal_qty" name="qty" class="form-control text-center" min="1" required style="font-size: 16px; font-weight: bold;"/>
                <span class="input-group-btn">
                  <button type="button" class="btn btn-default btn-qty-plus"><i class="fa fa-plus"></i></button>
                </span>
              </div>
              <small class="text-muted">Maksimal bisa diproses: <strong id="modal_max_qty"></strong></small>
            </div>
          </div>

          <div class="form-group">
            <label class="col-md-3 col-xs-12 control-label">Status Detail</label>
            <div class="col-md-8 col-xs-12">
              <select name="status_detail" id="modal_status_detail" class="form-control" required>
                <option value="" selected disabled>Pilihan Status</option>
                <option value="REJECT">REJECT</option>
                <option value="REFUND">REFUND</option>
                <option value="PENUKARAN_BERES">PENDINGAN BERES (PB)</option>
                <option value="REQUEST_DARI_PEMBELI">REQUEST DARI PEMBELI</option>
                <option value="KURANG">KURANG KIRIM</option>
                <option value="KE_DISPLAY">KE DISPLAY</option>
                <option value="BUKAN_BARANG_KITA">BUKAN BARANG KITA</option>
                <option value="DIPAKAI_ADMIN">DIPAKAI ADMIN</option>
                <option value="BARANG_TIDAK_ADA">BARANG TIDAK ADA</option>
                <?php if (isset($is_komplain) && $is_komplain): ?>
                  <option value="BUKAN_RETUR">BUKAN RETUR</option>
                <?php endif; ?>
                <option value="ALASAN_LAINNYA">ALASAN LAINNYA</option>
              </select>
              <small id="saran_hint_modal" class="text-info" style="display:block;margin-top:4px;"></small>
            </div>
          </div>

          <div class="form-group" id="div_modal_sku_pergantian" style="display: none;">
            <label class="col-md-3 col-xs-12 control-label">SKU Pergantian</label>
            <div class="col-md-8 col-xs-12">
              <input type="text" name="sku_pergantian" id="modal_sku_pergantian" class="form-control" placeholder="SKU pergantiannya" />
            </div>
          </div>

          <div class="form-group" id="div_modal_alasan_ditolak" style="display: none;">
            <label class="col-md-3 col-xs-12 control-label" id="label_modal_alasan">Alasan Ditolak</label>
            <div class="col-md-8 col-xs-12">
              <input type="text" name="alasan_ditolak" id="modal_alasan_ditolak" class="form-control" placeholder="Ditolak karena apa?" />
            </div>
          </div>

          <div class="hidden form-group">
            <label class="col-md-3 col-xs-12 control-label">Noresi</label>
            <div class="col-md-8 col-xs-12">
              <input type="text" id="modal_noresi" name="noresi" class="form-control" />
              <input type="text" id="modal_id_printresi" name="id_printresi" class="form-control" />
            </div>
          </div>

          <div class="tile tile-default" id="div_container_latest_receipt_modal">
            <span id="span_latest_receipt_modal">-</span>
            <p><small id="p_latest_receipt_message_modal">Pesan respon akan muncul di sini</small></p>
          </div>

          <button type="submit" class="btn btn-info btn-submit-popup">Submit</button>
          <button type="button" class="btn btn-default btn-cancel-popup">Cancel</button>

        </div>
      </div>
    </form>
  </div>
</div>

<!-- modal pop up untuk proses Buka Retur Massal -->
<div id="bukaReturBulkModal" class="custom-popup-overlay" style="display: none; z-index: 1050;">
  <div class="custom-popup-box col-md-6 center-block float-none" style="background: white; padding: 20px; border-radius: 5px; margin-top: 100px;">
    <form action="<?= base_url('scan-retur-webcam/save-buka-retur-sku-bulk') ?>" method="post" class="form-horizontal nojs" id="form_proses_bulk_buka_retur" autocomplete="off">
      <div class="panel panel-default">
        <div class="panel-heading">
          <h3 class="panel-title">
            <strong>Proses Buka Retur Massal</strong>
          </h3>
        </div>

        <div class="panel-body">
          <div class="row" style="padding: 0 15px; margin-bottom: 15px;">
            <div class="col-md-12">
              <h5><strong>SKU yang dipilih:</strong></h5>
              <div id="bulk_selected_items_list" style="max-height: 150px; overflow-y: auto; background: #f8f9fa; border: 1px solid #e9ecef; border-radius: 4px; padding: 10px;">
                <!-- List will be populated dynamically -->
              </div>
            </div>
          </div>
          <hr style="margin-top:0; margin-bottom: 20px;">

          <div class="form-group">
            <label class="col-md-3 col-xs-12 control-label">Status Detail</label>
            <div class="col-md-8 col-xs-12">
              <select name="status_detail" id="bulk_status_detail" class="form-control" required>
                <option value="" selected disabled>Pilihan Status</option>
                <option value="REJECT">REJECT</option>
                <option value="REFUND">REFUND</option>
                <option value="PENUKARAN_BERES">PENDINGAN BERES (PB)</option>
                <option value="REQUEST_DARI_PEMBELI">REQUEST DARI PEMBELI</option>
                <option value="KURANG">KURANG KIRIM</option>
                <option value="KE_DISPLAY">KE DISPLAY</option>
                <option value="BUKAN_BARANG_KITA">BUKAN BARANG KITA</option>
                <option value="DIPAKAI_ADMIN">DIPAKAI ADMIN</option>
                <option value="BARANG_TIDAK_ADA">BARANG TIDAK ADA</option>
                <?php if (isset($is_komplain) && $is_komplain): ?>
                  <option value="BUKAN_RETUR">BUKAN RETUR</option>
                <?php endif; ?>
                <option value="ALASAN_LAINNYA">ALASAN LAINNYA</option>
              </select>
              <small id="saran_hint_bulk" class="text-info" style="display:block;margin-top:4px;"></small>
            </div>
          </div>

          <div class="form-group" id="div_bulk_sku_pergantian" style="display: none;">
            <label class="col-md-3 col-xs-12 control-label">SKU Pergantian</label>
            <div class="col-md-8 col-xs-12">
              <input type="text" name="sku_pergantian" id="bulk_sku_pergantian" class="form-control" placeholder="SKU pergantiannya" />
            </div>
          </div>

          <div class="form-group" id="div_bulk_alasan_ditolak" style="display: none;">
            <label class="col-md-3 col-xs-12 control-label" id="label_bulk_alasan">Alasan Ditolak</label>
            <div class="col-md-8 col-xs-12">
              <input type="text" name="alasan_ditolak" id="bulk_alasan_ditolak" class="form-control" placeholder="Ditolak karena apa?" />
            </div>
          </div>

          <div class="hidden">
            <input type="text" id="bulk_noresi" name="noresi" />
            <input type="text" id="bulk_items_input" name="items" />
          </div>

          <div class="tile tile-default" id="div_container_latest_receipt_bulk_modal">
            <span id="span_latest_receipt_bulk_modal">-</span>
            <p><small id="p_latest_receipt_message_bulk_modal">Pesan respon akan muncul di sini</small></p>
          </div>

          <button type="submit" class="btn btn-info btn-submit-popup">Submit</button>
          <button type="button" class="btn btn-default btn-cancel-bulk-popup">Cancel</button>

        </div>
      </div>
    </form>
  </div>
</div>


<script type="text/javascript">
var IS_UPDATE = <?= !empty($is_update) ? 'true' : 'false' ?>;
var IS_KOMPLAIN = <?= !empty($is_komplain) ? 'true' : 'false' ?>;
$(document).ready(function() {
    // Semua suara di halaman ini lewat sini, jangan panggil .play() langsung.
    // Dua alasan, keduanya bikin scan terasa lambat:
    //   - suaradouble.mp3 ~6,4 detik. Diputar utuh, satu resi double menahan
    //     telinga operator berdetik-detik sebelum dia nyaman scan berikutnya.
    //   - tanpa reset currentTime, play() pada elemen yang masih berbunyi
    //     tidak melakukan apa-apa, jadi scan berikutnya terdengar senyap.
    // suaraScan (main.php) menangani dua-duanya, termasuk membatalkan timer
    // potong milik pemutaran sebelumnya supaya suara tidak saling potong.
    function playAudio(id, opsi) {
        if (typeof suaraScan === 'function') {
            suaraScan(id, opsi);
            return;
        }
        var el = document.getElementById(id);   // cadangan kalau shell belum siap
        if (el) {
            try { el.currentTime = 0; } catch (err) {}
            el.play();
        }
    }

    // ==================== AUTO FOCUS ON LOAD ====================
    var activeTab = "<?= isset($active_tab) ? $active_tab : 'terima-retur' ?>";
    if(activeTab === 'terima-retur') {
        $("#noresi_terima").focus();
    } else {
        $("#noresi_buka").focus();
    }

    // ==================== REQUEST QUEUE - TERIMA RETUR ====================
    var total_scan_terima = document.getElementById('total_scan_terima');
    var requestQueueTerima = [];
    var isProcessingTerima = false;

    function processQueueTerima() {
        if (isProcessingTerima || requestQueueTerima.length === 0) {
            return;
        }

        isProcessingTerima = true;
        var request = requestQueueTerima.shift();
        
        $.ajax({
            url: request.url,
            type: 'post',
            data: request.data,
            timeout: 10000,
            cache: false,
            success: function(data) {
                request.success(data);
                isProcessingTerima = false;
                processQueueTerima();
            },
            error: function(xhr, status, error) {
                request.error(xhr, status, error);
                isProcessingTerima = false;
                processQueueTerima();
            }
        });
    }

    // ==================== FORM VALIDATION & SUBMIT: TERIMA RETUR ====================
    var jvalidateTerima = $("#form_scan_terima_retur").validate({
        ignore: [],
        rules: {
            hasil_scan: {
                required: true,
            },
        },
        submitHandler: function(form) {
            var formData = new FormData(form);
            var noresiValue = $("#noresi_terima").val();

            // Immediate feedback - update UI
            $("#div_container_latest_receipt_terima").removeClass("tile-danger").addClass("tile-default");
            $("#span_latest_receipt_terima").text(noresiValue);
            $("#p_latest_receipt_message_terima").text("Dalam antrian...");
            
            // Increment counter immediately
            total_scan_terima.value = Number(total_scan_terima.value) + 1;

            function handleTerimaError(response) {
                // Rollback counter on error
                total_scan_terima.value = Number(total_scan_terima.value) - 1;

                $("#div_container_latest_receipt_terima").removeClass("tile-default").addClass("tile-danger");
                $("#span_latest_receipt_terima").text(noresiValue);
                
                var isDouble = false;
                var msg = (response.message || "Terjadi kesalahan").toLowerCase();
                if (response.code === 409 || msg.indexOf('sudah diinput') !== -1 || msg.indexOf('double') !== -1 || msg.indexOf('sudah scan') !== -1) {
                    isDouble = true;
                    $("#p_latest_receipt_message_terima").html("<strong>RESI DOUBLE / SUDAH DIINPUT!</strong><br>" + response.message);
                } else {
                    $("#p_latest_receipt_message_terima").text(response.message || "Terjadi kesalahan");
                }

                // Play failure sounds.
                // save_terima_retur() menggabungkan alasan tiap resi jadi satu
                // kalimat ("Tidak ada resi yang berhasil diproses. Resi X tidak
                // ditemukan"), jadi penyebabnya dibaca dari teks. Resi tidak
                // ditemukan dapat ucapan sendiri; double tetap nada lama + double.
                if (!isDouble && msg.indexOf('tidak ditemukan') !== -1) {
                    playAudio('audio-tidak-ditemukan');
                } else {
                    playAudio('audio-wrong');
                }

                if (isDouble) {
                    // Jeda 500 ms supaya suara salah dan suara double terdengar
                    // terpisah, bukan menumpuk jadi satu bunyi.
                    setTimeout(function(){ playAudio('audio-double'); }, 500);
                }
            }

            // Add to queue
            requestQueueTerima.push({
                url: form.action,
                data: $.extend(Object.fromEntries(formData), { is_update: IS_UPDATE ? 1 : 0, is_complain: IS_KOMPLAIN ? 1 : 0 }),
                noresiValue: noresiValue,
                success: function(data) {
                    if (data && (data.code === 200 || data.code === 201)) {
                        // Success feedback
                        $("#div_container_latest_receipt_terima").removeClass("tile-danger").addClass("tile-default");
                        $("#span_latest_receipt_terima").text(noresiValue);
                        $("#p_latest_receipt_message_terima").text(data.message || "Nomor resi terakhir yang sudah di-scan");

                        playAudio('audio-alexis');
                    } else {
                        handleTerimaError(data || {});
                    }
                },
                error: function(xhr, status, error) {
                    var response = {};
                    try {
                        response = JSON.parse(xhr.responseText);
                    } catch (e) {
                        response.message = "Terjadi kesalahan pada server";
                    }
                    handleTerimaError(response);
                }
            });

            // Process queue
            processQueueTerima();

            // Reset form immediately for next scan
            $("#noresi_terima").val("");
            $("#noresi_terima").focus();
            
            return false;
        }
    });

    // ==================== NO. RAK (termasuk isi SKU bundling) ====================
    // SKU bundling tidak punya rak sendiri: tampilkan rak tiap SKU isinya.
    function htmlNoRak(item) {
        var aman = function(t) { return $('<div>').text(t).html(); };
        if (!item.is_bundle) {
            return '<div class="text-center"><span class="rak-satu">' + aman(item.no_rak || '-') + '</span></div>';
        }
        if (!item.komponen) {
            return '<span class="text-danger">Bundling: isi belum bisa dibaca dari Jubelio, scan ulang</span>';
        }
        return '<div class="rak-bundle-judul">Isi bundling (SKU &times; qty : rak)</div><div class="rak-bundle">' +
            $.map(item.komponen, function(k) {
                return '<div class="rak-baris"><span class="rak-sku">' + aman(k.sku) + '</span>' +
                    '<span class="rak-qty"><b>&times;' + k.qty + '</b></span>' +
                    '<span class="rak-nomor">' + aman(k.no_rak || '-') + '</span></div>';
            }).join('') + '</div>';
    }

    // ==================== REKAM BUKA RETUR (Tahap 2 + 3) ====================
    // Aturan: docs/RANCANGAN_SCAN_RETUR_WEBCAM.md. Server memutuskan (scan_buka): mulai / selesai / lanjut / tolak / abaikan.
    var URL_SCAN_BUKA    = '<?= base_url("scan-retur-webcam/scan-buka") ?>';
    var URL_TUTUP_BATAS  = '<?= base_url("scan-retur-webcam/tutup-batas") ?>';
    var URL_BUKA_KUNCI   = '<?= base_url("scan-retur-webcam/buka-kunci") ?>';
    var rekamAktif = null;      // {noresi}
    var timerBarRekam = null;
    var sudahPeringatan10 = false;

    function formatMenit(d) {
        d = Math.max(0, parseInt(d) || 0);
        var m = Math.floor(d / 60), s = d % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function popupRetur(judul, pesan) {
        $('#popupReturJudul').text(judul || 'Perhatian');
        $('#popupReturPesan').text(pesan || '');
        $('#popupRetur').fadeIn(120);
    }
    $('#popupReturOk').on('click', function() { $('#popupRetur').fadeOut(120); $('#noresi_buka').focus(); });

    function tampilBanner(html, tipe) {
        $('#banner-rekam-retur').attr('class', 'alert alert-' + (tipe || 'info')).css({display: 'block', padding: '8px 14px', marginBottom: '10px'}).html(html);
    }

    function akhiriBarRekam() {
        if (timerBarRekam) { window.clearInterval(timerBarRekam); timerBarRekam = null; }
        $('#bar-rekam-retur').hide().css('background', '#d9534f');
        rekamAktif = null;
    }

    function mulaiBarRekam(noresi) {
        rekamAktif = { noresi: noresi };
        sudahPeringatan10 = false;
        $('#bar-rekam-noresi').text(noresi);
        $('#bar-rekam-hint').text('');
        $('#bar-rekam-retur').css('background', '#d9534f').show();
        if (timerBarRekam) window.clearInterval(timerBarRekam);
        timerBarRekam = window.setInterval(function() {
            if (!document.getElementById('scan-retur-webcam-root')) { window.clearInterval(timerBarRekam); timerBarRekam = null; return; }
            var d = (window.PackerVideo && PackerVideo.durasi) ? PackerVideo.durasi() : null;
            if (d === null) return;
            $('#bar-rekam-durasi').text(formatMenit(d));
            // Peringatan bertahap pengaman tersangkut: 5 menit banner, 10 menit popup + bunyi, 15 menit berhenti otomatis.
            if (d >= 300) { $('#bar-rekam-retur').css('background', '#c9830f'); $('#bar-rekam-hint').text('Sudah 5 menit. Scan lagi bila paket sudah selesai dibuka.'); }
            if (d >= 600 && !sudahPeringatan10) {
                sudahPeringatan10 = true;
                playAudio('audio-error');
                popupRetur('Rekaman Sudah 10 Menit', 'Resi ' + (rekamAktif ? rekamAktif.noresi : '') + ' masih direkam. Scan resi yang sama sekali lagi bila sudah selesai membuka paket. Rekaman berhenti otomatis di menit ke-15.');
            }
        }, 1000);
    }

    // Kabar dari perekam (packer_video.js).
    window.kabariReturWebcam = function(info) {
        if (!info || !info.jenis) return;
        if (info.jenis === 'tersimpan') {
            akhiriBarRekam();
            noty({ text: 'Video resi ' + info.noresi + ' tersimpan (' + formatMenit(info.durasi) + ').', layout: 'topRight', type: 'success', timeout: 2500 });
            tampilBanner('Rekaman resi <b>' + $('<div>').text(info.noresi).html() + '</b> selesai (' + formatMenit(info.durasi) + '). Lanjutkan Proses Buka Retur; resi ini tidak direkam lagi.', 'success');
            return;
        }
        if (info.jenis === 'batas-habis') {
            // Batas 15 menit: perekam sudah berhenti sendiri; siklus di server ikut ditutup (hak rekam tetap terpakai).
            $.post(URL_TUTUP_BATAS);
            akhiriBarRekam();
            playAudio('audio-error');
            popupRetur('Rekaman Dihentikan Otomatis', 'Resi ' + info.noresi + ' mencapai batas ' + Math.round((info.batas || 900) / 60) + ' menit. Rekaman disimpan sampai titik ini dan resi tidak bisa direkam lagi. Lanjutkan Proses Buka Retur.');
            return;
        }
        if (info.jenis === 'tanpa_video') {
            akhiriBarRekam();
            popupRetur('Video Tidak Terekam', 'Resi ' + info.noresi + ' TIDAK punya video: kamera tidak menghasilkan gambar. Periksa kamera lalu scan ulang. Bila berulang, laporkan ke IT.');
            playAudio('audio-fail');
            return;
        }
        if (info.jenis === 'rusak') {
            akhiriBarRekam();
            popupRetur('Video Terpotong', 'Rekaman resi ' + info.noresi + ' terputus (' + (info.alasan || 'jaringan/server') + '). Video tersimpan sebagian dan resi tidak bisa direkam lagi. Laporkan ke IT.');
            playAudio('audio-fail');
        }
    };

    // Jaring pengaman: semua SKU selesai diproses saat rekaman masih jalan (scan 2 terlupa) -> rekaman ditutup.
    function jaringRekaman(response) {
        if (response && response.data && response.data.tutup_rekaman && window.PackerVideo && PackerVideo.aktif()) {
            PackerVideo.selesai();
            noty({ text: 'Semua SKU selesai: rekaman resi ' + response.data.noresi + ' dihentikan otomatis.', layout: 'topRight', type: 'information', timeout: 3000 });
        }
    }

    function sinkronRekam(noresi) {
        if (!window.PackerVideo) return;
        PackerVideo.sinkron({
            jenis: 'R',
            noresi: noresi,
            uploadUrl: '<?= base_url("packer/upload-video-packing") ?>',
            izinUrl: '<?= base_url("packer/izin-unggah-video") ?>',
            uriMenu: 'scan-retur-webcam',
            menuDarurat: { uri: 'retur/scan_retur', label: 'Lanjutkan di menu Scan Retur (tanpa kamera)' },
            pemberitahu: window.kabariReturWebcam
        });
    }

    function prosesScanBuka(noresiInput) {
        var kamera = (window.PackerVideo && typeof PackerVideo.statusKamera === 'function') ? PackerVideo.statusKamera() : 'tidak-didukung';
        $.ajax({
            url: URL_SCAN_BUKA, type: 'POST', dataType: 'json', data: { noresi: noresiInput, kamera: kamera },
            success: function(res) {
                var d = (res && res.data) || {};
                if (!res || res.code >= 400) {
                    popupRetur('Scan Gagal', (res && res.message) || 'Terjadi kesalahan pada server.');
                    playAudio('audio-wrong');
                    return;
                }
                if (d.aksi === 'abaikan') return;
                if (d.aksi === 'tolak') {
                    popupRetur(d.judul || 'Scan Ditolak', res.message);
                    playAudio('audio-wrong');
                    return;
                }
                if (d.aksi === 'mulai') {
                    muatTabelBuka(noresiInput);
                    mulaiBarRekam(d.noresi);
                    tampilBanner('Rekaman dimulai. Buka dan periksa paket, scan resi ini lagi bila sudah selesai, lalu isi Proses Buka Retur.', 'info');
                    sinkronRekam(d.noresi);
                    playAudio('audio-alexis');
                    return;
                }
                if (d.aksi === 'selesai') {
                    if (window.PackerVideo) PackerVideo.selesai();
                    $('#bar-rekam-hint').text('Menyimpan video\u2026');
                    playAudio('audio-alexis');
                    return;
                }
                // lanjut: muat resi untuk proses buka retur, TANPA merekam
                muatTabelBuka(noresiInput);
                var esc = function(t) { return $('<div>').text(t == null ? '' : t).html(); };
                if (d.info === 'sudah_direkam') {
                    var tombol = d.bisa_buka_kunci ? ' <button type="button" class="btn btn-warning btn-xs btn-buka-kunci" data-noresi="' + esc(d.noresi) + '">Buka Kunci Rekam</button>' : '';
                    tampilBanner('Resi <b>' + esc(d.noresi) + '</b> sudah direkam (' + esc(d.status) + (d.petugas ? ', ' + esc(d.petugas) : '') + (d.selesai_at ? ', ' + esc(d.selesai_at) : '') + ', ' + formatMenit(d.durasi) + '). Tidak merekam lagi; lanjutkan Proses Buka Retur.' + tombol, 'warning');
                } else if (d.info === 'sedang_direkam_lain') {
                    tampilBanner('Resi <b>' + esc(d.noresi) + '</b> sedang direkam' + (d.petugas ? ' oleh ' + esc(d.petugas) : '') + ' di PC/tab lain. Tidak merekam lagi di sini.', 'warning');
                } else if (d.info === 'kamera_tidak_siap') {
                    tampilBanner('<b>Kamera belum siap</b>: resi ' + esc(d.noresi) + ' tidak direkam (mode peringatan, scan tetap berjalan). Periksa kamera lalu scan ulang resi ini bila ingin merekam.', 'danger');
                    playAudio('audio-error');
                } else {
                    $('#banner-rekam-retur').hide();
                }
            },
            error: function() {
                muatTabelBuka(noresiInput);
                tampilBanner('Server rekaman tidak terjangkau; resi dimuat tanpa rekaman.', 'danger');
            }
        });
    }

    $('#btn-selesai-rekam').on('click', function() { if (rekamAktif) prosesScanBuka(rekamAktif.noresi); });

    $(document).on('click', '.btn-buka-kunci', function() {
        var noresi = $(this).data('noresi');
        var alasan = window.prompt('Alasan membuka kunci rekam resi ' + noresi + ' (minimal 10 karakter, tercatat):');
        if (alasan === null) return;
        $.post(URL_BUKA_KUNCI, { noresi: noresi, alasan: alasan }, function(res) {
            noty({ text: (res && res.message) || 'Gagal.', layout: 'topRight', type: (res && res.code < 400) ? 'success' : 'error', timeout: 4000 });
        }, 'json');
    });

    // ==================== BUKA RETUR AJAX MECHANISM ====================
    $("#form-scan-buka-retur").on('submit', function(e) {
        e.preventDefault();
        var noresiInput = $("#noresi_buka").val().trim();
        if (noresiInput === '') return;
        $("#noresi_buka").val('').focus();
        prosesScanBuka(noresiInput);
    });

    // Memuat tabel SKU sebuah resi (dipakai scan dan penyegaran sesudah Proses Buka Retur; TIDAK memengaruhi rekaman).
    function muatTabelBuka(noresiInput) {

        // Show UI elements
        $('#result-info-buka').show();
        $('#table-buka-retur-container').show();
        $("#display_noresi_buka").text(noresiInput);
        
        // Show loading in table
        var $tbody = $(".datatable-buka-retur tbody");
        $tbody.html('<tr><td colspan="7" class="text-center"><i class="fa fa-spinner fa-spin"></i> Loading data...</td></tr>');

        // Fetch data via simple AJAX (GET, session cookie auto-sent by browser)
        $.ajax({
            url: '<?= base_url("scan-retur-webcam/get-buka-retur-sku-data") ?>/' + encodeURIComponent(noresiInput) + '?is_update=' + (IS_UPDATE ? '1' : '0') + '&is_complain=' + (IS_KOMPLAIN ? '1' : '0'),
            type: 'GET',
            dataType: 'json',
            success: function(response) {
                window.saranBuka = response.saran || null;
                $tbody.empty();
                $('#check-all-buka').prop('checked', false);
                updateBulkButtonState();
                if (response.status === 'ok' && response.items && response.items.length > 0) {
                    $.each(response.items, function(i, item) {
                        var isZero = (parseInt(item.jumlah) || 0) <= 0;
                        var btnAction = '';
                        if (isZero) {
                            btnAction = '<button class="btn btn-success" disabled>Selesai</button>';
                        } else {
                            btnAction = '<button class="btn btn-warning prosesBukaRetur"' +
                                ' data-id="' + (item.id_printresi || '') + '"' +
                                ' data-noresi="' + (item.noresi || noresiInput) + '"' +
                                ' data-sku="' + (item.sku || '') + '"' +
                                ' data-qty="' + (item.jumlah || 0) + '"' +
                                ' data-nama="' + (item.nama_barang || '') + '"' +
                                ' data-foto="' + (item.link_foto || '') + '"' +
                                ' data-foto-lokal="' + (item.foto_lokal || '') + '"' +
                                ' >Proses Buka Retur</button>';
                        }

                        var checkbox = '<input type="checkbox" class="cb-item-buka" ' +
                            ' data-sku="' + (item.sku || '') + '" ' +
                            ' data-qty="' + (item.jumlah || 0) + '" ' +
                            ' data-nama="' + (item.nama_barang || '') + '" ' +
                            (isZero ? 'disabled' : '') + ' />';

                        var row = '<tr>' +
                            '<td class="text-center">' + checkbox + '</td>' +
                            '<td class="text-center">' + item.html_foto + '</td>' +
                            '<td class="kolom-nama">' + item.nama_barang + '</td>' +
                            '<td>' + (item.sku || '-') + '</td>' +
                            '<td class="text-center kolom-rak">' + htmlNoRak(item) + '</td>' +
                            '<td><span class="badge-qty">' + (item.jumlah || 0) + '</span></td>' +
                            '<td class="text-center">' + btnAction + '</td>' +
                            '</tr>';
                        $tbody.append(row);
                    });
                } else if (response.status === 'error') {
                    $tbody.html('<tr><td colspan="7" class="text-center text-danger">Error: ' + (response.message || 'Unknown error') + '</td></tr>');
                    // Resi ditolak: bunyikan suara salah supaya operator tidak
                    // lanjut scan berikutnya. "Noresi tidak ditemukan." dari
                    // _cek_boleh_buka_retur() dapat ucapan sendiri; penolakan
                    // lain (belum discan Terima Retur, salah menu) nada lama.
                    if ((response.message || '').toLowerCase().indexOf('tidak ditemukan') !== -1) {
                        playAudio('audio-tidak-ditemukan');
                    } else {
                        playAudio('audio-wrong');
                    }
                } else {
                    $tbody.html('<tr><td colspan="7" class="text-center">Data tidak ditemukan untuk resi ini.</td></tr>');
                    playAudio('audio-wrong');
                }
            },
            error: function(xhr, status, error) {
                console.error("AJAX Error:", status, error, xhr.responseText);
                $tbody.html('<tr><td colspan="7" class="text-center text-danger">Terjadi kesalahan saat mengambil data. Status: ' + xhr.status + '</td></tr>');
            }
        });
        
        // Refocus after short delay for next scan readiness
        setTimeout(function() {
            $("#noresi_buka").focus().select();
        }, 500);
    }

    var noresiBukaTbl = "<?= isset($noresi_buka) ? htmlspecialchars($noresi_buka, ENT_QUOTES, 'UTF-8') : '' ?>";
    if (noresiBukaTbl !== '') {
        muatTabelBuka(noresiBukaTbl);
    }

    // ==================== MODAL BUKA RETUR (PER SKU) ====================
    var currentBukaReturBtn = null;

    // Saran Status Detail dari komplain (diisi saat resi discan, dipakai saat modal dibuka)
    function terapkanSaranBuka(selSelector, hintSelector, daftarSku, pergSelector) {
        var s = window.saranBuka;
        $(hintSelector).text('');
        if (!s) { return; }
        // Saran per SKU (BUKAN_RETUR / REQUEST_DARI_PEMBELI) menggantikan saran kategori; SKU terpilih harus sepakat
        var kode = null, catatan = '', perg = '', sepakat = true, qty = 0;
        $.each(daftarSku || [], function(i, sku) {
            var e = (s.per_sku && s.per_sku[$.trim(sku)]) || null;
            var k = e ? e.kode : (s.kode || null);
            if (i === 0) { kode = k; catatan = e ? e.catatan : ''; perg = e && e.sku_pergantian ? e.sku_pergantian : ''; qty = e && e.qty ? e.qty : 0; }
            else if (k !== kode || (e && e.qty)) { sepakat = false; }
        });
        if (!sepakat) {
            $(hintSelector).text('SKU yang dipilih punya saran berbeda dari komplain K-' + ('00000' + s.id_complain).slice(-5) + '. Pilih per SKU atau tentukan sendiri.');
            return;
        }
        if (!kode || !$(selSelector + ' option[value="' + kode + '"]').length) { return; }
        $(selSelector).val(kode).trigger('change');
        if (perg && pergSelector) { $(pergSelector).val(perg); }
        // Saran qty (komplain hanya sebagian dari qty resi): hanya untuk proses per SKU
        if (qty && daftarSku.length === 1 && $('#modal_qty').length && selSelector === '#modal_status_detail') {
            $('#modal_qty').val(Math.min(qty, parseInt($('#modal_qty').attr('max')) || qty));
        }
        $(hintSelector).text('Disarankan dari komplain K-' + ('00000' + s.id_complain).slice(-5) + ' (' + s.kategori + ')' +
            (catatan ? ': ' + catatan : '') + '. Ganti bila isi paket berbeda.');
    }

    $(document).on('click', '.prosesBukaRetur', function(event) {
        event.preventDefault();
        currentBukaReturBtn = $(this);

        // Reset
        $("#form_proses_buka_retur")[0].reset();
        $("#div_container_latest_receipt_modal").removeClass("tile-danger tile-success").addClass("tile-default");
        $("#span_latest_receipt_modal").text("-");
        $("#p_latest_receipt_message_modal").text("Pilih status detail dan klik Submit");
        $('#div_modal_sku_pergantian').hide();
        $('#modal_sku_pergantian').prop('required', false).val('');
        $('#div_modal_alasan_ditolak').hide();
        $('#modal_alasan_ditolak').prop('required', false).val('');

        // Set data
        var idPrintResi = currentBukaReturBtn.data("id");
        var noresi = currentBukaReturBtn.data("noresi");
        var sku = currentBukaReturBtn.data("sku");
        var qty = currentBukaReturBtn.data("qty");
        var nama = currentBukaReturBtn.data("nama");
        var foto = currentBukaReturBtn.data("foto");

        $('#modal_id_printresi').val(idPrintResi);
        $('#modal_noresi').val(noresi);
        $('#modal_sku').val(sku);
        $('#modal_sku_text').text(sku || '-');
        $('#modal_norak_text').html(currentBukaReturBtn.closest('tr').find('td.kolom-rak').html());
        $('#modal_nama_barang').text(nama || '-');
        
        if (foto && foto !== '') {
            $('#modal_foto').attr('data-foto-lokal', currentBukaReturBtn.attr('data-foto-lokal') || '').attr('src', foto).show(); // URL asli dulu, lokal cadangan
            $('#modal_no_foto').hide();
        } else {
            $('#modal_foto').hide();
            $('#modal_no_foto').show();
        }

        $('#modal_qty').val(qty).attr('max', qty);
        $('#modal_max_qty').text(qty);

        // Show
        $('#bukaReturModal').fadeIn();
        terapkanSaranBuka('#modal_status_detail', '#saran_hint_modal', [sku], '#modal_sku_pergantian');
    });

    $(document).on('click', '.btn-qty-minus', function() {
        var input = $('#modal_qty');
        var val = parseInt(input.val()) || 0;
        if(val > 1) {
            input.val(val - 1);
        }
    });

    $(document).on('click', '.btn-qty-plus', function() {
        var input = $('#modal_qty');
        var val = parseInt(input.val()) || 0;
        var max = parseInt(input.attr('max')) || 0;
        if(val < max) {
            input.val(val + 1);
        }
    });
    
    $(document).on('input', '#modal_qty', function() {
        var val = parseInt($(this).val()) || 0;
        var max = parseInt($(this).attr('max')) || 0;
        if (val > max) {
            $(this).val(max);
        }
    });

    $(document).on('click', '.btn-cancel-popup', function() {
        $('#bukaReturModal').fadeOut();
    });

    $('#modal_status_detail').on('change', function() {
        var val = $(this).val();
        if (val === 'PENUKARAN_BERES' || val === 'REQUEST_DARI_PEMBELI') {
            $('#div_modal_sku_pergantian').show();
            $('#modal_sku_pergantian').prop('required', true);
        } else {
            $('#div_modal_sku_pergantian').hide();
            $('#modal_sku_pergantian').prop('required', false).val('');
        }

        if (val === 'REJECT' || val === 'ALASAN_LAINNYA') {
            $('#div_modal_alasan_ditolak').show();
            $('#modal_alasan_ditolak').prop('required', true);
            if (val === 'ALASAN_LAINNYA') {
                $('#label_modal_alasan').text('Tulis Alasan');
                $('#modal_alasan_ditolak').attr('placeholder', 'Tuliskan alasannya di sini...');
            } else {
                $('#label_modal_alasan').text('Alasan Ditolak');
                $('#modal_alasan_ditolak').attr('placeholder', 'Ditolak karena apa?');
            }
        } else {
            $('#div_modal_alasan_ditolak').hide();
            $('#modal_alasan_ditolak').prop('required', false).val('');
        }
    });

    $("#form_proses_buka_retur").validate({
        rules: {
            status_detail: { required: true },
            qty: { required: true, min: 1 }
        },
        submitHandler: function(form) {
            // Guard anti-dobel front-end: cegah submit ke-2 selagi request jalan
            // (double-click / scanner double-Enter). Kunci lewat flag + disable tombol.
            if ($(form).data('submitting')) { return false; }
            $(form).data('submitting', true);
            var $btnBuka = $(form).find('button[type=submit]').prop('disabled', true);

            var formData = new FormData(form);
            var sku = $('#modal_sku').val();
            var submittedQty = parseInt($('#modal_qty').val());

            function handleBukaError(response) {
                $("#span_latest_receipt_modal").text("ERROR: " + sku);
                $("#div_container_latest_receipt_modal").removeClass("tile-default tile-success").addClass("tile-danger");
                $("#p_latest_receipt_message_modal").text(response.message || "Terjadi kesalahan");

                playAudio('audio-wrong');
            }

            $.ajax({
                url: form.action,
                type: 'post',
                data: $.extend(Object.fromEntries(formData), { is_update: IS_UPDATE ? 1 : 0, is_complain: IS_KOMPLAIN ? 1 : 0 }),
                dataType: 'json',
                complete: function() {
                    // Buka kunci setelah request selesai (sukses / gagal)
                    $(form).data('submitting', false);
                    $btnBuka.prop('disabled', false);
                },
                success: function(response) {
                    if (response && (response.code === 200 || response.code === 201)) {
                        $("#span_latest_receipt_modal").text("SUCCESS: " + sku);
                        $("#div_container_latest_receipt_modal").removeClass("tile-danger tile-default").addClass("tile-success");
                        $("#p_latest_receipt_message_modal").text(response.message);

                        var total_scan = document.getElementById('total_scan_buka');
                        if(total_scan) total_scan.innerText = parseInt(total_scan.innerText) + 1;
                        jaringRekaman(response);

                        playAudio('audio-alexis');

                        // Update table row remaining quantity (No. Rak column shifts qty to index 5)
                        if (currentBukaReturBtn) {
                            var currentQty = parseInt(currentBukaReturBtn.data("qty"));
                            var newQty = currentQty - submittedQty;
                            if (newQty > 0) {
                                currentBukaReturBtn.data("qty", newQty);
                                currentBukaReturBtn.closest('tr').find('td:eq(5)').text(newQty);
                            } else {
                                currentBukaReturBtn.data("qty", 0);
                                currentBukaReturBtn.closest('tr').find('td:eq(5)').text("0");
                                currentBukaReturBtn.removeClass('btn-warning prosesBukaRetur').addClass('btn-success').text("Selesai").prop('disabled', true);
                            }
                        }

                        setTimeout(function() {
                            $('#bukaReturModal').fadeOut();
                        }, 800);
                    } else {
                        handleBukaError(response || {});
                    }
                },
                error: function(xhr, status, error) {
                    var response = {};
                    try {
                        response = JSON.parse(xhr.responseText);
                    } catch (e) {
                        response.message = "Terjadi kesalahan";
                    }
                    handleBukaError(response);
                }
            });
            return false;
        }
    });

    // ==================== IMAGE PREVIEW ====================
    $(document).on('click', '.foto-preview', function () {
      var fotoUrl = $(this).data('foto');

      if (fotoUrl && fotoUrl.trim() !== '') {
        $('#previewFoto').attr('data-foto-lokal', $(this).attr('data-foto-lokal') || '').attr('src', fotoUrl); // URL asli dulu, lokal cadangan
        $('#fotoModal').fadeIn();
      } else {
        alert('Foto tidak tersedia!');
      }
    });

    $(document).on('click', '#closeModal', function () {
      $('#fotoModal').hide();
    });


    // ==================== TAB CHANGE HANDLER ====================
    $('a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
        if (e.target.hash === '#tab-terima-retur') {
            $('#noresi_terima').focus();
        } else if (e.target.hash === '#tab-buka-retur') {
            $('#noresi_buka').focus();
        }
    });

    // ==================== CHECKBOX & BULK PROSES BUKA RETUR ====================
    $(document).on('change', '#check-all-buka', function() {
        var isChecked = $(this).prop('checked');
        $('.cb-item-buka').not(':disabled').prop('checked', isChecked);
        updateBulkButtonState();
    });

    $(document).on('change', '.cb-item-buka', function() {
        updateBulkButtonState();
    });

    function updateBulkButtonState() {
        var checkedCount = $('.cb-item-buka:checked').length;
        $('#bulk-select-count').text(checkedCount);
        $('#btn-proses-bulk-buka').prop('disabled', checkedCount === 0);
        
        // Update check-all state
        var allEnabled = $('.cb-item-buka').not(':disabled');
        var allChecked = allEnabled.length > 0 && allEnabled.length === $('.cb-item-buka:checked').length;
        $('#check-all-buka').prop('checked', allChecked);
    }

    $(document).on('click', '#btn-proses-bulk-buka', function(event) {
        event.preventDefault();
        
        // Reset bulk form
        $("#form_proses_bulk_buka_retur")[0].reset();
        $("#div_container_latest_receipt_bulk_modal").removeClass("tile-danger tile-success").addClass("tile-default");
        $("#span_latest_receipt_bulk_modal").text("-");
        $("#p_latest_receipt_message_bulk_modal").text("Pilih status detail dan klik Submit");
        $('#div_bulk_sku_pergantian').hide();
        $('#bulk_sku_pergantian').prop('required', false).val('');
        $('#div_bulk_alasan_ditolak').hide();
        $('#bulk_alasan_ditolak').prop('required', false).val('');

        var noresi = $("#display_noresi_buka").text().trim();
        $('#bulk_noresi').val(noresi);

        // Collect checked items
        var items = [];
        var htmlList = '';
        $('.cb-item-buka:checked').each(function() {
            var sku = $(this).data('sku');
            var qty = parseInt($(this).data('qty'));
            var nama = $(this).data('nama');
            items.push({ sku: sku, qty: qty });
            htmlList += '<div style="margin-bottom: 5px;">- <strong>' + sku + '</strong> (' + qty + ' pcs) - ' + nama + '</div>';
        });

        $('#bulk_items_input').val(JSON.stringify(items));
        $('#bulk_selected_items_list').html(htmlList);

        $('#bukaReturBulkModal').fadeIn();
        terapkanSaranBuka('#bulk_status_detail', '#saran_hint_bulk', $.map(items, function(it) { return it.sku; }), '#bulk_sku_pergantian');
    });

    $(document).on('click', '.btn-cancel-bulk-popup', function() {
        $('#bukaReturBulkModal').fadeOut();
    });

    $('#bulk_status_detail').on('change', function() {
        var val = $(this).val();
        if (val === 'PENUKARAN_BERES' || val === 'REQUEST_DARI_PEMBELI') {
            $('#div_bulk_sku_pergantian').show();
            $('#bulk_sku_pergantian').prop('required', true);
        } else {
            $('#div_bulk_sku_pergantian').hide();
            $('#bulk_sku_pergantian').prop('required', false).val('');
        }

        if (val === 'REJECT' || val === 'ALASAN_LAINNYA') {
            $('#div_bulk_alasan_ditolak').show();
            $('#bulk_alasan_ditolak').prop('required', true);
            if (val === 'ALASAN_LAINNYA') {
                $('#label_bulk_alasan').text('Tulis Alasan');
                $('#bulk_alasan_ditolak').attr('placeholder', 'Tuliskan alasannya di sini...');
            } else {
                $('#label_bulk_alasan').text('Alasan Ditolak');
                $('#bulk_alasan_ditolak').attr('placeholder', 'Ditolak karena apa?');
            }
        } else {
            $('#div_bulk_alasan_ditolak').hide();
            $('#bulk_alasan_ditolak').prop('required', false).val('');
        }
    });

    $("#form_proses_bulk_buka_retur").validate({
        rules: {
            status_detail: { required: true }
        },
        submitHandler: function(form) {
            // Guard anti-dobel front-end: cegah submit ganda selagi request jalan.
            if ($(form).data('submitting')) { return false; }
            $(form).data('submitting', true);
            var $btnBulk = $(form).find('button[type=submit]').prop('disabled', true);

            var formData = new FormData(form);
            var itemsCount = $('.cb-item-buka:checked').length;

            function handleBulkError(response) {
                $("#span_latest_receipt_bulk_modal").text("ERROR");
                $("#div_container_latest_receipt_bulk_modal").removeClass("tile-default tile-success").addClass("tile-danger");
                $("#p_latest_receipt_message_bulk_modal").text(response.message || "Terjadi kesalahan");

                playAudio('audio-wrong');
            }

            $.ajax({
                url: form.action,
                type: 'post',
                data: $.extend(Object.fromEntries(formData), { is_update: IS_UPDATE ? 1 : 0, is_complain: IS_KOMPLAIN ? 1 : 0 }),
                dataType: 'json',
                complete: function() {
                    $(form).data('submitting', false);
                    $btnBulk.prop('disabled', false);
                },
                success: function(response) {
                    if (response && (response.code === 200 || response.code === 201)) {
                        $("#span_latest_receipt_bulk_modal").text("SUCCESS");
                        $("#div_container_latest_receipt_bulk_modal").removeClass("tile-danger tile-default").addClass("tile-success");
                        $("#p_latest_receipt_message_bulk_modal").text(response.message);

                        var total_scan = document.getElementById('total_scan_buka');
                        if(total_scan) total_scan.innerText = parseInt(total_scan.innerText) + itemsCount;
                        jaringRekaman(response);

                        playAudio('audio-alexis');

                        setTimeout(function() {
                            $('#bukaReturBulkModal').fadeOut();
                            muatTabelBuka($("#display_noresi_buka").text().trim()); // Refresh table data (bukan scan baru)
                        }, 1200);
                    } else {
                        handleBulkError(response || {});
                    }
                },
                error: function(xhr, status, error) {
                    var response = {};
                    try {
                        response = JSON.parse(xhr.responseText);
                    } catch (e) {
                        response.message = "Terjadi kesalahan";
                    }
                    handleBulkError(response);
                }
             });
             return false;
         }
     });
});
</script>

<style>
.center-block {
    display: block;
    margin-left: auto;
    margin-right: auto;
}

.float-none {
    float: none !important;
}
.modal-content-custom {
    position: relative;
    background-color: #fff;
    margin: 10% auto;
    padding: 20px;
    border: 1px solid #888;
    width: 80%;
    max-width: 600px;
}
.close-button {
    position: absolute;
    right: 15px;
    top: 10px;
    font-size: 24px;
    border: none;
    background: none;
    cursor: pointer;
}
</style>

<script type="text/javascript">
(function () {
  // Saat halaman dimuat: TANPA noresi -> PackerVideo hanya membuka kamera dan menampilkan panel. Rekaman baru mulai
  // lewat scan 1 di tab Buka Retur (prosesScanBuka).
  if (window.PackerVideo) {
    window.PackerVideo.sinkron({
      jenis: 'R',
      uploadUrl: '<?= base_url("packer/upload-video-packing") ?>',
      izinUrl: '<?= base_url("packer/izin-unggah-video") ?>',
      uriMenu: 'scan-retur-webcam',
      menuDarurat: { uri: 'retur/scan_retur', label: 'Lanjutkan di menu Scan Retur (tanpa kamera)' },
      pemberitahu: function (i) { if (window.kabariReturWebcam) window.kabariReturWebcam(i); }
    });
  }

  var LABEL = {
    'siap': ['siap', 'success'],
    'membuka': ['sedang dibuka\u2026', 'warning'],
    'belum': ['belum dinyalakan', 'warning'],
    'gagal': ['GAGAL dibuka (cek izin/kabel kamera)', 'danger'],
    'tidak-didukung': ['tidak didukung (butuh HTTPS atau localhost)', 'danger']
  };

  function perbarui() {
    var root = document.getElementById('scan-retur-webcam-root');
    if (!root) { window.clearInterval(window.timerKameraRetur); window.timerKameraRetur = null; return; }
    var st = (window.PackerVideo && typeof window.PackerVideo.statusKamera === 'function')
      ? window.PackerVideo.statusKamera() : 'tidak-didukung';
    var l = LABEL[st] || [st, 'info'];
    var el = document.getElementById('retur-webcam-kamera-status');
    if (el) el.textContent = l[0];
    var kotak = document.getElementById('retur-webcam-kamera');
    if (kotak) kotak.className = 'alert alert-' + l[1];
  }

  if (window.timerKameraRetur) window.clearInterval(window.timerKameraRetur);
  window.timerKameraRetur = window.setInterval(perbarui, 1000);
  perbarui();
})();
</script>
