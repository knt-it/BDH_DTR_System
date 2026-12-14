<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/** System-level punch rules shared by every shift type. */
final class PunchRules
{
    public static function seconds(string $hms): int
    {
        $p = array_map('intval', explode(':', $hms));
        return ($p[0] ?? 0) * 3600 + ($p[1] ?? 0) * 60 + ($p[2] ?? 0);
    }

    /** 'H:i' or 'H:i:s' -> minutes since midnight. */
    public static function minutes(string $t): int
    {
        return intdiv(self::seconds(strlen($t) === 5 ? $t . ':00' : $t), 60);
    }

    /** @return list<string> distinct, sorted 'H:i:s' (the same second seen on two devices is one punch) */
    public static function normalizeTimes(array $times): array
    {
        $times = array_map(static fn(string $t): string => strlen($t) > 8 ? substr($t, 11, 8) : $t, $times);
        $times = array_values(array_unique($times));
        sort($times, SORT_STRING);
        return $times;
    }

    /**
     * Duplicate rule: of punches of the same kind, the first one is kept; a following punch that is no more than
     * $windowMin minutes after it is disregarded. A punch more than $windowMin minutes after the kept one is kept too
     * and becomes the new reference.
     * @param list<string> $sorted sorted 'H:i:s'
     * @return array{0:list<string>,1:list<string>} [kept, disregarded]
     */
    public static function dedupe(array $sorted, int $windowMin): array
    {
        $kept = [];
        $dropped = [];
        $anchor = null;
        foreach ($sorted as $t) {
            $s = self::seconds($t);
            if ($anchor !== null && $s - $anchor <= $windowMin * 60) {
                $dropped[] = $t;
                continue;
            }
            $kept[] = $t;
            $anchor = $s;
        }
        return [$kept, $dropped];
    }

    /**
     * Stacks per-column punch lists into printed lines.
     * @param array<int,list<string>> $cols column index 0..3 => punches in order
     * @return list<array{0:?string,1:?string,2:?string,3:?string}>
     */
    public static function stack(array $cols): array
    {
        $n = max(1, ...array_map('count', $cols + [0 => [], 1 => [], 2 => [], 3 => []]));
        $lines = [];
        for ($k = 0; $k < $n; $k++) {
            $lines[] = [$cols[0][$k] ?? null, $cols[1][$k] ?? null, $cols[2][$k] ?? null, $cols[3][$k] ?? null];
        }
        return $lines;
    }

    /** Seconds -> 'HH:MM:SS' where the hour may be 24-47 (the morning after the work date). */
    public static function extString(int $sec): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
    }

    /** 'H:i:s' possibly with hour 24-47  ->  ordinary clock time. */
    public static function clock(?string $t): ?string
    {
        if ($t === null || $t === '') {
            return $t;
        }
        $h = (int) substr($t, 0, 2);
        return $h >= 24 ? sprintf('%02d', $h - 24) . substr($t, 2) : $t;
    }

    /**
     * Printed clock times of a shift that crosses midnight -> times counted from the work date (a time earlier than the one
     * before it, in chronological grid order, is the next morning). Shape of $lines is kept.
     * @return list<array{0:?string,1:?string,2:?string,3:?string}>
     */
    public static function unroll(array $lines): array
    {
        $prev = -1;
        $out = [];
        foreach ($lines as $line) {
            $row = [null, null, null, null];
            foreach ($line as $i => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $sec = self::seconds($v);
                while ($sec < $prev) {
                    $sec += 86400;
                }
                $prev = $sec;
                $row[$i] = self::extString($sec);
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Slot names of the main line that fall on the day after the work date (after unrolling). */
    public static function nextDaySlotsOf(array $line): array
    {
        $names = ['am_in', 'am_out', 'pm_in', 'pm_out'];
        $res = [];
        foreach (self::unroll([$line])[0] as $i => $v) {
            if ($v !== null && (int) substr($v, 0, 2) >= 24) {
                $res[] = $names[$i];
            }
        }
        return $res;
    }

    /** Minute of the next day where a midnight-crossing shift's window ends: halfway between its latest end and the next day's earliest start. */
    public static function splitMinute(string $earliestStart, string $latestEnd): int
    {
        return intdiv(self::minutes($earliestStart) + self::minutes($latestEnd) + 1440 - 1440, 2);
    }
}
