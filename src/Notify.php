<?php
declare(strict_types=1);

namespace Damga;

/**
 * E-posta uyarıları. Alıcılar: etkin yöneticiler ve operatörler.
 * Aynı uyarı aynı gün bir kez gider (mail_log: kind + ref + gün).
 */
final class Notify
{
    public static function team(): array
    {
        return Db::all("SELECT id, name, email FROM users WHERE is_active = 1 AND role IN ('admin','operator') ORDER BY id");
    }

    public static function all(): int
    {
        return self::silentSources();
    }

    /** Belirlenen süreden uzun log gelmeyen etkin kaynaklar. Sessizlik başına bir uyarı. */
    public static function silentSources(): int
    {
        $hours = max(1, (int) setting('silent_hours', '6'));
        $rows = Db::all(
            'SELECT * FROM sources WHERE is_active = 1
                AND COALESCE(last_seen_at, created_at) < NOW() - INTERVAL ? HOUR
                AND (silent_alert_at IS NULL OR silent_alert_at < COALESCE(last_seen_at, created_at))',
            [$hours]
        );
        foreach ($rows as $s) {
            $subject = "Damga: {$s['name']} kaynağından $hours saattir kayıt gelmiyor";
            $body = "Kaynak   : {$s['name']} ({$s['host']})\n"
                . 'Son kayıt: ' . ($s['last_seen_at'] ? fmt_date($s['last_seen_at'], true) : 'hiç gelmedi') . "\n\n"
                . "Cihazın syslog ayarını, ağ bağlantısını ve sunucudaki güvenlik duvarını kontrol edin.\n"
                . 'Kaynak: ' . self::url('/sources/' . $s['id']) . "\n";
            self::toTeam('silent', (string) $s['id'], $subject, $body);
            Db::exec('UPDATE sources SET silent_alert_at = NOW() WHERE id = ?', [$s['id']]);
        }
        return count($rows);
    }

    public static function verifyFailed(int $runId, int $failed): void
    {
        self::toTeam('verify', (string) $runId, "Damga: doğrulamada $failed kayıtta sorun bulundu",
            "Arşiv doğrulaması #$runId, $failed mühürlü günde sorun buldu (dosya yok, değişmiş ya da zincir kopuk).\n\n"
            . "Ayrıntı: " . self::url("/verify/$runId") . "\n");
    }

    public static function jobErrors(array $errors): void
    {
        self::toTeam('job', 'errors', 'Damga: zamanlayıcı hata verdi',
            "Son çalıştırmada hata oluştu:\n\n- " . implode("\n- ", array_slice($errors, 0, 20)) . "\n\nPanel: " . self::url('/') . "\n");
    }

    /** Ekibe gönderir; aynı gün aynı uyarı tekrarlanmaz. */
    private static function toTeam(string $kind, string $ref, string $subject, string $body): void
    {
        foreach (self::team() as $u) {
            $sent = Db::value('SELECT 1 FROM mail_log WHERE kind = ? AND ref = ? AND recipient = ? AND sent_on = CURDATE()', [$kind, $ref, $u['email']]);
            if (!$sent || $kind === 'silent') {
                self::send($kind, $u, $subject, $body, $ref);
            }
        }
    }

    /** Gönderir ve kaydeder. Dönüş: sent | failed | skipped. */
    public static function send(string $kind, array $user, string $subject, string $body, ?string $ref = null): string
    {
        $body .= "\n--\nDamga · " . setting('org_name') . "\nBu ileti otomatik gönderildi.\n";
        $status = 'sent';
        $err = null;
        if (Mailer::transport() === 'off') {
            $status = 'skipped';
        } else {
            try {
                Mailer::send($user['email'], $subject, $body);
            } catch (\Throwable $e) {
                $status = 'failed';
                $err = mb_substr($e->getMessage(), 0, 500);
                error_log('[damga] e-posta gönderilemedi: ' . $e->getMessage());
            }
        }
        Db::insert('INSERT INTO mail_log (kind, ref, recipient, user_id, subject, status, error, sent_on) VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE())',
            [$kind, $ref, $user['email'], $user['id'] ?? null, mb_substr($subject, 0, 255), $status, $err]);
        return $status;
    }

    public static function url(string $path): string
    {
        $base = rtrim((string) Config::get('app_url', ''), '/');
        return ($base !== '' ? $base : 'https://' . (gethostname() ?: 'localhost')) . $path;
    }
}
