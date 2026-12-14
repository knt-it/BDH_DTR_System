<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Device\ZkException;

/**
 * Downloads users + attendance logs from a device and stores them.
 * Duplicate prevention: attendance_logs has UNIQUE(device_id, device_user_id, punch_time) and rows are
 * inserted with INSERT IGNORE, so re-running a sync (or overlapping downloads) never creates duplicates,
 * while two different punches by the same person at different seconds are both kept.
 * Records already stored are never modified or deleted, even if the device has since wiped them.
 */
final class SyncService
{
    /** @return array{ok:bool,run_id:int,message:string,found:int,new:int,duplicate:int,users:int} */
    public static function syncDevice(int $deviceId, string $trigger = 'manual', ?int $userId = null): array
    {
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [$deviceId]);
        if (!$dev || !empty($dev['deleted_at'])) {
            throw new \InvalidArgumentException('Device not found (it may have been removed).');
        }
        if (!empty($dev['is_virtual'])) {
            throw new \InvalidArgumentException('The Web Clock is built in; it has no terminal to synchronise.');
        }
        $now = date('Y-m-d H:i:s');
        $runId = Db::insert('sync_runs', ['device_id' => $deviceId, 'trigger_type' => $trigger, 'triggered_by' => $userId, 'started_at' => $now, 'status' => 'running']);

        $client = DeviceFactory::client($dev);
        $stage = 'connect';
        try {
            $client->connect();
            $info = $client->getInfo();
            Db::update('devices', [
                'serial_number' => $info['serial'] ?? $dev['serial_number'],
                'firmware_version' => $info['firmware'] ?? $dev['firmware_version'],
                'last_status' => 'online', 'last_error' => null, 'last_connect_at' => $now,
            ], 'id = ?', [$deviceId]);

            // Freeze the terminal while reading so a punch cannot arrive mid-transfer (best effort).
            try { $client->disableDevice(); } catch (\Throwable) {}

            try {
                $stage = 'read_users';
                $users = $client->getUsers();
                self::storeUsers($deviceId, $users, $now);

                $stage = 'read_logs';
                $logs = $client->getAttendance();
            } finally {
                try { $client->enableDevice(); } catch (\Throwable) {}
            }

            $stage = 'store';
            [$new, $dup] = self::storeLogs($deviceId, $logs, $now, $runId);

            $msg = sprintf('%d record(s) on device, %d new, %d already stored.', count($logs), $new, $dup);
            Db::update('sync_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'success', 'users_found' => count($users), 'records_found' => count($logs), 'records_new' => $new, 'records_duplicate' => $dup, 'message' => $msg], 'id = ?', [$runId]);
            Db::update('devices', ['last_sync_at' => date('Y-m-d H:i:s'), 'last_record_count' => count($logs)], 'id = ?', [$deviceId]);
            $client->disconnect();
            return ['ok' => true, 'run_id' => $runId, 'message' => $msg, 'found' => count($logs), 'new' => $new, 'duplicate' => $dup, 'users' => count($users)];
        } catch (\Throwable $e) {
            $stage = $e instanceof ZkException ? $e->stage : $stage;
            $msg = $e->getMessage();
            try { $client->disconnect(); } catch (\Throwable) {}
            Db::update('sync_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'failed', 'message' => mb_substr($msg, 0, 500)], 'id = ?', [$runId]);
            Db::insert('sync_errors', ['sync_run_id' => $runId, 'device_id' => $deviceId, 'occurred_at' => date('Y-m-d H:i:s'), 'stage' => $stage, 'message' => $msg]);
            Db::update('devices', ['last_status' => in_array($stage, ['connect', 'auth'], true) ? 'offline' : 'error', 'last_error' => mb_substr($msg, 0, 500)], 'id = ?', [$deviceId]);
            return ['ok' => false, 'run_id' => $runId, 'message' => $msg, 'found' => 0, 'new' => 0, 'duplicate' => 0, 'users' => 0];
        }
    }

    /** Sync every active device; one failing device never blocks the other. */
    public static function syncAll(string $trigger = 'manual', ?int $userId = null): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name FROM devices WHERE is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL ORDER BY id') as $d) {
            $out[$d['name']] = self::syncDevice((int) $d['id'], $trigger, $userId);
        }
        return $out;
    }

    /** Connectivity test only (no data stored besides status). */
    public static function testConnection(int $deviceId): array
    {
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [$deviceId]);
        if (!$dev || !empty($dev['deleted_at'])) {
            throw new \InvalidArgumentException('Device not found (it may have been removed).');
        }
        if (!empty($dev['is_virtual'])) {
            throw new \InvalidArgumentException('The Web Clock is built in; there is no terminal to test.');
        }
        $client = DeviceFactory::client($dev);
        try {
            $client->connect();
            $info = $client->getInfo();
            $sizes = $client->getSizes();
            $client->disconnect();
            Db::update('devices', ['last_status' => 'online', 'last_error' => null, 'last_connect_at' => date('Y-m-d H:i:s'), 'serial_number' => $info['serial'] ?? $dev['serial_number'], 'firmware_version' => $info['firmware'] ?? $dev['firmware_version']], 'id = ?', [$deviceId]);
            return ['ok' => true, 'info' => $info, 'sizes' => $sizes, 'message' => 'Connected.'];
        } catch (\Throwable $e) {
            Db::update('devices', ['last_status' => 'offline', 'last_error' => mb_substr($e->getMessage(), 0, 500)], 'id = ?', [$deviceId]);
            Db::insert('sync_errors', ['device_id' => $deviceId, 'occurred_at' => date('Y-m-d H:i:s'), 'stage' => $e instanceof ZkException ? $e->stage : 'connect', 'message' => $e->getMessage()]);
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** @return array{0:int,1:int} [new, duplicates] */
    public static function storeLogs(int $deviceId, array $logs, string $now, ?int $runId = null): array
    {
        $rows = [];
        foreach ($logs as $l) {
            $rows[] = [$deviceId, (string) $l['user_id'], $l['uid'] ?? null, $l['time'], $l['state'] ?? null, $l['verify'] ?? null, $now, $runId];
        }
        $new = Db::insertIgnoreBatch('attendance_logs', ['device_id', 'device_user_id', 'device_uid', 'punch_time', 'punch_state', 'verify_mode', 'downloaded_at', 'sync_run_id'], $rows);
        return [$new, count($rows) - $new];
    }

    public static function storeUsers(int $deviceId, array $users, string $now): void
    {
        Db::transaction(function () use ($deviceId, $users, $now) {
            Db::run('DELETE FROM device_users WHERE device_id = ?', [$deviceId]); // cache of the device's CURRENT user list
            foreach ($users as $u) {
                Db::run(
                    Db::isSqlite()
                        ? 'INSERT OR REPLACE INTO device_users (device_id, device_uid, device_user_id, name, privilege, card_no, fetched_at) VALUES (?,?,?,?,?,?,?)'
                        : 'REPLACE INTO device_users (device_id, device_uid, device_user_id, name, privilege, card_no, fetched_at) VALUES (?,?,?,?,?,?,?)',
                    [$deviceId, $u['uid'], $u['user_id'], $u['name'], $u['privilege'], $u['card'] ? (string) $u['card'] : null, $now]
                );
            }
        });
    }
}
