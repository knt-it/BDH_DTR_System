<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Device\ZkException;

/** Removal of device users that are not linked to any employee (Super Admin and Admin only). */
final class DeviceUserService
{
    public const MAX_BULK = 500;

    /**
     * Delete users from the terminal, but only those with NO linked employee. The terminal is read live first, so a stale
     * list cannot cause a wrong deletion; device administrators are never deleted from here.
     * @param list<string> $deviceUserIds
     * @return array{deleted:list<string>,skipped:list<string>,failed:list<string>}
     */
    public static function deleteUnlinked(int $deviceId, array $deviceUserIds): array
    {
        $ids = array_values(array_unique(array_map('strval', array_filter($deviceUserIds, static fn($v) => (string) $v !== ''))));
        if (!$ids) {
            throw new \InvalidArgumentException('Tick at least one device user.');
        }
        if (count($ids) > self::MAX_BULK) {
            throw new \InvalidArgumentException('Select at most ' . self::MAX_BULK . ' users at a time.');
        }
        $dev = Db::one('SELECT * FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [$deviceId]);
        if (!$dev) {
            throw new \InvalidArgumentException('Device not found.');
        }
        $res = ['deleted' => [], 'skipped' => [], 'failed' => []];
        $todo = [];
        foreach ($ids as $uid) {
            $linked = Db::one('SELECT e.last_name, e.first_name FROM employee_device_map m JOIN employees e ON e.id = m.employee_id WHERE m.device_id = ? AND m.device_user_id = ? AND m.device_removed_at IS NULL', [$deviceId, $uid]);
            if ($linked) {
                $res['skipped'][] = "$uid: linked to {$linked['last_name']}, {$linked['first_name']}";
                continue;
            }
            $todo[] = $uid;
        }
        if (!$todo) {
            return $res;
        }
        $client = DeviceFactory::client($dev);
        try {
            $client->connect();
            $live = [];
            foreach ($client->getUsers() as $u) {
                $live[$u['user_id']] = $u;
            }
            foreach ($todo as $uid) {
                $u = $live[$uid] ?? null;
                if (!$u) {
                    Db::run('DELETE FROM device_users WHERE device_id = ? AND device_user_id = ?', [$deviceId, $uid]);
                    $res['skipped'][] = "$uid: no longer on the device (list refreshed)";
                    continue;
                }
                if ($u['privilege'] === 14) {
                    $res['skipped'][] = "$uid: device administrator; delete it at the terminal if you really want to";
                    continue;
                }
                try {
                    $client->deleteUser($u['uid']);
                    Db::run('DELETE FROM device_users WHERE device_id = ? AND device_user_id = ?', [$deviceId, $uid]);
                    $res['deleted'][] = $uid . ($u['name'] !== '' ? " ({$u['name']})" : '');
                    Audit::event('device.user_delete', 'device', $deviceId, "user $uid {$u['name']}");
                } catch (ZkException $e) {
                    $res['failed'][] = "$uid: " . $e->getMessage();
                }
            }
            $client->disconnect();
        } catch (ZkException $e) {
            try { $client->disconnect(); } catch (\Throwable) {}
            Db::insert('sync_errors', ['device_id' => $deviceId, 'occurred_at' => date('Y-m-d H:i:s'), 'stage' => $e->stage === 'device' ? 'delete_user' : $e->stage, 'message' => $e->getMessage()]);
            $res['failed'][] = 'Device error: ' . $e->getMessage();
        }
        return $res;
    }
}
