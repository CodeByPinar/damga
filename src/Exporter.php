<?php
declare(strict_types=1);

namespace Damga;

/**
 * Yetkili makam talebi üzerine paket hazırlar (ZIP):
 *
 *   OKU-BENI.txt          talep, aralık, süzgeç, dosya listesi, doğrulama adımları
 *   eslesen-kayitlar.txt  süzgece uyan satırlar (süzgeç yoksa yok)
 *   kayitlar/…            mühürlü günlük dosyalar (.log.gz) ve damgaları (.tsr)
 *   SHA256SUMS            pakettki her dosyanın özeti
 *   ara-muhurler/…txt,.tsr  günlerin gün içindeki ara mühürleri ve damgaları
 *   tsa-kok.crt           damgaları doğrulamak için kök sertifika (varsa)
 *
 * Mühürlü dosyalar olduğu gibi konur; alıcı özeti ve damgayı kendisi doğrulayabilir.
 */
final class Exporter
{
    public const MAX_DAYS = 366;
    public const PREVIEW = 200;

    /** @return string paket kodu */
    public static function create(array $in, int $userId): string
    {
        $authority = trim(mb_substr((string) ($in['authority'] ?? ''), 0, 200));
        $letterNo = trim(mb_substr((string) ($in['letter_no'] ?? ''), 0, 100));
        $letterDate = date_or_null($in['letter_date'] ?? '', 'Yazı tarihi');
        $from = date_or_null($in['date_from'] ?? '', 'Başlangıç');
        $to = date_or_null($in['date_to'] ?? '', 'Bitiş');
        $filter = str_or_null($in['filter_text'] ?? '', 100);
        $note = str_or_null($in['note'] ?? '', 1000);
        $sources = id_list($in['sources'] ?? []);
        if ($authority === '' || $letterNo === '' || !$letterDate) {
            throw new \DomainException('Talep eden makamı, yazının sayısını ve tarihini girin.');
        }
        if (!$from || !$to) {
            throw new \DomainException('Tarih aralığını girin.');
        }
        if ($to < $from) {
            throw new \DomainException('Bitiş tarihi başlangıçtan önce olamaz.');
        }
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days >= self::MAX_DAYS) {
            throw new \DomainException('Tek pakette en fazla ' . self::MAX_DAYS . ' gün olabilir.');
        }
        if (!$sources) {
            throw new \DomainException('En az bir kaynak seçin.');
        }
        if ($filter !== null && mb_strlen($filter) < 3) {
            throw new \DomainException('Süzgeç en az 3 karakter olmalı (IP, MAC adresi ya da kullanıcı adı).');
        }
        $seals = self::seals($sources, $from, $to);
        if (!$seals) {
            throw new \DomainException('Seçilen aralıkta saklanan kayıt yok.');
        }

