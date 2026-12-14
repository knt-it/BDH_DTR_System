<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Device\ZkClient;

final class DeviceFactory
{
    /** @param array<string,mixed> $device a row of the devices table */
    public static function client(array $device): ZkClient
    {
        $key = $device['comm_key_enc'] ? Crypto::decrypt((string) $device['comm_key_enc']) : null;
        return new ZkClient(
            (string) $device['ip_address'],
            (int) $device['port'],
            (string) $device['protocol'],
            (int) $device['timeout_sec'],
            (int) ($key ?? 0),
        );
    }
}
