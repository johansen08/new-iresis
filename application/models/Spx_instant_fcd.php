<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM RESI > Input SPX Instant (docs/SPX_INSTANT.md).
 *
 * Pesanan SPX Instant sengaja belum diambil resinya supaya kurir tidak langsung menjemput, jadi pesanan itu
 * tidak ada di laporan Jubelio dan tidak masuk iresis lewat upload. Menu ini mengambil pesanannya langsung
 * dari Jubelio berdasarkan no pesanan, lalu menyimpannya dengan resi sementara INSTANT-YYYYMMDDHHMMSS lewat
 * Receipt_fcd::insert_receipt() (jalur yang sama dengan upload resi). Begitu resi asli diambil dan muncul di
 * upload otomatis, Receipt_fcd::ganti_resi_instant() menggantinya di tempat.
 */
class Spx_instant_fcd extends CI_Model
{
    const AWALAN = 'INSTANT-';

    public function __construct()
    {
        parent::__construct();
        $this->load->model('Receipt_fcd');
    }

    /**
     * Ambil pesanan dari Jubelio dan simpan dengan resi sementara.
     *
     * @return array {ok: bool, kode: 'ok'|'dobel'|'gagal', message, no_pesanan?, noresi?, sku?: [[sku, qty]]}
     */
    public function tambah($input, $id_user, $nama_user)
    {
        $no = trim((string) $input);
        if ($no === '') {
            return $this->gagal('Scan no pesanan dulu.');
        }
        if (!$this->db->table_exists('tblspx_instant')) {
            return $this->gagal('Tabel belum siap; muat ulang halaman lalu coba lagi.');
        }

        try {
            $this->load->library('Jubelio_stok');
            $p = $this->jubelio_stok->pesanan_untuk_iresis($no);
        } catch (RuntimeException $e) {
            return $this->gagal($e->getMessage());
        }

        // Kunci per no pesanan: dua scan bersamaan (dua PC, atau klik ganda) tidak boleh sama-sama lolos
        // pemeriksaan dobel di bawah lalu membuat dua resi INSTANT- untuk pesanan yang sama.
        $kunci = 'spx_instant_' . md5(strtoupper($p['no_pesanan']));
        $dapat = $this->db->query('SELECT GET_LOCK(?, 10) AS k', array($kunci))->row();
        if (!$dapat || (int) $dapat->k !== 1) {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' sedang diproses scan lain. Tunggu sebentar lalu cek daftar di bawah.', $p['no_pesanan']);
        }
        try {
            return $this->simpan_terkunci($p, $id_user, $nama_user);
        } finally {
            $this->db->query('DO RELEASE_LOCK(?)', array($kunci));
        }
    }

    /** Bagian tambah() yang harus berjalan di bawah kunci no pesanan. */
    private function simpan_terkunci(array $p, $id_user, $nama_user)
    {
        // Sudah pernah diinput / sudah ada di iresis dengan resi apa pun.
        $ada = $this->db->select('t.noresi')->from('tbldetailprintresi d')
            ->join('tblprintresi t', 't.id_printresi = d.id_resi')
            ->where('d.no_pesanan', $p['no_pesanan'])->limit(1)->get()->row();
        if ($ada) {
            return array('ok' => false, 'kode' => 'dobel', 'no_pesanan' => $p['no_pesanan'], 'noresi' => $ada->noresi,
                'message' => 'Pesanan ' . $p['no_pesanan'] . ' sudah ada di iresis dengan resi ' . $ada->noresi . '.');
        }
        if ($p['tracking_no'] !== '') {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' sudah punya resi asli (' . $p['tracking_no']
                . '). Tidak perlu resi sementara; tunggu upload otomatis atau upload manual.', $p['no_pesanan']);
        }
        if ($p['status'] !== 'PROCESSING') {
            return $this->gagal('Status pesanan ' . $p['no_pesanan'] . ' di Jubelio adalah ' . ($p['status'] ?: '(kosong)')
                . '; hanya pesanan PROCESSING yang bisa dibuat resi sementara.', $p['no_pesanan']);
        }
        if (stripos($p['kurir'], 'instant') === false) {
            return $this->gagal('Kurir pesanan ' . $p['no_pesanan'] . ' adalah "' . $p['kurir'] . '", bukan Instant.', $p['no_pesanan']);
        }
        if (!$p['rows']) {
            return $this->gagal('Pesanan ' . $p['no_pesanan'] . ' tidak punya rincian SKU di Jubelio.', $p['no_pesanan']);
        }

        // Resi sementara: INSTANT-TANGGALJAMMENITDETIK; bila detik itu sudah terpakai, maju satu detik.
        $t = time();
        do {
            $noresi = self::AWALAN . date('YmdHis', $t++);
        } while ($this->db->where('noresi', $noresi)->count_all_results('tblprintresi') > 0);

        $rows = array();
        $sku = array();
        foreach ($p['rows'] as $r) {
            $r['B'] = $noresi;
            $rows[] = $r;
            $sku[] = array($r['P'], (int) $r['Q']);
        }

        $hasil = $this->Receipt_fcd->insert_receipt($rows, $id_user);
        $baru = $this->db->select('id_printresi')->get_where('tblprintresi', array('noresi' => $noresi))->row();
        if (!$baru || strpos((string) $hasil, 'Error') === 0) {
            log_message('error', 'SPX Instant: gagal menyimpan ' . $p['no_pesanan'] . ' sebagai ' . $noresi . ': ' . $hasil);
            return $this->gagal('Gagal menyimpan pesanan ke iresis: ' . $hasil, $p['no_pesanan']);
        }

        $this->db->insert('tblspx_instant', array(
            'no_pesanan'     => $p['no_pesanan'],
            'noresi_instant' => $noresi,
            'id_printresi'   => $baru->id_printresi,
            'dibuat_oleh'    => (int) $id_user,
            'dibuat_nama'    => mb_substr((string) $nama_user, 0, 100),
            'dibuat_at'      => date('Y-m-d H:i:s'),
        ));

        return array('ok' => true, 'kode' => 'ok', 'no_pesanan' => $p['no_pesanan'], 'noresi' => $noresi, 'sku' => $sku,
            'message' => 'Pesanan masuk dengan resi sementara ' . $noresi . '.');
    }

    // ------------------------------------------------------------------ sinkron terjadwal

    /** Pesanan yang resinya tak kunjung muncul dibiarkan setelah sekian hari (tetap tampil di menu, tidak ditanyakan ke Jubelio lagi). */
    const BATAS_HARI_MENUNGGU = 14;
    /** Berkas video yang masih bernama INSTANT- dicari sejauh ini ke belakang. */
    const BATAS_HARI_VIDEO = 45;

    /**
     * Sinkron terjadwal (Cron::sinkron_resi_instant). Dua tahap:
     *  A. tiap pesanan di tblspx_instant yang belum berganti resi ditanyakan ke Jubelio. Resi asli sudah ada ->
     *     resi diganti di tempat (Receipt_fcd::terapkan_ganti_resi_instant), lalu SELURUH data pesanan
     *     (status, tanggal, picklist, SKU) diperbarui lewat insert_receipt(). Belum ada -> status/tanggal tetap
     *     diperbarui (mis. pesanan dibatalkan) dengan resi sementara.
     *  B. berkas video yang masih bernama INSTANT- (resinya sudah berganti, oleh tahap A atau oleh unggahan)
     *     diganti namanya di disk dan di tblvideopacking (noresi, nama_file, mp4_nama_file, path_simpan; prod dan arsip).
     *
     * @param callable|null $catat fn(string $baris) untuk log
     * @return array hitungan per hasil
     */
    public function sinkron($catat = null)
    {
        $catat = $catat ?: function () {};
        $h = array('dicek' => 0, 'diganti' => 0, 'diperbarui' => 0, 'menunggu' => 0, 'ditunda' => 0, 'gagal' => 0,
                   'video_diganti' => 0, 'video_ditunda' => 0, 'video_gagal' => 0);
        if (!$this->db->table_exists('tblspx_instant')) {
            return $h;
        }

        // ---- Tahap A
        $tunggu = $this->db->select('id_instant, no_pesanan, noresi_instant, id_printresi')
            ->where('diganti_at IS NULL', null, false)
            ->where('dibuat_at >=', date('Y-m-d H:i:s', time() - self::BATAS_HARI_MENUNGGU * 86400))
            ->order_by('id_instant', 'ASC')->limit(100)->get('tblspx_instant')->result_array();
        if ($tunggu) {
            $this->load->library('Jubelio_stok');
        }
        foreach ($tunggu as $m) {
            $h['dicek']++;
            try {
                $p = $this->jubelio_stok->pesanan_untuk_iresis($m['no_pesanan']);
            } catch (RuntimeException $e) {
                $h['gagal']++;
                $catat($m['no_pesanan'] . ': Jubelio gagal — ' . $e->getMessage());
                if ($e->getCode() === Jubelio_stok::KODE_OFFLINE) {
                    break; // Jubelio tak terjangkau: sisanya percuma dicoba
                }
                continue;
            }
            $resi = $p['tracking_no'];
            if ($resi === '') {
                // Belum ada resi asli: segarkan status/tanggal pada resi sementara.
                $rows = array();
                foreach ($p['rows'] as $r) {
                    $r['B'] = $m['noresi_instant'];
                    $rows[] = $r;
                }
                if ($rows) {
                    $this->Receipt_fcd->insert_receipt($rows, '0');
                }
                $h['menunggu']++;
                continue;
            }
            if (stripos($resi, self::AWALAN) === 0) {
                $h['gagal']++;
                $catat($m['no_pesanan'] . ': resi dari Jubelio berawalan INSTANT- (' . $resi . '), dilewati.');
                continue;
            }
            // Jangan mengganti resi paket yang sedang direkam / baru dibuka packer.
            if ($this->db->where(array('noresi' => $m['noresi_instant'], 'status' => 'MEREKAM'))->count_all_results('tblvideopacking') > 0) {
                $h['ditunda']++;
                $catat($m['no_pesanan'] . ': masih ada rekaman video berjalan untuk ' . $m['noresi_instant'] . ', ditunda.');
                continue;
            }
            if ($this->db->where('noresi', $resi)->count_all_results('tblprintresi') > 0) {
                $h['gagal']++;
                $catat($m['no_pesanan'] . ': resi asli ' . $resi . ' sudah ada di tblprintresi; ' . $m['noresi_instant'] . ' tidak diganti.');
                continue;
            }
            $this->db->trans_start();
            $ok = $this->Receipt_fcd->terapkan_ganti_resi_instant($m, $resi);
            $this->db->trans_complete();
            if (!$ok || $this->db->trans_status() === FALSE) {
                $h['gagal']++;
                $catat($m['no_pesanan'] . ': gagal mengganti ' . $m['noresi_instant'] . ' -> ' . $resi);
                continue;
            }
            $h['diganti']++;
            $catat($m['no_pesanan'] . ': ' . $m['noresi_instant'] . ' -> ' . $resi);
            $rows = array();
            foreach ($p['rows'] as $r) {
                $r['B'] = $resi;
                $rows[] = $r;
            }
            if ($rows) {
                $hasil = $this->Receipt_fcd->insert_receipt($rows, '0');
                $h['diperbarui']++;
                $catat('  data pesanan diperbarui: ' . $hasil);
            }
        }

        // ---- Tahap B
        $this->sinkron_video($h, $catat);

        return $h;
    }

    /** Tahap B: ganti nama berkas video INSTANT-... mengikuti resi asli. */
    private function sinkron_video(array &$h, callable $catat)
    {
        $kandidat = $this->db->select('id_videopacking, noresi, folder, nama_file, mp4_nama_file, path_simpan, status, finalisasi, mp4_status, jenis, selesai_at')
            ->where('mulai_at >=', date('Y-m-d H:i:s', time() - self::BATAS_HARI_VIDEO * 86400))
            ->group_start()->like('nama_file', self::AWALAN, 'after')->or_like('mp4_nama_file', self::AWALAN, 'after')->group_end()
            ->order_by('id_videopacking', 'ASC')->limit(200)->get('tblvideopacking')->result();
        if (!$kandidat) {
            return;
        }
        $this->load->model('Video_packing_fcd');
        $v = $this->Video_packing_fcd;
        $peta = array(); // INSTANT-xxx => resi asli (atau null)
        foreach ($kandidat as $r) {
            if ($r->jenis === 'RETUR' || !preg_match('/^(INSTANT-\d{14})(.*)$/', (string) ($r->nama_file !== '' ? $r->nama_file : $r->mp4_nama_file), $mm)) {
                continue;
            }
            $instant = $mm[1];
            if (!array_key_exists($instant, $peta)) {
                $b = $this->db->select('noresi_asli')->where('diganti_at IS NOT NULL', null, false)
                    ->get_where('tblspx_instant', array('noresi_instant' => $instant))->row();
                $peta[$instant] = $b ? $b->noresi_asli : null;
            }
            $asli = $peta[$instant];
            if ($asli === null) {
                continue; // resinya belum berganti
            }
            // Baru selesai direkam: biarkan finalisasi/konversi MP4 (cron tiap menit) lewat dulu.
            $baru_selesai = !empty($r->selesai_at) && (time() - strtotime($r->selesai_at)) < 600;
            if ($r->status === 'MEREKAM' || $baru_selesai || $r->finalisasi === 'PROSES' || in_array($r->mp4_status, array('ANTRI', 'PROSES'), true)) {
                $h['video_ditunda']++;
                continue;
            }
            $dasar = preg_replace('/\.webm$/i', '', (string) $v->nama_file_untuk($asli, 1));
            if ($dasar === '') {
                $h['video_gagal']++;
                $catat('video #' . $r->id_videopacking . ': resi ' . $asli . ' tidak menyisakan nama berkas yang aman.');
                continue;
            }
            $baru_webm = $r->nama_file !== '' ? $dasar . substr($r->nama_file, strlen($instant)) : '';
            $baru_mp4  = $r->mp4_nama_file ? $dasar . substr($r->mp4_nama_file, strlen($instant)) : '';
            $err = $this->ganti_berkas_video($r, $asli, $baru_webm, $baru_mp4);
            if ($err === '') {
                $h['video_diganti']++;
                $catat('video #' . $r->id_videopacking . ': ' . $r->nama_file . ' -> ' . $baru_webm);
            } else {
                $h['video_gagal']++;
                $catat('video #' . $r->id_videopacking . ' GAGAL: ' . $err);
            }
        }
    }

    /**
     * Ganti nama berkas satu rekaman di disk (folder cepat, folder utama, path_simpan, subfolder mp4) lalu
     * DB (prod dan arsip). Gagal di tengah jalan = semua yang sudah berganti dikembalikan.
     *
     * @return string '' bila berhasil, selain itu pesan kegagalan
     */
    private function ganti_berkas_video($r, $resi_asli, $baru_webm, $baru_mp4)
    {
        $v = $this->Video_packing_fcd;
        $akar = array_values(array_unique(array_filter(array($v->root_cepat(), $v->root_upload()))));
        $folder = (string) $r->folder === '' ? '' : $r->folder . '/';

        // pasangan [lama, baru] untuk berkas yang benar-benar ada
        $ops = array();
        $tambah = function ($lama, $baru) use (&$ops) {
            $lama = str_replace('\\', '/', $lama);
            $baru = str_replace('\\', '/', $baru);
            if ($lama !== $baru && is_file($lama)) {
                $ops[$lama] = $baru;
            }
        };
        if ($baru_webm !== '') {
            foreach ($akar as $a) {
                $tambah($a . $folder . $r->nama_file, $a . $folder . $baru_webm);
            }
            if (!empty($r->path_simpan) && basename($r->path_simpan) === $r->nama_file) {
                $tambah($r->path_simpan, dirname($r->path_simpan) . '/' . $baru_webm);
            }
        }
        if ($baru_mp4 !== '') {
            foreach ($akar as $a) {
                $tambah($a . Video_packing_fcd::SUBFOLDER_MP4 . '/' . $r->mp4_nama_file, $a . Video_packing_fcd::SUBFOLDER_MP4 . '/' . $baru_mp4);
            }
        }
        foreach ($ops as $lama => $baru) {
            if (file_exists($baru)) {
                return 'berkas tujuan sudah ada: ' . $baru;
            }
        }
        $selesai = array();
        foreach ($ops as $lama => $baru) {
            if (!@rename($lama, $baru)) {
                foreach (array_reverse($selesai, true) as $l => $b) {
                    @rename($b, $l);
                }
                return 'gagal mengganti nama berkas ' . $lama;
            }
            $selesai[$lama] = $baru;
        }

        // DB: prod dan arsip
        $set = array('noresi' => $resi_asli);
        if ($baru_webm !== '') {
            $set['nama_file'] = $baru_webm;
            if (!empty($r->path_simpan) && basename($r->path_simpan) === $r->nama_file) {
                $set['path_simpan'] = dirname($r->path_simpan) . '/' . $baru_webm;
            }
        }
        if ($baru_mp4 !== '') {
            $set['mp4_nama_file'] = $baru_mp4;
        }
        $debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        $pesan = '';
        $terubah = array();
        $arsip = $this->db_arsip();
        foreach (array_filter(array($this->db->database, $arsip)) as $nama_db) {
            $kolom = array();
            $nilai = array();
            foreach ($set as $k => $val) {
                $kolom[] = "`{$k}` = ?";
                $nilai[] = $val;
            }
            $nilai[] = (int) $r->id_videopacking;
            // arsip belum tentu memuat baris ini (belum tersalin): tidak dianggap kegagalan.
            // PHP 8.1+ melempar mysqli_sql_exception untuk galat query (mis. hak akses) sebelum CI sempat
            // mengembalikan FALSE, jadi keduanya ditangkap.
            try {
                $ok = $this->db->query("UPDATE `{$nama_db}`.`tblvideopacking` SET " . implode(', ', $kolom) . ' WHERE id_videopacking = ?', $nilai);
                if (!$ok) {
                    $e = $this->db->error();
                    $pesan = $nama_db . ': ' . $e['code'] . ' ' . $e['message'];
                }
            } catch (\Throwable $ex) {
                $pesan = $nama_db . ': ' . $ex->getMessage();
            }
            if ($pesan !== '') {
                break;
            }
            $terubah[] = $nama_db;
        }
        $this->db->db_debug = $debug;
        if ($pesan !== '') {
            // kembalikan berkas; baris DB yang sempat berubah dikembalikan juga
            foreach (array_reverse($selesai, true) as $l => $b) {
                @rename($b, $l);
            }
            $balik = array('noresi' => $r->noresi, 'nama_file' => $r->nama_file, 'mp4_nama_file' => $r->mp4_nama_file, 'path_simpan' => $r->path_simpan);
            foreach ($terubah as $nama_db) {
                try {
                    $this->db->update("{$nama_db}.tblvideopacking", $balik, array('id_videopacking' => (int) $r->id_videopacking));
                } catch (\Throwable $ex) {
                    log_message('error', 'SPX Instant: gagal mengembalikan ' . $nama_db . ' #' . $r->id_videopacking . ': ' . $ex->getMessage());
                }
            }
            return 'DB gagal diperbarui (' . $pesan . '), berkas dikembalikan.';
        }
        return '';
    }

    private function db_arsip()
    {
        $this->config->load('arsip', TRUE);
        return (string) $this->config->item('db_arsip', 'arsip');
    }

    /** Daftar input terbaru + status pesanan di iresis sekarang. */
    public function daftar($batas = 200)
    {
        return $this->db->select("s.no_pesanan, s.noresi_instant, s.noresi_asli, s.dibuat_nama, s.dibuat_at, s.diganti_at,
                t.status_pesanan, (SELECT GROUP_CONCAT(CONCAT(d.sku, ' x', d.jumlah) SEPARATOR ', ')
                                   FROM tbldetailprintresi d WHERE d.id_resi = s.id_printresi) AS sku", false)
            ->from('tblspx_instant s')
            ->join('tblprintresi t', 't.id_printresi = s.id_printresi', 'left')
            ->order_by('s.id_instant', 'DESC')->limit((int) $batas)->get()->result_array();
    }

    private function gagal($pesan, $no_pesanan = '')
    {
        return array('ok' => false, 'kode' => 'gagal', 'message' => $pesan, 'no_pesanan' => $no_pesanan);
    }
}
