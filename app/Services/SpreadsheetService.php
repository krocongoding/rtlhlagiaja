<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class SpreadsheetService
{
    /**
     * Read rows from an uploaded .xlsx or .csv/.txt spreadsheet.
     *
     * @return array<int, array<int, string>>
     */
    public function readRows(UploadedFile $file): array
    {
        $sheets = $this->readSheets($file);

        return $sheets[0]['rows'] ?? [];
    }

    /**
     * Read every sheet of an uploaded .xlsx (or the single table of a .csv/.txt),
     * in workbook order. Importers use this to find the sheet that actually
     * contains the data instead of assuming it is always the first one.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
     */
    public function readSheets(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if (! $path || ! is_file($path)) {
            throw new RuntimeException('File unggahan tidak dapat dibaca.');
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');

        // Detect ZIP magic bytes in case extension is missing/spoofed
        $magic = file_get_contents($path, false, null, 0, 4);
        if ($extension === 'xlsx' || $magic === "PK\x03\x04") {
            return $this->readXlsxSheets($path);
        }

        return [['name' => 'CSV', 'rows' => $this->readCsv($path)]];
    }

    /**
     * Read rows from the first sheet of a .xlsx file on disk.
     *
     * @return array<int, array<int, string>>
     */
    public function readXlsx(string $path): array
    {
        $sheets = $this->readXlsxSheets($path);

        return $sheets[0]['rows'] ?? [];
    }

    /**
     * Read all sheets of a .xlsx file on disk, in workbook order.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
     */
    public function readXlsxSheets(string $path): array
    {
        $entries = $this->extractZipEntries($path);

        $sharedStrings = [];
        if (isset($entries['xl/sharedStrings.xml'])) {
            $sharedStrings = $this->parseSharedStrings($entries['xl/sharedStrings.xml']);
        }

        $worksheets = $this->resolveWorksheetPaths($entries);
        if ($worksheets === []) {
            throw new RuntimeException('Worksheet pada file Excel (.xlsx) tidak ditemukan.');
        }

        $sheets = [];
        foreach ($worksheets as $worksheet) {
            $sheets[] = [
                'name' => $worksheet['name'],
                'rows' => $this->parseWorksheet($entries[$worksheet['path']], $sharedStrings),
            ];
        }

        return $sheets;
    }

    /**
     * Read rows from a .csv/.txt file with UTF-8 BOM removal and delimiter auto-detection.
     *
     * @return array<int, array<int, string>>
     */
    public function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('File CSV tidak dapat dibuka.');
        }

        try {
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $delimiter = $this->detectCsvDelimiter($handle);
            $rows = [];

            while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
                if ($data === [null]) {
                    continue;
                }

                $rows[] = array_map(
                    fn ($cell) => $this->normalizeCellText((string) ($cell ?? '')),
                    $data
                );
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Build a valid .xlsx binary payload from multiple sheets.
     *
     * @param  array<int, array{name: string, rows: array<int, array<int, scalar|null>>, textColumns?: array<int, int>}>  $sheets
     */
    public function buildXlsx(array $sheets): string
    {
        if (empty($sheets)) {
            throw new RuntimeException('Minimal satu sheet diperlukan untuk membuat file Excel.');
        }

        $files = [];
        $files['[Content_Types].xml'] = $this->buildContentTypesXml(count($sheets));
        $files['_rels/.rels'] = $this->buildRootRelsXml();
        $files['xl/workbook.xml'] = $this->buildWorkbookXml($sheets);
        $files['xl/_rels/workbook.xml.rels'] = $this->buildWorkbookRelsXml(count($sheets));
        $files['xl/styles.xml'] = $this->buildStylesXml();

        foreach ($sheets as $index => $sheet) {
            $sheetNumber = $index + 1;
            $files["xl/worksheets/sheet{$sheetNumber}.xml"] = $this->buildWorksheetXml(
                $sheet['rows'] ?? [],
                $sheet['textColumns'] ?? []
            );
        }

        return $this->packZip($files);
    }

    /**
     * Extract entries from a ZIP archive using ZipArchive when available or pure-PHP zlib fallback.
     *
     * @return array<string, string>
     */
    private function extractZipEntries(string $path): array
    {
        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path) === true) {
                $entries = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name !== false) {
                        $content = $zip->getFromIndex($i);
                        if ($content !== false) {
                            $entries[$name] = $content;
                        }
                    }
                }
                $zip->close();

                return $entries;
            }
        }

        $binary = file_get_contents($path);
        if ($binary === false || strlen($binary) < 22) {
            throw new RuntimeException('File .xlsx tidak valid atau rusak.');
        }

        return $this->parseZipViaCentralDirectory($binary);
    }

    /**
     * Parse ZIP Central Directory using zlib so .xlsx works even when ext-zip is disabled.
     *
     * @return array<string, string>
     */
    private function parseZipViaCentralDirectory(string $binary): array
    {
        $length = strlen($binary);
        $searchStart = max(0, $length - 65557);
        $eocdPos = strrpos(substr($binary, $searchStart), "\x50\x4b\x05\x06");

        if ($eocdPos === false) {
            throw new RuntimeException('Struktur arsip .xlsx tidak valid.');
        }

        $eocdPos += $searchStart;
        $eocd = unpack('Vsig/vdisk/vcdDisk/ventriesDisk/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($binary, $eocdPos, 22));
        if (! $eocd || ! isset($eocd['cdOffset'], $eocd['totalEntries'])) {
            throw new RuntimeException('Header arsip .xlsx tidak dapat dibaca.');
        }

        $entries = [];
        $pos = (int) $eocd['cdOffset'];
        $totalEntries = (int) $eocd['totalEntries'];

        for ($i = 0; $i < $totalEntries; $i++) {
            if ($pos + 46 > $length || substr($binary, $pos, 4) !== "\x50\x4b\x01\x02") {
                break;
            }

            $cd = unpack(
                'Vsig/vverMade/vverNeed/vflag/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/VlocalOffset',
                substr($binary, $pos, 46)
            );

            $name = substr($binary, $pos + 46, (int) $cd['nameLen']);
            $pos += 46 + (int) $cd['nameLen'] + (int) $cd['extraLen'] + (int) $cd['commentLen'];

            if (str_ends_with($name, '/')) {
                continue;
            }

            $localOffset = (int) $cd['localOffset'];
            if ($localOffset + 30 > $length || substr($binary, $localOffset, 4) !== "\x50\x4b\x03\x04") {
                continue;
            }

            $localHeader = unpack('vnameLen/vextraLen', substr($binary, $localOffset + 26, 4));
            $dataOffset = $localOffset + 30 + (int) $localHeader['nameLen'] + (int) $localHeader['extraLen'];
            $compSize = (int) $cd['compSize'];

            if ($dataOffset + $compSize > $length) {
                continue;
            }

            $raw = substr($binary, $dataOffset, $compSize);
            $method = (int) $cd['method'];

            if ($method === 0) {
                $entries[$name] = $raw;
            } elseif ($method === 8) {
                $inflated = @gzinflate($raw);
                if ($inflated === false) {
                    throw new RuntimeException("Gagal mendekompresi bagian '{$name}' di file Excel.");
                }
                $entries[$name] = $inflated;
            }
        }

        return $entries;
    }

    /**
     * @return array<int, string>
     */
    private function parseSharedStrings(string $xmlString): array
    {
        $xml = $this->loadXml($xmlString);
        $strings = [];

        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = $this->normalizeCellText((string) $si->t);
                continue;
            }

            $parts = [];
            foreach ($si->r as $run) {
                $parts[] = (string) ($run->t ?? '');
            }
            $strings[] = $this->normalizeCellText(implode('', $parts));
        }

        return $strings;
    }

    /**
     * All worksheets in workbook order, with their sheet names.
     *
     * @param  array<string, string>  $entries
     * @return array<int, array{name: string, path: string}>
     */
    private function resolveWorksheetPaths(array $entries): array
    {
        if (isset($entries['xl/workbook.xml'], $entries['xl/_rels/workbook.xml.rels'])) {
            $workbook = $this->loadXml($entries['xl/workbook.xml']);
            $rels = $this->loadXml($entries['xl/_rels/workbook.xml.rels']);

            $relMap = [];
            foreach ($rels->Relationship as $rel) {
                $id = (string) ($rel['Id'] ?? '');
                $target = ltrim((string) ($rel['Target'] ?? ''), '/');
                if (! str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }
                $relMap[$id] = $target;
            }

            $worksheets = [];
            foreach ($workbook->sheets->sheet ?? [] as $sheet) {
                // Hidden / veryHidden sheets are not visible tabs in Excel;
                // they often hold old or template data and must not be read.
                $state = (string) ($sheet['state'] ?? 'visible');
                if ($state === 'hidden' || $state === 'veryHidden') {
                    continue;
                }
                $sheetAttr = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($sheetAttr['id'] ?? '');
                if ($rId !== '' && isset($relMap[$rId]) && isset($entries[$relMap[$rId]])) {
                    $worksheets[] = [
                        'name' => (string) ($sheet['name'] ?? ''),
                        'path' => $relMap[$rId],
                    ];
                }
            }

            if ($worksheets !== []) {
                return $worksheets;
            }
        }

        // Fallback: every worksheet part present in the archive, in name order.
        $paths = array_values(array_filter(
            array_keys($entries),
            fn (string $name) => (bool) preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)
        ));
        sort($paths, SORT_NATURAL);

        return array_map(
            fn (string $path, int $i) => ['name' => 'Sheet' . ($i + 1), 'path' => $path],
            $paths,
            array_keys($paths)
        );
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array<int, array<int, string>>
     */
    private function parseWorksheet(string $xmlString, array $sharedStrings): array
    {
        $xml = $this->loadXml($xmlString);
        $rows = [];

        if (! isset($xml->sheetData->row)) {
            return [];
        }

        foreach ($xml->sheetData->row as $rowNode) {
            $rowCells = [];
            $maxCol = -1;
            $fallbackIndex = 0;

            foreach ($rowNode->c as $cell) {
                $ref = (string) ($cell['r'] ?? '');
                $colIndex = $ref !== '' ? $this->columnIndexFromRef($ref) : $fallbackIndex;
                $fallbackIndex = $colIndex + 1;

                $type = (string) ($cell['t'] ?? '');
                $value = '';

                if ($type === 's') {
                    $idx = (int) ($cell->v ?? -1);
                    $value = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $value = (string) $cell->is->t;
                    } else {
                        $parts = [];
                        foreach ($cell->is->r as $run) {
                            $parts[] = (string) ($run->t ?? '');
                        }
                        $value = implode('', $parts);
                    }
                } elseif ($type === 'b') {
                    $value = ((string) ($cell->v ?? '')) === '1' ? '1' : '0';
                } else {
                    $value = (string) ($cell->v ?? '');
                }

                $rowCells[$colIndex] = $this->normalizeCellText($value);
                if ($colIndex > $maxCol) {
                    $maxCol = $colIndex;
                }
            }

            if ($maxCol >= 0) {
                $normalizedRow = [];
                for ($c = 0; $c <= $maxCol; $c++) {
                    $normalizedRow[] = $rowCells[$c] ?? '';
                }
                $rows[] = $normalizedRow;
            }
        }

        return $rows;
    }

    private function loadXml(string $xmlString): SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($xmlString, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            if ($xml === false) {
                throw new RuntimeException('Konten XML pada file Excel tidak dapat diproses.');
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function columnIndexFromRef(string $ref): int
    {
        if (! preg_match('/^([A-Z]+)/i', $ref, $matches)) {
            return 0;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        $len = strlen($letters);

        for ($i = 0; $i < $len; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    private function columnLettersFromIndex(int $index): string
    {
        $letters = '';
        $num = $index + 1;

        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }

    /**
     * @param  resource  $handle
     */
    private function detectCsvDelimiter($handle): string
    {
        $pos = ftell($handle);
        $sampleLine = '';

        while (($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $sampleLine = $line;
                break;
            }
        }

        fseek($handle, $pos === false ? 0 : $pos);

        if ($sampleLine === '') {
            return ',';
        }

        $counts = [
            ',' => substr_count($sampleLine, ','),
            ';' => substr_count($sampleLine, ';'),
            "\t" => substr_count($sampleLine, "\t"),
        ];

        arsort($counts);
        $topDelimiter = (string) array_key_first($counts);

        return $counts[$topDelimiter] > 0 ? $topDelimiter : ',';
    }

    private function normalizeCellText(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        // Convert UTF-8 safely if input CSV is Windows-1252 / ISO-8859-1
        if (! mb_check_encoding($trimmed, 'UTF-8')) {
            $trimmed = mb_convert_encoding($trimmed, 'UTF-8', 'Windows-1252,ISO-8859-1');
        }

        return $trimmed;
    }

    /**
     * Pack associative files array into a ZIP binary using ZipArchive or pure-PHP writer.
     *
     * @param  array<string, string>  $files
     */
    private function packZip(array $files): string
    {
        if (class_exists(ZipArchive::class)) {
            $tempPath = tempnam(sys_get_temp_dir(), 'xlsx_');
            if ($tempPath !== false) {
                $zip = new ZipArchive();
                if ($zip->open($tempPath, ZipArchive::OVERWRITE) === true) {
                    foreach ($files as $name => $content) {
                        $zip->addFromString($name, $content);
                    }
                    $zip->close();
                    $binary = file_get_contents($tempPath);
                    @unlink($tempPath);
                    if ($binary !== false) {
                        return $binary;
                    }
                }
                @unlink($tempPath);
            }
        }

        return $this->buildZipPurePhp($files);
    }

    /**
     * Pure-PHP ZIP archive builder (Store/Deflate with CRC32) for environments without ext-zip.
     *
     * @param  array<string, string>  $files
     */
    private function buildZipPurePhp(array $files): string
    {
        $dataSection = '';
        $centralDir = '';
        $offset = 0;
        $entryCount = 0;

        foreach ($files as $name => $content) {
            $nameBytes = $name;
            $nameLen = strlen($nameBytes);
            $uncompSize = strlen($content);
            $crc = crc32($content) & 0xFFFFFFFF;
            $compressed = gzdeflate($content);

            if ($compressed === false) {
                $method = 0;
                $payload = $content;
            } else {
                $method = 8;
                $payload = $compressed;
            }

            $compSize = strlen($payload);

            // Local file header
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034B50,
                20,
                0,
                $method,
                0,
                0,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0
            ) . $nameBytes;

            $dataSection .= $localHeader . $payload;

            // Central directory header
            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50,
                20,
                20,
                0,
                $method,
                0,
                0,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $nameBytes;

            $offset += strlen($localHeader) + $compSize;
            $entryCount++;
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            $entryCount,
            $entryCount,
            strlen($centralDir),
            $offset,
            0
        );

        return $dataSection . $centralDir . $eocd;
    }

    private function buildContentTypesXml(int $sheetCount): string
    {
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

        for ($i = 1; $i <= $sheetCount; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . $overrides
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * @param  array<int, array{name: string}>  $sheets
     */
    private function buildWorkbookXml(array $sheets): string
    {
        $sheetXml = '';
        foreach ($sheets as $index => $sheet) {
            $id = $index + 1;
            $name = htmlspecialchars(mb_substr($sheet['name'], 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sheetXml .= '<sheet name="' . $name . '" sheetId="' . $id . '" r:id="rId' . $id . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetXml . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(int $sheetCount): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $styleId = $sheetCount + 1;
        $rels .= '<Relationship Id="rId' . $styleId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * Styles:
     *   0 = Default
     *   1 = Bold Header
     *   2 = Text format (@) for NIK / RT / RW / Phone
     */
    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    /**
     * @param  array<int, array<int, scalar|null>>  $rows
     * @param  array<int, int>  $textColumns
     */
    private function buildWorksheetXml(array $rows, array $textColumns = []): string
    {
        $textColMap = array_flip($textColumns);
        $colWidths = [];
        $rowsXml = '';

        foreach ($rows as $rowIdx => $row) {
            $excelRow = $rowIdx + 1;
            $cellsXml = '';

            foreach (array_values($row) as $colIdx => $cell) {
                $val = (string) ($cell ?? '');
                $len = mb_strlen($val);
                $colWidths[$colIdx] = max($colWidths[$colIdx] ?? 10, min($len + 4, 42));

                $ref = $this->columnLettersFromIndex($colIdx) . $excelRow;
                $styleAttr = '';
                if ($rowIdx === 0) {
                    $styleAttr = ' s="1"';
                } elseif (isset($textColMap[$colIdx])) {
                    $styleAttr = ' s="2"';
                }

                $escaped = htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $preserve = ($val !== trim($val)) ? ' xml:space="preserve"' : '';

                $cellsXml .= '<c r="' . $ref . '"' . $styleAttr . ' t="inlineStr"><is><t' . $preserve . '>' . $escaped . '</t></is></c>';
            }

            $rowsXml .= '<row r="' . $excelRow . '">' . $cellsXml . '</row>';
        }

        $colsXml = '';
        if (! empty($colWidths)) {
            $colsXml = '<cols>';
            foreach ($colWidths as $colIdx => $width) {
                $colNum = $colIdx + 1;
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $width . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . '</worksheet>';
    }
}
