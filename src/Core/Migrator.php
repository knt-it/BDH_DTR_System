<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Idempotent upgrade steps for databases created by an earlier version.
 * New tables are created by schema.*.sql (CREATE TABLE IF NOT EXISTS); this adds columns to existing tables.
 * Run:  php bin/install.php   (safe to run again at any time)
 */
final class Migrator
{
    /** @return list<string> descriptions of what was changed */
    public static function run(): array
    {
        $done = [];
        // ---- employees: "Employee ID" became "Employee Device ID"; a new optional internal "Employee ID" (employee_code) was added
        if (self::hasColumn('employees', 'employee_no') && !self::hasColumn('employees', 'employee_device_id')) {
            Db::connect()->exec(Db::isSqlite()
                ? 'ALTER TABLE employees RENAME COLUMN employee_no TO employee_device_id'
                : 'ALTER TABLE employees CHANGE employee_no employee_device_id VARCHAR(30) NOT NULL');
            $done[] = 'employees.employee_no renamed to employee_device_id';
        }
        if (!self::hasColumn('employees', 'employee_code')) {
            Db::connect()->exec('ALTER TABLE employees ADD COLUMN employee_code ' . (Db::isSqlite() ? 'TEXT' : 'VARCHAR(30)') . ' NULL');
            $done[] = 'employees.employee_code added';
        }
        try {
            Db::connect()->exec(Db::isSqlite() ? 'CREATE UNIQUE INDEX IF NOT EXISTS uq_employees_code ON employees (employee_code)' : 'CREATE UNIQUE INDEX uq_employees_code ON employees (employee_code)');
        } catch (\Throwable) {
            // MySQL has no IF NOT EXISTS for indexes: "duplicate key name" simply means it is already there
        }
        if (!self::hasColumn('devices', 'is_virtual')) {
            Db::connect()->exec('ALTER TABLE devices ADD COLUMN is_virtual ' . (Db::isSqlite() ? 'INTEGER' : 'TINYINT(1)') . ' NOT NULL DEFAULT 0');
            $done[] = 'devices.is_virtual added';
        }
        foreach (['deleted_at' => 'DATETIME NULL', 'deleted_ip' => 'VARCHAR(45) NULL'] as $col => $type) {
            if (!self::hasColumn('devices', $col)) {
                Db::connect()->exec("ALTER TABLE devices ADD COLUMN $col " . (Db::isSqlite() ? ($col === 'deleted_at' ? 'TEXT NULL' : 'TEXT NULL') : $type));
                $done[] = "devices.$col added";
            }
        }
        // ---- four roles: super_admin, admin, hr, viewer
        if (!self::hasColumn('users', 'webclock_access')) {
            Db::connect()->exec('ALTER TABLE users ADD COLUMN webclock_access ' . (Db::isSqlite() ? 'INTEGER' : 'TINYINT(1)') . ' NOT NULL DEFAULT 0');
            $done[] = 'users.webclock_access added';
        }
        if (!Db::isSqlite()) {
            $type = (string) Db::value("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'");
            if ($type !== '' && !str_contains($type, 'super_admin')) {
                Db::connect()->exec("ALTER TABLE users MODIFY role ENUM('super_admin','admin','hr','viewer') NOT NULL DEFAULT 'viewer'");
                $done[] = "users.role now allows 'super_admin'";
            }
        }
        if ((int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'super_admin'") === 0) {
            $first = Db::value("SELECT MIN(id) FROM users WHERE role = 'admin'");
            if ($first) {   // an upgraded system must not be left without anyone who can use the web clock / manage roles
                Db::run("UPDATE users SET role = 'super_admin' WHERE id = ?", [(int) $first]);
                $done[] = 'the first administrator account (id ' . (int) $first . ') was promoted to Super Admin';
            }
        }
        // ---- device user import: the role and slot read from a ZK user .dat
        foreach (['device_role' => 'SMALLINT', 'device_slot' => 'INT'] as $col => $ty) {
            if (!self::hasColumn('employees', $col)) {
                Db::connect()->exec("ALTER TABLE employees ADD COLUMN $col " . (Db::isSqlite() ? 'INTEGER' : $ty) . ' NULL');
                $done[] = "employees.$col added";
            }
        }
        // ---- employee role: every employee can have an account that sees only their own DTR / punches
        if (!self::hasColumn('users', 'employee_id')) {
            Db::connect()->exec('ALTER TABLE users ADD COLUMN employee_id ' . (Db::isSqlite() ? 'INTEGER' : 'INT UNSIGNED') . ' NULL');
            $done[] = 'users.employee_id added';
        }
        if (!Db::isSqlite()) {
            $type = (string) Db::value("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'");
            if ($type !== '' && !str_contains($type, "'employee'")) {
                Db::connect()->exec("ALTER TABLE users MODIFY role ENUM('super_admin','admin','hr','supervisor','viewer','employee') NOT NULL DEFAULT 'viewer'");
                $done[] = "users.role now allows 'employee'";
            }
        }
        // ---- supervisor role: the MySQL role column is an ENUM that must learn the new value
        if (!Db::isSqlite()) {
            try {
                Db::connect()->exec("ALTER TABLE users MODIFY role ENUM('super_admin','admin','hr','supervisor','viewer','employee') NOT NULL DEFAULT 'viewer'");
            } catch (\Throwable) {
            }
        }
        foreach (['supervisor_grants', 'supervisor_scope', 'departments'] as $tbl) {
            try {
                Db::value("SELECT COUNT(*) FROM $tbl");
            } catch (\Throwable) {
                $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/' . (Db::isSqlite() ? 'schema.sqlite.sql' : 'schema.mysql.sql'));
                if (preg_match('/CREATE TABLE IF NOT EXISTS ' . $tbl . '.*?;/s', $sql, $m)) {
                    Db::connect()->exec($m[0]);
                    $done[] = "$tbl table created";
                }
            }
        }
        // ---- company branding settings
        try {
            Db::value('SELECT COUNT(*) FROM app_settings');
        } catch (\Throwable) {
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/' . (Db::isSqlite() ? 'schema.sqlite.sql' : 'schema.mysql.sql'));
            if (preg_match('/CREATE TABLE IF NOT EXISTS app_settings.*?;/s', $sql, $m)) {
                Db::connect()->exec($m[0]);
                $done[] = 'app_settings table created';
            }
        }
        // ---- half-day remarks
        try {
            Db::value('SELECT COUNT(*) FROM dtr_half_remarks');
        } catch (\Throwable) {
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/' . (Db::isSqlite() ? 'schema.sqlite.sql' : 'schema.mysql.sql'));
            if (preg_match('/CREATE TABLE IF NOT EXISTS dtr_half_remarks.*?;/s', $sql, $m)) {
                Db::connect()->exec($m[0]);
                $done[] = 'dtr_half_remarks table created';
            }
        }
        // ---- Daily Accomplishment Reports: groups + tasks (schema files create them on a fresh install; upgrades get them here)
        $hadGroups = true;
        try {
            Db::value('SELECT COUNT(*) FROM dar_groups');
        } catch (\Throwable) {
            $hadGroups = false;
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/' . (Db::isSqlite() ? 'schema.sqlite.sql' : 'schema.mysql.sql'));
            preg_match_all('/CREATE TABLE IF NOT EXISTS dar_(?:groups|tasks).*?;/s', $sql, $m);
            foreach ($m[0] as $stmt) {
                Db::connect()->exec($stmt);
            }
            if (Db::isSqlite() && preg_match_all('/CREATE INDEX IF NOT EXISTS ix_d[gt]_\w+[^;]*;/', $sql, $mm)) {
                foreach ($mm[0] as $ix) {
                    Db::connect()->exec($ix);
                }
            }
            $done[] = 'dar_groups / dar_tasks tables created';
            $n = \App\Services\DarService::migrateLegacy();
            if ($n) {
                $done[] = "$n earlier accomplishment report(s) converted to groups";
            }
        }
        return $done;
    }

    /** Bump when run() gains a step; the app then upgrades its own database once, on the first request after an update. */
    public const VERSION = 11;

    public static function autoUpgrade(): void
    {
        $flag = dirname(__DIR__, 2) . '/storage/schema.version';
        if ((int) @file_get_contents($flag) >= self::VERSION) {
            return;
        }
        try {
            $done = self::run();
            @file_put_contents($flag, (string) self::VERSION);
            if ($done) {
                error_log('[dtr] database upgraded automatically: ' . implode('; ', $done));
            }
        } catch (\Throwable $e) {
            error_log('[dtr] automatic database upgrade failed (run "php bin/install.php"): ' . $e->getMessage());
        }
    }

    public static function hasColumn(string $table, string $column): bool
    {
        if (Db::isSqlite()) {
            foreach (Db::all("PRAGMA table_info($table)") as $c) {
                if ($c['name'] === $column) {
                    return true;
                }
            }
            return false;
        }
        return (int) Db::value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]) > 0;
    }
}
