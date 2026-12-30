<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Menu Laporan -> "Bonus Tahunan". Halaman TIDAK menghitung dari database:
 * ia membaca snapshot berkas yang dibuat Bonus_tahunan_gen (lihat
 * docs/BONUS_TAHUNAN.md), sehingga tampilan cepat dan scan operasional tidak
 * terganggu. Model ini tidak menulis apa pun ke database.
 */
class Bonus_tahunan_fcd extends CI_Model
{
    const TAHUN_AWAL = 2026;

    public function folder($tahun = null)
    {
        $d = APPPATH . 'cache/bonus_tahunan';
        return $tahun === null ? $d : $d . '/' . (int) $tahun;
    }

    public function daftar_tahun()
    {
        $t = array();
        for ($y = max(self::TAHUN_AWAL, (int) date('Y')); $y >= self::TAHUN_AWAL; $y--) {
            $t[] = $y;
        }
        return $t;
    }

    /** Folder putaran yang sedang dipakai, atau NULL bila belum pernah diproses. */
    public function aktif($tahun)
    {
        $penunjuk = $this->folder($tahun) . '/aktif.txt';
        if (!is_file($penunjuk)) {
            return null;
        }
        $d = $this->folder($tahun) . '/' . basename(trim(file_get_contents($penunjuk)));
        // Snapshot dari sebelum ada potongan kesalahan dianggap belum diproses.
        return is_file($d . '/rekap.json') && is_file($d . '/kesalahan.tsv') ? $d : null;
    }

    public function rekap($tahun)
    {
        $d = $this->aktif($tahun);
        if ($d === null) {
            return null;
        }
        return json_decode(file_get_contents($d . '/rekap.json'), TRUE);
    }

    /** Berkas Excel snapshot aktif (lengkap|rekap|bulan): [path, nama unduhan] atau NULL. */
    public function berkas_excel($tahun, $jenis)
    {
        $this->load->library('bonus_tahunan_gen');
        $d = $this->aktif($tahun);
        if ($jenis === 'bulan') {
            $nama = Bonus_tahunan_gen::nama_berkas_bulan((int) $tahun);
            if ($d !== null && !is_file("$d/$nama")) {
                try {
                    $this->bonus_tahunan_gen->excel_rekap_bulan($this->rekap($tahun), "$d/$nama");
                } catch (Exception $e) {
                    log_message('error', 'Bonus tahunan, berkas per bulan: ' . $e->getMessage());
                }
            }
        } else {
            $nama = Bonus_tahunan_gen::nama_berkas((int) $tahun, $jenis === 'rekap');
        }
        return ($d !== null && is_file("$d/$nama")) ? array("$d/$nama", $nama) : null;
    }

    public function info_berkas($tahun)
    {
        $out = array();
        foreach (array('lengkap', 'rekap', 'bulan') as $k) {
            $b = $this->berkas_excel($tahun, $k);
            $out[$k] = $b ? array('nama' => $b[1], 'ukuran' => filesize($b[0])) : null;
        }
        return $out;
    }

    // ---------------------------------------------------------------- proses

    private function berkas_kunci()
    {
        if (!is_dir($this->folder())) {
            mkdir($this->folder(), 0775, TRUE);
        }
        return $this->folder() . '/proses.lock';
    }

    /** TRUE bila ada proses (tahun mana pun) yang sedang memegang kunci. */
    public function sedang_jalan()
    {
        $f = fopen($this->berkas_kunci(), 'c');
        $bebas = flock($f, LOCK_EX | LOCK_NB);
        if ($bebas) {
            flock($f, LOCK_UN);
        }
        fclose($f);
        return !$bebas;
    }

    private function tulis_status($tahun, array $isi)
    {
        if (!is_dir($this->folder($tahun))) {
            mkdir($this->folder($tahun), 0775, TRUE);
        }
        @file_put_contents($this->folder($tahun) . '/status.json', json_encode($isi), LOCK_EX);
    }

    public function status($tahun)
    {
        $f = $this->folder($tahun) . '/status.json';
        $s = is_file($f) ? json_decode((string) file_get_contents($f), TRUE) : null;
        if (!$s) {
            return array('status' => 'kosong');
        }
        // "menunggu" = sudah diminta, proses CLI belum sempat mengambil kunci.
        $umur = time() - (int) $s['diperbarui'];
        if (($s['status'] === 'jalan' && !$this->sedang_jalan()) || ($s['status'] === 'menunggu' && $umur > 60 && !$this->sedang_jalan())) {
            $s['status'] = 'gagal';
            $s['pesan'] = 'Proses berhenti sebelum selesai. Silakan jalankan ulang.';
        }
        $s['detik'] = ($s['status'] === 'selesai' ? (int) $s['diperbarui'] : time()) - (int) $s['mulai'];
        return $s;
    }

