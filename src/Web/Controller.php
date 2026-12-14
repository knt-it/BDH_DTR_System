<?php
declare(strict_types=1);

namespace App\Web;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Http;
use App\Core\View;
use App\Dtr\Corrections;
use App\Dtr\DtrBuilder;
use App\Pdf\DtrPdf;
use App\Services\Audit;
use App\Services\EmployeeService;
use App\Services\ShiftService;
use App\Services\SyncService;
use App\Services\WebClockService;

/**
 * Page controller. Every public static method is a page (index.php?p=<method>).
 * Rules: state-changing pages call Http::postOnly() (POST + CSRF) AND Auth::require(<permission>).
 */
final class Controller
{
    // ================================================================== auth
    /** The company logo, for the login page, the header and the clock pages. Public on purpose (the login page needs it). */
    public static function logo(): void
    {
        $l = \App\Services\Branding::logo();
        if (!$l) {
            http_response_code(404);
            exit;
        }
        $etag = '"' . md5($l['file'] . $l['version'] . filesize($l['path'])) . '"';
        header('Content-Type: ' . $l['mime']);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");   // an SVG opened directly runs nothing
        header('Cache-Control: no-cache');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Length: ' . filesize($l['path']));
        readfile($l['path']);
        exit;
    }

    public static function settings(): void
    {
        Auth::require('settings.manage');
        View::render('settings', ['name' => \App\Services\Branding::name(), 'custom' => \App\Services\Branding::name() !== (string) Config::get('app.name', 'DTR'), 'logo' => \App\Services\Branding::logoUrl()]);
    }

    public static function settings_save(): void
    {
        Http::postOnly();
        Auth::require('settings.manage');
        try {
            $msgs = [];
            if (isset($_POST['company_name'])) {
                \App\Services\Branding::setName((string) $_POST['company_name']);
                $msgs[] = 'Company name saved.';
            }
            if (isset($_POST['remove_logo'])) {
                \App\Services\Branding::removeLogo();
                $msgs[] = 'Logo removed.';
            } elseif (!empty($_FILES['logo']) && (int) ($_FILES['logo']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
                \App\Services\Branding::saveLogo($_FILES['logo']);
                $msgs[] = 'Logo saved. It now appears on the login page and in the header.';
            }
            Http::flash('ok', $msgs ? implode(' ', $msgs) : 'Nothing was changed.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('settings');
    }

    public static function login(): void
    {
        if (Auth::user()) {
            Http::redirect('dashboard');
        }
        $error = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Http::verifyCsrf();
            $r = Auth::attempt(Http::str($_POST, 'username', 50), (string) ($_POST['password'] ?? ''));
            if ($r['ok']) {
                Audit::event('login');
                Http::redirect('dashboard');
            }
            $error = $r['error'];
        }
        View::render('login', ['error' => $error], false);
    }

    public static function logout(): void
    {
        Http::postOnly();
        Audit::event('logout');
        Auth::logout();
        header('Location: index.php?p=login');
    }

    // ================================================================== dashboard
    public static function dashboard(): void
    {
        if (Auth::isEmployee()) {
            self::dashboardSelf();
            return;
        }
        $showDevices = Auth::can('devices.view');
        $virt = Auth::isSuper() ? '' : ' AND is_virtual = 0';        // the built-in Web Clock is listed for Super Admin only
        $devices = $showDevices ? Db::all('SELECT * FROM devices WHERE deleted_at IS NULL' . $virt . ' ORDER BY name') : [];
        $stats = [
            'employees' => (int) Db::value('SELECT COUNT(*) FROM employees e WHERE e.is_active = 1' . \App\Services\SupervisorService::sql('e.id')),
            'logs'      => self::scopedLogCount(null),
            'unmapped'  => !$showDevices ? 0 : (int) Db::value('SELECT COUNT(*) FROM (SELECT DISTINCT l.device_id, l.device_user_id FROM attendance_logs l LEFT JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id WHERE m.id IS NULL) x'),
        ];
        $runs = $showDevices ? Db::all('SELECT r.*, d.name AS device_name FROM sync_runs r JOIN devices d ON d.id = r.device_id' . str_replace('is_virtual', 'd.is_virtual', ' WHERE 1=1' . $virt) . ' ORDER BY r.id DESC LIMIT 6') : [];
        // punches per day for the last 14 days (zero-filled so the chart has no gaps)
        $since = date('Y-m-d', strtotime('-13 days'));
        $byDay = [];
        foreach (Db::all('SELECT SUBSTR(l.punch_time, 1, 10) AS d, COUNT(*) AS c FROM attendance_logs l' . (\App\Services\SupervisorService::isScoped() ? ' JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id' : '') . ' WHERE l.punch_time >= ?' . \App\Services\SupervisorService::sql('m.employee_id') . ' GROUP BY SUBSTR(l.punch_time, 1, 10)', [$since . ' 00:00:00']) as $r) {
            $byDay[$r['d']] = (int) $r['c'];
        }
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $daily[] = ['date' => $d, 'count' => $byDay[$d] ?? 0];
        }
        $stats['today'] = $byDay[date('Y-m-d')] ?? 0;
        $perDevice = !$showDevices ? [] : Db::all('SELECT d.name, COUNT(l.id) AS c FROM devices d LEFT JOIN attendance_logs l ON l.device_id = d.id WHERE d.deleted_at IS NULL' . str_replace('is_virtual', 'd.is_virtual', $virt) . ' GROUP BY d.id, d.name ORDER BY c DESC');
        View::render('dashboard', compact('devices', 'stats', 'runs', 'daily', 'perDevice', 'showDevices'));
    }

    /** An Employee account's dashboard: only their own record, punches and monthly figures. */
    private static function dashboardSelf(): void
    {
        $self = Auth::selfEmployeeId();
        $emp = $self ? Db::one('SELECT * FROM employees WHERE id = ?', [$self]) : null;
        if (!$emp) {
            Http::abort(403, 'Your account is not linked to an employee record. Please ask the administrator.');
        }
        $y = (int) date('Y');
        $m = (int) date('n');
        $b = DtrBuilder::build($self, $y, $m, null, null, ['dar' => 'off', 'dar_seed' => 1]);
        $daysWithPunches = 0;
        $lateDays = 0;
        foreach ($b['rows'] as $r) {
            $daysWithPunches += $r['raw_count'] > 0 ? 1 : 0;
            $lateDays += ($r['undertime_min'] ?? 0) > 0 ? 1 : 0;
        }
        $first = date('Y-m-01');
        $maps = Db::all('SELECT device_id, device_user_id FROM employee_device_map WHERE employee_id = ?', [$self]);
        $punches = [];
        $perDay = [];
        if ($maps) {
            $conds = [];
            $args = [];
            foreach ($maps as $mp) {
                $conds[] = '(l.device_id = ? AND l.device_user_id = ?)';
                $args[] = $mp['device_id'];
                $args[] = $mp['device_user_id'];
            }
            $where = '(' . implode(' OR ', $conds) . ')';
            $punches = Db::all("SELECT l.punch_time, l.punch_state FROM attendance_logs l WHERE $where ORDER BY l.punch_time DESC, l.id DESC LIMIT 30", $args);
            foreach (Db::all("SELECT SUBSTR(l.punch_time, 1, 10) AS d, COUNT(*) AS c FROM attendance_logs l WHERE $where AND l.punch_time >= ? GROUP BY SUBSTR(l.punch_time, 1, 10)", array_merge($args, [date('Y-m-d', strtotime('-13 days')) . ' 00:00:00'])) as $r) {
                $perDay[$r['d']] = (int) $r['c'];
            }
        }
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $daily[] = ['date' => $d, 'count' => $perDay[$d] ?? 0];
        }
        $stats = ['present' => $b['days_present'], 'half' => $b['half_days'], 'punch_days' => $daysWithPunches, 'late_days' => $lateDays, 'undertime' => $b['total_undertime_min'], 'today' => $perDay[date('Y-m-d')] ?? 0];
        View::render('dashboard_self', compact('emp', 'stats', 'punches', 'daily', 'y', 'm'));
    }

    /** Number of stored punches; for a supervisor only those of employees in their scope. */
    private static function scopedLogCount(?string $unused): int
    {
        if (!\App\Services\SupervisorService::isScoped()) {
            return (int) Db::value('SELECT COUNT(*) FROM attendance_logs');
        }
        return (int) Db::value('SELECT COUNT(*) FROM attendance_logs l JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id WHERE 1=1' . \App\Services\SupervisorService::sql('m.employee_id'));
    }

    // ================================================================== employees
    /** Terminals a user may link employees to (the built-in Web Clock and removed devices are excluded). Empty without device rights. */
    private static function linkableDevices(): array
    {
        return Auth::can('devices.manage') ? Db::all('SELECT id, name, model FROM devices WHERE is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL ORDER BY name') : [];
    }

