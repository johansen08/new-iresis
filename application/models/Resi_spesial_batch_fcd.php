<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * History per batch Upload Resi Spesial + ganti picker satu batch sekaligus
 * (menu "Update Picker Spesial"). Alur: docs/UPDATE_PICKER_SPESIAL.md.
 *
 *  - tblresi_spesial_batch      : satu baris per klik Simpan di Upload Resi Spesial
 *  - tblresi_spesial_batch_resi : resi yang BERHASIL tersimpan di batch itu
 *  - tblresi_spesial_batch_log  : jejak setiap ganti picker
 */
class Resi_spesial_batch_fcd extends CI_Model
{
    const BISA = 'BISA';

    /**
     * Jalankan tanpa halaman error HTML CI (merusak JSON). Gagal = FALSE + log.
     * Dipakai juga saat tabelnya belum ada (Mode Arsip sebelum sinkron malam).
     */
    private function aman(callable $kerja)
    {
        $debug = $this->db->db_debug;
        $this->db->db_debug = FALSE;
        try {
            $hasil = $kerja();
        } catch (Throwable $e) {
            log_message('error', 'Batch resi spesial: ' . $e->getMessage());
            $hasil = FALSE;
        }
        $this->db->db_debug = $debug;

        return $hasil;
    }

    private function kueri($sql, $param = [])
    {
        $q = $this->db->query($sql, $param);
        if ($q === FALSE) {
            $err = $this->db->error();
            throw new RuntimeException($err['message']);
        }

        return $q;
    }

