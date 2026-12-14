<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Device\ZkException;

final class EmployeeService
{
    public const STATUSES = ['permanent', 'temporary', 'casual', 'contractual', 'job order', 'coterminous', 'consultant'];

    /** @return array<string,string> validated + normalised fields; throws InvalidArgumentException */
    public static function validate(array $in, ?int $ignoreId = null): array
    {
        $f = [
            'employee_device_id' => trim((string) ($in['employee_device_id'] ?? '')),
            'employee_code' => trim((string) ($in['employee_code'] ?? '')) ?: null,   // optional internal ID, independent of the terminal
            'last_name'   => trim((string) ($in['last_name'] ?? '')),
            'first_name'  => trim((string) ($in['first_name'] ?? '')),
            'middle_name' => trim((string) ($in['middle_name'] ?? '')) ?: null,
            'suffix'      => trim((string) ($in['suffix'] ?? '')) ?: null,
            'position'    => trim((string) ($in['position'] ?? '')) ?: null,
            'department'  => trim((string) ($in['department'] ?? '')) ?: null,
            'employment_status' => strtolower(trim((string) ($in['employment_status'] ?? 'permanent'))),
            'date_hired'  => trim((string) ($in['date_hired'] ?? '')) ?: null,
            'email'       => trim((string) ($in['email'] ?? '')) ?: null,
            'notes'       => trim((string) ($in['notes'] ?? '')) ?: null,
        ];
        $current = $ignoreId ? (string) Db::value('SELECT employee_device_id FROM employees WHERE id = ?', [$ignoreId]) : '';
        if ($f['employee_device_id'] === '') {
            throw new \InvalidArgumentException('Employee Device ID is required: the User ID the person has (or will have) on the ZKTeco terminal.');
        }
        // ZKTeco terminals only accept numeric user IDs of up to 9 digits. Older records that predate this rule may keep their value.
        if (!preg_match('/^\d{1,9}$/', $f['employee_device_id']) && $f['employee_device_id'] !== $current) {
            throw new \InvalidArgumentException('Employee Device ID must be the numeric User ID used on the ZKTeco terminal (digits only, up to 9).');
        }
        if ($f['employee_code'] !== null && !preg_match('/^[A-Za-z0-9._\/ -]{1,30}$/', $f['employee_code'])) {
            throw new \InvalidArgumentException('Employee ID may contain letters, digits, space and . _ - / only (max 30).');
        }
        if ($f['last_name'] === '' || $f['first_name'] === '') {
            throw new \InvalidArgumentException('Last name and first name are required.');
        }
        foreach (['last_name' => 80, 'first_name' => 80, 'middle_name' => 80, 'suffix' => 10, 'position' => 120, 'department' => 120, 'email' => 120] as $k => $max) {
            if ($f[$k] !== null && mb_strlen($f[$k]) > $max) {
                throw new \InvalidArgumentException("$k is too long (max $max).");
            }
        }
        if ($f['email'] !== null && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Email address is not valid.');
        }
        if ($f['date_hired'] !== null && !\App\Core\Http::isDate($f['date_hired'])) {
            throw new \InvalidArgumentException('Date hired is not a valid date.');
        }
        if (!in_array($f['employment_status'], self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown employment status.');
        }
        $dup = Db::value('SELECT id FROM employees WHERE employee_device_id = ?' . ($ignoreId ? ' AND id <> ?' : ''), $ignoreId ? [$f['employee_device_id'], $ignoreId] : [$f['employee_device_id']]);
        if ($dup) {
            throw new \InvalidArgumentException('That Employee Device ID is already used by another employee.');
        }
        if ($f['employee_code'] !== null && Db::value('SELECT id FROM employees WHERE employee_code = ?' . ($ignoreId ? ' AND id <> ?' : ''), $ignoreId ? [$f['employee_code'], $ignoreId] : [$f['employee_code']])) {
            throw new \InvalidArgumentException('That Employee ID is already used by another employee.');
        }
        return $f;
    }

    public static function create(array $in): int
    {
        $f = self::validate($in);
        $now = date('Y-m-d H:i:s');
        return Db::insert('employees', $f + ['is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    public static function update(int $id, array $in): void
    {
        $f = self::validate($in, $id);
        Db::update('employees', $f + ['updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    /** Web-application deactivation only. Does NOT touch any biometric device. History is preserved. */
    public static function setActive(int $id, bool $active): void
    {
        Db::update('employees', ['is_active' => $active ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    public static function displayName(array $e, bool $lastFirst = true): string
    {
        $mid = $e['middle_name'] ? ' ' . $e['middle_name'] : '';
        $suf = $e['suffix'] ? ' ' . $e['suffix'] : '';
        return $lastFirst
            ? trim($e['last_name'] . $suf . ', ' . $e['first_name'] . $mid)
            : trim($e['first_name'] . $mid . ' ' . $e['last_name'] . $suf);
    }

    // ------------------------------------------------------------------ device operations

    /**
     * Associate an employee with a device user ID. If $push is true the user is also created/updated ON the device.
     * Fingerprints cannot be captured remotely: after pushing, the person must enrol their finger at the terminal.
     */
    public static function linkToDevice(int $employeeId, int $deviceId, string $deviceUserId, bool $push): string
    {
        if (!preg_match('/^\d{1,9}$/', $deviceUserId)) {
            throw new \InvalidArgumentException('Device user ID must be numeric (1 to 9 digits).');
        }
        $emp = Db::one('SELECT * FROM employees WHERE id = ?', [$employeeId]);
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [$deviceId]);
        if (!$emp || !$dev || !empty($dev['deleted_at'])) {
            throw new \InvalidArgumentException('Employee or device not found (the device may have been removed).');
        }
        if (!empty($dev['is_virtual'])) {
            throw new \InvalidArgumentException('The Web Clock is managed automatically; use the "Web clock-in" section instead.');
        }
        $clash = Db::one('SELECT employee_id FROM employee_device_map WHERE device_id = ? AND device_user_id = ? AND employee_id <> ?', [$deviceId, $deviceUserId, $employeeId]);
        if ($clash) {
            throw new \InvalidArgumentException("Device user ID {$deviceUserId} on {$dev['name']} already belongs to another employee.");
        }
        $uid = null;
        $message = 'Linked.';
        if ($push) {
            $client = DeviceFactory::client($dev);
            try {
                $client->connect();
                $existing = $client->getUsers();
                $uid = null;
                $maxUid = 0;
                foreach ($existing as $u) {
                    $maxUid = max($maxUid, $u['uid']);
                    if ($u['user_id'] === $deviceUserId) {
                        $uid = $u['uid'];
                    }
                }
                $isNew = $uid === null;
                $uid ??= $maxUid + 1;
                // An update must change ONLY the name. Privilege (administrator / enroller), device password, card and
                // group are read from the terminal and written back exactly as they are; sending defaults here is what
                // used to strip administrator rights.
                $keep = null;
                foreach ($existing as $u) {
                    if ($u['uid'] === $uid) {
                        $keep = $u;
                    }
                }
                if ($keep) {
                    $client->setUser($uid, $deviceUserId, self::displayName($emp, false), $keep['privilege'], $keep['password'], $keep['card'], $keep['group'], $keep['tz']);
                    // verify: re-read and make sure nothing but the name changed
                    foreach ($client->getUsers() as $after) {
                        if ($after['uid'] === $uid && ($after['privilege'] !== $keep['privilege'] || $after['card'] !== $keep['card'])) {
                            $client->setUser($uid, $deviceUserId, $keep['name'], $keep['privilege'], $keep['password'], $keep['card'], $keep['group'], $keep['tz']);   // roll back
                            throw new ZkException('The terminal did not keep the existing access level, so the change was undone on the device.', 'push_user');
                        }
                    }
                } else {
                    $client->setUser($uid, $deviceUserId, self::displayName($emp, false));   // brand-new user: normal user, no password
                }
                $client->disconnect();
            } catch (ZkException $e) {
                try { $client->disconnect(); } catch (\Throwable) {}
                Db::insert('sync_errors', ['device_id' => $deviceId, 'occurred_at' => date('Y-m-d H:i:s'), 'stage' => $e->stage === 'device' ? 'push_user' : $e->stage, 'message' => $e->getMessage()]);
                throw new \RuntimeException('Device error: ' . $e->getMessage());
            }
            $message = $isNew
                ? 'User created on the device. Now ask the employee to enrol their fingerprint at the terminal (Menu > User Mgt > select the user > Enroll FP).'
                : 'Existing device user updated.';
        }
        $now = date('Y-m-d H:i:s');
        $row = Db::one('SELECT id FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$employeeId, $deviceId]);
        $data = ['device_user_id' => $deviceUserId, 'device_uid' => $uid, 'device_removed_at' => null] + ($push ? ['pushed_at' => $now] : []);
        if ($row) {
            Db::update('employee_device_map', $data, 'id = ?', [$row['id']]);
        } else {
            Db::insert('employee_device_map', $data + ['employee_id' => $employeeId, 'device_id' => $deviceId, 'created_at' => $now]);
        }
        return $message;
    }

    /** Push updated name to the device for an already linked employee. */
    /**
     * Link / enroll or push names for many employees on ONE device with a single connection.
     *  mode 'link': each employee gets the device user ID they already have on that device, else the digits of their
     *               Employee Device ID; with $push the user is also created / updated (name only) on the terminal.
     *  mode 'push': only employees already linked to that device; their name is sent.
     * Existing device users keep their access level, password, card and group (verified at the end; rolled back if not kept).
     * Problems are per employee and never stop the others.
     * @param list<int> $employeeIds
     * @return array{done:int,created:int,updated:int,skipped:list<string>,failed:list<string>,device:string}
     */
    public static function bulkDevice(array $employeeIds, int $deviceId, string $mode, bool $push): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$employeeIds) {
            throw new \InvalidArgumentException('Tick at least one employee.');
        }
        if (count($employeeIds) > 500) {
            throw new \InvalidArgumentException('Select at most 500 employees at a time.');
        }
        $dev = Db::one('SELECT * FROM devices WHERE id = ? AND is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL', [$deviceId]);
        if (!$dev) {
            throw new \InvalidArgumentException('That device is not available.');
        }
        $push = $mode === 'push' ? true : $push;
        $res = ['done' => 0, 'created' => 0, 'updated' => 0, 'skipped' => [], 'failed' => [], 'device' => (string) $dev['name']];
        $in = implode(',', array_fill(0, count($employeeIds), '?'));
        $emps = Db::all("SELECT * FROM employees WHERE id IN ($in) ORDER BY last_name, first_name", $employeeIds);
        $maps = [];
        foreach (Db::all('SELECT * FROM employee_device_map WHERE device_id = ? AND device_removed_at IS NULL', [$deviceId]) as $m) {
            $maps[(int) $m['employee_id']] = $m;
        }
        $owner = [];
        foreach ($maps as $eid => $m) {
            $owner[(string) $m['device_user_id']] = $eid;
        }
        // 1. decide the device user ID for each employee
        $plan = [];
        foreach ($emps as $e) {
            $name = self::displayName($e);
            if (!$e['is_active']) {
                $res['skipped'][] = "$name: inactive employee";
                continue;
            }
            if ($mode === 'push') {
                if (!isset($maps[(int) $e['id']])) {
                    $res['skipped'][] = "$name: not linked to this device";
                    continue;
                }
                $uid = (string) $maps[(int) $e['id']]['device_user_id'];
            } else {
                $uid = isset($maps[(int) $e['id']]) ? (string) $maps[(int) $e['id']]['device_user_id'] : (string) preg_replace('/\D/', '', (string) $e['employee_device_id']);
                if (!preg_match('/^\d{1,9}$/', $uid) || $uid !== (string) ($maps[(int) $e['id']]['device_user_id'] ?? $e['employee_device_id'])) {
                    $res['skipped'][] = "$name: the Employee Device ID \"{$e['employee_device_id']}\" is not a 1-9 digit number; link this person individually";
                    continue;
                }
                if (isset($owner[$uid]) && $owner[$uid] !== (int) $e['id']) {
                    $res['skipped'][] = "$name: device user ID $uid already belongs to another employee on this device";
                    continue;
                }
                $owner[$uid] = (int) $e['id'];
            }
            $plan[] = ['e' => $e, 'uid' => $uid, 'name' => $name];
        }
        $now = date('Y-m-d H:i:s');
        $save = static function (array $e, string $uid, ?int $slot, bool $pushed) use ($deviceId, $now): void {
            $row = Db::one('SELECT id FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [(int) $e['id'], $deviceId]);
            $data = ['device_user_id' => $uid, 'device_removed_at' => null] + ($slot !== null ? ['device_uid' => $slot] : []) + ($pushed ? ['pushed_at' => $now] : []);
            if ($row) {
                Db::update('employee_device_map', $data, 'id = ?', [$row['id']]);
            } else {
                Db::insert('employee_device_map', $data + ['employee_id' => (int) $e['id'], 'device_id' => $deviceId, 'device_uid' => $slot, 'created_at' => $now]);
            }
        };
        if (!$push) {                                           // link only: database only, no connection
            foreach ($plan as $p) {
                $save($p['e'], $p['uid'], null, false);
                $res['done']++;
            }
            return $res;
        }
        if (!$plan) {
            return $res;
        }
        // 2. one connection: read users once, write each name, verify, remember
        $client = DeviceFactory::client($dev);
        try {
            $client->connect();
            $existing = $client->getUsers();
            $byUserId = [];
            $maxUid = 0;
            foreach ($existing as $u) {
                $maxUid = max($maxUid, $u['uid']);
                $byUserId[$u['user_id']] = $u;
            }
            $touched = [];
            foreach ($plan as $p) {
                try {
                    $keep = $byUserId[$p['uid']] ?? null;
                    if ($keep) {
                        $client->setUser($keep['uid'], $p['uid'], self::displayName($p['e'], false), $keep['privilege'], $keep['password'], $keep['card'], $keep['group'], $keep['tz']);
                        $touched[$p['uid']] = ['keep' => $keep, 'p' => $p];
                        $save($p['e'], $p['uid'], $keep['uid'], true);
                        $res['updated']++;
                    } else {
                        $slot = ++$maxUid;
                        $client->setUser($slot, $p['uid'], self::displayName($p['e'], false));
                        $save($p['e'], $p['uid'], $slot, true);
                        $res['created']++;
                    }
                    $res['done']++;
                } catch (ZkException $e) {
                    $res['failed'][] = $p['name'] . ': ' . $e->getMessage();
                    if (in_array($e->stage, ['connect', 'timeout', 'network', 'device'], true) || str_contains(strtolower($e->getMessage()), 'timed out')) {
                        $res['failed'][] = 'Stopped: the device stopped responding. The employees above were saved before that; run it again for the rest.';
                        break;
                    }
                }
            }
            // verify: nothing but the name may have changed for users that already existed
            if ($touched) {
                $after = [];
                foreach ($client->getUsers() as $u) {
                    $after[$u['user_id']] = $u;
                }
                foreach ($touched as $uid => $t) {
                    $a = $after[$uid] ?? null;
                    if ($a && ($a['privilege'] !== $t['keep']['privilege'] || $a['card'] !== $t['keep']['card'])) {
                        $k = $t['keep'];
                        $client->setUser($k['uid'], $uid, $k['name'], $k['privilege'], $k['password'], $k['card'], $k['group'], $k['tz']);
                        $res['failed'][] = $t['p']['name'] . ': the terminal did not keep the existing access level, so the change was undone on the device';
                        $res['updated']--;
                        $res['done']--;
                    }
                }
            }
            $client->disconnect();
        } catch (ZkException $e) {
            try { $client->disconnect(); } catch (\Throwable) {}
            Db::insert('sync_errors', ['device_id' => $deviceId, 'occurred_at' => $now, 'stage' => $e->stage === 'device' ? 'push_user' : $e->stage, 'message' => $e->getMessage()]);
            $res['failed'][] = 'Device error: ' . $e->getMessage();
        }
        return $res;
    }

    public static function pushUpdate(int $employeeId, int $deviceId): void
    {
        $map = Db::one('SELECT * FROM employee_device_map WHERE employee_id = ? AND device_id = ? AND device_removed_at IS NULL', [$employeeId, $deviceId]);
        if (!$map) {
            throw new \InvalidArgumentException('This employee is not linked to that device.');
        }
        self::linkToDevice($employeeId, $deviceId, $map['device_user_id'], true);
    }

    /**
     * Remove the user from the DEVICE only. The mapping row is kept (flagged) so already-downloaded punches still
     * belong to the employee, and the employee stays active in the web application.
     */
    public static function removeFromDevice(int $employeeId, int $deviceId): void
    {
        $map = Db::one('SELECT * FROM employee_device_map WHERE employee_id = ? AND device_id = ? AND device_removed_at IS NULL', [$employeeId, $deviceId]);
        $dev = Db::one('SELECT * FROM devices WHERE id = ?', [$deviceId]);
        if (!$map || !$dev || !empty($dev['deleted_at'])) {
            throw new \InvalidArgumentException('This employee is not linked to that device.');
        }
        $client = DeviceFactory::client($dev);
        try {
            $client->connect();
            $uid = null;
            foreach ($client->getUsers() as $u) {
                if ($u['user_id'] === $map['device_user_id']) {
                    $uid = $u['uid'];
                }
            }
            if ($uid !== null) {
                // Safety net: make sure their punches are stored before the device forgets the user.
                $client->deleteUser($uid);
            }
            $client->disconnect();
        } catch (ZkException $e) {
            try { $client->disconnect(); } catch (\Throwable) {}
            Db::insert('sync_errors', ['device_id' => $deviceId, 'occurred_at' => date('Y-m-d H:i:s'), 'stage' => $e->stage === 'device' ? 'delete_user' : $e->stage, 'message' => $e->getMessage()]);
            throw new \RuntimeException('Device error: ' . $e->getMessage());
        }
        Db::update('employee_device_map', ['device_removed_at' => date('Y-m-d H:i:s')], 'id = ?', [$map['id']]);
    }

    /** Create employees from users found on a device (cached list) and link them. Returns number created. */
    public static function importDeviceUsers(int $deviceId, array $deviceUserIds): int
    {
        $n = 0;
        foreach ($deviceUserIds as $duid) {
            $du = Db::one('SELECT * FROM device_users WHERE device_id = ? AND device_user_id = ?', [$deviceId, (string) $duid]);
            if (!$du || Db::value('SELECT id FROM employee_device_map WHERE device_id = ? AND device_user_id = ?', [$deviceId, $du['device_user_id']])) {
                continue;
            }
            [$last, $first] = self::splitName((string) $du['name'], $du['device_user_id']);
            $no = $du['device_user_id'];
            while (Db::value('SELECT id FROM employees WHERE employee_device_id = ?', [$no])) {
                $no .= 'x';
            }
            $id = self::create(['employee_device_id' => $no, 'last_name' => $last, 'first_name' => $first]);
            Db::insert('employee_device_map', ['employee_id' => $id, 'device_id' => $deviceId, 'device_uid' => $du['device_uid'], 'device_user_id' => $du['device_user_id'], 'created_at' => date('Y-m-d H:i:s')]);
            $n++;
        }
        return $n;
    }

    /** @return array{0:string,1:string} [last, first] */
    public static function splitName(string $name, string $fallback): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['User ' . $fallback, '-'];
        }
        if (str_contains($name, ',')) {
            [$l, $f] = array_map('trim', explode(',', $name, 2));
            return [$l ?: $name, $f ?: '-'];
        }
        $parts = preg_split('/\s+/', $name);
        if (count($parts) === 1) {
            return [$parts[0], '-'];
        }
        $last = array_pop($parts);
        return [$last, implode(' ', $parts)];
    }
}
