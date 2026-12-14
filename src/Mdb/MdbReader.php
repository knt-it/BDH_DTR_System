<?php
declare(strict_types=1);

namespace App\Mdb;

/**
 * Minimal pure-PHP reader for Microsoft Access databases (.mdb / .accdb): Jet 3 (Access 97), Jet 4 (Access 2000/2003)
 * and the unencrypted ACE variants (2007+). This is what ZKTeco's ZKTime / ZKAccess "att2000.mdb" uses.
 *
 * Read-only, no extensions beyond mbstring, no ODBC and no Access driver needed (so it works on any XAMPP).
 * Pages are read straight from the file on demand, so large databases do not have to fit in memory.
 * Password-protected (encrypted) databases are not supported and are reported with a clear error.
 *
 * Format reference: the open Jet format as documented by mdbtools / Jackcess.
 */
final class MdbReader
{
    public const TYPE_DATA = 1;
    public const TYPE_TABLE = 2;
    public const TYPE_USAGE = 5;

    /** @var resource */
    private $fh;
    public readonly int $pageSize;
    public readonly bool $jet3;
    /** @var array<string,int> */
    private array $fmt;
    private string $header;
    private string $key = '';
    /** @var array<int,string> */
    private array $cache = [];
    /** @var array<string,array{id:int,type:int,flags:int}>|null */
    private ?array $objects = null;

