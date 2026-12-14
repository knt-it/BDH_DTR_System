<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Overnight (night) shift: starts in the evening and ends the next morning, e.g. 22:00 -> 06:00 with a break at 02:00-03:00.
 *
 * The shift belongs to the date it STARTS on (the "work date"). Its punches run from that evening until the following
 * day: the day's window ends half-way between this shift's end and the next shift's start, so every punch belongs to
 * exactly one work date (see DtrBuilder). Inside the shift, times are handled as "minutes since the work date's 00:00",
 * so 06:00 the next morning is 1800. The printed DTR shows ordinary clock times (06:00) on the work date's row.
 *
 * Same arrival / break / departure rules as the fixed shift: a punch belongs to the scheduled event it is nearest to,
 * a late arrival beyond the grace period and an early departure count as undertime, a missing scheduled punch is incomplete.
 */
final class OvernightShift implements ShiftType
{
    public static function key(): string
    {
        return 'overnight';
    }

    public static function label(): string
    {
        return 'Overnight shift (past midnight)';
    }

    public static function description(): string
    {
        return 'Starts in the evening and ends the next morning (for example 22:00 to 06:00). The whole shift is recorded on the date it starts.';
    }

    public static function fields(): array
    {
        return [
            ['name' => 'start', 'label' => 'Arrival (time in, evening)', 'kind' => 'time', 'default' => '22:00'],
            ['name' => 'break_start', 'label' => 'Break starts (leave empty for no break)', 'kind' => 'time', 'default' => '02:00'],
            ['name' => 'break_end', 'label' => 'Break ends', 'kind' => 'time', 'default' => '03:00'],
            ['name' => 'end', 'label' => 'Departure (time out, next morning)', 'kind' => 'time', 'default' => '06:00'],
        ];
    }

