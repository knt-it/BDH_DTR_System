<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/** Registry of shift types. Add a class here to introduce a new kind of schedule. */
final class ShiftTypes
{
    /** @var list<class-string<ShiftType>> */
    public const TYPES = [FixedShift::class, FlexibleShift::class, FlexibleOvernightShift::class, OvernightShift::class, NonPunchingShift::class, NonPunchingOvernightShift::class, DeviceRecordsShift::class];

    /** @return class-string<ShiftType>|null */
    public static function get(string $key): ?string
    {
        foreach (self::TYPES as $cls) {
            if ($cls::key() === $key) {
                return $cls;
            }
        }
        return null;
    }

    /** @return array<string,class-string<ShiftType>> key => class */
    public static function all(): array
    {
        $out = [];
        foreach (self::TYPES as $cls) {
            $out[$cls::key()] = $cls;
        }
        return $out;
    }

    /**
     * @param array{type:string,grace_minutes:int,config:array} $shift
     * @param list<string> $times
     */
    public static function process(array $shift, array $times, int $dupWindowMin): DayResult
    {
        $cls = self::get($shift['type']) ?? FixedShift::class;
        return $cls::process($times, $shift, $dupWindowMin);
    }

    /** @return array{worked:?int,under:?int,status:string} */
    public static function evaluate(array $shift, array $lines): array
    {
        $cls = self::get($shift['type']) ?? FixedShift::class;
        return $cls::evaluate($lines, $shift);
    }

    /** Minute of the next day at which a midnight-crossing shift's window ends, or null for an ordinary shift. */
    public static function windowSplit(array $shift): ?int
    {
        $cls = self::get($shift['type']);
        return $cls && method_exists($cls, 'windowSplit') ? $cls::windowSplit($shift['config']) : null;
    }

    /** @return list<string> slot names whose time is on the morning after the work date */
    public static function nextDaySlots(array $shift, array $line): array
    {
        $cls = self::get($shift['type']);
        return $cls && method_exists($cls, 'nextDaySlots') ? $cls::nextDaySlots($line, $shift) : [];
    }
}
