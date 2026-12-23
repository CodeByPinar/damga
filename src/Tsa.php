<?php
declare(strict_types=1);

namespace Damga;

/**
 * RFC 3161 zaman damgası. Kipler:
 *
 *   kamusm   TÜBİTAK Kamu SM zaman damgası. Standart RFC 3161 isteği, Kamu SM'nin
 *            "identity" başlığıyla (müşteri numarası + parola) gönderilir.
 *   rfc3161  Standart RFC 3161 HTTP sunucusu (URL). Kullanıcı adı/parola
 *            gerekiyorsa HTTP Basic ile gönderilir.
 *   local    install.sh'nin ürettiği kurum içi sertifika (/etc/damga/tsa).
 *            Deneme ve kurum içi kanıt içindir; nitelikli zaman damgası değildir.
 *   off      Damga alınmaz.
 *
 * Sağlayıcı ayarları /etc/damga/config.php'deki 'tsa' bölümünde ya da
 * install.sh'nin yazdığı /etc/damga/tsa-provider.php dosyasındadır. Parola
 * yalnızca mühürleme kullanıcısının okuyabildiği /etc/damga/tsa-secret.php
 * dosyasında durur; web uygulaması okuyamaz.
 *
 * openssl komut satırı aracını kullanır; yalnızca CLI'de (zamanlayıcı) çalışır.
 */
final class Tsa
{
    public const MODES = ['kamusm', 'rfc3161', 'local', 'off'];
    public const KAMUSM_URL = 'http://zd.kamusm.gov.tr';
    private const OID_SIGNED_DATA = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07\x02";

    private static ?array $secret = null;

    public static function mode(): string
    {
        $m = (string) Config::get('tsa.mode', 'local');
        return in_array($m, self::MODES, true) ? $m : 'off';
    }

    /** Dış (nitelikli olabilecek) bir sağlayıcı tanımlı mı? */
    public static function external(): bool
    {
        return in_array(self::mode(), ['kamusm', 'rfc3161'], true);
    }

    public static function label(): string
    {
        return match (self::mode()) {
            'kamusm'  => 'Kamu SM zaman damgası',
            'rfc3161' => 'Dış zaman damgası: ' . self::providerName(),
            'local'   => 'Yerel zaman damgası (deneme / kurum içi)',
            default   => 'Kapalı',
        };
    }

    public static function name(): string
    {
        return match (self::mode()) {
            'kamusm'  => 'Kamu SM',
            'rfc3161' => self::providerName(),
            default   => 'Damga yerel TSA',
        };
    }

    private static function providerName(): string
    {
        return (string) (Config::get('tsa.name') ?: parse_url((string) Config::get('tsa.url', ''), PHP_URL_HOST) ?: 'tanımsız');
    }

    /**
     * Doğrulamada güvenilen kök sertifika(lar). Damga hangi kiple alındıysa o
     * kibin kökü kullanılır; sağlayıcı değişse de eski damgalar doğrulanır.
     * Dış sağlayıcı dosyası birden çok kök içerebilir (install.sh ekler).
     */
    public static function caFile(?string $mode = null): string
    {
        $mode ??= self::mode();
        if ($mode === 'local') {
            $local = self::dir() . '/ca.crt';
            return is_readable($local) ? $local : (string) Config::get('tsa.ca_public', '/etc/damga/tsa-ca.crt');
        }
        return (string) Config::get('tsa.ca_file', '');
    }

    private static function dir(): string
    {
        return rtrim((string) Config::get('tsa.dir', '/etc/damga/tsa'), '/');
    }

    private static function url(): string
    {
        $url = (string) Config::get('tsa.url', self::mode() === 'kamusm' ? self::KAMUSM_URL : '');
        if (!preg_match('#^https?://#', $url)) {
            throw new \RuntimeException('Zaman damgası sunucusu adresi tanımlı değil (tsa.url).');
        }
        return $url;
    }

