<?php
declare(strict_types=1);

// Ön denetleyici. Nginx tüm istekleri buraya yönlendirir;
// public/ dışındaki hiçbir dosya web'den erişilebilir değildir.

require __DIR__ . '/../src/bootstrap.php';

use Damga\Auth;
use Damga\Config;
use Damga\Csrf;
use Damga\Db;
use Damga\HttpError;
use Damga\View;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$path = $path !== '/' ? rtrim($path, '/') : '/';

// Geliştirme sunucusu (php -S) için statik dosyalar.
if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}

try {
    // Yeni oturum yalnızca giriş sayfasında açılır (CSRF belirteci için).
    Auth::startSession($path === '/login');
    if ($method === 'POST') {
        Csrf::verify();
    }

    $routes = require __DIR__ . '/../src/routes.php';
    foreach (glob(__DIR__ . '/../src/routes/*.php') as $file) {
        $routes = array_merge($routes, require $file);
    }
    $allowed = [];
    foreach ($routes as [$m, $pattern, $handler]) {
        if (preg_match('#^' . $pattern . '$#u', $path, $match)) {
            if ($m !== $method) {
                $allowed[] = $m;
                continue;
            }
            $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            $out = $handler(...$params);
            if (is_string($out)) {
                echo $out;
            }
            exit;
        }
    }
    throw new HttpError($allowed ? 405 : 404);
} catch (HttpError $e) {
    http_response_code($e->status);
    echo View::render('error', ['title' => 'Hata', 'status' => $e->status, 'message' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log('[damga] ' . $e);
    http_response_code(500);
    $msg = Config::get('debug') ? $e->getMessage() . "\n" . $e->getTraceAsString() : 'Beklenmeyen bir hata oluştu. Ayrıntı sunucu günlüğünde.';
    try {
        echo View::render('error', ['title' => 'Hata', 'status' => 500, 'message' => $msg]);
    } catch (\Throwable) {
        echo e($msg);
    }
}
