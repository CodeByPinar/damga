<?php
declare(strict_types=1);

namespace Damga;

/**
 * Veritabanında duran gizli değerleri (2FA anahtarı) şifreler: AES-256-GCM.
 *
 * Anahtar veritabanında ve yedeklerinde değil, /etc/damga/app-key.php
 * dosyasındadır (install.sh üretir). Yedek ya da veritabanı dökümü tek
 * başına ele geçerse 2FA kodu üretilemez.
 */
final class Crypt
{
    private const PREFIX = 'v1:';

    public static function available(): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', (string) Config::get('app_key', '')) === 1;
    }

    private static function key(): string
    {
        if (!self::available()) {
            throw new \RuntimeException('Uygulama anahtarı yok (app-key.php). install.sh betiğini yeniden çalıştırın.');
        }
        return (string) hex2bin((string) Config::get('app_key'));
    }

    /** $context değerin ait olduğu kaydı bağlar: başka kullanıcının satırına kopyalanan değer çözülmez. */
    public static function encrypt(string $plain, string $context): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $enc = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
        if ($enc === false) {
            throw new \RuntimeException('Değer şifrelenemedi.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $enc);
    }

    public static function decrypt(string $value, string $context): string
    {
        // 0.4.1 ve öncesinden kalan düz değer (migrate.php şifreler).
        if (!self::encrypted($value)) {
            return $value;
        }
        $raw = (string) base64_decode(substr($value, strlen(self::PREFIX)), true);
        $plain = strlen($raw) > 28
            ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context)
            : false;
        if ($plain === false) {
            throw new \RuntimeException('Şifreli değer çözülemedi: app-key.php bu veritabanına ait değil.');
        }
        return $plain;
    }

    public static function encrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    /** Düz duran 2FA anahtarlarını şifreler. @return int şifrelenen kayıt */
    public static function encryptExisting(\PDO $pdo): int
    {
        if (!self::available()) {
            return 0;
        }
        $n = 0;
        $up = $pdo->prepare('UPDATE users SET totp_secret = ? WHERE id = ? AND totp_secret = ?');
        foreach ($pdo->query("SELECT id, totp_secret FROM users WHERE totp_secret IS NOT NULL AND totp_secret <> ''")->fetchAll(\PDO::FETCH_ASSOC) as $u) {
            if (!self::encrypted($u['totp_secret'])) {
                $up->execute([self::encrypt($u['totp_secret'], 'totp:' . $u['id']), $u['id'], $u['totp_secret']]);
                $n += $up->rowCount();
            }
        }
        return $n;
    }
}
