<?php
declare(strict_types=1);

// Entegrasyon testleri — GERÇEK bir MariaDB'ye karşı çalışır ve test
// veritabanını SIFIRLAR. Asla üretim veritabanına yöneltmeyin.
//
//   DAMGA_CONFIG=tests/config.test.php php tests/run.php
//
// openssl komut satırı aracı gerekir (yerel zaman damgası). Dosyalar geçici
// bir dizinde oluşturulur ve sonunda silinir.

require __DIR__ . '/../src/bootstrap.php';

use Damga\Auth;
use Damga\Checkpoint;
use Damga\Config;
use Damga\Crypt;
use Damga\Db;
use Damga\Exporter;
use Damga\HttpError;
use Damga\Merkez;
use Damga\Notify;
use Damga\Sealer;
use Damga\Sources;
use Damga\Status;
use Damga\Store;
use Damga\Totp;
use Damga\Tsa;
use Damga\Verifier;

if (!str_contains((string) Config::get('db.dsn'), 'test')) {
    fwrite(STDERR, "Güvenlik: test veritabanı adında 'test' geçmeli.\n");
    exit(2);
}

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  \033[32m✓\033[0m $name\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  \033[31m✗\033[0m $name\n      " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
function ok(bool $cond, string $msg = 'beklenen koşul sağlanmadı'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}
function throws(callable $fn, string $contains = ''): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($contains !== '' && !str_contains($e->getMessage(), $contains)) {
            throw new \RuntimeException("Hata bekleniyordu ama mesaj farklı: {$e->getMessage()}");
        }
        return;
    }
    throw new \RuntimeException('Hata bekleniyordu, oluşmadı.' . ($contains ? " ($contains)" : ''));
}
function rrmdir(string $d): void
{
    if (!is_dir($d)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        if ($f->isLink()) {
            unlink($f->getPathname());
            continue;
        }
        @chmod($f->getPathname(), 0700);
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}

// ------------------------------------------------------------------ Sıfırla ve kur
echo "Test veritabanı sıfırlanıyor…\n";
$mig = Db::connect('db_migrate');
$mig->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($mig->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $mig->exec("DROP TABLE `$t`");
}
$mig->exec('SET FOREIGN_KEY_CHECKS = 1');
passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../bin/migrate.php'), $code);
ok($code === 0, 'migration başarısız');

$root = sys_get_temp_dir() . '/damga-test-' . bin2hex(random_bytes(4));
foreach (['spool', 'archive', 'exports', 'state'] as $k) {
    Config::set("paths.$k", "$root/$k");
    Store::ensure("$root/$k");
}
passthru('bash ' . escapeshellarg(__DIR__ . '/../deploy/tsa-local.sh') . ' ' . escapeshellarg("$root/tsa") . ' "Test Kurumu" > /dev/null', $code);
ok($code === 0, 'yerel TSA sertifikası üretilemedi');
Config::set('app_key', str_repeat('ab', 32));
Config::set('tsa', ['mode' => 'local', 'dir' => "$root/tsa", 'ca_public' => "$root/tsa/ca.crt"]);
register_shutdown_function(static fn () => rrmdir($root));

$_SESSION = [];
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    throw new \ErrorException($msg, 0, $no, $file, $line);
});
$mk = static fn (string $email, string $role): array => [
    'id' => Db::insert('INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)',
        [$email, ucfirst(strtok($email, '@')), $role, password_hash('x', PASSWORD_DEFAULT)]),
    'email' => $email, 'name' => ucfirst(strtok($email, '@')), 'role' => $role, 'totp_enabled' => 0,
];
$admin = $mk('admin@test.local', 'admin');
$op = $mk('operator@test.local', 'operator');
$viewer = $mk('viewer@test.local', 'viewer');
Auth::actAs($op);

$today = date('Y-m-d');
$day = static fn (int $ago): string => date('Y-m-d', strtotime("$today -$ago days"));
$put = static function (string $host, string $d, array $lines, ?int $mtime = null) use ($root): string {
    Store::ensure("$root/spool/$host");
    $f = "$root/spool/$host/$d.log";
    file_put_contents($f, implode("\n", $lines) . "\n", FILE_APPEND);
    touch($f, $mtime ?? strtotime($d) + 86000);
    return $f;
};

echo "\nŞema ve ayarlar\n";
test('migration tekrar çalıştırılabilir', function () {
    exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../bin/migrate.php'), $out, $code);
    ok($code === 0 && str_contains(implode("\n", $out), 'güncel'));
});
test('saklama süresi varsayılan 730 gün', fn () => ok(setting('retention_days') === '730' && Sealer::retentionDays() === 730));
test('730 günden kısa saklama süresi kaydedilmez (tetikleyici)', fn () => throws(
    fn () => Db::exec("REPLACE INTO settings (k, v) VALUES ('retention_days', '365')"), '730'));
test('uygulama hesabı tetikleyici silemez', fn () => throws(fn () => Db::exec('DROP TRIGGER trg_seal_bu')));

echo "\nKaynaklar\n";
$fw = Sources::save(['host' => '10.0.0.1', 'name' => 'Güvenlik duvarı', 'kind' => 'firewall']);
$dh = Sources::save(['host' => '10.0.0.2', 'name' => 'DHCP', 'kind' => 'dhcp']);
test('IP adresi olmayan kaynak kaydedilmez', fn () => throws(fn () => Sources::save(['host' => 'fw.local', 'name' => 'x', 'kind' => 'firewall']), 'IP'));
test('aynı IP için ikinci kaynak açılmaz', fn () => throws(fn () => Sources::save(['host' => '10.0.0.1', 'name' => 'x', 'kind' => 'firewall']), 'zaten'));
test('tanımsız adresten gelen log için kaynak kendiliğinden açılır', function () use ($put, $day) {
    $put('10.9.9.9', $day(0), ['x'], time());
    ok(Sealer::scan() === 1);
    $s = Db::one("SELECT * FROM sources WHERE host = '10.9.9.9'");
    ok($s && (int) $s['auto_registered'] === 1 && (int) $s['today_bytes'] === 2 && $s['last_seen_at'] !== null);
});
test('IP adresi olmayan spool dizini yok sayılır', function () use ($root) {
    Store::ensure("$root/spool/kotu-ad");
    ok(!array_key_exists('kotu-ad', Sealer::spoolHosts()));
});

echo "\nMühür\n";
$lines = static fn (string $d, string $host, int $n, string $extra = '') => array_map(
    static fn ($i) => "{$d}T10:00:0" . ($i % 10) . "+03:00 $host fw filterlog: pass 10.10.5." . (20 + $i % 5) . ":5000 -> 8.8.8.8:53 $extra", range(1, $n));
$put('10.0.0.1', $day(3), $lines($day(3), '10.0.0.1', 50));
$put('10.0.0.1', $day(2), $lines($day(2), '10.0.0.1', 40));
$put('10.0.0.1', $day(1), $lines($day(1), '10.0.0.1', 30, 'mac 02:11:22:33:44:55'));
$put('10.0.0.2', $day(1), ["{$day(1)}T09:00:00+03:00 10.0.0.2 dhcp dhcpd: DHCPACK on 10.10.5.23 to 02:11:22:33:44:55 (LAPTOP) via eth1",
    "{$day(1)}T09:30:00+03:00 10.0.0.2 dhcp dhcpd: DHCPACK on 10.10.5.230 to 02:99:88:77:66:55 (PHONE) via eth1"]);
$put('10.0.0.1', $day(0), $lines($day(0), '10.0.0.1', 5), time());
$put('10.0.0.2', $day(2), ['taze'], time() - 60);
$errs = [];
$n = Sealer::seal($today, Sealer::SETTLE_SECONDS, $errs);
test('kapanmış günler mühürlenir; bugün ve yeni yazılmış dosya beklenir', function () use ($n, $errs, $root, $day) {
    ok($n === 4, "mühür sayısı $n " . implode(';', $errs));
    ok(is_file("$root/spool/10.0.0.1/{$day(0)}.log") && is_file("$root/spool/10.0.0.2/{$day(2)}.log"));
    ok(!is_file("$root/spool/10.0.0.1/{$day(3)}.log"), 'mühürlenen spool dosyası silinmedi');
});
$s3 = Db::one('SELECT * FROM seals WHERE source_id = ? AND day = ?', [$fw, $day(3)]);
$s1 = Db::one('SELECT * FROM seals WHERE source_id = ? AND day = ?', [$fw, $day(1)]);
test('arşiv dosyası sıkıştırılmış, salt okunur ve özeti tutuyor', function () use ($s3) {
    $p = Store::archivePath($s3['file_path']);
    ok(is_file($p) && (fileperms($p) & 0777) === 0440);
    ok(hash_file('sha256', $p) === $s3['sha256'] && (int) $s3['line_count'] === 50);
    ok(count(gzfile($p)) === 50);
});
test('zincir: ilk gün sıfırdan, sonraki gün öncekine bağlı', function () use ($fw, $s3) {
    $rows = Db::all('SELECT * FROM seals WHERE source_id = ? ORDER BY id', [$fw]);
    ok($rows[0]['prev_chain'] === Sealer::ZERO && $rows[1]['prev_chain'] === $rows[0]['chain'] && $rows[2]['prev_chain'] === $rows[1]['chain']);
    ok($s3['chain'] === Sealer::chain(Sealer::ZERO, $fw, $s3['day'], 1, $s3['sha256']));
});
test('kaynakların zincirleri birbirinden bağımsız', function () use ($dh) {
    ok(Db::value('SELECT prev_chain FROM seals WHERE source_id = ? ORDER BY id LIMIT 1', [$dh]) === Sealer::ZERO);
});
test('aynı güne geç gelen kayıt 2. parça olarak mühürlenir', function () use ($put, $day, $fw) {
    $put('10.0.0.1', $day(1), ['geç gelen satır']);
    $errs = [];
    ok(Sealer::seal(null, 0, $errs) >= 1, implode(';', $errs));
    $p = Db::one('SELECT * FROM seals WHERE source_id = ? AND day = ? AND part = 2', [$fw, $day(1)]);
    ok($p && str_ends_with($p['file_path'], '-2.log.gz') && (int) $p['line_count'] === 1);
});
test('zinciri tutmayan mühür eklenemez (tetikleyici)', fn () => throws(fn () => Db::insert(
    'INSERT INTO seals (source_id, day, part, file_path, raw_bytes, gz_bytes, line_count, sha256, prev_chain, chain) VALUES (?, ?, 9, ?, 1, 1, 1, ?, ?, ?)',
    [$fw, $day(1), 'x/y.log.gz', str_repeat('a', 64), Sealer::ZERO, str_repeat('b', 64)]), 'Zincir'));
test('doğru hesaplanmış ama önceki zinciri atlayan mühür eklenemez', function () use ($fw, $day) {
    $sha = str_repeat('c', 64);
    throws(fn () => Db::insert(
        'INSERT INTO seals (source_id, day, part, file_path, raw_bytes, gz_bytes, line_count, sha256, prev_chain, chain) VALUES (?, ?, 9, ?, 1, 1, 1, ?, ?, ?)',
        [$fw, $day(1), 'x/z.log.gz', $sha, Sealer::ZERO, Sealer::chain(Sealer::ZERO, $fw, $day(1), 9, $sha)]), 'Zincir');
});
test('mühür kaydı değiştirilemez ve silinemez', function () use ($s3) {
    throws(fn () => Db::exec('UPDATE seals SET sha256 = ? WHERE id = ?', [str_repeat('0', 64), $s3['id']]), 'değiştirilemez');
    throws(fn () => Db::exec('DELETE FROM seals WHERE id = ?', [$s3['id']]), 'silinemez');
});
test('mühürlü günü olan kaynağın IP adresi değiştirilemez', fn () => throws(
    fn () => Sources::save(['host' => '10.0.0.99', 'name' => 'x', 'kind' => 'firewall'], $fw), 'değiştirilemez'));
test('mühürlü günü olan kaynak silinemez', fn () => throws(fn () => Db::exec('DELETE FROM sources WHERE id = ?', [$fw]), 'silinemez'));

echo "\nZaman damgası\n";
$errs = [];
$st = Sealer::stamp(500, $errs);
test('her mühür için yerel zaman damgası alınır', function () use ($st, $errs) {
    ok($st === (int) Db::value('SELECT COUNT(*) FROM seals') && !$errs, "$st damga; " . implode(';', $errs));
});
test('damga dosyası mühürle aynı yerde ve doğrulanıyor', function () use ($s3) {
    $t = Db::one('SELECT * FROM stamps WHERE seal_id = ?', [$s3['id']]);
    $p = Store::archivePath($t['token_path']);
    ok(str_ends_with($t['token_path'], '.tsr') && is_file($p) && hash_file('sha256', $p) === $t['token_sha256']);
    Tsa::verify($s3['sha256'], $p);
    ok(abs(strtotime($t['gen_time']) - time()) < 300, 'damga zamanı şimdiden uzak: ' . $t['gen_time']);
});
test('damga başka bir özet için doğrulanmaz', function () use ($s3, $s1) {
    $t = Db::value('SELECT token_path FROM stamps WHERE seal_id = ?', [$s3['id']]);
    throws(fn () => Tsa::verify($s1['sha256'], Store::archivePath((string) $t)), 'openssl');
});
test('damgası olan mühür tekrar damgalanmaz', fn () => ok(Sealer::stamp() === 0));
test('damga kaydı değiştirilemez', fn () => throws(fn () => Db::exec("UPDATE stamps SET serial = 'x'"), 'değiştirilemez'));
test('zaman damgası kapalıyken mühür bekler, panelde uyarı', function () use ($put, $day) {
    Config::set('tsa.mode', 'off');
    $put('10.0.0.2', $day(3), ['kapalı damga']);
    Sealer::seal(null, 0);
    ok(Sealer::stamp() === 0 && Status::checks()['stamps'][0] === 'crit');
    Config::set('tsa.mode', 'local');
    ok(Sealer::stamp() >= 1 && Status::checks()['stamps'][0] !== 'crit');
});

echo "\nKamu SM ve dış sağlayıcı\n";
test('yerel damgada panel "kurulum tamamlanmadı" der', function () {
    $c = Status::checks()['tsa'];
    ok($c[0] === 'crit' && str_contains($c[1], 'Kurulum tamamlanmadı'));
});
test('Kamu SM kimlik başlığı: DER yapısı, PBKDF2 ve AES openssl ile aynı', function () use ($root) {
    $iv = str_repeat("\x11", 16);
    $imprint = hash('sha256', 'x', true);
    $hex = Tsa::kamusmIdentity(987654, 'gizli', $imprint, $iv);
    file_put_contents("$root/id.der", hex2bin($hex));
    $asn = Tsa::run(['openssl', 'asn1parse', '-inform', 'DER', '-in', "$root/id.der"]);
    ok(preg_match_all('/prim:\s+(INTEGER|OCTET STRING)\s+(?:\[HEX DUMP\])?:(\S*)/', $asn, $m) === 5, $asn);
    ok($m[1] === ['INTEGER', 'OCTET STRING', 'INTEGER', 'OCTET STRING', 'OCTET STRING'], $asn);
    ok(hexdec($m[2][0]) === 987654 && hexdec($m[2][2]) === 100 && strtolower($m[2][1]) === bin2hex($iv) && strtolower($m[2][3]) === bin2hex($iv), $asn);
    $key = trim(Tsa::run(['openssl', 'kdf', '-keylen', '32', '-kdfopt', 'digest:SHA256', '-kdfopt', 'pass:gizli',
        '-kdfopt', 'hexsalt:' . bin2hex($iv), '-kdfopt', 'iter:100', 'PBKDF2']));
    file_put_contents("$root/enc.bin", hex2bin($m[2][4]));
    $dec = Tsa::run(['openssl', 'enc', '-d', '-aes-256-cbc', '-K', str_replace(':', '', $key), '-iv', bin2hex($iv), '-in', "$root/enc.bin"]);
    ok($dec === $imprint, 'çözülen özet farklı');
    ok(Tsa::kamusmIdentity(987654, 'gizli', $imprint) !== $hex, 'her istekte rastgele IV beklenirdi');
});
test('yalnızca imzalı belirteç dönerse TimeStampResp olarak sarılır', function () use ($root) {
    $sha = hash('sha256', 'sarma');
    $t = "$root/s.tsr";
    Tsa::stamp($sha, $t);
    Tsa::run(['openssl', 'ts', '-reply', '-in', $t, '-token_out', '-out', "$root/s.tok"]);
    file_put_contents("$root/s2.tsr", Tsa::response((string) file_get_contents("$root/s.tok")));
    Tsa::verify($sha, "$root/s2.tsr");
    ok(Tsa::response((string) file_get_contents($t)) === file_get_contents($t), 'tam yanıt olduğu gibi kalmalı');
});
test('sunucunun hata metni gösterilir', fn () => throws(fn () => Tsa::response("\x30\x17\x0C\x15User 999 is not known", 'Kamu SM'), 'User 999 is not known'));

// Sahte Kamu SM sunucusu
$cnf = (new ReflectionMethod(Tsa::class, 'localConfig'))->invoke(null);
$port = 18000 + random_int(0, 999);
$env = getenv() + ['FAKE_TSA_CNF' => $cnf, 'FAKE_TSA_ID' => '4242', 'FAKE_TSA_PASS' => 'çok-gizli'];
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake-tsa.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp, null, $env);
register_shutdown_function(static function () use ($srv) { proc_terminate($srv); });
for ($i = 0; $i < 50; $i++) {
    try {
        fclose(fsockopen('127.0.0.1', $port));
        break;
    } catch (\Throwable) {
        usleep(100000);
    }
}
file_put_contents("$root/secret.php", "<?php return ['password' => 'çok-gizli'];");
Config::set('tsa', ['mode' => 'kamusm', 'url' => "http://127.0.0.1:$port", 'customer_id' => '4242',
    'secret_file' => "$root/secret.php", 'ca_file' => "$root/tsa/ca.crt", 'dir' => "$root/tsa", 'ca_public' => "$root/tsa/ca.crt"]);
