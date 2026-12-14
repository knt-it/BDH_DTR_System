<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Removes a registered terminal from the application.
 *
 * The terminal is NOT contacted, and nothing is deleted from the database: attendance records already downloaded
 * are retained and keep counting in the DTRs they belong to (history must not change when a terminal is retired).
 * The device simply stops being a registered terminal: it disappears from every list, cannot be synchronised,
 * tested or linked to employees, and its address becomes free to register again.
 */
final class DeviceRemoval
{
    public static function remove(int $deviceId): void
    {
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [$deviceId]);
        if (!$dev || !empty($dev['deleted_at'])) {
            throw new \InvalidArgumentException('Device not found.');
        }
        if (!empty($dev['is_virtual'])) {
            throw new \InvalidArgumentException('The built-in Web Clock cannot be removed. Switch it off with web_clock.enabled in config.php.');
        }
        Db::update('devices', [
            'deleted_at' => date('Y-m-d H:i:s'), 'deleted_ip' => $dev['ip_address'], 'ip_address' => 'removed-' . $deviceId,
            'is_active' => 0, 'last_status' => 'unknown', 'comm_key_enc' => null,
        ], 'id = ?', [$deviceId]);
        Audit::event('device.remove', 'device', $deviceId, "{$dev['name']} ({$dev['deleted_ip']}) removed" . ' - ' . (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$deviceId]) . ' stored records kept');
    }
}
