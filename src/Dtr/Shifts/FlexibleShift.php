<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Flexible shift: no fixed arrival or departure; the employee must render a number of hours per day.
 *
 * ZERO unpaid break (break_minutes = 0): only the minimum hours are checked (last punch - first punch); the four punches are not
 * required. It is short only if the hours are not met, incomplete only if there is no second punch.
 *
 * WITH an unpaid break: the in/out punches must be complete (an even number) AND the hours must be met.
 * Punches (after the duplicate rule) are paired in order: 1st = in, 2nd = out, 3rd = in, 4th = out ...
 * Hours worked = sum of the in/out pairs. If the day has a single in/out pair that is at least `break_after_hours`
 * long (nobody punches for lunch), `break_minutes` is deducted automatically as the unpaid break.
 * The day is compliant once hours worked >= required hours; otherwise the shortfall is the day's undertime.
 */
final class FlexibleShift implements ShiftType
{
    public static function key(): string
    {
        return 'flexible';
    }

    public static function label(): string
    {
        return 'Flexible shift';
    }

    public static function description(): string
    {
        return 'No fixed times: the employee must complete the required hours each day.';
    }

    public static function fields(): array
    {
        return [
            ['name' => 'required_hours', 'label' => 'Required working hours per day', 'kind' => 'number', 'default' => 8, 'min' => 1, 'max' => 24, 'step' => '0.25'],
            ['name' => 'break_minutes', 'label' => 'Unpaid break deducted automatically (minutes)', 'kind' => 'number', 'default' => 60, 'min' => 0, 'max' => 240, 'step' => '1', 'help' => '0 = no unpaid break: only the minimum hours are checked and the four punches are not required. Above 0: used when the day has one in/out pair (no break punches).'],
            ['name' => 'break_after_hours', 'label' => '...if that pair is at least this many hours long', 'kind' => 'number', 'default' => 5, 'min' => 1, 'max' => 24, 'step' => '0.25'],
        ];
    }

    public static function normalize(array $in): array
    {
        $req = (float) ($in['required_hours'] ?? 0);
        $brk = (int) ($in['break_minutes'] ?? 0);
        $after = (float) ($in['break_after_hours'] ?? 5);
        if ($req < 1 || $req > 24) {
            throw new \InvalidArgumentException('Required hours per day must be between 1 and 24.');
        }
        if ($brk < 0 || $brk > 240) {
            throw new \InvalidArgumentException('The automatic break must be between 0 and 240 minutes.');
        }
        if ($after < 1 || $after > 24) {
            throw new \InvalidArgumentException('"At least this many hours" must be between 1 and 24.');
        }
        return ['required_hours' => $req, 'break_minutes' => $brk, 'break_after_hours' => $after];
    }

    public static function process(array $times, array $shift, int $dupWindowMin): DayResult
    {
        $c = $shift['config'];
        [$kept, $dropped] = PunchRules::dedupe(PunchRules::normalizeTimes($times), $dupWindowMin);
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        if ((int) $c['break_minutes'] === 0 && $kept) {
            // No unpaid break: the first punch is the arrival, the last one the departure (so a plain in/out day fills
            // A.M. In and P.M. Out and counts as a whole day); any punches between them are paid, in-between punches.
            $cols[0][] = $kept[0];
            if (count($kept) > 1) {
                $cols[3][] = $kept[count($kept) - 1];
            }
            foreach (array_slice($kept, 1, max(0, count($kept) - 2)) as $i => $t) {
                $cols[1 + ($i % 2)][] = $t;
            }
        } else {
            foreach ($kept as $i => $t) {
                $cols[$i % 4][] = $t;
            }
        }
        $res = new DayResult(PunchRules::stack($cols), $dropped);
        $m = self::evaluate($res->lines, $shift);
        $res->workedMin = $m['worked'];
        $res->undertimeMin = $m['under'];
        $res->status = $kept ? $m['status'] : 'none';
        return $res;
    }

    public static function evaluate(array $lines, array $shift): array
    {
        $c = $shift['config'];
        if ((int) $c['break_minutes'] === 0) {
            // Zero unpaid break: only the hours matter. Any two punches (first in, last out) are enough; the break
            // punches are not required, and time between them is paid. Short/incomplete only if the minimum is not met.
            $all = [];
            foreach ($lines as $line) {
                foreach ($line as $v) {
                    if ($v !== null && $v !== '') {
                        $all[] = $v;
                    }
                }
            }
            if (!$all) {
                return ['worked' => null, 'under' => null, 'status' => 'none'];
            }
            sort($all, SORT_STRING);
            if (count($all) < 2) {
                return ['worked' => null, 'under' => null, 'status' => 'incomplete'];   // no departure (or no arrival): hours cannot be reached
            }
            $worked = max(0, intdiv(PunchRules::seconds(end($all)) - PunchRules::seconds($all[0]), 60));
            $under = max(0, (int) round((float) $c['required_hours'] * 60) - $worked);
            return ['worked' => $worked, 'under' => $under, 'status' => $under > 0 ? 'short' : 'ok'];
        }
        $seq = [];                                   // chronological: line by line, column by column
        foreach ($lines as $line) {
            foreach ($line as $v) {
                $seq[] = ($v === null || $v === '') ? null : $v;
            }
        }
        while ($seq && end($seq) === null) {
            array_pop($seq);
        }
        if (!$seq) {
            return ['worked' => null, 'under' => null, 'status' => 'none'];
        }
        if (count($seq) % 2 === 1 || in_array(null, $seq, true)) {
            return ['worked' => null, 'under' => null, 'status' => 'incomplete'];   // an arrival or departure is missing
        }
        $worked = 0;
        for ($i = 0; $i + 1 < count($seq); $i += 2) {
            $worked += max(0, intdiv(PunchRules::seconds($seq[$i + 1]) - PunchRules::seconds($seq[$i]), 60));
        }
        if (count($seq) === 2 && (int) $c['break_minutes'] > 0 && $worked >= (float) $c['break_after_hours'] * 60) {
            $worked = max(0, $worked - (int) $c['break_minutes']);
        }
        $under = max(0, (int) round((float) $c['required_hours'] * 60) - $worked);
        return ['worked' => $worked, 'under' => $under, 'status' => $under > 0 ? 'short' : 'ok'];
    }
}
