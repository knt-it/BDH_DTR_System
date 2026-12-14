<?php
declare(strict_types=1);

namespace App\Device;

/** Raised for any device communication problem. $stage says where it failed (connect|auth|read_users|read_logs|...). */
final class ZkException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $stage = 'device', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
