<?php
/**
 * Hapus video packing lama di HDD (penghapusan PERMANEN, tidak lewat Recycle Bin).
 * Bawaannya SIMULASI: hanya membuat daftar, tidak menyentuh berkas. Panduan: docs/PENYIMPANAN_VIDEO.md.
 *
 *   php scripts/hapus_video_lama.php --sampai=2026-11-25                   simulasi
 *   php scripts/hapus_video_lama.php --sampai=2026-11-25 --salin=E:/cadangan   salin ke cadangan (tidak menghapus)
 *   php scripts/hapus_video_lama.php --sampai=2026-11-25 --hapus --yakin=N     hapus; N = jumlah berkas dari simulasi
 *
 * Yang SELALU dipertahankan: video yang resinya tercatat retur/komplain (tblresiretur prod + arsip) atau
 * resi kurangan, dan video berumur kurang dari MIN_SIMPAN_HARI. Database hanya dibaca.
 * --folder=... menimpa folder video (dipakai untuk uji pada berkas tiruan).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

const MIN_SIMPAN_HARI = 30;

function berhenti($pesan) { fwrite(STDERR, "BATAL: $pesan\n"); exit(2); }
function gb($b) { return number_format($b / 1073741824, 1, ',', '.') . ' GB'; }
// Sama dengan Video_packing_fcd::nama_file_untuk(), tanpa ekstensi.
function kunci($noresi) { return strtolower(substr(trim(preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $noresi), '.'), 0, 100)); }

$o = getopt('', ['sampai:', 'hapus', 'yakin:', 'salin:', 'folder:'], $sisa_indeks);
if ($sisa_indeks < $argc) { berhenti('argumen tidak dikenal: ' . $argv[$sisa_indeks]); }
$sampai = isset($o['sampai']) ? (string) $o['sampai'] : '';
$t = DateTime::createFromFormat('!Y-m-d', $sampai);
if (!$t || $t->format('Y-m-d') !== $sampai) { berhenti('wajib --sampai=YYYY-MM-DD (tanggal terakhir yang dihapus).'); }
if (isset($o['hapus'], $o['salin'])) { berhenti('pilih salah satu: --salin atau --hapus.'); }

define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__) . '/application/');
require APPPATH . 'config/secrets_load.php';
date_default_timezone_set('Asia/Jakarta');

$paling_baru = date('Y-m-d', strtotime('-' . MIN_SIMPAN_HARI . ' days'));
if ($sampai >= $paling_baru) { berhenti("video " . MIN_SIMPAN_HARI . " hari terakhir tidak boleh dihapus; --sampai harus sebelum $paling_baru."); }

$folder = rtrim(str_replace('\\', '/', isset($o['folder']) ? $o['folder'] : iresis_secret('video_packing_dir')), '/') . '/';
if (!is_dir($folder)) { berhenti("folder video tidak terbaca: $folder"); }

/* Resi yang videonya dipertahankan. Gagal baca = berhenti, jangan pernah menghapus tanpa daftar ini. */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$lindung = [];
try {
    $db = new mysqli(iresis_secret('db_hostname'), iresis_secret('db_username'), iresis_secret('db_password'), iresis_secret('db_database'));
    $db->query('SET SESSION max_statement_time = 120');
    $sumber = [iresis_secret('db_database') . '.tblresiretur', iresis_secret('db_database') . '.tblresi_kurangan'];
    if ($db->query("SHOW DATABASES LIKE 'iresis\\_arsip'")->num_rows) { $sumber[] = 'iresis_arsip.tblresiretur'; }
    foreach ($sumber as $tabel) {
        $q = $db->query("SELECT noresi FROM $tabel", MYSQLI_USE_RESULT);
        while ($r = $q->fetch_row()) { if ($r[0] !== NULL && $r[0] !== '') { $lindung[kunci($r[0])] = TRUE; } }
        $q->free();
    }
} catch (Exception $e) {
    berhenti('daftar resi retur tidak bisa dibaca: ' . $e->getMessage());
}
if (!$lindung) { berhenti('daftar resi retur kosong, ada yang tidak beres.'); }

/** TRUE bila nama berkas milik resi yang dilindungi (akhiran bagian -2, rekam ulang -F, retur -R dikupas). */
function dilindungi($dasar, array $lindung)
{
    $k = strtolower($dasar);
    while (TRUE) {
        if (isset($lindung[$k])) { return TRUE; }
        $pendek = preg_replace('/-(\d+|f\d*|r\d*)$/', '', $k);
        if ($pendek === $k || $pendek === '') { return FALSE; }
        $k = $pendek;
    }
}

