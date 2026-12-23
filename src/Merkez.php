<?php
declare(strict_types=1);

namespace Damga;

/**
 * Çok müşterili kurulumda durum özeti.
 *
 * Her müşterinin zamanlayıcısı, çalışmanın sonunda kendi durumunu
 * <veri>/durum/durum.json dosyasına yazar (yalnızca config'de
 * 'merkez_durum' tanımlıysa). Damga Merkez bu dosyaları okur; müşterilerin
 * veritabanına, arşivine ve loglarına erişimi yoktur.
 *
 * Özette log satırı ya da IP adresi bulunmaz: kontrol başlıkları, sayılar,
 * son kayıt zamanı, zaman damgası bakiyesi ve disk durumu.
 */
final class Merkez
{
    /** Durum özetinin en büyük boyutu (normalde 3-4 KB). */
    private const MAX_BYTES = 65536;

    /** Bu süreden eski özet "durum bilgisi gelmiyor" sayılır (saniye). */
    public const STALE = 1800;

    private const RANK = ['ok' => 0, 'warn' => 1, 'crit' => 2];

    /** Müşteri adı kuralı: küçük harf ve rakam, harfle başlar, 2–16 karakter. */
    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9]{1,15}$/', $name) && $name !== 'merkez';
    }

    /** Veritabanından bu kurulumun özetini çıkarır. */
    public static function snapshot(?int $now = null): array
    {
        $now ??= time();
        $checks = [];
        foreach (Status::checks() as $key => $c) {
            // Kaynak adları ve hata metinleri cihaz adresi içerebilir: Merkez'e adres gitmez.
            $desc = in_array($key, ['sources', 'unknown'], true) ? '' : self::scrub((string) $c[2]);
            $checks[$key] = ['durum' => $c[0], 'baslik' => self::scrub((string) $c[1]), 'aciklama' => $desc];
        }
        $counts = Status::counts();
        $last = Db::value('SELECT MAX(last_seen_at) FROM sources WHERE is_active = 1');
        $job = Db::value('SELECT MAX(started_at) FROM job_runs');
        $dir = Store::dir('archive');
        $free = is_dir($dir) ? @disk_free_space($dir) : false;
        $total = is_dir($dir) ? @disk_total_space($dir) : false;
        $credits = setting('tsa_credits');
        return [
            'musteri'     => (string) Config::get('musteri', ''),
            'kurum'       => setting('org_name'),
            'surum'       => DAMGA_VERSION,
            'zaman'       => date('c', $now),
            'zaman_unix'  => $now,
            'kontroller'  => $checks,
            'sayilar'     => [
                'kaynak'        => (int) ($counts['sources'] ?? 0),
                'bugun_bayt'    => (int) ($counts['today_bytes'] ?? 0),
                'saklanan_gun'  => (int) ($counts['kept'] ?? 0),
                'saklanan_bayt' => (int) ($counts['kept_bytes'] ?? 0),
            ],
            'son_kayit'   => $last ? date('c', (int) strtotime((string) $last)) : null,
            'son_calisma' => $job ? date('c', (int) strtotime((string) $job)) : null,
            'tsa'         => Tsa::label(),
            'bakiye'      => $credits === '' ? null : (int) $credits,
            'disk'        => ['bos' => $free === false ? null : (int) $free, 'toplam' => $total === false ? null : (int) $total],
        ];
    }

    /**
     * Özeti yazar. Dizin config'de 'merkez_durum' ile verilir; tanımlı değilse
     * (tek kurumlu kurulum) hiçbir şey yapmaz. @return string|null yazılan dosya
     */
    public static function write(?string $dir = null, ?int $now = null): ?string
    {
        $dir ??= (string) Config::get('merkez_durum', '');
        if ($dir === '') {
            return null;
        }
        Store::ensure($dir);
        $json = json_encode(self::snapshot($now), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $file = rtrim($dir, '/') . '/durum.json';
        $tmp = $file . '.yeni';
        if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Durum özeti yazılamadı: $file");
        }
        return $file;
    }

    /**
     * Bir özeti değerlendirir: en kötü durum ve sorun başlıkları.
     * @return array{durum:string, sorunlar:list<string>, eski:bool}
     */
    public static function evaluate(?array $snap, ?int $now = null): array
    {
        $now ??= time();
        if (!$snap) {
            return ['durum' => 'crit', 'sorunlar' => ['Durum bilgisi yok: zamanlayıcı henüz çalışmadı ya da dosya okunamıyor'], 'eski' => true];
        }
        $worst = 'ok';
        $issues = [];
        if (!empty($snap['bozuk'])) {
            $worst = 'crit';
            $issues[] = 'Durum dosyası bozuk: beklenen biçimde değil';
        }
        foreach ((array) ($snap['kontroller'] ?? []) as $c) {
            $st = (string) ($c['durum'] ?? 'crit');
            if (!isset(self::RANK[$st])) {
                $st = 'crit';
            }
            if ($st !== 'ok') {
                $issues[] = (string) ($c['baslik'] ?? '?');
            }
            if (self::RANK[$st] > self::RANK[$worst]) {
                $worst = $st;
            }
        }
        $age = $now - (int) ($snap['zaman_unix'] ?? 0);
        $stale = $age > self::STALE;
        if ($stale) {
            $worst = 'crit';
            array_unshift($issues, 'Durum bilgisi ' . self::minutes($age) . ' gelmiyor: zamanlayıcı çalışmıyor olabilir');
        } elseif ($age < -self::STALE) {
            $worst = 'crit';
            array_unshift($issues, 'Durum bilgisinin zamanı ileride: saat ayarını kontrol edin');
        }
        return ['durum' => $worst, 'sorunlar' => $issues, 'eski' => $stale];
    }

    /**
     * Müşteriden gelen özeti beklenen türlere çevirir. Uymayan alan boş
     * bırakılır ve özet 'bozuk' işaretlenir; bir müşterinin hatalı dosyası
     * diğerlerinin görünmesini engellemez.
     */
    public static function normalize(mixed $d): array
    {
        $bad = !is_array($d) || !is_array($d['kontroller'] ?? null) || !is_int($d['zaman_unix'] ?? null);
        $d = is_array($d) ? $d : [];
        $str = static function (mixed $v, int $max = 200) use (&$bad): ?string {
            if ($v === null) {
                return null;
            }
            if (!is_string($v)) {
                $bad = true;
                return null;
            }
            return mb_substr($v, 0, $max);
        };
        $int = static function (mixed $v) use (&$bad): ?int {
            if ($v !== null && (!is_int($v) || $v < 0)) {
                $bad = true;
                return null;
            }
            return $v;
        };
        $time = static function (mixed $v) use ($str, &$bad): ?string {
            $v = $str($v, 40);
            if ($v !== null && strtotime($v) === false) {
                $bad = true;
                return null;
            }
            return $v;
        };
        $sub = static function (string $k) use ($d, &$bad): array {
            $v = $d[$k] ?? [];
            if (!is_array($v)) {
                $bad = true;
                return [];
            }
            return $v;
        };
        $checks = [];
        foreach (array_slice($sub('kontroller'), 0, 40, true) as $k => $c) {
            if (!is_array($c)) {
                $bad = true;
                continue;
            }
            $st = $str($c['durum'] ?? null);
            if ($st === null || !isset(self::RANK[$st])) {
                $bad = true;
                $st = 'crit';
            }
            $checks[mb_substr((string) $k, 0, 40)] = ['durum' => $st, 'baslik' => $str($c['baslik'] ?? null) ?? '?', 'aciklama' => $str($c['aciklama'] ?? null, 500) ?? ''];
        }
        $n = $sub('sayilar');
        $disk = $sub('disk');
        $out = [
            'musteri'     => $str($d['musteri'] ?? null),
            'kurum'       => $str($d['kurum'] ?? null),
            'surum'       => $str($d['surum'] ?? null, 20),
            'zaman'       => $time($d['zaman'] ?? null),
            'zaman_unix'  => $int($d['zaman_unix'] ?? null) ?? 0,
            'kontroller'  => $checks,
            'sayilar'     => array_map(static fn (string $k) => $int($n[$k] ?? null) ?? 0, ['kaynak' => 'kaynak', 'bugun_bayt' => 'bugun_bayt',
                'saklanan_gun' => 'saklanan_gun', 'saklanan_bayt' => 'saklanan_bayt']),
            'son_kayit'   => $time($d['son_kayit'] ?? null),
            'son_calisma' => $time($d['son_calisma'] ?? null),
            'tsa'         => $str($d['tsa'] ?? null),
            'bakiye'      => $int($d['bakiye'] ?? null),
            'disk'        => ['bos' => $int($disk['bos'] ?? null), 'toplam' => $int($disk['toplam'] ?? null)],
        ];
        return $out + ['bozuk' => $bad];
    }

    /**
     * Merkezde tüm müşterilerin özetlerini okur.
     * @return list<array{ad:string, ozet:?array, degerlendirme:array}>
     */
    public static function read(string $root = '/var/lib/damga-musteri', ?int $now = null): array
    {
        $out = [];
        foreach (glob(rtrim($root, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (!self::validName($name)) {
                continue;
            }
            $file = "$dir/durum/durum.json";
            $snap = null;
            // Dosyayı müşterinin kullanıcısı yazar: bağlantı, boru ya da dev dosya okunmaz.
            if (is_file($file) && !is_link($file) && is_readable($file)) {
                $raw = (string) file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
                $snap = self::normalize(strlen($raw) > self::MAX_BYTES ? null : json_decode($raw, true, 8));
            }
            $out[] = ['ad' => $name, 'ozet' => $snap, 'degerlendirme' => self::evaluate($snap, $now)];
        }
        usort($out, static fn ($a, $b) => [self::RANK[$b['degerlendirme']['durum']], $a['ad']] <=> [self::RANK[$a['degerlendirme']['durum']], $b['ad']]);
        return $out;
    }

    /** Uyarı e-postası için sorunların parmak izi: aynı sorunlar için tekrar tekrar ileti gitmesin. */
    public static function fingerprint(array $rows): string
    {
        $parts = [];
        foreach ($rows as $r) {
            if ($r['degerlendirme']['durum'] !== 'ok') {
                $issues = array_map(static fn ($s) => preg_replace('/\d+/', '#', $s), $r['degerlendirme']['sorunlar']);
                $parts[] = $r['ad'] . ':' . $r['degerlendirme']['durum'] . ':' . implode('|', $issues);
            }
        }
        return $parts ? hash('sha256', implode("\n", $parts)) : '';
    }

    /** IP adreslerini metinden çıkarır. */
    public static function scrub(string $text): string
    {
        $text = (string) preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '[adres]', $text);
        return (string) preg_replace('/(?<![\w:])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i', '[adres]', $text);
    }

    private static function minutes(int $sec): string
    {
        return $sec >= 7200 ? intdiv($sec, 3600) . ' saattir' : max(1, intdiv($sec, 60)) . ' dakikadır';
    }
}
