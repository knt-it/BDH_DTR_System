-- DTR System - MySQL 5.7+/8.x / MariaDB 10.3+ schema
-- Usage:  mysql -u root -p < database/schema.mysql.sql
--         (or run: php bin/install.php  after configuring config/config.php)

CREATE DATABASE IF NOT EXISTS dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE dtr_system;

-- ---------------------------------------------------------------- users
CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(50)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name     VARCHAR(120) NOT NULL,
  role          ENUM('super_admin','admin','hr','supervisor','viewer','employee') NOT NULL DEFAULT 'viewer',
  employee_id   INT UNSIGNED NULL,
  webclock_access TINYINT(1) NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  failed_logins INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until  DATETIME NULL,
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL,
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- employees
CREATE TABLE IF NOT EXISTS employees (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_device_id VARCHAR(30) NOT NULL,   -- the User ID typed on the ZKTeco terminal (used for sync / device mapping / web clock)
  employee_code     VARCHAR(30)  NULL,       -- the employee's internal ID number (optional, independent of the device)
  last_name         VARCHAR(80)  NOT NULL,
  first_name        VARCHAR(80)  NOT NULL,
  middle_name       VARCHAR(80)  NULL,
  suffix            VARCHAR(10)  NULL,
  position          VARCHAR(120) NULL,
  department        VARCHAR(120) NULL,
  employment_status VARCHAR(30)  NOT NULL DEFAULT 'permanent',
  date_hired        DATE NULL,
  email             VARCHAR(120) NULL,
  notes             TEXT NULL,
  device_role       SMALLINT NULL,
  device_slot       INT NULL,
  is_active         TINYINT(1)   NOT NULL DEFAULT 1,   -- web-app deactivation (does NOT touch devices)
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  UNIQUE KEY uq_employees_device_id (employee_device_id),
  UNIQUE KEY uq_employees_code (employee_code),
  KEY ix_employees_name (last_name, first_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- devices
CREATE TABLE IF NOT EXISTS devices (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name              VARCHAR(80)  NOT NULL,
  model             ENUM('WL20','K30','OTHER') NOT NULL DEFAULT 'OTHER',
  ip_address        VARCHAR(45)  NOT NULL,
  port              INT UNSIGNED NOT NULL DEFAULT 4370,
  protocol          ENUM('tcp','udp') NOT NULL DEFAULT 'tcp',
  comm_key_enc      TEXT NULL,                  -- device Comm Key, encrypted with app key
  timeout_sec       TINYINT UNSIGNED NOT NULL DEFAULT 10,
  serial_number     VARCHAR(60) NULL,
  firmware_version  VARCHAR(80) NULL,
  is_active         TINYINT(1) NOT NULL DEFAULT 1,
  is_virtual        TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = the built-in 'Web Clock' pseudo-device (never contacted over the network)
  deleted_at        DATETIME NULL,                   -- set when an administrator removes the terminal (stored punches are kept)
  deleted_ip        VARCHAR(45) NULL,                -- its original address (ip_address is replaced so the address can be registered again)
  last_status       ENUM('unknown','online','offline','error') NOT NULL DEFAULT 'unknown',
  last_error        TEXT NULL,
  last_connect_at   DATETIME NULL,
  last_sync_at      DATETIME NULL,
  last_record_count INT UNSIGNED NULL,
  created_at        DATETIME NOT NULL,
  UNIQUE KEY uq_devices_endpoint (ip_address, port)
) ENGINE=InnoDB;

-- users that exist ON the device (cache of the last download)
CREATE TABLE IF NOT EXISTS device_users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  device_id     INT UNSIGNED NOT NULL,
  device_uid    INT UNSIGNED NOT NULL,
  device_user_id VARCHAR(24) NOT NULL,
  name          VARCHAR(60) NULL,
  privilege     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  card_no       VARCHAR(20) NULL,
  fetched_at    DATETIME NOT NULL,
  UNIQUE KEY uq_device_users (device_id, device_user_id),
  CONSTRAINT fk_du_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- employee <-> device user mapping
-- Rows are never deleted when a user is removed from a device: device_removed_at is set instead,
-- so historical punches still resolve to the right employee.
CREATE TABLE IF NOT EXISTS employee_device_map (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id       INT UNSIGNED NOT NULL,
  device_id         INT UNSIGNED NOT NULL,
  device_uid        INT UNSIGNED NULL,
  device_user_id    VARCHAR(24) NOT NULL,
  pushed_at         DATETIME NULL,
  device_removed_at DATETIME NULL,
  created_at        DATETIME NOT NULL,
  UNIQUE KEY uq_map_device_user (device_id, device_user_id),
  UNIQUE KEY uq_map_employee_device (employee_id, device_id),
  CONSTRAINT fk_map_emp FOREIGN KEY (employee_id) REFERENCES employees(id),
  CONSTRAINT fk_map_dev FOREIGN KEY (device_id)   REFERENCES devices(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- original attendance logs (append-only)
CREATE TABLE IF NOT EXISTS attendance_logs (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  device_id      INT UNSIGNED NOT NULL,
  device_user_id VARCHAR(24)  NOT NULL,
  device_uid     INT UNSIGNED NULL,
  punch_time     DATETIME     NOT NULL,           -- device local time, exactly as recorded
  punch_state    TINYINT      NULL,               -- device in/out state (0=in,1=out,2=break-out,3=break-in,4=OT-in,5=OT-out)
  verify_mode    TINYINT      NULL,               -- 0=password,1=fingerprint,2=card,15=face ...
  downloaded_at  DATETIME     NOT NULL,
  sync_run_id    INT UNSIGNED NULL,
  -- duplicate prevention: the same person on the same device at the same second is the same punch
  UNIQUE KEY uq_punch (device_id, device_user_id, punch_time),
  KEY ix_logs_time (punch_time),
  KEY ix_logs_user (device_user_id, punch_time),
  CONSTRAINT fk_log_dev FOREIGN KEY (device_id) REFERENCES devices(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- manual corrections (processed layer)
CREATE TABLE IF NOT EXISTS dtr_overrides (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  slot        ENUM('am_in','am_out','pm_in','pm_out') NOT NULL,
  new_value   TIME NULL,                           -- NULL + is_blank=1 => cell deliberately left blank
  is_blank    TINYINT(1) NOT NULL DEFAULT 0,
  reason      VARCHAR(255) NOT NULL,
  created_by  INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  UNIQUE KEY uq_override (employee_id, work_date, slot),
  CONSTRAINT fk_ov_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dtr_day_remarks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  remark      VARCHAR(60) NOT NULL,
  updated_by  INT UNSIGNED NOT NULL,
  updated_at  DATETIME NOT NULL,
  UNIQUE KEY uq_remark (employee_id, work_date),
  CONSTRAINT fk_rm_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB;

-- audit trail of every manual change (who / what / when)
CREATE TABLE IF NOT EXISTS dtr_half_remarks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  half        VARCHAR(2) NOT NULL,
  remark      VARCHAR(60) NOT NULL,
  updated_by  INT UNSIGNED NOT NULL,
  updated_at  DATETIME NOT NULL,
  UNIQUE KEY uq_half_remark (employee_id, work_date, half),
  CONSTRAINT fk_hr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS app_settings (
  skey       VARCHAR(60) NOT NULL PRIMARY KEY,
  svalue     VARCHAR(500) NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS supervisor_grants (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,
  review_edit    TINYINT(1) NOT NULL DEFAULT 0,
  shifts_edit    TINYINT(1) NOT NULL DEFAULT 0,
  dtr_level      TINYINT NOT NULL DEFAULT 0,
  granted_by     INT UNSIGNED NOT NULL,
  granted_at     BIGINT NOT NULL,
  expires_at     BIGINT NOT NULL,
  revoked_at     BIGINT NULL,
  KEY ix_sg_user (user_id, expires_at),
  CONSTRAINT fk_sg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS supervisor_scope (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NULL,
  department  VARCHAR(120) NULL,
  grant_id    INT UNSIGNED NULL,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL,
  KEY ix_ss_user (user_id),
  KEY ix_ss_grant (grant_id),
  CONSTRAINT fk_ss_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dtr_audit (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  work_date   DATE NOT NULL,
  slot        VARCHAR(10) NOT NULL,                -- am_in|am_out|pm_in|pm_out|remark
  action      ENUM('set','blank','revert','remark') NOT NULL,
  old_value   VARCHAR(60) NULL,
  new_value   VARCHAR(60) NULL,
  reason      VARCHAR(255) NULL,
  user_id     INT UNSIGNED NOT NULL,
  ip_address  VARCHAR(45) NULL,
  created_at  DATETIME NOT NULL,
  KEY ix_audit_emp (employee_id, work_date)
) ENGINE=InnoDB;

-- snapshots of generated reports (so a previously issued DTR can be re-issued unchanged)
CREATE TABLE IF NOT EXISTS dtr_reports (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id   INT UNSIGNED NULL,
  employee_name VARCHAR(200) NOT NULL,
  period_start  DATE NOT NULL,
  period_end    DATE NOT NULL,
  kind          ENUM('daily','range','monthly') NOT NULL,
  paper         VARCHAR(10) NOT NULL,
  layout        VARCHAR(10) NOT NULL,
  snapshot_json LONGTEXT NOT NULL,
  generated_by  INT UNSIGNED NOT NULL,
  generated_at  DATETIME NOT NULL,
  KEY ix_reports_emp (employee_id, period_start)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- sync history + errors
CREATE TABLE IF NOT EXISTS sync_runs (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  device_id        INT UNSIGNED NOT NULL,
  trigger_type     ENUM('manual','cron','dtr_request') NOT NULL DEFAULT 'manual',
  triggered_by     INT UNSIGNED NULL,
  started_at       DATETIME NOT NULL,
  finished_at      DATETIME NULL,
  status           ENUM('running','success','failed','skipped') NOT NULL DEFAULT 'running',
  users_found      INT UNSIGNED NULL,
  records_found    INT UNSIGNED NULL,
  records_new      INT UNSIGNED NULL,
  records_duplicate INT UNSIGNED NULL,
  message          VARCHAR(500) NULL,
  KEY ix_sync_dev (device_id, started_at),
  CONSTRAINT fk_sync_dev FOREIGN KEY (device_id) REFERENCES devices(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sync_errors (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sync_run_id INT UNSIGNED NULL,
  device_id   INT UNSIGNED NULL,
  occurred_at DATETIME NOT NULL,
  stage       VARCHAR(40) NOT NULL,                -- connect|auth|read_users|read_logs|store|push_user|delete_user
  message     TEXT NOT NULL,
  KEY ix_err_dev (device_id, occurred_at)
) ENGINE=InnoDB;

-- general audit (logins, employee / device / user administration)
CREATE TABLE IF NOT EXISTS audit_events (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NULL,
  action     VARCHAR(60) NOT NULL,
  entity     VARCHAR(40) NULL,
  entity_id  INT UNSIGNED NULL,
  details    TEXT NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_events_time (created_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- web clock-in (browser punches)
CREATE TABLE IF NOT EXISTS employee_web_clock (
  employee_id     INT UNSIGNED NOT NULL PRIMARY KEY,
  is_enabled      TINYINT(1) NOT NULL DEFAULT 0,
  pin_hash        VARCHAR(255) NULL,
  must_change     TINYINT(1) NOT NULL DEFAULT 0,
  failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME NULL,
  pin_set_at      DATETIME NULL,
  pin_set_by      INT UNSIGNED NULL,
  last_used_at    DATETIME NULL,
  CONSTRAINT fk_wc_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB;

-- every attempt (successful or not) with the network address it came from
CREATE TABLE IF NOT EXISTS web_clock_events (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id       INT UNSIGNED NULL,
  entered_id        VARCHAR(40) NULL,
  action            VARCHAR(12) NOT NULL,            -- in | out | view | pin_change
  outcome           VARCHAR(30) NOT NULL,            -- ok | bad_credentials | locked | ip_blocked | too_soon | limit | ...
  ip_address        VARCHAR(45) NULL,
  user_agent        VARCHAR(255) NULL,
  attendance_log_id BIGINT UNSIGNED NULL,
  created_at        DATETIME NOT NULL,
  KEY ix_wce_time (created_at),
  KEY ix_wce_ip (ip_address, created_at),
  KEY ix_wce_emp (employee_id, created_at)
) ENGINE=InnoDB;


-- ---------------------------------------------------------------- shift schedules
-- type = fixed | flexible | non_punching | ... (see src/Dtr/Shifts); config = settings of that type as JSON
CREATE TABLE IF NOT EXISTS shifts (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)  NOT NULL,
  type          VARCHAR(30)  NOT NULL,
  grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  config        TEXT NULL,
  notes         VARCHAR(255) NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL,
  UNIQUE KEY uq_shift_name (name)
) ENGINE=InnoDB;

-- which shift an employee follows, and for which dates (the latest effective_from that applies wins)
CREATE TABLE IF NOT EXISTS employee_shifts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id    INT UNSIGNED NOT NULL,
  shift_id       INT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to   DATE NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL,
  updated_at     DATETIME NOT NULL,
  KEY ix_es_emp (employee_id, effective_from),
  CONSTRAINT fk_es_emp FOREIGN KEY (employee_id) REFERENCES employees(id),
  CONSTRAINT fk_es_shift FOREIGN KEY (shift_id) REFERENCES shifts(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- daily accomplishment reports (DAR)
-- A GROUP belongs to one employee or one department and covers a period (start_date..end_date). It holds any number of
-- TASKS. A task is either pinned to a date (work_date) or left floating: floating tasks are spread over the days the
-- employee actually reported for work when a DTR is built (a lone floating task can be repeated on every worked day).
CREATE TABLE IF NOT EXISTS dar_groups (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  scope         VARCHAR(10)  NOT NULL,               -- employee | department
  employee_id   INT UNSIGNED NULL,
  department    VARCHAR(120) NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  repeat_single TINYINT(1) NOT NULL DEFAULT 1,       -- a group with exactly one task repeats it on every worked day
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL,
  updated_at    DATETIME NOT NULL,
  KEY ix_dg_emp (employee_id, start_date),
  KEY ix_dg_dept (department, start_date),
  CONSTRAINT fk_dg_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dar_tasks (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  group_id    INT UNSIGNED NOT NULL,
  description VARCHAR(300) NOT NULL,
  work_date   DATE NULL,
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  KEY ix_dt_group (group_id, sort_order),
  CONSTRAINT fk_dt_group FOREIGN KEY (group_id) REFERENCES dar_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS departments (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  description VARCHAR(255) NULL,
  created_at  DATETIME NOT NULL,
  UNIQUE KEY ux_dept_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
