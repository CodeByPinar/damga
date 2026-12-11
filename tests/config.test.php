<?php
// Test yapılandırması. Ortam değişkenleriyle ezilebilir (CI).
$host = getenv('DAMGA_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('DAMGA_TEST_DB_PORT') ?: '3306';
$dsn = "mysql:host=$host;port=$port;dbname=damga_test;charset=utf8mb4";

return [
    'db'         => ['dsn' => $dsn, 'user' => 'damga_test_app', 'pass' => getenv('DAMGA_TEST_APP_PASS') ?: 'app-test-pass'],
    'db_migrate' => ['dsn' => $dsn, 'user' => 'damga_test_migrate', 'pass' => getenv('DAMGA_TEST_MIGRATE_PASS') ?: 'migrate-test-pass'],
    'secure_cookies' => false,
    'debug' => true,
];
