<?php
declare(strict_types=1);

namespace Damga;

/**
 * Bağımlılıksız e-posta gönderimi. Yapılandırma /etc/damga/config.php:
 *
 *   'mail' => [
 *       'transport'  => 'smtp',          // smtp | log | off
 *       'host'       => 'smtp.kurum.com.tr',
 *       'port'       => 587,
 *       'encryption' => 'starttls',      // starttls | tls (465) | none
 *       'username'   => 'damga@kurum.com.tr',
 *       'password'   => '...',
 *       'from'       => 'damga@kurum.com.tr',
 *       'from_name'  => 'Damga',
 *       'verify_peer'=> true,
 *   ],
 *
 * Parola veritabanında değil yapılandırma dosyasında durur (0640 root:damga).
 */
final class Mailer
{
    public static function transport(): string
    {
        $t = (string) Config::get('mail.transport', 'off');
        return in_array($t, ['smtp', 'log', 'off'], true) ? $t : 'off';
    }

    /** @throws \RuntimeException gönderilemezse */
    public static function send(string $to, string $subject, string $body): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException("Geçersiz alıcı: $to");
        }
        $subject = self::oneLine($subject);
        switch (self::transport()) {
            case 'off':
                throw new \RuntimeException('E-posta gönderimi kapalı (mail.transport = off).');
            case 'log':
                error_log("[damga-mail] to=$to subject=$subject\n$body");
                return;
            default:
                (new Smtp(
                    (string) Config::get('mail.host', 'localhost'),
                    (int) Config::get('mail.port', 587),
                    (string) Config::get('mail.encryption', 'starttls'),
                    (bool) Config::get('mail.verify_peer', true)
                ))->send(self::from(), $to, self::message($to, $subject, $body), (string) Config::get('mail.username', ''),
                    (string) Config::get('mail.password', ''));
        }
    }

    public static function from(): string
    {
        $f = (string) Config::get('mail.from', '');
        return filter_var($f, FILTER_VALIDATE_EMAIL) ? $f : 'damga@' . (gethostname() ?: 'localhost');
    }

    /** RFC 5322 ileti: UTF-8 başlıklar, base64 gövde (nokta doldurma gerektirmez). */
    public static function message(string $to, string $subject, string $body): string
    {
        $name = self::oneLine((string) Config::get('mail.from_name', 'Damga'));
        $from = self::from();
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $h = [
            'Date: ' . date(DATE_RFC2822),
            'From: =?UTF-8?B?' . base64_encode($name) . "?= <$from>",
            "To: <$to>",
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
        ];
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        return implode("\r\n", $h) . "\r\n\r\n" . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $body)), 76, "\r\n"));
    }

    /** Başlık enjeksiyonuna karşı: satır sonları kaldırılır. */
    private static function oneLine(string $s): string
    {
        return trim(preg_replace('/[\r\n\t]+/', ' ', $s));
    }
}

/** En küçük SMTP istemcisi: EHLO, STARTTLS/TLS, AUTH LOGIN, tek alıcı. */
final class Smtp
{
    /** @var resource|null */
    private $sock = null;

    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,
        private bool $verifyPeer
    ) {
    }

    public function send(string $from, string $to, string $message, string $user, string $pass): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'      => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeer,
            'peer_name'        => $this->host,
            'cafile'           => Config::get('mail.ca_file') ?: null,
        ]]);
        $remote = ($this->encryption === 'tls' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $sock = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw new \RuntimeException("SMTP sunucusuna bağlanılamadı ($remote): $errstr");
        }
        $this->sock = $sock;
        stream_set_timeout($sock, 15);
        try {
            $this->expect(220);
            $ehlo = 'EHLO ' . (gethostname() ?: 'damga');
            $caps = $this->cmd($ehlo, 250);
            if ($this->encryption === 'starttls') {
                if (!str_contains(strtoupper($caps), 'STARTTLS')) {
                    throw new \RuntimeException('Sunucu STARTTLS desteklemiyor; parola düz metin gönderilmez.');
                }
                $this->cmd('STARTTLS', 220);
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new \RuntimeException('TLS el sıkışması başarısız (sertifika doğrulanamadı mı?).');
                }
                $this->cmd($ehlo, 250);
            }
            if ($user !== '') {
                if ($this->encryption === 'none') {
                    throw new \RuntimeException('Şifrelemesiz bağlantıda kimlik bilgisi gönderilmez.');
                }
                $this->cmd('AUTH LOGIN', 334);
                $this->cmd(base64_encode($user), 334);
                $this->cmd(base64_encode($pass), 235);
            }
            $this->cmd("MAIL FROM:<$from>", 250);
            $this->cmd("RCPT TO:<$to>", [250, 251]);
            $this->cmd('DATA', 354);
            $this->write($message . "\r\n.\r\n");
            $this->expect(250);
            $this->write("QUIT\r\n");
        } finally {
            fclose($sock);
            $this->sock = null;
        }
    }

    private function cmd(string $line, int|array $ok): string
    {
        $this->write($line . "\r\n");
        return $this->expect($ok);
    }

    private function write(string $data): void
    {
        if (@fwrite($this->sock, $data) === false) {
            throw new \RuntimeException('SMTP bağlantısı koptu.');
        }
    }

    private function expect(int|array $ok): string
    {
        $resp = '';
        while (($line = fgets($this->sock, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, (array) $ok, true)) {
            throw new \RuntimeException('SMTP hatası: ' . trim($resp ?: 'yanıt yok'));
        }
        return $resp;
    }
}
