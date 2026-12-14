<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Create employees from the people stored in a ZKTime database (USERINFO). Existing employees (same Employee ID =
 * the person's badge number) are never changed. Optionally the new employees are linked to a terminal using the
 * same number, which is what lets imported punches find them.
 */
final class EmployeeImport
{
    /**
     * @return array{rows:list<array>,new:int,exists:int,skipped:int,total:int}
     * each row: badge, name, last, first, position, department, hired, status (new|exists|skipped), reason
     */
    public static function analyze(string|object $path): array
    {
        $db = ZkMdb::open($path, ['USERINFO']);
        $existing = array_flip(array_map('strval', array_column(Db::all('SELECT employee_device_id FROM employees'), 'employee_device_id')));
        $rows = [];
        $seen = [];
        $c = ['new' => 0, 'exists' => 0, 'skipped' => 0];
        foreach (ZkMdb::users($db) as $u) {
            [$last, $first] = EmployeeService::splitName($u['name'], $u['badge']);
            $row = ['badge' => $u['badge'], 'name' => $u['name'], 'last' => $last, 'first' => $first, 'position' => $u['title'], 'department' => $u['dept'], 'hired' => $u['hired'], 'status' => 'new', 'reason' => ''];
            if (!preg_match('/^\d{1,9}$/', $u['badge'])) {
                $row['status'] = 'skipped';
                $row['reason'] = 'badge number is not a numeric terminal user ID (1-9 digits)';
            } elseif (isset($seen[$u['badge']])) {
                $row['status'] = 'skipped';
                $row['reason'] = 'badge number appears twice in the file';
            } elseif (isset($existing[$u['badge']])) {
                $row['status'] = 'exists';
                $row['reason'] = 'an employee with this ID already exists';
            }
            $seen[$u['badge']] = true;
            $c[$row['status']]++;
            $rows[] = $row;
        }
        usort($rows, static fn($a, $b) => (int) $a['badge'] <=> (int) $b['badge'] ?: strcmp($a['badge'], $b['badge']));
        return ['rows' => $rows, 'total' => count($rows)] + $c;
    }

    /** @return array{created:int,exists:int,skipped:int,linked:int} */
    public static function commit(string|object $path, string $status, ?int $linkDeviceId): array
    {
        $a = self::analyze($path);
        $out = ['created' => 0, 'exists' => $a['exists'], 'skipped' => $a['skipped'], 'linked' => 0];
        Db::transaction(function () use ($a, $status, $linkDeviceId, &$out) {
            foreach ($a['rows'] as $r) {
                if ($r['status'] !== 'new') {
                    continue;
                }
                try {
                    $id = EmployeeService::create([
                        'employee_device_id' => $r['badge'], 'last_name' => $r['last'], 'first_name' => $r['first'], 'position' => $r['position'],
                        'department' => $r['department'], 'employment_status' => $status, 'date_hired' => $r['hired'] ?? '',
                    ]);
                } catch (\InvalidArgumentException) {
                    $out['skipped']++;
                    continue;
                }
                $out['created']++;
                if ($linkDeviceId && ctype_digit($r['badge']) && strlen($r['badge']) <= 9
                    && !Db::value('SELECT id FROM employee_device_map WHERE device_id = ? AND device_user_id = ?', [$linkDeviceId, $r['badge']])) {
                    Db::insert('employee_device_map', ['employee_id' => $id, 'device_id' => $linkDeviceId, 'device_uid' => null, 'device_user_id' => $r['badge'], 'created_at' => date('Y-m-d H:i:s')]);
                    $out['linked']++;
                }
            }
        });
        return $out;
    }
}
