<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Device-based punch records: the DTR is a direct picture of what the biometric terminal recorded.
 *
 * - Nothing is generated, adjusted, merged or dropped: every punch is shown at its original time (even punches seconds
 *   apart), no lateness or undertime is computed, and a blank day is not an absence (like the non-punching shift).
 * - Each punch is filed by what the terminal says it is (check-in / check-out) and by the part of the day it falls in:
 *     check-in  before 12:00  -> A.M. In      check-in  from 12:00  -> P.M. In
 *     check-out before 12:00  -> A.M. Out     check-out from 12:00  -> P.M. Out
 *   except that a check-out between 12:00 and 12:59 that follows a morning check-in, with no morning check-out yet and no
 *   afternoon check-in yet, is the lunch check-out and goes to A.M. Out.
 * - Several punches of the same kind in the same part of the day all stay, one under the other in time order
 *   (a second check-out at 11:00 PM is printed directly under the first one at 9:00 PM).
 * - If the terminal gave no usable in/out state, the punches alternate in, out, in, out in time order.
 *
 * Terminal states: 0 check-in, 3 break-in, 4 overtime-in count as "in"; 1 check-out, 2 break-out, 5 overtime-out as "out".
 * DtrBuilder hands the states over in $shift['states'] (time => state).
 */
final class DeviceRecordsShift implements ShiftType
{
    private const IN_STATES = [0, 3, 4];
    private const OUT_STATES = [1, 2, 5];

    public static function key(): string
    {
        return 'device_records';
    }

    public static function label(): string
    {
        return 'Device punch records';
    }

    public static function description(): string
    {
        return 'Shows the employee\'s actual punches from the biometric terminal exactly as recorded: nothing is generated or adjusted, every extra punch is kept. No lateness or undertime is computed.';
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
        $times = array_map(static fn(string $t): string => strlen($t) > 8 ? substr($t, 11, 8) : $t, $times);
        sort($times, SORT_STRING);
        $states = $shift['states'] ?? [];
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        $lastWasIn = false;
        foreach ($times as $t) {
            $st = $states[$t] ?? null;
            if ($st !== null && in_array((int) $st, self::IN_STATES, true)) {
                $in = true;
            } elseif ($st !== null && in_array((int) $st, self::OUT_STATES, true)) {
                $in = false;
            } else {
                $in = !$lastWasIn;                    // no usable state: alternate in / out
            }
            $lastWasIn = $in;
            $sec = PunchRules::seconds($t);
            if ($in) {
                $col = $sec < 43200 ? 0 : 2;
            } elseif ($sec < 43200) {
                $col = 1;
            } elseif ($sec < 46800 && $cols[0] && !$cols[1] && !$cols[2]) {
                $col = 1;                             // lunch check-out around noon
            } else {
                $col = 3;
            }
            $cols[$col][] = $t;
        }
        return new DayResult(PunchRules::stack($cols), [], null, null, 'not_required', false);
    }

    public static function evaluate(array $lines, array $shift): array
    {
        return ['worked' => null, 'under' => null, 'status' => 'not_required'];
    }
}
