<?php
/**
 * Uji penyimpanan dua tingkat video packing (SSD lalu HDD) dan pemindahnya.
 * Hanya memakai folder sementara; tidak menyentuh database maupun video asli.
 *
 *   C:/xampp/php/php.exe tests/uji_video_cepat.php     (exit 0 = lulus)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASEPATH', dirname(__DIR__) . '/system/');
define('APPPATH', dirname(__DIR__) . '/application/');

$dasar = str_replace('\\', '/', sys_get_temp_dir()) . '/uji_video_' . getmypid() . '/';
$GLOBALS['setelan'] = ['video_packing_dir' => $dasar . 'hdd/', 'video_packing_dir_cepat' => $dasar . 'ssd/',
    'video_packing_sisa_min_gb' => 0];

function iresis_secret($nama, $bawaan = null)
{
    return array_key_exists($nama, $GLOBALS['setelan']) ? $GLOBALS['setelan'][$nama] : $bawaan;
}
function log_message($level, $pesan) {}
class CI_Model {}

require APPPATH . 'models/Video_packing_fcd.php';

class Uji_fcd extends Video_packing_fcd
{
    public $sibuk = [], $sesi = [], $terkunci = [];
    protected function sesi_untuk_pindah() { return [$this->sibuk, $this->sesi]; }
    public function kunci_sesi($kode, $tunggu = 20) { return !isset($this->terkunci[$kode]); }
    public function lepas_kunci_sesi($kode) {}
}

$gagal = 0;
function cek($nama, $benar)
{
    global $gagal;
    echo ($benar ? 'LULUS ' : 'GAGAL ') . $nama . "\n";
    $gagal += $benar ? 0 : 1;
}
function tulis($path, $isi, $umur = 3600)
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $isi);
    touch($path, time() - $umur);
    clearstatcache();
}
function baris($nama) { return (object) ['folder' => '', 'nama_file' => $nama]; }

mkdir($dasar . 'hdd', 0777, true);
$m = new Uji_fcd();
$ssd = $dasar . 'ssd/';
$hdd = $dasar . 'hdd/';

// ---- penulisan potongan: urut, tidak urut, duplikat
tulis($dasar . 'p0', 'AAA'); tulis($dasar . 'p1', 'BBB'); tulis($dasar . 'p2', 'CCC');
$kode = 'SESIUJI000001';
$h0 = $m->terapkan_potongan($m->path_tulis('R1.webm'), $kode, 0, $dasar . 'p0', false, 2, false);
cek('rekaman baru ditulis ke SSD', is_file($ssd . 'R1.webm') && !is_file($hdd . 'R1.webm'));
$h2 = $m->terapkan_potongan($m->path_tulis('R1.webm'), $kode, 2, $dasar . 'p2', true, 6, true);
cek('spool potongan ada di SSD', $h2['hasil'] === 'ditunda' && is_dir($ssd . '_spool/' . $kode));
$h1 = $m->terapkan_potongan($m->path_tulis('R1.webm'), $kode, 1, $dasar . 'p1', false, 4, true);
cek('potongan tersambung urut', file_get_contents($ssd . 'R1.webm') === 'AAABBBCCC' && $h1['selesai'] === true);
$m->hapus_spool($kode);

// ---- pembacaan
tulis($hdd . 'LAMA.webm', 'lama');
cek('berkas lama di HDD tetap terbaca', $m->path_berkas(baris('LAMA.webm')) === $hdd . 'LAMA.webm');
cek('berkas baru terbaca dari SSD', $m->path_berkas(baris('R1.webm')) === $ssd . 'R1.webm');
cek('sambungan berkas HDD tetap di HDD', $m->path_tulis('LAMA.webm') === $hdd . 'LAMA.webm');

// ---- pemindahan
$waktu_rekam = time() - 7200;
touch($ssd . 'R1.webm', $waktu_rekam);
tulis($ssd . 'BARU.webm', 'x', 10);
tulis($ssd . 'REKAM.webm', 'y');
tulis($ssd . 'KUNCI.webm', 'z');
tulis($ssd . 'mp4/R1.mp4', 'mp4');
tulis($ssd . 'SAMA.webm', 'sama');   tulis($hdd . 'SAMA.webm', 'sama');
tulis($ssd . 'BEDA.webm', 'versi-a'); tulis($hdd . 'BEDA.webm', 'versi-b');
$m->sibuk = ['rekam.webm' => true];
$m->sesi = ['kunci.webm' => 'KODEKUNCI'];
$m->terkunci = ['KODEKUNCI' => true];
$h = $m->pindahkan_ke_utama();
clearstatcache();

cek('video pindah ke HDD utuh', !is_file($ssd . 'R1.webm') && file_get_contents($hdd . 'R1.webm') === 'AAABBBCCC');
cek('tanggal berkas dipertahankan', filemtime($hdd . 'R1.webm') === $waktu_rekam);
cek('mp4 ikut pindah', is_file($hdd . 'mp4/R1.mp4') && !is_file($ssd . 'mp4/R1.mp4'));
cek('berkas baru disentuh dibiarkan', is_file($ssd . 'BARU.webm'));
cek('yang masih direkam dibiarkan', is_file($ssd . 'REKAM.webm'));
cek('sesi terkunci dibiarkan', is_file($ssd . 'KUNCI.webm'));
cek('sisa salinan identik dibereskan', !is_file($ssd . 'SAMA.webm') && is_file($hdd . 'SAMA.webm'));
cek('isi berbeda tidak ditimpa', file_get_contents($hdd . 'BEDA.webm') === 'versi-b' && is_file($ssd . 'BEDA.webm'));
cek('ringkasan', $h['dipindah'] === 3 && $h['dilewati'] === 3 && $h['konflik'] === 1 && $h['gagal'] === 0);
cek('tidak ada berkas sementara tertinggal', !glob($hdd . '*.tmp'));
cek('setelah pindah dibaca dari HDD', $m->path_berkas(baris('R1.webm')) === $hdd . 'R1.webm');

tulis($ssd . 'STOP.webm', 's');
$h = $m->pindahkan_ke_utama(function () { return false; });
cek('berhenti saat lewat jam pemindahan', $h['dipindah'] === 0 && $h['sisa'] > 0 && is_file($ssd . 'STOP.webm'));

// ---- batal, spool lama, pengaman
tulis($ssd . 'BATAL.webm', 'b'); tulis($hdd . 'BATAL.webm', 'b');
$m->hapus_berkas(baris('BATAL.webm'));
clearstatcache();
cek('batal scan menghapus di kedua tempat', !is_file($ssd . 'BATAL.webm') && !is_file($hdd . 'BATAL.webm'));

tulis($ssd . '_spool/SPOOLSSD000001/status.json', '{}', 90000);
tulis($hdd . '_spool/SPOOLHDD000001/status.json', '{}', 90000);
cek('spool lama dibersihkan di kedua tempat', $m->bersihkan_spool_lama(3600) === 2);

$GLOBALS['setelan']['video_packing_sisa_min_gb'] = 1000000;
cek('SSD hampir penuh: rekaman baru ke HDD', $m->path_tulis('PENUH.webm') === $hdd . 'PENUH.webm');

unset($GLOBALS['setelan']['video_packing_dir_cepat']);
cek('tanpa setelan SSD perilaku lama', $m->path_tulis('X.webm') === $hdd . 'X.webm' && $m->pindahkan_ke_utama()['dipindah'] === 0);

// bersihkan folder sementara buatan uji ini
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dasar, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($dasar);

echo $gagal ? "\n$gagal uji GAGAL\n" : "\nSemua uji lulus\n";
exit($gagal ? 1 : 0);
