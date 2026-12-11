<?php
declare(strict_types=1);

namespace Damga;

/**
 * Saatlik ara mühür.
 *
 * Gün dosyası ancak gün kapanınca mühürlenir; o zamana kadar kayıt sunucuda
 * mühürsüz durur. Ara mühür bu süreyi kısaltır: her aralıkta (varsayılan 60
 * dakika) açık gün dosyalarının o ana kadarki içeriğinin SHA-256 özeti alınır
 * ve tek bir metin dosyasına yazılır:
 *
 *   Damga ara mühür v1
 *   zaman: 2026-12-11T14:00:03+03:00
 *   onceki: <önceki ara mührün zinciri>
 *   10.10.0.1|2026-12-11|1|482113|<ilk 482113 baytın sha256'sı>
 *   ...
 *
 * Dosya arşive konur (checkpoints/YYYY/AA/GG/…txt), zincire eklenir ve zaman
 * damgası alınır. Gün mühürlendiğinde ve her doğrulamada, mühürlü dosyanın bu
 * özetlerle başladığı denetlenir. Böylece bir kaydın fark edilmeden
 * değiştirilebileceği süre ara mühür aralığıyla sınırlı kalır.
 *
 * Bağımsız doğrulama (dışa aktarım paketinde):
 *   openssl ts -verify -data ara-muhurler/X.txt -in ara-muhurler/X.tsr -CAfile tsa-kok.crt
 *   zcat kayitlar/<dosya>.log.gz | head -c <bayt> | sha256sum
 */
final class Checkpoint
{
    private const CHUNK = 1 << 20;

    public static function minutes(): int
    {
        $m = (int) setting('checkpoint_minutes', '60');
        return $m <= 0 ? 0 : max(10, min(1440, $m));
    }

    /**
     * Aralık dolduysa ara mühür alır. Önceki ara mühürlerdeki özetlerin hâlâ
     * tuttuğunu da denetler; tutmayanlar $errors'a yazılır.
     * @return int|null yeni ara mühür id'si (gerek yoksa null)
     */
    public static function take(bool $force = false, array &$errors = []): ?int
    {
        if (!$force && self::minutes() === 0) {
            return null;
        }
        $last = Db::one('SELECT * FROM checkpoints ORDER BY id DESC LIMIT 1');
        // Zamanlayıcı 10 dakikada bir çalışır; 5 dakika pay bırakılır.
        if (!$force && $last && strtotime((string) $last['taken_at']) > time() - self::minutes() * 60 + 300) {
            return null;
        }

        $items = [];
        foreach (Sealer::spoolHosts() as $host => $dir) {
            $sid = Db::value('SELECT id FROM sources WHERE host = ?', [$host]);
            if (!$sid) {
                continue;
            }
            $files = glob("$dir/*.log") ?: [];
            sort($files);
            foreach ($files as $f) {
                if (!preg_match('/^(\d{4}-\d{2}-\d{2})\.log$/', basename($f), $m) || !is_date($m[1])) {
                    continue;
                }
                $day = $m[1];
                $part = (int) Db::value('SELECT COALESCE(MAX(part), 0) + 1 FROM seals WHERE source_id = ? AND day = ?', [(int) $sid, $day]);
                clearstatcache(true, $f);
                $size = (int) filesize($f);
                if ($size === 0) {
                    continue;
                }
                $prev = Db::all('SELECT bytes, sha256 FROM checkpoint_items WHERE source_id = ? AND day = ? AND part = ? ORDER BY bytes',
                    [(int) $sid, $day, $part]);
                [$sha, $bad] = self::prefixHashes($f, $size, $prev, false);
                foreach ($bad as $b) {
                    $errors[] = "ara mühür: $host $day dosyası ara mühürden sonra değişmiş ($b)";
                }
                $items[] = ['host' => $host, 'source_id' => (int) $sid, 'day' => $day, 'part' => $part, 'bytes' => $size, 'sha256' => $sha];
            }
        }
        if (!$items) {
            return null;
        }
        // Son ara mühürden bu yana hiçbir dosya büyümediyse yeni damga harcanmaz.
        if ($last && !$force) {
            $was = [];
            foreach (Db::all('SELECT source_id, day, part, bytes FROM checkpoint_items WHERE checkpoint_id = ?', [$last['id']]) as $r) {
                $was["{$r['source_id']}|{$r['day']}|{$r['part']}"] = (int) $r['bytes'];
            }
            $same = true;
            foreach ($items as $i) {
                if (($was["{$i['source_id']}|{$i['day']}|{$i['part']}"] ?? -1) !== $i['bytes']) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return null;
            }
        }

        $now = new \DateTimeImmutable();
        $rel = sprintf('checkpoints/%s/%s.txt', $now->format('Y/m/d'), $now->format('Ymd-His') . '-' . bin2hex(random_bytes(2)));
        $path = Store::archivePath($rel);
        Store::ensure(dirname($path));

        return Db::tx(static function () use ($items, $now, $rel, $path) {
            $prev = (string) (Db::value('SELECT chain FROM checkpoints ORDER BY id DESC LIMIT 1 FOR UPDATE') ?: Sealer::ZERO);
            $text = "Damga ara mühür v1\nzaman: " . $now->format('c') . "\nonceki: $prev\n";
            foreach ($items as $i) {
                $text .= "{$i['host']}|{$i['day']}|{$i['part']}|{$i['bytes']}|{$i['sha256']}\n";
            }
            if (file_put_contents($path, $text, LOCK_EX) !== strlen($text)) {
                throw new \RuntimeException("Ara mühür dosyası yazılamadı: $rel");
            }
            @chmod($path, 0440);
            $sha = hash('sha256', $text);
            try {
                $id = Db::insert('INSERT INTO checkpoints (taken_at, file_path, sha256, prev_chain, chain) VALUES (?, ?, ?, ?, ?)',
                    [$now->format('Y-m-d H:i:s'), $rel, $sha, $prev, self::chain($prev, $sha)]);
                foreach ($items as $i) {
                    Db::insert('INSERT INTO checkpoint_items (checkpoint_id, source_id, day, part, bytes, sha256) VALUES (?, ?, ?, ?, ?, ?)',
                        [$id, $i['source_id'], $i['day'], $i['part'], $i['bytes'], $i['sha256']]);
                }
            } catch (\Throwable $e) {
                @chmod($path, 0640);
                @unlink($path);
                throw $e;
            }
            return $id;
        });
    }

