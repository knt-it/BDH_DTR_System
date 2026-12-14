<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/**
 * Standard / fixed shift: expected arrival, departure and (optionally) one unpaid break.
 *
 * Punch kind is decided by the schedule, not by the terminal's In/Out label (which staff often get wrong):
 * each punch belongs to the scheduled event it is closest to - the boundary between two events is their midpoint.
 * Several punches in the same event are "multiple clock-ins / clock-outs": the duplicate rule applies.
 *
 * Late rule: an arrival (start of shift, return from break) up to grace_minutes after the schedule is on time.
 * Later than that, the whole delay since the scheduled time counts as undertime. Early departures count in full.
 */
final class FixedShift implements ShiftType
{
    public static function key(): string
    {
        return 'fixed';
    }

    public static function label(): string
    {
        return 'Standard / fixed shift';
    }

    public static function description(): string
    {
        return 'Fixed arrival and departure times with an optional unpaid break. A grace period applies to arrivals.';
    }

    public static function fields(): array
    {
        return [
            ['name' => 'start', 'label' => 'Arrival (time in)', 'kind' => 'time', 'default' => '08:00'],
            ['name' => 'break_start', 'label' => 'Break starts (leave empty for no break)', 'kind' => 'time', 'default' => '12:00'],
            ['name' => 'break_end', 'label' => 'Break ends', 'kind' => 'time', 'default' => '13:00'],
            ['name' => 'end', 'label' => 'Departure (time out)', 'kind' => 'time', 'default' => '17:00'],
        ];
    }

    public static function normalize(array $in): array
    {
        $t = static function (string $k) use ($in): string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                throw new \InvalidArgumentException('Times must look like 08:00 (24-hour).');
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
        $seq = $c['break_start'] === '' ? [$c['start'], $c['end']] : [$c['start'], $c['break_start'], $c['break_end'], $c['end']];
        for ($i = 1; $i < count($seq); $i++) {
            if (PunchRules::minutes($seq[$i]) <= PunchRules::minutes($seq[$i - 1])) {
                throw new \InvalidArgumentException('The times must run in order: arrival, break start, break end, departure (a shift cannot pass midnight).');
            }
        }
        return $c;
    }

    /** @return array<int,array{col:int,min:int,kind:'in'|'out'}> scheduled events in order */
    public static function events(array $c): array
    {
        $ev = [['col' => 0, 'min' => PunchRules::minutes($c['start']), 'kind' => 'in']];
        if (($c['break_start'] ?? '') !== '' && ($c['break_end'] ?? '') !== '') {
            $ev[] = ['col' => 1, 'min' => PunchRules::minutes($c['break_start']), 'kind' => 'out'];
            $ev[] = ['col' => 2, 'min' => PunchRules::minutes($c['break_end']), 'kind' => 'in'];
        }
        $ev[] = ['col' => 3, 'min' => PunchRules::minutes($c['end']), 'kind' => 'out'];
        return $ev;
    }

    public static function process(array $times, array $shift, int $dupWindowMin): DayResult
    {
        $c = $shift['config'];
        $grace = (int) $shift['grace_minutes'];
        $ev = self::events($c);
        $sorted = PunchRules::normalizeTimes($times);

        // 1. assign every punch to the nearest scheduled event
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
        // 2. duplicate rule inside each event
        $cols = [0 => [], 1 => [], 2 => [], 3 => []];
        $dropped = [];
        foreach ($bucket as $col => $list) {
            [$kept, $drop] = PunchRules::dedupe($list, $dupWindowMin);
            $cols[$col] = $kept;
            $dropped = array_merge($dropped, $drop);
        }
        sort($dropped, SORT_STRING);

        $res = new DayResult(PunchRules::stack($cols), $dropped);
        $m = self::evaluate($res->lines, $shift);
        $res->workedMin = $m['worked'];
        $res->undertimeMin = $m['under'];
        $res->status = $sorted ? $m['status'] : 'none';
        return $res;
    }

    public static function evaluate(array $lines, array $shift): array
    {
        $c = $shift['config'];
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
        foreach (self::events($c) as $e) {
            if (!$cols[$e['col']]) {
                return ['worked' => null, 'under' => null, 'status' => 'incomplete'];   // a scheduled punch is missing
            }
            if ($e['kind'] === 'in') {
                $late = intdiv(PunchRules::seconds($cols[$e['col']][0]), 60) - $e['min'];   // the first punch is the official arrival
                $under += $late > $grace ? $late : 0;
            } else {
                $under += max(0, $e['min'] - intdiv(PunchRules::seconds(end($cols[$e['col']])), 60));   // the last one is the departure
            }
        }
        return ['worked' => null, 'under' => $under, 'status' => $under > 0 ? 'short' : 'ok'];
    }
}
