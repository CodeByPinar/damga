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

    // Bu dosyanın yanında iki dosya daha durur (install.sh üretir):
    //   migrate.php  Tablo ve tetikleyici oluşturabilen hesap. Yalnızca root okur (600);
    //                buraya yazmayın, bu dosyayı web uygulaması okuyabilir.
    //                <?php return ['dsn' => '...', 'user' => 'damga_migrate', 'pass' => '...'];
    //   app-key.php  2FA anahtarlarını şifreleyen anahtar (root:damga 640).
    //                <?php return '64 onaltılık karakter';   (openssl rand -hex 32)

    // HTTPS arkasında true olmalı (oturum çerezi yalnızca HTTPS ile gider).
    'secure_cookies' => true,

    // Hata ayrıntılarını ekrana bas. Üretimde false.
    'debug' => false,

    // E-postalardaki bağlantılar için uygulamanın adresi.
    'app_url' => 'https://damga.kurum.local',

    // Zaman damgası. Dış sağlayıcı tanımlanana kadar kurulum tamamlanmamış
    // sayılır. Sağlayıcıyı install.sh ile tanımlamak önerilir (--kamusm-id ya
    // da --tsa-url); betik ayarları /etc/damga/tsa-provider.php'ye, parolayı
    // /etc/damga/tsa-secret.php'ye yazar ve bu bölümün üzerine uygular.
    //   kamusm  : TÜBİTAK Kamu SM (customer_id; parola tsa-secret.php'de)
    //   rfc3161 : RFC 3161 destekleyen başka bir sağlayıcı (url)
    //   local   : install.sh'nin ürettiği kurum içi sertifika (deneme; nitelikli değildir)
    //   off     : damga alınmaz
    'tsa' => [
        'mode'      => 'local',
        'dir'       => '/etc/damga/tsa',          // local: ca.crt, tsa.crt, tsa.key
        'ca_public' => '/etc/damga/tsa-ca.crt',   // yerel kökün açık kopyası
        // 'mode'        => 'kamusm',
        // 'customer_id' => '12345',
        // 'url'         => 'http://zd.kamusm.gov.tr',   // varsayılan
        // 'mode'     => 'rfc3161',
        // 'url'      => 'https://zd.saglayici.com.tr/tsa',
        // 'name'     => 'Sağlayıcının adı',
        // 'username' => '',
        // 'ca_file'  => '/etc/damga/tsa-provider-ca.crt',   // dış sağlayıcının kökleri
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
