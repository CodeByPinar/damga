<?php
declare(strict_types=1);

// Kullanım: php bin/create-user.php <e-posta> "<Ad Soyad>" <admin|operator|viewer>
// Parola rastgele üretilir ve YALNIZCA bir kez ekrana yazılır.

require __DIR__ . '/../src/bootstrap.php';

use Damga\Db;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
[$_, $email, $name, $role] = $argv + [null, null, null, 'admin'];
if (!$email || !$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !isset(ROLES[$role])) {
    fwrite(STDERR, "Kullanım: php bin/create-user.php <e-posta> \"<Ad Soyad>\" <admin|operator|viewer>\n");
    exit(2);
}
$email = mb_strtolower($email);
if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) {
    fwrite(STDERR, "Bu e-posta zaten kayıtlı: $email\n");
    exit(1);
}

$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
$password = '';
for ($i = 0; $i < 20; $i++) {
    $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
}

$id = Db::insert('INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)',
    [$email, $name, $role, password_hash($password, PASSWORD_DEFAULT)]);
Db::exec("INSERT INTO audit_log (user_id, action, entity, entity_id, detail, ip) VALUES (NULL, 'user.create', 'user', ?, ?, 'cli')",
    [(string) $id, json_encode(['email' => $email, 'role' => $role])]);

echo "Kullanıcı oluşturuldu: $email ($role)\n";
echo "Geçici parola: $password\n";
echo "Bu parola bir daha gösterilmeyecek.\n";
