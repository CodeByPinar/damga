<?php
declare(strict_types=1);

// Zaman damgası sağlayıcısını dener: rastgele bir özet için damga alır,
// doğrular ve siler. Kamu SM'de kalan bakiyeyi de gösterir. Bir damga harcar.
//
//   sudo -u damga-seal php /opt/damga/bin/tsa-test.php

require __DIR__ . '/../src/bootstrap.php';

use Damga\Sealer;
use Damga\Store;
use Damga\Tsa;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
echo 'Sağlayıcı: ' . Tsa::label() . "\n";
if (!Tsa::external()) {
    fwrite(STDERR, "Dış sağlayıcı tanımlı değil (tsa.mode = " . Tsa::mode() . ").\n");
    exit(1);
}
if (Tsa::weakPassword()) {
    fwrite(STDERR, "UYARI: Kamu SM parolası 16 karakterden kısa. İstekler şifresiz (http) gider; ağı dinleyen biri kısa parolayı bulabilir.\n");
}
$tok = Store::dir('state') . '/tsa-test-' . bin2hex(random_bytes(4)) . '.tsr';
try {
    $info = Tsa::stamp(hash('sha256', 'damga-deneme-' . microtime(true)), $tok);
    echo "Damga alındı ve doğrulandı: {$info['gen_time']} · seri {$info['serial']}\n";
    if (Tsa::mode() === 'kamusm') {
        try {
            echo 'Kalan bakiye: ' . Sealer::credits(true) . " damga\n";
        } catch (\Throwable $e) {
            echo 'Bakiye okunamadı: ' . $e->getMessage() . "\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'HATA: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    @unlink($tok);
}
