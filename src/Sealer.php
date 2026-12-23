<?php
declare(strict_types=1);

namespace Damga;

/**
 * Zamanlayıcının işi (bin/run.php, 10 dakikada bir, damga-seal kullanıcısıyla):
 *
 *   1. scan()   spool'daki kaynakları tanır, son log zamanını günceller.
 *   2. seal()   kapanmış günleri sıkıştırır, özetler, zincire ekler.
 *   3. Checkpoint::take()  açık gün dosyaları için saatlik ara mühür.
 *   4. stamp()  damgası olmayan mühürler ve ara mühürler için zaman damgası alır.
 *   5. purge()  saklama süresi dolan dosyaları siler (kaydı kalır).
 */
final class Sealer
{
    /** Bir dosyanın kapanmış sayılması için son yazmadan bu yana geçmesi gereken süre. */
    public const SETTLE_SECONDS = 600;

    public const ZERO = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Bugünün tarihi. Hem uygulamanın saat dilimine (Europe/Istanbul) hem
     * sistemin saat dilimine göre bakılır ve küçüğü alınır: rsyslog gün
     * dosyasını sistem saatine göre açar; dilimler farklıysa henüz yazılan
     * bir dosya erken mühürlenmesin.
     */
    public static function today(): string
    {
        $app = date('Y-m-d');
        $tz = is_readable('/etc/timezone') ? trim((string) file_get_contents('/etc/timezone')) : '';
        if ($tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $sys = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('Y-m-d');
            return min($app, $sys);
        }
        return $app;
    }

    /** Onay bekleyen (tanımsız) kaynak sınırı: sahte adreslerle liste ve arşiv doldurulamasın. */
    public const MAX_UNKNOWN = 100;

    /** Son taramada sınır yüzünden kaynak açılmayan adres sayısı. */
    public static int $waiting = 0;

    /**
     * Tanımsız adres için kaynak açar. Sınır doluysa null: kayıtlar gelen
     * dizininde bekler, tanımsız kaynaklar onaylanınca ya da kapatılınca işlenir.
     */
    private static function register(string $host): ?int
    {
        if ((int) Db::value('SELECT COUNT(*) FROM sources WHERE auto_registered = 1 AND is_active = 1') >= self::MAX_UNKNOWN) {
            return null;
        }
        $id = Db::insert('INSERT INTO sources (host, name, kind, auto_registered) VALUES (?, ?, ?, 1)', [$host, $host, 'other']);
        Audit::log('source.auto', 'source', $host, ['host' => $host]);
        return $id;
    }

    /** Çok müşterili kurulumda reddedilen kayıtların dosyası büyürse son 1 MB'ı saklanır. */
    public static function trimRejected(int $max = 20_000_000, int $keep = 1_000_000): bool
    {
        $f = Store::dir('spool') . '/reddedilen.log';
        clearstatcache(true, $f);
        if (!is_file($f) || is_link($f) || filesize($f) <= $max || !is_writable($f)) {
            return false;
        }
        // rsyslog dosyayı açık tutar ve sona ekler; bu yüzden silinmez, boşaltılır.
        $tail = (string) file_get_contents($f, false, null, filesize($f) - $keep);
        file_put_contents(Store::dir('state') . '/reddedilen-son.log', $tail);
        $h = fopen($f, 'r+b');
        ftruncate($h, 0);
        fclose($h);
        return true;
    }

    /** Diskte kalan boş alan yüzdesi; ölçülemiyorsa null. */
    public static function diskFree(): ?int
    {
        $d = Store::dir('archive');
        $free = is_dir($d) ? disk_free_space($d) : false;
        $total = is_dir($d) ? disk_total_space($d) : false;
        return $free === false || !$total ? null : (int) floor($free * 100 / $total);
    }

