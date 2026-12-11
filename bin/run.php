<?php
declare(strict_types=1);

// Zamanlayıcı işi: tarama, mühür, zaman damgası, saklama, doğrulama, uyarılar.
// damga-run.timer 10 dakikada bir, damga-seal kullanıcısıyla çalıştırır.
//
//   php bin/run.php            tam çalışma
//   php bin/run.php --verify   yalnızca sıradaki doğrulamaları yap

require __DIR__ . '/../src/bootstrap.php';

use Damga\Sealer;
use Damga\Verifier;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (in_array('--verify', $argv, true)) {
    echo Verifier::runDue() . " doğrulama çalıştı.\n";
    exit(0);
}
$r = Sealer::run();
if (!empty($r['skipped'])) {
    echo "Başka bir çalışma sürüyor; atlandı.\n";
    exit(0);
}
printf("yeni kaynak %d · mühür %d · damga %d · silinen %d · doğrulama %d\n",
    $r['new_sources'], $r['sealed'], $r['stamped'], $r['purged'], $r['verified']);
foreach ($r['errors'] as $e) {
    fwrite(STDERR, "HATA: $e\n");
}
exit($r['errors'] ? 1 : 0);
