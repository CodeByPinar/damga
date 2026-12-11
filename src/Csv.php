<?php
declare(strict_types=1);

namespace Damga;

/** Excel uyumlu CSV: UTF-8 BOM, noktalı virgül ayraç, formül enjeksiyonuna karşı kaçış. */
final class Csv
{
    public static function send(string $filename, array $header, iterable $rows): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, ';', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, array_map([self::class, 'cell'], $r), ';', '"', '');
        }
        fclose($out);
        exit;
    }

    /** =, +, -, @ ile başlayan hücreler Excel'de formül olarak çalışmasın (CSV injection). */
    public static function cell(mixed $v): string
    {
        $v = (string) ($v ?? '');
        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    /** @return list<array<string,string>> başlık satırına göre ilişkisel satırlar */
    public static function parse(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \DomainException('Dosya okunamadı.');
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1254');
        }
        $firstLine = strtok($raw, "\n");
        $sep = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $header = null;
        $rows = [];
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
            if ($r === [null] || $r === ['']) {
                continue;
            }
            if ($header === null) {
                $header = array_map(static fn ($h) => mb_strtolower(trim((string) $h)), $r);
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($r, 0, count($header)), count($header), ''));
        }
        fclose($fh);
        return $rows;
    }
}
