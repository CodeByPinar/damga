<?php
declare(strict_types=1);

// Kullanım: php bin/migrate.php
// db_migrate hesabıyla çalışır (TRIGGER/CREATE yetkisi olan tek hesap).
// Uygulanmış dosyaları schema_migrations tablosunda tutar; tekrar
// çalıştırmak güvenlidir.

require __DIR__ . '/../src/bootstrap.php';

use Damga\Config;
use Damga\Crypt;
use Damga\Db;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!is_array(Config::get('db_migrate'))) {
    fwrite(STDERR, "Şema hesabı okunamadı. Ayar yalnızca root'un okuduğu migrate.php dosyasında; root olarak çalıştırın.\n");
    exit(1);
}
$pdo = Db::connect('db_migrate');
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    name VARCHAR(100) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$done = $pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);

$files = glob(__DIR__ . '/../database/migrations/*.sql');
sort($files);
$applied = 0;

foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) {
        continue;
    }
    $sql = file_get_contents($file);
    $statements = split_sql($sql);
    echo "→ $name (" . count($statements) . " ifade)\n";
    foreach ($statements as $i => $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            fwrite(STDERR, "HATA $name ifade #" . ($i + 1) . ': ' . $e->getMessage() . "\n");
            exit(1);
        }
    }
    $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
    $applied++;
}

if ($n = Crypt::encryptExisting($pdo)) {
    echo "$n kullanıcının 2FA anahtarı şifrelendi.\n";
}
echo $applied ? "$applied migration uygulandı.\n" : "Veritabanı güncel.\n";

/**
 * Normal dosyalar satır sonundaki ";" ile, ilk satırı "-- delimiter //"
 * olan dosyalar tek başına "//" satırlarıyla bölünür (tetikleyiciler).
 */
function split_sql(string $sql): array
{
    $sql = str_replace("\r\n", "\n", $sql);
    if (str_starts_with(ltrim($sql), '-- delimiter //')) {
        $parts = preg_split('/^\/\/\s*$/m', $sql);
    } else {
        $parts = preg_split('/;\s*$/m', $sql);
    }
    $out = [];
    foreach ($parts as $p) {
        // Yalnızca yorumdan oluşan parçaları at.
        $code = trim(preg_replace('/^\s*--.*$/m', '', $p));
        if ($code !== '') {
            $out[] = trim($p);
        }
    }
    return $out;
}
