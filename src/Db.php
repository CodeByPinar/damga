<?php
declare(strict_types=1);

namespace Damga;

use PDO;
use PDOException;

final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(string $section = 'db'): PDO
    {
        $cfg = Config::get($section);
        if (!is_array($cfg)) {
            throw new \RuntimeException("Veritabanı ayarı eksik: $section");
        }
        return new PDO($cfg['dsn'], $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // PHP 8.4+ sabiti Pdo\Mysql altında; Ubuntu 24.04 PHP 8.3 ile gelir.
            (class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND) => "SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci, time_zone = '+03:00'",
        ]);
    }

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect();
    }

    public static function use(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function all(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function exec(string $sql, array $params = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::exec($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    /** @template T @param callable():T $fn @return T */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        // İç içe çağrı: dıştaki işlem sahibidir, içteki yalnızca çalışır.
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Tetikleyicilerin SIGNAL SQLSTATE '45000' ile döndürdüğü iş kuralı
     * ihlalini kullanıcıya gösterilebilir mesaja çevirir; değilse null.
     */
    public static function ruleViolation(\Throwable $e): ?string
    {
        if ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === '45000') {
            return (string) ($e->errorInfo[2] ?? 'Veritabanı kuralı ihlali.');
        }
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 4025) {
            return 'Kayıt veritabanı kısıtına uymuyor: ' . ($e->errorInfo[2] ?? '');
        }
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
            preg_match("/Duplicate entry '(.*)' for key/", (string) ($e->errorInfo[2] ?? ''), $m);
            return 'Bu değer zaten kayıtlı' . (isset($m[1]) ? ': ' . $m[1] : '') . '.';
        }
        return null;
    }
}
