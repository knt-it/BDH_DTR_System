-- SQLite mirror of schema.mysql.sql. Used ONLY by the automated test-suite (tests/run.php),
-- because a MySQL server is not required to verify the application logic.

CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL,
  full_name TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'viewer', employee_id INTEGER NULL, webclock_access INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1,
  failed_logins INTEGER NOT NULL DEFAULT 0, locked_until TEXT NULL, last_login_at TEXT NULL, created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS employees (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_device_id TEXT NOT NULL UNIQUE, employee_code TEXT NULL, last_name TEXT NOT NULL,
  first_name TEXT NOT NULL, middle_name TEXT NULL, suffix TEXT NULL, position TEXT NULL, department TEXT NULL,
  employment_status TEXT NOT NULL DEFAULT 'permanent', date_hired TEXT NULL, email TEXT NULL, notes TEXT NULL, device_role INTEGER NULL, device_slot INTEGER NULL,
  is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);

CREATE UNIQUE INDEX IF NOT EXISTS uq_employees_code ON employees (employee_code);

CREATE TABLE IF NOT EXISTS devices (
  id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, model TEXT NOT NULL DEFAULT 'OTHER',
  ip_address TEXT NOT NULL, port INTEGER NOT NULL DEFAULT 4370, protocol TEXT NOT NULL DEFAULT 'tcp',
  comm_key_enc TEXT NULL, timeout_sec INTEGER NOT NULL DEFAULT 10, serial_number TEXT NULL, firmware_version TEXT NULL,
  is_active INTEGER NOT NULL DEFAULT 1, is_virtual INTEGER NOT NULL DEFAULT 0, deleted_at TEXT NULL, deleted_ip TEXT NULL, last_status TEXT NOT NULL DEFAULT 'unknown', last_error TEXT NULL,
  last_connect_at TEXT NULL, last_sync_at TEXT NULL, last_record_count INTEGER NULL, created_at TEXT NOT NULL,
  UNIQUE (ip_address, port));

CREATE TABLE IF NOT EXISTS device_users (
  id INTEGER PRIMARY KEY AUTOINCREMENT, device_id INTEGER NOT NULL, device_uid INTEGER NOT NULL,
  device_user_id TEXT NOT NULL, name TEXT NULL, privilege INTEGER NOT NULL DEFAULT 0, card_no TEXT NULL,
  fetched_at TEXT NOT NULL, UNIQUE (device_id, device_user_id));

CREATE TABLE IF NOT EXISTS employee_device_map (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, device_id INTEGER NOT NULL,
  device_uid INTEGER NULL, device_user_id TEXT NOT NULL, pushed_at TEXT NULL, device_removed_at TEXT NULL,
  created_at TEXT NOT NULL, UNIQUE (device_id, device_user_id), UNIQUE (employee_id, device_id));

CREATE TABLE IF NOT EXISTS attendance_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, device_id INTEGER NOT NULL, device_user_id TEXT NOT NULL,
  device_uid INTEGER NULL, punch_time TEXT NOT NULL, punch_state INTEGER NULL, verify_mode INTEGER NULL,
  downloaded_at TEXT NOT NULL, sync_run_id INTEGER NULL, UNIQUE (device_id, device_user_id, punch_time));
CREATE INDEX IF NOT EXISTS ix_logs_time ON attendance_logs (punch_time);

CREATE TABLE IF NOT EXISTS dtr_overrides (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, work_date TEXT NOT NULL, slot TEXT NOT NULL,
  new_value TEXT NULL, is_blank INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL, created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (employee_id, work_date, slot));

CREATE TABLE IF NOT EXISTS dtr_day_remarks (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, work_date TEXT NOT NULL, remark TEXT NOT NULL,
  updated_by INTEGER NOT NULL, updated_at TEXT NOT NULL, UNIQUE (employee_id, work_date));

CREATE TABLE IF NOT EXISTS dtr_half_remarks (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, work_date TEXT NOT NULL, half TEXT NOT NULL, remark TEXT NOT NULL,
  updated_by INTEGER NOT NULL, updated_at TEXT NOT NULL, UNIQUE (employee_id, work_date, half));

