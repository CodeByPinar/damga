<?php
// Damga Merkez ayarları. Sunucuda /etc/damga-merkez/merkez.php olarak durur
// (damga-musteri merkez-kur kopyalar). Veritabanı bağlantısı yoktur: Merkez
// yalnızca müşterilerin durum özetlerini (/var/lib/damga-musteri/*/durum) okur.
return [
    'debug' => false,
    'merkez' => [
        'kok'   => '/var/lib/damga-musteri',
        // Sorun çıktığında (ve sorunlar değiştiğinde) e-posta gidecek adresler.
        'alici' => [],
        // Aynı sorunlar sürerken hatırlatma aralığı (saat).
        'hatirlat_saat' => 24,
    ],
    // E-posta: transport smtp | log | off. Ayrıntı: config/config.example.php
    'mail' => ['transport' => 'off'],
];
