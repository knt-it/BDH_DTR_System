<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * One kind of shift schedule. To add a new kind (night shift, rotating, compressed week ...):
 *   1. write a class implementing this interface,
 *   2. add it to ShiftTypes::TYPES.
 * Nothing else changes: the shift form, validation, attendance processing and both DTR templates are driven by it.
 */
interface ShiftType
{
    /** Stable identifier stored in shifts.type. */
    public static function key(): string;

    public static function label(): string;

    public static function description(): string;

    /**
     * Form fields for the type-specific settings.
     * @return list<array{name:string,label:string,kind:'time'|'number'|'text'|'bool',default:mixed,help?:string,min?:int,max?:int,step?:string}>
     */
    public static function fields(): array;

    /**
     * Validates and cleans the submitted settings. Returns the array stored as JSON in shifts.config.
     * @throws \InvalidArgumentException with a message fit for the user
     */
    public static function normalize(array $input): array;

    /**
     * Processes ONE employee-day.
     * @param list<string> $times  all punches of the day ('H:i:s'), any order, may contain duplicates
     * @param array{grace_minutes:int,config:array} $shift
     * @param int $dupWindowMin  punches of the same kind closer than this to the first one are disregarded
     */
    public static function process(array $times, array $shift, int $dupWindowMin): DayResult;

    /**
     * Measures a day from its FINAL printed grid (after any manual correction): hours worked, undertime, status.
     * @param list<array{0:?string,1:?string,2:?string,3:?string}> $lines
     * @return array{worked:?int,under:?int,status:string}
     */
    public static function evaluate(array $lines, array $shift): array;
}