Tsa::resetSecret();
test('Kamu SM kipinde günler damgalanır ve doğrulanır', function () use ($put, $day) {
    $put('10.0.0.2', $day(4), ['kamu sm günü']);
    Sealer::seal(null, 0);
    $errs = [];
    ok(Sealer::stamp(500, $errs) >= 1 && !$errs, implode(';', $errs));
    $t = Db::one("SELECT * FROM stamps WHERE mode = 'kamusm' ORDER BY id DESC LIMIT 1");
    ok($t !== null && $t['tsa_name'] === 'Kamu SM');
    $sha = Db::value('SELECT sha256 FROM seals WHERE id = ?', [$t['seal_id']]);
    Tsa::verify((string) $sha, Store::archivePath($t['token_path']));
});
test('Kamu SM bakiyesi okunur, panel sağlayıcıyı tamam gösterir', function () {
    ok(Sealer::credits(true) === 4321 && setting('tsa_credits') === '4321');
    $c = Status::checks()['tsa'];
    ok($c[0] === 'ok' && str_contains($c[2], '4321'), implode(' | ', $c));
});
test('yanlış parolada damga alınmaz, hata kaydedilir', function () use ($root, $put, $day) {
    file_put_contents("$root/secret.php", "<?php return ['password' => 'yanlis'];");
    Tsa::resetSecret();
    $put('10.0.0.2', $day(5), ['yanlış parola']);
    Sealer::seal(null, 0);
    $errs = [];
    ok(Sealer::stamp(500, $errs) === 0 && str_contains(implode(';', $errs), 'Account could not be authenticated'), implode(';', $errs));
    file_put_contents("$root/secret.php", "<?php return ['password' => 'çok-gizli'];");
    Tsa::resetSecret();
    ok(Sealer::stamp() >= 1);
});
test('kaydı yapılamamış damga dosyası kuyruğu durdurmaz, damga yeniden alınır', function () use ($put, $day) {
    $put('10.0.0.2', $day(20), ['kayıtsız damga']);
    $put('10.0.0.2', $day(21), ['sonraki gün']);
    Sealer::seal(null, 0);
    $wait = Db::all('SELECT s.* FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id WHERE t.id IS NULL ORDER BY s.id');
    ok(count($wait) === 2);
    // Damga alındı ama veritabanına yazılamadan süreç durdu.
    Tsa::stamp($wait[0]['sha256'], Store::archivePath(Store::tokenRel($wait[0]['file_path'])));
    $errs = [];
    ok(Sealer::stamp(500, $errs) === 2 && !$errs, implode(';', $errs));
    foreach ($wait as $s) {
        $t = Db::one('SELECT * FROM stamps WHERE seal_id = ?', [$s['id']]);
        $p = Store::archivePath($t['token_path']);
        ok(hash_file('sha256', $p) === $t['token_sha256']);
        Tsa::verify($s['sha256'], $p);
    }
});
test('tanımsız müşteri numarasında sunucunun mesajı görünür', function () use ($root) {
    Config::set('tsa.customer_id', '999');
    throws(fn () => Tsa::stamp(hash('sha256', 'y'), "$root/y.tsr"), 'User 999 is not known');
    Config::set('tsa.customer_id', '4242');
});
// Yerel kipe dönülür; Kamu SM damgaları kendi kökleriyle (ca_file) doğrulanmaya devam eder.
Config::set('tsa', ['mode' => 'local', 'dir' => "$root/tsa", 'ca_public' => "$root/tsa/ca.crt", 'ca_file' => "$root/tsa/ca.crt"]);

