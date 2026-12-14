<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Http;

/**
 * Supervisors: HR-like read access limited to the employees and departments assigned to them, plus 24-hour grants.
 *
 *  - SCOPE: permanent rows (supervisor_scope.grant_id NULL) set by Admin / HR / Super Admin, and, while a grant is active,
 *    the extra employees/departments named in that grant. A department covers every employee whose department matches
 *    (ignoring case and spaces), including people added to it later. No scope = sees nobody.
 *  - GRANTS: Needs Review editing, Shifts assignment and DTR access (view, or view + correct) for exactly 24 hours. They
 *    are checked against the clock on every request (nothing has to run to expire them) and never include DTR printing,
 *    exporting, employee changes or any device feature.
 * Everything here is evaluated on the server for every request, so a direct URL or a hand-made POST gets the same answer
 * as the menu.
 */
final class SupervisorService
{
    public const GRANT_SECONDS = 86400;      // exactly 24 hours

    private static ?array $permCache = null;
    private static ?array $idCache = null;

    public static function reset(): void
    {
        self::$permCache = null;
        self::$idCache = null;
    }

    // ------------------------------------------------------------------ who is a supervisor / the signed-in scope

    public static function isScoped(): bool
    {
        return (Auth::user()['role'] ?? null) === 'supervisor';
    }

    // ------------------------------------------------------------------ grants

