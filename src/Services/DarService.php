<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Db;
use App\Dtr\DtrBuilder;

/**
 * Daily Accomplishment Reports (DAR).
 *
 * A GROUP is assigned to one employee or to every employee of a department and covers a period. It holds any number of
 * TASKS (one task = one day's accomplishment). A task can be pinned to a date or left floating:
 *  - pinned tasks print on that date (the employee must have reported for work that day);
 *  - every other day the employee worked gets exactly one task, sequentially (listed order, restarting after the last task)
 *    or randomly, reusing tasks as often as needed so no working day is ever blank.
 * The DTR computes this when it is built, so edits, reassignments and new attendance show on the next print.
 * Only the non-permanent DTR has an accomplishment-report column, so only it prints them.
 */
final class DarService
{
    public const MAX_LEN = 300;
    public const MAX_TASKS_PER_SUBMIT = 2000;
    public const ARRANGE = ['random' => 'Random assignment', 'sequential' => 'Sequential assignment (listed order, repeating)', 'off' => 'Do not print accomplishments'];

    // ------------------------------------------------------------------ validation / parsing

    /** @return array{name:string,scope:string,employee_id:?int,department:?string,start_date:string,end_date:string,repeat_single:int} */
    public static function validateGroup(array $in): array
    {
        $scope = (string) ($in['scope'] ?? '');
        if (!in_array($scope, ['employee', 'department'], true)) {
            throw new \InvalidArgumentException('Choose whether the group is for an employee or a department.');
        }
        $employeeId = null;
        $department = null;
        if ($scope === 'employee') {
            $employeeId = (int) ($in['employee_id'] ?? 0);
            if (!$employeeId || !Db::value('SELECT id FROM employees WHERE id = ?', [$employeeId])) {
                throw new \InvalidArgumentException('Choose the employee.');
            }
        } else {
            $department = trim((string) ($in['department'] ?? ''));
            if ($department === '') {
                throw new \InvalidArgumentException('Choose the department.');
            }
            if (mb_strlen($department) > 120) {
                throw new \InvalidArgumentException('The department name is too long.');
            }
        }
        $start = (string) ($in['start_date'] ?? '');
        $end = (string) ($in['end_date'] ?? '');
        if (!self::isDate($start)) {
            throw new \InvalidArgumentException('Choose the first date of the period.');
        }
        if (!self::isDate($end)) {
            throw new \InvalidArgumentException('Choose the last date of the period.');
        }
        if ($end < $start) {
            throw new \InvalidArgumentException('The last date is before the first date.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')));
        if (mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('The group name is too long (120 characters at most).');
        }
        if ($name === '') {
            $name = 'Accomplishments ' . date('M j', strtotime($start)) . ($start === $end ? '' : ' - ' . date('M j, Y', strtotime($end)));
        }
        return ['name' => $name, 'scope' => $scope, 'employee_id' => $employeeId, 'department' => $department, 'start_date' => $start, 'end_date' => $end, 'repeat_single' => empty($in['repeat_single']) ? 0 : 1];
    }

    /**
     * One task per line. A line may start with a date and a bar to pin it: "2026-10-12 | Prepared the census".
     * @return list<array{description:string,work_date:?string}>
     */
    public static function parseTasks(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line === '') {
                continue;
            }
            $date = null;
            if (preg_match('/^(\d{4}-\d{2}-\d{2})\s*\|\s*(.*)$/u', $line, $m)) {
                if (!self::isDate($m[1])) {
                    throw new \InvalidArgumentException('Line ' . ($i + 1) . ': "' . $m[1] . '" is not a valid date.');
                }
                $date = $m[1];
                $line = trim($m[2]);
                if ($line === '') {
                    throw new \InvalidArgumentException('Line ' . ($i + 1) . ': write the accomplishment after the date.');
                }
            }
            if (mb_strlen($line) > self::MAX_LEN) {
                throw new \InvalidArgumentException('Line ' . ($i + 1) . ' is too long (' . mb_strlen($line) . ' characters). Keep each task within ' . self::MAX_LEN . ' so it fits the printed DTR.');
            }
            $out[] = ['description' => $line, 'work_date' => $date];
            if (count($out) > self::MAX_TASKS_PER_SUBMIT) {
                throw new \InvalidArgumentException('Too many tasks in one submission (more than ' . self::MAX_TASKS_PER_SUBMIT . '). Submit them in smaller batches.');
            }
        }
        return $out;
    }

    /** A pinned date must lie in the group's period and, for an employee's group, be a day the employee reported for work. */
    private static function checkPinned(array $group, array $tasks): void
    {
        $dates = array_values(array_unique(array_filter(array_column($tasks, 'work_date'))));
        if (!$dates) {
            return;
        }
        $worked = [];
        if (($group['scope'] ?? '') === 'employee' && $group['employee_id']) {
            foreach (array_unique(array_map(static fn($d) => substr($d, 0, 7), $dates)) as $ym) {
                $b = DtrBuilder::build((int) $group['employee_id'], (int) substr($ym, 0, 4), (int) substr($ym, 5, 2), null, null, ['dar' => 'off']);
                foreach ($b['rows'] as $r) {
                    if ($r['day_weight'] > 0) {
                        $worked[$r['date']] = true;
                    }
                }
            }
        }
        foreach ($dates as $d) {
            if ($d < $group['start_date'] || $d > $group['end_date']) {
                throw new \InvalidArgumentException("$d is outside the group's period ({$group['start_date']} to {$group['end_date']}).");
            }
            if (($group['scope'] ?? '') === 'employee' && empty($worked[$d])) {
                throw new \InvalidArgumentException("The employee has no attendance on $d, so no accomplishment can be assigned to that day. Sync the device or correct the DTR first, or leave the date out so it is assigned automatically.");
            }
        }
    }

    // ------------------------------------------------------------------ groups

    /**
     * Create a group (one per employee when employee_ids is given) with its tasks.
     * @return list<int> group ids
     */
    public static function createGroup(array $in, string $tasksText): array
    {
        $tasks = self::parseTasks($tasksText);
        if (!$tasks) {
            throw new \InvalidArgumentException('Write at least one accomplishment (one per line).');
        }
        $targets = [$in];
        if (($in['scope'] ?? '') === 'employee' && isset($in['employee_ids'])) {
            $targets = [];
            foreach (array_unique(array_filter(array_map('intval', (array) $in['employee_ids']))) as $eid) {
                $targets[] = ['employee_id' => $eid] + $in;
            }
            if (!$targets) {
                throw new \InvalidArgumentException('Tick at least one employee.');
            }
        }
        $groups = array_map(static fn(array $t) => self::validateGroup($t), $targets);
        foreach ($groups as $g) {
            self::checkPinned($g, $tasks);                       // everything is checked before anything is saved
        }
        $now = date('Y-m-d H:i:s');
        $ids = [];
        Db::transaction(function () use ($groups, $tasks, $now, &$ids) {
            foreach ($groups as $g) {
                $gid = Db::insert('dar_groups', $g + ['created_by' => Auth::id() ?: null, 'created_at' => $now, 'updated_at' => $now]);
                self::insertTasks($gid, $tasks, 0, $now);
                $ids[] = $gid;
            }
        });
        foreach ($ids as $i => $gid) {
            Audit::event('dar.group_create', 'dar_group', $gid, self::label($groups[$i]) . ' | ' . count($tasks) . ' task(s)');
        }
        return $ids;
    }

    public static function updateGroup(int $id, array $in): void
    {
        $old = self::findGroup($id);
        if (!$old) {
            throw new \InvalidArgumentException('Group not found.');
        }
        $g = self::validateGroup($in);
        $pinned = Db::all('SELECT work_date FROM dar_tasks WHERE group_id = ? AND work_date IS NOT NULL', [$id]);
        foreach ($pinned as $p) {
            if ($p['work_date'] < $g['start_date'] || $p['work_date'] > $g['end_date']) {
                throw new \InvalidArgumentException("The group has a task pinned to {$p['work_date']}, which would fall outside the new period. Change or delete that task first.");
            }
        }
        Db::update('dar_groups', $g + ['updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        Audit::event('dar.group_update', 'dar_group', $id, self::label($g));
    }

    public static function deleteGroup(int $id): void
    {
        $g = self::findGroup($id);
        if (!$g) {
            throw new \InvalidArgumentException('Group not found.');
        }
        Db::transaction(function () use ($id) {
            Db::run('DELETE FROM dar_tasks WHERE group_id = ?', [$id]);
            Db::run('DELETE FROM dar_groups WHERE id = ?', [$id]);
        });
        Audit::event('dar.group_delete', 'dar_group', $id, self::label($g));
    }

    /** Move groups to another employee or department. @param list<int> $ids */
    public static function reassign(array $ids, string $scope, ?int $employeeId, ?string $department): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            throw new \InvalidArgumentException('Tick at least one group.');
        }
        $t = self::validateGroup(['scope' => $scope, 'employee_id' => $employeeId, 'department' => $department, 'start_date' => '2000-01-01', 'end_date' => '2000-01-01']);
        $n = 0;
        Db::transaction(function () use ($ids, $t, &$n) {
            foreach ($ids as $id) {
                $n += Db::update('dar_groups', ['scope' => $t['scope'], 'employee_id' => $t['employee_id'], 'department' => $t['department'], 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            }
        });
        Audit::event('dar.reassign', 'dar_group', null, $n . ' group(s) -> ' . ($t['scope'] === 'employee' ? 'employee #' . $t['employee_id'] : 'department ' . $t['department']));
        return $n;
    }

    public static function findGroup(int $id): ?array
    {
        return Db::one('SELECT * FROM dar_groups WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ tasks

    /** Add one or many tasks (one per line) to an existing group. @return int number added */
    public static function addTasks(int $groupId, string $tasksText): int
    {
        $g = self::findGroup($groupId);
        if (!$g) {
            throw new \InvalidArgumentException('Group not found.');
        }
        $tasks = self::parseTasks($tasksText);
        if (!$tasks) {
            throw new \InvalidArgumentException('Write at least one accomplishment (one per line).');
        }
        self::checkPinned($g, $tasks);
        $now = date('Y-m-d H:i:s');
        $next = (int) Db::value('SELECT COALESCE(MAX(sort_order), 0) FROM dar_tasks WHERE group_id = ?', [$groupId]) + 1;
        Db::transaction(function () use ($groupId, $tasks, $next, $now) {
            self::insertTasks($groupId, $tasks, $next, $now);
            Db::run('UPDATE dar_groups SET updated_at = ? WHERE id = ?', [$now, $groupId]);
        });
        Audit::event('dar.task_add', 'dar_group', $groupId, count($tasks) . ' task(s) added to ' . $g['name']);
        return count($tasks);
    }

    public static function updateTask(int $taskId, string $description, ?string $workDate): void
    {
        $t = Db::one('SELECT * FROM dar_tasks WHERE id = ?', [$taskId]);
        $g = $t ? self::findGroup((int) $t['group_id']) : null;
        if (!$t || !$g) {
            throw new \InvalidArgumentException('Task not found.');
        }
        $line = ($workDate ? $workDate . ' | ' : '') . $description;
        $parsed = self::parseTasks($line);
        if (count($parsed) !== 1) {
            throw new \InvalidArgumentException('Write the accomplishment on a single line.');
        }
        self::checkPinned($g, $parsed);
        Db::update('dar_tasks', ['description' => $parsed[0]['description'], 'work_date' => $parsed[0]['work_date']], 'id = ?', [$taskId]);
        Db::run('UPDATE dar_groups SET updated_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $g['id']]);
        Audit::event('dar.task_update', 'dar_group', (int) $g['id'], mb_substr($parsed[0]['description'], 0, 80));
    }

    public static function deleteTask(int $taskId): int
    {
        $t = Db::one('SELECT * FROM dar_tasks WHERE id = ?', [$taskId]);
        if (!$t) {
            throw new \InvalidArgumentException('Task not found.');
        }
        Db::run('DELETE FROM dar_tasks WHERE id = ?', [$taskId]);
        Audit::event('dar.task_delete', 'dar_group', (int) $t['group_id'], mb_substr((string) $t['description'], 0, 80));
        return (int) $t['group_id'];
    }

    /** @return list<array> */
    public static function tasks(int $groupId): array
    {
        return Db::all('SELECT * FROM dar_tasks WHERE group_id = ? ORDER BY sort_order, id', [$groupId]);
    }

    private static function insertTasks(int $groupId, array $tasks, int $startOrder, string $now): void
    {
        $o = $startOrder ?: 1;
        foreach ($tasks as $t) {
            Db::insert('dar_tasks', ['group_id' => $groupId, 'description' => $t['description'], 'work_date' => $t['work_date'], 'sort_order' => $o++, 'created_at' => $now]);
        }
    }

    // ------------------------------------------------------------------ listing

    /**
     * Groups for the management screen, with task counts and the target's name.
     * @param array{q?:string,scope?:string,employee_id?:int,department?:string,month?:string} $f
     * @return list<array>
     */
    public static function groups(array $f = []): array
    {
        $w = ['1=1'];
        $p = [];
        if (in_array($f['scope'] ?? '', ['employee', 'department'], true)) {
            $w[] = 'g.scope = ?';
            $p[] = $f['scope'];
        }
        if (!empty($f['employee_id'])) {
            $w[] = 'g.employee_id = ?';
            $p[] = (int) $f['employee_id'];
        }
        if (($f['department'] ?? '') !== '') {
            $w[] = '(g.department = ? OR e.department = ?)';
            $p[] = $f['department'];
            $p[] = $f['department'];
        }
        if (($f['q'] ?? '') !== '') {
            $w[] = '(g.name LIKE ? OR EXISTS (SELECT 1 FROM dar_tasks t WHERE t.group_id = g.id AND t.description LIKE ?))';
            $p[] = '%' . $f['q'] . '%';
            $p[] = '%' . $f['q'] . '%';
        }
        if (preg_match('/^\d{4}-\d{2}$/', (string) ($f['month'] ?? ''))) {
            $w[] = 'g.start_date <= ? AND g.end_date >= ?';
            $p[] = $f['month'] . '-31';
            $p[] = $f['month'] . '-01';
        }
        return Db::all(
            'SELECT g.*, e.last_name, e.first_name, e.middle_name, e.suffix, e.employee_device_id, e.department AS emp_department, e.employment_status,
                    (SELECT COUNT(*) FROM dar_tasks t WHERE t.group_id = g.id) AS task_count,
                    (SELECT COUNT(*) FROM dar_tasks t WHERE t.group_id = g.id AND t.work_date IS NOT NULL) AS pinned_count
               FROM dar_groups g LEFT JOIN employees e ON e.id = g.employee_id
              WHERE ' . implode(' AND ', $w) . ' ORDER BY g.start_date DESC, g.id DESC',
            $p
        );
    }

    /** @return list<string> */
    public static function departments(): array
    {
        $out = [];
        foreach (Db::all("SELECT DISTINCT department AS d FROM employees WHERE department IS NOT NULL AND department <> ''") as $r) {
            $out[mb_strtolower(trim($r['d']))] = trim($r['d']);
        }
        foreach (Db::all("SELECT DISTINCT department AS d FROM dar_groups WHERE department IS NOT NULL AND department <> ''") as $r) {
            $out[mb_strtolower(trim($r['d']))] ??= trim($r['d']);
        }
        natcasesort($out);
        return array_values($out);
    }

    // ------------------------------------------------------------------ the DTR side

    /**
     * Accomplishments to print for an employee: day-of-month => [one text], for the whole month.
     *
     * Rules (mandatory): every day the employee actually worked gets EXACTLY ONE accomplishment, never none and never two,
     * however few tasks the group has. Tasks are reused as often as needed.
     *  - 'sequential': the tasks in the order they were listed, first task on the first working day, and back to the first
     *    task after the last one, over and over;
     *  - 'random': an independently, randomly chosen task for each working day (repeats allowed). The draw is seeded by
     *    employee, month, group and $seed, so reprinting gives the same page; change $seed to draw again.
     * A task with a fixed date goes on that date; the rotation carries on over the other days.
     * When several groups apply to a day the first one wins: the employee's own groups before the department's, then the
     * earliest period, then the oldest group. A day inside no group's period has no entry (there is nothing to assign).
     * @param array<string,bool> $worked date => true for every day with attendance
     * @return array<int,list<string>>
     */
    public static function forEmployee(array $employee, int $year, int $month, array $worked, string $arrange = 'random', int $seed = 1): array
    {
        $arrange = self::mode($arrange);
        if ($arrange === 'off') {
            return [];
        }
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = date('Y-m-t', strtotime($first));
        $dept = mb_strtolower(trim((string) ($employee['department'] ?? '')));
        $rows = Db::all(
            "SELECT * FROM dar_groups WHERE start_date <= ? AND end_date >= ? AND ((scope = 'employee' AND employee_id = ?) OR scope = 'department') ORDER BY CASE scope WHEN 'employee' THEN 0 ELSE 1 END, start_date, id",
            [$last, $first, (int) $employee['id']]
        );
        $groups = [];
        foreach ($rows as $g) {
            if ($g['scope'] === 'department' && ($dept === '' || mb_strtolower(trim((string) $g['department'])) !== $dept)) {
                continue;
            }
            $tasks = self::tasks((int) $g['id']);
            if (!$tasks) {
                continue;
            }
            $pins = [];
            $pool = [];
            foreach ($tasks as $t) {
                if ($t['work_date'] !== null) {
                    $pins[$t['work_date']] ??= (string) $t['description'];
                } else {
                    $pool[] = (string) $t['description'];
                }
            }
            $g['pins'] = $pins;
            $g['pool'] = $pool ?: array_values($pins);          // only dated tasks: they are reused on the other days
            $g['n'] = 0;                                          // working days given to this group so far
            $g['rng'] = $arrange === 'random' ? self::rng(self::seedFor((int) $employee['id'], $year, $month, (int) $g['id'], $seed)) : null;
            $groups[] = $g;
        }
        $days = array_keys(array_filter($worked, static fn($v, $d) => $v && $d >= $first && $d <= $last, ARRAY_FILTER_USE_BOTH));
        sort($days);
        $out = [];
        $due = 0;                                                  // working days that fall inside some group's period
        foreach ($days as $date) {
            foreach ($groups as &$g) {
                if ($date < $g['start_date'] || $date > $g['end_date']) {
                    continue;
                }
                if (isset($g['pins'][$date])) {
                    $text = $g['pins'][$date];
                } else {
                    $pool = $g['pool'];
                    $text = $g['rng'] ? $pool[($g['rng'])(count($pool) - 1)] : $pool[$g['n'] % count($pool)];
                    $g['n']++;
                }
                $out[(int) substr($date, 8, 2)] = [$text];
                $due++;
                break;
            }
            unset($g);
        }
        // final validation: one entry (never blank, never two) for each of those working days
        foreach ($out as $day => $list) {
            if (count($list) !== 1 || trim((string) $list[0]) === '') {
                throw new \LogicException("Accomplishment report check failed for day $day.");
            }
        }
        if (count($out) !== $due) {
            throw new \LogicException('Accomplishment report check failed: entries do not match the working days.');
        }
        return $out;
    }

    public static function mode(string $m): string
    {
        $m = $m === 'ordered' ? 'sequential' : $m;
        return in_array($m, ['random', 'sequential', 'off'], true) ? $m : 'random';
    }

    private static function seedFor(int $employeeId, int $year, int $month, int $groupId, int $seed): int
    {
        return crc32("dar|$employeeId|$year-$month|$groupId|$seed");
    }

    /** Small deterministic generator (xorshift32): the same on every PHP version and platform. */
    private static function rng(int $seed): \Closure
    {
        $s = ($seed & 0xFFFFFFFF) ?: 0x9E3779B9;
        return static function (int $maxInclusive) use (&$s): int {
            $s ^= ($s << 13) & 0xFFFFFFFF;
            $s ^= $s >> 17;
            $s ^= ($s << 5) & 0xFFFFFFFF;
            $s &= 0xFFFFFFFF;
            return $s % ($maxInclusive + 1);
        };
    }

    // ------------------------------------------------------------------ misc

    public static function label(array $g): string
    {
        $who = $g['scope'] === 'employee' ? 'employee #' . ($g['employee_id'] ?? '?') : 'department ' . ($g['department'] ?? '?');
        return $g['name'] . ' | ' . $who . ' | ' . $g['start_date'] . ($g['end_date'] !== $g['start_date'] ? '..' . $g['end_date'] : '');
    }

    public static function describePeriod(array $g): string
    {
        return $g['start_date'] === $g['end_date'] ? $g['start_date'] : $g['start_date'] . ' to ' . $g['end_date'];
    }

    /** Convert the single-text reports of the earlier version into groups with one task each. @return int converted */
    public static function migrateLegacy(): int
    {
        try {
            $rows = Db::all('SELECT * FROM dar_reports ORDER BY id');
        } catch (\Throwable) {
            return 0;
        }
        $n = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $r) {
            $mk = static function (string $start, string $end, ?string $pin, bool $repeat) use ($r, $now): void {
                $gid = Db::insert('dar_groups', [
                    'name' => mb_substr((string) $r['description'], 0, 60), 'scope' => $r['scope'], 'employee_id' => $r['employee_id'], 'department' => $r['department'],
                    'start_date' => $start, 'end_date' => $end, 'repeat_single' => $repeat ? 1 : 0, 'created_by' => $r['created_by'], 'created_at' => $r['created_at'] ?: $now, 'updated_at' => $now,
                ]);
                Db::insert('dar_tasks', ['group_id' => $gid, 'description' => $r['description'], 'work_date' => $pin, 'sort_order' => 1, 'created_at' => $r['created_at'] ?: $now]);
            };
            if ($r['recurrence'] === 'once') {
                $mk($r['start_date'], $r['end_date'], $r['start_date'], false);
            } elseif ($r['recurrence'] === 'weekly') {              // one pinned task per matching date (still printed only on worked days)
                $gid = Db::insert('dar_groups', ['name' => mb_substr((string) $r['description'], 0, 60), 'scope' => $r['scope'], 'employee_id' => $r['employee_id'], 'department' => $r['department'], 'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'repeat_single' => 0, 'created_by' => $r['created_by'], 'created_at' => $r['created_at'] ?: $now, 'updated_at' => $now]);
                $k = 1;
                for ($d = strtotime($r['start_date']); $d <= strtotime($r['end_date']) && $k <= 400; $d += 86400) {
                    if ((int) date('N', $d) === (int) $r['weekday']) {
                        Db::insert('dar_tasks', ['group_id' => $gid, 'description' => $r['description'], 'work_date' => date('Y-m-d', $d), 'sort_order' => $k++, 'created_at' => $now]);
                    }
                }
            } else {                                                // daily / weekdays: one repeating task over the period
                $mk($r['start_date'], $r['end_date'], null, true);
            }
            $n++;
        }
        return $n;
    }

    private static function isDate(string $d): bool
    {
        $x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return $x !== false && $x->format('Y-m-d') === $d;
    }
}
