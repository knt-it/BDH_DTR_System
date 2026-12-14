<?php
declare(strict_types=1);

namespace App\Core;

/** Request helpers: CSRF, flash messages, input validation, redirects, escaping. */
final class Http
{
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function url(string $page, array $params = []): string
    {
        $q = array_merge(['p' => $page], $params);
        return 'index.php?' . http_build_query($q);
    }

    public static function redirect(string $page, array $params = []): never
    {
        header('Location: ' . self::url($page, $params));
        exit;
    }

    public static function abort(int $code, string $message): never
    {
        http_response_code($code);
        View::render('error', ['code' => $code, 'message' => $message], false);
        exit;
    }

    /** "This page does not exist" and a return to the homepage after a few seconds (used for areas the visitor may not know about). */
    public static function notFound(int $seconds = 4): never
    {
        http_response_code(404);
        header('Cache-Control: no-store');
        header('Refresh: ' . $seconds . '; url=index.php');
        View::render('error', ['code' => 404, 'message' => 'This page does not exist.', 'redirect' => $seconds], false);
        exit;
    }

    // ---- CSRF ----
    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e(self::csrfToken()) . '">';
    }

    public static function verifyCsrf(?string $token = null): void
    {
        $token ??= (string) ($_POST['_csrf'] ?? '');
        if ($token === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
            self::abort(419, 'Security token missing or expired. Go back, reload the page and try again.');
        }
    }

    /** Use at the top of every state-changing action. */
    public static function postOnly(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::abort(405, 'This action requires a POST request.');
        }
        self::verifyCsrf();
    }

    // ---- flash ----
    public static function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    public static function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    // ---- input ----
    public static function str(array $src, string $key, int $max = 255): string
    {
        $v = trim((string) ($src[$key] ?? ''));
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '';
        return mb_substr($v, 0, $max);
    }

    public static function int(array $src, string $key, int $default = 0): int
    {
        return isset($src[$key]) && filter_var($src[$key], FILTER_VALIDATE_INT) !== false ? (int) $src[$key] : $default;
    }

    public static function isDate(string $s): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s;
    }

    public static function isTime(string $s): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $s);
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
    }
}
