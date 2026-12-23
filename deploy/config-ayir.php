<?php
declare(strict_types=1);

// Yalnızca ortak.sh (migrate_ayir) çağırır, root olarak:
//   DAMGA_YENI_PAROLA=... php deploy/config-ayir.php /etc/damga
// config.php'deki db_migrate bölümünü migrate.php'ye (root, 0600) taşır.
// config.php elle düzenlenmiş olabilir: yalnızca o bölüm silinir, kalan ayarların
// birebir aynı kaldığı denetlenir; tutmuyorsa dosyaya dokunulmaz (çıkış kodu 1).

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$dir = rtrim((string) ($argv[1] ?? ''), '/');
$file = "$dir/config.php";
$old = require $file;
if (!isset($old['db_migrate'])) {
    exit(0);
}
$mig = $old['db_migrate'];
if (($p = (string) getenv('DAMGA_YENI_PAROLA')) !== '') {
    $mig['pass'] = $p;
}
umask(0077);
$put = static function (string $path, string $body): void {
    if (file_put_contents("$path.yeni", $body) !== strlen($body)) {
        fwrite(STDERR, "Yazılamadı: $path\n");
        exit(1);
    }
};
$put("$dir/migrate.php", "<?php\n// Şema hesabı: yalnızca bin/migrate.php kullanır. Yalnızca root okur; web uygulaması göremez.\nreturn " . var_export($mig, true) . ";\n");
rename("$dir/migrate.php.yeni", "$dir/migrate.php");

$src = (string) file_get_contents($file);
$new = preg_replace('/^[ \t]*([\'"])db_migrate\1\s*=>\s*(?:\[[^\[\]]*\]|array\s*\([^()]*\))\s*,?[ \t]*\r?\n/m', '', $src, 1, $n);
if (!$n || $new === null) {
    exit(1);
}
$put($file, $new);
unset($old['db_migrate']);
try {
    $same = (require "$file.yeni") === $old;
} catch (Throwable) {
    $same = false;
}
if (!$same) {
    unlink("$file.yeni");
    exit(1);
}
chown("$file.yeni", (int) fileowner($file));
chgrp("$file.yeni", (int) filegroup($file));
chmod("$file.yeni", fileperms($file) & 0777);
rename("$file.yeni", $file);
echo "    Şema hesabı config.php'den $dir/migrate.php dosyasına taşındı.\n";
