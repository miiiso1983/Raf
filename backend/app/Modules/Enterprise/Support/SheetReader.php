<?php

namespace App\Modules\Enterprise\Support;

use App\Modules\Shared\Support\DomainError;
use ZipArchive;

/**
 * Minimal reader for the first worksheet of an .xlsx file, or a UTF-8 .csv (REQ-TSK-003, REQ-PRD-001).
 * Values only: shared strings, inline strings, numbers and booleans; formulas give their cached value.
 * No external spreadsheet library is needed (ADR-041). Limits keep a single request bounded.
 */
final class SheetReader
{
    public const MAX_ROWS = 1000;

    /** @return array{headers: string[], rows: array<int, array<string, string>>} rows keyed by header, numbered from the sheet row (2 = first data row) */
    public static function read(string $path, string $filename): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $matrix = match ($ext) {
            'xlsx' => self::xlsx($path),
            'csv', 'txt' => self::csv($path),
            default => throw DomainError::make('import.unsupported_file', 422),
        };
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), array_shift($matrix) ?? []);
        if (! array_filter($headers)) {
            throw DomainError::make('import.no_header', 422);
        }
        $rows = [];
        foreach ($matrix as $i => $cells) {
            if (! array_filter($cells, fn ($c) => trim((string) $c) !== '')) {
                continue;   // blank lines are ignored
            }
            $row = [];
            foreach ($headers as $c => $h) {
                if ($h !== '') {
                    $row[$h] = trim((string) ($cells[$c] ?? ''));
                }
            }
            $rows[$i + 2] = $row;
        }
        if (count($rows) > self::MAX_ROWS) {
            throw DomainError::make('import.too_many_rows', 422, ['max' => self::MAX_ROWS]);
        }

        return ['headers' => array_values(array_filter($headers)), 'rows' => $rows];
    }

    private static function csv(string $path): array
    {
        $raw = file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);   // Excel's UTF-8 BOM
        if (! mb_check_encoding($raw, 'UTF-8')) {
            throw DomainError::make('import.encoding', 422);
        }
        $delimiter = substr_count(strtok($raw, "\n") ?: '', ';') > substr_count(strtok($raw, "\n") ?: '', ',') ? ';' : ',';
        $out = [];
        $h = fopen('php://memory', 'r+');
        fwrite($h, $raw);
        rewind($h);
        while (($cells = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            $out[] = $cells;
            if (count($out) > self::MAX_ROWS + 1) {
                break;
            }
        }
        fclose($h);

        return $out;
    }

    private static function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw DomainError::make('import.unreadable', 422);
        }
        try {
            $shared = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                $sst = self::xml($xml);
                foreach ($sst->si as $si) {
                    $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map(fn ($r) => (string) $r->t, iterator_to_array($si->r, false)));
                }
            }
            $sheetPath = self::firstSheetPath($zip);
            $sheet = $zip->getFromName($sheetPath);
            if ($sheet === false) {
                throw DomainError::make('import.unreadable', 422);
            }
            $doc = self::xml($sheet);
            $out = [];
            foreach ($doc->sheetData->row as $row) {
                $r = (int) $row['r'] - 1;
                if ($r > self::MAX_ROWS + 1) {
                    break;
                }
                $cells = [];
                foreach ($row->c as $c) {
                    $col = self::columnIndex(preg_replace('/\d+/', '', (string) $c['r']));
                    $type = (string) $c['t'];
                    $v = match ($type) {
                        's' => $shared[(int) $c->v] ?? '',
                        'inlineStr' => (string) ($c->is->t ?? ''),
                        'b' => ((string) $c->v) === '1' ? 'true' : 'false',
                        default => (string) $c->v,
                    };
                    $cells[$col] = $v;
                }
                $max = $cells ? max(array_keys($cells)) : -1;
                $out[$r] = array_replace(array_fill(0, $max + 1, ''), $cells);
            }
            ksort($out);
            // keep sheet row numbers stable even when empty rows are omitted from the XML
            $filled = [];
            $last = $out ? max(array_keys($out)) : -1;
            for ($i = 0; $i <= $last; $i++) {
                $filled[] = $out[$i] ?? [];
            }

            return $filled;
        } finally {
            $zip->close();
        }
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb !== false && $rels !== false) {
            $w = self::xml($wb);
            $first = $w->sheets->sheet[0] ?? null;
            $rid = $first ? (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : null;
            foreach (self::xml($rels)->Relationship as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $target = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private static function xml(string $xml): \SimpleXMLElement
    {
        // LIBXML_NONET: never fetch external entities from an uploaded file.
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($doc === false) {
            throw DomainError::make('import.unreadable', 422);
        }

        return $doc;
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /** Excel stores dates as serial days since 1899-12-30; text dates pass through unchanged. */
    public static function dateTime(string $v): string
    {
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
            [$days, $frac] = array_pad(explode('.', $v, 2), 2, '0');
            $seconds = (int) round(((float) ('0.'.$frac)) * 86400);

            return (new \DateTimeImmutable('1899-12-30 00:00:00', new \DateTimeZone('Asia/Baghdad')))
                ->modify("+{$days} days")->modify("+{$seconds} seconds")->format(DATE_ATOM);
        }

        return $v;
    }
}
