<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Import of an exported attendance file (.dat) or a ZKTime database (.mdb) into attendance_logs, in two steps:
 *   1. stage() + analyze()  -> nothing is written to attendance_logs, the admin reviews the summary
 *   2. commit()             -> INSERT IGNORE (unique device+user+time), so re-importing the same file, overlapping
 *                              files, or punches already downloaded straight from the terminal never duplicate.
 */
final class ImportService
{
    public const MAX_BYTES = 256 * 1024 * 1024;

    public static function dir(): string
    {
        $d = APP_ROOT . '/storage/imports';
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
            throw new \RuntimeException('storage/imports is not writable. Create it and make it writable by the web server.');
        }
        return $d;
    }

    public static function path(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new \InvalidArgumentException('Invalid import token.');
        }
        $base = self::dir() . '/' . $token;
        foreach (['mdb', 'csv'] as $ext) {
            if (is_file($base . '.' . $ext)) {
                return $base . '.' . $ext;
            }
        }
        return $base . '.dat';
    }

    /** 'mdb' for an Access database, otherwise 'dat' (plain text export). */
    public static function kind(string $path): string
    {
        return str_ends_with($path, '.mdb') ? 'mdb' : 'dat';
    }

    /** @return \Generator<int,array{0:int,1:string,2:?array}> every punch of a staged file, whatever its format */
    public static function iterate(string $path): \Generator
    {
        return self::kind($path) === 'mdb' ? ZkMdb::punches($path) : AttlogParser::iterate($path);
    }

    /** Move an uploaded file into private storage. Returns the token. */
    public static function stage(string $tmpFile, bool $isUploadedFile = true, string $ext = 'dat'): string
    {
        self::cleanup();
        $token = bin2hex(random_bytes(16));
        $dest = self::dir() . '/' . $token . '.' . (in_array($ext, ['mdb', 'csv'], true) ? $ext : 'dat');
        $ok = $isUploadedFile ? move_uploaded_file($tmpFile, $dest) : copy($tmpFile, $dest);
        if (!$ok) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }
        @chmod($dest, 0600);
        return $token;
    }

    public static function discard(string $token): void
    {
        @unlink(self::path($token));
    }

    /** Remove staged files older than 2 hours. */
    public static function cleanup(): void
    {
        foreach (array_merge(glob(self::dir() . '/*.dat') ?: [], glob(self::dir() . '/*.mdb') ?: [], glob(self::dir() . '/*.csv') ?: []) as $f) {
            if (filemtime($f) < time() - 7200) {
                @unlink($f);
            }
        }
    }

    /**
     * @return array{total:int,valid:int,invalid:int,invalid_samples:list<array>,users:array<string,int>,machines:array<int,int>,
     *   min:?string,max:?string,in_file_duplicates:int,already_stored:?int,future:int,mapped_users:int,unmapped:array<string,int>,
     *   sample:list<array>,per_month:array<string,int>,states:array<int,int>}
     */
    public static function analyze(string $path, int $deviceId): array
    {
        $st = ['total' => 0, 'valid' => 0, 'invalid' => 0, 'invalid_samples' => [], 'users' => [], 'machines' => [], 'min' => null, 'max' => null,
            'in_file_duplicates' => 0, 'already_stored' => null, 'future' => 0, 'mapped_users' => 0, 'unmapped' => [], 'sample' => [], 'per_month' => [], 'states' => []];
        $seen = [];
        $limit = date('Y-m-d H:i:s', time() + 86400);
        foreach (self::iterate($path) as [$n, $raw, $r]) {
            $st['total']++;
            if ($r === null) {
                $st['invalid']++;
                if (count($st['invalid_samples']) < 10) {
                    $st['invalid_samples'][] = ['line' => $n, 'text' => mb_substr($raw, 0, 120)];
                }
                continue;
            }
            $st['valid']++;
            $key = $r['user_id'] . '|' . $r['time'];
            if (isset($seen[$key])) {
                $st['in_file_duplicates']++;
            }
            $seen[$key] = true;
            $st['users'][$r['user_id']] = ($st['users'][$r['user_id']] ?? 0) + 1;
            if ($r['machine'] !== null) {
                $st['machines'][$r['machine']] = ($st['machines'][$r['machine']] ?? 0) + 1;
            }
            $st['states'][$r['state']] = ($st['states'][$r['state']] ?? 0) + 1;
            $st['min'] = $st['min'] === null || $r['time'] < $st['min'] ? $r['time'] : $st['min'];
            $st['max'] = $st['max'] === null || $r['time'] > $st['max'] ? $r['time'] : $st['max'];
            $m = substr($r['time'], 0, 7);
            $st['per_month'][$m] = ($st['per_month'][$m] ?? 0) + 1;
            if ($r['time'] > $limit) {
                $st['future']++;
            }
            if (count($st['sample']) < 8) {
                $st['sample'][] = $r;
            }
        }
        ksort($st['per_month']);
        if ($st['valid'] > 0) {
            // how many are already in the database for that device (skip the estimate for huge ranges)
            $range = (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ? AND punch_time BETWEEN ? AND ?', [$deviceId, $st['min'], $st['max']]);
            if ($range <= 400000) {
                $exist = [];
                foreach (Db::all('SELECT device_user_id, punch_time FROM attendance_logs WHERE device_id = ? AND punch_time BETWEEN ? AND ?', [$deviceId, $st['min'], $st['max']]) as $e) {
                    $exist[$e['device_user_id'] . '|' . $e['punch_time']] = true;
                }
                $st['already_stored'] = count(array_intersect_key($seen, $exist));
            }
            $mapped = array_column(Db::all('SELECT device_user_id FROM employee_device_map WHERE device_id = ?', [$deviceId]), 'device_user_id');
            $mapped = array_flip(array_map('strval', array_map(static fn($v) => ltrim((string) $v, '0') ?: '0', $mapped)));
            foreach ($st['users'] as $uid => $cnt) {
                if (isset($mapped[(string) $uid])) {
                    $st['mapped_users']++;
                } else {
                    $st['unmapped'][(string) $uid] = $cnt;
                }
            }
            arsort($st['unmapped']);
        }
        return $st;
    }

    /** @return array{run_id:int,valid:int,invalid:int,new:int,duplicate:int} */
    public static function commit(string $path, int $deviceId, string $originalName, ?int $userId): array
    {
        $now = date('Y-m-d H:i:s');
        $runId = Db::insert('sync_runs', ['device_id' => $deviceId, 'trigger_type' => 'manual', 'triggered_by' => $userId, 'started_at' => $now, 'status' => 'running']);
        $cols = ['device_id', 'device_user_id', 'device_uid', 'punch_time', 'punch_state', 'verify_mode', 'downloaded_at', 'sync_run_id'];
        $valid = $invalid = $new = 0;
        try {
            Db::transaction(function () use ($path, $deviceId, $cols, $now, $runId, &$valid, &$invalid, &$new) {
                $batch = [];
                foreach (self::iterate($path) as [, , $r]) {
                    if ($r === null) {
                        $invalid++;
                        continue;
                    }
                    $valid++;
                    $batch[] = [$deviceId, $r['user_id'], null, $r['time'], $r['state'], $r['verify'], $now, $runId];
                    if (count($batch) >= 1000) {
                        $new += Db::insertIgnoreBatch('attendance_logs', $cols, $batch);
                        $batch = [];
                    }
                }
                $new += Db::insertIgnoreBatch('attendance_logs', $cols, $batch);
            });
        } catch (\Throwable $e) {
            Db::update('sync_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'failed', 'message' => mb_substr('[' . (self::kind($path) === 'mdb' ? '.mdb' : '.dat') . ' import] ' . $originalName . ': ' . $e->getMessage(), 0, 500)], 'id = ?', [$runId]);
            throw $e;
        }
        $dup = $valid - $new;
        $msg = sprintf('[' . (self::kind($path) === 'mdb' ? '.mdb' : '.dat') . ' import] %s: %d valid line(s), %d new, %d already stored, %d unreadable line(s) skipped.', mb_substr(preg_replace('/[^\w. -]/u', '_', $originalName), 0, 80), $valid, $new, $dup, $invalid);
        Db::update('sync_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'success', 'records_found' => $valid, 'records_new' => $new, 'records_duplicate' => $dup, 'message' => mb_substr($msg, 0, 500)], 'id = ?', [$runId]);
        return ['run_id' => $runId, 'valid' => $valid, 'invalid' => $invalid, 'new' => $new, 'duplicate' => $dup];
    }
}