    public static function chain(string $prev, string $sha): string
    {
        return hash('sha256', "$prev|$sha");
    }

    /** Damgası olmayan ara mühürler için zaman damgası alır. @return int alınan damga */
    public static function stamp(int $limit = 200, array &$errors = []): int
    {
        if (Tsa::mode() === 'off') {
            return 0;
        }
        $n = 0;
        $rows = Db::all('SELECT c.* FROM checkpoints c LEFT JOIN checkpoint_stamps s ON s.checkpoint_id = c.id
                          WHERE s.id IS NULL ORDER BY c.id LIMIT ' . $limit);
        foreach ($rows as $c) {
            $tokRel = preg_replace('/\.txt$/', '.tsr', $c['file_path']);
            $tok = Store::archivePath($tokRel);
            try {
                if (is_file($tok)) {
                    throw new \RuntimeException("Damga dosyası zaten var: $tokRel");
                }
                $info = Tsa::stamp($c['sha256'], $tok);
                Db::insert('INSERT INTO checkpoint_stamps (checkpoint_id, mode, tsa_name, gen_time, serial, token_path, token_sha256) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$c['id'], Tsa::mode(), mb_substr(Tsa::name(), 0, 255), $info['gen_time'], mb_substr($info['serial'], 0, 80), $tokRel, hash_file('sha256', $tok)]);
                $n++;
            } catch (\Throwable $e) {
                $errors[] = "ara mühür damgası #{$c['id']}: " . mb_substr($e->getMessage(), 0, 400);
                if (Tsa::external()) {
                    break;
                }
            }
        }
        return $n;
    }

    /**
     * Mühürlü (sıkıştırılmış) gün dosyasının ara mühürlerdeki özetlerle
     * başladığını denetler. @return list<string> tutmayanların açıklaması
     */
    public static function verifySeal(array $seal, string $gzPath): array
    {
        $items = Db::all('SELECT i.bytes, i.sha256, c.taken_at FROM checkpoint_items i JOIN checkpoints c ON c.id = i.checkpoint_id
                           WHERE i.source_id = ? AND i.day = ? AND i.part = ? ORDER BY i.bytes',
            [$seal['source_id'], $seal['day'], $seal['part']]);
        if (!$items) {
            return [];
        }
        [, $bad] = self::prefixHashes($gzPath, null, $items, true);
        return $bad;
    }

    /** Bu mühür kaç ara mühürde geçiyor. @return array{n:int, first:?string, last:?string, bytes:int} */
    public static function forSeal(array $seal): array
    {
        $r = Db::one('SELECT COUNT(*) AS n, MIN(c.taken_at) AS first, MAX(c.taken_at) AS last, MAX(i.bytes) AS bytes
                        FROM checkpoint_items i JOIN checkpoints c ON c.id = i.checkpoint_id
                       WHERE i.source_id = ? AND i.day = ? AND i.part = ?', [$seal['source_id'], $seal['day'], $seal['part']]);
        return ['n' => (int) ($r['n'] ?? 0), 'first' => $r['first'] ?? null, 'last' => $r['last'] ?? null, 'bytes' => (int) ($r['bytes'] ?? 0)];
    }

    /**
     * Ara mühür kayıtlarının kendisini denetler: dosya yerinde ve aynı mı,
     * zincir tutuyor mu, damga doğrulanıyor mu. @return list<array{id:int, detail:string}>
     */
    public static function verifyAll(): array
    {
        $out = [];
        $prev = Sealer::ZERO;
        $rows = Db::all('SELECT c.*, s.token_path, s.token_sha256, s.mode FROM checkpoints c
                           LEFT JOIN checkpoint_stamps s ON s.checkpoint_id = c.id ORDER BY c.id');
        foreach ($rows as $c) {
            $id = (int) $c['id'];
            if ($c['prev_chain'] !== $prev || $c['chain'] !== self::chain($c['prev_chain'], $c['sha256'])) {
                $out[] = ['id' => $id, 'detail' => 'Ara mühür zinciri kopuk.'];
            }
            $prev = $c['chain'];
            $path = Store::archivePath($c['file_path']);
            if (!is_file($path)) {
                $out[] = ['id' => $id, 'detail' => "Ara mühür dosyası yok: {$c['file_path']}"];
                continue;
            }
            if (!hash_equals($c['sha256'], (string) hash_file('sha256', $path))) {
                $out[] = ['id' => $id, 'detail' => "Ara mühür dosyası değişmiş: {$c['file_path']}"];
                continue;
            }
            if ($c['token_path']) {
                $tok = Store::archivePath($c['token_path']);
                if (!is_file($tok) || !hash_equals($c['token_sha256'], (string) hash_file('sha256', $tok))) {
                    $out[] = ['id' => $id, 'detail' => "Ara mühür damga dosyası yok ya da değişmiş: {$c['token_path']}"];
                } elseif (function_exists('proc_open')) {
                    try {
                        Tsa::verify($c['sha256'], $tok, $c['mode']);
                    } catch (\Throwable $e) {
                        $out[] = ['id' => $id, 'detail' => 'Ara mühür damgası doğrulanamadı: ' . mb_substr($e->getMessage(), 0, 300)];
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Dosyanın ilk baytlarının özetlerini tek geçişte hesaplar.
     * $size: tamamının özeti alınacak bayt sayısı (null: yalnızca $checks).
     * $checks: [bytes, sha256, (taken_at)] — bu uzunluktaki önekler beklenen özetle aynı mı.
     * @return array{0:?string,1:list<string>} [$size baytın özeti, tutmayanlar]
     */
    private static function prefixHashes(string $file, ?int $size, array $checks, bool $gz): array
    {
        $h = $gz ? gzopen($file, 'rb') : fopen($file, 'rb');
        if (!$h) {
            throw new \RuntimeException("Dosya açılamadı: $file");
        }
        $read = $gz ? static fn ($n) => gzread($h, $n) : static fn ($n) => fread($h, $n);
        $ctx = hash_init('sha256');
        $pos = 0;
        $bad = [];
        $targets = array_map(static fn ($c) => (int) $c['bytes'], $checks);
        if ($size !== null) {
            $targets[] = $size;
        }
        sort($targets);
        $want = [];
        foreach ($checks as $c) {
            $want[(int) $c['bytes']][] = $c;
        }
        $result = null;
        foreach (array_unique($targets) as $t) {
            while ($pos < $t) {
                $chunk = $read(min(self::CHUNK, $t - $pos));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($ctx, $chunk);
                $pos += strlen($chunk);
            }
            $digest = $pos === $t ? hash_final(hash_copy($ctx)) : null;
            foreach ($want[$t] ?? [] as $c) {
                $at = isset($c['taken_at']) ? ' · ara mühür ' . fmt_date((string) $c['taken_at'], true) : '';
                if ($digest === null) {
                    $bad[] = "dosya {$t} bayttan kısa$at";
                } elseif (!hash_equals($c['sha256'], $digest)) {
                    $bad[] = "ilk {$t} bayt farklı$at";
                }
            }
            if ($size !== null && $t === $size) {
                $result = $digest;
            }
        }
        $gz ? gzclose($h) : fclose($h);
        if ($size !== null && $result === null) {
            throw new \RuntimeException("Dosya okunurken kısaldı: $file");
        }
        return [$result, $bad];
    }
}