echo "\nAra mühür\n";
test('ara mühür kapalıyken alınmaz, panel uyarır', function () {
    Db::exec("REPLACE INTO settings (k, v) VALUES ('checkpoint_minutes', '0')");
    settings_reset();
    ok(Checkpoint::take() === null && Status::checks()['checkpoint'][0] === 'warn');
    Db::exec("REPLACE INTO settings (k, v) VALUES ('checkpoint_minutes', '60')");
    settings_reset();
});
$cpFile = $put('10.0.0.2', $day(6), ['06:00 ilk satır', '06:01 ikinci satır']);
$cp1 = Checkpoint::take(true);
test('açık gün dosyasının o ana kadarki özeti ara mühüre yazılır', function () use ($cp1, $cpFile, $day) {
    $c = Db::one('SELECT * FROM checkpoints WHERE id = ?', [$cp1]);
    $txt = (string) file_get_contents(Store::archivePath($c['file_path']));
    ok(hash('sha256', $txt) === $c['sha256'] && $c['chain'] === Checkpoint::chain($c['prev_chain'], $c['sha256']));
    $line = '10.0.0.2|' . $day(6) . '|1|' . filesize($cpFile) . '|' . hash_file('sha256', $cpFile);
    ok(str_contains($txt, "\n$line\n") && str_starts_with($txt, "Damga ara mühür v1\n"), $txt);
});
test('ara mühür kaydı değiştirilemez ve silinemez', function () use ($cp1) {
    throws(fn () => Db::exec("UPDATE checkpoints SET sha256 = REPEAT('0', 64) WHERE id = ?", [$cp1]), 'değiştirilemez');
    throws(fn () => Db::exec('DELETE FROM checkpoint_items WHERE checkpoint_id = ?', [$cp1]), 'silinemez');
    throws(fn () => Db::insert("INSERT INTO checkpoints (taken_at, file_path, sha256, prev_chain, chain) VALUES (NOW(), 'x', REPEAT('a', 64), REPEAT('0', 64), REPEAT('b', 64))"), 'kopuk');
});
$put('10.0.0.2', $day(6), ['07:00 üçüncü satır']);
$cpErr = [];
$cp2 = Checkpoint::take(true, $cpErr);
test('dosya büyüyünce yeni ara mühür önceki özetlerle tutar', function () use ($cp2, $cpErr, $cpFile, $day) {
    ok($cp2 !== null && !$cpErr, implode(';', $cpErr));
    ok((int) Db::value('SELECT bytes FROM checkpoint_items WHERE checkpoint_id = ? AND day = ?', [$cp2, $day(6)]) === filesize($cpFile));
});
test('gün mühürlenince dosyanın ara mühürlerle başladığı doğrulanır', function () use ($day) {
    $errs = [];
    Sealer::seal(null, 0, $errs);
    $s = Db::one("SELECT s.* FROM seals s JOIN sources src ON src.id = s.source_id WHERE src.host = '10.0.0.2' AND s.day = ?", [$day(6)]);
    ok($s !== null && !$errs, implode(';', $errs));
    ok(Checkpoint::verifySeal($s, Store::archivePath($s['file_path'])) === [] && Checkpoint::forSeal($s)['n'] === 2);
});
test('ara mühürler zaman damgası alır ve doğrulanır', function () use ($cp2) {
    // Biri alınmış ama kaydı yapılamamış olsun.
    $c = Db::one('SELECT sha256, file_path FROM checkpoints WHERE id = ?', [$cp2]);
    Tsa::stamp($c['sha256'], Store::archivePath(preg_replace('/\.txt$/', '.tsr', $c['file_path'])));
    $errs = [];
    ok(Checkpoint::stamp(200, $errs) >= 2 && !$errs, implode(';', $errs));
    Sealer::stamp();
    $t = Db::one('SELECT s.*, c.sha256 FROM checkpoint_stamps s JOIN checkpoints c ON c.id = s.checkpoint_id WHERE c.id = ?', [$cp2]);
    Tsa::verify($t['sha256'], Store::archivePath($t['token_path']), $t['mode']);
    ok(Checkpoint::verifyAll() === []);
    ok(Status::checks()['checkpoint'][0] === 'ok');
});
test('değişiklik yoksa aralık dolmadan yeni ara mühür alınmaz', fn () => ok(Checkpoint::take() === null));

