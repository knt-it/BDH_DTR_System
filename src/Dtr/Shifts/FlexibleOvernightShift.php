<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Flexible MIDNIGHT shift: no fixed times, the employee works a number of hours that may run past midnight (a night crew
 * that comes in at some point in the evening and leaves in the morning). Same hours rules as the flexible shift
 * (zero unpaid break: only the hours count; with a break: punches complete AND hours met).
 *
 * The shift is recorded on the date it starts. "Earliest start" and "latest end" only tell the system which punches belong
 * to which night: the window of a date ends half-way between its latest end and the next date's earliest start.
 */
final class FlexibleOvernightShift implements ShiftType
{
    public static function key(): string
    {
        return 'flexible_overnight';
    }

    public static function label(): string
    {
        return 'Flexible midnight shift';
    }

    public static function description(): string
    {
        return 'No fixed times; the required hours are worked in the evening and past midnight. Recorded on the date the shift starts.';
    }

    public static function fields(): array
    {
        return array_merge(FlexibleShift::fields(), [
            ['name' => 'window_start', 'label' => 'Earliest time a shift starts (evening)', 'kind' => 'time', 'default' => '18:00', 'help' => 'Only used to decide which night a punch belongs to.'],
            ['name' => 'window_end', 'label' => 'Latest time a shift ends (next morning)', 'kind' => 'time', 'default' => '10:00'],
        ]);
    }

    public static function normalize(array $in): array
    {
        $c = FlexibleShift::normalize($in);
        return $c + WindowRule::normalize($in);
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
        $res = FlexibleShift::process($times, $shift, $dupWindowMin);   // hours 24-47 sort and subtract correctly
        $res->lines = array_map(static fn(array $l): array => array_map([PunchRules::class, 'clock'], $l), $res->lines);
        $res->disregarded = array_map([PunchRules::class, 'clock'], $res->disregarded);
        return $res;
    }

    public static function evaluate(array $lines, array $shift): array
    {
        return FlexibleShift::evaluate(PunchRules::unroll($lines), $shift);
    }
}
