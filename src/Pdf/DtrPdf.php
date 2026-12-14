<?php
declare(strict_types=1);

namespace App\Pdf;

use App\Core\Config;
use App\Dtr\DtrBuilder;
use App\Services\EmployeeService;

/**
 * Renders Civil Service Form No. 48 (Daily Time Record) for the Philippine government.
 *
 * Layout options
 *   paper  : a4 | letter | legal
 *   layout : single => one copy per portrait page
 *            double => two identical copies side by side on a landscape page (the usual office practice:
 *                      print once, cut in the middle, one copy for the employee and one for the office)
 *
 * The four primary columns (A.M. arrival / departure, P.M. arrival / departure) are always present.
 * Fifth and later punches are printed on extra lines under the same date, four per line.
 */
final class DtrPdf
{
    /** Sizes offered to the user. A4 is still understood by the renderer but is no longer selectable. */
    public const SELECTABLE = ['letter' => 'Letter', 'legal' => 'Legal / Long'];
    public const PAPERS = ['a4' => [210.0, 297.0], 'letter' => [215.9, 279.4], 'legal' => [215.9, 355.6]];

    /**
     * @param list<array> $builds results of DtrBuilder::build()
     * Permanent employees get CS Form No. 48 (paper/layout as chosen); every other employment status gets the
     * non-permanent form (one portrait page, same paper). Both kinds can be mixed in one document.
     */
    /** A selectable paper key: the requested one, else the configured default, else Letter (never A4). */
    public static function pickPaper(?string $want): string
    {
        if ($want !== null && isset(self::SELECTABLE[$want])) {
            return $want;
        }
        $d = (string) \App\Core\Config::get('dtr.default_paper', 'letter');
        return isset(self::SELECTABLE[$d]) ? $d : 'letter';
    }

    public static function render(array $builds, string $paper = 'a4', string $layout = 'double'): string
    {
        [$w, $h] = self::PAPERS[$paper] ?? self::PAPERS['a4'];
        $double = $layout === 'double';
        $pdf = new PdfWriter($double ? $h : $w, $double ? $w : $h, 'Daily Time Record');
        foreach ($builds as $b) {
            if (!self::isPermanent($b['employee'])) {
                $pdf->addPage($w, $h);
                NonPermanentDtrPdf::page($pdf, $b, $w, $h);
                continue;
            }
            $pw = $double ? $h : $w;
            $ph = $double ? $w : $h;
            $pdf->addPage($pw, $ph);
            $margin = 9.0;
            if ($double) {
                $gap = 12.0;
                $cw = ($pw - 2 * $margin - $gap) / 2;
                self::copy($pdf, $b, $margin, $margin, $cw, $ph - 2 * $margin);
                self::copy($pdf, $b, $margin + $cw + $gap, $margin, $cw, $ph - 2 * $margin);
                $cx = $margin + $cw + $gap / 2;                       // dashed cut line
                for ($y = $margin; $y < $ph - $margin; $y += 4) {
                    $pdf->line($cx, $y, $cx, min($y + 2, $ph - $margin), 0.15);
                }
            } else {
                $m = 14.0;
                self::copy($pdf, $b, $m, $m, $pw - 2 * $m, $ph - 2 * $m);
            }
        }
        return $pdf->output();
    }

    /** The template follows the employment status: "permanent" => CS Form 48, anything else => non-permanent form. */
    public static function isPermanent(array $employee): bool
    {
        return strtolower(trim((string) ($employee['employment_status'] ?? 'permanent'))) === 'permanent';
    }

