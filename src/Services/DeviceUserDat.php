<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Bulk import of device users from a user .dat file exported from a ZK Bio terminal.
 *
 * ONLY four things are read: the registered name, the device user ID, the device role (privilege) and the slot
 * (the terminal's internal user index, when the file carries it). Passwords, card numbers, fingerprint / face templates
 * and any other field are never read, kept or stored: text lines other than the user lines are ignored, and in the binary
 * layout the password / card / group bytes are simply skipped.
 *
 * Supported layouts: (1) text, one "USER PIN=1<TAB>Name=Jo<TAB>Pri=0 ..." line per user (the layout written by the newer
 * firmware); (2) the classic binary user.dat of 72-byte records; (3) tab/comma separated text with a header row naming
 * the columns (ID or PIN, Name, Privilege or Role, UID or Slot).
 */
final class DeviceUserDat
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_USERS = 20000;
    private const ROLES = [0 => 'User', 2 => 'Enroller', 6 => 'Manager', 10 => 'User defined', 14 => 'Super administrator'];

    public static function roleLabel(?int $r): string
    {
        return $r === null ? '-' : (self::ROLES[$r] ?? 'Role ' . $r);
    }

    /**
     * @return array{format:string,users:list<array{line:int,name:string,user_id:string,role:?int,slot:?int}>}
     * @throws \InvalidArgumentException when this is not a supported user file
     */
    public static function parse(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The file is empty or too large to be a device user file.');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (str_contains(substr($raw, 0, 400), "\0")) {                 // text exports never contain NUL bytes, the binary user.dat always does
            if (strlen($raw) % 72 !== 0) {
                throw new \InvalidArgumentException('Unsupported binary layout: only the ZK user.dat with 72-byte records is supported.');
            }
            return ['format' => 'binary 72-byte records', 'users' => self::parseBinary($raw)];
        }
        $users = self::parseText($raw, $fmt);
        if (!$users) {
            throw new \InvalidArgumentException('This does not look like a ZK Bio user .dat file (no user records were found). Use the user export (user.dat), not the attendance export (attlog.dat).');
        }
        return ['format' => $fmt, 'users' => $users];
    }

    private static function parseBinary(string $raw): array
    {
        $users = [];
        $n = intdiv(strlen($raw), 72);
        if ($n > self::MAX_USERS) {
            throw new \InvalidArgumentException('Too many records for one import.');
        }
        for ($i = 0; $i < $n; $i++) {
            $rec = substr($raw, $i * 72, 72);
            $uid = (int) unpack('v', substr($rec, 0, 2))[1];
            $role = ord($rec[2]);
            $name = self::text(explode("\0", substr($rec, 11, 24))[0]);
            $uidStr = self::text(explode("\0", substr($rec, 48, 24))[0]);
            if ($uid === 0 && $name === '' && $uidStr === '' && $role === 0) {
                continue;                                    // an unused slot
            }
            $users[] = ['line' => $i + 1, 'name' => $name, 'user_id' => $uidStr, 'role' => $role, 'slot' => $uid];
        }
        return $users;
    }

    private static function parseText(string $raw, ?string &$fmt): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $users = [];
        $fmt = 'text';
        $cols = null;
        foreach ($lines as $i => $line) {
            $line = rtrim($line, "\0");
            if (trim($line) === '') {
                continue;
            }
            if (preg_match('/^\s*(USER\s+)?PIN=/i', $line)) {          // key=value layout; every other record type (FP, FACE, ...) is ignored
                $fmt = 'text, key=value';
                $kv = [];
                foreach (preg_split('/\t+|\s{2,}/', trim($line)) ?: [] as $part) {
                    if (preg_match('/^(?:USER\s+)?([A-Za-z]+)=(.*)$/', trim($part), $m)) {
                        $kv[strtolower($m[1])] = $m[2];
                    }
                }
                $users[] = ['line' => $i + 1, 'name' => self::text($kv['name'] ?? ''), 'user_id' => trim($kv['pin'] ?? ''),
                    'role' => isset($kv['pri']) && preg_match('/^\d+$/', trim($kv['pri'])) ? (int) $kv['pri'] : null,
                    'slot' => isset($kv['uid']) && preg_match('/^\d+$/', trim($kv['uid'])) ? (int) $kv['uid'] : null];
                continue;
            }
            if (preg_match('/^\s*(FP|FINGERTMP|FACE|BIODATA|BIOPHOTO|USERPIC|OPLOG|ATTLOG|ATTPHOTO)\b/i', $line)) {
                continue;
            }
            $cells = str_contains($line, "\t") ? explode("\t", $line) : (str_contains($line, ',') ? str_getcsv($line) : []);
            if (!$cells) {
                continue;
            }
            $cells = array_map(static fn($c) => trim((string) $c, " \"'"), $cells);
            if ($cols === null) {                                       // header row
                $map = [];
                foreach ($cells as $idx => $h) {
                    $h = strtolower(preg_replace('/[^a-z]/i', '', $h) ?? '');
                    $k = match (true) {
                        in_array($h, ['id', 'pin', 'userid', 'deviceuserid', 'enrollnumber', 'badge', 'badgenumber'], true) => 'user_id',
                        in_array($h, ['name', 'username', 'fullname'], true) => 'name',
                        in_array($h, ['privilege', 'role', 'pri', 'deviceuserrole'], true) => 'role',
                        in_array($h, ['uid', 'slot', 'index', 'userindex'], true) => 'slot',
                        default => null,
                    };
                    if ($k && !isset($map[$k])) {
                        $map[$k] = $idx;
                    }
                }
                if (!isset($map['user_id'], $map['name'])) {
                    throw new \InvalidArgumentException('Unsupported layout: the first row must name the columns (ID or PIN, Name, Privilege, UID/Slot), or the file must be a ZK user.dat.');
                }
                $cols = $map;
                $fmt = 'text with a header row';
                continue;
            }
            $num = static fn(string $k): ?int => isset($cols[$k]) && isset($cells[$cols[$k]]) && preg_match('/^\d+$/', $cells[$cols[$k]]) ? (int) $cells[$cols[$k]] : null;
            $users[] = ['line' => $i + 1, 'name' => self::text($cells[$cols['name']] ?? ''), 'user_id' => $cells[$cols['user_id']] ?? '', 'role' => $num('role'), 'slot' => $num('slot')];
        }
        if (count($users) > self::MAX_USERS) {
            throw new \InvalidArgumentException('Too many records for one import.');
        }
        return $users;
    }

    private static function text(string $s): string
    {
        $s = trim($s);
        if ($s !== '' && !mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        }
        return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '');
    }

    /**
     * Validate every record against the file itself and against the existing employees.
     * @return array{format:string,rows:list<array>,total:int,new:int,duplicate:int,invalid:int}
     *   row: line, name, user_id, role, role_label, slot, last, first, status (new|duplicate|invalid), reason
     */
    public static function analyze(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \InvalidArgumentException('The uploaded file could not be read.');
        }
        $p = self::parse($raw);
        $existing = array_flip(array_map('strval', array_column(Db::all('SELECT employee_device_id FROM employees'), 'employee_device_id')));
        $seen = [];
        $c = ['new' => 0, 'duplicate' => 0, 'invalid' => 0];
        $rows = [];
        foreach ($p['users'] as $u) {
            [$last, $first] = $u['name'] === '' ? ['', ''] : EmployeeService::splitName($u['name'], $u['user_id']);
            $row = $u + ['role_label' => self::roleLabel($u['role']), 'last' => $last, 'first' => $first, 'status' => 'new', 'reason' => ''];
            if ($u['name'] === '' && $u['user_id'] === '') {
                $row['status'] = 'invalid';
                $row['reason'] = 'Name and Device User ID are both missing';
            } elseif ($u['name'] === '') {
                $row['status'] = 'invalid';
                $row['reason'] = 'Name is missing';
            } elseif ($u['user_id'] === '') {
                $row['status'] = 'invalid';
                $row['reason'] = 'Device User ID is missing';
            } elseif (!preg_match('/^\d{1,9}$/', $u['user_id'])) {
                $row['status'] = 'invalid';
                $row['reason'] = 'Device User ID must be a number of 1-9 digits';
            } elseif (mb_strlen($u['name']) > 120) {
                $row['status'] = 'invalid';
                $row['reason'] = 'Name is too long';
            } elseif (isset($seen[$u['user_id']])) {
                $row['status'] = 'duplicate';
                $row['reason'] = 'Device User ID appears more than once in the file (line ' . $seen[$u['user_id']] . ' was used)';
            } elseif (isset($existing[$u['user_id']])) {
                $row['status'] = 'duplicate';
                $row['reason'] = 'An employee with this ID already exists (left unchanged)';
            }
            if ($row['status'] === 'new' || $row['status'] === 'duplicate' && !isset($seen[$u['user_id']])) {
                $seen[$u['user_id']] ??= $u['line'];
            }
            $c[$row['status']]++;
            $rows[] = $row;
        }
        return ['format' => $p['format'], 'rows' => $rows, 'total' => count($rows)] + $c;
    }

    /**
     * Create the employees of the "new" rows. Valid rows are imported even when others fail. Existing employees are never touched.
     * @return array{total:int,created:int,duplicate:int,invalid:int,failed:list<string>,linked:int,rows:list<array>}
     */
    public static function commit(string $path, string $status, ?int $linkDeviceId): array
    {
        $a = self::analyze($path);
        $out = ['total' => $a['total'], 'created' => 0, 'duplicate' => $a['duplicate'], 'invalid' => $a['invalid'], 'failed' => [], 'linked' => 0, 'rows' => $a['rows']];
        foreach ($a['rows'] as $r) {                                           // one transaction per record: a bad one never blocks the others
            if ($r['status'] !== 'new') {
                continue;
            }
            try {
                Db::transaction(function () use ($r, $status, $linkDeviceId, &$out) {
                    $id = EmployeeService::create(['employee_device_id' => $r['user_id'], 'last_name' => $r['last'], 'first_name' => $r['first'], 'employment_status' => $status]);
                    Db::update('employees', ['device_role' => $r['role'], 'device_slot' => $r['slot']], 'id = ?', [$id]);
                    if ($linkDeviceId && !Db::value('SELECT id FROM employee_device_map WHERE device_id = ? AND device_user_id = ?', [$linkDeviceId, $r['user_id']])) {
                        Db::insert('employee_device_map', ['employee_id' => $id, 'device_id' => $linkDeviceId, 'device_uid' => $r['slot'], 'device_user_id' => $r['user_id'], 'created_at' => date('Y-m-d H:i:s')]);
                        $out['linked']++;
                    }
                });
                $out['created']++;
            } catch (\Throwable $e) {
                $out['failed'][] = 'Line ' . $r['line'] . ' (' . $r['user_id'] . '): ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'could not be saved');
            }
        }
        return $out;
    }
}
