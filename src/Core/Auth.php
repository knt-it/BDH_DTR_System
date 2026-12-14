<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Session authentication + role based access control.
 *
 * Permissions
 *   employees.view / employees.manage   - view / edit / deactivate employees (database only)
 *   employees.create                    - add / enroll NEW employees (form, CSV rows, .mdb, from device users): Super Admin and Admin only
 *   employees.import_users              - bulk import device users from a ZK .dat file: Super Admin and Admin only
 *   devices.view                        - see device list and status
 *   devices.sync                        - download logs / users from devices
 *   devices.manage                      - add/edit device settings, push or delete users ON a device
 *   logs.view                           - search original logs
 *   dtr.view                            - generate / view / print DTR
 *   dtr.correct                         - manually correct processed DTR entries
 *   users.manage                        - application user accounts
 *   settings.manage                     - company name and logo (Super Admin, Admin)
 *   logs.export                         - download punches as a ZKTeco-format .dat file (admin, hr)
 *   logs.import                         - upload exported .dat files (admin only)
 *   shifts.manage                       - create shift schedules, assign them to employees (admin, hr)
 *   webclock.manage                     - issue / reset employee web clock PINs, view web clock events.
 *                                         Super Admin always; any other user ONLY when a Super Admin ticked
 *                                         "Web clock access" on their account (users.webclock_access).
 *
 *   shifts.view / shifts.assign         - see shifts / assign existing shifts to employees (shifts.manage edits the shift definitions)
 *   review.view / review.correct        - Needs Review list / fix punches from it
 *   dtr.print                           - the DTR PDF (never given by a temporary supervisor grant)
 *   departments.manage                  - add / rename / delete departments and assign employees to them (super admin, admin, hr)
 *   supervisors.manage                  - assign employees/departments to supervisors and grant them 24-hour access
 *
 * Roles: super_admin, admin, hr, supervisor, viewer, employee.
 *   employee    - the employee's own account: Dashboard and DTR, showing only their own record and punches.
 *   viewer      - Employees and DTR (view only); no Attendance, Sync History, Devices, printing or accomplishments.
 *   supervisor  - view-only on Employees, Attendance, Needs Review and Shifts, limited to the employees/departments assigned
 *                 to them (SupervisorService); DTR only through a 24-hour grant, never printing.
 *   super_admin - everything, including the web clock, role changes and the web clock grant.
 *   admin       - everything EXCEPT the web clock (unless granted) and super admin accounts.
 *   hr          - employees, shifts, logs, DTR; NO device features of any kind.
 *   viewer      - read-only.
 */
final class Auth
{
    public const ROLES = [
        'super_admin' => ['*'],
        'admin'  => ['employees.view', 'employees.manage', 'employees.create', 'employees.import_users', 'devices.view', 'devices.sync', 'devices.manage', 'logs.view', 'logs.export', 'logs.import', 'dtr.view', 'dtr.correct', 'users.manage', 'settings.manage', 'shifts.manage', 'dar.manage', 'shifts.view', 'shifts.assign', 'review.view', 'dtr.print', 'supervisors.manage', 'departments.manage'],
        'hr'     => ['employees.view', 'employees.manage', 'logs.view', 'dtr.view', 'dtr.correct', 'logs.export', 'shifts.manage', 'dar.manage', 'shifts.view', 'shifts.assign', 'review.view', 'dtr.print', 'supervisors.manage', 'departments.manage'],
        'supervisor' => ['employees.view', 'logs.view', 'shifts.view', 'review.view'],   // view-only, limited to the assigned scope; temporary grants add more
        'viewer' => ['employees.view', 'dtr.view'],                   // read-only: no Attendance, Sync History, Devices, printing or accomplishments
        'employee' => ['dtr.view'],                                  // own DTR and own punches only (Controller scopes every query to Auth::selfEmployeeId())
    ];

    /** The only pages an Employee account can open at all (a second, central lock besides the per-page checks). */
    public const EMPLOYEE_PAGES = ['dashboard', 'dtr', 'password', 'logout', 'login', 'logo'];

    public const ROLE_LABELS = ['super_admin' => 'Super Admin', 'admin' => 'Admin', 'hr' => 'HR', 'supervisor' => 'Supervisor', 'viewer' => 'Viewer', 'employee' => 'Employee'];

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name((string) Config::get('app.session_name', 'dtr_session'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $life = (int) Config::get('security.session_lifetime', 7200);
        if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > $life) {
            self::logout();
            session_start();
        }
        $_SESSION['last_seen'] = time();
        self::refresh();
    }