    /** @return list<array> grants that are in force right now (not revoked, not expired) */
    public static function activeGrants(int $userId, ?int $now = null): array
    {
        try {
            return Db::all('SELECT * FROM supervisor_grants WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY id DESC', [$userId, $now ?? time()]);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Permissions a temporary grant adds for the signed-in supervisor. @return list<string> */
    public static function tempPerms(?int $userId = null, ?int $now = null): array
    {
        $cache = $userId === null && $now === null;
        if ($cache && self::$permCache !== null) {
            return self::$permCache;
        }
        $perms = [];
        foreach (self::activeGrants($userId ?? Auth::id(), $now) as $g) {
            if ($g['review_edit']) {
                $perms[] = 'review.correct';
            }
            if ($g['shifts_edit']) {
                $perms[] = 'shifts.assign';
            }
            if ((int) $g['dtr_level'] >= 1) {
                $perms[] = 'dtr.view';
            }
            if ((int) $g['dtr_level'] >= 2) {
                $perms[] = 'dtr.correct';
            }
        }
        $perms = array_values(array_unique($perms));   // never dtr.print, logs.export, employees.manage ...
        if ($cache) {
            self::$permCache = $perms;
        }
        return $perms;
    }

    /**
     * Give a supervisor temporary access for 24 hours. Any earlier grant is replaced.
     * @param array{review_edit?:bool,shifts_edit?:bool,dtr_level?:int} $f
     * @param list<int> $extraEmployees employees added to the scope for these 24 hours only
     * @param list<string> $extraDepartments departments added for these 24 hours only
     */
    public static function grant(int $userId, array $f, array $extraEmployees, array $extraDepartments, int $by, ?int $now = null): int
    {
        self::requireSupervisor($userId);
        $level = max(0, min(2, (int) ($f['dtr_level'] ?? 0)));
        $rev = !empty($f['review_edit']) ? 1 : 0;
        $sh = !empty($f['shifts_edit']) ? 1 : 0;
        if (!$rev && !$sh && $level === 0) {
            throw new \InvalidArgumentException('Tick at least one thing to allow: Needs Review editing, Shifts, or DTR.');
        }
        $now ??= time();
        $emps = array_values(array_unique(array_filter(array_map('intval', $extraEmployees))));
        foreach ($emps as $eid) {
            if (!Db::value('SELECT id FROM employees WHERE id = ?', [$eid])) {
                throw new \InvalidArgumentException('An extra employee does not exist.');
            }
        }
        $deps = self::cleanDepartments($extraDepartments);
        $gid = 0;
        Db::transaction(function () use ($userId, $rev, $sh, $level, $by, $now, $emps, $deps, &$gid) {
            foreach (self::activeGrants($userId, $now) as $old) {
                self::dropGrant((int) $old['id'], $now);
            }
            $gid = Db::insert('supervisor_grants', ['user_id' => $userId, 'review_edit' => $rev, 'shifts_edit' => $sh, 'dtr_level' => $level, 'granted_by' => $by, 'granted_at' => $now, 'expires_at' => $now + self::GRANT_SECONDS]);
            foreach ($emps as $eid) {
                Db::insert('supervisor_scope', ['user_id' => $userId, 'employee_id' => $eid, 'department' => null, 'grant_id' => $gid, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s', $now)]);
            }
            foreach ($deps as $d) {
                Db::insert('supervisor_scope', ['user_id' => $userId, 'employee_id' => null, 'department' => $d, 'grant_id' => $gid, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s', $now)]);
            }
        });
        self::reset();
        Audit::event('supervisor.grant', 'user', $userId, sprintf('review_edit=%d shifts_edit=%d dtr=%d until %s extra=%d emp/%d dept', $rev, $sh, $level, date('Y-m-d H:i', $now + self::GRANT_SECONDS), count($emps), count($deps)));
        return $gid;
    }

    public static function revoke(int $userId, ?int $now = null): int
    {
        $n = 0;
        foreach (self::activeGrants($userId, $now) as $g) {
            self::dropGrant((int) $g['id'], $now ?? time());
            $n++;
        }
        self::reset();
        if ($n) {
            Audit::event('supervisor.revoke', 'user', $userId, "$n grant(s) revoked early");
        }
        return $n;
    }

    private static function dropGrant(int $id, int $now): void
    {
        Db::run('UPDATE supervisor_grants SET revoked_at = ? WHERE id = ?', [$now, $id]);
        Db::run('DELETE FROM supervisor_scope WHERE grant_id = ?', [$id]);
    }

    // ------------------------------------------------------------------ permanent assignment

    /** Replace the supervisor's permanent assignment. */
    public static function assign(int $userId, array $employeeIds, array $departments, int $by): void
    {
        self::requireSupervisor($userId);
        $emps = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        foreach ($emps as $eid) {
            if (!Db::value('SELECT id FROM employees WHERE id = ?', [$eid])) {
                throw new \InvalidArgumentException('An assigned employee does not exist.');
            }
        }
        $deps = self::cleanDepartments($departments);
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($userId, $emps, $deps, $by, $now) {
            Db::run('DELETE FROM supervisor_scope WHERE user_id = ? AND grant_id IS NULL', [$userId]);
            foreach ($emps as $eid) {
                Db::insert('supervisor_scope', ['user_id' => $userId, 'employee_id' => $eid, 'department' => null, 'grant_id' => null, 'created_by' => $by, 'created_at' => $now]);
            }
            foreach ($deps as $d) {
                Db::insert('supervisor_scope', ['user_id' => $userId, 'employee_id' => null, 'department' => $d, 'grant_id' => null, 'created_by' => $by, 'created_at' => $now]);
            }
        });
        self::reset();
        Audit::event('supervisor.assign', 'user', $userId, count($emps) . ' employee(s), ' . count($deps) . ' department(s)');
    }

    /** @return array{employees:list<int>,departments:list<string>} the permanent assignment */
    public static function assignment(int $userId): array
    {
        $out = ['employees' => [], 'departments' => []];
        foreach (Db::all('SELECT employee_id, department FROM supervisor_scope WHERE user_id = ? AND grant_id IS NULL ORDER BY id', [$userId]) as $r) {
            if ($r['employee_id']) {
                $out['employees'][] = (int) $r['employee_id'];
            } elseif ($r['department'] !== null) {
                $out['departments'][] = (string) $r['department'];
            }
        }
        return $out;
    }

    /** Extra scope of the grant(s) in force. */
    public static function grantScope(int $userId, ?int $now = null): array
    {
        $out = ['employees' => [], 'departments' => []];
        $ids = array_map(static fn($g) => (int) $g['id'], self::activeGrants($userId, $now));
        if (!$ids) {
            return $out;
        }
        foreach (Db::all('SELECT employee_id, department FROM supervisor_scope WHERE user_id = ? AND grant_id IN (' . implode(',', $ids) . ')', [$userId]) as $r) {
            if ($r['employee_id']) {
                $out['employees'][] = (int) $r['employee_id'];
            } elseif ($r['department'] !== null) {
                $out['departments'][] = (string) $r['department'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ the scope itself

    /** Employee ids this supervisor may see: assigned employees + everyone in assigned departments (+ the grant's extras while it lasts). @return list<int> */
    public static function employeeIds(int $userId, ?int $now = null): array
    {
        $ids = [];
        $deps = [];
        $grantIds = array_map(static fn($g) => (int) $g['id'], self::activeGrants($userId, $now));
        $sql = 'SELECT employee_id, department FROM supervisor_scope WHERE user_id = ? AND (grant_id IS NULL' . ($grantIds ? ' OR grant_id IN (' . implode(',', $grantIds) . ')' : '') . ')';
        foreach (Db::all($sql, [$userId]) as $r) {
            if ($r['employee_id']) {
                $ids[(int) $r['employee_id']] = true;
            } elseif ($r['department'] !== null) {
                $deps[self::norm((string) $r['department'])] = true;
            }
        }
        if ($deps) {
            foreach (Db::all("SELECT id, department FROM employees WHERE department IS NOT NULL AND department <> ''") as $e) {
                if (isset($deps[self::norm((string) $e['department'])])) {
                    $ids[(int) $e['id']] = true;
                }
            }
        }
        return array_map('intval', array_keys($ids));
    }

    /** null = no restriction (everyone except supervisors). @return ?list<int> */
    public static function scopeIds(): ?array
    {
        if (!self::isScoped()) {
            return null;
        }
        return self::$idCache ??= self::employeeIds(Auth::id());
    }

    public static function allows(int $employeeId): bool
    {
        $ids = self::scopeIds();
        return $ids === null || in_array($employeeId, $ids, true);
    }

    /** 404 (not 403: an employee outside the scope simply does not exist for a supervisor). */
    public static function requireEmployee(int $employeeId): void
    {
        if (!self::allows($employeeId)) {
            Http::abort(404, 'Employee not found.');
        }
    }

    /** SQL fragment limiting a query on employees to the scope. '' for everybody else. $col is e.g. 'e.id' or 'm.employee_id'. */
    public static function sql(string $col): string
    {
        $ids = self::scopeIds();
        if ($ids === null) {
            return '';
        }
        return $ids ? " AND $col IN (" . implode(',', $ids) . ')' : ' AND 1 = 0';
    }

    /** @param list<array> $rows rows with an id (employees) @return list<array> */
    public static function filterEmployees(array $rows, string $key = 'id'): array
    {
        $ids = self::scopeIds();
        return $ids === null ? $rows : array_values(array_filter($rows, static fn($r) => in_array((int) $r[$key], $ids, true)));
    }

    // ------------------------------------------------------------------ helpers

    private static function norm(string $d): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $d)));
    }

    /** @return list<string> */
    private static function cleanDepartments(array $deps): array
    {
        $out = [];
        foreach ($deps as $d) {
            $d = trim((string) $d);
            if ($d !== '') {
                if (mb_strlen($d) > 120) {
                    throw new \InvalidArgumentException('A department name is too long.');
                }
                $out[self::norm($d)] ??= $d;
            }
        }
        return array_values($out);
    }

    private static function requireSupervisor(int $userId): void
    {
        $role = Db::value('SELECT role FROM users WHERE id = ?', [$userId]);
        if ($role !== 'supervisor') {
            throw new \InvalidArgumentException('That user is not a Supervisor.');
        }
    }

    /** Supervisors with their scope summary and active grant, for the management page. @return list<array> */
    public static function overview(): array
    {
        $rows = Db::all("SELECT id, username, full_name, is_active FROM users WHERE role = 'supervisor' ORDER BY full_name, username");
        foreach ($rows as &$r) {
            $r['assignment'] = self::assignment((int) $r['id']);
            $r['grants'] = self::activeGrants((int) $r['id']);
            $r['grant_scope'] = self::grantScope((int) $r['id']);
            $r['employee_count'] = count(self::employeeIds((int) $r['id']));
        }
        unset($r);
        return $rows;
    }
}