CREATE TABLE IF NOT EXISTS app_settings (skey TEXT PRIMARY KEY, svalue TEXT NOT NULL, updated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS supervisor_grants (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, review_edit INTEGER NOT NULL DEFAULT 0, shifts_edit INTEGER NOT NULL DEFAULT 0,
  dtr_level INTEGER NOT NULL DEFAULT 0, granted_by INTEGER NOT NULL, granted_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked_at INTEGER NULL);
CREATE TABLE IF NOT EXISTS supervisor_scope (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, employee_id INTEGER NULL, department TEXT NULL, grant_id INTEGER NULL,
  created_by INTEGER NULL, created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS dtr_audit (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, work_date TEXT NOT NULL, slot TEXT NOT NULL,
  action TEXT NOT NULL, old_value TEXT NULL, new_value TEXT NULL, reason TEXT NULL, user_id INTEGER NOT NULL,
  ip_address TEXT NULL, created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS dtr_reports (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NULL, employee_name TEXT NOT NULL,
  period_start TEXT NOT NULL, period_end TEXT NOT NULL, kind TEXT NOT NULL, paper TEXT NOT NULL, layout TEXT NOT NULL,
  snapshot_json TEXT NOT NULL, generated_by INTEGER NOT NULL, generated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS sync_runs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, device_id INTEGER NOT NULL, trigger_type TEXT NOT NULL DEFAULT 'manual',
  triggered_by INTEGER NULL, started_at TEXT NOT NULL, finished_at TEXT NULL, status TEXT NOT NULL DEFAULT 'running',
  users_found INTEGER NULL, records_found INTEGER NULL, records_new INTEGER NULL, records_duplicate INTEGER NULL,
  message TEXT NULL);

CREATE TABLE IF NOT EXISTS sync_errors (
  id INTEGER PRIMARY KEY AUTOINCREMENT, sync_run_id INTEGER NULL, device_id INTEGER NULL, occurred_at TEXT NOT NULL,
  stage TEXT NOT NULL, message TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS audit_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL, action TEXT NOT NULL, entity TEXT NULL,
  entity_id INTEGER NULL, details TEXT NULL, ip_address TEXT NULL, created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS employee_web_clock (
  employee_id INTEGER PRIMARY KEY, is_enabled INTEGER NOT NULL DEFAULT 0, pin_hash TEXT NULL, must_change INTEGER NOT NULL DEFAULT 0,
  failed_attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT NULL, pin_set_at TEXT NULL, pin_set_by INTEGER NULL, last_used_at TEXT NULL);

CREATE TABLE IF NOT EXISTS web_clock_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NULL, entered_id TEXT NULL, action TEXT NOT NULL, outcome TEXT NOT NULL,
  ip_address TEXT NULL, user_agent TEXT NULL, attendance_log_id INTEGER NULL, created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS shifts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, type TEXT NOT NULL, grace_minutes INTEGER NOT NULL DEFAULT 10,
  config TEXT NULL, notes TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS employee_shifts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, employee_id INTEGER NOT NULL, shift_id INTEGER NOT NULL, effective_from TEXT NOT NULL,
  effective_to TEXT NULL, created_by INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
CREATE INDEX IF NOT EXISTS ix_es_emp ON employee_shifts (employee_id, effective_from);

CREATE TABLE IF NOT EXISTS dar_groups (
  id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, scope TEXT NOT NULL, employee_id INTEGER NULL REFERENCES employees(id) ON DELETE CASCADE, department TEXT NULL,
  start_date TEXT NOT NULL, end_date TEXT NOT NULL, repeat_single INTEGER NOT NULL DEFAULT 1,
  created_by INTEGER NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
CREATE INDEX IF NOT EXISTS ix_dg_emp ON dar_groups (employee_id, start_date);
CREATE INDEX IF NOT EXISTS ix_dg_dept ON dar_groups (department, start_date);
CREATE TABLE IF NOT EXISTS dar_tasks (
  id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL REFERENCES dar_groups(id) ON DELETE CASCADE, description TEXT NOT NULL,
  work_date TEXT NULL, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL);
CREATE INDEX IF NOT EXISTS ix_dt_group ON dar_tasks (group_id, sort_order);

CREATE TABLE IF NOT EXISTS departments (
  id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, description TEXT NULL, created_at TEXT NOT NULL);