        $code = Seq::next('TLP');
        $dir = Store::dir('exports');
        Store::ensure($dir);
        $zipPath = Store::exportPath("$code.zip");
        $tmp = "$zipPath.part";
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Paket oluşturulamadı.');
        }
        $sums = [];
        $list = [];
        $cpModes = [];
        $matched = 0;
        $match = $filter !== null ? self::matcher($filter) : null;
        // Eşleşen satırlar diske yazılır: milyonlarca satır belleğe sığmaz.
        $hitsFile = "$zipPath.txt.part";
        try {
            $hits = $match ? fopen($hitsFile, 'wb') : null;
            if ($hits === false) {
                throw new \RuntimeException('Geçici dosya açılamadı.');
            }
            foreach ($seals as $s) {
                $gz = Store::archivePath($s['file_path']);
                if (!is_file($gz) || !hash_equals($s['sha256'], (string) hash_file('sha256', $gz))) {
                    throw new \DomainException("Mühürlü dosya bulunamadı ya da değişmiş: {$s['file_path']}. Doğrulama çalıştırın.");
                }
                $name = 'kayitlar/' . $s['file_path'];
                $zip->addFile($gz, $name);
                $sums[$name] = $s['sha256'];
                if ($s['token_path'] && is_file($t = Store::archivePath($s['token_path']))) {
                    $zip->addFile($t, 'kayitlar/' . $s['token_path']);
                    $sums['kayitlar/' . $s['token_path']] = hash_file('sha256', $t);
                }
                if ($match) {
                    $h = gzopen($gz, 'rb');
                    while (($line = gzgets($h)) !== false) {
                        if ($match($line)) {
                            $row = $s['host'] . ' | ' . rtrim($line, "\r\n") . "\n";
                            if (fwrite($hits, $row) !== strlen($row)) {
                                throw new \RuntimeException('Eşleşen kayıtlar yazılamadı (disk dolu olabilir).');
                            }
                            $matched++;
                        }
                    }
                    gzclose($h);
                } else {
                    $matched += (int) $s['line_count'];
                }
                $s['checkpoints'] = Db::all('SELECT c.id, c.taken_at, c.file_path, i.bytes, i.sha256, cs.token_path, cs.mode
                                               FROM checkpoint_items i JOIN checkpoints c ON c.id = i.checkpoint_id
                                               LEFT JOIN checkpoint_stamps cs ON cs.checkpoint_id = c.id
                                              WHERE i.source_id = ? AND i.day = ? AND i.part = ? ORDER BY i.bytes',
                    [$s['source_id'], $s['day'], $s['part']]);
                foreach ($s['checkpoints'] as $c) {
                    foreach (array_filter([$c['file_path'], $c['token_path']]) as $rel) {
                        $zn = 'ara-muhurler/' . basename($rel);
                        if (!isset($sums[$zn]) && is_file($f = Store::archivePath($rel))) {
                            $zip->addFile($f, $zn);
                            $sums[$zn] = hash_file('sha256', $f);
                        }
                    }
                    if ($c['mode']) {
                        $cpModes[$c['mode']] = true;
                    }
                }
                $list[] = $s;
            }
            if ($hits) {
                fclose($hits);
                $zip->addFile($hitsFile, 'eslesen-kayitlar.txt');
                $sums['eslesen-kayitlar.txt'] = hash_file('sha256', $hitsFile);
            }
            // Paketteki damgaları doğrulamak için gereken kök sertifikalar (tek dosyada).
            $bundle = '';
            foreach (array_unique(array_merge(array_filter(array_column($list, 'mode')), array_keys($cpModes))) as $m) {
                $c = $m === 'local' ? (string) Config::get('tsa.ca_public', '/etc/damga/tsa-ca.crt') : Tsa::caFile($m);
                if ($c !== '' && is_readable($c)) {
                    $bundle .= rtrim((string) file_get_contents($c)) . "\n";
                }
            }
            if ($bundle !== '') {
                $zip->addFromString('tsa-kok.crt', $bundle);
                $sums['tsa-kok.crt'] = hash('sha256', $bundle);
            }
            $readme = self::readme($code, compact('authority', 'letterNo', 'letterDate', 'from', 'to', 'filter', 'note', 'matched'), $list, isset($sums['tsa-kok.crt']));
            $zip->addFromString('OKU-BENI.txt', $readme);
            $sums['OKU-BENI.txt'] = hash('sha256', $readme);
            ksort($sums);
            $zip->addFromString('SHA256SUMS', implode('', array_map(static fn ($n, $h) => "$h  $n\n", array_keys($sums), $sums)));
            if (!$zip->close()) {
                throw new \RuntimeException('Paket yazılamadı.');
            }
        } catch (\Throwable $e) {
            // Yarım paket yazılmasın.
            unset($zip);
            if (is_file($tmp)) {
                unlink($tmp);
            }
            throw $e;
        } finally {
            if (is_file($hitsFile)) {
                unlink($hitsFile);
            }
        }
        rename($tmp, $zipPath);
        @chmod($zipPath, 0440);

        try {
            Db::insert(
                'INSERT INTO exports (code, authority, letter_no, letter_date, note, date_from, date_to, filter_text, source_ids,
                                      files_count, lines_matched, file_path, file_sha256, file_bytes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$code, $authority, $letterNo, $letterDate, $note, $from, $to, $filter, implode(',', $sources),
                 count($list), $matched, "$code.zip", hash_file('sha256', $zipPath), filesize($zipPath), $userId]
            );
        } catch (\Throwable $e) {
            @chmod($zipPath, 0640);
            @unlink($zipPath);
            throw $e;
        }
        Audit::log('export.create', 'export', $code, ['authority' => $authority, 'letter_no' => $letterNo, 'from' => $from, 'to' => $to,
            'filter' => $filter, 'sources' => $sources, 'files' => count($list), 'lines' => $matched]);
        return $code;
    }

    /** Aralıktaki, silinmemiş mühürler. */
    public static function seals(array $sourceIds, string $from, string $to): array
    {
        if (!$sourceIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $sourceIds));
        return Db::all(
            "SELECT s.*, src.host, src.name AS source_name, t.token_path, t.gen_time, t.serial, t.mode
               FROM seals s JOIN sources src ON src.id = s.source_id
               LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
              WHERE s.source_id IN ($in) AND s.day BETWEEN ? AND ? AND p.id IS NULL
           ORDER BY src.host, s.day, s.part",
            [$from, $to]
        );
    }

    /**
     * Süzgeç deseni. MAC adresi yazılmışsa ayraçtan bağımsız eşleşir
     * (3c:22:fb…, 3C-22-FB…, 3c22.fb…); IP adresi tam sınırla eşleşir
     * (10.0.0.1 araması 10.0.0.15'i bulmaz). Cisco ASA'nın "inside:10.0.0.1/443"
     * yazımı ve rsyslog'un denetim karakterleri yerine yazdığı #011 (sekme),
     * #012 gibi kodlar da sınır sayılır.
     */
    public static function pattern(string $f): string
    {
        $hex = strtolower(preg_replace('/[^0-9a-fA-F]/', '', $f));
        if (preg_match('/^([0-9a-fA-F]{2}[:\-.]?){5}[0-9a-fA-F]{2}$|^([0-9a-fA-F]{4}\.){2}[0-9a-fA-F]{4}$/', $f) && strlen($hex) === 12) {
            return '/' . implode('[:\-.]?', str_split($hex)) . '/i';
        }
        if (filter_var($f, FILTER_VALIDATE_IP)) {
            $colon = str_contains($f, ':') ? ':' : '';
            return '/(?:(?<![0-9a-fA-F.' . $colon . '])|(?<=#0[0-3][0-7]))' . preg_quote($f, '/') . '(?![0-9a-fA-F]|\.\d)/';
        }
        return '/' . preg_quote($f, '/') . '/iu';
    }

    /**
     * Satır süzgeci. Cihazlar UTF-8 dışında (ör. Windows-1254) satır da
     * gönderir; böyle bir satır atlanmaz: önce geçerli kısımları, sonra
     * Windows-1254 olarak çözülmüş hali aranır.
     * @return callable(string):bool
     */
    public static function matcher(string $f): callable
    {
        $re = self::pattern($f);
        $test = static function (string $s) use ($re): bool {
            $r = preg_match($re, $s);
            if ($r === false) {
                throw new \RuntimeException('Süzgeç uygulanamadı: ' . preg_last_error_msg());
            }
            return $r === 1;
        };
        if (!str_ends_with($re, 'u')) {
            return $test; // IP ve MAC desenleri bayt düzeyinde çalışır.
        }
        return static fn (string $line): bool => mb_check_encoding($line, 'UTF-8')
            ? $test($line)
            : $test(mb_scrub($line, 'UTF-8')) || $test(mb_convert_encoding($line, 'UTF-8', 'Windows-1254'));
    }

    /** Paketteki eşleşen satırlardan ilk bölümü (önizleme). */
    public static function preview(array $export, int $max = self::PREVIEW): array
    {
        $path = Store::exportPath($export['file_path']);
        if (!$export['filter_text'] || !is_file($path)) {
            return [];
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return [];
        }
        $h = $zip->getStream('eslesen-kayitlar.txt');
        $out = [];
        while ($h && count($out) < $max && ($line = fgets($h)) !== false) {
            $out[] = rtrim($line, "\n");
        }
        if ($h) {
            fclose($h);
        }
        $zip->close();
        return $out;
    }

    private static function readme(string $code, array $r, array $list, bool $hasCa): string
    {
        $org = setting('org_name');
        $lines = [
            "Damga — kayıt paketi $code",
            str_repeat('=', 60),
            '',
            "Hazırlayan    : $org",
            'Hazırlanma    : ' . date('d.m.Y H:i'),
            "Talep eden    : {$r['authority']}",
            "Yazı          : {$r['letterNo']} (" . fmt_date($r['letterDate']) . ')',
            'Aralık        : ' . fmt_date($r['from']) . ' – ' . fmt_date($r['to']),
            'Süzgeç        : ' . ($r['filter'] ?? 'yok (aralıktaki tüm kayıtlar)'),
            'Eşleşen satır : ' . fmt_int($r['matched']),
        ];
        if ($r['note']) {
            $lines[] = "Not           : {$r['note']}";
        }
        $lines[] = '';
        $lines[] = 'DOSYALAR';
        $lines[] = 'Her gün dosyası, gün kapandıktan sonra sıkıştırılıp SHA-256 özeti alınarak mühürlenmiştir.';
        $lines[] = 'Zincir değeri bir önceki günün zincirine bağlıdır; aradan gün çıkarılırsa zincir kopar.';
        $lines[] = '';
        foreach ($list as $s) {
            $lines[] = sprintf('%s  %s  %s', $s['host'], fmt_date($s['day']) . ($s['part'] > 1 ? " ({$s['part']}. parça)" : ''), $s['source_name']);
            $lines[] = "    dosya   : kayitlar/{$s['file_path']}  (" . fmt_int($s['line_count']) . ' satır)';
            $lines[] = "    sha256  : {$s['sha256']}";
            $lines[] = "    zincir  : {$s['chain']}";
            $lines[] = '    damga   : ' . ($s['token_path'] ? fmt_date($s['gen_time'], true) . " · seri {$s['serial']} · kayitlar/{$s['token_path']}" : 'yok');
            foreach ($s['checkpoints'] ?? [] as $c) {
                $lines[] = '    ara mühür: ' . fmt_date($c['taken_at'], true) . " · ilk {$c['bytes']} bayt · {$c['sha256']} · ara-muhurler/" . basename($c['file_path']);
            }
        }
        $lines[] = '';
        $lines[] = 'DOĞRULAMA (Linux, OpenSSL 3)';
        $lines[] = '1. Paketteki dosyaların bütünlüğü:';
        $lines[] = '     sha256sum -c SHA256SUMS';
        $lines[] = '2. Bir günün zaman damgası:';
        $lines[] = $hasCa
            ? '     openssl ts -verify -data kayitlar/<dosya>.log.gz -in kayitlar/<dosya>.tsr -CAfile tsa-kok.crt'
            : '     openssl ts -verify -data kayitlar/<dosya>.log.gz -in kayitlar/<dosya>.tsr -CAfile <zaman damgası sağlayıcısının kök sertifikası>';
        $lines[] = '3. Ara mühürler (gün içinde, gün kapanmadan alınan özetler):';
        $lines[] = '     openssl ts -verify -data ara-muhurler/<ara mühür>.txt -in ara-muhurler/<ara mühür>.tsr -CAfile tsa-kok.crt';
        $lines[] = '     zcat kayitlar/<dosya>.log.gz | head -c <bayt> | sha256sum';
        $lines[] = '   İkinci komutun çıktısı, ara mühür dosyasındaki o günün satırındaki özetle aynı olmalıdır. Böylece';
        $lines[] = '   kaydın o saate kadarki kısmının, ara mühürün zaman damgasındaki anda var olduğu ve sonradan';
        $lines[] = '   değişmediği gösterilir. Ara mühür dosyası aynı saatteki diğer cihazların özetlerini de içerir.';
        $lines[] = '4. Kayıtları okumak:';
        $lines[] = '     zcat kayitlar/<dosya>.log.gz | less';
        $lines[] = '';
        $lines[] = 'Zaman damgası: ' . Tsa::label() . '.';
        if (Tsa::mode() === 'local') {
            $lines[] = 'Yerel zaman damgası kurumun kendi sunucusunda üretilir; nitelikli elektronik zaman damgası değildir.';
        }
        $modes = array_unique(array_filter(array_column($list, 'mode')));
        if (count($modes) > 1 || ($modes && reset($modes) !== Tsa::mode())) {
            $lines[] = 'Bu paketteki günler farklı zaman damgası sağlayıcılarıyla damgalanmış olabilir; her damga kendi sağlayıcısının kök sertifikasıyla doğrulanır.';
        }
        return implode("\n", $lines) . "\n";
    }
}
