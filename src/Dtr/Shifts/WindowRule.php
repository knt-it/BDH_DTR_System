<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/** The "earliest start / latest end" window shared by the midnight shifts that have no fixed times. */
final class WindowRule
{
    /** @return array{window_start:string,window_end:string} */
    public static function normalize(array $in): array
    {
        $a = trim((string) ($in['window_start'] ?? ''));
        $b = trim((string) ($in['window_end'] ?? ''));
        foreach ([$a, $b] as $v) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                throw new \InvalidArgumentException('Enter the earliest start and the latest end as times like 18:00 and 10:00.');
            }
        }
        if (PunchRules::minutes($b) >= PunchRules::minutes($a)) {
            throw new \InvalidArgumentException('A midnight shift ends the next morning: the latest end must be earlier than the earliest start (for example start 18:00, end 10:00).');
        }
        return ['window_start' => $a, 'window_end' => $b];
    }
}
