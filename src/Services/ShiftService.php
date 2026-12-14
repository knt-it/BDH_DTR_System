<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Db;
use App\Dtr\Shifts\ShiftTypes;

/** Shift schedules and the assignment of shifts to employees. */
final class ShiftService
{
    /** Built-in shift for employees with no assignment: the office hours in config.php. */
    public static function defaultShift(): array
    {
        return [
            'id' => 0, 'name' => 'Default office hours', 'type' => 'fixed', 'is_default' => true,
            'grace_minutes' => (int) Config::get('dtr.grace_minutes', 10),
            'config' => [
                'start' => (string) Config::get('dtr.am_start', '08:00'), 'break_start' => (string) Config::get('dtr.am_end', '12:00'),
                'break_end' => (string) Config::get('dtr.pm_start', '13:00'), 'end' => (string) Config::get('dtr.pm_end', '17:00'),
            ],
        ];
    }

    private static function hydrate(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['grace_minutes'] = (int) $r['grace_minutes'];
        $r['config'] = $r['config'] ? (json_decode((string) $r['config'], true) ?: []) : [];
        return $r;
    }

    /** @return list<array> */
    public static function all(bool $onlyActive = false): array
    {
        $rows = Db::all('SELECT s.*, (SELECT COUNT(DISTINCT employee_id) FROM employee_shifts e WHERE e.shift_id = s.id) AS employees FROM shifts s ' . ($onlyActive ? 'WHERE s.is_active = 1 ' : '') . 'ORDER BY s.name');
        return array_map([self::class, 'hydrate'], $rows);
    }

    public static function find(int $id): ?array
    {
        $r = Db::one('SELECT * FROM shifts WHERE id = ?', [$id]);
        return $r ? self::hydrate($r) : null;
    }

    /** Human summary, e.g. "08:00 - 17:00, break 12:00 - 13:00, grace 10 min". */
    public static function summary(array $s): string
    {
        $c = $s['config'];
        return match ($s['type']) {
            'fixed' => ($c['start'] ?? '') . ' - ' . ($c['end'] ?? '') . (($c['break_start'] ?? '') !== '' ? ', break ' . $c['break_start'] . ' - ' . $c['break_end'] : ', no break') . ', grace ' . $s['grace_minutes'] . ' min',
            'overnight' => ($c['start'] ?? '') . ' - ' . ($c['end'] ?? '') . ' (next day)' . (($c['break_start'] ?? '') !== '' ? ', break ' . $c['break_start'] . ' - ' . $c['break_end'] : ', no break') . ', grace ' . $s['grace_minutes'] . ' min',
            'flexible' => rtrim(rtrim(number_format((float) ($c['required_hours'] ?? 0), 2), '0'), '.') . ' h per day, ' . (int) ($c['break_minutes'] ?? 0) . ' min break deducted when no break punches',
            'flexible_overnight' => rtrim(rtrim(number_format((float) ($c['required_hours'] ?? 0), 2), '0'), '.') . ' h per night past midnight (starts ' . ($c['window_start'] ?? '') . '-, ends -' . ($c['window_end'] ?? '') . ' next day)' . ((int) ($c['break_minutes'] ?? 0) > 0 ? ', ' . (int) $c['break_minutes'] . ' min break' : ', no unpaid break'),
            'non_punching_overnight' => 'Night shift past midnight, attendance punches not required',
            'device_records' => 'Actual terminal punches, shown as recorded (nothing generated or adjusted)',
            'non_punching' => 'Attendance punches not required',
            default => '',
        };
    }

