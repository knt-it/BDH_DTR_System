<?php
declare(strict_types=1);

// Minimal PSR-4 autoloader (App\ => src/) so the project runs without Composer.
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

define('APP_ROOT', dirname(__DIR__));

// View helpers
function e(mixed $v): string
{
    return \App\Core\Http::e($v);
}
/** Round initials badge (colour class chosen from the name, so it is stable and CSP-safe). */
function avatar(string $name, string $extra = ''): string
{
    $ini = '';
    foreach (preg_split('/[\s,]+/', trim($name)) ?: [] as $w) {
        if ($w !== '' && mb_strlen($ini) < 2) {
            $ini .= mb_strtoupper(mb_substr($w, 0, 1));
        }
    }
    return '<span class="av av' . (crc32($name) % 6) . ($extra !== '' ? ' ' . e($extra) : '') . '" aria-hidden="true">' . e($ini !== '' ? $ini : '?') . '</span>';
}
function u(string $page, array $params = []): string
{
    return \App\Core\Http::e(\App\Core\Http::url($page, $params));
}
function csrf(): string
{
    return \App\Core\Http::csrfField();
}
function can(string $perm): bool
{
    return \App\Core\Auth::can($perm);
}
function fmt_time(?string $t): string
{
    if ($t === null || $t === '') {
        return '';
    }
    $d = \DateTimeImmutable::createFromFormat('H:i:s', strlen($t) === 5 ? $t . ':00' : $t);
    return $d ? $d->format((string) \App\Core\Config::get('dtr.time_format', 'g:i A')) : $t;
}
