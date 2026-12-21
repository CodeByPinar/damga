<?php
declare(strict_types=1);

// Damga Merkez: çok müşterili sunucuda tüm müşterilerin durumu.
// Müşterilerin veritabanına ve loglarına erişmez; yalnızca her müşterinin
// zamanlayıcısının yazdığı durum özetini okur.
//
//   damga-musteri durum                 tablo
//   php bin/merkez.php --kontrol        sorunlu müşteri varsa çıkış kodu 1 (izleme sistemleri için)
//   php bin/merkez.php --json           makine okunur çıktı
//   php bin/merkez.php --eposta         sorun varsa ve değiştiyse uyarı e-postası (damga-merkez.timer)

require __DIR__ . '/../src/bootstrap.php';

use Damga\Config;
use Damga\Mailer;
use Damga\Merkez;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = (string) Config::get('merkez.kok', '/var/lib/damga-musteri');
$rows = Merkez::read($root);
$label = ['ok' => 'tamam', 'warn' => 'uyarı', 'crit' => 'SORUN'];

if (in_array('--json', $argv, true)) {
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

$bad = array_values(array_filter($rows, static fn ($r) => $r['degerlendirme']['durum'] !== 'ok'));

if (in_array('--eposta', $argv, true)) {
    $to = array_values(array_filter((array) Config::get('merkez.alici', []), static fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    $stateFile = '/var/lib/damga-merkez/son-uyari.json';
    $prev = is_readable($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
    $fp = Merkez::fingerprint($rows);
    $every = max(1, (int) Config::get('merkez.hatirlat_saat', 24)) * 3600;
    $due = $fp !== '' && ($fp !== ($prev['iz'] ?? '') || time() - (int) ($prev['zaman'] ?? 0) >= $every);
    $cleared = $fp === '' && ($prev['iz'] ?? '') !== '';
    if (($due || $cleared) && $to && Mailer::transport() !== 'off') {
        if ($cleared) {
            $subject = 'Damga Merkez: tüm müşteriler normal';
            $body = "Önceki uyarıdaki sorunlar giderildi. " . count($rows) . " müşterinin hepsi normal.\n";
        } else {
            $subject = 'Damga Merkez: ' . count($bad) . ' müşteride sorun';
            $body = '';
            foreach ($bad as $r) {
                $body .= "{$r['ad']} (" . ($r['ozet']['kurum'] ?? '?') . ") — {$label[$r['degerlendirme']['durum']]}\n";
                foreach ($r['degerlendirme']['sorunlar'] as $s) {
                    $body .= "  • $s\n";
                }
                $body .= "\n";
            }
            $body .= "Ayrıntı: sudo damga-musteri durum\n";
        }
        $sent = 0;
        foreach ($to as $a) {
            try {
                Mailer::send($a, $subject, $body);
                $sent++;
            } catch (\Throwable $e) {
                fwrite(STDERR, "E-posta gönderilemedi ($a): {$e->getMessage()}\n");
            }
        }
        if ($sent > 0) {
            @file_put_contents($stateFile, json_encode(['iz' => $fp, 'zaman' => time()]));
        }
        echo "Uyarı e-postası: $sent alıcı.\n";
    } elseif ($fp === '' && ($prev['iz'] ?? '') === '') {
        echo "Sorun yok.\n";
    } else {
        echo $to && Mailer::transport() !== 'off' ? "Sorunlar değişmedi; e-posta gönderilmedi.\n" : "E-posta tanımlı değil (/etc/damga-merkez/merkez.php).\n";
    }
    exit(0);
}

if (!$rows) {
    echo "Müşteri yok ($root).\n";
    exit(0);
}
$w = max(8, ...array_map(static fn ($r) => mb_strlen($r['ad']), $rows));
printf("%-{$w}s  %-6s  %-22s  %-16s  %-16s  %-10s  %s\n", 'MÜŞTERİ', 'DURUM', 'KURUM', 'SON KAYIT', 'SON ÇALIŞMA', 'BAKİYE', 'DİSK BOŞ');
foreach ($rows as $r) {
    $o = $r['ozet'] ?? [];
    $disk = $o['disk']['bos'] ?? null;
    printf("%-{$w}s  %-6s  %-22s  %-16s  %-16s  %-10s  %s\n",
        $r['ad'], $label[$r['degerlendirme']['durum']], mb_strimwidth((string) ($o['kurum'] ?? '—'), 0, 22, '…'),
        ago($o['son_kayit'] ?? null), ago($o['son_calisma'] ?? null),
        isset($o['bakiye']) ? fmt_int($o['bakiye']) : '—', $disk === null ? '—' : fmt_bytes($disk));
    foreach ($r['degerlendirme']['sorunlar'] as $s) {
        echo str_repeat(' ', $w + 2) . "• $s\n";
    }
}
echo "\n" . count($rows) . ' müşteri, ' . count($bad) . " sorunlu.\n";
exit(in_array('--kontrol', $argv, true) && $bad ? 1 : 0);