echo "\nDoğrulama\n";
test('sağlam arşivde bulgu yok', function () {
    $id = Verifier::queue(null);
    ok(Verifier::run($id) === 0);
    $r = Db::one('SELECT * FROM verify_runs WHERE id = ?', [$id]);
    ok($r['status'] === 'done' && (int) $r['checked'] === (int) Db::value('SELECT COUNT(*) FROM seals'));
});
test('sırada bekleyen varken ikinci istek açılmaz', function () {
    $a = Verifier::queue(1);
    ok(Verifier::queue(1) === $a);
    Verifier::run($a);
});
test('tamamlanmış doğrulama kaydı değiştirilemez', fn () => throws(fn () => Db::exec("UPDATE verify_runs SET failed = 9 WHERE status = 'done'"), 'değiştirilemez'));
test('değiştirilen dosya, silinen dosya ve değiştirilen damga bulunur', function () use ($s3, $s1) {
    $p3 = Store::archivePath($s3['file_path']);
    chmod($p3, 0640);
    $orig = file_get_contents($p3);
    file_put_contents($p3, gzencode("sahte satır\n"));
    $p1 = Store::archivePath($s1['file_path']);
    chmod($p1, 0640);
    rename($p1, "$p1.bak");
    $tok = Store::archivePath((string) Db::value('SELECT token_path FROM stamps WHERE seal_id = (SELECT MAX(id) FROM seals)'));
    chmod($tok, 0640);
    $tokOrig = file_get_contents($tok);
    file_put_contents($tok, $tokOrig . 'x');
    $id = Verifier::queue(null);
    $f = Verifier::run($id);
    $probs = array_column(Db::all('SELECT problem FROM verify_failures WHERE run_id = ?', [$id]), 'problem');
    file_put_contents($p3, $orig);
    rename("$p1.bak", $p1);
    file_put_contents($tok, $tokOrig);
    ok($f === 3 && in_array('hash', $probs, true) && in_array('missing', $probs, true) && in_array('token', $probs, true), implode(',', $probs));
    ok((int) Db::value("SELECT COUNT(*) FROM mail_log WHERE kind = 'verify' AND ref = ?", [(string) $id]) === 2);
    ok(Status::checks()['verify'][0] === 'crit');
    ok(Verifier::run(Verifier::queue(null)) === 0 && Status::checks()['verify'][0] === 'ok');
});
test('periyodik doğrulama süresi gelmeden yeniden açılmaz', function () {
    Db::insert("INSERT INTO verify_runs (trigger_kind, status, finished_at) VALUES ('schedule', 'done', NOW())");
    ok(Verifier::runDue() === 0);
});

echo "\nSaklama\n";
test('saklama süresi dolmamış gün silinemez (tetikleyici)', fn () => throws(
    fn () => Db::insert('INSERT INTO purges (seal_id, retention_days) VALUES (?, 0)', [$s3['id']]), 'dolmamış'));
test('süresi dolan günün dosyası silinir, mühür kaydı kalır', function () use ($put) {
    $old = date('Y-m-d', strtotime('-800 days'));
    $put('10.0.0.5', $old, ['eski kayıt']);
    Sealer::seal(null, 0);
    $sid = (int) Db::value("SELECT s.id FROM seals s JOIN sources src ON src.id = s.source_id WHERE src.host = '10.0.0.5'");
    Sealer::stamp();
    $path = Store::archivePath((string) Db::value('SELECT file_path FROM seals WHERE id = ?', [$sid]));
    ok(is_file($path));
    ok(Sealer::purge() === 1);
    ok(!is_file($path) && !is_file(preg_replace('/\.log\.gz$/', '.tsr', $path)));
    $p = Db::one('SELECT * FROM purges WHERE seal_id = ?', [$sid]);
    ok($p && (int) $p['retention_days'] === 730 && Db::value('SELECT 1 FROM seals WHERE id = ?', [$sid]));
    ok(Sealer::purge() === 0);
    $id = Verifier::queue(null);
    ok(Verifier::run($id) === 0, 'silinen gün doğrulamada sorun sayıldı');
});

echo "\nDışa aktarım\n";
$ex = static fn (array $over = []): array => $over + ['authority' => 'Test Başsavcılığı', 'letter_no' => '2026/1', 'letter_date' => $today,
    'date_from' => $day(3), 'date_to' => $day(1), 'sources' => [$fw, $dh], 'filter_text' => '10.10.5.23'];
test('talep yazısı olmadan paket hazırlanmaz', fn () => throws(fn () => Exporter::create($ex(['letter_no' => '']), $op['id']), 'yazının'));
test('ters tarih aralığı reddedilir', fn () => throws(fn () => Exporter::create($ex(['date_from' => $day(1), 'date_to' => $day(3)]), $op['id']), 'Bitiş'));
test('366 günü aşan aralık reddedilir', fn () => throws(fn () => Exporter::create($ex(['date_from' => $day(400), 'date_to' => $day(1)]), $op['id']), 'en fazla'));
test('kayıt olmayan aralık reddedilir', fn () => throws(fn () => Exporter::create($ex(['date_from' => $day(60), 'date_to' => $day(50)]), $op['id']), 'kayıt yok'));
$code = Exporter::create($ex(), $op['id']);
$x = Db::one('SELECT * FROM exports WHERE code = ?', [$code]);
test('paket kodu TLP-YIL-NNNN, özet kayıtlı', function () use ($code, $x) {
    ok((bool) preg_match('/^TLP-\d{4}-0001$/', $code));
    ok(hash_file('sha256', Store::exportPath($x['file_path'])) === $x['file_sha256']);
});
test('IP süzgeci tam eşleşir (10.10.5.23 ≠ 10.10.5.230)', function () use ($x) {
    $p = Exporter::preview($x);
    ok((int) $x['lines_matched'] === count($p) && count($p) > 0);
    ok(!array_filter($p, static fn ($l) => str_contains($l, '10.10.5.230')));
    ok((bool) array_filter($p, static fn ($l) => str_contains($l, 'DHCPACK on 10.10.5.23 ')));
});
test('pakette mühürlü dosyalar, damgalar, kök sertifika ve SHA256SUMS', function () use ($x, $s3) {
    $z = new ZipArchive();
    ok($z->open(Store::exportPath($x['file_path'])) === true);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = $z->getNameIndex($i);
    }
    ok(in_array('kayitlar/' . $s3['file_path'], $names, true) && in_array('tsa-kok.crt', $names, true) && in_array('OKU-BENI.txt', $names, true));
    ok(count(array_filter($names, static fn ($n) => str_ends_with($n, '.tsr'))) === (int) $x['files_count']);
    $sums = $z->getFromName('SHA256SUMS');
    ok(str_contains($sums, $s3['sha256'] . '  kayitlar/' . $s3['file_path']));
    foreach (explode("\n", trim($sums)) as $l) {
        [$h, $n] = explode('  ', $l, 2);
        ok(hash('sha256', (string) $z->getFromName($n)) === $h, "özet tutmuyor: $n");
    }
    ok(str_contains((string) $z->getFromName('OKU-BENI.txt'), 'openssl ts -verify'));
    $z->close();
});
test('paketteki damga bağımsız olarak doğrulanır', function () use ($x, $s3, $root) {
    $z = new ZipArchive();
    $z->open(Store::exportPath($x['file_path']));
    $d = "$root/cikis";
    $z->extractTo($d);
    $z->close();
    $tsr = preg_replace('/\.log\.gz$/', '.tsr', "$d/kayitlar/{$s3['file_path']}");
    Tsa::run(['openssl', 'ts', '-verify', '-data', "$d/kayitlar/{$s3['file_path']}", '-in', $tsr, '-CAfile', "$d/tsa-kok.crt"]);
});
test('MAC süzgeci ayraçtan bağımsız', function () use ($ex, $op) {
    $c = Exporter::create($ex(['filter_text' => '02-11-22-33-44-55']), $op['id']);
    $p = Exporter::preview(Db::one('SELECT * FROM exports WHERE code = ?', [$c]));
    ok(count($p) >= 2 && (bool) array_filter($p, static fn ($l) => str_contains($l, '02:11:22:33:44:55')));
});
test('süzgeç: cihazların yazdığı biçimler bulunur, benzer adresler bulunmaz', function () {
    $hit = static fn (string $f, string $line): bool => (Exporter::matcher($f))($line);
    foreach ([
        ['10.10.5.23', 'Built outbound TCP connection 8 for outside:93.184.216.34/443 to inside:10.10.5.23/51544'],
        ['10.10.5.23', 'user#01110.10.5.23#011ok'],
        ['10.10.5.23', 'ilk satır#01210.10.5.23 ikinci satır'],
        ['2001:db8::1', 'user#0112001:db8::1#011ok'],
        ['ayse.yilmaz', "user=ayse.yilmaz dept=M\xFCd\xFCrl\xFCk"],
        ['müdürlük', "user=ayse.yilmaz dept=M\xFCd\xFCrl\xFCk"],
        ['şube', "dept=\xFEube"],
        ['şube', "dept=şube user=kesik\xC5"],
    ] as [$f, $line]) {
        ok($hit($f, $line), "bulunamadı: $f");
    }
    foreach ([
        ['10.10.5.23', 'inside:110.10.5.23/1'],
        ['10.10.5.23', 'inside:10.10.5.231/1'],
        ['10.10.5.23', '1.10.10.5.23'],
        ['2001:db8::1', 'a:2001:db8::1'],
    ] as [$f, $line]) {
        ok(!$hit($f, $line), "yanlış eşleşti: $line");
    }
});
test('pakette ara mühürler var ve bağımsız doğrulanır', function () use ($ex, $op, $dh, $day, $root) {
    $c = Exporter::create($ex(['date_from' => $day(6), 'date_to' => $day(6), 'sources' => [$dh], 'filter_text' => '']), $op['id']);
    $z = new ZipArchive();
    $z->open(Store::exportPath(Db::value('SELECT file_path FROM exports WHERE code = ?', [$c])));
    $d = "$root/cikis-ara";
    $z->extractTo($d);
    $z->close();
    $txts = glob("$d/ara-muhurler/*.txt") ?: [];
    ok(count($txts) === 2 && count(glob("$d/ara-muhurler/*.tsr") ?: []) === 2, 'ara mühür dosyası sayısı');
    ok(str_contains((string) file_get_contents("$d/OKU-BENI.txt"), 'head -c'));
    $gz = glob("$d/kayitlar/10.0.0.2/*/*.log.gz")[0];
    $raw = (string) gzdecode((string) file_get_contents($gz));
    foreach ($txts as $t) {
        Tsa::run(['openssl', 'ts', '-verify', '-data', $t, '-in', preg_replace('/\.txt$/', '.tsr', $t), '-CAfile', "$d/tsa-kok.crt"]);
        ok((bool) preg_match('/^10\.0\.0\.2\|' . preg_quote($day(6)) . '\|1\|(\d+)\|([0-9a-f]{64})$/m', (string) file_get_contents($t), $m));
        ok(hash('sha256', substr($raw, 0, (int) $m[1])) === $m[2], 'önek özeti tutmuyor');
    }
});
test('süzgeçsiz pakette satır sayısı mühürlerin toplamı', function () use ($ex, $op, $fw, $day) {
    $c = Exporter::create($ex(['filter_text' => '', 'sources' => [$fw]]), $op['id']);
    $e = Db::one('SELECT * FROM exports WHERE code = ?', [$c]);
    ok((int) $e['lines_matched'] === (int) Db::value('SELECT SUM(line_count) FROM seals WHERE source_id = ? AND day BETWEEN ? AND ?', [$fw, $day(3), $day(1)]));
    ok(Exporter::preview($e) === []);
});
test('dışa aktarım kaydı değiştirilemez ve silinemez', function () use ($code) {
    throws(fn () => Db::exec('UPDATE exports SET authority = ? WHERE code = ?', ['x', $code]), 'değiştirilemez');
    throws(fn () => Db::exec('DELETE FROM exports WHERE code = ?', [$code]), 'silinemez');
});
test('değiştirilmiş mühürlü dosya pakete konmaz', function () use ($ex, $op, $s1) {
    $p = Store::archivePath($s1['file_path']);
    chmod($p, 0640);
    $o = file_get_contents($p);
    file_put_contents($p, $o . 'x');
    try {
        throws(fn () => Exporter::create($ex(), $op['id']), 'değişmiş');
    } finally {
        file_put_contents($p, $o);
    }
});

