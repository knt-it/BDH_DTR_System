<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Export of stored punches (terminal + web clock) in the standard ZKTeco "attlog.dat" layout:
 *     UserID <TAB> YYYY-MM-DD HH:MM:SS <TAB> MachineNo <TAB> State <TAB> Verify <TAB> WorkCode   (CRLF line ends)
 * which ZKTeco PC software (e.g. ZKTime / BioTime "import attendance file") and this application's own
 * .dat importer can read.
 *
 * Terminals cannot be written to: the ZK protocol has no command for adding attendance records, so this file is
 * the way to carry web clock punches into ZKTeco tooling.
 *
 * "As user IDs of device X": every punch is attributed to the employee's user ID on that terminal, so a web punch
 * by employee 101 appears as that person's ID on the terminal. Punches whose employee has no ID on that terminal
 * are skipped (and counted).
 */
final class ExportService
{
    /**
     * @param array{source:string,device_id:int,employee_id:int,from:string,to:string} $f  source: all | web | terminals
     * @return array{where:string,params:list<mixed>}
     */
    public static function where(array $f): array
    {
        $w = ['1=1'];
        $p = [];
        if ($f['source'] === 'web') {
            $w[] = 'd.is_virtual = 1';
        } elseif ($f['source'] === 'terminals') {
            $w[] = 'd.is_virtual = 0';
        }
        if ($f['device_id']) {
            $w[] = 'l.device_id = ?';
            $p[] = $f['device_id'];
        }
        if ($f['employee_id']) {
            $w[] = 'm.employee_id = ?';
            $p[] = $f['employee_id'];
        }
        if ($f['from'] !== '') {
            $w[] = 'l.punch_time >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to'] !== '') {
            $w[] = 'l.punch_time <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        return ['where' => implode(' AND ', $w), 'params' => $p];
    }

    /**
     * Yields export lines (without line ending). $stats is filled while iterating: rows, written, skipped, duplicates.
     * @param int $asDeviceId 0 = raw IDs as stored (web punches then carry the internal employee number)
     * @return \Generator<int,string>
     */
    public static function lines(array $f, int $asDeviceId, int $machineNo, array &$stats): \Generator
    {
        $stats = ['rows' => 0, 'written' => 0, 'skipped' => 0, 'duplicates' => 0];
        $q = self::where($f);
        $target = [];
        if ($asDeviceId) {
            foreach (Db::all('SELECT employee_id, device_user_id FROM employee_device_map WHERE device_id = ?', [$asDeviceId]) as $r) {
                $target[(int) $r['employee_id']] = (string) $r['device_user_id'];
            }
        }
        $rows = Db::all(
            'SELECT l.punch_time, l.punch_state, l.verify_mode, l.device_id, l.device_user_id, d.is_virtual, m.employee_id FROM attendance_logs l JOIN devices d ON d.id = l.device_id '
            . 'LEFT JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id WHERE ' . $q['where'] . ' ORDER BY l.punch_time, l.id',
            $q['params']
        );
        $seen = [];
        foreach ($rows as $r) {
            $stats['rows']++;
            if ($asDeviceId) {
                if ((int) $r['device_id'] === $asDeviceId) {
                    $uid = (string) $r['device_user_id'];
                } elseif ($r['employee_id'] !== null && isset($target[(int) $r['employee_id']])) {
                    $uid = $target[(int) $r['employee_id']];
                } else {
                    $stats['skipped']++;
                    continue;
                }
            } else {
                $uid = (string) $r['device_user_id'];
            }
            $key = $uid . '|' . $r['punch_time'];
            if (isset($seen[$key])) {
                $stats['duplicates']++;                 // same person, same second, from two sources: one line only
                continue;
            }
            $seen[$key] = true;
            $verify = (int) $r['is_virtual'] ? 0 : (int) ($r['verify_mode'] ?? 1);   // web PIN is exported as "password" (0)
            $stats['written']++;
            yield sprintf("%9s\t%s\t%d\t%d\t%d\t0", $uid, $r['punch_time'], $machineNo, (int) ($r['punch_state'] ?? 0), $verify);
        }
    }
}
