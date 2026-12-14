<?php
declare(strict_types=1);

namespace App\Pdf;

/**
 * Minimal dependency-free PDF 1.4 writer: pages, lines, rectangles, text in the built-in
 * Helvetica / Helvetica-Bold / Helvetica-Oblique fonts (WinAnsi, so Ñ, é, etc. print correctly).
 * Coordinates are in millimetres with the origin at the TOP-LEFT of the page.
 */
final class PdfWriter
{
    private const MM = 72 / 25.4;

    /** @var array<int,string> page content streams */
    private array $pages = [];
    private int $cur = -1;
    private float $w;
    private float $h;
    /** @var array<int,array{0:float,1:float}> page size in mm per page */
    private array $sizes = [];
    private array $fontRes = ['F1' => 'Helvetica', 'F2' => 'Helvetica-Bold', 'F3' => 'Helvetica-Oblique'];
    private string $title = '';

    private const W_REG = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
    private const W_BOLD = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584];

    public function __construct(float $widthMm, float $heightMm, string $title = '')
    {
        $this->w = $widthMm;
        $this->h = $heightMm;
        $this->title = $title;
    }

    /** Starts a new page; pass a size to mix page sizes / orientations in one document. */
    public function addPage(?float $widthMm = null, ?float $heightMm = null): void
    {
        if ($widthMm !== null && $heightMm !== null) {
            $this->w = $widthMm;
            $this->h = $heightMm;
        }
        $this->pages[] = '';
        $this->sizes[] = [$this->w, $this->h];
        $this->cur = count($this->pages) - 1;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $widthMm = 0.2): void
    {
        $this->op(sprintf('%.3F w %.2F %.2F m %.2F %.2F l S', $widthMm * self::MM, $x1 * self::MM, ($this->h - $y1) * self::MM, $x2 * self::MM, ($this->h - $y2) * self::MM));
    }

    public function rect(float $x, float $y, float $w, float $h, float $widthMm = 0.2): void
    {
        $this->op(sprintf('%.3F w %.2F %.2F %.2F %.2F re S', $widthMm * self::MM, $x * self::MM, ($this->h - $y - $h) * self::MM, $w * self::MM, $h * self::MM));
    }

    public function fillRect(float $x, float $y, float $w, float $h, float $gray): void
    {
        $this->op(sprintf('q %.3F g %.2F %.2F %.2F %.2F re f Q', $gray, $x * self::MM, ($this->h - $y - $h) * self::MM, $w * self::MM, $h * self::MM));
    }

    /**
     * Draw text with its baseline at $y.
     * @param string $style '' | 'B' | 'I'
     * @param string $align 'L' | 'C' | 'R' relative to $x (for C/R, $x is the centre / right edge)
     */
    public function text(float $x, float $y, string $text, float $sizePt = 10, string $style = '', string $align = 'L'): void
    {
        if ($text === '') {
            return;
        }
        $w = $this->textWidth($text, $sizePt, $style);
        if ($align === 'C') {
            $x -= $w / 2;
        } elseif ($align === 'R') {
            $x -= $w;
        }
        $font = $style === 'B' ? 'F2' : ($style === 'I' ? 'F3' : 'F1');
        $this->op(sprintf('BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $font, $sizePt, $x * self::MM, ($this->h - $y) * self::MM, self::escape($text)));
    }

    /** Shrinks the font until the text fits $maxWidthMm, then draws it. */
    public function fitText(float $x, float $y, string $text, float $maxWidthMm, float $sizePt, string $style = '', string $align = 'L', float $minPt = 5): void
    {
        while ($sizePt > $minPt && $this->textWidth($text, $sizePt, $style) > $maxWidthMm) {
            $sizePt -= 0.25;
        }
        $this->text($x, $y, $text, $sizePt, $style, $align);
    }

    public function textWidth(string $text, float $sizePt, string $style = ''): float
    {
        $tbl = $style === 'B' ? self::W_BOLD : self::W_REG;
        $sum = 0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $ch) {
            $o = ord($ch[0]);
            if (strlen($ch) > 1 || $o > 126 || $o < 32) {
                $base = \Normalizer::normalize($ch, \Normalizer::FORM_D);
                $b = $base !== false && $base !== '' ? $base[0] : '?';
                $o = ord($b);
                if ($o > 126 || $o < 32) {
                    $o = 63;
                }
            }
            $sum += $tbl[$o - 32];
        }
        return $sum / 1000 * $sizePt / self::MM;   // mm
    }

    public function output(): string
    {
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = count($this->pages);
        $fontIds = [];
        $next = 3 + 2 * $n;
        foreach (array_keys($this->fontRes) as $k) {
            $fontIds[$k] = $next++;
        }
        for ($i = 0; $i < $n; $i++) {
            $pid = 3 + 2 * $i;
            $cid = $pid + 1;
            $kids[] = "$pid 0 R";
            $res = '';
            foreach ($fontIds as $k => $id) {
                $res .= "/$k $id 0 R ";
            }
            $objs[$pid] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << %s>> >> /Contents %d 0 R >>', $this->sizes[$i][0] * self::MM, $this->sizes[$i][1] * self::MM, $res, $cid);
            $stream = $this->pages[$i];
            $objs[$cid] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $n >>";
        foreach ($this->fontRes as $k => $base) {
            $objs[$fontIds[$k]] = "<< /Type /Font /Subtype /Type1 /BaseFont /$base /Encoding /WinAnsiEncoding >>";
        }
        $infoId = $next;
        $objs[$infoId] = '<< /Title (' . self::escape($this->title) . ') /Producer (DTR System) /CreationDate (D:' . date('YmdHis') . ') >>';
        ksort($objs);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objs) + 1, $infoId, $xref);
        return $pdf;
    }

    private function op(string $s): void
    {
        if ($this->cur < 0) {
            $this->addPage();
        }
        $this->pages[$this->cur] .= $s . "\n";
    }

    private static function escape(string $utf8): string
    {
        $cp = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $utf8);
        $cp = $cp === false ? preg_replace('/[^\x20-\x7E]/', '?', $utf8) : $cp;
        return strtr($cp, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '']);
    }
}
