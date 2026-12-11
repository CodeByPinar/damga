<?php
// Damga yapılandırması.
// Sunucuda bu dosya /etc/damga/config.php olarak durur (depoda DEĞİL),
// sahibi root:damga, izinleri 640. Farklı bir yol için DAMGA_CONFIG
// ortam değişkenini kullanın. install.sh bu dosyayı kendisi üretir.

return [
    // Uygulamanın kullandığı hesap: yalnızca SELECT/INSERT/UPDATE/DELETE.
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=damga;charset=utf8mb4',
        'user' => 'damga_app',
        'pass' => 'DEGISTIR',
    ],

    // Yalnızca bin/migrate.php kullanır: tablo ve tetikleyici oluşturabilir.
    'db_migrate' => [
        'dsn'  => 'mysql:host=localhost;dbname=damga;charset=utf8mb4',
        'user' => 'damga_migrate',
        'pass' => 'DEGISTIR',
    ],

    // HTTPS arkasında true olmalı (oturum çerezi yalnızca HTTPS ile gider).
    'secure_cookies' => true,

    // Hata ayrıntılarını ekrana bas. Üretimde false.
    'debug' => false,

    // E-postalardaki bağlantılar için uygulamanın adresi.
    'app_url' => 'https://damga.kurum.local',

    // Zaman damgası. local: install.sh'nin ürettiği kurum içi sertifika
    // (nitelikli değildir). rfc3161: dış sağlayıcı. off: damga alınmaz.
    'tsa' => [
        'mode'      => 'local',
        'dir'       => '/etc/damga/tsa',          // local: ca.crt, tsa.crt, tsa.key
        'ca_public' => '/etc/damga/tsa-ca.crt',   // pakete konan kök sertifika
        // 'mode'     => 'rfc3161',
        // 'url'      => 'https://zd.saglayici.com.tr/tsa',
        // 'name'     => 'Sağlayıcının adı',
        // 'username' => '',
        // 'password' => '',
        // 'ca_file'  => '/etc/damga/saglayici-kok.crt',
    ],

    // rsyslog'un dinlediği port (yalnızca rehber sayfasında gösterilir;
    // değiştirmek için install.sh --syslog-port).
    'syslog_port' => 514,

    // Dosya yerleşimi (varsayılanlar).
    // 'paths' => ['spool' => '/var/lib/damga/spool', 'archive' => '/var/lib/damga/archive',
    //             'exports' => '/var/lib/damga/exports', 'state' => '/var/lib/damga/state'],

    // E-posta: kaynak sessizliği, zaman damgası hatası, doğrulama bulgusu,
    // zamanlayıcı hatası.
    // transport: smtp | log (yalnızca sunucu günlüğüne yazar) | off
    'mail' => [
        'transport'  => 'off',
        'host'       => 'smtp.kurum.local',
        'port'       => 587,
        'encryption' => 'starttls',      // starttls | tls (465) | none
        'username'   => '',
        'password'   => '',
        'from'       => 'damga@kurum.local',
        'from_name'  => 'Damga',
        'verify_peer'=> true,
    ],
];