    public static function employees(): void
    {
        Auth::require('employees.view');
        $q = Http::str($_GET, 'q', 80);
        $show = Http::str($_GET, 'show', 10) ?: 'active';
        $sql = 'SELECT e.*, ' . (Auth::can('devices.view') ? '(SELECT COUNT(*) FROM employee_device_map m WHERE m.employee_id = e.id AND m.device_removed_at IS NULL)' : '0') . ' AS device_count FROM employees e WHERE 1=1';
        $p = [];
        if ($q !== '') {
            $sql .= ' AND (e.last_name LIKE ? OR e.first_name LIKE ? OR e.employee_device_id LIKE ? OR e.employee_code LIKE ? OR e.department LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($p, $like, $like, $like, $like, $like);
        }
        if ($show === 'active') {
            $sql .= ' AND e.is_active = 1';
        } elseif ($show === 'inactive') {
            $sql .= ' AND e.is_active = 0';
        }
        $rows = Db::all($sql . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.last_name, e.first_name LIMIT 500', $p);
        View::render('employees', compact('rows', 'q', 'show'));
    }

    public static function employee_form(): void
    {
        Auth::require('employees.view');
        $id = Http::int($_GET, 'id');
        $emp = $id ? Db::one('SELECT * FROM employees WHERE id = ?', [$id]) : null;
        if ($id && !$emp) {
            Http::abort(404, 'Employee not found.');
        }
        if ($id) {
            \App\Services\SupervisorService::requireEmployee($id);          // a supervisor cannot open anyone outside their assignment
        } elseif (!Auth::can('employees.create')) {
            Http::abort(403, 'You do not have permission to add employees.');
        }
        $devAccess = Auth::can('devices.view');
        $maps = $id && $devAccess ? Db::all('SELECT m.*, d.name AS device_name, d.model FROM employee_device_map m JOIN devices d ON d.id = m.device_id WHERE d.is_virtual = 0 AND d.deleted_at IS NULL AND m.employee_id = ? ORDER BY d.name', [$id]) : [];
        $devices = !$devAccess ? [] : Db::all('SELECT id, name, model FROM devices WHERE is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL ORDER BY name');
        $wc = $id ? Db::one('SELECT * FROM employee_web_clock WHERE employee_id = ?', [$id]) : null;
        $shiftData = $id && Auth::can('shifts.view') ? ['assignments' => ShiftService::assignments($id), 'all' => ShiftService::all(true), 'current' => ShiftService::current($id)] : null;
        View::render('employee_form', ['shiftData' => $shiftData, 'wc' => $wc, 'emp' => $emp ?? [], 'maps' => $maps, 'devices' => $devices, 'statuses' => EmployeeService::STATUSES]);
    }

    public static function employee_save(): void
    {
        Http::postOnly();
        Auth::require('employees.manage');
        $id = Http::int($_POST, 'id');
        if (!$id) {
            Auth::require('employees.create');        // enrolling a NEW employee is Super Admin / Admin only
        }
        try {
            if ($id) {
                EmployeeService::update($id, $_POST);
                Audit::event('employee.update', 'employee', $id);
                Http::flash('ok', 'Employee updated. Use "Push to device" on a linked device to copy the new name to the terminal.');
            } else {
                $id = EmployeeService::create($_POST);
                Audit::event('employee.create', 'employee', $id);
                Http::flash('ok', 'Employee added. Link them to a device below.');
            }
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('employee_form', $id ? ['id' => $id] : []);
        }
        Http::redirect('employee_form', ['id' => $id]);
    }

    /** Deactivate / reactivate in the web app ONLY. Devices are not touched. */
    public static function employee_toggle(): void
    {
        Http::postOnly();
        Auth::require('employees.manage');
        $id = Http::int($_POST, 'id');
        $active = Http::int($_POST, 'active') === 1;
        EmployeeService::setActive($id, $active);
        Audit::event($active ? 'employee.activate' : 'employee.deactivate', 'employee', $id);
        Http::flash('ok', $active ? 'Employee reactivated.' : 'Employee deactivated in the web application. Their device user and all attendance history were left untouched.');
        Http::redirect('employees');
    }

    public static function employee_link(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');   // creating users on a terminal is a device-administration action
        $emp = Http::int($_POST, 'employee_id');
        $dev = Http::int($_POST, 'device_id');
        $push = isset($_POST['push']);
        try {
            $msg = EmployeeService::linkToDevice($emp, $dev, Http::str($_POST, 'device_user_id', 9), $push);
            Audit::event($push ? 'device.user.push' : 'device.user.link', 'employee', $emp, "device=$dev user_id=" . Http::str($_POST, 'device_user_id', 9));
            Http::flash('ok', $msg);
        } catch (\Throwable $e) {
            Http::flash('err', $e->getMessage());
        }
        self::backToEmployee($emp);
    }

    /** After a device action: the Employees list when the action started there, otherwise the employee's own page. */
    private static function backToEmployee(int $emp): never
    {
        if (($_POST['back'] ?? '') === 'employees') {
            Http::redirect('employees');
        }
        Http::redirect('employee_form', ['id' => $emp]);
    }

    /** Step 1 of bulk Link / Enroll or Push name: confirm the ticked employees and choose the device. */
    public static function employee_bulk_device(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        Auth::require('employees.manage');
        $mode = Http::str($_POST, 'mode', 6) === 'push' ? 'push' : 'link';
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        if (!$ids) {
            Http::flash('err', 'Tick at least one employee first.');
            Http::redirect('employees');
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $emps = Db::all("SELECT id, employee_device_id, employee_code, last_name, first_name, middle_name, suffix, is_active FROM employees WHERE id IN ($in) ORDER BY last_name, first_name", $ids);
        $maps = [];
        foreach (Db::all("SELECT device_id, employee_id FROM employee_device_map WHERE device_removed_at IS NULL AND employee_id IN ($in)", $ids) as $m) {
            $maps[(int) $m['device_id']][] = (int) $m['employee_id'];
        }
        View::render('employee_bulk_device', ['mode' => $mode, 'emps' => $emps, 'devices' => self::linkableDevices(), 'linked' => $maps]);
    }

    /** Step 2: run it. One connection to the terminal for the whole selection. */
    public static function employee_bulk_run(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        Auth::require('employees.manage');
        $mode = Http::str($_POST, 'mode', 6) === 'push' ? 'push' : 'link';
        $deviceId = Http::int($_POST, 'device_id');
        $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
        @set_time_limit(600);
        try {
            $r = EmployeeService::bulkDevice($ids, $deviceId, $mode, !empty($_POST['push']));
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('employees');
        }
        Audit::event('employee.bulk_' . $mode, 'device', $deviceId, sprintf('%d done (%d created, %d updated), %d skipped, %d failed on %s', $r['done'], $r['created'], $r['updated'], count($r['skipped']), count($r['failed']), $r['device']));
        $what = $mode === 'push' ? 'names pushed' : (!empty($_POST['push']) ? 'linked and enrolled' : 'linked');
        Http::flash($r['done'] ? 'ok' : 'err', sprintf('%s: %d employee(s) %s%s.', $r['device'], $r['done'], $what, $r['created'] || $r['updated'] ? " ({$r['created']} created on the device, {$r['updated']} existing users updated)" : ''));
        foreach (['skipped' => 'Skipped', 'failed' => 'Failed'] as $k => $label) {
            if ($r[$k]) {
                Http::flash('err', $label . ' (' . count($r[$k]) . '): ' . implode(' | ', array_slice($r[$k], 0, 10)) . (count($r[$k]) > 10 ? ' | and ' . (count($r[$k]) - 10) . ' more' : ''));
            }
        }
        Http::redirect('employees');
    }

    /** Delete device users that have no linked employee (one or many). Super Admin and Admin. */
    public static function device_user_delete(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        $id = Http::int($_POST, 'device_id');
        $ids = isset($_POST['one']) ? [(string) $_POST['one']] : array_map('strval', (array) ($_POST['uids'] ?? []));
        @set_time_limit(300);
        try {
            $r = \App\Services\DeviceUserService::deleteUnlinked($id, $ids);
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('device_users', ['id' => $id]);
        }
        Http::flash($r['deleted'] ? 'ok' : 'err', count($r['deleted']) . ' device user(s) deleted from the terminal' . ($r['deleted'] ? ': ' . implode(', ', array_slice($r['deleted'], 0, 10)) . (count($r['deleted']) > 10 ? ' and ' . (count($r['deleted']) - 10) . ' more' : '') : '') . '.');
        foreach (['skipped' => 'Not deleted', 'failed' => 'Failed'] as $k => $label) {
            if ($r[$k]) {
                Http::flash('err', $label . ' (' . count($r[$k]) . '): ' . implode(' | ', array_slice($r[$k], 0, 10)) . (count($r[$k]) > 10 ? ' | and ' . (count($r[$k]) - 10) . ' more' : ''));
            }
        }
        Http::redirect('device_users', ['id' => $id]);
    }

    /** Pick the device for "Push name" / "Link / Enroll" started from a row of the Employees list. */
    public static function employee_device(): void
    {
        Auth::require('devices.manage');
        $id = Http::int($_GET, 'employee_id');
        $emp = Db::one('SELECT * FROM employees WHERE id = ?', [$id]);
        if (!$emp) {
            Http::abort(404, 'Employee not found.');
        }
        $mode = Http::str($_GET, 'mode', 6) === 'push' ? 'push' : 'link';
        $maps = Db::all('SELECT m.*, d.name AS device_name, d.model FROM employee_device_map m JOIN devices d ON d.id = m.device_id WHERE d.is_virtual = 0 AND d.deleted_at IS NULL AND d.is_active = 1 AND m.device_removed_at IS NULL AND m.employee_id = ? ORDER BY d.name', [$id]);
        View::render('employee_device', ['emp' => $emp, 'mode' => $mode, 'maps' => $maps, 'devices' => self::linkableDevices()]);
    }

    public static function employee_push(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        $emp = Http::int($_POST, 'employee_id');
        try {
            EmployeeService::pushUpdate($emp, Http::int($_POST, 'device_id'));
            Audit::event('device.user.push', 'employee', $emp, 'device=' . Http::int($_POST, 'device_id'));
            Http::flash('ok', 'Employee details pushed to the device.');
        } catch (\Throwable $e) {
            Http::flash('err', $e->getMessage());
        }
        self::backToEmployee($emp);
    }

    public static function employee_unlink(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        $emp = Http::int($_POST, 'employee_id');
        $dev = Http::int($_POST, 'device_id');
        if (($_POST['confirm'] ?? '') !== 'REMOVE') {
            Http::flash('err', 'Removal not confirmed. Type REMOVE to delete the user from the device.');
            Http::redirect('employee_form', ['id' => $emp]);
        }
        try {
            // keep the punches already on the terminal before it forgets the user
            SyncService::syncDevice($dev, 'dtr_request', Auth::id());
            EmployeeService::removeFromDevice($emp, $dev);
            Audit::event('device.user.remove', 'employee', $emp, "device=$dev");
            Http::flash('ok', 'User removed from the device. The employee remains active here and all attendance history is kept.');
        } catch (\Throwable $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('employee_form', ['id' => $emp]);
    }

    // ================================================================== devices
    public static function devices(): void
    {
        Auth::require('devices.view');
        $rows = Db::all('SELECT d.*, (SELECT COUNT(*) FROM attendance_logs l WHERE l.device_id = d.id) AS stored FROM devices d WHERE d.deleted_at IS NULL' . (Auth::isSuper() ? '' : ' AND d.is_virtual = 0') . ' ORDER BY d.name');
        $errors = Db::all('SELECT e.*, d.name AS device_name FROM sync_errors e LEFT JOIN devices d ON d.id = e.device_id ORDER BY e.id DESC LIMIT 10');
        View::render('devices', compact('rows', 'errors'));
    }

    public static function device_form(): void
    {
        Auth::require('devices.manage');
        $id = Http::int($_GET, 'id');
        $dev = $id ? Db::one('SELECT * FROM devices WHERE id = ? AND deleted_at IS NULL', [$id]) : null;
        if ($id && !$dev) {
            Http::abort(404, 'Device not found.');
        }
        View::render('device_form', ['dev' => $dev ?? [
            'name' => '', 'model' => 'WL20', 'ip_address' => '', 'port' => Config::get('devices.default_port', 4370), 'protocol' => 'tcp',
            'timeout_sec' => Config::get('devices.default_timeout', 10), 'is_active' => 1, 'comm_key_enc' => null,
        ]]);
    }

    public static function device_save(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        $id = Http::int($_POST, 'id');
        $f = [
            'name' => Http::str($_POST, 'name', 80),
            'model' => in_array($_POST['model'] ?? '', ['WL20', 'K30', 'OTHER'], true) ? $_POST['model'] : 'OTHER',
            'ip_address' => Http::str($_POST, 'ip_address', 45),
            'port' => Http::int($_POST, 'port', 4370),
            'protocol' => ($_POST['protocol'] ?? 'tcp') === 'udp' ? 'udp' : 'tcp',
            'timeout_sec' => max(2, min(60, Http::int($_POST, 'timeout_sec', 10))),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        $err = null;
        if ($f['name'] === '') {
            $err = 'Device name is required.';
        } elseif (!filter_var($f['ip_address'], FILTER_VALIDATE_IP)) {
            $err = 'Enter the device IP address (for example 192.168.1.201).';
        } elseif (!Config::get('devices.allow_public_ip', false) && filter_var($f['ip_address'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            $err = 'Only LAN addresses (10.x, 172.16-31.x, 192.168.x) are accepted. Set devices.allow_public_ip in config.php to override.';
        } elseif ($f['port'] < 1 || $f['port'] > 65535) {
            $err = 'Port must be between 1 and 65535.';
        }
        $key = trim((string) ($_POST['comm_key'] ?? ''));
        if (!$err && $key !== '' && !preg_match('/^\d{1,9}$/', $key)) {
            $err = 'Comm Key must be a number (0-999999999). Leave blank to keep the stored value.';
        }
        $dup = !$err ? Db::value('SELECT id FROM devices WHERE ip_address = ? AND port = ?' . ($id ? ' AND id <> ?' : ''), $id ? [$f['ip_address'], $f['port'], $id] : [$f['ip_address'], $f['port']]) : null;
        if ($dup) {
            $err = 'Another device already uses that IP address and port.';
        }
        if ($err) {
            Http::flash('err', $err);
            Http::redirect('device_form', $id ? ['id' => $id] : []);
        }
        if ($key === '0') {
            $f['comm_key_enc'] = null;   // 0 = no Comm Key set on the terminal: nothing to encrypt
        } elseif ($key !== '') {
            try {
                $f['comm_key_enc'] = Crypto::encrypt($key);
            } catch (\Throwable $e) {
                error_log('[dtr] comm key encryption failed: ' . $e->getMessage());
                Http::flash('err', 'Could not store the Comm Key: ' . $e->getMessage());
                Http::redirect('device_form', $id ? ['id' => $id] : []);
            }
        }
        if (isset($_POST['clear_key'])) {
            $f['comm_key_enc'] = null;
        }
        if ($id) {
            Db::update('devices', $f, 'id = ?', [$id]);
        } else {
            $id = Db::insert('devices', $f + ['created_at' => date('Y-m-d H:i:s')]);
        }
        Audit::event('device.save', 'device', $id, "{$f['ip_address']}:{$f['port']}");
        Http::flash('ok', 'Device saved. Use "Test connection" to verify.');
        Http::redirect('devices');
    }

    public static function device_test(): void
    {
        Http::postOnly();
        Auth::require('devices.sync');
        $r = SyncService::testConnection(Http::int($_POST, 'id'));
        if ($r['ok']) {
            Http::flash('ok', sprintf('Connected. Serial %s, firmware %s, %d user(s), %d attendance record(s) on the device.', $r['info']['serial'] ?? '?', $r['info']['firmware'] ?? '?', $r['sizes']['users'], $r['sizes']['records']));
        } else {
            Http::flash('err', 'Connection failed: ' . $r['message']);
        }
        Http::redirect('devices');
    }

    public static function device_sync(): void
    {
        Http::postOnly();
        Auth::require('devices.sync');
        $id = Http::int($_POST, 'id');
        @set_time_limit(300);
        $r = SyncService::syncDevice($id, 'manual', Auth::id());
        Audit::event('device.sync', 'device', $id, $r['message']);
        Http::flash($r['ok'] ? 'ok' : 'err', ($r['ok'] ? 'Sync complete: ' : 'Sync failed: ') . $r['message']);
        $back = (string) ($_POST['back'] ?? 'devices');
        Http::redirect(in_array($back, ['devices', 'dtr', 'dashboard'], true) ? $back : 'devices', self::backParams());
    }

    public static function sync_all(): void
    {
        Http::postOnly();
        Auth::require('devices.sync');
        @set_time_limit(600);
        foreach (SyncService::syncAll('manual', Auth::id()) as $name => $r) {
            Http::flash($r['ok'] ? 'ok' : 'err', "$name: " . $r['message']);
        }
        Audit::event('device.sync_all');
        $back = (string) ($_POST['back'] ?? 'devices');
        Http::redirect(in_array($back, ['devices', 'dtr', 'dashboard'], true) ? $back : 'devices', self::backParams());
    }

    public static function device_users(): void
    {
        Auth::require('devices.view');
        $id = Http::int($_GET, 'id');
        $dev = Db::one('SELECT * FROM devices WHERE id = ? AND deleted_at IS NULL', [$id]);
        if (!$dev) {
            Http::abort(404, 'Device not found.');
        }
        $rows = Db::all('SELECT u.*, m.employee_id, e.last_name, e.first_name FROM device_users u LEFT JOIN employee_device_map m ON m.device_id = u.device_id AND m.device_user_id = u.device_user_id LEFT JOIN employees e ON e.id = m.employee_id WHERE u.device_id = ? ORDER BY LENGTH(u.device_user_id), u.device_user_id', [$id]);
        View::render('device_users', compact('dev', 'rows'));
    }

    public static function device_import(): void
    {
        Http::postOnly();
        Auth::require('employees.create');
        Auth::require('devices.view');      // reading a terminal's user list is a device feature
        $id = Http::int($_POST, 'device_id');
        $ids = array_map('strval', (array) ($_POST['uids'] ?? []));
        $n = EmployeeService::importDeviceUsers($id, $ids);
        Audit::event('employee.import', 'device', $id, "$n created");
        Http::flash('ok', "$n employee(s) created from device users. Review their names and details.");
        Http::redirect('device_users', ['id' => $id]);
    }

    public static function sync_history(): void
    {
        Auth::require('devices.view');
        $runs = Db::all('SELECT r.*, d.name AS device_name, u.username FROM sync_runs r JOIN devices d ON d.id = r.device_id LEFT JOIN users u ON u.id = r.triggered_by ORDER BY r.id DESC LIMIT 200');
        $errors = Db::all('SELECT e.*, d.name AS device_name FROM sync_errors e LEFT JOIN devices d ON d.id = e.device_id ORDER BY e.id DESC LIMIT 100');
        View::render('sync_history', compact('runs', 'errors'));
    }

    // ================================================================== original logs
    public static function logs(): void
    {
        Auth::require('logs.view');
        $f = self::logFilters();
        $devAccess = Auth::can('webclock.manage');      // "Source device" (and which terminal / the web clock a punch came from) follows the web clock permission, not the role name
        if (!$devAccess) {
            $f['device_id'] = 0;            // no filtering by (or peeking at) a terminal without device access
        }
        [$where, $p] = self::logWhere($f);
        $where .= \App\Services\SupervisorService::sql('m.employee_id');          // a supervisor sees only the punches of employees in their scope (unmapped users never)
        $base = 'FROM attendance_logs l JOIN devices d ON d.id = l.device_id LEFT JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id LEFT JOIN employees e ON e.id = m.employee_id WHERE ' . $where;
        $total = (int) Db::value("SELECT COUNT(*) $base", $p);
        $per = 100;
        $page = max(1, Http::int($_GET, 'page', 1));
        $rows = Db::all("SELECT l.*, " . ($devAccess ? 'd.name' : "''") . " AS device_name, e.last_name, e.first_name, e.employee_device_id $base ORDER BY l.punch_time DESC, l.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        $employees = Db::all('SELECT e.id, e.last_name, e.first_name FROM employees e WHERE 1=1' . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.last_name, e.first_name');
        $devices = $devAccess ? Db::all('SELECT id, name FROM devices ORDER BY name') : [];
        View::render('logs', compact('rows', 'f', 'total', 'per', 'page', 'employees', 'devices', 'devAccess'));
    }

    private static function logFilters(): array
    {
        $f = ['employee_id' => Http::int($_GET, 'employee_id'), 'device_id' => Http::int($_GET, 'device_id'), 'from' => Http::str($_GET, 'from', 10), 'to' => Http::str($_GET, 'to', 10),
            'month' => Http::int($_GET, 'month'), 'year' => Http::int($_GET, 'year'), 'device_user_id' => Http::str($_GET, 'device_user_id', 24)];
        if ($f['from'] !== '' && !Http::isDate($f['from'])) { $f['from'] = ''; }
        if ($f['to'] !== '' && !Http::isDate($f['to'])) { $f['to'] = ''; }
        if ($f['year'] >= 2000 && $f['year'] <= 2100) {
            if ($f['month'] >= 1 && $f['month'] <= 12) {
                $f['from'] = sprintf('%04d-%02d-01', $f['year'], $f['month']);
                $f['to'] = date('Y-m-t', strtotime($f['from']));
            } elseif ($f['from'] === '' && $f['to'] === '') {
                $f['from'] = $f['year'] . '-01-01';
                $f['to'] = $f['year'] . '-12-31';
            }
        }
        return $f;
    }

    private static function logWhere(array $f): array
    {
        $w = ['1=1'];
        $p = [];
        if ($f['employee_id']) { $w[] = 'm.employee_id = ?'; $p[] = $f['employee_id']; }
        if ($f['device_id']) { $w[] = 'l.device_id = ?'; $p[] = $f['device_id']; }
        if ($f['device_user_id'] !== '') { $w[] = 'l.device_user_id = ?'; $p[] = $f['device_user_id']; }
        if ($f['from'] !== '') { $w[] = 'l.punch_time >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if ($f['to'] !== '') { $w[] = 'l.punch_time <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
        return [implode(' AND ', $w), $p];
    }

    // ================================================================== daily accomplishment reports (super admin, admin, hr)
    private static function darEmployees(): array
    {
        return Db::all('SELECT id, employee_device_id, last_name, first_name, middle_name, suffix, department, employment_status FROM employees WHERE is_active = 1 ORDER BY last_name, first_name');
    }

    public static function dar(): void
    {
        Auth::require('dar.manage');
        $f = [
            'q' => Http::str($_GET, 'q', 80), 'scope' => Http::str($_GET, 'scope', 12), 'employee_id' => Http::int($_GET, 'employee_id'),
            'department' => Http::str($_GET, 'department', 120), 'month' => Http::str($_GET, 'month', 7),
        ];
        View::render('dar', ['rows' => \App\Services\DarService::groups($f), 'f' => $f, 'employees' => self::darEmployees(), 'departments' => \App\Services\DarService::departments()]);
    }

    /** New group: pick the target and period, then write the tasks (one per line). */
    public static function dar_form(): void
    {
        Auth::require('dar.manage');
        $g = [
            'scope' => Http::str($_GET, 'scope', 12) === 'department' ? 'department' : 'employee', 'employee_id' => Http::int($_GET, 'employee_id') ?: null,
            'department' => Http::str($_GET, 'department', 120), 'name' => '', 'start_date' => date('Y-m-01'), 'end_date' => date('Y-m-t'),
        ];
        View::render('dar_form', ['g' => $g, 'employees' => self::darEmployees(), 'departments' => \App\Services\DarService::departments()]);
    }

    private static function darGroupInput(): array
    {
        return [
            'name' => Http::str($_POST, 'name', 120), 'scope' => Http::str($_POST, 'scope', 12), 'employee_id' => Http::int($_POST, 'employee_id'), 'department' => Http::str($_POST, 'department', 120),
            'start_date' => Http::str($_POST, 'start_date', 10), 'end_date' => Http::str($_POST, 'end_date', 10),
        ];
    }

    /** Create a group with its tasks, or (existing_group) add the tasks to a group that already exists. */
    public static function dar_save(): void
    {
        Http::postOnly();
        Auth::require('dar.manage');
        $in = self::darGroupInput();
        $text = (string) ($_POST['tasks'] ?? '');
        try {
            $existing = Http::int($_POST, 'existing_group');
            if ($existing) {
                $n = \App\Services\DarService::addTasks($existing, $text);
                Http::flash('ok', "$n task(s) added to the group.");
                Http::redirect('dar_group', ['id' => $existing]);
            }
            if ($in['scope'] === 'employee') {
                $in['employee_ids'] = array_map('intval', (array) ($_POST['employee_ids'] ?? []));
            }
            $ids = \App\Services\DarService::createGroup($in, $text);
            Http::flash('ok', count($ids) > 1 ? 'Group created for ' . count($ids) . ' employees.' : 'Group created.');
            Http::redirect(count($ids) === 1 ? 'dar_group' : 'dar', count($ids) === 1 ? ['id' => $ids[0]] : []);
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('dar_form', ['scope' => $in['scope']]);
        }
    }

    public static function dar_group(): void
    {
        Auth::require('dar.manage');
        $id = Http::int($_GET, 'id');
        $g = \App\Services\DarService::findGroup($id);
        if (!$g) {
            Http::abort(404, 'Group not found.');
        }
        $emp = $g['employee_id'] ? Db::one('SELECT * FROM employees WHERE id = ?', [$g['employee_id']]) : null;
        View::render('dar_group', ['g' => $g, 'emp' => $emp, 'tasks' => \App\Services\DarService::tasks($id), 'employees' => self::darEmployees(), 'departments' => \App\Services\DarService::departments()]);
    }

    public static function dar_group_save(): void
    {
        Http::postOnly();
        Auth::require('dar.manage');
        $id = Http::int($_POST, 'id');
        try {
            \App\Services\DarService::updateGroup($id, self::darGroupInput());
            Http::flash('ok', 'Group updated.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('dar_group', ['id' => $id]);
    }

    /** Task actions on the group page: add, save (edit), delete. */
    public static function dar_task(): void
    {
        Http::postOnly();
        Auth::require('dar.manage');
        $gid = Http::int($_POST, 'group_id');
        try {
            $act = Http::str($_POST, 'act', 10);
            if ($act === 'add') {
                $n = \App\Services\DarService::addTasks($gid, (string) ($_POST['tasks'] ?? ''));
                Http::flash('ok', "$n task(s) added.");
            } elseif ($act === 'save') {
                \App\Services\DarService::updateTask(Http::int($_POST, 'task_id'), (string) ($_POST['description'] ?? ''), Http::str($_POST, 'work_date', 10) ?: null);
                Http::flash('ok', 'Task updated.');
            } elseif ($act === 'delete') {
                \App\Services\DarService::deleteTask(Http::int($_POST, 'task_id'));
                Http::flash('ok', 'Task deleted.');
            }
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('dar_group', ['id' => $gid]);
    }

    public static function dar_delete(): void
    {
        Http::postOnly();
        Auth::require('dar.manage');
        try {
            \App\Services\DarService::deleteGroup(Http::int($_POST, 'id'));
            Http::flash('ok', 'Group deleted.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('dar');
    }

    /** Move the ticked groups to another employee or to a department, or delete them. */
    public static function dar_reassign(): void
    {
        Http::postOnly();
        Auth::require('dar.manage');
        $ids = (array) ($_POST['ids'] ?? []);
        try {
            if (isset($_POST['delete_selected'])) {
                $n = 0;
                foreach (array_unique(array_map('intval', $ids)) as $i) {
                    if ($i) { \App\Services\DarService::deleteGroup($i); $n++; }
                }
                if (!$n) { throw new \InvalidArgumentException('Tick at least one group.'); }
                Http::flash('ok', "$n group(s) deleted.");
            } else {
                $n = \App\Services\DarService::reassign($ids, Http::str($_POST, 'scope', 12), Http::int($_POST, 'employee_id') ?: null, Http::str($_POST, 'department', 120) ?: null);
                Http::flash('ok', "$n group(s) reassigned.");
            }
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('dar');
    }

    /** DAR options of the DTR screen / PDF: how to arrange the accomplishments, and the shuffle number. */
    private static function darOpts(): array
    {
        $a = Http::str($_GET, 'dar', 10);
        return ['dar' => \App\Services\DarService::mode($a), 'dar_seed' => max(1, min(999999, Http::int($_GET, 'dar_seed', 1)))];
    }

    // ================================================================== shift schedules (admin, hr)
    public static function shifts(): void
    {
        Auth::require('shifts.view');
        $rows = ShiftService::all();
        if (\App\Services\SupervisorService::isScoped()) {     // employee counts (and, by default, the list itself) are limited to the supervisor's scope
            $ids = \App\Services\SupervisorService::scopeIds();
            $keep = [];
            foreach ($rows as $r) {
                $r['employees'] = $ids ? (int) Db::value('SELECT COUNT(DISTINCT employee_id) FROM employee_shifts WHERE shift_id = ? AND employee_id IN (' . implode(',', $ids) . ')', [$r['id']]) : 0;
                if ($r['employees'] > 0 || (Auth::can('shifts.assign') && $r['is_active'])) {
                    $keep[] = $r;
                }
            }
            $rows = $keep;
        }
        View::render('shifts', ['rows' => $rows, 'types' => \App\Dtr\Shifts\ShiftTypes::all()]);
    }

    public static function shift_form(): void
    {
        Auth::require('shifts.manage');
        $id = Http::int($_GET, 'id');
        $shift = $id ? ShiftService::find($id) : null;
        if ($id && !$shift) {
            Http::abort(404, 'Shift not found.');
        }
        View::render('shift_form', ['shift' => $shift ?? ['id' => 0, 'name' => '', 'type' => Http::str($_GET, 'type', 30) ?: 'fixed', 'grace_minutes' => (int) Config::get('dtr.grace_minutes', 10), 'config' => [], 'notes' => '', 'is_active' => 1], 'types' => \App\Dtr\Shifts\ShiftTypes::all()]);
    }

    public static function shift_save(): void
    {
        Http::postOnly();
        Auth::require('shifts.manage');
        $id = Http::int($_POST, 'id');
        $type = Http::str($_POST, 'type', 30);
        try {
            $newId = ShiftService::save($id ?: null, [
                'name' => Http::str($_POST, 'name', 80), 'type' => $type, 'grace_minutes' => Http::int($_POST, 'grace_minutes', 10),
                'notes' => Http::str($_POST, 'notes', 255), 'is_active' => isset($_POST['is_active']), 'config' => (array) ($_POST['cfg'][$type] ?? []),
            ]);
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('shift_form', $id ? ['id' => $id] : ['type' => $type]);
        }
        Http::flash('ok', 'Shift saved. It applies to all attendance processing and DTRs from now on.');
        Http::redirect('shifts');
    }

    public static function shift_delete(): void
    {
        Http::postOnly();
        Auth::require('shifts.manage');
        try {
            ShiftService::delete(Http::int($_POST, 'id'));
            Http::flash('ok', 'Shift deleted.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('shifts');
    }

    /** Assign one shift to several employees at once. */
    public static function shift_assign(): void
    {
        Auth::require('shifts.assign');
        $shift = ShiftService::find(Http::int($_GET, 'id'));
        if (!$shift) {
            Http::abort(404, 'Shift not found.');
        }
        $rows = Db::all('SELECT id, employee_device_id, last_name, first_name, middle_name, suffix, department, employment_status FROM employees e WHERE is_active = 1' . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY last_name, first_name');
        foreach ($rows as &$r) {
            $r['current'] = ShiftService::current((int) $r['id']);
        }
        unset($r);
        View::render('shift_assign', ['shift' => $shift, 'employees' => $rows]);
    }

    public static function shift_assign_save(): void
    {
        Http::postOnly();
        Auth::require('shifts.assign');
        $shiftId = Http::int($_POST, 'shift_id');
        $from = Http::str($_POST, 'effective_from', 10);
        $to = Http::str($_POST, 'effective_to', 10) ?: null;
        $ids = array_unique(array_map('intval', (array) ($_POST['employee_ids'] ?? [])));
        foreach ($ids as $eid) {
            \App\Services\SupervisorService::requireEmployee($eid);
        }
        if (!$ids) {
            Http::flash('err', 'Tick at least one employee.');
            Http::redirect('shift_assign', ['id' => $shiftId]);
        }
        $ok = 0;
        $problems = [];
        foreach ($ids as $eid) {
            try {
                ShiftService::assign($eid, $shiftId, $from, $to);
                $ok++;
            } catch (\InvalidArgumentException $e) {
                $problems[] = '#' . $eid . ': ' . $e->getMessage();
            }
        }
        Http::flash($problems ? 'err' : 'ok', "$ok employee(s) assigned." . ($problems ? ' Not assigned: ' . implode(' ', $problems) : ''));
        Http::redirect('shifts');
    }

    public static function employee_shift_assign(): void
    {
        Http::postOnly();
        Auth::require('shifts.assign');
        $emp = Http::int($_POST, 'employee_id');
        \App\Services\SupervisorService::requireEmployee($emp);
        try {
            ShiftService::assign($emp, Http::int($_POST, 'shift_id'), Http::str($_POST, 'effective_from', 10), Http::str($_POST, 'effective_to', 10) ?: null);
            Http::flash('ok', 'Shift assigned.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('employee_form', ['id' => $emp]);
    }

    public static function employee_shift_update(): void
    {
        Http::postOnly();
        Auth::require('shifts.assign');
        $emp = Http::int($_POST, 'employee_id');
        $emp = (int) Db::value('SELECT employee_id FROM employee_shifts WHERE id = ?', [Http::int($_POST, 'assignment_id')]) ?: $emp;
        \App\Services\SupervisorService::requireEmployee($emp);
        try {
            ShiftService::updateAssignment(Http::int($_POST, 'assignment_id'), Http::int($_POST, 'shift_id'), Http::str($_POST, 'effective_from', 10), Http::str($_POST, 'effective_to', 10) ?: null);
            Http::flash('ok', 'Shift assignment updated.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('employee_form', ['id' => $emp]);
    }

    public static function employee_shift_remove(): void
    {
        Http::postOnly();
        Auth::require('shifts.assign');
        $emp = Http::int($_POST, 'employee_id');
        $emp = (int) Db::value('SELECT employee_id FROM employee_shifts WHERE id = ?', [Http::int($_POST, 'assignment_id')]) ?: $emp;
        \App\Services\SupervisorService::requireEmployee($emp);
        try {
            ShiftService::removeAssignment(Http::int($_POST, 'assignment_id'));
            Http::flash('ok', 'Shift assignment removed. Dates it covered now follow the next applicable shift, or the default office hours.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('employee_form', ['id' => $emp]);
    }

    // ================================================================== departments (super admin, admin, hr)
    public static function departments(): void
    {
        Auth::require('departments.manage');
        View::render('departments', ['rows' => \App\Services\DepartmentService::overview(), 'unassigned' => (int) Db::value("SELECT COUNT(*) FROM employees WHERE is_active = 1 AND (department IS NULL OR TRIM(department) = '')")]);
    }

    public static function department_form(): void
    {
        Auth::require('departments.manage');
        $id = Http::int($_GET, 'id');
        $d = $id ? \App\Services\DepartmentService::find($id) : ['id' => 0, 'name' => '', 'description' => ''];
        if (!$d) {
            Http::abort(404, 'Department not found.');
        }
        $employees = $id ? Db::all('SELECT id, employee_device_id, last_name, first_name, middle_name, suffix, position, department, is_active FROM employees WHERE is_active = 1 OR LOWER(TRIM(department)) = LOWER(?) ORDER BY last_name, first_name', [$d['name']]) : [];
        View::render('department_form', ['d' => $d, 'employees' => $employees, 'members' => $id ? \App\Services\DepartmentService::memberIds($d['name']) : []]);
    }

    public static function department_save(): void
    {
        Http::postOnly();
        Auth::require('departments.manage');
        $id = Http::int($_POST, 'id');
        try {
            if ($id) {
                \App\Services\DepartmentService::update($id, $_POST);
                Http::flash('ok', 'Department updated.');
            } else {
                $id = \App\Services\DepartmentService::create($_POST);
                Http::flash('ok', 'Department added. Now choose its employees below.');
            }
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('department_form', $id ? ['id' => $id] : []);
        }
        Http::redirect('department_form', ['id' => $id]);
    }

    public static function department_members(): void
    {
        Http::postOnly();
        Auth::require('departments.manage');
        $id = Http::int($_POST, 'id');
        try {
            $r = \App\Services\DepartmentService::setMembers($id, (array) ($_POST['employee_ids'] ?? []));
            Http::flash('ok', 'Employees saved: ' . $r['added'] . ' added, ' . $r['removed'] . ' removed.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('department_form', ['id' => $id]);
    }

    public static function department_delete(): void
    {
        Http::postOnly();
        Auth::require('departments.manage');
        try {
            $n = \App\Services\DepartmentService::delete(Http::int($_POST, 'id'));
            Http::flash('ok', 'Department deleted' . ($n ? '; ' . $n . ' employee(s) now have no department.' : '.'));
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
            Http::redirect('department_form', ['id' => Http::int($_POST, 'id')]);
        }
        Http::redirect('departments');
    }

    // ================================================================== supervisors (super admin, admin, hr)
    public static function supervisors(): void
    {
        Auth::require('supervisors.manage');
        View::render('supervisors', ['rows' => \App\Services\SupervisorService::overview()]);
    }

    private static function supervisorUser(int $id): array
    {
        $u = Db::one("SELECT id, username, full_name, is_active FROM users WHERE id = ? AND role = 'supervisor'", [$id]);
        if (!$u) {
            Http::abort(404, 'Supervisor not found.');
        }
        return $u;
    }

    public static function supervisor_form(): void
    {
        Auth::require('supervisors.manage');
        $u = self::supervisorUser(Http::int($_GET, 'id'));
        $employees = Db::all('SELECT id, employee_device_id, last_name, first_name, middle_name, suffix, department FROM employees WHERE is_active = 1 ORDER BY last_name, first_name');
        View::render('supervisor_form', [
            'u' => $u, 'employees' => $employees, 'departments' => \App\Services\DarService::departments(),
            'assignment' => \App\Services\SupervisorService::assignment((int) $u['id']), 'grants' => \App\Services\SupervisorService::activeGrants((int) $u['id']),
            'grantScope' => \App\Services\SupervisorService::grantScope((int) $u['id']), 'inScope' => count(\App\Services\SupervisorService::employeeIds((int) $u['id'])),
        ]);
    }

    public static function supervisor_scope_save(): void
    {
        Http::postOnly();
        Auth::require('supervisors.manage');
        $u = self::supervisorUser(Http::int($_POST, 'id'));
        try {
            \App\Services\SupervisorService::assign((int) $u['id'], (array) ($_POST['employee_ids'] ?? []), (array) ($_POST['departments'] ?? []), Auth::id());
            Http::flash('ok', 'Assignment saved.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('supervisor_form', ['id' => $u['id']]);
    }

    public static function supervisor_grant(): void
    {
        Http::postOnly();
        Auth::require('supervisors.manage');
        $u = self::supervisorUser(Http::int($_POST, 'id'));
        try {
            \App\Services\SupervisorService::grant((int) $u['id'], [
                'review_edit' => !empty($_POST['review_edit']), 'shifts_edit' => !empty($_POST['shifts_edit']), 'dtr_level' => Http::int($_POST, 'dtr_level'),
            ], (array) ($_POST['extra_employee_ids'] ?? []), (array) ($_POST['extra_departments'] ?? []), Auth::id());
            Http::flash('ok', 'Temporary access granted. It ends automatically in 24 hours.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('supervisor_form', ['id' => $u['id']]);
    }

    public static function supervisor_revoke(): void
    {
        Http::postOnly();
        Auth::require('supervisors.manage');
        $u = self::supervisorUser(Http::int($_POST, 'id'));
        $n = \App\Services\SupervisorService::revoke((int) $u['id']);
        Http::flash('ok', $n ? 'Temporary access ended now.' : 'There was no temporary access to end.');
        Http::redirect('supervisor_form', ['id' => $u['id']]);
    }

    // ================================================================== terminal removal (admin)
    public static function device_remove(): void
    {
        Auth::require('devices.manage');
        $dev = Db::one('SELECT * FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [Http::int($_GET, 'id')]);
        if (!$dev) {
            Http::abort(404, 'Device not found.');
        }
        View::render('device_remove', [
            'dev' => $dev,
            'logs' => (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$dev['id']]),
            'linked' => (int) Db::value('SELECT COUNT(*) FROM employee_device_map WHERE device_id = ? AND device_removed_at IS NULL', [$dev['id']]),
        ]);
    }

    public static function device_delete(): void
    {
        Http::postOnly();
        Auth::require('devices.manage');
        $id = Http::int($_POST, 'id');
        $dev = Db::one('SELECT * FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [$id]);
        if (!$dev) {
            Http::abort(404, 'Device not found.');
        }
        if (trim((string) ($_POST['confirm_name'] ?? '')) !== $dev['name']) {
            Http::flash('err', 'The name you typed does not match. Nothing was removed.');
            Http::redirect('device_remove', ['id' => $id]);
        }
        \App\Services\DeviceRemoval::remove($id);
        Http::flash('ok', 'Device "' . $dev['name'] . '" was removed. Its stored attendance records were kept.');
        Http::redirect('devices');
    }

    // ================================================================== .dat export (admin, hr)
    public static function log_export(): void
    {
        Auth::require('logs.export');
        $f = [
            'source' => in_array($_GET['source'] ?? '', ['web', 'terminals'], true) ? (string) $_GET['source'] : 'all',
            'device_id' => Http::int($_GET, 'device_id'), 'employee_id' => Http::int($_GET, 'employee_id'),
            'from' => Http::isDate(Http::str($_GET, 'from', 10)) ? Http::str($_GET, 'from', 10) : '', 'to' => Http::isDate(Http::str($_GET, 'to', 10)) ? Http::str($_GET, 'to', 10) : '',
        ];
        $terminals = Db::all('SELECT id, name, model FROM devices WHERE is_virtual = 0 AND deleted_at IS NULL ORDER BY name');
        $as = Http::int($_GET, 'as_device', isset($_GET['p']) && !isset($_GET['as_device']) && $terminals ? (int) $terminals[0]['id'] : 0);
        $machine = max(1, min(254, Http::int($_GET, 'machine_no', 1)));
        $stats = [];
        if (isset($_GET['download'])) {
            @set_time_limit(300);
            $name = 'attlog_export_' . date('Ymd_His') . '.dat';
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: private, no-store');
            foreach (\App\Services\ExportService::lines($f, $as, $machine, $stats) as $line) {
                echo $line, "\r\n";
            }
            Audit::event('logs.export', 'device', $as ?: null, json_encode($f) . ' => ' . ($stats['written'] ?? 0) . ' line(s)');
            return;
        }
        foreach (\App\Services\ExportService::lines($f, $as, $machine, $stats) as $_) {
        }
        View::render('log_export', ['f' => $f, 'terminals' => $terminals, 'employees' => Db::all('SELECT id, last_name, first_name FROM employees ORDER BY last_name, first_name'), 'as' => $as, 'machine' => $machine, 'stats' => $stats]);
    }

    // ================================================================== .dat import (admin)
    public static function log_import(): void
    {
        Auth::require('logs.import');
        $devices = Db::all('SELECT id, name, model FROM devices WHERE is_virtual = 0 AND deleted_at IS NULL ORDER BY name');
        $recent = Db::all("SELECT r.*, d.name AS device_name, u.username FROM sync_runs r JOIN devices d ON d.id = r.device_id LEFT JOIN users u ON u.id = r.triggered_by WHERE (r.message LIKE '[.dat import]%' OR r.message LIKE '[.mdb import]%') ORDER BY r.id DESC LIMIT 15");
        View::render('log_import', ['devices' => $devices, 'recent' => $recent, 'maxMb' => min(\App\Services\ImportService::MAX_BYTES, self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')) / 1048576]);
    }

    public static function log_import_preview(): void
    {
        Http::postOnly();
        Auth::require('logs.import');
        $dev = Http::int($_POST, 'device_id');
        $f = $_FILES['file'] ?? null;
        $err = null;
        if (!Db::value('SELECT id FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [$dev])) {
            $err = 'Choose the device this file was exported from.';
        } elseif (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err = 'Choose a .dat or .mdb file to upload.';
        } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $err = 'The file is larger than the server allows (upload_max_filesize / post_max_size in php.ini).';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $err = 'Upload failed (code ' . (int) $f['error'] . '). Try again.';
        } elseif ($f['size'] > \App\Services\ImportService::MAX_BYTES) {
            $err = 'The file is too large (limit ' . (int) (\App\Services\ImportService::MAX_BYTES / 1048576) . ' MB).';
        } elseif (!preg_match('/\.(dat|txt|csv|log|mdb)$/i', (string) $f['name'])) {
            $err = 'Only .dat (or .txt / .csv) exports and ZKTime .mdb databases are accepted.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $err = 'Invalid upload.';
        }
        if ($err) {
            Http::flash('err', $err);
            Http::redirect('log_import');
        }
        $isMdb = (bool) preg_match('/\.mdb$/i', (string) $f['name']);
        $token = \App\Services\ImportService::stage($f['tmp_name'], true, $isMdb ? 'mdb' : 'dat');
        $_SESSION['imports'][$token] = ['name' => basename((string) $f['name']), 'device_id' => $dev, 'size' => (int) $f['size']];
        Http::redirect('log_import_review', ['token' => $token]);
    }

    public static function log_import_review(): void
    {
        Auth::require('logs.import');
        $token = Http::str($_GET, 'token', 32);
        $meta = $_SESSION['imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('log_import');
        }
        $device = Db::one('SELECT * FROM devices WHERE id = ?', [$meta['device_id']]);
        @set_time_limit(300);
        try {
            $st = \App\Services\ImportService::analyze(\App\Services\ImportService::path($token), (int) $meta['device_id']);
        } catch (\InvalidArgumentException $e) {      // e.g. an .mdb that is not a ZKTime database
            \App\Services\ImportService::discard($token);
            unset($_SESSION['imports'][$token]);
            Http::flash('err', $e->getMessage());
            Http::redirect('log_import');
        }
        $meta['kind'] = \App\Services\ImportService::kind(\App\Services\ImportService::path($token));
        View::render('log_import_review', compact('token', 'meta', 'device', 'st'));
    }

    public static function log_import_commit(): void
    {
        Http::postOnly();
        Auth::require('logs.import');
        $token = Http::str($_POST, 'token', 32);
        $meta = $_SESSION['imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('log_import');
        }
        if (isset($_POST['cancel'])) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['imports'][$token]);
            Http::flash('info', 'Import cancelled. Nothing was saved.');
            Http::redirect('log_import');
        }
        @set_time_limit(600);
        try {
            $r = \App\Services\ImportService::commit(\App\Services\ImportService::path($token), (int) $meta['device_id'], $meta['name'], Auth::id());
        } catch (\Throwable $e) {
            error_log('[dtr] import failed: ' . $e);
            Http::flash('err', 'Import failed and was rolled back: ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'the file could not be read completely.'));
            Http::redirect('log_import');
        }
        \App\Services\ImportService::discard($token);
        unset($_SESSION['imports'][$token]);
        Audit::event('logs.import', 'device', (int) $meta['device_id'], $meta['name'] . ": {$r['new']} new, {$r['duplicate']} duplicate");
        Http::flash('ok', sprintf('Imported %s: %d new record(s), %d already stored, %d unreadable line(s) skipped.', $meta['name'], $r['new'], $r['duplicate'], $r['invalid']));
        Http::redirect('logs', ['device_id' => (int) $meta['device_id']]);
    }

    // ================================================================== employees: CSV template / export / bulk import
    public static function employees_template(): void
    {
        Auth::require('employees.manage');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="employee_import_template.csv"');
        header('Cache-Control: private, no-store');
        echo \App\Services\EmployeeCsv::template();
        exit;
    }

    /** All employees (GET) or only the ticked ones (POST from the Employees list). */
    public static function employees_export(): void
    {
        Auth::require('employees.manage');
        $ids = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Http::verifyCsrf();
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
            if (!$ids) {
                Http::flash('err', 'Tick at least one employee to export.');
                Http::redirect('employees');
            }
        }
        @set_time_limit(300);
        Audit::event('employee.export_csv', null, null, $ids === null ? (string) Db::value('SELECT COUNT(*) FROM employees') . ' employees' : count($ids) . ' selected employees');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="employees_' . ($ids === null ? '' : 'selected_') . date('Ymd_His') . '.csv"');
        header('Cache-Control: private, no-store');
        foreach (\App\Services\EmployeeCsv::export($ids) as $line) {
            echo $line;
        }
        exit;
    }

    public static function employee_csv(): void
    {
        Auth::require('employees.manage');
        View::render('employee_csv', ['devices' => self::linkableDevices(), 'statuses' => EmployeeService::STATUSES, 'maxMb' => min(5 * 1048576, self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')) / 1048576]);
    }

    public static function employee_csv_preview(): void
    {
        Http::postOnly();
        Auth::require('employees.manage');
        $f = $_FILES['file'] ?? null;
        $status = strtolower(Http::str($_POST, 'employment_status', 20));
        $err = null;
        if (!in_array($status, EmployeeService::STATUSES, true)) {
            $err = 'Choose the employment status to use for rows that leave it blank.';
        } elseif (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err = 'Choose a .csv file to upload.';
        } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $err = 'The file is larger than the server allows (upload_max_filesize / post_max_size in php.ini).';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $err = 'Upload failed (code ' . (int) $f['error'] . '). Try again.';
        } elseif ($f['size'] > 5 * 1048576) {
            $err = 'The file is larger than 5 MB.';
        } elseif (!preg_match('/\.(csv|txt)$/i', (string) $f['name'])) {
            $err = 'Only .csv files are accepted. In Excel use File > Save As > "CSV (Comma delimited)".';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $err = 'Invalid upload.';
        }
        $deviceId = Http::int($_POST, 'device_id') ?: null;               // optional
        if (!$err && $deviceId) {
            if (!Auth::can('devices.manage')) {
                $err = 'Your role cannot link employees to a device. Leave the device empty.';
            } elseif (!Db::value('SELECT id FROM devices WHERE id = ? AND is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL', [$deviceId])) {
                $err = 'That device is not available.';
            }
        }
        if ($err) {
            Http::flash('err', $err);
            Http::redirect('employee_csv');
        }
        $token = \App\Services\ImportService::stage($f['tmp_name'], true, 'csv');
        $_SESSION['csv_imports'][$token] = ['name' => basename((string) $f['name']), 'status' => $status, 'update' => !empty($_POST['update_existing']), 'device_id' => $deviceId, 'push' => $deviceId && !empty($_POST['push_names'])];
        Http::redirect('employee_csv_review', ['token' => $token]);
    }

    public static function employee_csv_review(): void
    {
        Auth::require('employees.manage');
        $token = Http::str($_GET, 'token', 32);
        $meta = $_SESSION['csv_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_csv');
        }
        try {
            $a = \App\Services\EmployeeCsv::analyze(\App\Services\ImportService::path($token), $meta['status'], $meta['update'], $meta['device_id'] ?? null, Auth::can('employees.create'));
        } catch (\InvalidArgumentException $e) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['csv_imports'][$token]);
            Http::flash('err', $e->getMessage());
            Http::redirect('employee_csv');
        }
        $deviceName = !empty($meta['device_id']) ? (string) Db::value('SELECT name FROM devices WHERE id = ?', [$meta['device_id']]) : '';
        View::render('employee_csv_review', compact('token', 'meta', 'a', 'deviceName'));
    }

    public static function employee_csv_commit(): void
    {
        Http::postOnly();
        Auth::require('employees.manage');
        $token = Http::str($_POST, 'token', 32);
        $meta = $_SESSION['csv_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_csv');
        }
        if (isset($_POST['cancel'])) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['csv_imports'][$token]);
            Http::flash('info', 'Import cancelled. Nothing was saved.');
            Http::redirect('employee_csv');
        }
        $deviceId = !empty($meta['device_id']) && Auth::can('devices.manage') ? (int) $meta['device_id'] : null;
        $push = $deviceId && !empty($meta['push']);
        try {
            if ($push) {
                $pre = \App\Services\EmployeeCsv::analyze(\App\Services\ImportService::path($token), $meta['status'], $meta['update'], $deviceId, Auth::can('employees.create'));
                if ($pre['counts']['link'] > 100) {
                    Http::flash('err', 'Pushing names to the terminal is limited to 100 employees per import (each one needs a device connection). Split the file, or upload again without "push names" and use Link / Enroll afterwards.');
                    Http::redirect('employee_csv_review', ['token' => $token]);
                }
            }
            $r = \App\Services\EmployeeCsv::commit(\App\Services\ImportService::path($token), $meta['status'], $meta['update'], $deviceId, (bool) $push, Auth::can('employees.create'));
        } catch (\Throwable $e) {
            error_log('[dtr] CSV import failed: ' . $e);
            Http::flash('err', 'Import failed and was rolled back: ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'a value conflicts with an existing employee (for example an Employee ID that is already used).'));
            Http::redirect('employee_csv');
        }
        \App\Services\ImportService::discard($token);
        unset($_SESSION['csv_imports'][$token]);
        Audit::event('employee.import_csv', null, null, $meta['name'] . ": {$r['created']} created, {$r['updated']} updated, {$r['skipped']} unchanged, {$r['errors']} rejected" . ($deviceId ? ", device=$deviceId linked={$r['linked']} link_problems=" . count($r['link_problems']) . ($push ? ' pushed' : '') : ''));
        Http::flash('ok', sprintf('Imported %s: %d employee(s) created, %d updated, %d left unchanged, %d row(s) rejected.', $meta['name'], $r['created'], $r['updated'], $r['skipped'], $r['errors'])
            . ($deviceId ? sprintf(' %d linked to the device%s.', $r['linked'], $push ? ' and their names pushed' : '') : ' Not linked to any device (you can do that from each employee row).'));
        if ($r['link_problems']) {
            Http::flash('err', 'Some employees were imported but could not be linked: ' . implode(' | ', array_slice($r['link_problems'], 0, 8)) . (count($r['link_problems']) > 8 ? ' | and ' . (count($r['link_problems']) - 8) . ' more' : ''));
        }
        Http::redirect('employees');
    }

    // ================================================================== employee import from a ZKTime .mdb
    public static function employee_import(): void
    {
        Auth::require('employees.create');
        $devices = Auth::can('devices.manage') ? Db::all('SELECT id, name, model FROM devices WHERE is_virtual = 0 AND deleted_at IS NULL ORDER BY name') : [];
        View::render('employee_import', ['devices' => $devices, 'statuses' => EmployeeService::STATUSES, 'maxMb' => min(\App\Services\ImportService::MAX_BYTES, self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')) / 1048576]);
    }

    public static function employee_import_preview(): void
    {
        Http::postOnly();
        Auth::require('employees.create');
        $f = $_FILES['file'] ?? null;
        $dev = Http::int($_POST, 'device_id');
        $status = strtolower(Http::str($_POST, 'employment_status', 20));
        $err = null;
        if ($dev && !Auth::can('devices.manage')) {
            Http::abort(403, 'You do not have permission to do that.');
        }
        if ($dev && !Db::value('SELECT id FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [$dev])) {
            $err = 'That device does not exist.';
        } elseif (!in_array($status, EmployeeService::STATUSES, true)) {
            $err = 'Choose the employment status to give the imported employees.';
        } elseif (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err = 'Choose a .mdb file to upload.';
        } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $err = 'The file is larger than the server allows (upload_max_filesize / post_max_size in php.ini).';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $err = 'Upload failed (code ' . (int) $f['error'] . '). Try again.';
        } elseif ($f['size'] > \App\Services\ImportService::MAX_BYTES) {
            $err = 'The file is too large.';
        } elseif (!preg_match('/\.mdb$/i', (string) $f['name'])) {
            $err = 'Only ZKTime .mdb databases are accepted here.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $err = 'Invalid upload.';
        }
        if ($err) {
            Http::flash('err', $err);
            Http::redirect('employee_import');
        }
        $token = \App\Services\ImportService::stage($f['tmp_name'], true, 'mdb');
        $_SESSION['emp_imports'][$token] = ['name' => basename((string) $f['name']), 'device_id' => $dev, 'status' => $status, 'size' => (int) $f['size']];
        Http::redirect('employee_import_review', ['token' => $token]);
    }

    public static function employee_import_review(): void
    {
        Auth::require('employees.create');
        $token = Http::str($_GET, 'token', 32);
        $meta = $_SESSION['emp_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_import');
        }
        @set_time_limit(300);
        try {
            $a = \App\Services\EmployeeImport::analyze(\App\Services\ImportService::path($token));
        } catch (\InvalidArgumentException $e) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['emp_imports'][$token]);
            Http::flash('err', $e->getMessage());
            Http::redirect('employee_import');
        }
        $device = $meta['device_id'] ? Db::one('SELECT name FROM devices WHERE id = ?', [$meta['device_id']]) : null;
        View::render('employee_import_review', compact('token', 'meta', 'a', 'device'));
    }

    public static function employee_import_commit(): void
    {
        Http::postOnly();
        Auth::require('employees.create');
        $token = Http::str($_POST, 'token', 32);
        $meta = $_SESSION['emp_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_import');
        }
        if (isset($_POST['cancel'])) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['emp_imports'][$token]);
            Http::flash('info', 'Import cancelled. Nothing was saved.');
            Http::redirect('employee_import');
        }
        if ($meta['device_id'] && !Auth::can('devices.manage')) {
            Http::abort(403, 'You do not have permission to do that.');
        }
        @set_time_limit(600);
        try {
            $r = \App\Services\EmployeeImport::commit(\App\Services\ImportService::path($token), (string) $meta['status'], $meta['device_id'] ?: null);
        } catch (\Throwable $e) {
            error_log('[dtr] employee import failed: ' . $e);
            Http::flash('err', 'Import failed and was rolled back: ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'the file could not be read completely.'));
            Http::redirect('employee_import');
        }
        \App\Services\ImportService::discard($token);
        unset($_SESSION['emp_imports'][$token]);
        Audit::event('employee.import_mdb', null, null, $meta['name'] . ": {$r['created']} created, {$r['exists']} existing, {$r['skipped']} skipped, {$r['linked']} linked");
        Http::flash('ok', sprintf('Imported %s: %d employee(s) created, %d already existed, %d skipped%s.', $meta['name'], $r['created'], $r['exists'], $r['skipped'], $r['linked'] ? ", {$r['linked']} linked to the device" : ''));
        Http::redirect('employees');
    }

    // ================================================================== bulk import of device users from a ZK Bio user .dat (Super Admin, Admin)
    public static function employee_dat(): void
    {
        Auth::require('employees.import_users');
        $devices = Auth::can('devices.manage') ? Db::all('SELECT id, name, model FROM devices WHERE is_virtual = 0 AND deleted_at IS NULL ORDER BY name') : [];
        View::render('employee_dat', ['devices' => $devices, 'statuses' => EmployeeService::STATUSES, 'maxMb' => min(\App\Services\DeviceUserDat::MAX_BYTES, self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')) / 1048576]);
    }

    public static function employee_dat_preview(): void
    {
        Http::postOnly();
        Auth::require('employees.import_users');
        $f = $_FILES['file'] ?? null;
        $dev = Http::int($_POST, 'device_id');
        $status = strtolower(Http::str($_POST, 'employment_status', 20));
        $err = null;
        if ($dev && !Auth::can('devices.manage')) {
            Http::abort(403, 'You do not have permission to do that.');
        }
        if ($dev && !Db::value('SELECT id FROM devices WHERE id = ? AND is_virtual = 0 AND deleted_at IS NULL', [$dev])) {
            $err = 'That device does not exist.';
        } elseif (!in_array($status, EmployeeService::STATUSES, true)) {
            $err = 'Choose the employment status to give the imported employees.';
        } elseif (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err = 'Choose a .dat file to upload.';
        } elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > \App\Services\DeviceUserDat::MAX_BYTES) {
            $err = 'The file is too large for a user file.';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $err = 'Upload failed (code ' . (int) $f['error'] . '). Try again.';
        } elseif (!preg_match('/\.dat$/i', (string) $f['name'])) {
            $err = 'Only a .dat file exported from the ZK Bio device is accepted here.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $err = 'Invalid upload.';
        }
        if (!$err) {
            try {
                \App\Services\DeviceUserDat::analyze($f['tmp_name']);          // reject a wrong / unsupported file before anything is kept
            } catch (\InvalidArgumentException $e) {
                $err = $e->getMessage();
            }
        }
        if ($err) {
            Http::flash('err', $err);
            Http::redirect('employee_dat');
        }
        $token = \App\Services\ImportService::stage($f['tmp_name'], true, 'dat');
        $_SESSION['dat_imports'][$token] = ['name' => basename((string) $f['name']), 'device_id' => $dev, 'status' => $status, 'size' => (int) $f['size']];
        Http::redirect('employee_dat_review', ['token' => $token]);
    }

    public static function employee_dat_review(): void
    {
        Auth::require('employees.import_users');
        $token = Http::str($_GET, 'token', 32);
        $meta = $_SESSION['dat_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_dat');
        }
        try {
            $a = \App\Services\DeviceUserDat::analyze(\App\Services\ImportService::path($token));
        } catch (\InvalidArgumentException $e) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['dat_imports'][$token]);
            Http::flash('err', $e->getMessage());
            Http::redirect('employee_dat');
        }
        $device = $meta['device_id'] ? Db::one('SELECT name FROM devices WHERE id = ?', [$meta['device_id']]) : null;
        View::render('employee_dat_review', compact('token', 'meta', 'a', 'device'));
    }

    public static function employee_dat_commit(): void
    {
        Http::postOnly();
        Auth::require('employees.import_users');
        $token = Http::str($_POST, 'token', 32);
        $meta = $_SESSION['dat_imports'][$token] ?? null;
        if (!$meta || !is_file(\App\Services\ImportService::path($token))) {
            Http::flash('err', 'That upload has expired. Please upload the file again.');
            Http::redirect('employee_dat');
        }
        if (isset($_POST['cancel'])) {
            \App\Services\ImportService::discard($token);
            unset($_SESSION['dat_imports'][$token]);
            Http::flash('info', 'Import cancelled. Nothing was saved.');
            Http::redirect('employee_dat');
        }
        if ($meta['device_id'] && !Auth::can('devices.manage')) {
            Http::abort(403, 'You do not have permission to do that.');
        }
        @set_time_limit(600);
        try {
            $r = \App\Services\DeviceUserDat::commit(\App\Services\ImportService::path($token), (string) $meta['status'], $meta['device_id'] ?: null);
        } catch (\Throwable $e) {
            error_log('[dtr] device user import failed: ' . $e);
            Http::flash('err', 'Import failed: ' . ($e instanceof \InvalidArgumentException ? $e->getMessage() : 'the file could not be read completely.'));
            Http::redirect('employee_dat');
        }
        \App\Services\ImportService::discard($token);
        unset($_SESSION['dat_imports'][$token]);
        Audit::event('employee.import_dat', null, null, $meta['name'] . ": {$r['total']} found, {$r['created']} imported, {$r['duplicate']} duplicate, {$r['invalid']} invalid, " . count($r['failed']) . ' failed');
        header('Cache-Control: no-store');
        View::render('employee_dat_result', ['r' => $r, 'meta' => $meta]);
    }

    private static function iniBytes(string $key): int
    {
        $v = trim((string) ini_get($key));
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    }

    // ================================================================== web clock: employee side (public, LAN only)
    private static function clockGuard(): void
    {
        if (Config::get('web_clock.require_login', false) && !Auth::canUseWebClock()) {
            Http::notFound();        // strict mode: only Super Admin / users with Web clock access may even open the clock
        }
        // Employees clock in with their Device ID + PIN, no application login. Protection: switch (web_clock.enabled), office-network
        // rule, per-PIN lockout and per-address throttling in WebClockService. The ADMIN pages (PINs, log) still need webclock.manage.
        if (!WebClockService::enabled()) {
            Http::abort(403, 'Web clock-in is switched off.');
        }
        if (!WebClockService::networkAllowed(Http::ip())) {
            Http::abort(403, 'Web clock-in is only available from the office network.');
        }
    }

    private static function ua(): string
    {
        return (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    }

    public static function clock(): void
    {
        self::clockGuard();
        header('Cache-Control: no-store');
        View::render('clock', ['serverTs' => WebClockService::now(), 'tz' => date_default_timezone_get(), 'org' => (string) Config::get('dtr.agency_name', ''), 'flash' => Http::takeFlash()], false);
    }

    public static function clock_submit(): void
    {
        self::clockGuard();
        Http::postOnly();
        $act = (string) ($_POST['action'] ?? '');
        if (!in_array($act, ['in', 'out', 'view'], true)) {
            Http::abort(400, 'Unknown action.');
        }
        $id = Http::str($_POST, 'employee_id', 40);
        $a = WebClockService::authenticate($id, (string) ($_POST['pin'] ?? ''), Http::ip(), self::ua(), $act);
        if (!$a['ok']) {
            Http::flash('err', (string) $a['message']);
            Http::redirect('clock');
        }
        if ($a['must_change']) {
            Http::flash('info', 'Your PIN was set by HR. Please choose your own PIN before you continue.');
            Http::redirect('clock_pin');
        }
        $emp = $a['employee'];
        $name = EmployeeService::displayName($emp, false);
        if ($act === 'view') {
            $_SESSION['clock_result'] = ['ok' => true, 'type' => 'view', 'name' => $name, 'time' => null, 'today' => WebClockService::today((int) $emp['id'])];
            WebClockService::log((int) $emp['id'], $emp['employee_device_id'], 'view', 'ok', Http::ip(), self::ua());
        } else {
            $r = WebClockService::punch($emp, $act, Http::ip(), self::ua());
            $_SESSION['clock_result'] = ['ok' => $r['ok'], 'type' => $act, 'name' => $name, 'time' => $r['time'], 'today' => $r['today'], 'message' => $r['message']];
        }
        Http::redirect('clock_done');
    }

    public static function clock_done(): void
    {
        self::clockGuard();
        $r = $_SESSION['clock_result'] ?? null;
        unset($_SESSION['clock_result']);              // shown once; a refresh cannot repeat or re-display it
        if (!$r) {
            Http::redirect('clock');
        }
        header('Cache-Control: no-store');
        View::render('clock_done', ['r' => $r], false);
    }

    public static function clock_pin(): void
    {
        self::clockGuard();
        $msg = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Http::verifyCsrf();
            $new = (string) ($_POST['new'] ?? '');
            if ($new !== (string) ($_POST['confirm'] ?? '')) {
                $msg = 'The new PIN and its confirmation do not match.';
            } else {
                $r = WebClockService::changePin(Http::str($_POST, 'employee_id', 40), (string) ($_POST['pin'] ?? ''), $new, Http::ip(), self::ua());
                if ($r['ok']) {
                    Http::flash('ok', 'PIN changed. You can now clock in or out.');
                    Http::redirect('clock');
                }
                $msg = $r['message'];
            }
        }
        header('Cache-Control: no-store');
        View::render('clock_pin', ['msg' => $msg, 'flash' => Http::takeFlash(), 'minLen' => (int) Config::get('web_clock.min_pin_length', 6)], false);
    }

    // ================================================================== web clock: administration
    public static function webclock(): void
    {
        Auth::require('webclock.manage');
        $rows = Db::all('SELECT e.id, e.employee_device_id, e.last_name, e.first_name, e.middle_name, e.suffix, e.is_active, w.is_enabled, w.pin_set_at, w.must_change, w.locked_until, w.last_used_at FROM employees e LEFT JOIN employee_web_clock w ON w.employee_id = e.id WHERE e.is_active = 1 ORDER BY e.last_name, e.first_name LIMIT 1000');
        $events = Db::all('SELECT v.*, e.last_name, e.first_name FROM web_clock_events v LEFT JOIN employees e ON e.id = v.employee_id ORDER BY v.id DESC LIMIT 100');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'SERVER-IP');
        View::render('webclock', ['rows' => $rows, 'events' => $events, 'url' => (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . $host . '/clock', 'now' => date('Y-m-d H:i:s')]);
    }

    /** One employee: generate | set | disable | enable | unlock */
    public static function webclock_pin(): void
    {
        Http::postOnly();
        Auth::require('webclock.manage');
        $emp = Http::int($_POST, 'employee_id');
        $act = (string) ($_POST['do'] ?? '');
        try {
            $e = Db::one('SELECT * FROM employees WHERE id = ?', [$emp]);
            if (!$e) {
                throw new \InvalidArgumentException('Employee not found.');
            }
            $name = EmployeeService::displayName($e);
            switch ($act) {
                case 'generate':
                    $pin = WebClockService::randomPin();
                    WebClockService::setPin($emp, $pin, true, Auth::id());
                    Http::flash('ok', "Temporary web clock PIN for {$name}: {$pin}   - give it to the employee now. It cannot be shown again; they must choose their own PIN on first use.");
                    break;
                case 'set':
                    WebClockService::setPin($emp, (string) ($_POST['pin'] ?? ''), true, Auth::id());
                    Http::flash('ok', 'PIN saved. The employee must choose a new PIN on first use.');
                    break;
                case 'disable':
                    WebClockService::setEnabled($emp, false);
                    Http::flash('ok', 'Web clock-in disabled for this employee.');
                    break;
                case 'enable':
                    WebClockService::setEnabled($emp, true);
                    Http::flash('ok', 'Web clock-in enabled for this employee.');
                    break;
                case 'unlock':
                    WebClockService::unlock($emp);
                    Http::flash('ok', 'Unlocked.');
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown action.');
            }
            Audit::event('webclock.' . $act, 'employee', $emp);
        } catch (\InvalidArgumentException $ex) {
            Http::flash('err', $ex->getMessage());
        }
        Http::redirect(($_POST['back'] ?? '') === 'webclock' ? 'webclock' : 'employee_form', ($_POST['back'] ?? '') === 'webclock' ? [] : ['id' => $emp]);
    }

    /** Create temporary PINs for many employees and show a printable list ONCE. */
    public static function webclock_bulk(): void
    {
        Http::postOnly();
        Auth::require('webclock.manage');
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        if (!$ids) {
            Http::flash('err', 'Tick at least one employee.');
            Http::redirect('webclock');
        }
        $list = [];
        foreach ($ids as $id) {
            $e = Db::one('SELECT * FROM employees WHERE id = ? AND is_active = 1', [$id]);
            if (!$e) {
                continue;
            }
            $pin = WebClockService::randomPin();
            WebClockService::setPin($id, $pin, true, Auth::id());
            $list[] = ['no' => $e['employee_device_id'], 'name' => EmployeeService::displayName($e), 'pin' => $pin];
        }
        Audit::event('webclock.bulk', null, null, count($list) . ' PIN(s) generated');
        header('Cache-Control: no-store');
        View::render('webclock_pins', ['list' => $list, 'url' => (!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'SERVER-IP') . '/clock']);
    }

    // ================================================================== DTR
    public static function dtr(): void
    {
        Auth::require('dtr.view');
        $selfOnly = Auth::isEmployee();
        if ($selfOnly) {
            if (!Auth::selfEmployeeId()) {
                Http::abort(403, 'Your account is not linked to an employee record. Please ask the administrator.');
            }
            if (isset($_GET['employee_id']) && Http::int($_GET, 'employee_id') !== Auth::selfEmployeeId()) {
                Http::abort(403, 'You can only view your own Daily Time Record.');
            }
            $_GET['employee_id'] = (string) Auth::selfEmployeeId();      // nothing else can ever be requested
        }
        $employees = Db::all('SELECT e.id, e.last_name, e.first_name, e.middle_name, e.suffix, e.employee_device_id, e.is_active FROM employees e WHERE 1=1' . ($selfOnly ? ' AND e.id = ' . Auth::selfEmployeeId() : '') . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.is_active DESC, e.last_name, e.first_name');
        $empId = Http::int($_GET, 'employee_id');
        if ($empId) {
            \App\Services\SupervisorService::requireEmployee($empId);
        }
        $year = Http::int($_GET, 'year', (int) date('Y'));
        $month = Http::int($_GET, 'month', (int) date('n'));
        $year = max(2000, min(2100, $year));
        $month = max(1, min(12, $month));
        $dim = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $fromDay = max(1, min($dim, Http::int($_GET, 'from_day', 1)));
        $toDay = max($fromDay, min($dim, Http::int($_GET, 'to_day', $dim)));
        $built = null;
        $raw = [];
        $audit = [];
        if ($empId) {
            $darOpts = $selfOnly ? ['dar' => 'off', 'dar_seed' => 1] : self::darOpts();      // no accomplishments for an employee account
            $built = DtrBuilder::build($empId, $year, $month, sprintf('%04d-%02d-%02d', $year, $month, $fromDay), sprintf('%04d-%02d-%02d', $year, $month, $toDay), $darOpts);
            $raw = self::rawPunches($empId, sprintf('%04d-%02d-01', $year, $month), sprintf('%04d-%02d-%02d', $year, $month, $dim));
            $audit = $selfOnly ? [] : Db::all('SELECT a.*, u.username FROM dtr_audit a LEFT JOIN users u ON u.id = a.user_id WHERE a.employee_id = ? AND a.work_date BETWEEN ? AND ? ORDER BY a.id DESC LIMIT 50', [$empId, sprintf('%04d-%02d-01', $year, $month), sprintf('%04d-%02d-%02d', $year, $month, $dim)]);
        }
        $hasMap = $empId ? (bool) Db::value('SELECT id FROM employee_device_map WHERE employee_id = ?', [$empId]) : true;
        $darOpts ??= $selfOnly ? ['dar' => 'off', 'dar_seed' => 1] : self::darOpts();
        $bulk = null;
        if (can('dtr.print') && !$selfOnly) {
            $bulk = [
                'dept' => trim((string) ($_GET['bulk_dept'] ?? '')), 'status' => trim((string) ($_GET['bulk_status'] ?? '')), 'q' => trim((string) ($_GET['bulk_q'] ?? '')),
                'departments' => array_column(Db::all("SELECT DISTINCT department FROM employees WHERE is_active = 1 AND department IS NOT NULL AND department <> '' ORDER BY department"), 'department'),
                'rows' => isset($_GET['bulk_open']) ? self::bulkMatches($_GET) : [],
                'open' => isset($_GET['bulk_open']),
            ];
        }
        View::render('dtr', compact('bulk', 'darOpts', 'employees', 'empId', 'year', 'month', 'dim', 'fromDay', 'toDay', 'built', 'raw', 'audit', 'hasMap'));
    }

    /** @return array<string,list<array>> date => raw punches (original data, read-only) */
    private static function rawPunches(int $empId, string $from, string $to): array
    {
        $rows = Db::all('SELECT l.punch_time, l.punch_state, ' . (Auth::can('webclock.manage') ? 'd.name' : "''") . ' AS device_name FROM attendance_logs l JOIN devices d ON d.id = l.device_id JOIN employee_device_map m ON m.device_id = l.device_id AND m.device_user_id = l.device_user_id WHERE m.employee_id = ? AND l.punch_time BETWEEN ? AND ? ORDER BY l.punch_time', [$empId, $from . ' 00:00:00', $to . ' 23:59:59']);
        $out = [];
        foreach ($rows as $r) {
            $out[substr($r['punch_time'], 0, 10)][] = $r;
        }
        return $out;
    }

    public static function dtr_correct(): void
    {
        Http::postOnly();
        if (!Auth::can('dtr.correct') && !Auth::can('review.correct')) {
            Auth::require('dtr.correct');
        }
        $emp = Http::int($_POST, 'employee_id');
        \App\Services\SupervisorService::requireEmployee($emp);
        $date = Http::str($_POST, 'date', 10);
        $back = Http::str($_POST, 'back', 10) === 'review' ? ['dtr_review', ['year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2)]] : null;
        $reason = Http::str($_POST, 'reason', 255);
        $changed = 0;
        if (isset($_POST['slot'], $_POST['slot_time'])) {          // the one-field form on the Needs Review page
            $sl = (string) $_POST['slot'];
            if (in_array($sl, ['am_in', 'am_out', 'pm_in', 'pm_out'], true)) {
                $_POST['t'] = [$sl => (string) $_POST['slot_time']];
                $_POST['cur'] = [$sl => ''];
            }
        }
        $reviewOnly = !Auth::can('dtr.correct');
        if ($reviewOnly) {
            // Needs Review grant only: the one-field "fill in a missing punch" form, nothing else (no swaps, remarks or reverts)
            if (!isset($_POST['slot'], $_POST['slot_time'])) {
                Auth::require('dtr.correct');
            }
            unset($_POST['swap'], $_POST['revert'], $_POST['remark'], $_POST['remark_cur'], $_POST['half_remark'], $_POST['half_remark_cur']);
        }
        try {
            if (!Http::isDate($date)) {
                throw new \InvalidArgumentException('Invalid date.');
            }
            if ($reviewOnly) {
                $day = DtrBuilder::build($emp, (int) substr($date, 0, 4), (int) substr($date, 5, 2), $date, $date, ['dar' => 'off'])['rows'][(int) substr($date, 8, 2) - 1];
                if ($day[(string) $_POST['slot']] !== null) {
                    throw new \InvalidArgumentException('That column already has a time. With Needs Review access you can only fill in a missing one.');
                }
            }
            $swap = Http::str($_POST, 'swap', 10);
            if ($swap !== '') {
                Corrections::swap($emp, $date, $swap, $reason, Auth::id());
                Http::flash('ok', 'The two columns were swapped on the processed DTR. The original device logs were not modified.');
                $back ? Http::redirect($back[0], $back[1]) : Http::redirect('dtr', ['employee_id' => $emp, 'year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2), 'from_day' => Http::int($_POST, 'from_day', 1), 'to_day' => Http::int($_POST, 'to_day', 31)]);
            }
            foreach (['am_in', 'am_out', 'pm_in', 'pm_out'] as $slot) {
                if (isset($_POST['revert'][$slot])) {
                    Corrections::revertSlot($emp, $date, $slot, Auth::id());
                    $changed++;
                    continue;
                }
                $new = Http::str($_POST['t'] ?? [], $slot, 8);
                $cur = Http::str($_POST['cur'] ?? [], $slot, 8);
                if (substr($new, 0, 5) !== substr($cur, 0, 5)) {
                    Corrections::setSlot($emp, $date, $slot, $new === '' ? null : $new, $reason, Auth::id());
                    $changed++;
                }
            }
            $remark = Http::str($_POST, 'remark', 60);
            if ($remark !== Http::str($_POST, 'remark_cur', 60)) {
                Corrections::setRemark($emp, $date, $remark, Auth::id());
                $changed++;
            }
            foreach (['am', 'pm'] as $half) {
                $hr = Http::str($_POST['half_remark'] ?? [], $half, 60);
                if (isset($_POST['half_remark'][$half]) && $hr !== Http::str($_POST['half_remark_cur'] ?? [], $half, 60)) {
                    Corrections::setHalfRemark($emp, $date, $half, $hr, Auth::id());
                    $changed++;
                }
            }
            Http::flash($changed ? 'ok' : 'info', $changed ? "Saved $changed change(s) to the processed DTR. The original device logs were not modified." : 'Nothing was changed.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        $back ? Http::redirect($back[0], $back[1]) : Http::redirect('dtr', ['employee_id' => $emp, 'year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2), 'from_day' => Http::int($_POST, 'from_day', 1), 'to_day' => Http::int($_POST, 'to_day', 31)]);
    }

    /** Days that need a look: a missing or doubtful punch. Fix them from the DTR page (or in one click for a swap). */
    public static function dtr_review(): void
    {
        Auth::require('review.view');
        $year = max(2000, min(2100, Http::int($_GET, 'year', (int) date('Y'))));
        $month = max(1, min(12, Http::int($_GET, 'month', (int) date('n'))));
        $dept = Http::str($_GET, 'department', 120);
        $w = 'e.is_active = 1' . ($dept !== '' ? ' AND e.department = ?' : '');
        $emps = Db::all("SELECT e.id FROM employees e WHERE $w" . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.last_name, e.first_name', $dept !== '' ? [$dept] : []);
        $today = date('Y-m-d');
        $items = [];
        foreach ($emps as $e_) {
            $b = DtrBuilder::build((int) $e_['id'], $year, $month, null, null, ['dar' => 'off']);
            foreach ($b['rows'] as $r) {
                if ($r['date'] > $today || $r['status'] !== 'incomplete' || !$r['punches_required']) {
                    continue;
                }
                $items[] = ['employee' => $b['employee'], 'row' => $r];
            }
        }
        $departments = array_column(Db::all("SELECT DISTINCT e.department FROM employees e WHERE e.department IS NOT NULL AND e.department <> ''" . \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.department'), 'department');
        View::render('dtr_review', compact('items', 'year', 'month', 'dept', 'departments'));
    }

    /** Active employees matching the bulk-print filters (department, employment status, name). */
    private static function bulkMatches(array $src): array
    {
        $sql = 'SELECT e.id, e.last_name, e.first_name, e.middle_name, e.suffix, e.employee_device_id, e.department, e.employment_status FROM employees e WHERE e.is_active = 1';
        $args = [];
        $dept = trim((string) ($src['bulk_dept'] ?? ''));
        if ($dept !== '') {
            $sql .= $dept === '__none' ? " AND (e.department IS NULL OR e.department = '')" : ' AND e.department = ?';
            if ($dept !== '__none') {
                $args[] = $dept;
            }
        }
        $st = trim((string) ($src['bulk_status'] ?? ''));
        if ($st !== '' && in_array($st, EmployeeService::STATUSES, true)) {
            $sql .= ' AND e.employment_status = ?';
            $args[] = $st;
        }
        $q = trim((string) ($src['bulk_q'] ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['', ''], $q) . '%';
            $sql .= ' AND (e.last_name LIKE ? OR e.first_name LIKE ? OR e.employee_device_id LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        $sql .= \App\Services\SupervisorService::sql('e.id') . ' ORDER BY e.last_name, e.first_name';
        return Db::all($sql, $args);
    }

    /** Employee ids for a bulk print: every match of the filters, or only the ticked ones (which must still match). */
    private static function bulkIds(array $src): array
    {
        $match = array_map('intval', array_column(self::bulkMatches($src), 'id'));
        if (!empty($src['all_matching'])) {
            return $match;
        }
        $ticked = array_values(array_unique(array_map('intval', (array) ($src['ids'] ?? []))));
        return array_values(array_filter($match, static fn ($id) => in_array($id, $ticked, true)));
    }

    public static function dtr_pdf(): void
    {
        Auth::require('dtr.print');          // printing is for Super Admin, Admin, HR (and Viewer); a supervisor's DTR grant never includes it
        $year = max(2000, min(2100, Http::int($_GET, 'year', (int) date('Y'))));
        $month = max(1, min(12, Http::int($_GET, 'month', (int) date('n'))));
        $dim = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $fromDay = max(1, min($dim, Http::int($_GET, 'from_day', 1)));
        $toDay = max($fromDay, min($dim, Http::int($_GET, 'to_day', $dim)));
        $paper = DtrPdf::pickPaper(isset($_GET['paper']) ? (string) $_GET['paper'] : null);
        $layout = ($_GET['layout'] ?? '') === 'single' ? 'single' : (($_GET['layout'] ?? '') === 'double' ? 'double' : (string) Config::get('dtr.default_layout', 'double'));
        $from = sprintf('%04d-%02d-%02d', $year, $month, $fromDay);
        $to = sprintf('%04d-%02d-%02d', $year, $month, $toDay);

        $ids = [];
        if (isset($_GET['bulk'])) {
            $ids = self::bulkIds($_GET);
            if (!$ids) {
                Http::abort(400, 'No employees match the selection. Tick at least one employee, or choose "all matching the filters".');
            }
        } elseif (($_GET['employee_id'] ?? '') === 'all') {
            $ids = array_map('intval', array_column(Db::all('SELECT id FROM employees WHERE is_active = 1 ORDER BY last_name, first_name'), 'id'));
        } else {
            $ids = [Http::int($_GET, 'employee_id')];
        }
        if (!$ids || $ids === [0]) {
            Http::abort(400, 'Choose an employee first.');
        }
        $builds = [];
        $darOpts = self::darOpts();
        foreach ($ids as $id) {
            $b = DtrBuilder::build($id, $year, $month, $from, $to, $darOpts);
            $builds[] = $b;
            Db::insert('dtr_reports', [
                'employee_id' => $id, 'employee_name' => EmployeeService::displayName($b['employee']), 'period_start' => $from, 'period_end' => $to,
                'kind' => ($from === $to) ? 'daily' : ($fromDay === 1 && $toDay === $dim ? 'monthly' : 'range'), 'paper' => $paper, 'layout' => $layout,
                'snapshot_json' => json_encode($b, JSON_UNESCAPED_UNICODE), 'generated_by' => Auth::id(), 'generated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        Audit::event('dtr.pdf', 'employee', $ids[0], count($ids) . " report(s) $from..$to");
        $pdf = DtrPdf::render($builds, $paper, $layout);
        $fn = 'DTR_' . (count($builds) === 1 ? preg_replace('/[^A-Za-z0-9]+/', '_', $builds[0]['employee']['last_name']) : 'ALL') . sprintf('_%04d-%02d', $year, $month) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $fn . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store');
        echo $pdf;
    }

    // ================================================================== application users
    public static function users(): void
    {
        Auth::require('users.manage');
        $super = Auth::isSuper();
        // Admins never see Super Admin accounts (or their activity); only a Super Admin does.
        $rows = $super ? Db::all('SELECT * FROM users ORDER BY username') : Db::all("SELECT * FROM users WHERE role <> 'super_admin' ORDER BY username");
        $audit = Db::all('SELECT a.*, u.username FROM audit_events a LEFT JOIN users u ON u.id = a.user_id' . ($super ? '' : " WHERE u.role IS NULL OR u.role <> 'super_admin'") . ' ORDER BY a.id DESC LIMIT 50');
        $employeesForAcct = Db::all("SELECT e.id, e.last_name, e.first_name, e.middle_name, e.suffix, e.employee_device_id, (SELECT COUNT(*) FROM users u WHERE u.employee_id = e.id) AS has_account FROM employees e WHERE e.is_active = 1 ORDER BY e.last_name, e.first_name");
        View::render('users', ['employeesForAcct' => $employeesForAcct, 'rows' => $rows, 'audit' => $audit, 'super' => $super, 'roles' => $super ? array_keys(Auth::ROLES) : array_values(array_diff(array_keys(Auth::ROLES), ['super_admin']))]);
    }

    public static function user_save(): void
    {
        Http::postOnly();
        Auth::require('users.manage');
        $id = Http::int($_POST, 'id');
        $username = Http::str($_POST, 'username', 50);
        $role = (string) ($_POST['role'] ?? 'viewer');
        $pw = (string) ($_POST['password'] ?? '');
        $super = Auth::isSuper();
        $target = $id ? Db::one('SELECT * FROM users WHERE id = ?', [$id]) : null;
        if ($id && !$target) {
            Http::abort(404, 'User not found.');
        }
        if ($target && $target['role'] === 'super_admin' && !$super) {
            Http::abort(404, 'User not found.');         // Super Admin accounts do not exist as far as an Admin can tell
        }
        try {
            if (!isset(Auth::ROLES[$role])) {
                throw new \InvalidArgumentException('Unknown role.');
            }
            if ($role === 'super_admin' && !$super) {
                throw new \InvalidArgumentException('Only a Super Admin can assign the Super Admin role.');
            }
            if (!$id) {
                if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
                    throw new \InvalidArgumentException('Username: 3-50 letters, digits, . _ -');
                }
                if (Db::value('SELECT id FROM users WHERE username = ?', [$username])) {
                    throw new \InvalidArgumentException('That username is taken.');
                }
            }
            if (($pw !== '' || !$id) && (strlen($pw) < 10)) {
                throw new \InvalidArgumentException('Password must be at least 10 characters.');
            }
            $full = Http::str($_POST, 'full_name', 120);
            if ($full === '') {
                throw new \InvalidArgumentException('Full name is required.');
            }
            $empLink = null;
            if ($role === 'employee') {
                $empLink = Http::int($_POST, 'employee_id');
                if (!$empLink || !Db::value('SELECT id FROM employees WHERE id = ?', [$empLink])) {
                    throw new \InvalidArgumentException('An Employee account must be linked to an employee: choose one.');
                }
                if (Db::value('SELECT id FROM users WHERE employee_id = ? AND id <> ?', [$empLink, $id])) {
                    throw new \InvalidArgumentException('That employee already has an account.');
                }
            }
            if ($id) {
                if ($id === Auth::id() && $role !== $target['role']) {
                    throw new \InvalidArgumentException('You cannot change your own role.');
                }
                if ($target['role'] === 'super_admin' && $role !== 'super_admin'
                    && (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND is_active = 1 AND id <> ?", [$id]) === 0) {
                    throw new \InvalidArgumentException('There must always be at least one active Super Admin.');
                }
                $d = ['full_name' => $full, 'role' => $role, 'employee_id' => $empLink];
                if ($super) {   // only a Super Admin may grant or revoke web clock access; for everyone else the field is ignored
                    $d['webclock_access'] = ($role !== 'super_admin' && !empty($_POST['webclock_access'])) ? 1 : 0;
                }
                if ($pw !== '') {
                    $d['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
                }
                Db::update('users', $d, 'id = ?', [$id]);
            } else {
                $id = Db::insert('users', ['username' => $username, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => $full, 'role' => $role, 'employee_id' => $empLink, 'webclock_access' => ($super && $role !== 'super_admin' && !empty($_POST['webclock_access'])) ? 1 : 0, 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
            }
            $wcNow = (int) Db::value('SELECT webclock_access FROM users WHERE id = ?', [$id]);
            Audit::event('user.save', 'user', $id, "role=$role webclock=$wcNow");
            Http::flash('ok', 'User saved.');
        } catch (\InvalidArgumentException $e) {
            Http::flash('err', $e->getMessage());
        }
        Http::redirect('users');
    }

    /**
     * One account per employee: creates an Employee account for every active employee that has none. The username is the
     * Employee ID (Device ID), the password a random one shown ONCE on the result page (it is stored only as a hash).
     */
    public static function user_bulk_employees(): void
    {
        Http::postOnly();
        Auth::require('users.manage');
        $made = [];
        $rows = Db::all('SELECT e.id, e.last_name, e.first_name, e.middle_name, e.suffix, e.employee_device_id FROM employees e WHERE e.is_active = 1 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.id) ORDER BY e.last_name, e.first_name');
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        foreach ($rows as $e) {
            $uname = (string) $e['employee_device_id'];
            if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $uname) || Db::value('SELECT id FROM users WHERE username = ?', [$uname])) {
                $uname = 'emp' . $e['id'] . '-' . $uname;
                $uname = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $uname) ?? '', 0, 50);
                if (strlen($uname) < 3 || Db::value('SELECT id FROM users WHERE username = ?', [$uname])) {
                    continue;
                }
            }
            $pw = '';
            for ($i = 0; $i < 12; $i++) {
                $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $uid = Db::insert('users', ['username' => $uname, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => \App\Services\EmployeeService::displayName($e), 'role' => 'employee', 'employee_id' => (int) $e['id'], 'webclock_access' => 0, 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
            Audit::event('user.save', 'user', (int) $uid, 'role=employee (bulk)');
            $made[] = ['name' => \App\Services\EmployeeService::displayName($e), 'username' => $uname, 'password' => $pw];
        }
        header('Cache-Control: no-store');
        View::render('user_bulk_result', ['made' => $made]);
    }

    public static function user_toggle(): void
    {
        Http::postOnly();
        Auth::require('users.manage');
        $id = Http::int($_POST, 'id');
        $target = Db::one('SELECT role FROM users WHERE id = ?', [$id]);
        if (!$target || ($target['role'] === 'super_admin' && !Auth::isSuper())) {
            Http::abort(404, 'User not found.');
        }
        if ($id === Auth::id()) {
            Http::flash('err', 'You cannot deactivate your own account.');
        } else {
            Db::update('users', ['is_active' => Http::int($_POST, 'active') === 1 ? 1 : 0], 'id = ?', [$id]);
            Audit::event('user.toggle', 'user', $id);
            Http::flash('ok', 'User updated.');
        }
        Http::redirect('users');
    }

    public static function password(): void
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Http::verifyCsrf();
            $u = Db::one('SELECT * FROM users WHERE id = ?', [Auth::id()]);
            $new = (string) ($_POST['new'] ?? '');
            if (!$u || !password_verify((string) ($_POST['current'] ?? ''), $u['password_hash'])) {
                Http::flash('err', 'Current password is wrong.');
            } elseif (strlen($new) < 10 || $new !== (string) ($_POST['confirm'] ?? '')) {
                Http::flash('err', 'New password must be at least 10 characters and match the confirmation.');
            } else {
                Db::update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], 'id = ?', [$u['id']]);
                Audit::event('password.change');
                Http::flash('ok', 'Password changed.');
            }
            Http::redirect('password');
        }
        View::render('password', []);
    }

    private static function backParams(): array
    {
        $p = [];
        foreach (['employee_id', 'year', 'month', 'from_day', 'to_day'] as $k) {
            if (isset($_POST[$k]) && ctype_digit((string) $_POST[$k])) {
                $p[$k] = $_POST[$k];
            }
        }
        return $p;
    }
}