    /**
     * Re-reads the signed-in user from the database on every request, so a role change, a deactivation or a
     * web clock grant/revoke by a Super Admin takes effect immediately instead of at the next login.
     */
    public static function refresh(): void
    {
        $sid = (int) ($_SESSION['user']['id'] ?? 0);
        if (!$sid) {
            return;
        }
        try {
            $u = Db::one('SELECT id, username, full_name, role, is_active, webclock_access, employee_id FROM users WHERE id = ?', [$sid]);
        } catch (\Throwable) {
            try {   // database not upgraded yet (no webclock_access column): keep working with what we have
                $u = Db::one('SELECT id, username, full_name, role, is_active, 0 AS webclock_access, NULL AS employee_id FROM users WHERE id = ?', [$sid]);
            } catch (\Throwable) {
                return;
            }
        }
        if (!$u || !(int) $u['is_active']) {
            self::logout();
            session_start();
            return;
        }
        $_SESSION['user'] = ['id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'webclock' => (int) $u['webclock_access'], 'employee_id' => (int) ($u['employee_id'] ?? 0)];
    }

    public static function attempt(string $username, string $password): array
    {
        $u = Db::one('SELECT * FROM users WHERE username = ?', [$username]);
        $now = date('Y-m-d H:i:s');
        if (!$u || !(int) $u['is_active']) {
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG'); // constant-ish time
            return ['ok' => false, 'error' => 'Invalid username or password.'];
        }
        if ($u['locked_until'] && $u['locked_until'] > $now) {
            return ['ok' => false, 'error' => 'Account temporarily locked. Try again later.'];
        }
        if (!password_verify($password, $u['password_hash'])) {
            $fails = (int) $u['failed_logins'] + 1;
            $lock = null;
            if ($fails >= (int) Config::get('security.max_failed_logins', 5)) {
                $lock = date('Y-m-d H:i:s', time() + 60 * (int) Config::get('security.lockout_minutes', 15));
                $fails = 0;
            }
            Db::update('users', ['failed_logins' => $fails, 'locked_until' => $lock], 'id = ?', [$u['id']]);
            return ['ok' => false, 'error' => 'Invalid username or password.'];
        }
        Db::update('users', ['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => $now], 'id = ?', [$u['id']]);
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'webclock' => (int) ($u['webclock_access'] ?? 0), 'employee_id' => (int) ($u['employee_id'] ?? 0)];
        return ['ok' => true];
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function user(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function id(): int
    {
        return (int) (self::user()['id'] ?? 0);
    }

    public static function isEmployee(): bool
    {
        return (self::user()['role'] ?? null) === 'employee';
    }

    /** The employee record an Employee account belongs to (0 = not linked, which means it sees nothing). */
    public static function selfEmployeeId(): int
    {
        return self::isEmployee() ? (int) (self::user()['employee_id'] ?? 0) : 0;
    }

    public static function isSuper(): bool
    {
        return (self::user()['role'] ?? null) === 'super_admin';
    }

    /**
     * With $role given: what that ROLE allows (the web clock grant is per user, so it is not part of a role).
     * Without: what the signed-in user may do, including a web clock grant from a Super Admin.
     */
    public static function can(string $permission, ?string $role = null): bool
    {
        $explicit = $role;
        if ($role === null) {
            $user = self::user();
            $role = $user['role'] ?? null;
            if ($permission === 'webclock.manage' && $role !== null && $role !== 'super_admin' && isset(self::ROLES[$role])) {
                return !empty($user['webclock']);
            }
        }
        if ($role === null || !isset(self::ROLES[$role])) {
            return false;
        }
        $perms = self::ROLES[$role];
        if ($explicit === null && $role === 'supervisor') {
            $perms = array_merge($perms, \App\Services\SupervisorService::tempPerms());   // the 24-hour grants, checked against the clock now
        }
        return in_array('*', $perms, true) || in_array($permission, $perms, true);
    }

    /**
     * The web clock pages: ONLY a signed-in Super Admin, or a user a Super Admin ticked "Web clock access" for.
     * Everything else (guests, Admin, HR, Viewer without the grant) is refused, however the page is reached.
     */
    public static function canUseWebClock(): bool
    {
        return self::user() !== null && self::can('webclock.manage');
    }

    /** Aborts with HTTP 403 (or redirect to login) unless the current user holds $permission. */
    public static function require(string $permission): void
    {
        if (!self::user()) {
            Http::redirect('login');
        }
        if (!self::can($permission)) {
            Http::abort(403, 'You do not have permission to do that.');
        }
    }
}
