<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Db;
use App\Dtr\DtrBuilder;

/**
 * Browser clock-in / clock-out.
 *
 * A web punch is an ordinary row in attendance_logs recorded against the built-in virtual device "Web Clock"
 * (devices.is_virtual = 1), so it is merged with terminal punches by the normal DTR rules and never needs a sync.
 * The time is ALWAYS the server's clock (never the browser's). The button pressed (In/Out) is stored as the
 * punch state for reference only; DTR columns are still assigned by chronological order.
 *
 * Safeguards: per-employee PIN (hashed), lockout after repeated failures, per-address throttling, LAN-only
 * (CIDR allow-list), minimum gap between punches, daily punch cap, and an event log of every attempt.
 */
final class WebClockService
{
    public const VERIFY_WEB = 100;               // attendance_logs.verify_mode value for web punches
    private const LABELS = ['A.M. In', 'A.M. Out', 'P.M. In', 'P.M. Out'];

    /** Test hook: returns a unix timestamp. */
    public static ?\Closure $clock = null;

    public static function now(): int
    {
        return self::$clock ? (int) (self::$clock)() : time();
    }

    public static function cfg(string $key, mixed $default): mixed
    {
        return Config::get('web_clock.' . $key, $default);
    }

    public static function enabled(): bool
    {
        return (bool) self::cfg('enabled', true);
    }

    // ------------------------------------------------------------------ network rules

    public static function networkAllowed(string $ip): bool
    {
        $nets = (array) self::cfg('allowed_networks', ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8']);
        if (!$nets) {
            return true;                              // empty list = no restriction
        }
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);                     // IPv4-mapped IPv6
        }
        if ($ip === '::1') {
            $ip = '127.0.0.1';
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        foreach ($nets as $cidr) {
            if (self::cidrMatch($ip, (string) $cidr)) {
                return true;
            }
        }
        return false;
    }

    public static function cidrMatch(string $ip, string $cidr): bool
    {
        [$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, '32');
        $bits = (int) $bits;
        $a = ip2long($ip);
        $b = ip2long($net);
        if ($a === false || $b === false || $bits < 0 || $bits > 32) {
            return false;
        }
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        return ($a & $mask) === ($b & $mask);
    }

    // ------------------------------------------------------------------ virtual device

    public static function virtualDeviceId(): int
    {
        $id = Db::value('SELECT id FROM devices WHERE is_virtual = 1 ORDER BY id LIMIT 1');
        if ($id) {
            return (int) $id;
        }
        return Db::insert('devices', [
            'name' => 'Web Clock', 'model' => 'OTHER', 'ip_address' => '0.0.0.0', 'port' => 0, 'protocol' => 'tcp', 'timeout_sec' => 2,
            'is_active' => 0, 'is_virtual' => 1, 'last_status' => 'unknown', 'created_at' => date('Y-m-d H:i:s', self::now()),
        ]);
    }

    // ------------------------------------------------------------------ PIN management (HR / admin)

    /** @return ?string error message, null when acceptable */
    public static function pinProblem(string $pin): ?string
    {
        $min = (int) self::cfg('min_pin_length', 6);
        if (!preg_match('/^\d+$/', $pin) || strlen($pin) < $min || strlen($pin) > 12) {
            return "The PIN must be {$min} to 12 digits.";
        }
        if (preg_match('/^(\d)\1+$/', $pin)) {
            return 'That PIN is too easy to guess (all the same digit).';
        }
        $asc = '01234567890123456789';
        $desc = '98765432109876543210';
        if (str_contains($asc, $pin) || str_contains($desc, $pin)) {
            return 'That PIN is too easy to guess (a straight sequence).';
        }
        return null;
    }

    public static function randomPin(): string
    {
        $len = max(6, (int) self::cfg('min_pin_length', 6));
        do {
            $pin = '';
            for ($i = 0; $i < $len; $i++) {
                $pin .= (string) random_int(0, 9);
            }
        } while (self::pinProblem($pin) !== null);
        return $pin;
    }

    public static function setPin(int $employeeId, string $pin, bool $mustChange, ?int $byUser): void
    {
        if ($p = self::pinProblem($pin)) {
            throw new \InvalidArgumentException($p);
        }
        if (!Db::value('SELECT id FROM employees WHERE id = ?', [$employeeId])) {
            throw new \InvalidArgumentException('Employee not found.');
        }
        $data = ['is_enabled' => 1, 'pin_hash' => password_hash($pin, PASSWORD_DEFAULT), 'must_change' => $mustChange ? 1 : 0, 'failed_attempts' => 0, 'locked_until' => null,
            'pin_set_at' => date('Y-m-d H:i:s', self::now()), 'pin_set_by' => $byUser];
        if (Db::value('SELECT employee_id FROM employee_web_clock WHERE employee_id = ?', [$employeeId])) {
            Db::update('employee_web_clock', $data, 'employee_id = ?', [$employeeId]);
        } else {
            Db::insert('employee_web_clock', $data + ['employee_id' => $employeeId]);
        }
    }