echo "\nUyarılar ve panel\n";
test('sessiz kaynak için bir kez uyarı gider', function () use ($dh) {
    Db::exec('UPDATE sources SET last_seen_at = NOW() - INTERVAL 10 HOUR WHERE id = ?', [$dh]);
    $n = Notify::silentSources();
    ok($n >= 1 && (int) Db::value("SELECT COUNT(*) FROM mail_log WHERE kind = 'silent' AND ref = ?", [(string) $dh]) === 2);
    ok(Notify::silentSources() === 0, 'ikinci kez uyarı gitti');
    ok(Status::checks()['sources'][0] === 'crit');
    Db::exec('UPDATE sources SET last_seen_at = NOW() WHERE id = ?', [$dh]);
    ok(Notify::silentSources() === 0);
});
test('zamanlayıcı çalışması kaydedilir, kilit varken ikinci kopya atlanır', function () {
    $r = Sealer::run();
    ok(empty($r['skipped']) && Db::value('SELECT finished_at FROM job_runs ORDER BY id DESC LIMIT 1') !== null);
    ok(Status::checks()['job'][0] !== 'crit');
    $lock = fopen(Store::dir('state') . '/run.lock', 'c');
    flock($lock, LOCK_EX);
    $r2 = Sealer::run();
    flock($lock, LOCK_UN);
    ok(!empty($r2['skipped']), 'kilit varken ikinci çalışma atlanmadı');
});
test('takvim: mühürlü, kayıt yok ve bugün', function () use ($fw, $dh, $day) {
    $c = Sources::calendar($fw, 5);
    ok($c[$day(3)] === 'sealed' && $c[$day(0)] === 'today' && $c[$day(4)] === 'none', json_encode($c));
});

echo "\nAra mühürden sonra değiştirilen kayıt\n";
test('açık dosya ara mühürden sonra değiştirilirse sonraki ara mühürde fark edilir', function () use ($put, $day) {
    $f = $put('10.0.0.2', $day(8), ['08:00 gerçek satır', '08:05 ikinci satır']);
    Checkpoint::take(true);
    file_put_contents($f, "08:00 DEĞİŞTİRİLMİŞ satır\n08:05 ikinci satır\n");
    touch($f, strtotime($day(8)) + 86000);
    $errs = [];
    Checkpoint::take(true, $errs);
    ok(str_contains(implode(';', $errs), 'ara mühürden sonra değişmiş'), implode(';', $errs));
    $errs = [];
    Sealer::seal(null, 0, $errs);
    ok(str_contains(implode(';', $errs), 'ara mühürle tutmuyor'), implode(';', $errs));
});
test('doğrulama ara mühürle tutmayan günü ve bozulan ara mühür dosyasını bulur', function () use ($day) {
    $c = Db::one('SELECT * FROM checkpoints ORDER BY id LIMIT 1');
    $p = Store::archivePath($c['file_path']);
    chmod($p, 0640);
    file_put_contents($p, "\nekleme", FILE_APPEND);
    $id = Verifier::queue(null);
    Verifier::run($id);
    $probs = Db::all('SELECT problem FROM verify_failures WHERE run_id = ?', [$id]);
    $kinds = array_column($probs, 'problem');
    ok(in_array('checkpoint', $kinds, true) && in_array('cp', $kinds, true), implode(',', $kinds));
});

echo "\nSayfalar\n";
$routes = require __DIR__ . '/../src/routes.php';
foreach (glob(__DIR__ . '/../src/routes/*.php') as $file) {
    $routes = array_merge($routes, require $file);
}
$get = static function (string $path) use ($routes): string {
    foreach ($routes as [$m, $pattern, $handler]) {
        if ($m === 'GET' && preg_match('#^' . $pattern . '$#u', $path, $match)) {
            return (string) $handler(...array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY));
        }
    }
    throw new \RuntimeException("Yol yok: $path");
};
Auth::actAs($admin);
$vr = (int) Db::value('SELECT MAX(id) FROM verify_runs');
$vrFail = (int) Db::value('SELECT MIN(run_id) FROM verify_failures');
$cpSeal = (int) Db::value('SELECT MIN(s.id) FROM seals s JOIN checkpoint_items i ON i.source_id = s.source_id AND i.day = s.day AND i.part = s.part');
$pages = ["/seals/$cpSeal", '/', '/sources', '/sources/new', "/sources/$fw", "/sources/$fw/edit", '/seals', "/seals?source=$fw", '/seals?stamp=missing',
    '/seals?month=' . substr($today, 0, 7), "/seals/{$s3['id']}", '/verify', "/verify/$vr", "/verify/$vrFail", '/exports', '/exports/new',
    "/exports/$code", '/howto', '/users', '/settings', '/audit', '/me/security'];
