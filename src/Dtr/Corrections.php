<?php
declare(strict_types=1);

namespace App\Dtr;

use App\Core\Db;
use App\Core\Http;

/** Manual corrections to the PROCESSED DTR. Original attendance_logs are never touched. Every change is audited. */
final class Corrections
{
    public static function setSlot(int $employeeId, string $date, string $slot, ?string $time, string $reason, int $userId): void
    {
        self::guard($employeeId, $date, $slot);
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('A reason is required for every manual correction.');
        }
        $blank = ($time === null || $time === '');
        if (!$blank) {
            if (!Http::isTime($time)) {
                throw new \InvalidArgumentException('Time must be HH:MM (24-hour).');
            }
            $time = strlen($time) === 5 ? $time . ':00' : $time;
        }
        $old = self::currentValue($employeeId, $date, $slot);
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($employeeId, $date, $slot, $time, $blank, $reason, $userId, $old, $now) {
            $exists = Db::value('SELECT id FROM dtr_overrides WHERE employee_id = ? AND work_date = ? AND slot = ?', [$employeeId, $date, $slot]);
            $data = ['new_value' => $blank ? null : $time, 'is_blank' => $blank ? 1 : 0, 'reason' => mb_substr($reason, 0, 255), 'updated_at' => $now];
            if ($exists) {
                Db::update('dtr_overrides', $data, 'id = ?', [$exists]);
            } else {
                Db::insert('dtr_overrides', $data + ['employee_id' => $employeeId, 'work_date' => $date, 'slot' => $slot, 'created_by' => $userId, 'created_at' => $now]);
            }
            Db::insert('dtr_audit', [
                'employee_id' => $employeeId, 'work_date' => $date, 'slot' => $slot, 'action' => $blank ? 'blank' : 'set',
                'old_value' => $old, 'new_value' => $blank ? null : $time, 'reason' => mb_substr($reason, 0, 255),
                'user_id' => $userId, 'ip_address' => Http::ip(), 'created_at' => $now,
            ]);
        });
    }

    /** The swaps offered on the DTR screen: key => [first column, second column, label]. */
    public const SWAPS = [
        'am' => ['am_in', 'am_out', 'A.M. In / Out'],
        'pm' => ['pm_in', 'pm_out', 'P.M. In / Out'],
        'halves' => ['am_out', 'pm_in', 'A.M. Out / P.M. In'],
        'in' => ['am_in', 'pm_in', 'both Arrivals'],
        'out' => ['am_out', 'pm_out', 'both Departures'],
    ];

    /**
     * Exchange what is shown in two columns of one day (a punch made in the wrong terminal mode, or placed in the wrong column).
     * Both columns become manual corrections, each audited with the reason.
     */
    public static function swap(int $employeeId, string $date, string $key, string $reason, int $userId): void
    {
        if (!isset(self::SWAPS[$key])) {
            throw new \InvalidArgumentException('Unknown swap.');
        }
        [$a, $b] = self::SWAPS[$key];
        self::guard($employeeId, $date, $a);
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A reason is required for every manual correction.');
        }
        $va = self::currentValue($employeeId, $date, $a);
        $vb = self::currentValue($employeeId, $date, $b);
        if ($va === null && $vb === null) {
            throw new \InvalidArgumentException('Both columns are empty, so there is nothing to swap.');
        }
        $why = 'Swapped ' . $a . ' and ' . $b . ': ' . trim($reason);
        self::setSlot($employeeId, $date, $a, $vb === null ? null : substr($vb, 0, 8), $why, $userId);
        self::setSlot($employeeId, $date, $b, $va === null ? null : substr($va, 0, 8), $why, $userId);
    }

    /** Remove the manual override so the automatic value applies again. */
    public static function revertSlot(int $employeeId, string $date, string $slot, int $userId): void
    {
        self::guard($employeeId, $date, $slot);
        $old = self::currentValue($employeeId, $date, $slot);
        Db::transaction(function () use ($employeeId, $date, $slot, $userId, $old) {
            if (Db::run('DELETE FROM dtr_overrides WHERE employee_id = ? AND work_date = ? AND slot = ?', [$employeeId, $date, $slot]) > 0) {
                Db::insert('dtr_audit', [
                    'employee_id' => $employeeId, 'work_date' => $date, 'slot' => $slot, 'action' => 'revert',
                    'old_value' => $old, 'new_value' => null, 'reason' => 'Reverted to automatic classification',
                    'user_id' => $userId, 'ip_address' => Http::ip(), 'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
        });
    }

    public static function setRemark(int $employeeId, string $date, string $remark, int $userId): void
    {
        self::guard($employeeId, $date, 'am_in');
        $remark = mb_substr(trim($remark), 0, 60);
        $old = Db::value('SELECT remark FROM dtr_day_remarks WHERE employee_id = ? AND work_date = ?', [$employeeId, $date]);
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($employeeId, $date, $remark, $userId, $old, $now) {
            Db::run('DELETE FROM dtr_day_remarks WHERE employee_id = ? AND work_date = ?', [$employeeId, $date]);
            if ($remark !== '') {
                Db::insert('dtr_day_remarks', ['employee_id' => $employeeId, 'work_date' => $date, 'remark' => $remark, 'updated_by' => $userId, 'updated_at' => $now]);
            }
            Db::insert('dtr_audit', [
                'employee_id' => $employeeId, 'work_date' => $date, 'slot' => 'remark', 'action' => 'remark',
                'old_value' => $old, 'new_value' => $remark === '' ? null : $remark, 'reason' => null,
                'user_id' => $userId, 'ip_address' => Http::ip(), 'created_at' => $now,
            ]);
        });
    }

    /**
     * Remark for the half of the day that has no punches (explains the missing logs). Only on a day worked in the other half;
     * an empty text removes the remark.
     */
    public static function setHalfRemark(int $employeeId, string $date, string $half, string $remark, int $userId): void
    {
        self::guard($employeeId, $date, 'am_in');
        if (!in_array($half, ['am', 'pm'], true)) {
            throw new \InvalidArgumentException('Choose the first half (A.M.) or the second half (P.M.).');
        }
        $remark = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $remark)), 0, 60);
        $old = Db::value('SELECT remark FROM dtr_half_remarks WHERE employee_id = ? AND work_date = ? AND half = ?', [$employeeId, $date, $half]);
        if ($remark !== '') {
            [$y, $m] = [(int) substr($date, 0, 4), (int) substr($date, 5, 2)];
            $row = DtrBuilder::build($employeeId, $y, $m, $date, $date, ['dar' => 'off'])['rows'][(int) substr($date, 8, 2) - 1];
            if (empty($row['half_open'][$half])) {
                $name = $half === 'am' ? 'A.M. (first half)' : 'P.M. (second half)';
                throw new \InvalidArgumentException("A remark can only be added to the $name when that half has no punch logs and the employee worked the other half on $date.");
            }
        } elseif ($old === null || $old === false) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($employeeId, $date, $half, $remark, $userId, $old, $now) {
            Db::run('DELETE FROM dtr_half_remarks WHERE employee_id = ? AND work_date = ? AND half = ?', [$employeeId, $date, $half]);
            if ($remark !== '') {
                Db::insert('dtr_half_remarks', ['employee_id' => $employeeId, 'work_date' => $date, 'half' => $half, 'remark' => $remark, 'updated_by' => $userId, 'updated_at' => $now]);
            }
            Db::insert('dtr_audit', [
                'employee_id' => $employeeId, 'work_date' => $date, 'slot' => 'remark_' . $half, 'action' => 'remark',
                'old_value' => $old === false ? null : $old, 'new_value' => $remark === '' ? null : $remark, 'reason' => null,
                'user_id' => $userId, 'ip_address' => Http::ip(), 'created_at' => $now,
            ]);
        });
    }

    /** Value currently shown in the DTR (after automatic classification + overrides) for audit "old value". */
    private static function currentValue(int $employeeId, string $date, string $slot): ?string
    {
        [$y, $m] = [(int) substr($date, 0, 4), (int) substr($date, 5, 2)];
        $b = DtrBuilder::build($employeeId, $y, $m, $date, $date);
        return $b['rows'][(int) substr($date, 8, 2) - 1][$slot] ?? null;
    }

    private static function guard(int $employeeId, string $date, string $slot): void
    {
        if (!Http::isDate($date)) {
            throw new \InvalidArgumentException('Invalid date.');
        }
        if (!in_array($slot, DtrBuilder::SLOTS, true)) {
            throw new \InvalidArgumentException('Invalid column.');
        }
        if (!Db::value('SELECT id FROM employees WHERE id = ?', [$employeeId])) {
            throw new \InvalidArgumentException('Employee not found.');
        }
    }
}
