<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * TIM CS > Scan Resi Kurangan: scan resi paket yang kurang, daftar + edit + hapus
 * (soft-delete) kalau salah scan. Aturan dan data: docs/SCAN_RESI_KURANGAN.md.
 */
class Scan_resi_kurangan extends MY_Controller
{
    const URI = 'scan-resi-kurangan';

    public function __construct()
    {
        parent::__construct();
        $this->load->model('scan_resi_kurangan_fcd');
    }

    /** Role user harus punya akses ke menu (sidebar saja tidak cukup untuk endpoint POST). */
    private function boleh()
    {
        $role = isset($this->data['user']['hakakses']) ? $this->data['user']['hakakses'] : null;
        if ($role === null || $role === '') {
            return false;
        }
        $menu = $this->db->order_by('id', 'ASC')->limit(1)->get_where('menu', ['uri' => self::URI])->row();
        if (!$menu) {
            return false;
        }
        return $this->db->where(['menuid' => $menu->id, 'roleid' => $role])->count_all_results('roleaccess') > 0;
    }

    /** Penjaga bersama semua endpoint POST yang menulis. Berhenti dengan JSON kalau ditolak. */
    private function jaga_tulis()
    {
        if ($this->input->method() !== 'post') {
            $this->make_ajax_response(400, INVALID_REQUEST_METHOD);
        }
        if (!$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.', ['kode' => 'ditolak']);
        }
        if ($this->session->userdata('mode_arsip')) {
            $this->make_ajax_response(200, 'Mode Arsip aktif: data tidak bisa disimpan.', ['kode' => 'gagal']);
        }
    }

    public function index()
    {
        $this->show(['akses_ditolak' => !$this->boleh()]);
    }

    /**
     * POST noresi (+ sku untuk resi kombinasi) -> satu resi dicatat. Selalu HTTP 200; status ada di data.kode.
     * Resi kombinasi tanpa sku dijawab kode 'pilih' + data.opsi (belum disimpan).
     */
    public function scan()
    {
        $this->jaga_tulis();

        $hasil = $this->scan_resi_kurangan_fcd->tambah(
            $this->input->post('noresi'),
            $this->data['user']['id_user'],
            isset($this->data['user']['name']) ? $this->data['user']['name'] : '',
            $this->input->post('sku')
        );

        $this->make_ajax_response(200, $hasil['message'], $hasil);
    }

    /** POST id + noresi -> ganti nomor resi. */
    public function edit()
    {
        $this->jaga_tulis();

        $h = $this->scan_resi_kurangan_fcd->ubah(
            (int) $this->input->post('id'),
            $this->input->post('noresi'),
            $this->data['user']['id_user'],
            // sku_ubah=1: modal edit menampilkan pilihan SKU, jadi daftar sku[] (boleh kosong) dipakai apa adanya
            $this->input->post('sku_ubah') ? (array) $this->input->post('sku') : null
        );

        $this->make_ajax_response($h['ok'] ? 200 : 400, $h['message']);
    }

    /**
     * POST noresi (+ id baris yang sedang diedit) -> SKU pada resi itu untuk modal edit:
     * data.opsi = semua SKU resi, data.dipilih = SKU kurang yang tersimpan di baris tsb (kalau resinya sama).
     */
    public function opsi_sku()
    {
        if ($this->input->method() !== 'post' || !$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.');
        }
        $noresi = Scan_resi_kurangan_fcd::bersihkan($this->input->post('noresi'));
        $opsi   = [];
        $dipilih = [];
        if ($noresi !== '' && mb_strlen($noresi) <= Scan_resi_kurangan_fcd::MAKS_PANJANG && !$this->session->userdata('mode_arsip')) {
            foreach ($this->scan_resi_kurangan_fcd->cari_sku_resi($noresi) as $d) {
                $opsi[] = $d->sku;
            }
            $baris = $this->db->get_where('tblresi_kurangan', ['id_kurangan' => (int) $this->input->post('id'), 'is_deleted' => 0])->row();
            if ($baris && strcasecmp($baris->noresi, $noresi) === 0) {
                $dipilih = Scan_resi_kurangan_fcd::pecah_sku($baris->sku);
            }
        }
        $this->make_ajax_response(200, 'ok', ['opsi' => $opsi, 'dipilih' => $dipilih]);
    }

    /** POST id -> soft-delete. */
    public function hapus()
    {
        $this->jaga_tulis();

        $h = $this->scan_resi_kurangan_fcd->hapus((int) $this->input->post('id'), $this->data['user']['id_user']);

        $this->make_ajax_response($h['ok'] ? 200 : 400, $h['message']);
    }

