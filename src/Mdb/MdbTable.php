<?php
declare(strict_types=1);

namespace App\Mdb;

/** One Access table: column definitions and a streaming row iterator. */
final class MdbTable
{
    private string $def = '';
    private int $rowCount = 0;
    private int $varCount = 0;
    /** @var list<array{name:string,type:int,index:int,varIndex:int,fixedIndex:int,size:int,fixed:bool}> */
    private array $cols = [];
    /** @var list<int>|null */
    private ?array $pages = null;

    /** @param array<string,int> $fmt */
    public function __construct(private readonly MdbReader $db, public readonly string $name, private readonly int $defPage, private readonly array $fmt)
    {
        $page = $defPage;
        $guard = 0;
        while ($page > 0 && $guard++ < 1000) {
            $b = $db->page($page);
            if (ord($b[0]) !== MdbReader::TYPE_TABLE) {
                throw new MdbException("Table '$name': definition page $page has the wrong type (damaged file?).");
            }
            $this->def .= $this->def === '' ? $b : substr($b, 8);
            $page = MdbReader::u32($b, 4);
        }
        if ($this->def === '') {
            throw new MdbException("Table '$name' has no definition.");
        }
        $this->rowCount = MdbReader::u32($this->def, $fmt['rowCount']);
        $this->varCount = MdbReader::u16($this->def, $fmt['varColCount']);
        $this->readColumns();
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /** @return list<string> */
    public function columnNames(): array
    {
        return array_column($this->cols, 'name');
    }

    private function readColumns(): void
    {
        $f = $this->fmt;
        $colCount = MdbReader::u16($this->def, $f['colCount']);
        $realIdx = MdbReader::u32($this->def, $f['realIdxCount']);
        $pos = $f['realIdxStart'] + $realIdx * $f['realIdxSize'];
        $names = $pos + $colCount * $f['cEntry'];
        for ($i = 0; $i < $colCount; $i++) {
            $e = $pos + $i * $f['cEntry'];
            $len = $f['nameLenSize'] === 1 ? ord($this->def[$names]) : MdbReader::u16($this->def, $names);
            $names += $f['nameLenSize'];
            $name = $this->db->text(substr($this->def, $names, $len));
            $names += $len;
            $type = ord($this->def[$e + $f['cType']]);
            $this->cols[] = [
                'name' => $name, 'type' => $type,
                'index' => MdbReader::u16($this->def, $e + $f['cIndex']),
                'varIndex' => MdbReader::u16($this->def, $e + $f['cVarIdx']),
                'fixedIndex' => MdbReader::u16($this->def, $e + $f['cFixedIdx']),
                'size' => $type === 1 ? 0 : MdbReader::u16($this->def, $e + $f['cSize']),
                'fixed' => (ord($this->def[$e + $f['cFlags']]) & 1) === 1,
            ];
        }
        usort($this->cols, static fn($a, $b) => $a['index'] <=> $b['index']);
    }

    /** @return list<int> pages that belong to this table (from its usage map) */
    private function dataPages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $map = $this->db->pageRow(MdbReader::u32($this->def, $this->fmt['usage']));
        $pages = [];
        $bits = static function (string $bitmap, int $start) use (&$pages): void {
            for ($i = 0, $n = strlen($bitmap); $i < $n; $i++) {
                $byte = ord($bitmap[$i]);
                if ($byte === 0) {
                    continue;
                }
                for ($b = 0; $b < 8; $b++) {
                    if ($byte & (1 << $b)) {
                        $pages[] = $start + $i * 8 + $b;
                    }
                }
            }
        };
        if ($map === '') {
            return $this->pages = [];
        }
        if (ord($map[0]) === 0) {
            $bits(substr($map, 5), MdbReader::u32($map, 1));
        } elseif (ord($map[0]) === 1) {
            $perMap = ($this->db->pageSize - 4) * 8;
            for ($m = 0, $n = intdiv(strlen($map) - 1, 4); $m < $n; $m++) {
                $p = MdbReader::u32($map, 1 + $m * 4);
                if ($p === 0) {
                    continue;
                }
                $pg = $this->db->page($p);
                if (ord($pg[0]) !== MdbReader::TYPE_USAGE) {
                    throw new MdbException("Table '{$this->name}': bad usage bitmap page.");
                }
                $bits(substr($pg, 4), $m * $perMap);
            }
        } else {
            throw new MdbException("Table '{$this->name}': unknown usage map type.");
        }
        return $this->pages = $pages;
    }