    /** @return int id_batch, atau 0 kalau gagal (upload tetap jalan tanpa history). */
    public function buat_batch($id_pegawaipicker, $status_id, $nama_file, $total_diminta, $id_user)
    {
        return (int) $this->aman(function () use ($id_pegawaipicker, $status_id, $nama_file, $total_diminta, $id_user) {
            $this->kueri(
                'INSERT INTO tblresi_spesial_batch
                    (id_pegawaipicker, id_pegawaipicker_awal, status_performa_id, nama_file, total_diminta, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [(int) $id_pegawaipicker, (int) $id_pegawaipicker, (int) $status_id, (string) $nama_file,
                 (int) $total_diminta, (int) $id_user, date('Y-m-d H:i:s')]
            );

            return $this->db->insert_id();
        });
    }

    public function tambah_resi($id_batch, $id_resi, $noresi)
    {
        return (bool) $this->aman(function () use ($id_batch, $id_resi, $noresi) {
            $this->kueri('INSERT IGNORE INTO tblresi_spesial_batch_resi (id_batch, id_resi, noresi) VALUES (?, ?, ?)',
                [(int) $id_batch, (int) $id_resi, (string) $noresi]);

            return TRUE;
        });
    }

    /**
     * Daftar batch terbaru dulu. Kalau $cari diisi (No Resi persis, nomor batch,
     * nama picker, atau nama file), rentang tanggal diabaikan supaya batch lama
     * tetap ketemu.
     *
     * @return array|FALSE
     */
    public function daftar($dari, $sampai, $cari = '', $batas = 200)
    {
        $where = [];
        $param = [];
        if ($cari !== '') {
            $suka = '%' . $this->db->escape_like_str($cari) . '%';
            $syarat = [
                'p.nama_pegawai LIKE ?',
                'b.nama_file LIKE ?',
                'b.id_batch IN (SELECT id_batch FROM tblresi_spesial_batch_resi WHERE noresi = ?)',
            ];
            $param = [$suka, $suka, $cari];
            if (preg_match('/^#?(\d{1,9})$/', $cari, $m)) {
                $syarat[] = 'b.id_batch = ?';
                $param[] = (int) $m[1];
            }
            $where[] = '(' . implode(' OR ', $syarat) . ')';
        } else {
            $where[] = 'b.created_at >= ? AND b.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $param = [$dari, $sampai];
        }

        $sql = 'SELECT b.id_batch, b.id_pegawaipicker, b.nama_file, b.total_diminta, b.created_at, b.updated_at,
                       p.nama_pegawai, u.name AS dibuat_oleh,
                       COUNT(d.id) AS jumlah_resi,
                       COALESCE(SUM(rab.yangambil_pegawai = b.id_pegawaipicker), 0) AS masih_picker_ini
                  FROM tblresi_spesial_batch b
                  LEFT JOIN tblresi_spesial_batch_resi d ON d.id_batch = b.id_batch
                  LEFT JOIN tblresiambilbarang rab ON rab.id_resi = d.id_resi
                  LEFT JOIN tblpegawai p ON p.kode_pegawai = b.id_pegawaipicker
                  LEFT JOIN tbluser u ON u.id_user = b.created_by
                 WHERE ' . implode(' AND ', $where) . '
                 GROUP BY b.id_batch
                 ORDER BY b.id_batch DESC
                 LIMIT ' . (int) $batas;

        return $this->aman(function () use ($sql, $param) {
            return $this->kueri($sql, $param)->result_array();
        });
    }

    private function baris_batch($id_batch, $kunci = FALSE)
    {
        return $this->kueri(
            'SELECT * FROM tblresi_spesial_batch WHERE id_batch = ?' . ($kunci ? ' FOR UPDATE' : ''),
            [(int) $id_batch]
        )->row_array();
    }

    /**
     * Isi batch beserta nasib tiap resi: `kode` BISA = ikut diubah, selain itu
     * dilewati. Aturan selesai/batal sama dengan menu Update Picker
     * (Picking_fcd::save()).
     */
    private function baris_resi($batch, $kunci = FALSE)
    {
        $rows = $this->kueri(
            'SELECT d.noresi, d.id_resi, rab.id_resiambilbarang, rab.yangambil_pegawai,
                    pr.status_pesanan, pr.batal, p.nama_pegawai
               FROM tblresi_spesial_batch_resi d
               LEFT JOIN tblprintresi pr ON pr.id_printresi = d.id_resi
               LEFT JOIN tblresiambilbarang rab ON rab.id_resi = d.id_resi
               LEFT JOIN tblpegawai p ON p.kode_pegawai = rab.yangambil_pegawai
              WHERE d.id_batch = ?
              ORDER BY d.id' . ($kunci ? ' FOR UPDATE' : ''),
            [(int) $batch['id_batch']]
        )->result_array();

        foreach ($rows as &$r) {
            if (empty($r['id_resiambilbarang'])) {
                $r['kode'] = 'TIDAK_ADA';
                $r['keterangan'] = 'Data picker resi ini sudah tidak ada';
            } elseif ((int) $r['yangambil_pegawai'] !== (int) $batch['id_pegawaipicker']) {
                $r['kode'] = 'PICKER_LAIN';
                $r['keterangan'] = 'Sudah atas nama picker lain';
            } elseif ($r['status_pesanan'] === 'COMPLETED') {
                $r['kode'] = 'SELESAI';
                $r['keterangan'] = 'Pesanan sudah SELESAI';
            } elseif ($r['status_pesanan'] === 'CANCELED' || $r['batal'] == '1') {
                $r['kode'] = 'BATAL';
                $r['keterangan'] = 'Pesanan sudah DIBATALKAN';
            } else {
                $r['kode'] = self::BISA;
                $r['keterangan'] = '';
            }
        }
        unset($r);

        return $rows;
    }

    /** @return array|null|FALSE null = batch tidak ada, FALSE = gagal baca */
    public function detail($id_batch)
    {
        return $this->aman(function () use ($id_batch) {
            $batch = $this->baris_batch($id_batch);
            if (!$batch) {
                return null;
            }

            $riwayat = $this->kueri(
                'SELECT l.changed_at, l.jumlah_diubah, l.jumlah_dilewati, u.name AS oleh,
                        a.nama_pegawai AS dari, z.nama_pegawai AS ke
                   FROM tblresi_spesial_batch_log l
                   LEFT JOIN tbluser u ON u.id_user = l.changed_by
                   LEFT JOIN tblpegawai a ON a.kode_pegawai = l.picker_lama
                   LEFT JOIN tblpegawai z ON z.kode_pegawai = l.picker_baru
                  WHERE l.id_batch = ?
                  ORDER BY l.id_log DESC',
                [(int) $id_batch]
            )->result_array();

            return ['batch' => $batch, 'resi' => $this->baris_resi($batch), 'riwayat' => $riwayat];
        });
    }

    /**
     * Ganti picker semua resi yang masih atas nama picker batch ini. Hanya nama
     * picker yang diubah: tanggal & admin scan TETAP, supaya hitungan per hari
     * (bonus picker, laporan resi spesial) tidak pindah ke hari koreksi.
     *
     * $picker_lama = picker yang dilihat admin di layar; kalau batch sudah diubah
     * orang lain sejak itu, ditolak.
     *
     * @return array ['ok' => bool, 'pesan' => string, 'diubah' => int, 'dilewati' => int]
     */
    public function ganti_picker($id_batch, $picker_lama, $picker_baru, $id_user)
    {
        $tolak = function ($pesan) {
            return ['ok' => FALSE, 'pesan' => $pesan, 'diubah' => 0, 'dilewati' => 0];
        };

        $hasil = $this->aman(function () use ($id_batch, $picker_lama, $picker_baru, $id_user, $tolak) {
            $this->db->trans_begin();
            try {
                $batch = $this->baris_batch($id_batch, TRUE);
                if (!$batch) {
                    $this->db->trans_rollback();
                    return $tolak('Batch tidak ditemukan');
                }
                if ((int) $batch['id_pegawaipicker'] !== (int) $picker_lama) {
                    $this->db->trans_rollback();
                    return $tolak('Picker batch ini baru saja diubah orang lain. Buka ulang batch lalu coba lagi.');
                }
                if ((int) $batch['id_pegawaipicker'] === (int) $picker_baru) {
                    $this->db->trans_rollback();
                    return $tolak('Picker baru sama dengan picker sekarang');
                }

                $resi = $this->baris_resi($batch, TRUE);
                $ids = [];
                foreach ($resi as $r) {
                    if ($r['kode'] === self::BISA) {
                        $ids[] = (int) $r['id_resiambilbarang'];
                    }
                }
                if (!$ids) {
                    $this->db->trans_rollback();
                    return $tolak('Tidak ada resi yang bisa diubah di batch ini');
                }

                foreach (array_chunk($ids, 500) as $potongan) {
                    $this->kueri(
                        'UPDATE tblresiambilbarang SET yangambil_pegawai = ?
                          WHERE id_resiambilbarang IN (' . implode(',', $potongan) . ')',
                        [(int) $picker_baru]
                    );
                }

                $sekarang = date('Y-m-d H:i:s');
                $dilewati = count($resi) - count($ids);
                $this->kueri('UPDATE tblresi_spesial_batch SET id_pegawaipicker = ?, updated_by = ?, updated_at = ? WHERE id_batch = ?',
                    [(int) $picker_baru, (int) $id_user, $sekarang, (int) $id_batch]);
                $this->kueri(
                    'INSERT INTO tblresi_spesial_batch_log
                        (id_batch, picker_lama, picker_baru, jumlah_diubah, jumlah_dilewati, changed_by, changed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [(int) $id_batch, (int) $batch['id_pegawaipicker'], (int) $picker_baru, count($ids), $dilewati, (int) $id_user, $sekarang]
                );

                if ($this->db->trans_status() === FALSE) {
                    $this->db->trans_rollback();
                    return $tolak('Gagal menyimpan ke database. Tidak ada yang diubah.');
                }
                $this->db->trans_commit();

                return ['ok' => TRUE, 'pesan' => '', 'diubah' => count($ids), 'dilewati' => $dilewati];
            } catch (Throwable $e) {
                $this->db->trans_rollback();
                throw $e;
            }
        });

        return $hasil ?: $tolak('Gagal menyimpan ke database. Tidak ada yang diubah.');
    }
}