    /** Parola gibi gizli değerler: önce tsa-secret.php, yoksa config. */
    private static function secret(string $key): string
    {
        if (self::$secret === null) {
            $f = (string) Config::get('tsa.secret_file', '/etc/damga/tsa-secret.php');
            $v = is_file($f) && is_readable($f) ? require $f : [];
            self::$secret = is_array($v) ? $v : [];
        }
        return (string) (self::$secret[$key] ?? Config::get("tsa.$key", ''));
    }

    /** Yalnızca testler için. */
    public static function resetSecret(): void
    {
        self::$secret = null;
    }

    private static function customerId(): int
    {
        $id = (string) Config::get('tsa.customer_id', self::secret('customer_id'));
        if (!ctype_digit($id) || (int) $id <= 0) {
            throw new \RuntimeException('Kamu SM müşteri numarası tanımlı değil (tsa.customer_id).');
        }
        return (int) $id;
    }

    private static function kamusmPassword(): string
    {
        $p = self::secret('password');
        if ($p === '') {
            throw new \RuntimeException('Kamu SM parolası tanımlı değil (/etc/damga/tsa-secret.php).');
        }
        return $p;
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
            $query = (string) file_get_contents("$tmp/q.tsq");
            switch (self::mode()) {
                case 'local':
                    self::run(['openssl', 'ts', '-reply', '-config', self::localConfig(), '-queryfile', "$tmp/q.tsq", '-out', "$tmp/r.tsr"]);
                    break;
                case 'rfc3161':
                    file_put_contents("$tmp/r.tsr", self::response(self::post($query, self::basicAuth())));
                    break;
                case 'kamusm':
                    $id = self::customerId();
                    $headers = ['identity: ' . self::kamusmIdentity($id, self::kamusmPassword(), (string) hex2bin($sha256))];
                    file_put_contents("$tmp/r.tsr", self::response(self::post($query, $headers), 'Kamu SM'));
                    break;
                default:
                    throw new \RuntimeException('Zaman damgası kapalı (tsa.mode = off).');
            }
            // Yanıt bu isteğe mi ait: özet ve tek kullanımlık sayı (nonce) istekle karşılaştırılır.
            self::run(['openssl', 'ts', '-verify', '-queryfile', "$tmp/q.tsq", '-in', "$tmp/r.tsr", '-CAfile', self::requireCa()]);
            $info = self::info("$tmp/r.tsr");
            // Arşivde hazırlanıp tek adımda yerine konur: state ve archive ayrı bağlama
            // noktası olabilir (systemd ReadWritePaths) ve kayıtsız kalmış eski dosya 0440'tır.
            $part = "$tokenFile.part";
            try {
                if (!copy("$tmp/r.tsr", $part) || !rename($part, $tokenFile)) {
                    throw new \RuntimeException("Damga dosyası yazılamadı: $tokenFile");
                }
            } finally {
                if (is_file($part)) {
                    unlink($part);
                }
            }
            // Yeni dosya damga-seal grubunda kalabilir; web
            // uygulamasının (indirme, dışa aktarım) okuyabilmesi için arşiv
            // dizininin grubuna (damga) alınır.
            $g = @filegroup(dirname($tokenFile));
            if ($g !== false && @filegroup($tokenFile) !== $g) {
                @chgrp($tokenFile, $g);
            }
            @chmod($tokenFile, 0440);
            return $info;
        } finally {
            array_map('unlink', glob("$tmp/*") ?: []);
            @rmdir($tmp);
        }
    }

    /** Damganın bu özete ait olduğunu ve güvenilen köke zincirlendiğini doğrular. */
    public static function verify(string $sha256, string $tokenFile, ?string $mode = null): void
    {
        self::run(['openssl', 'ts', '-verify', '-digest', $sha256, '-in', $tokenFile, '-CAfile', self::requireCa($mode)]);
    }

    private static function requireCa(?string $mode = null): string
    {
        $ca = self::caFile($mode);
        if ($ca === '' || !is_file($ca)) {
            throw new \RuntimeException('Doğrulama için kök sertifika yok (tsa.ca_file).');
        }
        return $ca;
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

    // ------------------------------------------------------------------ Kamu SM

    /**
     * Kamu SM "identity" başlığı: ESYAReqEx ::= SEQUENCE { userid INTEGER,
     * salt OCTET STRING, iterationCount INTEGER, iv OCTET STRING,
     * encryptedMessageImprint OCTET STRING } yapısının DER kodlamasının hex hali.
     * Anahtar PBKDF2-HMAC-SHA256(parola, salt, 100) ile türetilir, özet
     * AES-256-CBC ile şifrelenir; salt ve IV aynı 16 rastgele bayttır.
     * Yineleme sayısı (100) ve http:// adresi Kamu SM'nin protokolüdür, buradan
     * değiştirilemez. Ağı dinleyen biri parolayı çevrimdışı deneyebilir; uzun ve
     * rastgele bir parola kullanın (tsa-test.php kısa parolada uyarır).
     */
    public static function kamusmIdentity(int $customerId, string $password, string $imprint, ?string $iv = null): string
    {
        $iv ??= random_bytes(16);
        if (strlen($iv) !== 16) {
            throw new \InvalidArgumentException('IV 16 bayt olmalı.');
        }
        $key = hash_pbkdf2('sha256', $password, $iv, 100, 32, true);
        $enc = openssl_encrypt($imprint, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($enc === false) {
            throw new \RuntimeException('Kimlik başlığı şifrelenemedi.');
        }
        return bin2hex(self::derSeq(self::derInt($customerId) . self::derOctets($iv) . self::derInt(100)
            . self::derOctets($iv) . self::derOctets($enc)));
    }

    /** Kamu SM kalan damga bakiyesi. */
    public static function kamusmCredits(): int
    {
        $id = self::customerId();
        $ms = (string) (int) floor(microtime(true) * 1000);
        $headers = [
            'identity: ' . self::kamusmIdentity($id, self::kamusmPassword(), sha1($id . $ms, true)),
            "credit_req: $id",
            "credit_req_time: $ms",
        ];
        $body = self::post('', $headers);
        if (!preg_match('/^[\x20-\x7E\s]*$/', $body) || !preg_match('/\d+/', $body, $m)) {
            throw new \RuntimeException('Kamu SM bakiye yanıtı okunamadı' . self::errorText($body, ': '));
        }
        return (int) $m[0];
    }

    // ------------------------------------------------------------------ HTTP ve DER

    /** @return list<string> */
    private static function basicAuth(): array
    {
        $user = (string) Config::get('tsa.username', self::secret('username'));
        if ($user !== '' && !self::confidential(self::url())) {
            throw new \RuntimeException('Kullanıcı adı ve parola şifresiz bağlantıyla (http://) gönderilmez; tsa.url https:// ile başlamalı.');
        }
        return $user === '' ? [] : ['Authorization: Basic ' . base64_encode($user . ':' . self::secret('password'))];
    }

    /** Parola bu adrese açık metin olarak ağa çıkmadan gönderilebilir mi (HTTPS ya da aynı makine)? */
    public static function confidential(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            || in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', '[::1]', 'localhost'], true);
    }

    /** Kamu SM parolası kısa mı? İstek dinlenirse kısa parola çevrimdışı denenerek bulunabilir. */
    public static function weakPassword(): bool
    {
        return self::mode() === 'kamusm' && !self::confidential(self::url()) && strlen(self::secret('password')) < 16;
    }

    /** @param list<string> $extra */
    private static function post(string $body, array $extra = []): string
    {
        $headers = array_merge(['Content-Type: application/timestamp-query', 'Cache-Control: no-cache',
            'Content-Length: ' . strlen($body)], $extra);
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body, 'timeout' => 20, 'ignore_errors' => true]]);
        $resp = @file_get_contents(self::url(), false, $ctx);
        $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})(\s|$)#', $http_response_header[0], $m) ? (int) $m[1] : 0;
        if ($resp === false || $status !== 200) {
            throw new \RuntimeException("Zaman damgası sunucusu yanıt vermedi (HTTP $status).");
        }
        return $resp;
    }

    /**
     * Sunucu yanıtını openssl'in okuyacağı TimeStampResp'e çevirir. Bazı
     * sağlayıcılar yalnızca imzalı belirteci (ContentInfo) döndürür; o durumda
     * "granted" durumuyla sarılır. Damga yoksa yanıttaki hata metni gösterilir.
     */
    public static function response(string $body, string $who = 'Zaman damgası sunucusu'): string
    {
        $pos = strpos($body, self::OID_SIGNED_DATA);
        if ($pos === false) {
            throw new \RuntimeException("$who damga vermedi" . self::errorText($body, ': '));
        }
        // Yanıt zaten TimeStampResp ise (ilk öğesi PKIStatusInfo SEQUENCE'ı) olduğu gibi kalır.
        [$first] = self::derHeader($body, 0);
        if ($first !== null && ($body[$first] ?? '') === "\x30") {
            return $body;
        }
        // Yalnızca ContentInfo geldiyse: OID'den hemen önceki SEQUENCE.
        for ($i = $pos - 1; $i >= max(0, $pos - 6); $i--) {
            if ($body[$i] !== "\x30") {
                continue;
            }
            [$start, $len] = self::derHeader($body, $i);
            if ($start === $pos && $start + $len <= strlen($body)) {
                $info = substr($body, $i, $start - $i + $len);
                return self::derSeq(self::derSeq(self::derInt(0)) . $info);
            }
        }
        throw new \RuntimeException("$who yanıtı çözülemedi.");
    }

    /** ASN.1 yanıttaki okunabilir metinler (ör. "User 999 is not known"). */
    private static function errorText(string $body, string $prefix): string
    {
        $out = [];
        if (preg_match_all('/[\x0C\x13\x16\x1A]([\x03-\x7F])/', $body, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$lenByte, $off]) {
                $s = substr($body, $off + 1, ord($lenByte));
                if (strlen($s) === ord($lenByte) && preg_match('/^[\x20-\x7E]+$/', $s) && preg_match('/[A-Za-z]{3}/', $s)) {
                    $out[] = trim($s);
                }
            }
        }
        if (!$out && preg_match('/^[\x20-\x7E\s]{3,300}$/', trim($body))) {
            $out[] = trim($body);
        }
        return $out ? $prefix . mb_substr(implode(' · ', array_unique($out)), 0, 300) : '';
    }

    /** @return array{0:?int,1:int} içerik başlangıcı ve uzunluğu */
    private static function derHeader(string $b, int $i): array
    {
        if (!isset($b[$i + 1])) {
            return [null, 0];
        }
        $l = ord($b[$i + 1]);
        if ($l < 0x80) {
            return [$i + 2, $l];
        }
        $n = $l & 0x7F;
        if ($n < 1 || $n > 4 || !isset($b[$i + 1 + $n])) {
            return [null, 0];
        }
        $len = 0;
        for ($k = 0; $k < $n; $k++) {
            $len = ($len << 8) | ord($b[$i + 2 + $k]);
        }
        return [$i + 2 + $n, $len];
    }

    private static function derLen(int $n): string
    {
        if ($n < 0x80) {
            return chr($n);
        }
        $s = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($s)) . $s;
    }

    private static function derSeq(string $content): string
    {
        return "\x30" . self::derLen(strlen($content)) . $content;
    }

    private static function derOctets(string $s): string
    {
        return "\x04" . self::derLen(strlen($s)) . $s;
    }

    private static function derInt(int $n): string
    {
        $s = ltrim(pack('J', $n), "\0");
        if ($s === '' || (ord($s[0]) & 0x80)) {
            $s = "\0" . $s;
        }
        return "\x02" . self::derLen(strlen($s)) . $s;
    }

    // ------------------------------------------------------------------ Yerel TSA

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