foreach ($pages as $p) {
    test("GET $p", function () use ($get, $p) {
        [$path, $q] = array_pad(explode('?', $p, 2), 2, '');
        $_GET = [];
        parse_str($q, $_GET);
        $html = $get($path);
        ok(str_contains($html, '</html>') && !str_contains($html, 'Warning:') && !str_contains($html, 'Deprecated:'), 'sayfa eksik ya da uyarı içeriyor');
    });
}
$_GET = [];
test('panelde kontrol listesi ve takvim', function () use ($get) {
    $h = $get('/');
    ok(str_contains($h, 'status-list') && str_contains($h, 'd-sealed') && str_contains($h, 'Zamanlayıcı'));
});
test('dışa aktarım sayfası eşleşen satırları gösterir', fn () => ok(str_contains($get("/exports/$code"), '10.10.5.23')));
test('kaydedilmiş satırlarda HTML kaçışlanır', function () use ($get, $put, $day) {
    $put('10.0.0.7', $day(1), ['<script>alert(1)</script> 10.10.5.23']);
    Sealer::seal(null, 0);
    $c = Exporter::create(['authority' => 'X', 'letter_no' => '1', 'letter_date' => $day(0), 'date_from' => $day(1), 'date_to' => $day(1),
        'sources' => [(int) Db::value("SELECT id FROM sources WHERE host = '10.0.0.7'")], 'filter_text' => '10.10.5.23'], Auth::id());
    $h = $get("/exports/$c");
    ok(str_contains($h, '&lt;script&gt;') && !str_contains($h, '<script>alert'));
});
Auth::actAs($viewer);
test('izleyici dışa aktarım sayfasını açamaz', fn () => throws(fn () => $get('/exports')));
test('izleyici yönetim sayfalarını açamaz', fn () => throws(fn () => $get('/users')));
test('izleyici kayıt dosyasını indiremez', fn () => throws(fn () => $get("/seals/{$s3['id']}/file")));
test('izleyici mühür ayrıntısını görebilir', fn () => ok(str_contains($get("/seals/{$s3['id']}"), $s3['sha256'])));


// ---------------------------------------------------------------- Damga Merkez (çok müşterili)
echo "\nDamga Merkez\n";
$mroot = sys_get_temp_dir() . '/damga-merkez-test-' . bin2hex(random_bytes(4));
test('müşteri adı kuralı', function () {
    ok(Damga\Merkez::validName('otelx') && Damga\Merkez::validName('a1'));
    ok(!Damga\Merkez::validName('merkez') && !Damga\Merkez::validName('Otel') && !Damga\Merkez::validName('a')
        && !Damga\Merkez::validName('otel-x') && !Damga\Merkez::validName('../x') && !Damga\Merkez::validName(str_repeat('a', 17)));
});
test('tek kurumlu kurulumda durum özeti yazılmaz', fn () => ok(Damga\Merkez::write() === null));
test('durum özeti yazılır; log satırı ve cihaz adresi içermez', function () use ($mroot) {
    Config::set('musteri', 'otelx');
    $f = Damga\Merkez::write("$mroot/otelx/durum");
    ok($f !== null && is_file($f) && !is_file("$f.yeni"), 'dosya yok');
    $j = (string) file_get_contents($f);
    $d = json_decode($j, true);
    ok(is_array($d) && $d['musteri'] === 'otelx' && isset($d['kontroller']['job'], $d['sayilar']['kaynak'], $d['zaman_unix']), 'alanlar eksik');
    ok(!preg_match('/\b\d{1,3}(\.\d{1,3}){3}\b/', $j), 'özette IP adresi var');
    ok(!str_contains($j, 'DHCPACK') && !str_contains($j, 'aa:bb'), 'özette log içeriği var');
    Config::set('musteri', '');
});
test('IP adresleri metinden çıkarılır', fn () => ok(Damga\Merkez::scrub('10.0.0.7 2026-12-20: fe80::1 hata') === '[adres] 2026-12-20: [adres] hata'));
test('eski özet sorun sayılır', function () use ($mroot) {
    $d = json_decode((string) file_get_contents("$mroot/otelx/durum/durum.json"), true);
    $e = Damga\Merkez::evaluate($d, (int) $d['zaman_unix'] + 60);
    ok(!$e['eski']);
    $e = Damga\Merkez::evaluate($d, (int) $d['zaman_unix'] + Damga\Merkez::STALE + 600);
    ok($e['eski'] && $e['durum'] === 'crit' && str_contains($e['sorunlar'][0], 'gelmiyor'));
    ok(Damga\Merkez::evaluate(null)['durum'] === 'crit');
});
test('merkez tüm müşterileri okur, sorunluları öne alır, geçersiz klasörü atlar', function () use ($mroot) {
    $now = time();
    $snap = fn (string $st, string $t) => ['musteri' => 'x', 'zaman_unix' => $now, 'kontroller' => ['job' => ['durum' => $st, 'baslik' => $t, 'aciklama' => '']]];
    foreach (['aaa' => $snap('ok', 'Zamanlayıcı çalışıyor'), 'bbb' => $snap('crit', '3 kaynaktan 6 saattir kayıt gelmiyor'), 'ccc' => null] as $n => $s) {
        @mkdir("$mroot/$n/durum", 0777, true);
        if ($s) {
            file_put_contents("$mroot/$n/durum/durum.json", json_encode($s));
        }
    }
    @mkdir("$mroot/Kotu-Ad/durum", 0777, true);
    file_put_contents("$mroot/Kotu-Ad/durum/durum.json", json_encode($snap('ok', 'x')));
    $rows = Damga\Merkez::read($mroot, $now);
    $names = array_column($rows, 'ad');
    ok(!in_array('Kotu-Ad', $names, true), 'geçersiz ad okundu');
    ok(in_array('otelx', $names, true) && in_array('aaa', $names, true));
    ok($rows[0]['degerlendirme']['durum'] === 'crit' && in_array($rows[0]['ad'], ['bbb', 'ccc'], true), 'sıralama');
    $byName = array_column($rows, null, 'ad');
    ok($byName['ccc']['degerlendirme']['durum'] === 'crit' && $byName['ccc']['ozet'] === null);
    ok($byName['aaa']['degerlendirme']['durum'] === 'ok' && !$byName['aaa']['degerlendirme']['sorunlar']);
});
test('uyarı parmak izi sayılar değişince aynı, sorun değişince farklı', function () {
    $r = fn (string $t) => [['ad' => 'bbb', 'degerlendirme' => ['durum' => 'crit', 'sorunlar' => [$t]]]];
    $a = Damga\Merkez::fingerprint($r('Durum bilgisi 35 dakikadır gelmiyor'));
    ok($a !== '' && $a === Damga\Merkez::fingerprint($r('Durum bilgisi 50 dakikadır gelmiyor')));
    ok($a !== Damga\Merkez::fingerprint($r('Son doğrulamada 2 gün sorunlu')));
    ok(Damga\Merkez::fingerprint([['ad' => 'aaa', 'degerlendirme' => ['durum' => 'ok', 'sorunlar' => []]]]) === '');
});
exec('rm -rf ' . escapeshellarg($mroot));

// ------------------------------------------------------------------ Güvenlik (0.4.2)
echo "\nGüvenlik\n";

$PW = 'dogru-parola-123456';
$ip = static function (string $a): void { $_SERVER['REMOTE_ADDR'] = $a; };
$mkUser = static function (string $email) use ($PW): int {
    return Db::insert('INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)', [$email, 'G', 'viewer', password_hash($PW, PASSWORD_DEFAULT)]);
};
$clean = static function (): void { Db::exec('DELETE FROM login_attempts'); $_SESSION = []; Auth::actAs(null); };
$blocked = static function (callable $f): bool {
    try { $f(); } catch (HttpError $e) { return $e->status === 429; }
    return false;
};
$g1 = $mkUser('g1@test.local');
$g2 = $mkUser('g2@test.local');