    /** Menjalankan `php index.php cron bonus_tahunan <tahun>` di latar. */
    public function mulai_proses($tahun)
    {
        if ($this->sedang_jalan()) {
            return 'Proses lain masih berjalan. Tunggu sampai selesai.';
        }
        $this->config->load('bonus_tahunan', TRUE);
        $php = $this->config->item('php_cli', 'bonus_tahunan');
        if (!is_file($php)) {
            return 'PHP CLI tidak ditemukan di ' . $php . ' (atur di config/bonus_tahunan.php).';
        }
        $this->tulis_status($tahun, array('status' => 'menunggu', 'persen' => 0, 'tahap' => 'Menunggu proses dimulai',
            'mulai' => time(), 'diperbarui' => time()));

        $arg = '"' . str_replace('/', '\\', $php) . '" "' . FCPATH . 'index.php" cron bonus_tahunan ' . (int) $tahun;
        if (stripos(PHP_OS, 'WIN') === 0) {
            pclose(popen('start "" /B /BELOWNORMAL ' . $arg . ' > NUL 2>&1', 'r'));
        } else {
            exec('nice ' . $arg . ' > /dev/null 2>&1 &');
        }
        return null;
    }

    /** Isi proses: dipanggil HANYA dari CLI / cron. */
    public function proses($tahun)
    {
        $tahun = (int) $tahun;
        $kunci = fopen($this->berkas_kunci(), 'c');
        if (!flock($kunci, LOCK_EX | LOCK_NB)) {
            return 'Proses lain masih berjalan.';
        }

        ini_set('memory_limit', '2048M');
        set_time_limit(0);
        ignore_user_abort(TRUE);
        $mulai = time();
        $putaran = date('Ymd_His');
        $dir = $this->folder($tahun) . '/' . $putaran;
        $persen = -1;
        $lapor = function ($p, $tahap) use ($tahun, $mulai, &$persen) {
            if ($p === $persen) {
                return;
            }
            $persen = $p;
            $this->tulis_status($tahun, array('status' => 'jalan', 'persen' => $p, 'tahap' => $tahap, 'mulai' => $mulai, 'diperbarui' => time()));
        };

        try {
            $lapor(0, 'Menyiapkan');
            if (!mkdir($dir, 0775, TRUE)) {
                throw new RuntimeException('Folder kerja tidak bisa dibuat.');
            }
            require_once APPPATH . 'config/secrets_load.php';
            $this->config->load('arsip', TRUE);
            $this->load->library('bonus_tahunan_gen');
            $this->bonus_tahunan_gen->jalankan($tahun, array(
                'hostname' => $this->db->hostname,
                'username' => $this->db->username,
                'password' => $this->db->password,
                'db_prod'  => iresis_secret('bonus_db_prod', $this->db->database),
                'db_arsip' => $this->config->item('db_arsip', 'arsip'),
            ), $dir, $lapor);

            file_put_contents($this->folder($tahun) . '/aktif.txt', $putaran, LOCK_EX);
            $this->buang_putaran_lama($tahun, $putaran);
            $this->tulis_status($tahun, array('status' => 'selesai', 'persen' => 100, 'tahap' => 'Selesai', 'mulai' => $mulai, 'diperbarui' => time()));
            $pesan = null;
        } catch (\Throwable $e) {
            log_message('error', 'bonus_tahunan: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->hapus_folder($dir);
            $pesan = $e->getMessage();
            $this->tulis_status($tahun, array('status' => 'gagal', 'persen' => max(0, $persen), 'tahap' => 'Gagal', 'pesan' => $pesan,
                'mulai' => $mulai, 'diperbarui' => time()));
        }
        flock($kunci, LOCK_UN);
        fclose($kunci);
        return $pesan;
    }

    /** Hanya berkas cache buatan menu ini; berkas yang sedang diunduh dibiarkan. */
    private function buang_putaran_lama($tahun, $dipakai)
    {
        foreach (glob($this->folder($tahun) . '/*', GLOB_ONLYDIR) as $d) {
            if (basename($d) !== $dipakai && preg_match('/^\d{8}_\d{6}$/', basename($d))) {
                $this->hapus_folder($d);
            }
        }
    }

    private function hapus_folder($d)
    {
        foreach (glob($d . '/*') as $f) {
            @unlink($f);
        }
        @rmdir($d);
    }

    // ------------------------------------------------------------- kesalahan

    /** Satu halaman daftar kesalahan. $f: bulan, jenis, tipe[], orang[], dipotong (''|YA|TIDAK), q. */
    public function kesalahan($tahun, array $f, $halaman, $per)
    {
        $d = $this->aktif($tahun);
        if ($d === null) {
            return null;
        }
        $orang = array_flip($f['orang']);
        $tipe = array_flip($f['tipe']);
        $lewati = ($halaman - 1) * $per;
        $semua = 0;
        $cocok = 0;
        $baris = array();
        $h = fopen($d . '/kesalahan.tsv', 'rb');
        while (($l = fgets($h)) !== FALSE) {
            $semua++;
            $v = explode("\t", rtrim($l, "\n"));
            if (($f['bulan'] && (int) $v[1] !== $f['bulan'])
                || ($f['jenis'] !== '' && $v[5] !== $f['jenis'])
                || ($tipe && !isset($tipe[$v[6]]))
                || ($orang && !isset($orang[$v[7] . '|' . $v[8]]))
                || ($f['dipotong'] !== '' && $v[10] !== $f['dipotong'])
                || ($f['q'] !== '' && stripos($v[2] . "\t" . $v[3] . "\t" . $v[4], $f['q']) === FALSE)) {
                continue;
            }
            if ($cocok >= $lewati && count($baris) < $per) {
                $baris[] = $v;
            }
            $cocok++;
        }
        fclose($h);
        return array('baris' => $baris, 'total' => $cocok, 'semua' => $semua);
    }

    // ---------------------------------------------------------------- detail

    /**
     * Satu halaman DETAIL dari berkas bulan terpilih.
     *
     * $f: bulan (1-12), orang (array "NAMA|ABSEN"), peran (''|pick|pack),
     * status_pick[], status_pack[], hitung[] (pick|pack|tidak), sku (''|1|multi),
     * dari, sampai (yyyy-mm-dd), q (no resi / pesanan / SKU).
     */
    public function detail($tahun, array $f, $halaman, $per)
    {
        $d = $this->aktif($tahun);
        $rekap = $this->rekap($tahun);
        if ($d === null) {
            return null;
        }
        $m = min(12, max(1, (int) $f['bulan']));
        $semua = (int) $rekap['jumlah_detail'][$m - 1];
        $orang = array_flip($f['orang']);
        $sp = array_flip($f['status_pick']);
        $sk = array_flip($f['status_pack']);
        $hit = array_flip($f['hitung']);
        $q = $f['q'];
        $saring = $orang || $sp || $sk || $hit || $f['sku'] !== '' || $f['dari'] !== '' || $f['sampai'] !== '' || $q !== '';

        $lewati = ($halaman - 1) * $per;
        $cocok = 0;
        $baris = array();
        $h = fopen(sprintf('%s/detail_%02d.tsv', $d, $m), 'rb');
        while (($l = fgets($h)) !== FALSE) {
            if (!$saring) {
                if ($cocok++ < $lewati) {
                    continue;
                }
                $baris[] = explode("\t", rtrim($l, "\n"));
                if (count($baris) >= $per) {
                    break;
                }
                continue;
            }
            if ($q !== '' && stripos($l, $q) === FALSE) {
                continue;
            }
            $v = explode("\t", rtrim($l, "\n"));
            if ($q !== '' && stripos($v[1] . "\t" . $v[2] . "\t" . $v[3], $q) === FALSE) {
                continue;
            }
            $tgl = substr($v[0], 0, 10);
            if (($f['dari'] !== '' && $tgl < $f['dari']) || ($f['sampai'] !== '' && $tgl > $f['sampai'])) {
                continue;
            }
            if (($f['sku'] === '1' && $v[4] !== '1') || ($f['sku'] === 'multi' && (int) $v[4] < 2)) {
                continue;
            }
            if ($orang) {
                $di_pick = $f['peran'] !== 'pack' && isset($orang[$v[7] . '|' . $v[8]]);
                $di_pack = $f['peran'] !== 'pick' && isset($orang[$v[11] . '|' . $v[12]]);
                if (!$di_pick && !$di_pack) {
                    continue;
                }
            }
            if (($sp && !isset($sp[$v[9]])) || ($sk && !isset($sk[$v[13]]))) {
                continue;
            }
            if ($hit) {
                // Bila orang dipilih, "dihitung" dinilai pada meja tempat orang itu scan.
                $ya_pick = $v[14] === 'YA' && (!$orang || $di_pick);
                $ya_pack = $v[15] === 'YA' && (!$orang || $di_pack);
                if (!((isset($hit['pick']) && $ya_pick) || (isset($hit['pack']) && $ya_pack) || (isset($hit['tidak']) && !$ya_pick && !$ya_pack))) {
                    continue;
                }
            }
            if ($cocok >= $lewati && count($baris) < $per) {
                $baris[] = $v;
            }
            $cocok++;
        }
        fclose($h);

        return array('baris' => $baris, 'total' => $saring ? $cocok : $semua, 'semua' => $semua, 'bulan' => $m);
    }
}
