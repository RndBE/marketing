<?php

namespace App\Services;

use ZipArchive;

/**
 * Pembuat file XLSX (Office Open XML) minimal tanpa library tambahan.
 *
 * Satu sheet, sel teks (inline string, jadi tidak pernah dibaca Excel sebagai
 * rumus), sel angka, gaya sel sederhana, lebar kolom, sel gabungan, dan baris
 * beku. Cukup untuk dokumen turunan seperti daftar item penawaran.
 *
 * Sel = nilai biasa, atau array ['v' => nilai, 's' => gaya, 'span' => jumlah kolom].
 * Gaya = array opsional: bold, italic, size, color, fill, border (bool),
 * align (left|center|right), valign (top|center), wrap (bool), fmt ('money').
 */
class XlsxWriter
{
    /** @var array<int, array{cells: array<int, mixed>, height: ?float}> */
    private array $rows = [];

    /** @var array<int, float> */
    private array $columnWidths = [];

    private ?int $freezeAfterRow = null;

    /** @var array<int, string> kunci gaya (json) => index cellXfs */
    private array $styleIndex = [];

    /** @var array<int, array<string, mixed>> */
    private array $styles = [[]];

    public function __construct(private string $sheetName = 'Sheet1')
    {
        $this->styleIndex[json_encode([])] = 0;
    }

    /** @param  array<int, float|int>  $widths  lebar per kolom (satuan karakter) */
    public function setColumnWidths(array $widths): self
    {
        $this->columnWidths = array_values($widths);

        return $this;
    }

    /** Beku semua baris sampai baris ini (nomor baris 1-based, termasuk baris itu). */
    public function freezeRows(int $rowNumber): self
    {
        $this->freezeAfterRow = $rowNumber;

        return $this;
    }

    /**
     * @param  array<int, mixed>  $cells
     * @return int nomor baris (1-based) yang baru ditambahkan
     */
    public function addRow(array $cells = [], ?float $height = null): int
    {
        $this->rows[] = ['cells' => array_values($cells), 'height' => $height];

        return count($this->rows);
    }

