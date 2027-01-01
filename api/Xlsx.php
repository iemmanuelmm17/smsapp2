<?php
declare(strict_types=1);

/**
 * Minimal XLSX reader/writer using ZipArchive + XML (no composer deps).
 * Writer produces a single-sheet workbook for sample files and reports.
 * Reader handles shared strings and inline strings on the first sheet.
 * Formula-injection neutralisation is applied by CALLERS through
 * Util::neutralizeCell so numbers and text stay consistent everywhere.
 */
final class Xlsx
{
    /** @return array<int, array<int,string>> rows of string cells */
    public static function read(string $path): array
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP support is not enabled on this server (needed for .xlsx).');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException("That file doesn't look like a valid Excel workbook.");
        $shared = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false) {
            $xml = simplexml_load_string($ss);
            if ($xml) {
                foreach ($xml->si as $si) {
                    $text = '';
                    foreach ($si->xpath('.//*[local-name()="t"]') ?? [] as $t) $text .= (string)$t;
                    $shared[] = $text;
                }
            }
        }
        // First worksheet: xl/worksheets/sheet1.xml (fallback: any sheet).
        $sheetName = 'xl/worksheets/sheet1.xml';
        if ($zip->getFromName($sheetName) === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $n = $zip->getNameIndex($i);
                if (preg_match('#xl/worksheets/sheet[^/]*\.xml$#', $n)) { $sheetName = $n; break; }
            }
        }
        $sheet = $zip->getFromName($sheetName);
        $zip->close();
        if ($sheet === false || $sheet === '') throw new RuntimeException("We couldn't find any spreadsheet data in that file.");
        $xml = simplexml_load_string($sheet);
        if (!$xml) throw new RuntimeException("That workbook couldn't be read. Please re-save it as .xlsx and try again.");
        $rows = [];
        foreach ($xml->xpath('//*[local-name()="row"]') ?? [] as $row) {
            $cells = [];
            $col = 0;
            foreach ($row->xpath('./*[local-name()="c"]') ?? [] as $c) {
                $ref = (string)$c['r'];
                if (preg_match('/^([A-Z]+)/', $ref, $m)) $col = self::colToIndex($m[1]);
                $type = (string)$c['t'];
                $value = '';
                $vNodes = $c->xpath('./*[local-name()="v"]');
                $isNodes = $c->xpath('./*[local-name()="is"]/*[local-name()="t"]');
                if ($type === 's' && $vNodes) {
                    $value = $shared[(int)$vNodes[0]] ?? '';
                } elseif ($isNodes) {
                    $value = (string)$isNodes[0];
                } elseif ($vNodes) {
                    $value = (string)$vNodes[0];
                }
                $cells[$col] = Util::deneutralizeCell($value);
                $col++;
            }
            if ($cells !== []) {
                $max = max(array_keys($cells));
                $line = [];
                for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? '';
                $rows[] = $line;
            }
        }
        return $rows;
    }

    private static function colToIndex(string $letters): int
    {
        $n = 0;
        for ($i = 0; $i < strlen($letters); $i++) $n = $n * 26 + (ord($letters[$i]) - 64);
        return $n - 1;
    }

    /** Write rows (arrays of strings) as a one-sheet workbook. Values are neutralised by caller. */
    public static function write(string $path, array $rows, string $sheetTitle = 'Sheet1'): void
    {
        if (!class_exists('ZipArchive')) throw new RuntimeException('ZIP support is not enabled on this server (needed for .xlsx).');
        $esc = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        $sheetRows = '';
        $r = 1;
        foreach ($rows as $row) {
            $cells = '';
            $c = 0;
            foreach ($row as $val) {
                $ref = self::indexToCol($c) . $r;
                $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $esc($val) . '</t></is></c>';
                $c++;
            }
            $sheetRows .= '<row r="' . $r . '">' . $cells . '</row>';
            $r++;
        }
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $esc($sheetTitle) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheetRows . '</sheetData></worksheet>',
        ];
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("We couldn't create the Excel file.");
        }
        foreach ($files as $name => $content) $zip->addFromString($name, $content);
        $zip->close();
    }

    private static function indexToCol(int $i): string
    {
        $s = '';
        $i++;
        while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); }
        return $s;
    }
}