    private static function copy(PdfWriter $p, array $b, float $x0, float $y0, float $W, float $H): void
    {
        $s = max(0.8, min(1.35, $W / 130));              // font scale relative to a 130 mm wide copy
        $emp = $b['employee'];
        $mon = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $b['year'], $b['month'])))->format('F Y');
        $upper = static fn(string $t): string => mb_strtoupper($t, 'UTF-8');
        $tf = (string) Config::get('dtr.pdf_time_format', 'g:i');
        $fmt = static function (?string $t) use ($tf): string {
            if ($t === null || $t === '') {
                return '';
            }
            $d = \DateTimeImmutable::createFromFormat('H:i:s', strlen($t) === 5 ? $t . ':00' : $t);
            return $d ? $d->format($tf) : $t;
        };

        // ---------------- header
        $y = $y0 + 3.2 * $s;
        $p->text($x0, $y, 'Civil Service Form No. 48', 7 * $s, 'I');
        $y += 6.5 * $s;
        if ($agency = trim((string) Config::get('dtr.agency_name', ''))) {
            $p->fitText($x0 + $W / 2, $y, $upper($agency), $W, 8 * $s, 'B', 'C');
            $y += 4.5 * $s;
        }
        $p->text($x0 + $W / 2, $y, 'DAILY TIME RECORD', 13 * $s, 'B', 'C');
        $y += 4.5 * $s;
        $p->text($x0 + $W / 2, $y, '-----o0o-----', 8 * $s, '', 'C');
        $y += 8 * $s;
        $name = $upper(EmployeeService::displayName($emp, (string) Config::get('dtr.name_format', 'last_first') === 'last_first'));
        $p->fitText($x0 + $W / 2, $y, $name, $W * 0.86, 11 * $s, 'B', 'C', 6);
        $p->line($x0 + $W * 0.06, $y + 1.2, $x0 + $W * 0.94, $y + 1.2, 0.3);
        $y += 4.2 * $s;
        $p->text($x0 + $W / 2, $y, '(Name)', 7 * $s, '', 'C');
        $y += 6 * $s;

        $p->text($x0, $y, 'For the month of', 8.5 * $s);
        $lx = $x0 + $p->textWidth('For the month of ', 8.5 * $s) + 1;
        $p->line($lx, $y + 1, $x0 + $W, $y + 1, 0.25);
        $label = $mon;
        [$pf, $pt] = $b['period'];
        $full = $pf === sprintf('%04d-%02d-01', $b['year'], $b['month']) && (int) substr($pt, 8, 2) === $b['days_in_month'];
        if (!$full) {
            $label .= ($pf === $pt) ? '  (' . (int) substr($pf, 8, 2) . ')' : '  (' . (int) substr($pf, 8, 2) . '-' . (int) substr($pt, 8, 2) . ')';
        }
        $p->text($lx + ($x0 + $W - $lx) / 2, $y - 0.3, $label, 9.5 * $s, 'B', 'C');
        $y += 5.2 * $s;

        $p->text($x0, $y, 'Official hours for', 7.5 * $s);
        $p->text($x0, $y + 3.2 * $s, 'arrival and departure', 7.5 * $s);
        $hx = $x0 + $W * 0.36;
        $p->text($hx, $y, 'Regular days', 7.5 * $s);
        $p->text($hx, $y + 3.2 * $s, 'Saturdays', 7.5 * $s);
        $vx = $hx + $p->textWidth('Regular days ', 7.5 * $s) + 1;
        $p->line($vx, $y + 0.8, $x0 + $W, $y + 0.8, 0.2);
        $p->line($vx, $y + 3.2 * $s + 0.8, $x0 + $W, $y + 3.2 * $s + 0.8, 0.2);
        $p->fitText($vx + 1, $y, (string) Config::get('dtr.regular_hours', ''), $x0 + $W - $vx - 2, 7.5 * $s);
        $p->fitText($vx + 1, $y + 3.2 * $s, (string) Config::get('dtr.saturday_hours', ''), $x0 + $W - $vx - 2, 7.5 * $s);
        $y += 5.5 * $s;

        // ---------------- footer geometry (computed first so the table can use the remaining height)
        $footerH = 30 * $s;
        $tableTop = $y;
        $headH = 8.2 * $s;
        $nRows = 0;                                       // one printed line per retained punch group
        foreach ($b['rows'] as $r) {
            $nRows += count($r['lines']);
        }
        $avail = $H - ($tableTop - $y0) - $headH - $footerH;
        $rowH = min(6.0 * $s, $avail / $nRows);
        $fs = max(4.8, min(8.5 * $s, $rowH * 2.05));       // pt

        // ---------------- table
        $cols = [0.09, 0.1775, 0.1775, 0.1775, 0.1775, 0.095, 0.095];
        $cx = [$x0];
        foreach ($cols as $c) {
            $cx[] = end($cx) + $c * $W;
        }
        $bodyH = $rowH * $nRows;
        $p->rect($x0, $tableTop, $W, $headH + $bodyH, 0.35);
        foreach ([1, 3, 5] as $i) {                                   // header verticals
            $p->line($cx[$i], $tableTop, $cx[$i], $tableTop + $headH, 0.3);
        }
        foreach ([2, 4, 6] as $i) {
            $p->line($cx[$i], $tableTop + $headH / 2, $cx[$i], $tableTop + $headH, 0.2);
        }
        // body verticals are drawn per row (merged weekend/remark rows skip the inner ones)
        $vlines = static function (float $top, bool $merged, array $skip = []) use ($p, $cx, $rowH): void {
            foreach ([1, 2, 3, 4, 5, 6] as $i) {
                if (($merged && in_array($i, [2, 3, 4], true)) || in_array($i, $skip, true)) {
                    continue;
                }
                $p->line($cx[$i], $top, $cx[$i], $top + $rowH, in_array($i, [1, 3, 5], true) ? 0.3 : 0.2);
            }
        };
        $p->line($cx[1], $tableTop + $headH / 2, $x0 + $W, $tableTop + $headH / 2, 0.2);
        $p->line($x0, $tableTop + $headH, $x0 + $W, $tableTop + $headH, 0.3);

        $hy = $tableTop + $headH / 2 - 1.2 * $s;
        $p->text($x0 + $cols[0] * $W / 2, $tableTop + $headH / 2 + 1.1 * $s, 'Day', 8 * $s, 'B', 'C');
        $p->text(($cx[1] + $cx[3]) / 2, $hy, 'A.M.', 8 * $s, 'B', 'C');
        $p->text(($cx[3] + $cx[5]) / 2, $hy, 'P.M.', 8 * $s, 'B', 'C');
        $p->text(($cx[5] + $cx[7]) / 2, $hy, 'Undertime', 7.5 * $s, 'B', 'C');
        $sy = $tableTop + $headH - 1.4 * $s;
        foreach (['Arrival', 'Departure', 'Arrival', 'Departure'] as $i => $t) {
            $p->text(($cx[$i + 1] + $cx[$i + 2]) / 2, $sy, $t, 6.5 * $s, '', 'C');
        }
        $p->text(($cx[5] + $cx[6]) / 2, $sy, 'Hours', 6.5 * $s, '', 'C');
        $p->text(($cx[6] + $cx[7]) / 2, $sy, 'Minutes', 6.5 * $s, '', 'C');

        $ry = $tableTop + $headH;
        $mark = (bool) Config::get('dtr.mark_weekends', true);
        $base = static fn(float $top): float => $top + $rowH / 2 + $fs * 0.35 / 2.835;   // text baseline (mm) centred in row
        foreach ($b['rows'] as $r) {
            $lines = $r['lines'];
            $has = (bool) array_filter($lines[0], static fn($v) => $v !== null) || count($lines) > 1;
            foreach ($lines as $li => $ln) {
                $by = $base($ry);
                $merged = false;
                $skipV = [];
                if ($li === 0) {
                    $p->text(($cx[0] + $cx[1]) / 2, $by, (string) $r['day'], $fs, '', 'C');
                }
                if ($r['in_range']) {
                    if ($li === 0 && !$has && ($r['remark'] || ($mark && $r['dow'] >= 6))) {
                        $txt = $r['remark'] ?: ($r['dow'] === 6 ? 'SATURDAY' : 'SUNDAY');
                        $merged = true;
                        $p->fitText(($cx[1] + $cx[5]) / 2, $by, $upper($txt), $cx[5] - $cx[1] - 2, $fs, 'B', 'C');
                    } else {
                        foreach ($ln as $i => $t) {
                            if ($li === 0 && isset($r['half_remarks'][$i < 2 ? 'am' : 'pm'])) {
                                continue;                                   // that half carries a remark instead
                            }
                            $p->text(($cx[$i + 1] + $cx[$i + 2]) / 2, $by, $fmt($t), $fs, '', 'C');
                        }
                        foreach (['am' => 1, 'pm' => 3] as $hf => $c0) {
                            if ($li === 0 && isset($r['half_remarks'][$hf])) {
                                $p->fitText(($cx[$c0] + $cx[$c0 + 2]) / 2, $by, $upper($r['half_remarks'][$hf]), $cx[$c0 + 2] - $cx[$c0] - 1.6, $fs, '', 'C');
                                $skipV[] = $c0 + 1;
                            }
                        }
                        // Undertime columns stay empty: undertime is never printed on the DTR.
                    }
                }
                $vlines($ry, $merged, $skipV);
                $ry += $rowH;
                $p->line($x0, $ry, $x0 + $W, $ry, 0.12);
            }
        }
        $p->line($x0, $ry, $x0 + $W, $ry, 0.3);

        // ---------------- certification + signatures
        $y = $tableTop + $headH + $bodyH + 3.6 * $s;
        $cert = 'I CERTIFY on my honor that the above is a true and correct report of the hours of work performed, record of which was made daily at the time of arrival at and departure from office.';
        foreach (self::wrap($p, $cert, $W, 7.2 * $s) as $line) {
            $p->text($x0, $y, $line, 7.2 * $s);
            $y += 3.0 * $s;
        }
        $y += 4.2 * $s;
        $p->line($x0 + $W * 0.38, $y, $x0 + $W, $y, 0.25);
        $p->text($x0 + $W * 0.69, $y + 2.8 * $s, '(Signature)', 6.5 * $s, '', 'C');
        $y += 6.0 * $s;
        $p->text($x0, $y, 'Verified as to the prescribed office hours.', 7.2 * $s);
        $y += 6.6 * $s;
        $p->line($x0 + $W * 0.38, $y, $x0 + $W, $y, 0.25);
        $p->text($x0 + $W * 0.69, $y + 2.8 * $s, (string) Config::get('dtr.in_charge_label', 'In Charge'), 6.5 * $s, '', 'C');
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
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }
}
