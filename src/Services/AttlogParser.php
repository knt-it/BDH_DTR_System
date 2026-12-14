<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Parser for ZKTeco attendance exports ("attlog.dat", "*_attlog.dat", often also .txt / .csv).
 *
 * Standard line layout (whitespace-, tab- or comma-separated, user ids often right-aligned with leading spaces):
 *     UserID  YYYY-MM-DD HH:MM:SS  MachineNo  InOutState  VerifyMode  WorkCode
 *       149   2026-05-01 05:32:19      12          0           1          0
 * Only the first two columns are mandatory. Mixed separators inside one file are accepted
 * (real exports from some firmware mix tabs and spaces).
 */
final class AttlogParser
{
    private const SEP = '[\s,;]+';

    /** @return \Generator<int,array{0:int,1:string,2:?array}> [line number, raw line, parsed row or null] */
    public static function iterate(string $path): \Generator
    {
        $fh = fopen($path, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Cannot read the uploaded file.');
        }
        try {
            $n = 0;
            while (($line = fgets($fh, 4096)) !== false) {
                $n++;
                $line = trim(str_replace("\0", '', $line), " \t\r\n\xEF\xBB\xBF");
                if ($line === '') {
                    continue;
                }
                yield [$n, $line, self::parseLine($line)];
            }
        } finally {
            fclose($fh);
        }
    }

    /** @return ?array{user_id:string,time:string,machine:?int,state:int,verify:int,workcode:?int} */
    public static function parseLine(string $line): ?array
    {
        $line = trim($line);
        $s = self::SEP;
        $re = "/^(\\d{1,24}){$s}(\\d{4})[-\\/](\\d{1,2})[-\\/](\\d{1,2})(?:T|{$s})(\\d{1,2}):(\\d{2}):(\\d{2})(?:{$s}(\\d+))?(?:{$s}(\\d+))?(?:{$s}(\\d+))?(?:{$s}(\\d+))?(?:{$s}\\d+)*$/";
        if (!preg_match($re, $line, $m)) {
            return null;
        }
        [$y, $mo, $d, $h, $mi, $se] = [(int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[7]];
        if ($y < 2000 || $y > 2100 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $se > 59) {
            return null;
        }
        return [
            'user_id'  => ltrim($m[1], '0') ?: '0',
            'time'     => sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $se),
            'machine'  => isset($m[8]) && $m[8] !== '' ? (int) $m[8] : null,
            'state'    => min(255, (int) ($m[9] ?? 0)),
            'verify'   => min(255, (int) ($m[10] ?? 0)),
            'workcode' => isset($m[11]) && $m[11] !== '' ? (int) $m[11] : null,
        ];
    }
}