test('DMG-07: başka adresten hatalı denemeler kullanıcıyı kilitlemez', function () use ($clean, $ip, $blocked, $PW) {
    $clean();
    $ip('198.51.100.1');
    for ($i = 0; $i < 5; $i++) { ok(Auth::attempt('g1@test.local', 'yanlis') === 'fail'); }
    ok($blocked(fn () => Auth::attempt('g1@test.local', $PW)), 'saldıran adres kilitlenmedi');
    $n = (int) Db::value('SELECT COUNT(*) FROM login_attempts');
    ok($blocked(fn () => Auth::attempt('g1@test.local', $PW)));
    ok($n === (int) Db::value('SELECT COUNT(*) FROM login_attempts'), 'kilitliyken deneme kilidi uzatıyor');
    $ip('198.51.100.2');
    ok(Auth::attempt('g1@test.local', $PW) === 'ok', 'gerçek kullanıcı giremedi');
});
test('DMG-07: çok adresten tek hesaba deneme sınırlanır, bilinen adres etkilenmez', function () use ($clean, $ip, $blocked, $PW) {
    $clean();
    $ip('198.51.100.200');
    ok(Auth::attempt('g2@test.local', $PW) === 'ok');
    for ($a = 1; $a <= 10; $a++) {
        $ip("198.51.100.$a");
        for ($i = 0; $i < 5; $i++) { Auth::attempt('g2@test.local', 'yanlis'); }
    }
    $ip('198.51.100.99');
    ok($blocked(fn () => Auth::attempt('g2@test.local', $PW)), 'hesap sınırı yok');
    $ip('198.51.100.200');
    ok(Auth::attempt('g2@test.local', $PW) === 'ok', 'bilinen adres kilitlendi');
});
test('aynı adresten çok hesaba deneme sınırlanır; IPv6 /64 tek adres sayılır', function () use ($clean, $ip, $blocked) {
    $clean();
    for ($i = 0; $i < 20; $i++) { $ip("2001:db8:1:2::$i"); Auth::attempt("yok$i@test.local", 'x'); }
    ok($blocked(fn () => Auth::attempt('yok99@test.local', 'x')));
    ok(Auth::ipKey('2001:db8:1:2:ffff::1') === '2001:db8:1:2::/64' && Auth::ipKey('::ffff:10.0.0.1') === '10.0.0.1' && Auth::ipKey('10.0.0.1') === '10.0.0.1');
});
test('DMG-08: kayıtlı olmayan e-postada da aynı maliyetli doğrulama yapılır', function () use ($clean, $ip) {
    $clean();
    $m = static function (string $email) use ($ip): float {
        $t = [];
        for ($i = 0; $i < 5; $i++) { $ip('203.0.113.' . random_int(1, 254)); $s = hrtime(true); Auth::attempt($email, 'yanlis'); $t[] = (hrtime(true) - $s) / 1e6; }
        sort($t);
        return $t[2];
    };
    $a = $m('g1@test.local'); $b = $m('olmayan@test.local');
    ok(abs($a - $b) < 0.35 * max($a, $b), sprintf('süreler farklı: %.0f / %.0f ms', $a, $b));
});
test('DMG-09: her türlü e-posta ve parola girdisi sayılır, hata vermez', function () use ($clean, $ip) {
    $clean();
    foreach ([["olmayan@test.local", "a\0b"], ["g1@test.local", "\0"], ["\xff\xfe@x", 'x'], [str_repeat('a', 500) . '@test.local', 'x'], ['totp:1', 'x'], ['', '']] as $i => [$e, $p]) {
        $ip("203.0.113.$i");
        ok(Auth::attempt($e, $p) === 'fail');
    }
    ok((int) Db::value('SELECT COUNT(*) FROM login_attempts WHERE success = 0') === 6);
    ok((int) Db::value("SELECT COUNT(*) FROM login_attempts WHERE email LIKE 'totp:%'") === 0, 'iç sayaç dışarıdan doldurulabiliyor');
    throws(fn () => Auth::checkNewPassword("uzun-parola\0-123"), 'geçersiz karakter');
});
test('DMG-18: aynı anda gelen denemeler sınırı aşamaz', function () use ($clean) {
    $clean();
    $code = 'require $argv[1] . "/../src/bootstrap.php"; $_SERVER["REMOTE_ADDR"] = "192.0.2.7"; $_SESSION = [];
        try { echo Damga\Auth::attempt("g1@test.local", "yanlis"); } catch (Damga\HttpError $e) { echo $e->status; }';
    $ps = [];
    for ($i = 0; $i < 16; $i++) {
        $ps[$i] = proc_open([PHP_BINARY, '-r', $code, __DIR__], [1 => ['pipe', 'w']], $pp);
        $out[$i] = $pp[1];
    }
    $r = array_map('stream_get_contents', $out);
    array_map('proc_close', $ps);
    $fail = count(array_keys($r, 'fail', true));
    ok($fail <= 5 && $fail + count(array_keys($r, '429', true)) === 16, 'sonuç: ' . implode(',', $r));
});
test('DMG-03: parola değişince diğer oturumlar düşer, işlemi yapan kalır', function () use ($clean, $ip, $PW, $g1) {
    $clean();
    $ip('192.0.2.10');
    ok(Auth::attempt('g1@test.local', $PW) === 'ok');
    $other = $_SESSION;
    Auth::actAs(null); $_SESSION = [];
    ok(Auth::attempt('g1@test.local', $PW) === 'ok' && Auth::id() === $g1);
    Auth::revokeSessions($g1, true);
    ok(Auth::id() === $g1, 'kendi oturumu düştü');
    $_SESSION = $other; Auth::actAs(null);
    ok(Auth::user() === null, 'eski oturum açık kaldı');
    $_SESSION = ['uid' => $g1]; Auth::actAs(null);
    ok(Auth::user() === null, 'sürümsüz oturum kabul edildi');
});
test('DMG-14: 2FA anahtarı şifreli durur, giriş çalışır, kod ikinci kez geçmez', function () use ($clean, $ip, $PW, $g1, $mig) {
    $clean();
    $ip('192.0.2.11');
    $secret = Totp::newSecret();
    Db::exec('UPDATE users SET totp_secret = ?, totp_enabled = 1 WHERE id = ?', [$secret, $g1]); // 0.4.1'den kalan düz değer
    ok(Crypt::encryptExisting($mig) === 1 && Crypt::encryptExisting($mig) === 0);
    $enc = (string) Db::value('SELECT totp_secret FROM users WHERE id = ?', [$g1]);
    ok(!str_contains($enc, $secret) && Crypt::decrypt($enc, "totp:$g1") === $secret);
    throws(fn () => Crypt::decrypt($enc, 'totp:999'), 'çözülemedi');
    ok(Auth::attempt('g1@test.local', $PW) === 'totp' && Auth::user() === null);
    $code = Totp::code($secret, intdiv(time(), 30));
    ok(!Auth::attemptTotp('000000') || $code === '000000');
    ok(Auth::attemptTotp($code) && Auth::id() === $g1);
    Auth::actAs(null); $_SESSION = [];
    ok(Auth::attempt('g1@test.local', $PW) === 'totp' && !Auth::attemptTotp($code), 'kod yeniden kullanıldı');
    Auth::revokeSessions($g1);
    ok(!Auth::attemptTotp(Totp::code($secret, intdiv(time(), 30) + 1)), 'parola değişince bekleyen giriş açık kaldı');
});
test('DMG-16: oturum içindeki parola onayı da sınırlı', function () use ($clean, $blocked, $PW, $g2) {
    $clean();
    ok(Auth::confirmPassword($g2, $PW));
    for ($i = 0; $i < 5; $i++) { ok(!Auth::confirmPassword($g2, 'yanlis')); }
    ok($blocked(fn () => Auth::confirmPassword($g2, $PW)));
});
test('DMG-25: hatalı giriş ve yetkisiz sayfa denetim izinde', function () use ($viewer) {
    ok((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE action = 'login.fail' AND detail LIKE '%g1@test.local%'") > 0);
    Auth::actAs($viewer);
    for ($i = 0; $i < 25; $i++) { throws(fn () => Auth::require('admin')); }
    ok((int) Db::value("SELECT COUNT(*) FROM audit_log WHERE action = 'access.denied' AND user_id = ? AND created_at > NOW() - INTERVAL 10 MINUTE", [$viewer['id']]) === 20, 'kayıt sayısı sınırsız ya da eksik');
    Auth::actAs(null);
});
$clean();
unset($_SERVER['REMOTE_ADDR']);

test('DMG-10: UTF-8 olmayan satırlar süzgeçten kaçmaz', function () {
    $m = Exporter::matcher('Gökhan');
    ok($m("user=GÖKHAN ip=1\n") && $m("user=g\xF6khan ip=1\n") && $m("user=Gökhan ad=\xFE\xFF\n"));
    ok(!$m("user=ahmet \xFE\n"));
    ok(Exporter::matcher('05321234567')("\xFE\xF0 tel=05321234567\n"));
    ok(Exporter::matcher('10.10.5.23')("\xFE 10.10.5.23 x") && !Exporter::matcher('10.10.5.23')("\xFE 10.10.5.230 x"));
});
test('DMG-15: eşleşen satırlar paketlenirken belleğe alınmaz', function () use ($put, $op) {
    $h = '10.77.0.1';
    $d = date('Y-m-d', strtotime(Sealer::today() . ' -3 days'));
    $sid = Sources::save(['host' => $h, 'name' => 'Büyük', 'kind' => 'other']);
    $f = Store::dir('spool') . "/$h/$d.log";
    Store::ensure(dirname($f), 0777);
    $line = "$d" . 'T10:00:00+03:00 ' . $h . ' cihaz ' . str_repeat('x', 180) . " BULUNAN\n";
    $o = fopen($f, 'wb');
    for ($i = 0; $i < 200; $i++) { fwrite($o, str_repeat($line, 1000)); }
    fclose($o);
    Sealer::sealFile($h, $d, $f);
    $code = '$d = json_decode($argv[2], true); require $argv[1] . "/../src/bootstrap.php"; Damga\Config::set("paths", $d["paths"]); Damga\Config::set("tsa", $d["tsa"]);
        Damga\Auth::actAs($d["op"]); echo Damga\Exporter::create($d["in"], $d["op"]["id"]), " ", intdiv(memory_get_peak_usage(true), 1048576);';
    $arg = json_encode(['paths' => Config::get('paths'), 'tsa' => Config::get('tsa'), 'op' => $op, 'in' => ['authority' => 'A', 'letter_no' => '1', 'letter_date' => $d,
        'date_from' => $d, 'date_to' => $d, 'filter_text' => 'BULUNAN', 'sources' => [$sid]]]);
    $out = Tsa::run([PHP_BINARY, '-d', 'memory_limit=24M', '-r', $code, __DIR__, $arg]);
    ok((bool) preg_match('/^TLP-\S+ \d+$/', trim($out)), $out);
    $x = Db::one('SELECT * FROM exports WHERE code = ?', [explode(' ', trim($out))[0]]);
    ok((int) $x['lines_matched'] === 200000);
    ok(!glob(Store::dir('exports') . '/*.part'), 'geçici dosya kaldı');
});
test('DMG-17: bozuk durum dosyası yalnızca o müşteriyi etkiler', function () use ($root) {
    $r = "$root/bozuk";
    $good = json_encode(['musteri' => 'iyi', 'zaman_unix' => time(), 'kontroller' => ['job' => ['durum' => 'ok', 'baslik' => 'x', 'aciklama' => '']]]);
    $cases = ['iyi' => $good, 'b1' => '{"kontroller":[1,"x",{"durum":[],"baslik":{}}],"zaman_unix":"dün","kurum":[1],"disk":5,"son_kayit":{"a":1},"bakiye":"çok"}',
        'b2' => '[]', 'b3' => 'null', 'b4' => '"x"', 'b5' => str_repeat('[', 5000), 'b6' => str_repeat(' ', 70000) . $good,
        'b7' => json_encode(['zaman_unix' => time(), 'kontroller' => ['a' => ['durum' => 'süper', 'baslik' => 'x']]]),
        'b8' => json_encode(['zaman_unix' => time() + 999999, 'kontroller' => []])];
    foreach ($cases as $n => $body) { mkdir("$r/$n/durum", 0777, true); file_put_contents("$r/$n/durum/durum.json", $body); }
    mkdir("$r/b9/durum", 0777, true);
    symlink("$r/iyi/durum/durum.json", "$r/b9/durum/durum.json");
    $rows = array_column(Merkez::read($r), null, 'ad');
    ok(count($rows) === 10 && $rows['iyi']['degerlendirme']['durum'] === 'ok', json_encode($rows['iyi']['degerlendirme']));
    foreach ($rows as $n => $x) { ok($n === 'iyi' || $x['degerlendirme']['durum'] === 'crit', "$n sorunlu görünmüyor"); }
    file_put_contents("$root/merkez.php", '<?php return ' . var_export(['merkez' => ['kok' => $r]], true) . ';');
    putenv("DAMGA_CONFIG=$root/merkez.php");
    try {
        $html = Tsa::run([PHP_BINARY, '-d', 'display_errors=stderr', '-r', '$_SERVER["REQUEST_URI"] = "/"; require $argv[1];', __DIR__ . '/../merkez/public/index.php']);
    } finally {
        putenv('DAMGA_CONFIG=' . __DIR__ . '/config.test.php');
    }
    ok(str_contains($html, '10 müşteri') && str_contains($html, '</html>'), 'panel açılmadı');
});
test('DMG-05: parola http:// ile dış adrese gönderilmez', function () use ($root) {
    ok(Tsa::confidential('https://zd.ornek.tr/tsa') && Tsa::confidential('http://127.0.0.1:9/x') && !Tsa::confidential('http://zd.ornek.tr') && !Tsa::confidential('http://localhost.ornek.tr'));
    $old = Config::get('tsa');
    Config::set('tsa', ['mode' => 'rfc3161', 'url' => 'http://192.0.2.1/tsa', 'username' => 'u', 'password' => 'p', 'ca_file' => "$root/tsa/ca.crt"]);
    Tsa::resetSecret();
    try { throws(fn () => Tsa::stamp(str_repeat('a', 64), "$root/x.tsr"), 'şifresiz'); } finally { Config::set('tsa', $old); Tsa::resetSecret(); }
});
test('DMG-20: başka bir isteğin yanıtı kabul edilmez', function () use ($root) {
    // Sunucu, aynı özet için önceden alınmış (nonce'u farklı) bir yanıtı tekrar gönderiyor.
    $sha = hash('sha256', 'tekrar');
    $cnf = "$root/state/tsa.cnf";
    Tsa::run(['openssl', 'ts', '-query', '-digest', $sha, '-sha256', '-cert', '-out', "$root/eski.tsq"]);
    Tsa::run(['openssl', 'ts', '-reply', '-config', $cnf, '-queryfile', "$root/eski.tsq", '-out', "$root/eski.tsr"]);
    file_put_contents("$root/tekrar.php", '<?php readfile(' . var_export("$root/eski.tsr", true) . ');');
    $port = random_int(20000, 40000);
    $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tekrar.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp);
    $old = Config::get('tsa');
    try {
        for ($i = 0; $i < 50 && !($c = (function () use ($port) { try { return fsockopen('127.0.0.1', $port); } catch (\Throwable) { return false; } })()); $i++) { usleep(100000); }
        Config::set('tsa', ['mode' => 'rfc3161', 'url' => "http://127.0.0.1:$port/", 'ca_file' => "$root/tsa/ca.crt"]);
        Tsa::verify($sha, "$root/eski.tsr"); // damganın kendisi geçerli
        throws(fn () => Tsa::stamp($sha, "$root/yeni.tsr"), 'nonce');
    } finally { proc_terminate($p); proc_close($p); Config::set('tsa', $old); }
});
test('DMG-01: tanımsız kaynak sayısı sınırlı; kayıtlar silinmez, bekler', function () {
    $sp = Store::dir('spool');
    $day = date('Y-m-d', strtotime(Sealer::today() . ' -1 day'));
    for ($i = 1; $i <= 110; $i++) { mkdir("$sp/172.31.9.$i"); file_put_contents("$sp/172.31.9.$i/$day.log", "x\n"); }
    Sealer::scan();
    $n = (int) Db::value('SELECT COUNT(*) FROM sources WHERE auto_registered = 1 AND is_active = 1');
    ok($n === Sealer::MAX_UNKNOWN && Sealer::$waiting > 0, "$n kaynak");
    Sealer::seal(null, 0);
    ok(count(glob("$sp/172.31.9.*/$day.log")) === Sealer::$waiting, 'bekleyen kayıtlar tutmuyor');
    Db::exec("UPDATE sources SET auto_registered = 0 WHERE auto_registered = 1");
    Sealer::scan();
    ok(Sealer::$waiting === 0);
});
test('reddedilen kayıtlar dosyası sınırlı büyür', function () {
    $f = Store::dir('spool') . '/reddedilen.log';
    file_put_contents($f, str_repeat("satir\n", 1000) . "SON\n");
    ok(!Sealer::trimRejected(10000, 100) && Sealer::trimRejected(5000, 100));
    clearstatcache();
    ok(filesize($f) === 0 && str_ends_with((string) file_get_contents(Store::dir('state') . '/reddedilen-son.log'), "SON\n"));
});
test('DMG-02: şema hesabı ve anahtar ayrı dosyadan okunur', function () use ($root) {
    mkdir("$root/conf");
    file_put_contents("$root/conf/config.php", "<?php\nreturn [\n    'db' => ['dsn' => 'd', 'user' => 'u', 'pass' => 'p'],\n    // Yorum\n    'db_migrate' => [\n        'dsn' => 'd', 'user' => 'm',\n        'pass' => 'eski',\n    ],\n    'debug' => false,\n];\n");
    putenv('DAMGA_YENI_PAROLA=yeni');
    Tsa::run([PHP_BINARY, __DIR__ . '/../deploy/config-ayir.php', "$root/conf"]);
    putenv('DAMGA_YENI_PAROLA');
    $c = require "$root/conf/config.php"; $m = require "$root/conf/migrate.php";
    ok(!isset($c['db_migrate']) && $c['debug'] === false && $m === ['dsn' => 'd', 'user' => 'm', 'pass' => 'yeni']);
    ok(str_contains((string) file_get_contents("$root/conf/config.php"), '// Yorum'));
    ok((fileperms("$root/conf/migrate.php") & 0777) === 0600);
});

echo "\n" . ($failed ? "\033[31m$failed başarısız\033[0m, " : '') . "$passed başarılı\n";
exit($failed ? 1 : 0);
