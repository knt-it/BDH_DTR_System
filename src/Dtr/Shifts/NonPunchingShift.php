<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Non-punching shift: the employee is not required to record attendance. Nothing is measured, no lateness or
 * undertime is ever produced, and a day without punches is simply left blank (it is not an absence).
 * Any punches that do exist are still shown, in order, so nothing recorded is hidden.
 */
final class NonPunchingShift implements ShiftType
{
    public static function key(): string
    {
        return 'non_punching';
    }

    public static function label(): string
    {
        return 'Non-punching';
    }

    public static function description(): string
    {
        return 'For employees who are not required to clock in or out. No lateness or undertime is computed.';
    }

    public static function fields(): array
    {
        return [];
    }

    public static function normalize(array $in): array
    {
        return [];
    }

    public static function process(array $times, array $shift, int $dupWindowMin): DayResult
    {
        [$kept, $dropped] = PunchRules::dedupe(PunchRules::normalizeTimes($times), $dupWindowMin);
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        foreach ($kept as $i => $t) {
            $cols[$i % 4][] = $t;
        }
        return new DayResult(PunchRules::stack($cols), $dropped, null, null, 'not_required', false);
    }

    public static function evaluate(array $lines, array $shift): array
    {
        return ['worked' => null, 'under' => null, 'status' => 'not_required'];
    }
}