    /** @param array{name?:mixed,type?:mixed,grace_minutes?:mixed,notes?:mixed,is_active?:mixed,config?:array} $in */
    public static function save(?int $id, array $in): int
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('Give the shift a name (up to 80 characters).');
        }
        $cls = ShiftTypes::get((string) ($in['type'] ?? ''));
        if (!$cls) {
            throw new \InvalidArgumentException('Choose a shift type.');
        }
        $grace = in_array($cls::key(), ['fixed', 'overnight'], true) ? (int) ($in['grace_minutes'] ?? 10) : 0;
        if ($grace < 0 || $grace > 120) {
            throw new \InvalidArgumentException('The grace period must be between 0 and 120 minutes.');
        }
        $config = $cls::normalize((array) ($in['config'] ?? []));
        $clash = Db::value('SELECT id FROM shifts WHERE name = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$name, $id] : [$name]);
        if ($clash) {
            throw new \InvalidArgumentException('A shift with that name already exists.');
        }
        $now = date('Y-m-d H:i:s');
        $row = ['name' => $name, 'type' => $cls::key(), 'grace_minutes' => $grace, 'config' => json_encode($config), 'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 255) ?: null, 'is_active' => empty($in['is_active']) ? 0 : 1, 'updated_at' => $now];
        if ($id) {
            if (!self::find($id)) {
                throw new \InvalidArgumentException('Shift not found.');
            }
            Db::update('shifts', $row, 'id = ?', [$id]);
        } else {
            $id = Db::insert('shifts', $row + ['created_at' => $now]);
        }
        Audit::event('shift.save', 'shift', $id, $name . ' (' . $cls::key() . ')');
        return $id;
    }

    /** A shift that is assigned (now or in the past) cannot be deleted - it explains old DTRs. Deactivate it instead. */
    public static function delete(int $id): void
    {
        $s = self::find($id);
        if (!$s) {
            throw new \InvalidArgumentException('Shift not found.');
        }
        if ((int) Db::value('SELECT COUNT(*) FROM employee_shifts WHERE shift_id = ?', [$id]) > 0) {
            throw new \InvalidArgumentException('This shift is assigned to employees. Remove those assignments first, or untick "Active" to retire it.');
        }
        Db::run('DELETE FROM shifts WHERE id = ?', [$id]);
        Audit::event('shift.delete', 'shift', $id, $s['name']);
    }

    // ------------------------------------------------------------------ assignments

    /** @return list<array> assignments of the employee with the shift attached, newest first */
    public static function assignments(int $employeeId): array
    {
        $rows = Db::all('SELECT a.*, s.name, s.type, s.grace_minutes, s.config, s.is_active FROM employee_shifts a JOIN shifts s ON s.id = a.shift_id WHERE a.employee_id = ? ORDER BY a.effective_from DESC, a.id DESC', [$employeeId]);
        return array_map(static function (array $r): array {
            $r['config'] = $r['config'] ? (json_decode((string) $r['config'], true) ?: []) : [];
            $r['grace_minutes'] = (int) $r['grace_minutes'];
            return $r;
        }, $rows);
    }

    /** The shift that applies on $date (latest effective_from wins), or the default shift. */
    public static function shiftOn(array $assignments, string $date): array
    {
        $best = null;
        foreach ($assignments as $a) {
            if ($a['effective_from'] <= $date && ($a['effective_to'] === null || $a['effective_to'] === '' || $a['effective_to'] >= $date)) {
                if ($best === null || $a['effective_from'] > $best['effective_from'] || ($a['effective_from'] === $best['effective_from'] && (int) $a['id'] > (int) $best['id'])) {
                    $best = $a;
                }
            }
        }
        if (!$best) {
            return self::defaultShift();
        }
        return ['id' => (int) $best['shift_id'], 'name' => $best['name'], 'type' => $best['type'], 'grace_minutes' => (int) $best['grace_minutes'], 'config' => $best['config']];
    }

    /** Today's shift of an employee (for lists). */
    public static function current(int $employeeId): array
    {
        return self::shiftOn(self::assignments($employeeId), date('Y-m-d'));
    }

    public static function assign(int $employeeId, int $shiftId, string $from, ?string $to): int
    {
        self::checkAssignment($employeeId, $shiftId, $from, $to, null);
        $now = date('Y-m-d H:i:s');
        $id = Db::insert('employee_shifts', ['employee_id' => $employeeId, 'shift_id' => $shiftId, 'effective_from' => $from, 'effective_to' => $to, 'created_by' => Auth::id(), 'created_at' => $now, 'updated_at' => $now]);
        Audit::event('shift.assign', 'employee', $employeeId, "shift $shiftId from $from" . ($to ? " to $to" : ''));
        return $id;
    }

    public static function updateAssignment(int $assignmentId, int $shiftId, string $from, ?string $to): void
    {
        $a = Db::one('SELECT * FROM employee_shifts WHERE id = ?', [$assignmentId]);
        if (!$a) {
            throw new \InvalidArgumentException('Assignment not found.');
        }
        self::checkAssignment((int) $a['employee_id'], $shiftId, $from, $to, $assignmentId);
        Db::update('employee_shifts', ['shift_id' => $shiftId, 'effective_from' => $from, 'effective_to' => $to, 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$assignmentId]);
        Audit::event('shift.assignment_edit', 'employee', (int) $a['employee_id'], "assignment $assignmentId: shift $shiftId from $from" . ($to ? " to $to" : ''));
    }

    public static function removeAssignment(int $assignmentId): void
    {
        $a = Db::one('SELECT * FROM employee_shifts WHERE id = ?', [$assignmentId]);
        if (!$a) {
            throw new \InvalidArgumentException('Assignment not found.');
        }
        Db::run('DELETE FROM employee_shifts WHERE id = ?', [$assignmentId]);
        Audit::event('shift.unassign', 'employee', (int) $a['employee_id'], "assignment $assignmentId (shift {$a['shift_id']}) removed");
    }

    private static function checkAssignment(int $employeeId, int $shiftId, string $from, ?string $to, ?int $selfId): void
    {
        if (!Db::one('SELECT id FROM employees WHERE id = ?', [$employeeId])) {
            throw new \InvalidArgumentException('Employee not found.');
        }
        $s = self::find($shiftId);
        if (!$s || (!$s['is_active'] && !$selfId)) {
            throw new \InvalidArgumentException('Choose an active shift.');
        }
        $ok = static fn(?string $d): bool => $d !== null && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        if (!$ok($from)) {
            throw new \InvalidArgumentException('Enter a valid "effective from" date.');
        }
        if ($to !== null && (!$ok($to) || $to < $from)) {
            throw new \InvalidArgumentException('"Effective to" must be a valid date on or after "effective from" (or leave it empty).');
        }
        $dup = Db::value('SELECT id FROM employee_shifts WHERE employee_id = ? AND effective_from = ?' . ($selfId ? ' AND id <> ?' : ''), $selfId ? [$employeeId, $from, $selfId] : [$employeeId, $from]);
        if ($dup) {
            throw new \InvalidArgumentException('This employee already has a shift starting on that date. Edit that assignment instead.');
        }
    }
}