    /**
     * POST (form tersembunyi dari tombol Export) -> berkas .xlsx daftar resi kurangan
     * sesuai kata kunci pencarian yang sedang aktif di layar.
     */
    public function export()
    {
        if ($this->input->method() !== 'post' || !$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.');
        }
        if ($this->session->userdata('mode_arsip')) {
            $this->make_ajax_response(200, 'Mode Arsip aktif: data resi kurangan tidak tersedia.');
        }

        ini_set('memory_limit', '1024M');
        set_time_limit(0);

        $cari    = trim((string) $this->input->post('search_text'));
        $periode = (string) $this->input->post('periode');
        $baris   = $this->scan_resi_kurangan_fcd->untuk_export($cari, 50000, $periode);
        $rentang = Scan_resi_kurangan_fcd::parse_periode($periode);

        $xl    = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $xl->getActiveSheet();
        $sheet->setTitle('Resi Kurangan');

        $kolom_akhir = 'G';
        $judul_kolom = ['No', 'No. Resi', 'SKU Kurang', 'Tanggal Scan', 'Jam Scan', 'No. Absen', 'Scan By'];

        // Judul + keterangan
        $sheet->setCellValue('A1', 'DAFTAR RESI KURANGAN');
        $sheet->mergeCells('A1:' . $kolom_akhir . '1');
        $nama_pengunduh = isset($this->data['user']['name']) ? $this->data['user']['name'] : '-';
        $ket = 'Diunduh ' . date('d/m/Y H:i') . ' oleh ' . $nama_pengunduh . ' | Jumlah: ' . count($baris) . ' resi'
            . ($rentang ? ' | Periode: ' . date('d/m/Y', strtotime($rentang['dari'])) . ' - ' . date('d/m/Y', strtotime($rentang['sampai'])) : ' | Periode: semua tanggal')
            . ($cari !== '' ? ' | Pencarian: "' . $cari . '"' : '');
        $sheet->setCellValue('A2', $ket);
        $sheet->mergeCells('A2:' . $kolom_akhir . '2');

        $hdr = 4;
        $sheet->fromArray($judul_kolom, null, 'A' . $hdr);

        $r  = $hdr + 1;
        $no = 1;
        foreach ($baris as $b) {
            $t = strtotime($b->scan_at);
            $sheet->setCellValue('A' . $r, $no++);
            // Resi sebagai teks: jangan dibaca Excel sebagai angka / notasi ilmiah
            $sheet->setCellValueExplicit('B' . $r, (string) $b->noresi, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C' . $r, (string) $b->sku, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('D' . $r, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime(date('Y-m-d', $t)))  /* objek lokal: timestamp int dibaca UTC dan menggeser tanggal untuk jam 00-07 WIB */);
            $sheet->setCellValue('E' . $r, ($t - strtotime(date('Y-m-d', $t))) / 86400);
            $sheet->setCellValueExplicit('F' . $r, (string) $b->no_absen_input, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('G' . $r, mb_strtoupper((string) $b->nama_penginput));
            $r++;
        }
        $akhir = max($r - 1, $hdr);

        // ---- styling ----
        $thin = ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']];
        $tengah = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER;
        $sheet->getStyle('A1')->applyFromArray(['font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => '0F172A']]]);
        $sheet->getStyle('A2')->applyFromArray(['font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '64748B']]]);
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->getStyle('A1:A2')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);

        $sheet->getStyle('A' . $hdr . ':' . $kolom_akhir . $hdr)->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '4F46E5']],
            'alignment' => ['horizontal' => $tengah, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => $thin],
        ]);
        $sheet->getRowDimension($hdr)->setRowHeight(22);

        if ($r > $hdr + 1) {
            $isi = 'A' . ($hdr + 1) . ':' . $kolom_akhir . $akhir;
            $sheet->getStyle($isi)->applyFromArray([
                'borders'   => ['allBorders' => $thin],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            // Zebra
            for ($i = $hdr + 2; $i <= $akhir; $i += 2) {
                $sheet->getStyle('A' . $i . ':' . $kolom_akhir . $i)->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
            }
            foreach (['A', 'C', 'D', 'E', 'F'] as $k) {
                $sheet->getStyle($k . ($hdr + 1) . ':' . $k . $akhir)->getAlignment()->setHorizontal($tengah);
            }
            $sheet->getStyle('B' . ($hdr + 1) . ':B' . $akhir)->getFont()->setBold(true);
            $sheet->getStyle('B' . ($hdr + 1) . ':B' . $akhir)->getAlignment()->setWrapText(true);
            $sheet->getStyle('D' . ($hdr + 1) . ':D' . $akhir)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getStyle('E' . ($hdr + 1) . ':E' . $akhir)->getNumberFormat()->setFormatCode('hh:mm:ss');
        } else {
            $sheet->setCellValue('A' . ($hdr + 1), 'Tidak ada data resi kurangan.');
            $sheet->mergeCells('A' . ($hdr + 1) . ':' . $kolom_akhir . ($hdr + 1));
            $sheet->getStyle('A' . ($hdr + 1))->applyFromArray([
                'font'      => ['italic' => true, 'color' => ['rgb' => '64748B']],
                'alignment' => ['horizontal' => $tengah],
            ]);
        }

        foreach (['A' => 7, 'B' => 32, 'C' => 24, 'D' => 15, 'E' => 12, 'F' => 12, 'G' => 30] as $k => $lebar) {
            $sheet->getColumnDimension($k)->setWidth($lebar);
        }
        $sheet->freezePane('A' . ($hdr + 1));
        $sheet->setAutoFilter('A' . $hdr . ':' . $kolom_akhir . $akhir);

        // Siap cetak: A4 portrait, judul tabel diulang tiap halaman
        $ps = $sheet->getPageSetup();
        $ps->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_PORTRAIT);
        $ps->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
        $ps->setFitToWidth(1);
        $ps->setFitToHeight(0);
        $ps->setRowsToRepeatAtTopByStartAndEnd($hdr, $hdr);
        $sheet->setShowGridlines(false);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Resi_Kurangan_' . date('Ymd_His') . '.xlsx"');
        header('Cache-Control: max-age=0');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($xl))->save('php://output');
        exit;
    }

    /** Tombol kecil di samping teks: klik = salin ke clipboard (handler di view). */
    private function _tombol_salin($teks, $h, $label)
    {
        return '<button type="button" class="rk-salin" title="Salin ' . $label . '" aria-label="Salin ' . $label . '" data-salin="' . $h($teks) . '"><i class="fa fa-copy"></i></button>';
    }

    /** Sel kolom SKU: kode SKU saja; kosong (strip) untuk resi kombinasi lama / resi tidak ditemukan. */
    private function _sel_sku($r, $h)
    {
        if ((string) $r->sku === '') {
            return '<span class="rk-kosong">&ndash;</span>';
        }
        // Lebih dari 1 SKU kurang: satu kapsul per SKU, masing-masing punya tombol salin
        $out = '';
        foreach (Scan_resi_kurangan_fcd::pecah_sku($r->sku) as $sku) {
            $out .= '<span class="rk-cp"><span class="rk-sku">' . $h($sku) . '</span>' . $this->_tombol_salin($sku, $h, 'SKU') . '</span>';
        }
        return '<div class="rk-skus">' . $out . '</div>';
    }

    /** DataTables server-side: baris berupa array string HTML (konvensi proyek). */
    public function get_data()
    {
        if ($this->input->method() !== 'post' || !$this->boleh()) {
            $this->make_ajax_response(403, 'Anda tidak punya akses ke menu ini.');
        }

        $draw    = (int) $this->input->post('draw');

        // Mode Arsip: tabel ini tidak ikut diarsipkan (data kerja harian), jadi daftar dikosongkan.
        if ($this->session->userdata('mode_arsip')) {
            $this->output->set_content_type('application/json')->set_output(json_encode([
                'draw' => $draw, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'hari_ini' => 0, 'data' => [],
            ]));
            return;
        }
        $cari    = $this->input->post('search');
        $cari    = is_array($cari) ? (isset($cari['value']) ? $cari['value'] : '') : (string) $cari;
        $urut    = $this->input->post('order');
        $kolom   = isset($urut[0]['column']) ? (int) $urut[0]['column'] : 1;
        $arah    = isset($urut[0]['dir']) ? (string) $urut[0]['dir'] : 'desc';
        $mulai   = (int) $this->input->post('start');
        $panjang = (int) $this->input->post('length');
        if ($panjang < 1 || $panjang > 500) {
            $panjang = 25;
        }

        $d = $this->scan_resi_kurangan_fcd->daftar($cari, $kolom, $arah, $mulai, $panjang, (string) $this->input->post('periode'));

        $h = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        };

        $baris = [];
        foreach ($d['baris'] as $r) {
            $label = Scan_resi_kurangan_fcd::label_penginput($r->no_absen_input, $r->nama_penginput);
            $baris[] = [
                '<span class="rk-cp"><span class="rk-resi" data-id="' . (int) $r->id_kurangan . '">' . $h($r->noresi) . '</span>' . $this->_tombol_salin($r->noresi, $h, 'resi') . '</span>',
                $this->_sel_sku($r, $h),
                '<span class="rk-tgl">' . date('d/m/Y', strtotime($r->scan_at)) . '</span>'
                    . '<span class="rk-jam">' . date('H:i:s', strtotime($r->scan_at)) . '</span>',
                '<span class="rk-oleh">' . $h($label) . '</span>',
                '<div class="rk-aksi">'
                    . '<button type="button" class="rk-ibtn rk-edit" title="Edit nomor resi" data-id="' . (int) $r->id_kurangan . '" data-noresi="' . $h($r->noresi) . '"><i class="fa fa-pencil"></i></button>'
                    . '<button type="button" class="rk-ibtn rk-hapus" title="Hapus (salah scan)" data-id="' . (int) $r->id_kurangan . '" data-noresi="' . $h($r->noresi) . '"><i class="fa fa-trash"></i></button>'
                    . '</div>',
            ];
        }

        $this->output
            ->set_content_type('application/json')
            ->set_output(json_encode([
                'draw'            => $draw,
                'recordsTotal'    => $d['total'],
                'recordsFiltered' => $d['terfilter'],
                'hari_ini'        => $d['hari_ini'],
                'data'            => $baris,
            ]));
    }
}
