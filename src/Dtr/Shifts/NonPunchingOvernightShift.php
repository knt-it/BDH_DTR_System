<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Non-punching MIDNIGHT shift: like the non-punching shift (nothing is measured, a blank day is not an absence) for staff
 * whose working night runs past midnight. Any punches that do exist are still shown, filed under the date the night started.
 */
final class NonPunchingOvernightShift implements ShiftType
{
    public static function key(): string
    {
        return 'non_punching_overnight';
    }

    public static function label(): string
    {
        return 'Non-punching midnight shift';
    }

    public static function description(): string
    {
        return 'For night staff who are not required to clock in or out. No lateness or undertime; any punches are shown on the date the night started.';
    }

    public static function fields(): array
    {
        return [
            ['name' => 'window_start', 'label' => 'Earliest time a night starts (evening)', 'kind' => 'time', 'default' => '18:00', 'help' => 'Only used to decide which night a punch belongs to.'],
            ['name' => 'window_end', 'label' => 'Latest time a night ends (next morning)', 'kind' => 'time', 'default' => '10:00'],
        ];
    }

    public static function normalize(array $in): array
    {
        return WindowRule::normalize($in);
    }

    public static function windowSplit(array $c): int
    {
        return PunchRules::splitMinute($c['window_start'], $c['window_end']);
    }

    public static function nextDaySlots(array $line, array $shift): array
    {
        return PunchRules::nextDaySlotsOf($line);
    }

    public static function process(array $times, array $shift, int $dupWindowMin): DayResult
    {
        $res = NonPunchingShift::process($times, $shift, $dupWindowMin);
        $res->lines = array_map(static fn(array $l): array => array_map([PunchRules::class, 'clock'], $l), $res->lines);
        $res->disregarded = array_map([PunchRules::class, 'clock'], $res->disregarded);
        return $res;
    }

    public static function evaluate(array $lines, array $shift): array
    {
        return ['worked' => null, 'under' => null, 'status' => 'not_required'];
    }
}
