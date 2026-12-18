<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Lecture d'un tableau Excel (.xlsx, première feuille) ou CSV, sans bibliothèque externe.
 * Renvoie des lignes de textes ; les lignes vides sont ignorées.
 */
class Spreadsheet
{
    public static function read(string $path, string $extension, int $maxRows = 5000): array
    {
        $rows = strtolower($extension) === 'xlsx' ? self::xlsx($path, $maxRows) : self::csv($path, $maxRows);

        return array_values(array_filter($rows, fn ($r) => implode('', $r) !== ''));
    }

    private static function csv(string $path, int $max): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($content, "\n") ?: '';
        $delimiter = collect([';', ',', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $rows = [];
        $h = fopen('php://memory', 'r+');
        fwrite($h, $content);
        rewind($h);
        while (($r = fgetcsv($h, 0, $delimiter, '"', '')) !== false && count($rows) <= $max) {
            $rows[] = array_map(fn ($v) => trim((string) $v), $r);
        }
        fclose($h);

        return $rows;
    }

    private static function xlsx(string $path, int $max): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Fichier Excel illisible.');
        }
        try {
            // Archive piégée : on refuse ce qui se décompresse en plus de 40 Mo.
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            }
            if ($total > 40 * 1024 * 1024) {
                throw new RuntimeException('Fichier Excel trop volumineux.');
            }
            $strings = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                foreach (self::xml($xml)->si as $si) {
                    // Texte simple, ou morceaux mis en forme (<r><t>…</t></r>).
                    $strings[] = isset($si->t) ? (string) $si->t : implode('', array_map(fn ($r) => (string) $r->t, iterator_to_array($si->r, false)));
                }
            }
            $sheet = $zip->getFromName(self::firstSheet($zip));
            if ($sheet === false) {
                throw new RuntimeException('Feuille introuvable dans le fichier Excel.');
            }

            $rows = [];
            foreach (self::xml($sheet)->sheetData->row as $row) {
                if (count($rows) > $max) {
                    break;
                }
                $line = [];
                foreach ($row->c as $c) {
                    $col = self::column((string) $c['r']) ?? count($line);
                    $type = (string) $c['t'];
                    $value = match ($type) {
                        's' => $strings[(int) $c->v] ?? '',
                        'inlineStr' => (string) $c->is->t,
                        default => (string) $c->v,
                    };
                    // 61234567.0 → 61234567 (numéro tapé comme un nombre).
                    if ($type === '' && is_numeric($value) && floor((float) $value) == $value && abs((float) $value) < 1e15) {
                        $value = number_format((float) $value, 0, '', '');
                    }
                    $line[$col] = trim($value);
                }
                if ($line) {
                    $filled = array_fill(0, max(array_keys($line)) + 1, '');
                    $rows[] = array_replace($filled, $line);
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function firstSheet(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook !== false && $rels !== false) {
            $wb = self::xml($workbook);
            $sheet = $wb->sheets->sheet[0] ?? null;
            $id = $sheet ? (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';
            foreach (self::xml($rels)->Relationship as $rel) {
                if ((string) $rel['Id'] === $id) {
                    $target = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** « C12 » → 2. */
    private static function column(string $ref): ?int
    {
        if (!preg_match('/^([A-Z]+)\d+$/', $ref, $m)) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function xml(string $content): \SimpleXMLElement
    {
        $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($xml === false) {
            throw new RuntimeException('Fichier Excel illisible.');
        }

        return $xml;
    }
}
