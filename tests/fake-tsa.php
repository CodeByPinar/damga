<?php
declare(strict_types=1);

// Testler için sahte zaman damgası sunucusu (php -S yönlendiricisi).
// Kamu SM gibi davranır: "identity" başlığını çözer, şifreli özetin istekteki
// özetle aynı olduğunu denetler, yerel TSA ile damga üretir ve yalnızca
// imzalı belirteci (ContentInfo) döndürür. Hatalarda Kamu SM gibi HTTP 200 ve
// ASN.1 içinde metin döner. Bakiye isteğine düz sayı döner.
//
// Ortam: FAKE_TSA_CNF (openssl ts yapılandırması), FAKE_TSA_ID, FAKE_TSA_PASS

$body = (string) file_get_contents('php://input');
$fail = static function (string $msg): never {
    header('Content-Type: application/timestamp-reply');
    echo "\x30" . chr(strlen($msg) + 2) . "\x0C" . chr(strlen($msg)) . $msg;
    exit;
};

$der = hex2bin((string) ($_SERVER['HTTP_IDENTITY'] ?? '')) ?: '';
// 30 L 02 L id 04 10 salt 02 01 64 04 10 iv 04 L enc
$p = 2 + (ord($der[1] ?? "\0") & 0x80 ? (ord($der[1]) & 0x7F) : 0);
$read = static function (string $tag) use ($der, &$p): string {
    if (($der[$p] ?? '') !== $tag) {
        throw new RuntimeException('beklenmeyen etiket');
    }
    $len = ord($der[$p + 1]);
    $v = substr($der, $p + 2, $len);
    $p += 2 + $len;
    return $v;
};
try {
    $id = (int) hexdec(bin2hex($read("\x02")));
    $salt = $read("\x04");
    $iter = (int) hexdec(bin2hex($read("\x02")));
    $iv = $read("\x04");
    $enc = $read("\x04");
} catch (Throwable) {
    $fail('Identity could not be parsed');
}
if ($id !== (int) getenv('FAKE_TSA_ID')) {
    $fail("User $id is not known");
}
$key = hash_pbkdf2('sha256', (string) getenv('FAKE_TSA_PASS'), $salt, $iter, 32, true);
$imprint = openssl_decrypt($enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
if ($imprint === false || $iter !== 100 || $salt !== $iv) {
    $fail('Account could not be authenticated');
}

if (isset($_SERVER['HTTP_CREDIT_REQ'])) {
    if ($imprint !== sha1($id . $_SERVER['HTTP_CREDIT_REQ_TIME'], true)) {
        $fail('Account could not be authenticated');
    }
    echo '4321';
    exit;
}
if (!str_contains($body, $imprint)) {
    $fail('Account could not be authenticated');
}
$d = sys_get_temp_dir() . '/fake-tsa-' . bin2hex(random_bytes(4));
mkdir($d);
file_put_contents("$d/q.tsq", $body);
exec('openssl ts -reply -config ' . escapeshellarg((string) getenv('FAKE_TSA_CNF')) . " -queryfile $d/q.tsq -token_out -out $d/t.der 2>&1", $o, $code);
header('Content-Type: application/timestamp-reply');
echo $code === 0 ? file_get_contents("$d/t.der") : '';
array_map('unlink', glob("$d/*") ?: []);
rmdir($d);
