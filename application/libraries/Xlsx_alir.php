<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Penulis XLSX mengalir untuk laporan Bonus Tahunan: tiap sheet ditulis baris demi
 * baris ke berkas sementara lalu dibungkus zip, sehingga jutaan baris DETAIL tidak
 * pernah ditampung di memori (PhpSpreadsheet tidak sanggup untuk ukuran ini).
 *
 * Gaya sel: 0 biasa, 1 header, 2 angka, 3 teks, 4 angka kuning tebal,
 * 5 teks kuning tebal, 6 angka tebal, 7 tanggal-jam, 8 teks tebal, 9 teks bungkus.
 */
class Xlsx_alir
{
    private $folder;
    private $sheet = array();   // [nama, berkas, filter]
    private $f = null;
    private $buf = '';
    private $filter = '';

    public function mulai($folder_sementara)
    {
        $this->folder = rtrim($folder_sementara, '/\\');
        $this->sheet  = array();
    }

    public static function kolom($n)
    {
        $s = '';
        while ($n > 0) {
            $r = ($n - 1) % 26;
            $s = chr(65 + $r) . $s;
            $n = intdiv($n - 1, 26);
        }
        return $s;
    }

    public static function sel($ref, $v, $gaya = 0, $rumus = null)
    {
        if ($rumus !== null) {
            return '<c r="' . $ref . '" s="' . $gaya . '"><f>' . self::esc($rumus) . '</f><v>' . $v . '</v></c>';
        }
        if ($v === null || $v === '') {
            return '<c r="' . $ref . '" s="' . $gaya . '"/>';
        }
        if (is_int($v) || is_float($v)) {
            return '<c r="' . $ref . '" s="' . $gaya . '"><v>' . $v . '</v></c>';
        }
        return '<c r="' . $ref . '" s="' . $gaya . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
    }

    private static function esc($s)
    {
        $s = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', (string) $s);
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** $beku = sel kiri-atas area yang bisa digulir, mis. "E4". $filter = rentang autofilter. */
    public function buka_sheet($nama, array $lebar, $filter, $beku, $warna_tab = null)
    {
        $berkas = $this->folder . '/sheet' . (count($this->sheet) + 1) . '.xml';
        $this->f = fopen($berkas, 'wb');
        if (!$this->f) {
            throw new RuntimeException('Tidak bisa menulis ' . $berkas);
        }
        $this->sheet[] = array($nama, $berkas, $filter);
        $this->filter = $filter;

        $baris_beku = (int) preg_replace('/[A-Z]/', '', $beku) - 1;
        $kolom_beku = ord($beku[0]) - 65;
        $pane = '<pane' . ($kolom_beku ? ' xSplit="' . $kolom_beku . '"' : '')
              . ' ySplit="' . $baris_beku . '" topLeftCell="' . $beku . '" state="frozen"/>';
        $cols = '';
        foreach ($lebar as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $this->buf = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($warna_tab ? '<sheetPr><tabColor rgb="FF' . $warna_tab . '"/></sheetPr>' : '')
            . '<sheetViews><sheetView workbookViewId="0">' . $pane . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/><cols>' . $cols . '</cols><sheetData>';
    }

    public function baris($no, array $sel)
    {
        $this->buf .= '<row r="' . $no . '">' . implode('', $sel) . '</row>';
        if (strlen($this->buf) > 1048576) {
            $this->tulis();
        }
    }

    public function tutup_sheet()
    {
        $this->buf .= '</sheetData><autoFilter ref="' . $this->filter . '"/></worksheet>';
        $this->tulis();
        fclose($this->f);
        $this->f = null;
    }

    private function tulis()
    {
        if (fwrite($this->f, $this->buf) !== strlen($this->buf)) {
            throw new RuntimeException('Gagal menulis sheet (disk penuh?)');
        }
        $this->buf = '';
    }

    public function simpan($tujuan)
    {
        $ns  = 'http://schemas.openxmlformats.org';
        $kop = '<?xml version="1.0" encoding="UTF-8"?>';
        $tipe = 'application/vnd.openxmlformats-officedocument.spreadsheetml';

        $zip = new ZipArchive();
        if ($zip->open($tujuan, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
            throw new RuntimeException('Tidak bisa membuat ' . $tujuan);
        }

        $over = '';
        $daftar = '';
        $rel = '';
        $dn = '';
        foreach ($this->sheet as $i => $s) {
            $n = $i + 1;
            $over   .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . $tipe . '.worksheet+xml"/>';
            $daftar .= '<sheet name="' . $s[0] . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rel    .= '<Relationship Id="rId' . $n . '" Type="' . $ns . '/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $dn     .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . $s[0] . '\'!'
                     . preg_replace('/([A-Z]+)([0-9]+)/', '\$$1\$$2', $s[2]) . '</definedName>';
        }

        $zip->addFromString('[Content_Types].xml', $kop . '<Types xmlns="' . $ns . '/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $tipe . '.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="' . $tipe . '.styles+xml"/>' . $over . '</Types>');
        $zip->addFromString('_rels/.rels', $kop . '<Relationships xmlns="' . $ns . '/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $ns . '/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $kop . '<workbook xmlns="' . $ns . '/spreadsheetml/2006/main" xmlns:r="' . $ns . '/officeDocument/2006/relationships">'
            . '<bookViews><workbookView/></bookViews><sheets>' . $daftar . '</sheets><definedNames>' . $dn . '</definedNames><calcPr calcId="191029"/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $kop . '<Relationships xmlns="' . $ns . '/package/2006/relationships">' . $rel
            . '<Relationship Id="rId99" Type="' . $ns . '/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', $this->gaya());
        foreach ($this->sheet as $i => $s) {
            $isi = 'xl/worksheets/sheet' . ($i + 1) . '.xml';
            $zip->addFile($s[1], $isi);
            // Tingkat 4: pengemasan jauh lebih cepat daripada bawaan, ukuran hampir sama.
            $zip->setCompressionName($isi, ZipArchive::CM_DEFLATE, 4);
        }
        if (!$zip->close()) {
            throw new RuntimeException('Gagal menyimpan ' . $tujuan);
        }
        foreach ($this->sheet as $s) {
            @unlink($s[1]);
        }
    }

    private function gaya()
    {
        $xf = function ($num = 0, $font = 0, $fill = 0, $rata = '') {
            $a = '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"';
            return $rata ? $a . ' applyAlignment="1"><alignment ' . $rata . '/></xf>' : $a . '/>';
        };
        $xfs = array(
            $xf(), $xf(0, 2, 2, 'horizontal="center" vertical="center" wrapText="1"'), $xf(3), $xf(49), $xf(3, 1, 3),
            $xf(0, 1, 3), $xf(3, 1), $xf(164), $xf(0, 1), $xf(0, 0, 0, 'wrapText="1" vertical="top"'),
        );
        return '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy hh:mm"/></numFmts>'
            . '<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
            . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E78"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFF00"/></patternFill></fill></fills>'
            . '<borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs>'
            . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs></styleSheet>';
    }
}
