<?php
declare(strict_types=1);

namespace Damga;

final class Config
{
    private static array $values = [];

    public static function load(?string $path = null): void
    {
        $candidates = array_filter([
            $path,
            getenv('DAMGA_CONFIG') ?: null,
            '/etc/damga/config.php',
            DAMGA_ROOT . '/config/config.php',
        ]);
        foreach ($candidates as $file) {
            if (is_file($file)) {
                $values = require $file;
                if (!is_array($values)) {
                    throw new \RuntimeException("Yapılandırma dosyası bir dizi döndürmeli: $file");
                }
                self::$values = $values;
                $provider = (string) ($values['tsa']['provider_file'] ?? dirname($file) . '/tsa-provider.php');
                if (is_file($provider) && is_readable($provider)) {
                    $p = require $provider;
                    if (is_array($p)) {
                        self::$values['tsa'] = $p + (self::$values['tsa'] ?? []);
                    }
                }
                return;
            }
        }
        throw new \RuntimeException(
            'Yapılandırma bulunamadı. config/config.example.php dosyasını /etc/damga/config.php olarak kopyalayın.'
        );
    }

    /** Yalnızca testler için: çalışma anında bir anahtarı ezer (ör. 'ldap'). */
    public static function set(string $key, mixed $value): void
    {
        $ref = &self::$values;
        foreach (explode('.', $key) as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