    /**
     * @param list<string>|null $only restrict to these columns (faster)
     * @return \Generator<int,array<string,mixed>>
     */
    public function rows(?array $only = null): \Generator
    {
        $cols = $only === null ? $this->cols : array_values(array_filter($this->cols, static fn($c) => in_array($c['name'], $only, true)));
        $rco = $this->fmt['rco'];
        foreach ($this->dataPages() as $pn) {
            $pg = $this->db->page($pn);
            if (ord($pg[0]) !== MdbReader::TYPE_DATA || MdbReader::u32($pg, 4) !== $this->defPage) {
                continue;
            }
            $count = MdbReader::u16($pg, $rco);
            for ($r = 0; $r < $count; $r++) {
                $raw = MdbReader::u16($pg, $rco + 2 + $r * 2);
                if ($raw & 0x8000) {
                    continue;                                  // deleted
                }
                $start = $raw & 0x1FFF;
                $next = $r === 0 ? $this->db->pageSize : (MdbReader::u16($pg, $rco + $r * 2) & 0x1FFF);
                $rec = substr($pg, $start, max(0, $next - $start));
                if ($raw & 0x4000) {                            // overflow: the row is a pointer to the real record
                    if (strlen($rec) < 4) {
                        continue;
                    }
                    $rec = $this->db->pageRow(MdbReader::u32($rec, 0));
                }
                if ($rec === '') {
                    continue;
                }
                yield $this->decode($rec, $cols);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $cols
     * @return array<string,mixed>
     */
    private function decode(string $rec, array $cols): array
    {
        $f = $this->fmt;
        $csz = $f['colCountSize'];
        $len = strlen($rec);
        $end = $len - 1;
        $rowCols = $csz === 1 ? ord($rec[0]) : MdbReader::u16($rec, 0);
        $maskSize = intdiv($rowCols + 7, 8);
        $rowVar = 0;
        $offs = [];
        if ($this->varCount > 0) {
            if ($csz === 1) {
                $rowVar = ord($rec[$end - $maskSize]);
                $jumps = intdiv($len - 1, 256);
                $ptr = $end - $maskSize - $jumps - 1;
                if (($ptr - $rowVar) / 256 < $jumps) {
                    $jumps--;
                }
                $used = 0;
                for ($i = 0; $i < $rowVar + 1; $i++) {
                    while ($used < $jumps && $i === ord($rec[$end - $maskSize - $used - 1])) {
                        $used++;
                    }
                    $offs[] = ord($rec[$ptr - $i]) + $used * 256;
                }
            } else {
                $rowVar = MdbReader::u16($rec, $end - $maskSize - 1);
                for ($i = 0; $i < $rowVar + 1; $i++) {
                    $offs[] = MdbReader::u16($rec, $end - $maskSize - 3 - $i * 2);
                }
            }
        }
        $rowFixed = $rowCols - $rowVar;
        $lastIdx = 0;
        foreach ($this->cols as $c) {
            $lastIdx = max($lastIdx, $c['index']);
        }
        $null = substr($rec, $end - $maskSize + 1, intdiv($lastIdx + 1 + 7, 8));
        $out = [];
        $fixedSeen = 0;
        $wanted = [];
        foreach ($cols as $c) {
            $wanted[$c['index']] = true;
        }
        foreach ($this->cols as $c) {                           // all columns, because fixed columns are counted in order
            $has = isset($null[$c['index'] >> 3]) && (ord($null[$c['index'] >> 3]) & (1 << ($c['index'] & 7)));
            $value = null;
            $s = 0;
            $size = 0;
            $present = false;
            if ($c['fixed'] && $fixedSeen < $rowFixed) {
                $s = $c['fixedIndex'] + $csz;
                $size = $c['size'];
                $fixedSeen++;
                $present = true;
            } elseif (!$c['fixed'] && $c['varIndex'] < $rowVar) {
                $s = $offs[$c['varIndex']];
                $size = $offs[$c['varIndex'] + 1] - $s;
                $present = true;
            }
            if (!isset($wanted[$c['index']])) {
                continue;
            }
            if ($c['type'] === 1) {
                $value = (bool) $has;                           // Yes/No lives in the null bitmap
            } elseif ($has && $present && $size >= 0 && $s + $size <= $len) {
                $value = $this->value($c, substr($rec, $s, $size));
            }
            $out[$c['name']] = $value;
        }
        return $out;
    }

    /** @param array<string,mixed> $c */
    private function value(array $c, string $b): mixed
    {
        try {
            switch ($c['type']) {
                case 2:  return ord($b[0]);
                case 3:  return strlen($b) >= 2 ? unpack('s', $b)[1] : null;
                case 4:  return strlen($b) >= 4 ? unpack('l', $b)[1] : null;
                case 5:  return strlen($b) >= 8 ? number_format(unpack('q', $b)[1] / 10000, 4, '.', '') : null;
                case 6:  return strlen($b) >= 4 ? unpack('g', $b)[1] : null;
                case 7:  return strlen($b) >= 8 ? unpack('e', $b)[1] : null;
                case 8:  return strlen($b) >= 8 ? self::dateTime(unpack('e', $b)[1]) : null;
                case 10: return $this->db->text($b);
                case 12: return $this->memo($b);
                case 0x13: return strlen($b) >= 8 ? unpack('q', $b)[1] : null;
                default: return null;                           // binary, OLE, GUID, numeric, complex: not needed for attendance data
            }
        } catch (\Throwable) {
            return null;
        }
    }

    /** Access stores dates as days since 1899-12-30 (fraction = time of day) with no time zone. */
    public static function dateTime(float $days): string
    {
        return gmdate('Y-m-d H:i:s', (int) round(($days - 25569) * 86400));
    }

    private function memo(string $b): string
    {
        $len = ord($b[0]) | (ord($b[1]) << 8) | (ord($b[2]) << 16);
        $type = ord($b[3]);
        if ($type === 0x80) {
            return $this->db->text(substr($b, 12, $len));
        }
        if ($type === 0x40) {
            return $this->db->text(substr($this->db->pageRow(MdbReader::u32($b, 4)), 0, $len));
        }
        $data = '';
        $pr = MdbReader::u32($b, 4);
        for ($guard = 0; $pr !== 0 && $guard < 100000; $guard++) {
            $row = $this->db->pageRow($pr);
            if ($row === '' || strlen($data) + strlen($row) - 4 > $len) {
                break;
            }
            $data .= substr($row, 4);
            $pr = MdbReader::u32($row, 0);
        }
        return $this->db->text(substr($data, 0, $len));
    }
}