/* Kandidat: *.webm di folder utama dan *.mp4 di subfolder mp4/. Folder lain (_spool, video-retur) tidak disentuh. */
$kandidat = [];
$byte = 0;
$tahan_n = 0;
$tahan_byte = 0;
foreach (['' => 'webm', 'mp4/' => 'mp4'] as $sub => $ekst) {
    if (!is_dir($folder . $sub)) { continue; }
    foreach (new FilesystemIterator($folder . $sub, FilesystemIterator::SKIP_DOTS) as $f) {
        if (!$f->isFile() || $f->isLink() || strtolower($f->getExtension()) !== $ekst) { continue; }
        // mtime tidak pernah lebih tua dari waktu rekam (remux/pindah SSD hanya membuatnya lebih baru).
        $tgl = date('Y-m-d', $f->getMTime());
        if ($tgl > $sampai) { continue; }
        $n = $f->getSize();
        if (dilindungi(pathinfo($f->getFilename(), PATHINFO_FILENAME), $lindung)) { $tahan_n++; $tahan_byte += $n; continue; }
        $kandidat[] = [$sub . $f->getFilename(), $tgl, $n];
        $byte += $n;
    }
}
$jumlah = count($kandidat);
usort($kandidat, function ($a, $b) { return strcmp($a[1] . $a[0], $b[1] . $b[0]); }); // tertua dulu

$mode = isset($o['hapus']) ? 'hapus' : (isset($o['salin']) ? 'salin' : 'simulasi');
$dir_log = dirname(__DIR__) . '/logs';
if (!is_dir($dir_log) && !mkdir($dir_log, 0777, TRUE)) { berhenti("tidak bisa membuat $dir_log"); }
$berkas_log = $dir_log . '/hapus_video_' . date('Ymd_His') . "_$mode.csv";
$log = fopen($berkas_log, 'w');
if (!$log) { berhenti("tidak bisa menulis $berkas_log"); }
$catat = function (array $b) use ($log) { fputcsv($log, $b, ',', '"', '\\'); };

$sisa = disk_free_space($folder);
echo "Folder        : $folder\n";
echo "Dihapus s/d   : $sampai" . ($jumlah ? " (tertua {$kandidat[0][1]})" : '') . "\n";
echo "Akan dihapus  : $jumlah berkas, " . gb($byte) . "\n";
echo "Dipertahankan : $tahan_n berkas retur/komplain, " . gb($tahan_byte) . "\n";
echo "Ruang kosong  : " . gb($sisa) . " -> " . gb($sisa + $byte) . "\n";
echo "Daftar        : $berkas_log\n";

if ($mode === 'hapus') {
    if (!isset($o['yakin']) || (string) $o['yakin'] !== (string) $jumlah) {
        fclose($log);
        unlink($berkas_log);
        berhenti("--yakin harus sama dengan jumlah berkas sekarang ($jumlah). Jalankan simulasi dan periksa daftarnya dulu.");
    }
} elseif ($mode === 'salin') {
    $tujuan = rtrim(str_replace('\\', '/', $o['salin']), '/') . '/';
    if (!is_dir($tujuan . 'mp4') && !mkdir($tujuan . 'mp4', 0777, TRUE)) { berhenti("tidak bisa membuat $tujuan"); }
    if (realpath($tujuan) === realpath($folder)) { berhenti('folder cadangan sama dengan folder video.'); }
    $perlu = 0;
    foreach ($kandidat as $k) { if (!is_file($tujuan . $k[0]) || filesize($tujuan . $k[0]) !== $k[2]) { $perlu += $k[2]; } }
    if (disk_free_space($tujuan) < $perlu) { berhenti('ruang cadangan kurang: perlu ' . gb($perlu) . ', tersedia ' . gb(disk_free_space($tujuan)) . '.'); }
}

$catat(['berkas', 'tanggal', 'byte', 'hasil']);
$gagal = 0;
foreach ($kandidat as $i => $k) {
    list($nama, $tgl, $n) = $k;
    $hasil = 'simulasi';
    if ($mode === 'hapus') {
        $hasil = @unlink($folder . $nama) ? 'dihapus' : 'GAGAL';
    } elseif ($mode === 'salin') {
        $d = $tujuan . $nama;
        if (is_file($d) && filesize($d) === $n) { $hasil = 'sudah ada'; }
        elseif (@copy($folder . $nama, $d) && filesize($d) === $n) { touch($d, filemtime($folder . $nama)); $hasil = 'disalin'; }
        else { $hasil = 'GAGAL'; }
        clearstatcache();
    }
    if ($hasil === 'GAGAL') { $gagal++; }
    $catat([$nama, $tgl, $n, $hasil]);
    if ($mode !== 'simulasi' && ($i + 1) % 2000 === 0) { echo '  ' . ($i + 1) . " / $jumlah\n"; }
}
fclose($log);

if ($mode === 'simulasi') {
    echo "\nSIMULASI: tidak ada berkas yang disentuh.\n";
    echo "Untuk menghapus (permanen): tambahkan --hapus --yakin=$jumlah\n";
} else {
    clearstatcache();
    echo "\nSelesai ($mode): " . ($jumlah - $gagal) . " berhasil, $gagal gagal. Ruang kosong sekarang " . gb(disk_free_space($folder)) . ".\n";
}
exit($gagal ? 1 : 0);
