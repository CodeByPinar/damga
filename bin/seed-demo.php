<?php
declare(strict_types=1);

// DEMO verisi: hayali "Örnek Otelcilik A.Ş." için 45 günlük güvenlik duvarı,
// DHCP ve misafir ağı kayıtları; mühürler, zaman damgaları, bir doğrulama ve
// bir dışa aktarım. Bazı durumlar kasıtlıdır (iki gündür sessiz misafir ağı,
// DHCP'de kaydı olmayan bir gün, tanımlanmamış bir kaynak), panelde nasıl
// göründüklerini göstermek için.
//
// Kullanım: sudo -u damga-seal php bin/seed-demo.php
// (Arşive yazabilmek ve zaman damgası anahtarını okuyabilmek için damga-seal.)
// GÜVENLİK: Veritabanında kullanıcı varsa çalışmaz. Parola rastgele üretilir
// ve bir kez yazılır; bu betik yalnızca deneme/sunum kurulumları içindir.

require __DIR__ . '/../src/bootstrap.php';

use Damga\Auth;
use Damga\Db;
use Damga\Exporter;
use Damga\Sealer;
use Damga\Sources;
use Damga\Store;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ((int) Db::value('SELECT COUNT(*) FROM users') > 0) {
    fwrite(STDERR, "Veritabanında kullanıcı var; demo verisi yalnızca boş kuruluma yüklenir.\n");
    exit(1);
}

// Her kurulumda farklı; yalnızca bu çıktıda görünür.
$demoPassword = 'demo-' . bin2hex(random_bytes(8));
const DAYS = 45;

$users = [];
foreach ([
    'admin'    => ['admin@ornek-otel.test',   'Elif Aydın',  'admin'],
    'operator' => ['bt@ornek-otel.test',      'Burak Şahin', 'operator'],
    'viewer'   => ['denetci@ornek-otel.test', 'Selin Koç',   'viewer'],
] as $key => [$email, $name, $role]) {
    $users[$key] = [
        'id' => Db::insert('INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)',
            [$email, $name, $role, password_hash($demoPassword, PASSWORD_DEFAULT)]),
        'email' => $email, 'name' => $name, 'role' => $role, 'totp_enabled' => 0,
    ];
}

foreach ([
    'org_name'    => 'Örnek Otelcilik A.Ş.',
    'org_address' => 'Sahil Yolu No:5, 07000 Muratpaşa/Antalya',
    'org_contact' => 'Burak Şahin, Bilgi İşlem',
    'org_phone'   => '0242 000 00 00',
] as $k => $v) {
    Db::exec('REPLACE INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
}
settings_reset();

Auth::actAs($users['operator']);
$fw = Sources::save(['host' => '10.10.0.1', 'name' => 'Ana güvenlik duvarı', 'kind' => 'firewall', 'site' => 'Otel – merkez bina',
    'note' => 'pfSense 2.7. NAT ve internet çıkış kuralları loglanıyor.']);
$dh = Sources::save(['host' => '10.10.0.2', 'name' => 'DHCP sunucusu', 'kind' => 'dhcp', 'site' => 'Otel – merkez bina']);
$hs = Sources::save(['host' => '10.20.0.1', 'name' => 'Misafir ağı (hotspot)', 'kind' => 'hotspot', 'site' => 'Havuz ve plaj alanı',
    'note' => 'SMS ile kimlik doğrulama. Erişim noktası denetleyicisi.']);
// Kaynakların açılış tarihi geçmişe çekilir (takvimde "kayıt yok" görünmesin).
Db::exec('UPDATE sources SET created_at = NOW() - INTERVAL ? DAY', [DAYS + 1]);

// ---------------------------------------------------------------- Sahte kayıtlar
mt_srand(5651);
$hex = static fn (int $n): string => implode('', array_map(static fn () => dechex(mt_rand(0, 15)), range(1, $n)));
$devices = [];
for ($i = 0; $i < 40; $i++) {
    // 02: ile başlayan yerel yönetimli MAC adresleri (gerçek üretici kodu değil).
    $mac = '02:' . implode(':', str_split($hex(10), 2));
    $devices[] = ['mac' => $mac, 'ip' => '10.10.5.' . (20 + $i), 'name' => ['LAPTOP', 'IPHONE', 'GALAXY', 'IPAD', 'PC'][mt_rand(0, 4)] . '-' . strtoupper($hex(4))];
}
$devices[3]['ip'] = '10.10.5.23';
$devices[3]['name'] = 'LAPTOP-ODA214';
$dests = ['142.250.187.110:443', '157.240.9.35:443', '13.107.42.14:443', '104.18.32.47:443', '151.101.1.140:443', '93.184.216.34:80', '8.8.8.8:53'];
$guests = [];
for ($i = 0; $i < 25; $i++) {
    $guests[] = ['mac' => '02:' . implode(':', str_split($hex(10), 2)), 'ip' => '10.20.3.' . (10 + $i),
        'tel' => '+90500000' . str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT)];
}

$spool = Store::dir('spool');
$write = static function (string $host, string $day, array $lines, ?int $mtime) use ($spool): void {
    $dir = "$spool/$host";
    if (!is_dir($dir)) {
        Store::ensure($dir, 02770);
        chmod($dir, 02770); // rsyslog aynı dizine yazabilsin (umask'tan bağımsız)
    }
    $f = "$dir/$day.log";
    file_put_contents($f, implode("\n", $lines) . "\n", FILE_APPEND);
    if ($mtime !== null) {
        touch($f, $mtime);
    }
};
$ts = static fn (string $day, int $sec): string => date('Y-m-d\TH:i:s', strtotime($day) + $sec) . '.' . str_pad((string) mt_rand(0, 999), 3, '0', STR_PAD_LEFT) . '+03:00';

