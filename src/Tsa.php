<?php
declare(strict_types=1);

namespace Damga;

/**
 * RFC 3161 zaman damgası. İki kip:
 *
 *   local    Sunucuda install.sh'nin ürettiği kurum içi zaman damgası
 *            sertifikası (/etc/damga/tsa). Kaydın o anda var olduğunu ve
 *            sonradan değişmediğini gösterir; ancak nitelikli (5070 sayılı
 *            Kanun anlamında) zaman damgası değildir.
 *   rfc3161  Dış bir zaman damgası sunucusu (URL). Kullanıcı adı/parola
 *            gerekiyorsa HTTP Basic ile gönderilir.
 *
 * openssl komut satırı aracını kullanır; yalnızca CLI'de (zamanlayıcı) çalışır.
 * Web havuzunda proc_open kapalıdır.
 */
final class Tsa
{
    public static function mode(): string
    {
        $m = (string) Config::get('tsa.mode', 'local');
        return in_array($m, ['local', 'rfc3161', 'off'], true) ? $m : 'off';
    }

    public static function label(): string
    {
        return match (self::mode()) {
            'local'   => 'Yerel zaman damgası (kurum içi)',
            'rfc3161' => 'Dış zaman damgası: ' . (Config::get('tsa.name') ?: parse_url((string) Config::get('tsa.url', ''), PHP_URL_HOST) ?: 'tanımsız'),
            default   => 'Kapalı',
        };
    }

    public static function name(): string
    {
        return self::mode() === 'rfc3161'
            ? (string) (Config::get('tsa.name') ?: Config::get('tsa.url', ''))
            : 'Damga yerel TSA';
    }

    /** Doğrulamada güvenilen kök sertifika. */
    public static function caFile(): string
    {
        return self::mode() === 'local'
            ? (string) Config::get('tsa.ca_file', self::dir() . '/ca.crt')
            : (string) Config::get('tsa.ca_file', '');
    }

    private static function dir(): string
    {
        return rtrim((string) Config::get('tsa.dir', '/etc/damga/tsa'), '/');
    }

