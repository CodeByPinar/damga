<?php
declare(strict_types=1);

namespace Damga;

/**
 * Dosya yerleşimi. Varsayılanlar /var/lib/damga altındadır; testler
 * Config::set('paths.*') ile geçici dizinlere yönlendirir.
 *
 *   spool/<ip>/<YYYY-AA-GG>.log            rsyslog'un yazdığı ham kayıt (o gün)
 *   archive/<ip>/<YYYY>/<YYYY-AA-GG>-<n>.log.gz   mühürlenmiş gün (salt okunur)
 *   archive/<ip>/<YYYY>/<YYYY-AA-GG>-<n>.tsr      zaman damgası yanıtı
 *   exports/<TLP-…>.zip                    makama verilen paketler
 *   state/                                 kilit, TSA seri numarası
 */
final class Store
{
    public static function dir(string $kind): string
    {
        $defaults = [
            'spool'   => '/var/lib/damga/spool',
            'archive' => '/var/lib/damga/archive',
            'exports' => '/var/lib/damga/exports',
            'state'   => '/var/lib/damga/state',
        ];
        return rtrim((string) Config::get("paths.$kind", $defaults[$kind]), '/');
    }

    /** Arşivdeki göreli yolu mutlak yola çevirir; arşiv dışına çıkışı engeller. */
    public static function archivePath(string $rel): string
    {
        if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
            throw new \RuntimeException("Geçersiz arşiv yolu: $rel");
        }
        return self::dir('archive') . '/' . $rel;
    }

    public static function exportPath(string $name): string
    {
        if (!preg_match('/^[A-Z]{3}-\d{4}-\d{4}\.zip$/', $name)) {
            throw new \RuntimeException("Geçersiz paket adı: $name");
        }
        return self::dir('exports') . '/' . $name;
    }

    /** Zaman damgası yanıtının yolu: aynı ad, .tsr uzantısı. */
    public static function tokenRel(string $gzRel): string
    {
        return preg_replace('/\.log\.gz$/', '.tsr', $gzRel);
    }

    public static function ensure(string $dir, int $mode = 0750): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new \RuntimeException("Dizin oluşturulamadı: $dir");
        }
    }
}
