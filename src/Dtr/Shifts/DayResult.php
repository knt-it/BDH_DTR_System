<?php
declare(strict_types=1);

namespace App\Dtr\Shifts;

/** Outcome of processing one employee-day under a shift. */
final class DayResult
{
    /**
     * @param list<array{0:?string,1:?string,2:?string,3:?string}> $lines retained punches, one array of the four
     *        columns (A.M. in, A.M. out, P.M. in, P.M. out) per printed line; line 0 is the main line, further lines
     *        hold additional retained punches of the same column, in chronological order
     * @param list<string> $disregarded punches dropped by the duplicate rule (never printed)
     * @param ?int $workedMin minutes worked, where the shift measures it
     * @param ?int $undertimeMin minutes short / late, or null when it cannot be determined
     * @param string $status ok | late | short | incomplete | none | not_required
     */
    public function __construct(
        public array $lines = [],
        public array $disregarded = [],
        public ?int $workedMin = null,
        public ?int $undertimeMin = null,
        public string $status = 'none',
        public bool $punchesRequired = true,
    ) {
    }
}