    /**
     * SHA-256 özeti için damga alır, yanıtı $tokenFile'a yazar.
     * @return array{gen_time:string, serial:string}
     */
    public static function stamp(string $sha256, string $tokenFile): array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw new \InvalidArgumentException('Özet geçersiz.');
        }
        $tmp = self::tmp();
        try {
            self::run(['openssl', 'ts', '-query', '-digest', $sha256, '-sha256', '-cert', '-out', "$tmp/q.tsq"]);
            if (self::mode() === 'local') {
                self::run(['openssl', 'ts', '-reply', '-config', self::localConfig(), '-queryfile', "$tmp/q.tsq", '-out', "$tmp/r.tsr"]);
            } elseif (self::mode() === 'rfc3161') {
                file_put_contents("$tmp/r.tsr", self::post((string) file_get_contents("$tmp/q.tsq")));
            } else {
                throw new \RuntimeException('Zaman damgası kapalı (tsa.mode = off).');
            }
            self::verify($sha256, "$tmp/r.tsr");
            $info = self::info("$tmp/r.tsr");
            if (!@rename("$tmp/r.tsr", $tokenFile) && !copy("$tmp/r.tsr", $tokenFile)) {
                throw new \RuntimeException("Damga dosyası yazılamadı: $tokenFile");
            }
            @chmod($tokenFile, 0440);
            return $info;
        } finally {
            array_map('unlink', glob("$tmp/*") ?: []);
            @rmdir($tmp);
        }
    }

    /** Damganın bu özete ait olduğunu ve güvenilen köke zincirlendiğini doğrular. */
    public static function verify(string $sha256, string $tokenFile): void
    {
        $ca = self::caFile();
        if ($ca === '' || !is_file($ca)) {
            throw new \RuntimeException('Doğrulama için kök sertifika yok (tsa.ca_file).');
        }
        self::run(['openssl', 'ts', '-verify', '-digest', $sha256, '-in', $tokenFile, '-CAfile', $ca]);
    }

    /** @return array{gen_time:string, serial:string} */
    public static function info(string $tokenFile): array
    {
        $out = self::run(['openssl', 'ts', '-reply', '-in', $tokenFile, '-text']);
        if (!preg_match('/^Time stamp:\s*(.+)$/m', $out, $t) || !preg_match('/^Serial number:\s*(\S+)/m', $out, $s)) {
            throw new \RuntimeException('Zaman damgası yanıtı okunamadı.');
        }
        $ts = strtotime(str_replace(' GMT', ' UTC', trim($t[1])));
        if ($ts === false) {
            throw new \RuntimeException('Zaman damgası tarihi okunamadı: ' . $t[1]);
        }
        return ['gen_time' => date('Y-m-d H:i:s', $ts), 'serial' => $s[1]];
    }

    private static function post(string $query): string
    {
        $url = (string) Config::get('tsa.url', '');
        if (!preg_match('#^https?://#', $url)) {
            throw new \RuntimeException('Zaman damgası sunucusu adresi tanımlı değil (tsa.url).');
        }
        $headers = "Content-Type: application/timestamp-query\r\n";
        $user = (string) Config::get('tsa.username', '');
        if ($user !== '') {
            $headers .= 'Authorization: Basic ' . base64_encode($user . ':' . Config::get('tsa.password', '')) . "\r\n";
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $query,
            'timeout' => 20, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int) $m[1] : 0;
        if ($body === false || $status !== 200) {
            throw new \RuntimeException("Zaman damgası sunucusu yanıt vermedi (HTTP $status).");
        }
        return $body;
    }

    /** Yerel TSA için openssl yapılandırması (seri numarası state dizininde). */
    private static function localConfig(): string
    {
        $dir = self::dir();
        foreach (['tsa.crt', 'tsa.key', 'ca.crt'] as $f) {
            if (!is_readable("$dir/$f")) {
                throw new \RuntimeException("Yerel zaman damgası anahtarı okunamıyor: $dir/$f");
            }
        }
        $state = Store::dir('state');
        Store::ensure($state);
        $serial = "$state/tsa-serial";
        if (!is_file($serial)) {
            file_put_contents($serial, "01\n");
        }
        $cnf = "$state/tsa.cnf";
        $body = <<<CNF
        [ tsa ]
        default_tsa = damga_tsa

        [ damga_tsa ]
        serial = $serial
        crypto_device = builtin
        signer_cert = $dir/tsa.crt
        certs = $dir/ca.crt
        signer_key = $dir/tsa.key
        signer_digest = sha256
        default_policy = 1.2.3.4.1
        digests = sha256, sha384, sha512
        accuracy = secs:1
        ordering = yes
        tsa_name = yes
        ess_cert_id_chain = no
        ess_cert_id_alg = sha256

        CNF;
        if (!is_file($cnf) || file_get_contents($cnf) !== $body) {
            file_put_contents($cnf, $body);
        }
        return $cnf;
    }

    private static function tmp(): string
    {
        $base = Store::dir('state');
        Store::ensure($base);
        $d = $base . '/tsa-' . bin2hex(random_bytes(6));
        mkdir($d, 0700);
        return $d;
    }

    /** Kabuk kullanmadan komut çalıştırır; başarısızsa stderr ile hata atar. */
    public static function run(array $cmd): string
    {
        if (!function_exists('proc_open')) {
            throw new \RuntimeException('Bu işlem yalnızca komut satırında (zamanlayıcıda) yapılabilir.');
        }
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            throw new \RuntimeException('Komut başlatılamadı: ' . $cmd[0]);
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        if ($code !== 0) {
            $msg = trim(preg_replace('/\s+/', ' ', $err ?: $out));
            throw new \RuntimeException(mb_substr("openssl {$cmd[1]} {$cmd[2]} başarısız: $msg", 0, 450));
        }
        return (string) $out;
    }
}
