<?php
declare(strict_types=1);

namespace App\Core;

/** Authenticated encryption (libsodium secretbox) for secrets stored in the DB, e.g. device Comm Keys. */
final class Crypto
{
    private static function key(): string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new \RuntimeException('The PHP "sodium" extension is not enabled. Open php.ini, remove the ";" in front of extension=sodium, then restart Apache.');
        }
        $secret = (string) Config::get('app.secret', '');
        if (strlen($secret) < 16 || str_starts_with($secret, 'CHANGE-ME')) {
            throw new \RuntimeException('app.secret in config/config.php must be set to a long random string.');
        }
        return hash('sha256', 'dtr-device-secrets|' . $secret, true);
    }

    public static function encrypt(string $plain): string
    {
        $k = self::key();   // fails early with a readable message
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $k));
    }

    public static function decrypt(?string $blob): ?string
    {
        if ($blob === null || $blob === '') {
            return null;
        }
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        return $plain === false ? null : $plain;
    }
}
