<?php
declare(strict_types=1);

namespace App\Services;

use App\Mdb\MdbException;
use App\Mdb\MdbReader;

/**
 * Reads the Access database written by ZKTeco's ZKTime / ZKAccess PC software (usually "att2000.mdb"):
 *   USERINFO    one row per person   (USERID internal key, Badgenumber = the number typed on the terminal, Name, TITLE, DEFAULTDEPTID, HIREDDAY ...)
 *   CHECKINOUT  one row per punch    (USERID, CHECKTIME, CHECKTYPE 'I'/'O', VERIFYCODE, SENSORID ...)
 *   DEPARTMENTS (DEPTID, DEPTNAME)   optional
 * Punches are expressed with the same fields as AttlogParser so the existing review/commit pipeline is reused unchanged.
 */
final class ZkMdb
{
    private const CHECK_TYPES = ['I' => 0, 'O' => 1, 'i' => 4, 'o' => 5];     // ZKTime's letters -> terminal state codes

    /** @throws \InvalidArgumentException with a plain-language message when the file is not a usable ZKTime database */
    public static function open(string|object $path, array $need = ['USERINFO']): object
    {
        try {
            $db = is_object($path) ? $path : new MdbReader($path);   // an object is accepted so tests can supply a stand-in
            $have = $db->tableNames();
        } catch (MdbException $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
        foreach ($need as $t) {
            if (!$db->hasTable($t)) {
                throw new \InvalidArgumentException("This Access database has no '$t' table, so it does not look like a ZKTime / ZKAccess database (att2000.mdb). Tables found: " . ($have ? implode(', ', array_slice($have, 0, 12)) : 'none') . '.');
            }
        }
        return $db;
    }

    /** Case-insensitive column lookup, because the exact capitalisation differs between ZKTime versions. */
    private static function col(array $row, string $name): mixed
    {
        if (array_key_exists($name, $row)) {
            return $row[$name];
        }
        foreach ($row as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    private static function badge(mixed $v): string
    {
        $b = trim((string) $v);
        return preg_match('/^\d+$/', $b) ? (ltrim($b, '0') ?: '0') : mb_substr($b, 0, 24);
    }

    /** @return array<int,array{userid:int,badge:string,name:string,title:string,dept:string,hired:?string}> keyed by internal USERID */
    public static function users(object $db): array
    {
        $depts = [];
        if ($db->hasTable('DEPARTMENTS')) {
            foreach ($db->table('DEPARTMENTS')->rows() as $r) {
                $depts[(int) self::col($r, 'DEPTID')] = trim((string) self::col($r, 'DEPTNAME'));
            }
        }
        $out = [];
        foreach ($db->table('USERINFO')->rows() as $r) {
            $uid = self::col($r, 'USERID');
            $badge = self::badge(self::col($r, 'Badgenumber'));
            if ($uid === null || $badge === '') {
                continue;
            }
            $hired = self::col($r, 'HIREDDAY');
            $hired = is_string($hired) && preg_match('/^(\d{4})-\d\d-\d\d/', $hired, $m) && (int) $m[1] >= 1950 && (int) $m[1] <= 2100 ? substr($hired, 0, 10) : null;
            $out[(int) $uid] = [
                'userid' => (int) $uid, 'badge' => $badge,
                'name' => trim(preg_replace('/\s+/', ' ', (string) self::col($r, 'Name'))),
                'title' => trim((string) self::col($r, 'TITLE')),
                'dept' => $depts[(int) self::col($r, 'DEFAULTDEPTID')] ?? '',
                'hired' => $hired,
            ];
        }
        return $out;
    }

    /**
     * Same contract as AttlogParser::iterate(): [row number, description of the source row, parsed punch or null].
     * @return \Generator<int,array{0:int,1:string,2:?array}>
     */
    public static function punches(string|object $path): \Generator
    {
        $db = self::open($path, ['USERINFO', 'CHECKINOUT']);
        $badge = [];
        foreach (self::users($db) as $uid => $u) {
            $badge[$uid] = $u['badge'];
        }
        $n = 0;
        foreach ($db->table('CHECKINOUT')->rows() as $r) {
            $n++;
            $uid = (int) self::col($r, 'USERID');
            $time = self::col($r, 'CHECKTIME');
            $desc = 'CHECKINOUT USERID=' . $uid . ' CHECKTIME=' . (is_string($time) ? $time : '?');
            if (!is_string($time) || !preg_match('/^(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d)$/', $time, $m)
                || (int) $m[1] < 2000 || (int) $m[1] > 2100 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || !isset($badge[$uid])) {
                yield [$n, $desc . (isset($badge[$uid]) ? '' : ' (no such person in USERINFO)'), null];
                continue;
            }
            $type = trim((string) self::col($r, 'CHECKTYPE'));
            $sensor = trim((string) self::col($r, 'SENSORID'));
            yield [$n, $desc, [
                'user_id'  => $badge[$uid],
                'time'     => $time,
                'machine'  => ctype_digit($sensor) ? (int) $sensor : null,
                'state'    => self::CHECK_TYPES[$type] ?? (ctype_digit($type) ? min(255, (int) $type) : 0),
                'verify'   => min(255, max(0, (int) self::col($r, 'VERIFYCODE'))),
                'workcode' => null,
            ]];
        }
    }
}
