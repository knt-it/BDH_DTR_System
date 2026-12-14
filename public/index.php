<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\Http;
use App\Web\Controller;

try {
    Config::load();
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Configuration error: ' . htmlspecialchars($e->getMessage());
    exit;
}

if (!Config::get('app.debug')) {
    ini_set('display_errors', '0');
}
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");

\App\Core\Migrator::autoUpgrade();   // one-time, silent database upgrade after installing a newer version
Auth::startSession();

$page = preg_replace('/[^a-z_]/', '', (string) ($_GET['p'] ?? 'dashboard'));
$public = ['login', 'logo', 'clock', 'clock_submit', 'clock_done', 'clock_pin'];   // the employee clock needs no application login: Device ID + PIN, office network only (Controller::clockGuard)
if (!Auth::user() && !in_array($page, $public, true)) {
    Http::redirect('login');
}

if (Auth::isEmployee() && !in_array($page, Auth::EMPLOYEE_PAGES, true)) {
    http_response_code(403);                  // an Employee account can never reach another page, whatever the page checks itself
    \App\Core\View::render('error', ['code' => 403, 'message' => 'You do not have permission to do that.'], false);
    exit;
}

try {
    if ($page === '' || !is_callable([Controller::class, $page])) {   // private helpers are not callable from here => 404
        Http::abort(404, 'Page not found.');
    }
    Controller::$page();
} catch (Throwable $e) {
    error_log('[dtr] ' . $e);
    http_response_code(500);
    \App\Core\View::render('error', ['code' => 500, 'message' => Config::get('app.debug') ? $e->getMessage() : 'Something went wrong. The error was logged.'], false);
}
