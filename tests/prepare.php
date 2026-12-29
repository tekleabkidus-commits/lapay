<?php

declare(strict_types=1);

// Creates an empty test database with the schema and the platform data. Usage: composer test:prepare
$root = dirname(__DIR__);
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$env = parse_ini_file($root.'/.env.testing', false, INI_SCANNER_RAW) ?: [];
$get = static fn (string $k): string => (string) (getenv($k) ?: ($env[$k] ?? ''));
$name = $get('DB_DATABASE');
if (! str_ends_with($name, '_test')) {
    exit("Refusing: the test database name must end in _test.\n");
}
$pdo = new PDO("pgsql:host={$get('DB_HOST')};dbname=postgres", $get('DB_USERNAME'), $get('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP DATABASE IF EXISTS \"$name\" WITH (FORCE)");
$pdo->exec("CREATE DATABASE \"$name\"");
foreach (['lalapay:provision-db-roles', 'migrate --force --database=pgsql_owner', 'lalapay:install'] as $cmd) {
    passthru(PHP_BINARY." $root/artisan $cmd --env=testing", $code);
    if ($code !== 0) {
        exit($code);
    }
}

// One copy for each parallel test process.
for ($i = 1; $i <= 8; $i++) {
    $pdo->exec("DROP DATABASE IF EXISTS \"{$name}_$i\" WITH (FORCE)");
    $pdo->exec("CREATE DATABASE \"{$name}_$i\" TEMPLATE \"$name\"");
}