    public function __construct(string $path)
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            throw new MdbException('The file cannot be opened.');
        }
        $this->fh = $fh;
        $head = (string) fread($fh, 4096);
        $magic = substr($head, 4, 15);
        if (strlen($head) < 0x20 || ord($head[0]) !== 0 || !in_array($magic, ['Standard Jet DB', 'Standard ACE DB', 'MSISAM Databas'], true)) {
            throw new MdbException('This is not a Microsoft Access (.mdb) database.');
        }
        $version = ord($head[0x14]);
        if ($version === 0x01 && $magic === 'MSISAM Databas') {
            throw new MdbException('MSISAM databases are not supported.');
        }
        if ($version > 0x06) {
            throw new MdbException('Unsupported Access file version.');
        }
        $this->jet3 = $version === 0x00;
        $this->pageSize = $this->jet3 ? 2048 : 4096;
        $this->fmt = $this->jet3 ? [
            'rco' => 8, 'colCountSize' => 1, 'rowCount' => 12, 'colCount' => 25, 'varColCount' => 23, 'realIdxCount' => 31, 'realIdxStart' => 43, 'realIdxSize' => 8,
            'cType' => 0, 'cIndex' => 1, 'cVarIdx' => 3, 'cFlags' => 13, 'cFixedIdx' => 14, 'cSize' => 16, 'cEntry' => 18, 'nameLenSize' => 1, 'usage' => 35, 'enc' => 126,
        ] : [
            'rco' => 12, 'colCountSize' => 2, 'rowCount' => 16, 'colCount' => 45, 'varColCount' => 43, 'realIdxCount' => 51, 'realIdxStart' => 63, 'realIdxSize' => 12,
            'cType' => 0, 'cIndex' => 5, 'cVarIdx' => 7, 'cFlags' => 15, 'cFixedIdx' => 21, 'cSize' => 23, 'cEntry' => 25, 'nameLenSize' => 2, 'usage' => 55, 'enc' => 128,
        ];
        // the database header page is obfuscated with a fixed RC4 key from byte 0x18 on
        $page0 = str_pad(substr($head, 0, $this->pageSize), $this->pageSize, "\0");
        $enc = $this->fmt['enc'];
        $page0 = substr($page0, 0, 0x18) . self::rc4("\xC7\xDA\x39\x6B", substr($page0, 0x18, $enc)) . substr($page0, 0x18 + $enc);
        $this->header = $page0;
        $key = substr($page0, 0x3e, 4);
        if ($key !== "\0\0\0\0") {
            if ($version >= 0x02) {
                throw new MdbException('This Access database is password protected. Remove the password in Access (or export the data) and try again.');
            }
            $this->key = $key;   // Jet 3/4 "encrypted" database: every page is RC4 coded with a key derived from the page number
        }
    }

    public function __destruct()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function page(int $n): string
    {
        if ($n === 0) {
            return $this->header;
        }
        if (isset($this->cache[$n])) {
            return $this->cache[$n];
        }
        if (fseek($this->fh, $n * $this->pageSize) !== 0) {
            throw new MdbException("Page $n does not exist (the file may be damaged or truncated).");
        }
        $p = (string) fread($this->fh, $this->pageSize);
        if (strlen($p) < $this->pageSize) {
            throw new MdbException("Page $n is incomplete (the file may be damaged or truncated).");
        }
        if ($this->key !== '') {
            $p = self::rc4(pack('V', $n) ^ $this->key, $p);
        }
        if (count($this->cache) > 256) {
            $this->cache = [];
        }
        return $this->cache[$n] = $p;
    }

    /** One data row addressed as (page << 8) | row. */
    public function pageRow(int $pageRow): string
    {
        $pg = $this->page($pageRow >> 8);
        return $this->rowBytes($pg, $pageRow & 0xFF);
    }

    public function rowBytes(string $pg, int $row): string
    {
        $rco = $this->fmt['rco'];
        $start = self::u16($pg, $rco + 2 + $row * 2) & 0x1FFF;
        $next = $row === 0 ? $this->pageSize : (self::u16($pg, $rco + $row * 2) & 0x1FFF);
        return substr($pg, $start, max(0, $next - $start));
    }

    /** @return list<string> names of the user tables */
    public function tableNames(): array
    {
        $out = [];
        foreach ($this->objects() as $name => $o) {
            if (($o['type'] & 0x7F) === 1 && ($o['flags'] & 0x80000002) === 0) {
                $out[] = $name;
            }
        }
        return $out;
    }

    public function hasTable(string $name): bool
    {
        return $this->find($name) !== null;
    }

    public function table(string $name): MdbTable
    {
        $n = $this->find($name);
        if ($n === null) {
            throw new MdbException("The database has no table named '$name'.");
        }
        return new MdbTable($this, $n, $this->objects()[$n]['id'] & 0x00FFFFFF, $this->fmt);
    }

    private function find(string $name): ?string
    {
        foreach ($this->objects() as $n => $o) {
            if (strcasecmp($n, $name) === 0 && ($o['type'] & 0x7F) === 1) {
                return $n;
            }
        }
        return null;
    }

    /** @return array<string,array{id:int,type:int,flags:int}> */
    private function objects(): array
    {
        if ($this->objects === null) {
            $this->objects = [];
            $sys = new MdbTable($this, 'MSysObjects', 2, $this->fmt);
            foreach ($sys->rows(['Id', 'Name', 'Type', 'Flags']) as $r) {
                if (is_string($r['Name'] ?? null) && $r['Name'] !== '') {
                    $this->objects[$r['Name']] = ['id' => (int) $r['Id'], 'type' => (int) $r['Type'], 'flags' => (int) $r['Flags']];
                }
            }
        }
        return $this->objects;
    }

    // ------------------------------------------------------------------ text and byte helpers
    public function text(string $b): string
    {
        if ($this->jet3) {
            return mb_convert_encoding($b, 'UTF-8', 'Windows-1252');
        }
        $n = strlen($b);
        if ($n <= 2 || $b[0] !== "\xFF" || $b[1] !== "\xFE") {
            return mb_convert_encoding(substr($b, 0, $n & ~1), 'UTF-8', 'UTF-16LE');
        }
        // "Unicode compression": bytes are Latin-1 until a 0x00 toggles to raw UTF-16LE and back
        $out = '';
        $compressed = true;
        for ($i = 2; $i < $n;) {
            $c = $b[$i];
            if ($c === "\0") {
                $compressed = !$compressed;
                $i++;
            } elseif ($compressed) {
                $out .= $c . "\0";
                $i++;
            } elseif ($n - $i >= 2) {
                $out .= $b[$i] . $b[$i + 1];
                $i += 2;
            } else {
                break;
            }
        }
        return mb_convert_encoding($out, 'UTF-8', 'UTF-16LE');
    }

    public static function u16(string $s, int $o): int
    {
        return ord($s[$o]) | (ord($s[$o + 1]) << 8);
    }

    public static function u32(string $s, int $o): int
    {
        return ord($s[$o]) | (ord($s[$o + 1]) << 8) | (ord($s[$o + 2]) << 16) | (ord($s[$o + 3]) << 24);
    }

    private static function rc4(string $key, string $data): string
    {
        $S = range(0, 255);
        $kl = strlen($key);
        for ($i = 0, $j = 0; $i < 256; $i++) {
            $j = ($j + $S[$i] + ord($key[$i % $kl])) & 255;
            [$S[$i], $S[$j]] = [$S[$j], $S[$i]];
        }
        $out = '';
        for ($k = 0, $i = 0, $j = 0, $n = strlen($data); $k < $n; $k++) {
            $i = ($i + 1) & 255;
            $j = ($j + $S[$i]) & 255;
            [$S[$i], $S[$j]] = [$S[$j], $S[$i]];
            $out .= $data[$k] ^ chr($S[($S[$i] + $S[$j]) & 255]);
        }
        return $out;
    }
}
