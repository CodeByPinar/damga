<?php
declare(strict_types=1);

namespace Damga;

final class Csrf
{
    public static function token(): string
    {
        return $_SESSION['_csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function verify(): void
    {
        $sent = $_POST['_csrf'] ?? '';
        if (!is_string($sent) || !isset($_SESSION['_csrf']) || !hash_equals($_SESSION['_csrf'], $sent)) {
            throw new HttpError(419);
        }
    }
}
