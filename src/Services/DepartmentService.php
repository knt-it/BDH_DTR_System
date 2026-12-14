<?php
declare(strict_types=1);

namespace App\Services;

use App\Services\Audit;
use App\Core\Db;

/**
 * Managed list of departments / offices.
 *
 * Elsewhere in the system a department is still just the text in employees.department (the DTR filters, bulk printing,
 * DAR groups and supervisor scopes all match on that text), so this service keeps the text and the `departments` table
 * in step: renaming cascades to every place that stores the name, and assigning an employee writes the name.
 */
final class DepartmentService
{
    /** Make sure every department name already typed on an employee is also in the managed list. */
    public static function sync(): void
    {
        $have = [];
        foreach (Db::all('SELECT name FROM departments') as $r) {
            $have[mb_strtolower($r['name'])] = true;
        }
        foreach (Db::all("SELECT DISTINCT TRIM(department) AS d FROM employees WHERE department IS NOT NULL AND TRIM(department) <> ''") as $r) {
            $k = mb_strtolower($r['d']);
            if (!isset($have[$k])) {
                Db::insert('departments', ['name' => $r['d'], 'description' => null, 'created_at' => date('Y-m-d H:i:s')]);
                $have[$k] = true;
            }
        }
    }

    /** @return list<array{id:int,name:string,description:?string,members:int,active:int,preview:list<string>}> */
    public static function overview(): array
    {
        self::sync();
        $out = [];
        foreach (Db::all('SELECT * FROM departments ORDER BY name') as $d) {
            $emps = Db::all('SELECT last_name, first_name, is_active FROM employees WHERE LOWER(TRIM(department)) = LOWER(?) ORDER BY last_name, first_name', [$d['name']]);
            $active = array_values(array_filter($emps, static fn($e) => (int) $e['is_active'] === 1));
            $out[] = [
                'id' => (int) $d['id'], 'name' => $d['name'], 'description' => $d['description'],
                'members' => count($emps), 'active' => count($active),
                'preview' => array_map(static fn($e) => $e['last_name'] . ', ' . $e['first_name'], array_slice($active, 0, 4)),
            ];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM departments WHERE id = ?', [$id]);
    }

    /** @return array{name:string,description:?string} */
    private static function clean(array $in, int $exceptId): array
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) ($in['name'] ?? '')) ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Enter a department name.');
        }
        if (mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('The department name is too long (120 characters at most).');
        }
        $dup = Db::value('SELECT id FROM departments WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $exceptId]);
        if ($dup) {
            throw new \InvalidArgumentException('A department named "' . $name . '" already exists.');
        }
        $desc = trim((string) ($in['description'] ?? ''));
        if (mb_strlen($desc) > 255) {
            throw new \InvalidArgumentException('The description is too long (255 characters at most).');
        }
        return ['name' => $name, 'description' => $desc === '' ? null : $desc];
    }

    public static function create(array $in): int
    {
        $c = self::clean($in, 0);
        $id = Db::insert('departments', $c + ['created_at' => date('Y-m-d H:i:s')]);
        Audit::event('department.create', 'department', $id, $c['name']);
        return $id;
    }

    /** Edit; a new name is carried over to employees, DAR groups and supervisor assignments. */
    public static function update(int $id, array $in): void
    {
        $old = self::find($id) ?? throw new \InvalidArgumentException('Department not found.');
        $c = self::clean($in, $id);
        Db::transaction(static function () use ($id, $old, $c): void {
            Db::update('departments', $c, 'id = ?', [$id]);
            if ($c['name'] !== $old['name']) {
                foreach (['employees', 'dar_groups', 'supervisor_scope'] as $t) {
                    Db::run("UPDATE $t SET department = ? WHERE department IS NOT NULL AND LOWER(TRIM(department)) = LOWER(?)", [$c['name'], $old['name']]);
                }
            }
        });
        Audit::event('department.update', 'department', $id, $old['name'] . ' -> ' . $c['name']);
    }

    /** Delete; its employees become "no department". Refused while accomplishment-report groups still point at it. */
    public static function delete(int $id): int
    {
        $d = self::find($id) ?? throw new \InvalidArgumentException('Department not found.');
        $groups = (int) Db::value("SELECT COUNT(*) FROM dar_groups WHERE department IS NOT NULL AND LOWER(TRIM(department)) = LOWER(?)", [$d['name']]);
        if ($groups > 0) {
            throw new \InvalidArgumentException('"' . $d['name'] . '" is used by ' . $groups . ' accomplishment report group(s). Move or delete those on the DAR page first.');
        }
        $n = Db::transaction(static function () use ($id, $d): int {
            $n = Db::run('UPDATE employees SET department = NULL WHERE department IS NOT NULL AND LOWER(TRIM(department)) = LOWER(?)', [$d['name']]);
            Db::run('DELETE FROM supervisor_scope WHERE department IS NOT NULL AND LOWER(TRIM(department)) = LOWER(?)', [$d['name']]);
            Db::run('DELETE FROM departments WHERE id = ?', [$id]);
            return $n;
        });
        Audit::event('department.delete', 'department', $id, $d['name'] . ' (' . $n . ' employee(s) unassigned)');
        return (int) $n;
    }

    /** Members of a department, current or not: ids. @return list<int> */
    public static function memberIds(string $name): array
    {
        return array_map('intval', array_column(Db::all('SELECT id FROM employees WHERE LOWER(TRIM(department)) = LOWER(?)', [$name]), 'id'));
    }

    /**
     * Set exactly who belongs to the department: ticked employees are moved in (from wherever they were), previously
     * assigned employees that are no longer ticked are left without a department.
     * @param list<int|string> $ids
     * @return array{added:int,removed:int}
     */
    public static function setMembers(int $id, array $ids): array
    {
        $d = self::find($id) ?? throw new \InvalidArgumentException('Department not found.');
        $want = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $had = self::memberIds($d['name']);
        $add = array_values(array_diff($want, $had));
        $rem = array_values(array_diff($had, $want));
        Db::transaction(static function () use ($d, $add, $rem): void {
            foreach ($add as $eid) {
                Db::run('UPDATE employees SET department = ? WHERE id = ?', [$d['name'], $eid]);
            }
            foreach ($rem as $eid) {
                Db::run('UPDATE employees SET department = NULL WHERE id = ?', [$eid]);
            }
        });
        Audit::event('department.members', 'department', $id, $d['name'] . ': +' . count($add) . ' / -' . count($rem));
        return ['added' => count($add), 'removed' => count($rem)];
    }
}