    public static function normalize(array $in): array
    {
        $t = static function (string $k) use ($in): string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                throw new \InvalidArgumentException('Times must look like 22:00 (24-hour).');
            }
            return $v;
        };
        $c = ['start' => $t('start'), 'break_start' => $t('break_start'), 'break_end' => $t('break_end'), 'end' => $t('end')];
        if ($c['start'] === '' || $c['end'] === '') {
            throw new \InvalidArgumentException('Arrival and departure times are required.');
        }
        if (($c['break_start'] === '') !== ($c['break_end'] === '')) {
            throw new \InvalidArgumentException('Enter both the start and the end of the break, or leave both empty.');
        }
        if (PunchRules::minutes($c['end']) >= PunchRules::minutes($c['start'])) {
            throw new \InvalidArgumentException('An overnight shift must end the next day: the departure time has to be earlier than the arrival time (for example 22:00 to 06:00). For a shift inside one day use the standard shift.');
        }
        $ev = self::events($c);                       // unrolled past midnight; the whole shift must fit inside 24 hours
        if (end($ev)['min'] - $ev[0]['min'] >= 1440) {
            throw new \InvalidArgumentException('The times must run in order: arrival, break start, break end, departure, all within 24 hours of the arrival.');
        }
        return $c;
    }

    /**
     * Scheduled events with minutes counted from the work date's midnight (later events roll past 1440 when they cross midnight).
     * @return list<array{col:int,min:int,kind:'in'|'out',raw:string}>
     */
    public static function events(array $c): array
    {
        $seq = [['col' => 0, 'kind' => 'in', 'raw' => $c['start']]];
        if (($c['break_start'] ?? '') !== '' && ($c['break_end'] ?? '') !== '') {
            $seq[] = ['col' => 1, 'kind' => 'out', 'raw' => $c['break_start']];
            $seq[] = ['col' => 2, 'kind' => 'in', 'raw' => $c['break_end']];
        }
        $seq[] = ['col' => 3, 'kind' => 'out', 'raw' => $c['end']];
        $prev = -1;
        foreach ($seq as $i => $e) {
            $m = PunchRules::minutes($e['raw']);
            while ($m <= $prev) {
                $m += 1440;
            }
            $seq[$i]['min'] = $m;
            $prev = $m;
        }
        return $seq;
    }

    /** Minute of the NEXT day at which this shift's window ends and the next work date's window begins. */
    public static function windowSplit(array $c): int
    {
        $ev = self::events($c);
        return intdiv($ev[0]['min'] + end($ev)['min'] - 1440, 2);
    }

    /** 'H:i:s' with an hour that may be 24-47 (next day)  ->  ordinary clock time. */
    public static function clock(?string $t): ?string
    {
        if ($t === null || $t === '') {
            return $t;
        }
        $h = (int) substr($t, 0, 2);
        return $h >= 24 ? sprintf('%02d', $h - 24) . substr($t, 2) : $t;
    }

    /** Minutes since the work date's midnight for a printed clock time, choosing the day that fits the scheduled event best. */
    private static function ext(string $t, int $eventMin): int
    {
        $m = intdiv(PunchRules::seconds($t), 60);
        return abs($m + 1440 - $eventMin) < abs($m - $eventMin) ? $m + 1440 : $m;
    }

    /**
     * Which printed columns of the main line fall on the day AFTER the work date.
     * @param array{0:?string,1:?string,2:?string,3:?string} $line
     * @return list<string> slot names (am_in, am_out, pm_in, pm_out)
     */
    public static function nextDaySlots(array $line, array $shift): array
    {
        $names = ['am_in', 'am_out', 'pm_in', 'pm_out'];
        $out = [];
        foreach (self::events($shift['config']) as $e) {
            $v = $line[$e['col']] ?? null;
            if ($v !== null && $v !== '' && self::ext($v, $e['min']) >= 1440) {
                $out[] = $names[$e['col']];
            }
        }
        return $out;
    }

    public static function process(array $times, array $shift, int $dupWindowMin): DayResult
    {
        $ev = self::events($shift['config']);
        $sorted = PunchRules::normalizeTimes($times);       // hours 24-47 are the next morning, so a plain sort is chronological

        $bucket = array_fill_keys(array_column($ev, 'col'), []);
        foreach ($sorted as $t) {
            $m = PunchRules::seconds($t) / 60;
            $col = $ev[0]['col'];
            for ($i = 1; $i < count($ev); $i++) {
                if ($m >= ($ev[$i - 1]['min'] + $ev[$i]['min']) / 2) {
                    $col = $ev[$i]['col'];
                }
            }
            $bucket[$col][] = $t;
        }
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        $dropped = [];
        foreach ($bucket as $col => $list) {
            [$kept, $drop] = PunchRules::dedupe($list, $dupWindowMin);
            $cols[$col] = array_map([self::class, 'clock'], $kept);
            $dropped = array_merge($dropped, $drop);
        }
        sort($dropped, SORT_STRING);
        $res = new DayResult(PunchRules::stack($cols), array_map([self::class, 'clock'], $dropped));
        $m = self::evaluate($res->lines, $shift);
        $res->workedMin = $m['worked'];
        $res->undertimeMin = $m['under'];
        $res->status = $sorted ? $m['status'] : 'none';
        return $res;
    }

    public static function evaluate(array $lines, array $shift): array
    {
        $grace = (int) $shift['grace_minutes'];
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        foreach ($lines as $line) {
            foreach ($line as $i => $v) {
                if ($v !== null && $v !== '') {
                    $cols[$i][] = $v;
                }
            }
        }
        if (!array_filter($cols)) {
            return ['worked' => null, 'under' => null, 'status' => 'none'];
        }
        $under = 0;
        foreach (self::events($shift['config']) as $e) {
            if (!$cols[$e['col']]) {
                return ['worked' => null, 'under' => null, 'status' => 'incomplete'];
            }
            if ($e['kind'] === 'in') {
                $late = self::ext($cols[$e['col']][0], $e['min']) - $e['min'];
                $under += $late > $grace ? $late : 0;
            } else {
                $under += max(0, $e['min'] - self::ext(end($cols[$e['col']]), $e['min']));
            }
        }
        return ['worked' => null, 'under' => $under, 'status' => $under > 0 ? 'short' : 'ok'];
    }
}
