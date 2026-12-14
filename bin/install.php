<?php
declare(strict_types=1);
/**
 * Creates all tables (idempotent) and, if none exists, the first administrator.
 *   php bin/install.php
 * The MySQL database named in config/config.php must already exist and the configured user needs CREATE/ALTER/INDEX/INSERT/SELECT/UPDATE/DELETE on it.
 * (Alternative: mysql -u root -p < database/schema.mysql.sql)
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Config;
use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
Config::load();
$driver = Config::get('db.driver', 'mysql');
$sql = file_get_contents(APP_ROOT . '/database/' . ($driver === 'sqlite' ? 'schema.sqlite.sql' : 'schema.mysql.sql'));
$sql = preg_replace('/^--.*$/m', '', $sql);
$sql = preg_replace('/^\s*(CREATE DATABASE|USE)\b[^;]*;/mi', '', $sql);
$pdo = Db::connect();
foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
    $pdo->exec($stmt);
}
echo "Tables are ready.\n";
foreach (\App\Core\Migrator::run() as $m) {
    echo "Upgraded: $m\n";
}

if ((int) Db::value('SELECT COUNT(*) FROM users') === 0) {
    $user = $argv[1] ?? 'admin';
    $pw = $argv[2] ?? null;
    if ($pw === null) {
        $pw = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Ab'), '=');
        $shown = true;
    }
    if (strlen($pw) < 10) {
        exit("Password must be at least 10 characters.\n");
    }
    Db::insert('users', ['username' => $user, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => 'Super Administrator', 'role' => 'super_admin', 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    echo "Created administrator '$user'" . (isset($shown) ? " with password: $pw  (change it after signing in)" : '') . "\n";
} else {
    echo "Users already exist; no administrator created.\n";
}
