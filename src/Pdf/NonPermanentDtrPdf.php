<?php
declare(strict_types=1);

namespace App\Pdf;

use App\Core\Config;
use App\Services\EmployeeService;

/**
 * DTR form for non-permanent employees (layout follows "Sample Non-Permanent Employee DTR Form.pdf"):
 * one portrait page per employee with the daily time record on the left (day, A.M. / P.M. arrival and departure,
 * undertime columns) and an accomplishment report on the right, a "Total: n days" line, the certification,
 * the employee's signature and the verified / approved lines.
 *
 * The undertime columns are part of the form but are always left empty: undertime is never printed.
 * Geometry is expressed for a US Letter page (the sample) and scaled to the chosen paper.
 */
final class NonPermanentDtrPdf
{
    private const REF_W = 215.9;   // mm, Letter
    private const REF_H = 279.4;

    public static function page(PdfWriter $p, array $b, float $pw, float $ph): void
    {
        $sx = $pw / self::REF_W;
        $sy = $ph / self::REF_H;
        $X = static fn(float $mm): float => $mm * $sx;
        $Y = static fn(float $mm): float => $mm * $sy;
        $fs = 7.0;                                                   // pt, table text

        $emp = $b['employee'];
        $fmt = static function (?string $t): string {
            if ($t === null || $t === '') {
                return '';
            }
            $d = \DateTimeImmutable::createFromFormat('H:i:s', strlen($t) === 5 ? $t . ':00' : $t);
            return $d ? $d->format('g:i A') : $t;
        };

        // ---------------- heading
        $left = $X(17.8);
        $right = $X(198.0);
        $p->text($X(62), $Y(20.0), 'DAILY TIME RECORD', 10, 'B', 'C');
        $p->text($left, $Y(28.4), 'NAME:', 7.5);
        $nameX1 = $X(38.7);
        $nameX2 = $X(105.5);
        $p->line($nameX1, $Y(29.2), $nameX2, $Y(29.2), 0.2);
        $p->fitText(($nameX1 + $nameX2) / 2, $Y(28.4), EmployeeService::displayName($emp, false), $nameX2 - $nameX1 - 2, 8, '', 'C', 5.5);
        $p->text($left, $Y(32.7), 'for the month of', 7.5);
        $mx1 = $X(53.4);
        $mx2 = $X(93.7);
        $p->line($mx1, $Y(33.4), $mx2, $Y(33.4), 0.2);
        $p->fitText(($mx1 + $mx2) / 2, $Y(32.7), self::periodLabel($b), $mx2 - $mx1 - 1, 8, '', 'C', 5.5);

        // ---------------- table geometry
        $tTop = $Y(34.3 + 0.9);                                       // header block top
        $hdrH = $Y(9.2);
        $bodyTop = $tTop + $hdrH;
        $bodyBottom = $Y(214.0);
        $lx = [$left, $X(26.0), $X(39.7), $X(53.4), $X(66.7), $X(80.0), $X(93.2), $X(106.0)];   // left table column edges
        $rx = [$X(108.6), $X(116.2), $right];                          // right table: DAY | WORK ACCOMPLISHED
        $units = 0;
        foreach ($b['rows'] as $r) {
            $units += count($r['lines']);
        }
        $rowH = ($bodyBottom - $bodyTop) / max(1, $units);
        $fs = max(4.8, min($fs, $rowH * 2.2));

        // header: left table
        $p->rect($lx[0], $tTop, $lx[7] - $lx[0], $bodyBottom - $tTop, 0.3);
        $p->line($lx[0], $bodyTop, $lx[7], $bodyTop, 0.3);
        $p->text(($lx[0] + $lx[1]) / 2, $tTop + $hdrH / 2 + 0.9, 'DAY', 7.5, 'B', 'C');
        $p->text(($lx[1] + $lx[3]) / 2, $tTop + $hdrH * 0.34, 'A.M.', 7.5, 'B', 'C');
        $p->text(($lx[3] + $lx[5]) / 2, $tTop + $hdrH * 0.34, 'P.M.', 7.5, 'B', 'C');
        $p->text(($lx[5] + $lx[7]) / 2, $tTop + $hdrH * 0.34, 'UNDERTIME', 7, 'B', 'C');
        $p->line($lx[1], $tTop + $hdrH / 2, $lx[7], $tTop + $hdrH / 2, 0.2);
        foreach (['Arrival', 'Departure', 'Arrival', 'Departure', 'Hrs.', 'Min.'] as $i => $t) {
            $p->text(($lx[$i + 1] + $lx[$i + 2]) / 2, $bodyTop - $hdrH * 0.13, $t, 5.8, 'B', 'C');
        }
        foreach ([1, 5] as $i) {
            $p->line($lx[$i], $tTop, $lx[$i], $bodyBottom, 0.3);
        }
        $p->line($lx[6], $tTop + $hdrH / 2, $lx[6], $bodyBottom, 0.15);
        foreach ([2, 3, 4] as $i) {                                    // header part; body part is drawn per row (merged rows skip it)
            $p->line($lx[$i], $tTop + ($i === 3 ? 0 : $hdrH / 2), $lx[$i], $bodyTop, $i === 3 ? 0.3 : 0.15);
        }

        // header: right table
        $p->text(($rx[0] + $rx[2]) / 2, $tTop + $hdrH * 0.42, 'ACCOMPLISHMENT REPORT', 9, 'B', 'C');
        $rTop = $tTop + $hdrH / 2 + 0.2;
        $p->rect($rx[0], $rTop, $rx[2] - $rx[0], $bodyBottom - $rTop, 0.3);
        $p->line($rx[0], $bodyTop, $rx[2], $bodyTop, 0.3);
        $p->line($rx[1], $rTop, $rx[1], $bodyBottom, 0.3);
        $hy = ($rTop + $bodyTop) / 2 + 0.9;
        $p->text(($rx[0] + $rx[1]) / 2, $hy, 'DAY', 6.5, 'B', 'C');
        $p->text(($rx[1] + $rx[2]) / 2, $hy, 'WORK ACCOMPLISHED', 6.8, 'B', 'C');

        // ---------------- body
        $mark = (bool) Config::get('dtr.mark_weekends', true);
        $y = $bodyTop;
        foreach ($b['rows'] as $r) {
            $lines = $r['lines'];
            $has = (bool) array_filter($lines[0], static fn($v) => $v !== null) || count($lines) > 1;
            $groupH = $rowH * count($lines);
            $first = $y;
            foreach ($lines as $li => $ln) {
                $base = $y + $rowH / 2 + $fs * 0.35 / 2.835;
                $merged = false;
                if ($r['in_range']) {
                    if ($li === 0 && !$has && ($r['remark'] || ($mark && $r['dow'] >= 6))) {
                        $merged = true;
                        $txt = $r['remark'] ?: ($r['dow'] === 6 ? 'SATURDAY' : 'SUNDAY');
                        $p->fitText(($lx[1] + $lx[5]) / 2, $base, mb_strtoupper($txt, 'UTF-8'), $lx[5] - $lx[1] - 2, $fs, '', 'C');
                    } else {
                        foreach ($ln as $i => $t) {
                            if ($li === 0 && isset($r['half_remarks'][$i < 2 ? 'am' : 'pm'])) {
                                continue;                                   // that half carries a remark instead
                            }
                            $p->text(($lx[$i + 1] + $lx[$i + 2]) / 2, $base, $fmt($t), $fs, '', 'C');
                        }
                        foreach (['am' => 1, 'pm' => 3] as $hf => $c0) {
                            if ($li === 0 && isset($r['half_remarks'][$hf])) {
                                $p->fitText(($lx[$c0] + $lx[$c0 + 2]) / 2, $base, mb_strtoupper($r['half_remarks'][$hf], 'UTF-8'), $lx[$c0 + 2] - $lx[$c0] - 1.6, $fs, '', 'C');
                            }
                        }
                    }
                }
                if (!$merged) {
                    foreach ([2, 3, 4] as $i) {
                        if ($li === 0 && $r['in_range'] && (($i === 2 && isset($r['half_remarks']['am'])) || ($i === 4 && isset($r['half_remarks']['pm'])))) {
                            continue;                                       // no divider inside a remark that spans the half
                        }
                        $p->line($lx[$i], $y, $lx[$i], $y + $rowH, $i === 3 ? 0.3 : 0.15);
                    }
                }
                if ($li > 0) {
                    $p->line($lx[1], $y, $lx[5], $y, 0.08);          // light line between stacked punches of one day
                }
                $y += $rowH;
            }
            $p->text(($lx[0] + $lx[1]) / 2, $first + $rowH / 2 + $fs * 0.35 / 2.835, (string) $r['day'], $fs, '', 'C');
            $p->text(($rx[0] + $rx[1]) / 2, $first + $rowH / 2 + $fs * 0.35 / 2.835, (string) $r['day'], $fs, '', 'C');
            if (!empty($r['accomplishments']) && $r['in_range']) {
                self::accomplishment($p, $r['accomplishments'], $rx[1] + $X(1.0), $rx[2] - $X(1.0), $first, $groupH);
            }
            if ($y < $bodyBottom - 0.01) {
                $p->line($lx[0], $y, $lx[7], $y, 0.15);
                $p->line($rx[0], $y, $rx[2], $y, 0.15);
            }
        }

        // ---------------- footer
        $fy = $bodyBottom + $Y(4.2);
        $p->text($X(22.9), $fy, 'Total:', 6.8);
        $p->text($X(40.5), $fy, \App\Dtr\DtrBuilder::formatDays((float) $b['days_present']) . ((float) $b['days_present'] === 1.0 ? ' day' : ' days'), 7.5, 'B');
        $p->line($X(39.5), $fy + 0.7, $X(54.5), $fy + 0.7, 0.2);
        $cert = 'I certify on my honor that the above is a true and correct report of the hours work performed, record of which was made daily at the time of arrival and at departure from office.';
        $cy = $fy + $Y(4.2);
        foreach (self::wrap($p, $cert, $X(88.0), 6.8) as $l) {
            $p->text($X(20.0), $cy, $l, 6.8);
            $cy += $Y(3.6);
        }
        $sigY = $Y(243.5);
        $p->line($X(26.0), $sigY, $X(93.2), $sigY, 0.25);
        $p->text($X(59.6), $sigY + $Y(3.4), "Employee's Signature", 6.8, '', 'C');

        $vx = $X(115.0);
        $p->text($vx, $fy + $Y(4.2), (string) Config::get('dtr.np_verified_by_label', 'Verified by:'), 6.8);
        $p->line($X(139.5), $fy + $Y(5.0), $right, $fy + $Y(5.0), 0.25);
        $ay = $Y(240.0);
        $p->text($vx, $ay, 'Approved by:', 6.8);
        $p->line($X(139.5), $ay + 0.8, $right, $ay + 0.8, 0.25);
        $mid = ($X(139.5) + $right) / 2;
        $p->fitText($mid, $ay, (string) Config::get('dtr.np_approver_name', 'Name of Chief of Hospital'), $right - $X(139.5), 6.8, 'B', 'C');
        $p->fitText($mid, $ay + $Y(4.1), (string) Config::get('dtr.np_approver_title', 'Chief of Hospital I'), $right - $X(139.5), 6.8, '', 'C');
    }

