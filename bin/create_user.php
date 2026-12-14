<?php
declare(strict_types=1);
/** php bin/create_user.php <username> <password> <super_admin|admin|hr|viewer> "<Full name>" */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Db;

if (PHP_SAPI !== 'cli' || count($argv) < 5) {
    exit("Usage: php bin/create_user.php <username> <password> <super_admin|admin|hr|viewer> \"Full name\"\n");
}
Config::load();
[, $u, $p, $r, $n] = $argv;
if (!isset(Auth::ROLES[$r]) || strlen($p) < 10 || !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $u)) {
    exit("Invalid username, role, or password (min 10 chars).\n");
}
Db::insert('users', ['username' => $u, 'password_hash' => password_hash($p, PASSWORD_DEFAULT), 'full_name' => $n, 'role' => $r, 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
echo "User created.\n";