$today = Sealer::today();
for ($d = DAYS; $d >= 0; $d--) {
    $day = date('Y-m-d', strtotime("$today -$d days"));
    $isToday = $d === 0;
    $until = $isToday ? max(3600, time() - strtotime($today)) : 86399;
    $mtime = $isToday ? time() : strtotime($day) + 86390;

    // DHCP: güne yayılmış kiralamalar.
    $dl = [];
    foreach ($devices as $i => $dev) {
        if (mt_rand(0, 3) === 0 && $i !== 3) {
            continue;
        }
        $t = mt_rand(6 * 3600, max(6 * 3600 + 1, $until));
        $dl[$t . sprintf('%03d', $i)] = $ts($day, $t) . " 10.10.0.2 dhcp01 dhcpd[812]: DHCPREQUEST for {$dev['ip']} from {$dev['mac']} via eth1";
        $dl[$t . sprintf('%03d', $i) . 'a'] = $ts($day, $t) . " 10.10.0.2 dhcp01 dhcpd[812]: DHCPACK on {$dev['ip']} to {$dev['mac']} ({$dev['name']}) via eth1";
    }
    ksort($dl);
    if ($d !== 12) { // 12 gün önce DHCP sunucusu bakımdaydı: kayıt yok.
        $write('10.10.0.2', $day, array_values($dl), $mtime);
    }

    // Güvenlik duvarı: NAT çıkışları.
    $fl = [];
    for ($i = 0; $i < ($isToday ? 120 : 320); $i++) {
        $dev = $devices[mt_rand(0, count($devices) - 1)];
        if ($i % 40 === 0) {
            $dev = $devices[3];
        }
        $t = mt_rand(0, $until);
        $sport = mt_rand(49152, 65535);
        $nport = mt_rand(20000, 60000);
        $fl[$t . sprintf('%04d', $i)] = $ts($day, $t) . " 10.10.0.1 fw-merkez filterlog[3321]: pass out em0 tcp {$dev['ip']}:$sport -> " . $dests[mt_rand(0, count($dests) - 1)]
            . " nat 85.105.12.34:$nport mac {$dev['mac']}";
    }
    ksort($fl);
    $write('10.10.0.1', $day, array_values($fl), $mtime);

    // Misafir ağı: son iki gün sessiz (erişim noktası denetleyicisi kapalı kaldı).
    if ($d >= 2) {
        $hl = [];
        foreach ($guests as $i => $g) {
            if (mt_rand(0, 2) === 0) {
                continue;
            }
            $t = mt_rand(8 * 3600, 86000);
            $hl[$t . sprintf('%03d', $i)] = $ts($day, $t) . " 10.20.0.1 hotspot-ctl portal[455]: login ok user={$g['tel']} mac={$g['mac']} ip={$g['ip']} method=sms";
            $hl[$t . sprintf('%03d', $i) . 'b'] = $ts($day, min(86399, $t + mt_rand(600, 7200))) . " 10.20.0.1 hotspot-ctl portal[455]: logout user={$g['tel']} mac={$g['mac']} ip={$g['ip']}";
        }
        ksort($hl);
        $write('10.20.0.1', $day, array_values($hl), $mtime);
    }

    // Tanımlanmamış bir cihaz son üç gündür log gönderiyor.
    if ($d <= 2) {
        $write('10.30.0.5', $day, [$ts($day, 3600) . ' 10.30.0.5 ap-lobby hostapd: wlan0: STA 02:aa:bb:cc:dd:01 IEEE 802.11: associated'], $mtime);
    }
}

// ---------------------------------------------------------------- Mühür, damga, doğrulama
$errors = [];
Sealer::scan($today);
$n = Sealer::seal($today, 0, $errors);
$st = Sealer::stamp(10000, $errors);
Sealer::scan($today);
foreach ($errors as $e) {
    fwrite(STDERR, "UYARI: $e\n");
}

// Yetkili makam talebi: 9 gün önce, oda 214'teki dizüstü bilgisayarın IP'si.
Auth::actAs($users['operator']);
$day = date('Y-m-d', strtotime("$today -9 days"));
$code = Exporter::create(['authority' => 'Antalya Cumhuriyet Başsavcılığı', 'letter_no' => '2026/48213 Soruşturma',
    'letter_date' => date('Y-m-d', strtotime("$today -2 days")), 'date_from' => $day, 'date_to' => $day,
    'filter_text' => '10.10.5.23', 'sources' => [$fw, $dh], 'note' => 'KEP ile gönderildi; paket özeti üst yazıya eklendi.'],
    (int) $users['operator']['id']);

Auth::actAs(null);
$r = Sealer::run(); // kayıt: zamanlayıcı çalıştı, ilk doğrulama, sessizlik uyarısı

echo "Demo verisi yüklendi: Örnek Otelcilik A.Ş.\n";
printf("  %d gün mühürlendi, %d zaman damgası, dışa aktarım %s, doğrulama %d\n", $n, $st, $code, $r['verified'] ?? 0);
foreach ($users as $u) {
    printf("  %-26s %-9s %s\n", $u['email'], $u['role'], $u['name']);
}
echo "Parola (hepsi): " . $demoPassword . " (bir daha gösterilmez)\n";
