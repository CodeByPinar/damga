<?php
declare(strict_types=1);

namespace Damga;

/** Panel özeti: kontrol listesi ve sayılar. */
final class Status
{
    /** Saatlik ara mühür. */
    public static function checkpoint(): array
    {
        $min = Checkpoint::minutes();
        if ($min === 0) {
            return ['warn', 'Ara mühür kapalı', 'Gün dosyaları yalnızca gün kapanınca mühürleniyor. Ayarlar → Süreler bölümünden açın.', '/settings'];
        }
        $last = Db::one('SELECT c.taken_at, s.id AS stamped FROM checkpoints c LEFT JOIN checkpoint_stamps s ON s.checkpoint_id = c.id ORDER BY c.id DESC LIMIT 1');
        $waiting = (int) Db::value('SELECT COUNT(*) FROM checkpoints c LEFT JOIN checkpoint_stamps s ON s.checkpoint_id = c.id
                                     WHERE s.id IS NULL AND c.taken_at < NOW() - INTERVAL 15 MINUTE');
        $todayBytes = (int) Db::value('SELECT COALESCE(SUM(today_bytes), 0) FROM sources WHERE is_active = 1');
        $every = $min % 60 === 0 ? ($min / 60) . ' saatte bir' : "$min dakikada bir";
        return match (true) {
            $todayBytes > 0 && (!$last || strtotime((string) $last['taken_at']) < time() - ($min * 2 + 15) * 60)
                => ['warn', 'Ara mühür gecikti', $last ? 'Son ara mühür ' . ago($last['taken_at']) . '.' : 'Henüz ara mühür alınmadı.', '/settings#zamanlayici'],
            $waiting > 0 && Tsa::mode() !== 'off'
                => ['warn', "$waiting ara mühür damga bekliyor", 'Bir sonraki çalışmada yeniden denenecek.', '/settings#zamanlayici'],
            default => ['ok', "Ara mühür $every", $last ? 'Son ara mühür ' . ago($last['taken_at']) . '.' : 'Açık gün dosyası oluşunca başlar.', '/settings'],
        };
    }

    /** Zaman damgası sağlayıcısı: dış sağlayıcı yoksa kurulum tamamlanmamış sayılır. */
    public static function tsa(): array
    {
        $per = max(1, (int) Db::value('SELECT COUNT(*) FROM sources WHERE is_active = 1'))
             + (Checkpoint::minutes() ? (int) ceil(1440 / Checkpoint::minutes()) : 0);
        $credits = setting('tsa_credits');
        return match (true) {
            Tsa::mode() === 'off'   => ['crit', 'Kurulum tamamlanmadı: zaman damgası kapalı', 'Kamu SM ya da RFC 3161 destekleyen bir zaman damgası sağlayıcısı tanımlayın.', '/settings#tsa'],
            Tsa::mode() === 'local' => ['crit', 'Kurulum tamamlanmadı: zaman damgası sağlayıcısı yok', 'Yerel damga yalnızca deneme ve kurum içi kanıt içindir. Kamu SM ya da RFC 3161 destekleyen bir sağlayıcı tanımlayın.', '/settings#tsa'],
            Tsa::mode() === 'kamusm' && $credits !== '' && (int) $credits < $per * 60
                                    => ['warn', "Kamu SM bakiyesi azaldı: $credits damga", 'Günde yaklaşık ' . $per . ' damga kullanılıyor. Bakiye bitince günler damgasız kalır.', '/settings#tsa'],
            default                 => ['ok', Tsa::label(), $credits !== '' && Tsa::mode() === 'kamusm' ? "Kalan bakiye: $credits damga." : 'Dış sağlayıcı tanımlı.', '/settings#tsa'],
        };
    }

    /**
     * Kontroller: [anahtar => [durum ok|warn|crit, başlık, açıklama, bağlantı]].
     */
    public static function checks(): array
    {
        $c = [];
        $job = Db::one('SELECT * FROM job_runs ORDER BY id DESC LIMIT 1');
        $jobAge = $job ? time() - (int) strtotime((string) ($job['finished_at'] ?? $job['started_at'])) : null;
        $c['job'] = match (true) {
            $job === null      => ['crit', 'Zamanlayıcı hiç çalışmadı', 'damga-run.timer etkin mi? sudo systemctl status damga-run.timer', '/settings#zamanlayici'],
            $jobAge > 1800     => ['crit', 'Zamanlayıcı ' . ago($job['started_at']) . ' çalıştı', 'Normalde 10 dakikada bir çalışır. Kapanan günler mühürlenmiyor.', '/settings#zamanlayici'],
            !empty($job['errors']) => ['warn', 'Zamanlayıcı son çalışmada hata verdi', mb_substr(strtok((string) $job['errors'], "\n"), 0, 160), '/settings#zamanlayici'],
            default            => ['ok', 'Zamanlayıcı çalışıyor', 'Son çalışma ' . ago($job['started_at']) . '.', '/settings#zamanlayici'],
        };

        $hours = max(1, (int) setting('silent_hours', '6'));
        $active = (int) Db::value('SELECT COUNT(*) FROM sources WHERE is_active = 1');
        $silent = Db::all('SELECT id, name FROM sources WHERE is_active = 1 AND COALESCE(last_seen_at, created_at) < NOW() - INTERVAL ? HOUR', [$hours]);
        $c['sources'] = match (true) {
            $active === 0 => ['crit', 'Kaynak yok', 'Güvenlik duvarı ve DHCP sunucunuzu bu sunucuya syslog gönderecek şekilde ayarlayın.', '/howto'],
            (bool) $silent => ['crit', count($silent) . " kaynaktan $hours saattir kayıt gelmiyor",
                implode(', ', array_column(array_slice($silent, 0, 4), 'name')) . (count($silent) > 4 ? '…' : ''), '/sources'],
            default => ['ok', "$active kaynaktan kayıt geliyor", "Son $hours saatte her etkin kaynaktan log alındı.", '/sources'],
        };
        $unknown = (int) Db::value('SELECT COUNT(*) FROM sources WHERE auto_registered = 1 AND is_active = 1');
        if ($unknown) {
            $c['unknown'] = ['warn', "$unknown tanımsız kaynak", 'Bu adreslerden log geliyor ve saklanıyor; ad ve tür verin.', '/sources'];
        }

        $unstamped = (int) Db::value('SELECT COUNT(*) FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
                                       WHERE t.id IS NULL AND p.id IS NULL');
        $c['stamps'] = match (true) {
            Tsa::mode() === 'off' => ['crit', 'Zaman damgası kapalı', 'Günlük dosyalar mühürleniyor ama zaman damgası alınmıyor (tsa.mode = off).', '/settings#tsa'],
            $unstamped > 0        => ['warn', "$unstamped gün damga bekliyor", self::lastStampError() ?? 'Bir sonraki çalışmada yeniden denenecek.', '/seals?stamp=missing'],
            default               => ['ok', 'Tüm günler zaman damgalı', Tsa::label() . '.', '/seals'],
        };

        $free = Sealer::diskFree();
        if ($free !== null) {
            $c['disk'] = match (true) {
                $free < 5  => ['crit', "Disk dolmak üzere: %$free boş", 'Dolunca yeni kayıt yazılamaz. Diski büyütün; hangi kaynağın büyüdüğüne bakın.', '/sources'],
                $free < 15 => ['warn', "Diskte %$free boş alan kaldı", 'Kaynaklar sayfasında bugünkü boyutlara bakın.', '/sources'],
                default    => ['ok', "Diskte %$free boş alan var", 'Kayıtlar ve arşiv için yer yeterli.', '/sources'],
            };
        }

        $c['tsa'] = self::tsa();
        $c['checkpoint'] = self::checkpoint();

        $v = Verifier::last();
        $days = max(1, (int) setting('verify_days', '7'));
        $c['verify'] = match (true) {
            $v === null => ['warn', 'Henüz doğrulama yapılmadı', 'İlk doğrulama zamanlayıcının bir sonraki çalışmasında yapılır.', '/verify'],
            (int) $v['failed'] > 0 => ['crit', "Son doğrulamada {$v['failed']} gün sorunlu", 'Dosya eksik, değişmiş ya da zincir kopuk. ' . fmt_date($v['finished_at'], true), '/verify/' . $v['id']],
            strtotime((string) $v['finished_at']) < time() - ($days + 1) * 86400 => ['warn', 'Doğrulama gecikti', 'Son doğrulama ' . ago($v['finished_at']) . '.', '/verify'],
            default => ['ok', 'Arşiv doğrulandı', fmt_int($v['checked']) . ' gün, ' . ago($v['finished_at']) . '. Değişen ya da eksik dosya yok.', '/verify/' . $v['id']],
        };

        $oldest = Db::value('SELECT MIN(s.day) FROM seals s LEFT JOIN purges p ON p.seal_id = s.id WHERE p.id IS NULL');
        $c['retention'] = ['ok', 'Saklama süresi ' . fmt_days(Sealer::retentionDays()),
            $oldest ? 'En eski saklanan gün: ' . fmt_date((string) $oldest) . '.' : 'Henüz mühürlü gün yok.', '/settings'];
        return $c;
    }

    public static function lastStampError(): ?string
    {
        $e = Db::value('SELECT error FROM stamp_failures ORDER BY id DESC LIMIT 1');
        return $e ? mb_substr((string) $e, 0, 160) : null;
    }

    public static function counts(): array
    {
        return Db::one(
            "SELECT (SELECT COUNT(*) FROM sources WHERE is_active = 1) AS sources,
                    (SELECT COALESCE(SUM(today_bytes), 0) FROM sources) AS today_bytes,
                    (SELECT COUNT(*) FROM seals) AS seals,
                    (SELECT COUNT(*) FROM seals s LEFT JOIN purges p ON p.seal_id = s.id WHERE p.id IS NULL) AS kept,
                    (SELECT COALESCE(SUM(s.gz_bytes), 0) FROM seals s LEFT JOIN purges p ON p.seal_id = s.id WHERE p.id IS NULL) AS kept_bytes,
                    (SELECT COALESCE(SUM(line_count), 0) FROM seals WHERE day >= CURDATE() - INTERVAL 30 DAY) AS lines30,
                    (SELECT COUNT(*) FROM exports) AS exports"
        ) ?? [];
    }
}
