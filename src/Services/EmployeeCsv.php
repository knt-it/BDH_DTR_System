<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/** Bulk import / export of employees as CSV (opens in Excel, Google Sheets and LibreOffice). */
final class EmployeeCsv
{
    public const MAX_ROWS = 20000;

    /** key => [column heading in the template/export, accepted alternative headings] */
    public const COLUMNS = [
        'employee_device_id' => ['Employee Device ID', ['device id', 'user id', 'userid', 'terminal id', 'badge', 'badge number', 'badgenumber']],
        'employee_code'      => ['Employee ID', ['employee no', 'employee number', 'emp id', 'id number', 'internal id', 'employee code']],
        'last_name'          => ['Last Name', ['surname', 'family name', 'lastname']],
        'first_name'         => ['First Name', ['given name', 'firstname']],
        'middle_name'        => ['Middle Name', ['middle initial', 'middle', 'middlename']],
        'suffix'             => ['Suffix', ['name suffix']],
        'position'           => ['Position', ['job title', 'designation', 'title']],
        'department'         => ['Department', ['office', 'unit', 'department office']],
        'employment_status'  => ['Employment Status', ['status', 'employment', 'type']],
        'date_hired'         => ['Date Hired', ['hired', 'hire date', 'date of hire', 'date hired']],
        'email'              => ['Email', ['e mail', 'email address']],
        'notes'              => ['Notes', ['remarks', 'note']],
        'active'             => ['Active', ['is active', 'enabled']],
        'device_user_id'     => ['Device User ID', ['terminal user id', 'device userid', 'terminal user', 'biometric id']],
    ];

    private const EXAMPLES = [
        ['1001', 'EMP-0001', 'Dela Cruz', 'Juan', 'Santos', '', 'Administrative Aide', 'Accounting Office', 'permanent', '2020-01-15', 'juan.delacruz@example.com', '', 'Yes', '1001'],
        ['1002', '', 'Reyes', 'Maria', '', '', 'Nurse', 'Nursing Service', 'job order', '', '', 'Only the first four columns are required', 'Yes', ''],
    ];

