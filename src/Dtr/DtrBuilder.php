<?php
declare(strict_types=1);

namespace App\Dtr;

use App\Core\Config;
use App\Core\Db;
use App\Dtr\Shifts\PunchRules;
use App\Dtr\Shifts\ShiftTypes;
use App\Services\ShiftService;

/**
 * Builds the processed DTR for one employee and one month from
 *   original logs (attendance_logs, read-only)  +  manual overrides (dtr_overrides)  +  day remarks.
 */
final class DtrBuilder
{
    /** Column order of the form: A.M. arrival, A.M. departure, P.M. arrival, P.M. departure. */
    /** 22.0 -> "22", 22.5 -> "22.5" */
    public static function formatDays(float $d): string
    {
        return rtrim(rtrim(number_format($d, 1, '.', ''), '0'), '.');
    }

    public const SLOTS = ['am_in', 'am_out', 'pm_in', 'pm_out'];

    /**
     * @param string $from first date to FILL in (Y-m-d)   - days outside [from,to] are rendered blank
     * @param string $to   last date to fill
     * @return array{employee:array,year:int,month:int,days_in_month:int,rows:list<array>,total_undertime_min:int,days_present:float,half_days:int,period:array{0:string,1:string}}
     */
    public static function build(int $employeeId, int $year, int $month, ?string $from = null, ?string $to = null, array $opts = []): array
    {
        // $opts: 'dar' => 'random' (default) | 'sequential' | 'off'; 'dar_seed' => int (change it to reshuffle the random assignment)
        $opts += ['dar' => 'random', 'dar_seed' => 1];
        $emp = Db::one('SELECT * FROM employees WHERE id = ?', [$employeeId]);
        if (!$emp) {
            throw new \InvalidArgumentException('Employee not found.');
        }
        $dim = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = sprintf('%04d-%02d-%02d', $year, $month, $dim);
        $from = max($from ?? $first, $first);
        $to = min($to ?? $last, $last);

        $assignments = ShiftService::assignments($employeeId);
        $punches = self::workPunches($employeeId, $first, $last, $assignments);

        $ov = [];
        foreach (Db::all('SELECT work_date, slot, new_value, is_blank FROM dtr_overrides WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$employeeId, $first, $last]) as $o) {
            $ov[$o['work_date']][$o['slot']] = $o['is_blank'] ? false : substr((string) $o['new_value'], 0, 8);
        }
        $rem = [];
        foreach (Db::all('SELECT work_date, remark FROM dtr_day_remarks WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$employeeId, $first, $last]) as $r) {
            $rem[$r['work_date']] = $r['remark'];
        }

        $hrem = [];
        foreach (Db::all('SELECT work_date, half, remark FROM dtr_half_remarks WHERE employee_id = ? AND work_date BETWEEN ? AND ?', [$employeeId, $first, $last]) as $r) {
            $hrem[$r['work_date']][$r['half']] = $r['remark'];
        }

        $dup = (int) Config::get('dtr.duplicate_window_minutes', 15);
        $calc = (bool) Config::get('dtr.compute_undertime', true);
        $total = 0;
        $present = 0.0;
        $halfDays = 0;
        $workedOn = [];
        $rows = [];
        for ($d = 1; $d <= $dim; $d++) {
            $date = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $dow = (int) date('N', strtotime($date));
            $shift = ShiftService::shiftOn($assignments, $date);
            $row = [
                'day' => $d, 'date' => $date, 'dow' => $dow, 'in_range' => $date >= $from && $date <= $to,
                'am_in' => null, 'am_out' => null, 'pm_in' => null, 'pm_out' => null,
                'lines' => [[null, null, null, null]], 'extras' => [], 'disregarded' => [], 'raw_count' => 0, 'overridden' => [], 'remark' => $rem[$date] ?? null,
                'half_open' => [], 'half_remarks' => [], 'auto' => [], 'day_weight' => 0.0, 'undertime_min' => null, 'worked_min' => null, 'status' => 'none', 'punches_required' => true, 'next_day' => [],
                'shift' => ['id' => $shift['id'], 'name' => $shift['name'], 'type' => $shift['type']],
            ];
            if ($row['in_range']) {
                $times = $punches[$date] ?? [];
                if ($shift['type'] === 'device_records') {
                    $shift['states'] = self::punchStates($employeeId, $date);     // the terminal's own check-in / check-out label
                }
                $res = ShiftTypes::process($shift, $times, $dup);
                $row['raw_count'] = count(PunchRules::normalizeTimes($times));
                $row['disregarded'] = $res->disregarded;
                $row['punches_required'] = $res->punchesRequired;
                $lines = $res->lines;
                foreach (self::SLOTS as $i => $slot) {
                    $row['auto'][$slot] = $lines[0][$i];     // what the automatic rules produced
                }
                foreach (self::SLOTS as $i => $slot) {
                    if (isset($ov[$date]) && array_key_exists($slot, $ov[$date])) {
                        $v = $ov[$date][$slot] === false ? null : $ov[$date][$slot];
                        $lines[0][$i] = $v;                   // a manual correction replaces the whole column for that day
                        foreach (array_keys($lines) as $k) {
                            if ($k > 0) {
                                $lines[$k][$i] = null;
                            }
                        }
                        $row['overridden'][] = $slot;
                    }
                }
                while (count($lines) > 1 && !array_filter(end($lines), static fn($v) => $v !== null)) {
                    array_pop($lines);
                }
                $row['lines'] = $lines;
                foreach (self::SLOTS as $i => $slot) {
                    $row[$slot] = $lines[0][$i];
                }
                foreach (array_slice($lines, 1) as $ln) {
                    foreach ($ln as $v) {
                        if ($v !== null) {
                            $row['extras'][] = $v;
                        }
                    }
                }
                if (ShiftTypes::windowSplit($shift) !== null) {
                    $row['next_day'] = ShiftTypes::nextDaySlots($shift, $lines[0]);   // times that fall on the morning after the work date
                }
                $m = ShiftTypes::evaluate($shift, $lines);
                $row['status'] = $m['status'];
                $row['worked_min'] = $m['worked'];
                if ($calc) {
                    $row['undertime_min'] = $m['under'];     // on-screen review only; never printed
                    $total += $m['under'] ?? 0;
                }
                if (array_filter($lines[0], static fn($v) => $v !== null) || count($lines) > 1) {
                    // a day is worth 1, or 0.5 when only one half of it (morning columns OR afternoon columns) has attendance
                    $am = $lines[0][0] !== null || $lines[0][1] !== null;
                    $pm = $lines[0][2] !== null || $lines[0][3] !== null;
                    $w = ($am xor $pm) && count($lines) === 1 ? 0.5 : 1.0;
                    $row['day_weight'] = $w;
                    $present += $w;
                    $halfDays += $w < 1 ? 1 : 0;
                    $workedOn[$date] = true;
                    // A half-day remark can explain the half that has no punches, on a day worked in only one half.
                    if (count($lines) === 1 && ($am xor $pm)) {
                        $empty = $am ? 'pm' : 'am';
                        $row['half_open'][$empty] = true;
                        if (isset($hrem[$date][$empty])) {
                            $row['half_remarks'][$empty] = $hrem[$date][$empty];
                        }
                    }
                }
            }
            $rows[] = $row;
        }
        // Daily Accomplishment Reports: only the non-permanent DTR has the column. Tasks are placed on the days worked in the
        // WHOLE month (so printing 1-15 and 16-31 separately never repeats a task); only the printed days keep theirs.
        $dar = [];
        if ($opts['dar'] !== 'off' && strtolower(trim((string) ($emp['employment_status'] ?? 'permanent'))) !== 'permanent') {
            $monthWorked = $workedOn;
            if ($from !== $first || $to !== $last) {
                $monthWorked = [];
                foreach (self::build($employeeId, $year, $month, null, null, ['dar' => 'off'])['rows'] as $fr) {
                    if ($fr['day_weight'] > 0) {
                        $monthWorked[$fr['date']] = true;
                    }
                }
            }
            $dar = \App\Services\DarService::forEmployee($emp, $year, $month, $monthWorked, (string) $opts['dar'], (int) $opts['dar_seed']);
        }
        foreach ($rows as &$r) {
            $r['accomplishments'] = $r['in_range'] ? ($dar[$r['day']] ?? []) : [];
        }
        unset($r);
        return ['employee' => $emp, 'year' => $year, 'month' => $month, 'days_in_month' => $dim, 'rows' => $rows, 'total_undertime_min' => $total, 'days_present' => $present, 'half_days' => $halfDays, 'period' => [$from, $to]];
    }

    /**
     * Punches grouped by WORK date. Same as punchesByDate() unless the employee has an overnight shift: then the punches
     * after midnight that belong to the evening shift are filed under the date the shift started, written as hours 24-47
     * (06:00 the next morning = "30:00:00"). The window of a work date ends half-way between its shift's end and the next
     * shift's start, so every punch belongs to exactly one date.
     * @return array<string,list<string>>
     */
    public static function workPunches(int $employeeId, string $first, string $last, array $assignments): array
    {
        $night = false;
        foreach ($assignments as $a) {
            $night = $night || ShiftTypes::windowSplit(['type' => $a['type'], 'config' => $a['config']]) !== null;
        }
        if (!$night) {
            return self::punchesByDate($employeeId, $first, $last);
        }
        $nextDay = date('Y-m-d', strtotime($last . ' +1 day'));
        $out = [];
        $shiftOf = [];
        foreach (self::punchTimes($employeeId, $first, $nextDay) as $dt) {
            $c = substr($dt, 0, 10);
            $m = intdiv(\App\Dtr\Shifts\PunchRules::seconds(substr($dt, 11, 8)), 60);
            $prev = date('Y-m-d', strtotime($c . ' -1 day'));
            $shP = $shiftOf[$prev] ??= ShiftService::shiftOn($assignments, $prev);
            $shC = $shiftOf[$c] ??= ShiftService::shiftOn($assignments, $c);
            $time = substr($dt, 11, 8);
            $split = ShiftTypes::windowSplit($shP);
            if ($split !== null && $m < $split) {
                $date = $prev;
                $time = sprintf('%02d', (int) substr($time, 0, 2) + 24) . substr($time, 2);
            } else {
                $date = $c;
            }
            if ($date >= $first && $date <= $last) {
                $out[$date][] = $time;
            }
        }
        return $out;
    }

    /** @return array<string,int|null> 'H:i:s' => the terminal's punch state (0 in, 1 out, ...) for one date */
    public static function punchStates(int $employeeId, string $date): array
    {
        $maps = Db::all('SELECT device_id, device_user_id FROM employee_device_map WHERE employee_id = ?', [$employeeId]);
        $out = [];
        foreach ($maps as $m) {
            $rows = Db::all('SELECT punch_time, punch_state FROM attendance_logs WHERE device_id = ? AND device_user_id = ? AND punch_time BETWEEN ? AND ? ORDER BY punch_time', [$m['device_id'], $m['device_user_id'], $date . ' 00:00:00', $date . ' 23:59:59']);
            foreach ($rows as $r) {
                $out[substr($r['punch_time'], 11, 8)] ??= $r['punch_state'] === null ? null : (int) $r['punch_state'];
            }
        }
        return $out;
    }

    /** @return list<string> 'Y-m-d H:i:s' of every punch of the employee between two dates (all mapped devices) */
    private static function punchTimes(int $employeeId, string $firstDate, string $lastDate): array
    {
        $maps = Db::all('SELECT device_id, device_user_id FROM employee_device_map WHERE employee_id = ?', [$employeeId]);
        if (!$maps) {
            return [];
        }
        $conds = [];
        $params = [];
        foreach ($maps as $mp) {
            $conds[] = '(device_id = ? AND device_user_id = ?)';
            $params[] = $mp['device_id'];
            $params[] = $mp['device_user_id'];
        }
        $params[] = $firstDate . ' 00:00:00';
        $params[] = $lastDate . ' 23:59:59';
        return array_column(Db::all('SELECT punch_time FROM attendance_logs WHERE (' . implode(' OR ', $conds) . ') AND punch_time BETWEEN ? AND ? ORDER BY punch_time', $params), 'punch_time');
    }

    /**
     * All punches of the employee (from every mapped device, merged) grouped by date.
     * @return array<string,list<string>> date => list of 'H:i:s'
     */
    public static function punchesByDate(int $employeeId, string $firstDate, string $lastDate): array
    {
        $maps = Db::all('SELECT device_id, device_user_id FROM employee_device_map WHERE employee_id = ?', [$employeeId]);
        if (!$maps) {
            return [];
        }
        $conds = [];
        $params = [];
        foreach ($maps as $m) {
            $conds[] = '(device_id = ? AND device_user_id = ?)';
            $params[] = $m['device_id'];
            $params[] = $m['device_user_id'];
        }
        $params[] = $firstDate . ' 00:00:00';
        $params[] = $lastDate . ' 23:59:59';
        $rows = Db::all('SELECT punch_time FROM attendance_logs WHERE (' . implode(' OR ', $conds) . ') AND punch_time BETWEEN ? AND ? ORDER BY punch_time', $params);
        $out = [];
        foreach ($rows as $r) {
            $out[substr($r['punch_time'], 0, 10)][] = substr($r['punch_time'], 11, 8);
        }
        return $out;
    }

    public static function formatMinutes(?int $min): array
    {
        return $min === null ? ['', ''] : [(string) intdiv($min, 60), (string) ($min % 60)];
    }
}