    public function toString(): string
    {
        [$sheetData, $merges, $maxCol] = $this->buildSheetData();

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<dimension ref="A1:'.self::colName(max($maxCol, 0)).max(count($this->rows), 1).'"/>'
            .$this->sheetViewXml()
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .$this->colsXml()
            .'<sheetData>'.$sheetData.'</sheetData>'
            .($merges ? '<mergeCells count="'.count($merges).'">'.implode('', $merges).'</mergeCells>' : '')
            .'<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .'</worksheet>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$this->escape($this->safeSheetName()).'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsxw_');
        $zip = new ZipArchive;
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpFile);
            throw new \RuntimeException('Gagal membuat file xlsx sementara.');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->close();

        $content = (string) file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $content;
    }

    /** Konversi indeks kolom berbasis nol ke huruf kolom Excel (A, B, … Z, AA, …). */
    public static function colName(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    /** @return array{0: string, 1: array<int, string>, 2: int} */
    private function buildSheetData(): array
    {
        $xml = '';
        $merges = [];
        $maxCol = 0;

        foreach ($this->rows as $ri => $row) {
            $rowNum = $ri + 1;
            $attr = $row['height'] !== null ? ' ht="'.$row['height'].'" customHeight="1"' : '';
            $xml .= "<row r=\"{$rowNum}\"{$attr}>";

            $ci = 0;
            foreach ($row['cells'] as $cell) {
                $value = $cell;
                $style = [];
                $span = 1;
                if (is_array($cell)) {
                    $value = $cell['v'] ?? null;
                    $style = $cell['s'] ?? [];
                    $span = max(1, (int) ($cell['span'] ?? 1));
                }

                $styleId = $this->styleId($style);
                $ref = self::colName($ci).$rowNum;
                $xml .= $this->cellXml($ref, $value, $styleId);

                // Sel gabungan: kolom sisanya tetap ditulis kosong dengan gaya yang sama
                // supaya garis tepi tabel tidak putus.
                for ($k = 1; $k < $span; $k++) {
                    $xml .= $this->cellXml(self::colName($ci + $k).$rowNum, null, $styleId);
                }
                if ($span > 1) {
                    $merges[] = '<mergeCell ref="'.$ref.':'.self::colName($ci + $span - 1).$rowNum.'"/>';
                }

                $ci += $span;
            }
            $maxCol = max($maxCol, $ci - 1);
            $xml .= '</row>';
        }

        return [$xml, $merges, $maxCol];
    }

    private function cellXml(string $ref, mixed $value, int $styleId): string
    {
        $s = $styleId > 0 ? ' s="'.$styleId.'"' : '';

        if ($value === null || $value === '') {
            return $styleId > 0 ? "<c r=\"{$ref}\"{$s}/>" : '';
        }
        if (is_int($value) || is_float($value)) {
            return "<c r=\"{$ref}\"{$s}><v>{$value}</v></c>";
        }

        return "<c r=\"{$ref}\"{$s} t=\"inlineStr\"><is><t xml:space=\"preserve\">"
            .$this->escape((string) $value).'</t></is></c>';
    }

    private function escape(string $text): string
    {
        // Karakter kontrol di luar tab/LF/CR tidak sah di XML 1.0.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function safeSheetName(): string
    {
        $name = trim(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $this->sheetName) ?? '');

        return mb_substr($name !== '' ? $name : 'Sheet1', 0, 31);
    }

    /** @param  array<string, mixed>  $style */
    private function styleId(array $style): int
    {
        ksort($style);
        $key = json_encode($style);
        if (! isset($this->styleIndex[$key])) {
            $this->styleIndex[$key] = count($this->styles);
            $this->styles[] = $style;
        }

        return $this->styleIndex[$key];
    }

    private function sheetViewXml(): string
    {
        if (! $this->freezeAfterRow) {
            return '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>';
        }

        $top = $this->freezeAfterRow + 1;

        return '<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
            .'<pane ySplit="'.$this->freezeAfterRow.'" topLeftCell="A'.$top.'" activePane="bottomLeft" state="frozen"/>'
            .'<selection pane="bottomLeft" activeCell="A'.$top.'" sqref="A'.$top.'"/>'
            .'</sheetView></sheetViews>';
    }

    private function colsXml(): string
    {
        if (! $this->columnWidths) {
            return '';
        }

        $xml = '<cols>';
        foreach ($this->columnWidths as $i => $width) {
            $n = $i + 1;
            $xml .= '<col min="'.$n.'" max="'.$n.'" width="'.$width.'" customWidth="1"/>';
        }

        return $xml.'</cols>';
    }

    private function stylesXml(): string
    {
        $fonts = [];
        $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
        $cellXfs = [];

        $fontId = function (array $s) use (&$fonts): int {
            $xml = '<font>'
                .(! empty($s['bold']) ? '<b/>' : '')
                .(! empty($s['italic']) ? '<i/>' : '')
                .'<sz val="'.($s['size'] ?? 11).'"/>'
                .'<color rgb="FF'.strtoupper(ltrim($s['color'] ?? '000000', '#')).'"/>'
                .'<name val="Calibri"/></font>';
            $idx = array_search($xml, $fonts, true);
            if ($idx === false) {
                $fonts[] = $xml;
                $idx = count($fonts) - 1;
            }

            return $idx;
        };

        $fillId = function (array $s) use (&$fills): int {
            if (empty($s['fill'])) {
                return 0;
            }
            $xml = '<fill><patternFill patternType="solid"><fgColor rgb="FF'
                .strtoupper(ltrim($s['fill'], '#')).'"/><bgColor indexed="64"/></patternFill></fill>';
            $idx = array_search($xml, $fills, true);
            if ($idx === false) {
                $fills[] = $xml;
                $idx = count($fills) - 1;
            }

            return $idx;
        };

        foreach ($this->styles as $s) {
            $numFmt = ($s['fmt'] ?? null) === 'money' ? 3 : 0; // 3 = #,##0
            $align = '';
            $horizontal = $s['align'] ?? null;
            $vertical = $s['valign'] ?? 'top';
            $wrap = ! empty($s['wrap']);
            $align = '<alignment'
                .($horizontal ? ' horizontal="'.$horizontal.'"' : '')
                .' vertical="'.$vertical.'"'
                .($wrap ? ' wrapText="1"' : '')
                .'/>';

            $cellXfs[] = '<xf numFmtId="'.$numFmt.'" fontId="'.$fontId($s).'" fillId="'.$fillId($s).'"'
                .' borderId="'.(! empty($s['border']) ? 1 : 0).'" xfId="0"'
                .' applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
                .$align.'</xf>';
        }

        $border = '<border><left/><right/><top/><bottom/><diagonal/></border>';
        $thin = '<border>'
            .'<left style="thin"><color rgb="FFBFC5CE"/></left>'
            .'<right style="thin"><color rgb="FFBFC5CE"/></right>'
            .'<top style="thin"><color rgb="FFBFC5CE"/></top>'
            .'<bottom style="thin"><color rgb="FFBFC5CE"/></bottom>'
            .'<diagonal/></border>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="'.count($fonts).'">'.implode('', $fonts).'</fonts>'
            .'<fills count="'.count($fills).'">'.implode('', $fills).'</fills>'
            .'<borders count="2">'.$border.$thin.'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($cellXfs).'">'.implode('', $cellXfs).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }
}