    /** Kaynak klasörlerini tarar. Tanımsız IP'den gelen log için kaynak açar. @return int yeni kaynak sayısı */
    public static function scan(?string $today = null): int
    {
        $today ??= self::today();
        $new = 0;
        self::$waiting = 0;
        foreach (self::spoolHosts() as $host => $dir) {
            if (!Db::value('SELECT 1 FROM sources WHERE host = ?', [$host])) {
                if (self::register($host) === null) {
                    self::$waiting++;
                    continue;
                }
                $new++;
            }
            $last = 0;
            foreach (glob("$dir/*.log") ?: [] as $f) {
                $last = max($last, (int) filemtime($f));
            }
            $todayFile = "$dir/$today.log";
            Db::exec('UPDATE sources SET last_seen_at = GREATEST(COALESCE(last_seen_at, FROM_UNIXTIME(0)), FROM_UNIXTIME(?)), today_bytes = ? WHERE host = ?',
                [$last, is_file($todayFile) ? (int) filesize($todayFile) : 0, $host]);
        }
        return $new;
    }

    /** @return array<string,string> host → spool dizini */
    public static function spoolHosts(): array
    {
        $out = [];
        foreach (glob(Store::dir('spool') . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $host = basename($d);
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $out[$host] = $d;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Kapanmış günleri mühürler. $settle: son yazmadan bu yana beklenecek
     * saniye (testlerde 0). @return int mühür sayısı
     */
    public static function seal(?string $today = null, int $settle = self::SETTLE_SECONDS, array &$errors = []): int
    {
        $today ??= self::today();
        $n = 0;
        foreach (self::spoolHosts() as $host => $dir) {
            if (!Db::value('SELECT 1 FROM sources WHERE host = ?', [$host]) && self::register($host) === null) {
                continue; // tanımsız kaynak sınırı dolu; run() uyarır
            }
            $files = glob("$dir/*.log") ?: [];
            sort($files);
            foreach ($files as $f) {
                if (!preg_match('/^(\d{4}-\d{2}-\d{2})\.log$/', basename($f), $m) || !is_date($m[1])) {
                    continue;
                }
                $day = $m[1];
                if ($day >= $today || filemtime($f) > time() - $settle) {
                    continue;
                }
                try {
                    $id = self::sealFile($host, $day, $f);
                    $n++;
                    $s = Db::one('SELECT * FROM seals WHERE id = ?', [$id]);
                    foreach (Checkpoint::verifySeal($s, Store::archivePath($s['file_path'])) as $b) {
                        $errors[] = "$host $day: mühürlenen dosya ara mühürle tutmuyor ($b)";
                    }
                } catch (\Throwable $e) {
                    $errors[] = "$host $day: " . $e->getMessage();
                }
            }
        }
        return $n;
    }

    /** Tek bir gün dosyasını mühürler. @return int mühür id */
    public static function sealFile(string $host, string $day, string $file): int
    {
        $sid = (int) (Db::value('SELECT id FROM sources WHERE host = ?', [$host]) ?? self::register($host)
            ?? throw new \DomainException('kaynak onayı bekliyor'));
        $part = (int) Db::value('SELECT COALESCE(MAX(part), 0) + 1 FROM seals WHERE source_id = ? AND day = ?', [$sid, $day]);
        $rel = sprintf('%s/%s/%s-%d.log.gz', $host, substr($day, 0, 4), $day, $part);
        $dest = Store::archivePath($rel);
        Store::ensure(dirname($dest));
        if (file_exists($dest)) {
            throw new \RuntimeException("Arşivde aynı adlı dosya var: $rel");
        }

        // Sıkıştır ve say.
        $tmp = $dest . '.part';
        $in = fopen($file, 'rb');
        $out = gzopen($tmp, 'wb9');
        if (!$in || !$out) {
            throw new \RuntimeException("Dosya açılamadı: $file");
        }
        $lines = 0;
        $raw = 0;
        while (($line = fgets($in)) !== false) {
            $raw += strlen($line);
            $lines++;
            gzwrite($out, $line);
        }
        fclose($in);
        gzclose($out);
        rename($tmp, $dest);
        @chmod($dest, 0440);
        $sha = hash_file('sha256', $dest);

        try {
            $id = Db::tx(static function () use ($sid, $day, $part, $rel, $raw, $dest, $lines, $sha) {
                $prev = (string) (Db::value('SELECT chain FROM seals WHERE source_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE', [$sid]) ?: self::ZERO);
                return Db::insert(
                    'INSERT INTO seals (source_id, day, part, file_path, raw_bytes, gz_bytes, line_count, sha256, prev_chain, chain)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$sid, $day, $part, $rel, $raw, filesize($dest), $lines, $sha, $prev, self::chain($prev, $sid, $day, $part, $sha)]
                );
            });
        } catch (\Throwable $e) {
            @chmod($dest, 0640);
            @unlink($dest);
            throw $e;
        }
        Db::exec('UPDATE sources SET last_seen_at = GREATEST(COALESCE(last_seen_at, FROM_UNIXTIME(0)), FROM_UNIXTIME(?)) WHERE id = ?',
            [(int) filemtime($file), $sid]);
        if (!@unlink($file)) {
            error_log("[damga] mühürlenen spool dosyası silinemedi: $file");
        }
        return $id;
    }

    public static function chain(string $prev, int $sourceId, string $day, int $part, string $sha): string
    {
        return hash('sha256', "$prev|$sourceId|$day|$part|$sha");
    }

    /** Damgası olmayan mühürler için zaman damgası alır. @return int alınan damga */
    public static function stamp(int $limit = 500, array &$errors = []): int
    {
        if (Tsa::mode() === 'off') {
            return 0;
        }
        $rows = Db::all(
            'SELECT s.* FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
              WHERE t.id IS NULL AND p.id IS NULL ORDER BY s.id LIMIT ' . $limit
        );
        $n = 0;
        foreach ($rows as $s) {
            $tokRel = Store::tokenRel($s['file_path']);
            $tok = Store::archivePath($tokRel);
            try {
                if (is_file($tok)) {
                    throw new \RuntimeException("Damga dosyası zaten var: $tokRel");
                }
                $info = Tsa::stamp($s['sha256'], $tok);
                Db::insert('INSERT INTO stamps (seal_id, mode, tsa_name, gen_time, serial, token_path, token_sha256) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$s['id'], Tsa::mode(), mb_substr(Tsa::name(), 0, 255), $info['gen_time'], mb_substr($info['serial'], 0, 80), $tokRel, hash_file('sha256', $tok)]);
                $n++;
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 500);
                Db::insert('INSERT INTO stamp_failures (seal_id, error) VALUES (?, ?)', [$s['id'], $msg]);
                $errors[] = "damga #{$s['id']}: $msg";
                // Sunucuya ulaşılamıyorsa diğerlerini denemenin anlamı yok.
                if (Tsa::external()) {
                    break;
                }
            }
        }
        return $n;
    }

    /** Kamu SM bakiyesini günde bir sorgular ve ayarlara yazar. */
    public static function credits(bool $force = false): ?int
    {
        if (Tsa::mode() !== 'kamusm') {
            return null;
        }
        $at = setting('tsa_credits_at');
        if (!$force && $at !== '' && strtotime($at) > time() - 86400) {
            return (int) setting('tsa_credits');
        }
        $n = Tsa::kamusmCredits();
        Db::exec('REPLACE INTO settings (k, v) VALUES (?, ?), (?, ?)', ['tsa_credits', (string) $n, 'tsa_credits_at', date('Y-m-d H:i:s')]);
        settings_reset();
        return $n;
    }

    public static function retentionDays(): int
    {
        return max(730, (int) setting('retention_days', '730'));
    }

    /** Saklama süresi dolan günlerin dosyalarını siler. @return int silinen gün */
    public static function purge(?string $today = null, array &$errors = []): int
    {
        $today ??= self::today();
        $limit = (new \DateTimeImmutable($today))->modify('-' . self::retentionDays() . ' days')->format('Y-m-d');
        $rows = Db::all('SELECT s.id, s.file_path FROM seals s LEFT JOIN purges p ON p.seal_id = s.id
                          WHERE p.id IS NULL AND s.day < ? ORDER BY s.id', [$limit]);
        $n = 0;
        foreach ($rows as $s) {
            try {
                Db::insert('INSERT INTO purges (seal_id, retention_days) VALUES (?, 0)', [$s['id']]);
                foreach ([$s['file_path'], Store::tokenRel($s['file_path'])] as $rel) {
                    $p = Store::archivePath($rel);
                    if (is_file($p)) {
                        @chmod($p, 0640);
                        if (!unlink($p)) {
                            $errors[] = "silinemedi: $rel";
                        }
                    }
                }
                $n++;
            } catch (\Throwable $e) {
                $errors[] = "saklama #{$s['id']}: " . (Db::ruleViolation($e) ?? $e->getMessage());
            }
        }
        return $n;
    }

    /** Zamanlayıcının tam çalışması. Aynı anda ikinci kopya çalışmaz. */
    public static function run(): array
    {
        Store::ensure(Store::dir('state'));
        $lock = fopen(Store::dir('state') . '/run.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['skipped' => true];
        }
        $jid = Db::insert('INSERT INTO job_runs (started_at) VALUES (NOW())');
        $errors = [];
        $r = ['new_sources' => 0, 'sealed' => 0, 'checkpoint' => 0, 'stamped' => 0, 'purged' => 0, 'verified' => 0];
        $step = static function (string $name, callable $fn) use (&$errors) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                $errors[] = "$name: " . $e->getMessage();
                return 0;
            }
        };
        $r['new_sources'] = $step('tarama', static fn () => self::scan());
        if (self::$waiting > 0) {
            $errors[] = self::$waiting . ' yeni adresin kayıtları bekletiliyor: onay bekleyen ' . self::MAX_UNKNOWN . ' tanımsız kaynak var. Kaynaklar sayfasında tanımlayın ya da kapatın.';
        }
        $free = $step('disk', static fn () => self::diskFree() ?? 100);
        if ($free < 5) {
            $errors[] = "Diskte yalnızca %$free boş alan kaldı; dolunca yeni kayıt yazılamaz.";
        }
        $step('reddedilen kayıtlar', static fn () => (int) self::trimRejected());
        $r['sealed'] = $step('mühür', static function () use (&$errors) { return self::seal(null, self::SETTLE_SECONDS, $errors); });
        $r['checkpoint'] = $step('ara mühür', static function () use (&$errors) { return Checkpoint::take(false, $errors) ? 1 : 0; });
        $r['stamped'] = $step('damga', static function () use (&$errors) { return self::stamp(500, $errors); });
        $step('ara mühür damgası', static function () use (&$errors) { return Checkpoint::stamp(200, $errors); });
        $step('bakiye', static fn () => self::credits());
        $r['purged'] = $step('saklama', static function () use (&$errors) { return self::purge(null, $errors); });
        $r['verified'] = $step('doğrulama', static fn () => Verifier::runDue());
        $step('bildirim', static fn () => Notify::all());
        Db::exec('UPDATE job_runs SET finished_at = NOW(), sealed = ?, stamped = ?, purged = ?, errors = ? WHERE id = ?',
            [$r['sealed'], $r['stamped'], $r['purged'], $errors ? mb_substr(implode("\n", $errors), 0, 60000) : null, $jid]);
        if ($errors) {
            $step('bildirim', static fn () => Notify::jobErrors($errors));
        }
        // Çok müşterili kurulumda Damga Merkez için durum özeti (tek kurumda kapalı).
        try {
            Merkez::write();
        } catch (\Throwable $e) {
            error_log('[damga] durum özeti: ' . $e->getMessage());
        }
        flock($lock, LOCK_UN);
        return $r + ['errors' => $errors];
    }
}
