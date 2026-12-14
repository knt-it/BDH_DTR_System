<?php
declare(strict_types=1);

namespace App\Core;

final class Config
{
    private static array $data = [];

    public static function load(?string $file = null): void
    {
        $file ??= (getenv('DTR_CONFIG') ?: APP_ROOT . '/config/config.php');
        if (!is_file($file)) {
            throw new \RuntimeException('Configuration file not found. Copy config/config.sample.php to config/config.php.');
        }
        self::$data = require $file;
        date_default_timezone_set((string) self::get('app.timezone', 'Asia/Manila'));
    }

    public static function set(array $data): void
    {
        self::$data = $data;
        date_default_timezone_set((string) self::get('app.timezone', 'Asia/Manila'));
    }

    /** Dot-notation lookup: Config::get('dtr.am_start', '08:00') */
    public static function get(string $key, mixed $default = null): mixed
    {
        $cur = self::$data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }
}