    /**
     * Print the day's accomplishment report(s) in the WORK ACCOMPLISHED cell: wrapped, vertically centred, with the font
     * reduced (never below 4.4 pt) until everything fits; as a last resort the text is cut with "...".
     * @param list<string> $items
     */
    private static function accomplishment(PdfWriter $p, array $items, float $x1, float $x2, float $top, float $h): void
    {
        $text = implode('; ', array_map(static fn($t) => rtrim(trim($t), ".;"), $items));
        $maxW = $x2 - $x1;
        $pt = 6.5;
        do {
            $lh = $pt * 0.3528 * 1.12;                              // line height in mm
            $cap = max(1, (int) floor(($h - 0.5) / $lh));
            $lines = [];
            foreach (self::wrap($p, $text, $maxW, $pt) as $l) {     // a single word wider than the cell is broken by characters
                while ($p->textWidth($l, $pt) > $maxW && mb_strlen($l) > 1) {
                    $n = mb_strlen($l);
                    while ($n > 1 && $p->textWidth(mb_substr($l, 0, $n), $pt) > $maxW) {
                        $n--;
                    }
                    $lines[] = mb_substr($l, 0, $n);
                    $l = mb_substr($l, $n);
                }
                $lines[] = $l;
            }
            if (count($lines) <= $cap || $pt <= 4.4) {
                break;
            }
            $pt -= 0.2;
        } while (true);
        if (count($lines) > $cap) {
            $lines = array_slice($lines, 0, $cap);
            $last = (string) end($lines);
            while ($last !== '' && $p->textWidth($last . '...', $pt) > $maxW) {
                $last = mb_substr($last, 0, -1);
            }
            $lines[$cap - 1] = rtrim($last) . '...';
        }
        $y = $top + ($h - count($lines) * $lh) / 2 + $lh / 2 + $pt * 0.1235;
        foreach ($lines as $l) {
            $p->text($x1, $y, $l, $pt);
            $y += $lh;
        }
    }

    private static function periodLabel(array $b): string
    {
        [$from, $to] = $b['period'];
        $d1 = new \DateTimeImmutable($from);
        $d2 = new \DateTimeImmutable($to);
        $first = sprintf('%04d-%02d-01', $b['year'], $b['month']);
        if ($from === $first && (int) $d2->format('j') === $b['days_in_month']) {
            return $d1->format('F Y');
        }
        return $from === $to ? $d1->format('F j, Y') : $d1->format('F j') . ' - ' . $d2->format('j, Y');
    }

    /** @return list<string> */
    private static function wrap(PdfWriter $p, string $text, float $maxW, float $pt): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $w) {
            $try = $line === '' ? $w : $line . ' ' . $w;
            if ($p->textWidth($try, $pt) > $maxW && $line !== '') {
                $lines[] = $line;
                $line = $w;
            } else {
                $line = $try;
            }
        }
        return $line === '' ? $lines : array_merge($lines, [$line]);
    }
}