    private static function norm(string $h): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($h)));
    }

    /** A spreadsheet would run a cell that starts with = + - @ as a formula, so such text is made harmless. */
    private static function safe(?string $v): string
    {
        $v = (string) $v;
        return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^-?\d+([.,]\d+)?$/', $v) ? "'" . $v : $v;
    }

    private static function line(array $cells): string
    {
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, array_map(static fn($c) => (string) $c, $cells), ',', '"', '');
        rewind($fh);
        $s = (string) stream_get_contents($fh);
        fclose($fh);
        return rtrim($s, "\n") . "\r\n";
    }

    public static function template(): string
    {
        $out = "\xEF\xBB\xBF" . self::line(array_column(self::COLUMNS, 0));
        foreach (self::EXAMPLES as $r) {
            $out .= self::line($r);
        }
        return $out;
    }

    /** The export has the template's columns except Device User ID (an employee can be on several devices). */
    private static function exportHeader(): array
    {
        $h = [];
        foreach (self::COLUMNS as $k => [$title]) {
            if ($k !== 'device_user_id') {
                $h[] = $title;
            }
        }
        return $h;
    }

    /**
     * The export, line by line (header first). All employees (active or not), or only those whose ids are given.
     * @param list<int>|null $ids
     * @return \Generator<int,string>
     */
    public static function export(?array $ids = null): \Generator
    {
        yield "\xEF\xBB\xBF" . self::line(self::exportHeader());
        $where = '';
        $params = [];
        if ($ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) {
                return;
            }
            $where = ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        }
        foreach (Db::all('SELECT * FROM employees' . $where . ' ORDER BY last_name, first_name, id', $params) as $e) {
            yield self::line([
                self::safe($e['employee_device_id']), self::safe($e['employee_code']), self::safe($e['last_name']), self::safe($e['first_name']),
                self::safe($e['middle_name']), self::safe($e['suffix']), self::safe($e['position']), self::safe($e['department']),
                $e['employment_status'], $e['date_hired'] ?? '', self::safe($e['email']), self::safe($e['notes']), $e['is_active'] ? 'Yes' : 'No',
            ]);
        }
    }

    /**
     * @return array{header:list<string>,unknown:list<string>,rows:list<array{line:int,cells:array<string,string>}>}
     * @throws \InvalidArgumentException when the file cannot be understood at all
     */
    public static function parse(string $path): array
    {
        $raw = (string) @file_get_contents($path);
        if ($raw === '') {
            throw new \InvalidArgumentException('The file is empty.');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');       // Excel's "CSV (Comma delimited)" on Windows
        }
        if (str_contains(substr($raw, 0, 2000), "\0")) {
            throw new \InvalidArgumentException('This does not look like a CSV text file. Save the sheet as "CSV (Comma delimited)" and try again.');
        }
        $first = strtok($raw, "\r\n") ?: '';
        $delim = ',';
        $best = substr_count($first, ',');
        foreach ([';', "\t"] as $d) {                                   // regional Excel versions use ; as the separator
            if (substr_count($first, $d) > $best) {
                [$delim, $best] = [$d, substr_count($first, $d)];
            }
        }
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, $raw);
        rewind($fh);
        $head = fgetcsv($fh, 0, $delim, '"', '');
        if (!$head || count($head) < 2) {
            throw new \InvalidArgumentException('The first line must contain the column headings (see the template).');
        }
        $alias = [];
        foreach (self::COLUMNS as $key => [$title, $alts]) {
            foreach (array_merge([$title, $key], $alts) as $a) {
                $alias[self::norm($a)] = $key;
            }
        }
        $map = [];
        $unknown = [];
        foreach ($head as $i => $h) {
            $k = $alias[self::norm((string) $h)] ?? null;
            if ($k !== null && !in_array($k, $map, true)) {
                $map[$i] = $k;
            } elseif (trim((string) $h) !== '') {
                $unknown[] = trim((string) $h);
            }
        }
        if (!in_array('employee_device_id', $map, true) && ($i = array_search('device_user_id', $map, true)) !== false) {
            $map[$i] = 'employee_device_id';           // older files used the heading "Device User ID" for the Employee Device ID
        }
        $missing = [];
        foreach (['employee_device_id', 'last_name', 'first_name'] as $req) {
            if (!in_array($req, $map, true)) {
                $missing[] = self::COLUMNS[$req][0];
            }
        }
        if ($missing) {
            throw new \InvalidArgumentException('Required column(s) missing: ' . implode(', ', $missing) . '. Download the template to see the expected headings.');
        }
        $rows = [];
        $line = 1;
        while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            $line++;
            if ($r === [null] || !array_filter($r, static fn($c) => trim((string) $c) !== '')) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new \InvalidArgumentException('Too many rows (limit ' . self::MAX_ROWS . ' per file). Split the file and import it in parts.');
            }
            $cells = [];
            foreach ($map as $i => $k) {
                $v = trim((string) ($r[$i] ?? ''));
                $cells[$k] = str_starts_with($v, "'") && strlen($v) > 1 && strpbrk($v[1], "=+-@") !== false ? substr($v, 1) : $v;   // undo the export's formula guard
            }
            $rows[] = ['line' => $line, 'cells' => $cells];
        }
        fclose($fh);
        return ['header' => array_values($map), 'unknown' => $unknown, 'rows' => $rows];
    }

    private static function date(string $v): ?string
    {
        foreach (['Y-m-d', 'n/j/Y', 'Y/m/d', 'j-M-Y', 'j-M-y', 'n/j/y', 'M j, Y', 'F j, Y'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat('!' . $fmt, $v);
            $err = \DateTimeImmutable::getLastErrors();
            if ($d && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
                return $d->format('Y-m-d');
            }
        }
        return null;
    }

    private static function bool(string $v): ?bool
    {
        return match (strtolower($v)) { '1', 'yes', 'y', 'true', 'active' => true, '0', 'no', 'n', 'false', 'inactive' => false, default => null };
    }

    /**
     * @param bool $update when true, rows whose Employee Device ID already exists update that employee (blank cells change nothing)
     * @return array{rows:list<array>,counts:array<string,int>,unknown:list<string>}
     * row: line, status (new|update|exists|error), reason, in (validated fields), active (?bool), id (?int), label
     */
    public static function analyze(string $path, string $defaultStatus, bool $update, ?int $deviceId = null, bool $allowNew = true): array
    {
        $p = self::parse($path);
        $owner = [];                                  // device user id => employee id, for the chosen device
        $byEmp = [];                                  // employee id => device user id (already linked)
        if ($deviceId) {
            foreach (Db::all('SELECT device_user_id, employee_id FROM employee_device_map WHERE device_id = ? AND device_removed_at IS NULL', [$deviceId]) as $m) {
                $owner[(string) $m['device_user_id']] = (int) $m['employee_id'];
                $byEmp[(int) $m['employee_id']] = (string) $m['device_user_id'];
            }
        }
        $seenUid = [];
        $ignored = 0;
        $existing = [];
        foreach (Db::all('SELECT * FROM employees') as $e) {
            $existing[(string) $e['employee_device_id']] = $e;
        }
        $seenDev = [];
        $seenCode = [];
        $out = [];
        // optional: link to the chosen device. A problem here never stops the employee from being imported.
        $link = function (array &$row, array $c, $dev) use ($deviceId, &$ignored, &$seenUid, $owner, $byEmp): void {
        if ($row['status'] !== 'error') {
                $given = trim((string) ($c['device_user_id'] ?? ''));
                if (!$deviceId) {
                    $ignored += $given !== '' ? 1 : 0;
                } else {
                    $uid = $given !== '' ? $given : (isset($row['id'], $byEmp[$row['id']]) ? $byEmp[$row['id']] : (preg_match('/^\d{1,9}$/', (string) $dev) ? (string) $dev : ''));
                    $link = ['user_id' => $uid, 'problem' => null, 'guessed' => $given === '' && !isset($row['id'], $byEmp[$row['id']])];
                    if ($uid === '') {
                        $link['problem'] = 'no Device User ID and the Employee Device ID is not numeric';
                    } elseif (!preg_match('/^\d{1,9}$/', $uid)) {
                        $link['problem'] = 'Device User ID must be numeric (1 to 9 digits)';
                    } elseif (isset($seenUid[$uid])) {
                        $link['problem'] = "Device User ID $uid is also used on line {$seenUid[$uid]}";
                    } elseif (isset($owner[$uid]) && $owner[$uid] !== (int) ($row['id'] ?? 0)) {
                        $link['problem'] = "Device User ID $uid already belongs to another employee on this device";
                    } else {
                        $seenUid[$uid] = $row['line'];
                    }
                    $row['link'] = $link;
                }
            }
        };
        $counts = ['new' => 0, 'update' => 0, 'exists' => 0, 'error' => 0];
        foreach ($p['rows'] as $r) {
            $c = $r['cells'];
            $row = ['line' => $r['line'], 'status' => 'new', 'reason' => '', 'in' => [], 'active' => null, 'id' => null, 'label' => trim(($c['last_name'] ?? '') . ', ' . ($c['first_name'] ?? ''), ' ,'), 'dev' => $c['employee_device_id'] ?? '', 'code' => $c['employee_code'] ?? '', 'link' => null];
            try {
                $dev = $c['employee_device_id'] ?? '';
                if ($dev !== '' && isset($seenDev[$dev])) {
                    throw new \InvalidArgumentException("Employee Device ID $dev appears again (first on line {$seenDev[$dev]}).");
                }
                $code = $c['employee_code'] ?? '';
                if ($code !== '' && isset($seenCode[strtolower($code)])) {
                    throw new \InvalidArgumentException("Employee ID $code appears again (first on line {$seenCode[strtolower($code)]}).");
                }
                $dev !== '' && $seenDev[$dev] = $r['line'];
                $code !== '' && $seenCode[strtolower($code)] = $r['line'];
                $in = $c;
                if (isset($in['employment_status'])) {
                    $in['employment_status'] = str_replace('_', ' ', strtolower($in['employment_status']));
                }
                if (($in['date_hired'] ?? '') !== '') {
                    $d = self::date($in['date_hired']);
                    if ($d === null) {
                        throw new \InvalidArgumentException('Date Hired "' . $in['date_hired'] . '" is not a recognised date (use YYYY-MM-DD).');
                    }
                    $in['date_hired'] = $d;
                }
                if (($in['active'] ?? '') !== '') {
                    $row['active'] = self::bool($in['active']);
                    if ($row['active'] === null) {
                        throw new \InvalidArgumentException('Active must be Yes or No.');
                    }
                }
                unset($in['active']);
                $cur = $existing[$dev] ?? null;
                if ($cur) {
                    $row['id'] = (int) $cur['id'];
                    if (!$update) {
                        $row['status'] = 'exists';
                        $row['reason'] = 'already exists (not changed)';
                        $counts['exists']++;
                        $link($row, $c, $dev);
                        $out[] = $row;
                        continue;
                    }
                    $merged = [];
                    foreach (['employee_device_id', 'employee_code', 'last_name', 'first_name', 'middle_name', 'suffix', 'position', 'department', 'employment_status', 'date_hired', 'email', 'notes'] as $k) {
                        $merged[$k] = ($in[$k] ?? '') !== '' ? $in[$k] : (string) ($cur[$k] ?? '');
                    }
                    $row['in'] = EmployeeService::validate($merged, (int) $cur['id']);
                    $row['status'] = 'update';
                } elseif (!$allowNew) {
                    throw new \InvalidArgumentException('Adding new employees is not allowed for your role (only existing employees can be updated)');
                } else {
                    if (($in['employment_status'] ?? '') === '') {
                        $in['employment_status'] = $defaultStatus;
                    }
                    $row['in'] = EmployeeService::validate($in);
                }
            } catch (\InvalidArgumentException $e) {
                $row['status'] = 'error';
                $row['reason'] = $e->getMessage();
            }
            $link($row, $c, $dev);
            $counts[$row['status']]++;
            $out[] = $row;
        }
        $counts['link'] = count(array_filter($out, static fn($r) => $r['link'] && !$r['link']['problem']));
        $counts['link_problem'] = count(array_filter($out, static fn($r) => $r['link'] && $r['link']['problem']));
        return ['rows' => $out, 'counts' => $counts, 'unknown' => $p['unknown'], 'device_ids_ignored' => $ignored];
    }

    /** @return array{created:int,updated:int,skipped:int,errors:int} */
    public static function commit(string $path, string $defaultStatus, bool $update, ?int $deviceId = null, bool $push = false, bool $allowNew = true): array
    {
        $a = self::analyze($path, $defaultStatus, $update, $deviceId, $allowNew);
        $r = ['created' => 0, 'updated' => 0, 'skipped' => $a['counts']['exists'], 'errors' => $a['counts']['error'], 'linked' => 0, 'link_problems' => []];
        Db::transaction(function () use ($a, &$r) {
            $now = date('Y-m-d H:i:s');
            foreach ($a['rows'] as $row) {
                if ($row['status'] === 'new') {
                    Db::insert('employees', $row['in'] + ['is_active' => $row['active'] === false ? 0 : 1, 'created_at' => $now, 'updated_at' => $now]);
                    $r['created']++;
                } elseif ($row['status'] === 'update') {
                    $f = $row['in'] + ['updated_at' => $now];
                    if ($row['active'] !== null) {
                        $f['is_active'] = $row['active'] ? 1 : 0;
                    }
                    Db::update('employees', $f, 'id = ?', [$row['id']]);
                    $r['updated']++;
                }
            }
        });
        if ($deviceId) {                                           // after the employees are safely saved; each link is independent
            foreach ($a['rows'] as $row) {
                if ($row['status'] === 'error' || !$row['link']) {
                    continue;
                }
                $label = $row['label'] . ' (line ' . $row['line'] . ')';
                if ($row['link']['problem']) {
                    $r['link_problems'][] = $label . ': ' . $row['link']['problem'];
                    continue;
                }
                $id = $row['id'] ?? (int) Db::value('SELECT id FROM employees WHERE employee_device_id = ?', [$row['in']['employee_device_id'] ?? $row['dev']]);
                try {
                    EmployeeService::linkToDevice($id, $deviceId, $row['link']['user_id'], $push);
                    $r['linked']++;
                } catch (\Throwable $e) {
                    $r['link_problems'][] = $label . ': ' . $e->getMessage();
                    if ($push && str_starts_with($e->getMessage(), 'Device error')) {
                        $r['link_problems'][] = 'Stopped pushing names because the device did not respond. The employees above were still imported; use "Link / Enroll" on the Employees page to retry.';
                        $push = false;
                    }
                }
            }
        }
        return $r;
    }
}