    public static function setEnabled(int $employeeId, bool $on): void
    {
        $row = Db::one('SELECT pin_hash FROM employee_web_clock WHERE employee_id = ?', [$employeeId]);
        if (!$row) {
            throw new \InvalidArgumentException('Set a PIN first.');
        }
        if ($on && !$row['pin_hash']) {
            throw new \InvalidArgumentException('Set a PIN first.');
        }
        Db::update('employee_web_clock', ['is_enabled' => $on ? 1 : 0], 'employee_id = ?', [$employeeId]);
    }

    public static function unlock(int $employeeId): void
    {
        Db::update('employee_web_clock', ['failed_attempts' => 0, 'locked_until' => null], 'employee_id = ?', [$employeeId]);
    }

    // ------------------------------------------------------------------ employee-facing

    /**
     * Verify Employee Device ID + PIN. Failure messages are deliberately generic (no hint whether the ID exists).
     * @return array{ok:bool,error:?string,message:?string,employee:?array,must_change:bool}
     */
    public static function authenticate(string $enteredId, string $pin, string $ip, string $ua, string $action): array
    {
        $fail = static fn(string $code, string $msg): array => ['ok' => false, 'error' => $code, 'message' => $msg, 'employee' => null, 'must_change' => false];
        $max = (int) self::cfg('max_failed', 5);
        $genericMsg = sprintf('Employee Device ID or PIN is not correct. After %d wrong attempts the ID is locked for %d minutes.', $max, (int) self::cfg('lockout_minutes', 15));
        $enteredId = trim($enteredId);

        if (self::ipBlocked($ip)) {
            self::log(null, $enteredId, $action, 'ip_blocked', $ip, $ua);
            return $fail('ip_blocked', 'Too many failed attempts from this device. Please wait ' . (int) self::cfg('ip_window_minutes', 10) . ' minutes and try again.');
        }
        $row = $enteredId === '' ? null : Db::one(
            'SELECT e.*, w.pin_hash, w.is_enabled AS wc_enabled, w.must_change, w.failed_attempts, w.locked_until FROM employees e LEFT JOIN employee_web_clock w ON w.employee_id = e.id WHERE e.employee_device_id = ?',
            [$enteredId]
        );
        if (!$row || !$row['pin_hash'] || !(int) $row['wc_enabled'] || !(int) $row['is_active']) {
            password_verify($pin, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');   // equalise timing
            self::log($row ? (int) $row['id'] : null, $enteredId, $action, 'bad_credentials', $ip, $ua);
            return $fail('bad', $genericMsg);
        }
        $now = date('Y-m-d H:i:s', self::now());
        if ($row['locked_until'] && $row['locked_until'] > $now) {
            self::log((int) $row['id'], $enteredId, $action, 'locked', $ip, $ua);
            return $fail('locked', $genericMsg);
        }
        if (!password_verify($pin, (string) $row['pin_hash'])) {
            $n = (int) $row['failed_attempts'] + 1;
            $lock = null;
            if ($n >= $max) {
                $lock = date('Y-m-d H:i:s', self::now() + 60 * (int) self::cfg('lockout_minutes', 15));
                $n = 0;
            }
            Db::update('employee_web_clock', ['failed_attempts' => $n, 'locked_until' => $lock], 'employee_id = ?', [$row['id']]);
            self::log((int) $row['id'], $enteredId, $action, 'bad_credentials', $ip, $ua);
            return $fail('bad', $genericMsg);
        }
        if ((int) $row['failed_attempts'] > 0 || $row['locked_until']) {
            Db::update('employee_web_clock', ['failed_attempts' => 0, 'locked_until' => null], 'employee_id = ?', [$row['id']]);
        }
        unset($row['pin_hash']);
        return ['ok' => true, 'error' => null, 'message' => null, 'employee' => $row, 'must_change' => (bool) (int) $row['must_change']];
    }

    /**
     * Record a punch for an already authenticated employee.
     * @param string $type 'in' | 'out'
     * @return array{ok:bool,error:?string,message:?string,time:?string,type:string,today:array}
     */
    public static function punch(array $employee, string $type, string $ip, string $ua): array
    {
        $type = $type === 'out' ? 'out' : 'in';
        $empId = (int) $employee['id'];
        $ts = self::now();
        $date = date('Y-m-d', $ts);
        $time = date('Y-m-d H:i:s', $ts);
        $before = DtrBuilder::punchesByDate($empId, $date, $date)[$date] ?? [];
        $res = static fn(bool $ok, ?string $err, ?string $msg, array $today): array => ['ok' => $ok, 'error' => $err, 'message' => $msg, 'time' => $ok ? $time : null, 'type' => $type, 'today' => $today];

        if (count($before) >= (int) self::cfg('max_punches_per_day', 12)) {
            self::log($empId, $employee['employee_device_id'], $type, 'limit', $ip, $ua);
            return $res(false, 'limit', 'The maximum number of punches for today has been reached. Please see HR.', self::todayList($before));
        }
        if ($before) {
            $last = max($before);
            $gap = $ts - strtotime($date . ' ' . $last);
            $min = (int) self::cfg('min_gap_seconds', 60);
            if ($gap >= 0 && $gap < $min) {
                self::log($empId, $employee['employee_device_id'], $type, 'too_soon', $ip, $ua);
                return $res(false, 'too_soon', 'Your last punch was at ' . fmt_time($last) . '. Please wait ' . ($min - $gap) . ' second(s) before punching again.', self::todayList($before));
            }
        }
        $dev = self::virtualDeviceId();
        $map = Db::one('SELECT device_user_id FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$empId, $dev]);
        if (!$map) {
            Db::insert('employee_device_map', ['employee_id' => $empId, 'device_id' => $dev, 'device_uid' => null, 'device_user_id' => (string) $empId, 'created_at' => $time]);
            $map = ['device_user_id' => (string) $empId];
        }
        $n = Db::insertIgnoreBatch('attendance_logs', ['device_id', 'device_user_id', 'device_uid', 'punch_time', 'punch_state', 'verify_mode', 'downloaded_at', 'sync_run_id'],
            [[$dev, $map['device_user_id'], null, $time, $type === 'out' ? 1 : 0, self::VERIFY_WEB, $time, null]]);
        if ($n === 0) {
            self::log($empId, $employee['employee_device_id'], $type, 'too_soon', $ip, $ua);
            return $res(false, 'too_soon', 'That punch was already recorded a moment ago.', self::todayList($before));
        }
        $logId = (int) Db::value('SELECT id FROM attendance_logs WHERE device_id = ? AND device_user_id = ? AND punch_time = ?', [$dev, $map['device_user_id'], $time]);
        Db::update('employee_web_clock', ['last_used_at' => $time], 'employee_id = ?', [$empId]);
        self::log($empId, $employee['employee_device_id'], $type, 'ok', $ip, $ua, $logId);
        $after = DtrBuilder::punchesByDate($empId, $date, $date)[$date] ?? [];
        return $res(true, null, null, self::todayList($after));
    }

    /** Today's punches of an employee (all sources) labelled with the DTR column they will fall into. */
    public static function today(int $employeeId): array
    {
        $date = date('Y-m-d', self::now());
        return self::todayList(DtrBuilder::punchesByDate($employeeId, $date, $date)[$date] ?? []);
    }

    /** @param list<string> $times 'H:i:s' */
    private static function todayList(array $times): array
    {
        $times = array_values(array_unique($times));
        sort($times, SORT_STRING);
        $out = [];
        foreach ($times as $i => $t) {
            $out[] = ['time' => $t, 'label' => self::LABELS[$i] ?? 'Extra'];
        }
        return $out;
    }

    /** @return array{ok:bool,message:?string} */
    public static function changePin(string $enteredId, string $oldPin, string $newPin, string $ip, string $ua): array
    {
        $a = self::authenticate($enteredId, $oldPin, $ip, $ua, 'pin_change');
        if (!$a['ok']) {
            return ['ok' => false, 'message' => $a['message']];
        }
        if ($oldPin === $newPin) {
            return ['ok' => false, 'message' => 'Choose a PIN different from the current one.'];
        }
        if ($p = self::pinProblem($newPin)) {
            return ['ok' => false, 'message' => $p];
        }
        $id = (int) $a['employee']['id'];
        Db::update('employee_web_clock', ['pin_hash' => password_hash($newPin, PASSWORD_DEFAULT), 'must_change' => 0, 'pin_set_at' => date('Y-m-d H:i:s', self::now()), 'pin_set_by' => null], 'employee_id = ?', [$id]);
        self::log($id, $enteredId, 'pin_change', 'ok', $ip, $ua);
        return ['ok' => true, 'message' => null];
    }

    // ------------------------------------------------------------------ internals

    private static function ipBlocked(string $ip): bool
    {
        $since = date('Y-m-d H:i:s', self::now() - 60 * (int) self::cfg('ip_window_minutes', 10));
        $n = (int) Db::value("SELECT COUNT(*) FROM web_clock_events WHERE ip_address = ? AND created_at >= ? AND outcome IN ('bad_credentials','locked')", [$ip, $since]);
        return $n >= (int) self::cfg('ip_fail_limit', 10);
    }

    public static function log(?int $employeeId, ?string $entered, string $action, string $outcome, string $ip, string $ua, ?int $logId = null): void
    {
        Db::insert('web_clock_events', [
            'employee_id' => $employeeId, 'entered_id' => $entered !== null ? mb_substr($entered, 0, 40) : null, 'action' => $action, 'outcome' => $outcome,
            'ip_address' => mb_substr($ip, 0, 45), 'user_agent' => mb_substr($ua, 0, 255), 'attendance_log_id' => $logId, 'created_at' => date('Y-m-d H:i:s', self::now()),
        ]);
    }
}
