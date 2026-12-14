# DTR System: IT Administrator Guide

**For:** IT personnel who install, run, protect and fix the DTR (Daily Time Record) system.
**What you need to know first:** basic Windows skills (File Explorer, Notepad, Command Prompt). No programming is needed. Every step says **what to do** and **what you should see**.
**Companion documents:** *User Guide* (for staff) and *Step-by-Step Setup Guide* (`SETUP_GUIDE.pdf`, the long install walkthrough with the terminal setup). This guide is the "owner's manual" you keep for the life of the system.

> **How to use this guide.** Read Parts 1 and 2 once. Do Part 3 if you are installing. Keep Parts 6 to 10 close for everyday work. Use Part 11 (troubleshooting) when something breaks.

---

## Contents

1. The big picture: how the system works
2. Parts list and file layout
3. Installation and first configuration
4. The configuration file, line by line
5. The database
6. User accounts and access (roles)
7. System settings inside the application
8. Backup and recovery
9. Maintenance, monitoring and security
10. Common administrator tasks (step-by-step recipes)
11. Troubleshooting and error resolution
12. Upgrading to a new version
13. Quick reference (commands, ports, folders, tables)

---

## 1. The big picture: how the system works

### 1.1 In one sentence
**A web application (PHP) that asks the fingerprint terminals for their punches over the office network, saves them in a MySQL database, turns them into Daily Time Records, and prints them as PDF.**

### 1.2 The picture

```
  +-----------------+      +-----------------+
  |  WL20 terminal  |      |   K30 terminal  |        (fingerprint machines)
  |  192.168.1.201  |      |  192.168.1.202  |
  +--------+--------+      +--------+--------+
           |   port 4370 (ZK protocol, the server ASKS the machine)
           +----------+-----------+
                      |
          +-----------v-------------------------------+
          |              SERVER PC (Windows)           |
          |  XAMPP:                                    |
          |   Apache  (web server, port 8081)          |
          |   PHP 8.1+ (the DTR program)               |
          |   MySQL / MariaDB (database "dtr_system")  |
          |  Task Scheduler: runs bin\sync.php every   |
          |   30 minutes                               |
          +-----------+-------------------+------------+
                      | HTTP port 8081    |
            +---------v------+   +--------v---------+
            | HR / Admin PCs |   | Employee phones  |
            | (browser)      |   | (Web Clock /clock)|
            +----------------+   +------------------+
```

### 1.3 The moving parts, in plain words

| Piece | What it is (simple) | What it does here |
|---|---|---|
| **Terminal** | Fingerprint machine | Records each press. Keeps its own memory. |
| **ZK protocol / port 4370** | The language the machine speaks | The server connects to the terminal, downloads new punches. **The terminal never sends anything by itself.** |
| **Apache** | The web server | Hands web pages to browsers. Only the `public` folder is exposed. |
| **PHP** | The programming language | Runs the DTR program. |
| **MySQL / MariaDB** | The database | Stores employees, punches, corrections, users, settings. |
| **Task Scheduler** | Windows alarm clock | Runs `bin\sync.php` every 30 minutes to download punches. |
| **Web Clock** | A page in the same program | Lets staff punch from a browser with Device ID + PIN. Stored as an ordinary punch from the virtual device *Web Clock*. |

### 1.4 The path of one punch (so you can find where it breaks)
1. Maria presses her finger. The **terminal** stores the punch.
2. At the next sync, the server **connects** to the terminal (TCP 4370), **downloads** the new records.
3. Each record goes into table **`attendance_logs`**. A duplicate (same device + user ID + time) is **ignored**, so syncing twice is safe.
4. The device user ID is matched to an employee through **`employee_device_map`**.
5. When someone opens the DTR, the program takes that day's punches (from **all** devices), applies the employee's **shift** rules, and shows four columns. Nothing is saved for this step: it is worked out fresh every time.
6. HR corrections go in **`dtr_overrides`** with a diary line in **`dtr_audit`**. The original punches are **never changed**.

> **Why this matters:** if a punch is missing on a DTR, ask in this order: *Is it on the terminal? Did the sync download it? Is it linked to the employee? Did a shift rule move it?*

### 1.5 Design rules to remember
- **No Composer or extra packages.** The device client and the PDF writer are included (plain PHP).
- **Everything is checked on the server.** Hiding a button is never the only protection. A direct URL gets **HTTP 403**.
- **Strict browser security policy (CSP).** No inline scripts or styles, no outside fonts or libraries. If you add outside links or scripts they will be blocked.
- **The Web Clock is open on the office LAN** (Device ID + PIN, no staff login) by design.

---

## 2. Parts list and file layout

### 2.1 Requirements

| Item | Minimum |
|---|---|
| Server | Windows 10/11 64-bit (or Ubuntu), 4 GB RAM, 5 GB free disk |
| PHP | 8.1 or newer (XAMPP with PHP 8.x) |
| PHP extensions | `pdo_mysql`, `mbstring`, `intl`, `iconv`, `sodium`, `zlib`, `openssl`, `ctype` |
| Database | MySQL 5.7+ / 8.x or MariaDB 10.3+ |
| Network | Server and terminals on the same LAN; fixed (static or reserved) IP addresses |
| Browsers | Current Chrome or Edge |

### 2.2 Folders (in `C:\xampp\apps\dtr`)

| Folder / file | What is inside | Exposed to the web? |
|---|---|---|
| `public\` | `index.php` (the front door), `assets\` (CSS, JS), `.htaccess` | **Yes. This is the only web-facing folder.** |
| `src\` | The program code (Core, Device, Dtr, Services, Pdf, Web) | No |
| `views\` | Page templates | No |
| `config\config.php` | **Your settings and secrets** | **No. Never expose.** |
| `database\` | `schema.mysql.sql` (table definitions), optional triggers | No |
| `bin\` | Command-line tools: `install.php`, `sync.php`, `create_user.php`, `diagnose.php` | No |
| `storage\` | `imports\` (temporary uploads), `branding\` (logo), `schema.version` | No; must be **writable** by Apache |
| `tests\` | Automatic checks (`php tests\run.php`) | No |
| `docs\` | This guide, user guide, setup guide | No |

> **Golden rule:** Apache's DocumentRoot for this app is `C:/xampp/apps/dtr/public` and nothing else.

### 2.3 Ports (keep this table up to date)

| Application | Port | Folder |
|---|---|---|
| DTR system | `8081` | `C:\xampp\apps\dtr` |
| XAMPP start page / phpMyAdmin | `80` | `C:\xampp\htdocs` |
| MySQL | `3306` | (only needs to be reachable on the server itself) |
| Terminals | `4370` | (on the terminals) |

---

## 3. Installation and first configuration

> The full, illustrated walkthrough is in `SETUP_GUIDE.pdf` (Parts A to L). This is the short, ordered checklist. Do each step and **tick the check** before moving on.

### Step 1. Plan the addresses
Choose three **fixed** addresses in the office range, for example server `192.168.1.50`, WL20 `192.168.1.201`, K30 `192.168.1.202`. Ask the router admin to **reserve** them.
**Check:** `ping 192.168.1.201` answers.

### Step 2. Install XAMPP
1. Run the XAMPP installer to `C:\xampp` (not Program Files).
2. Open **XAMPP Control Panel**. Click **Start** for **Apache** and **MySQL**. Both turn green.
3. Tick **Service** next to each so they start by themselves after a reboot.

**Check:** `http://localhost/` shows the XAMPP page.

### Step 3. Copy the program
1. Extract `dtr.zip`.
2. Create `C:\xampp\apps`.
3. Copy the extracted `dtr` folder there.

**Check:** this file exists: `C:\xampp\apps\dtr\public\index.php`. (If it says `...\dtr\dtr\public...` you went one level too deep.)

### Step 4. Give the app its own port (virtual host)
1. XAMPP Control Panel → Apache **Config → httpd.conf**. Make sure this line has **no `#`**: `Include conf/extra/httpd-vhosts.conf`
2. Apache **Config → httpd-vhosts.conf**. At the **very end** add:
   ```
   # ===== DTR system - port 8081 =====
   Listen 8081
   <VirtualHost *:8081>
       ServerName dtr
       DocumentRoot "C:/xampp/apps/dtr/public"
       <Directory "C:/xampp/apps/dtr/public">
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```
3. In the XAMPP **Shell** test it: `C:\xampp\apache\bin\httpd.exe -t` → must say **Syntax OK**.
4. **Stop** then **Start** Apache.

**Check:** `http://localhost:8081/` shows "Configuration file not found". **That is correct for now.**

### Step 5. Switch on PHP features
1. Apache **Config → PHP (php.ini)**.
2. Remove the `;` in front of: `extension=intl`, `extension=sodium`, `extension=mbstring`, `extension=pdo_mysql`, `extension=openssl`.
3. Set `date.timezone=Asia/Manila` (or your zone).
4. For big imports, raise `upload_max_filesize=64M` and `post_max_size=64M`.
5. Save. Stop/Start Apache.

**Check:** in the XAMPP Shell run `php -m` and look for **intl, sodium, mbstring, pdo_mysql, openssl, zlib, iconv, ctype**. Run `php -v`: it must say 8.1 or higher.

### Step 6. Create the database and its own user
In the XAMPP Shell:
```
mysql -u root
```
Then, **one line at a time** (replace the password; at least 10 letters/numbers, no `'` character):
```sql
CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dtr_user'@'localhost' IDENTIFIED BY 'ChooseAStrongPassword';
GRANT ALL PRIVILEGES ON dtr_system.* TO 'dtr_user'@'localhost';
exit
```
**Check:** `mysql -u dtr_user -p dtr_system` asks for the password and opens a prompt.

**Also do this:** give MySQL's `root` a password: `mysqladmin -u root password "AnotherStrongPassword"`. Write both passwords in your safe place.

### Step 7. Make the settings file
1. Go to `C:\xampp\apps\dtr\config\`.
2. Copy `config.sample.php` and rename the copy **`config.php`**.
3. In the XAMPP Shell make a secret code: `php -r "echo bin2hex(random_bytes(32));"`
4. Open `config.php` in **Notepad** (not Word). Fill in the values (see Part 4): the **secret**, the **database name/user/password**, the **timezone**.
5. Save.

> **Keep the single quotes and commas.** One missing quote breaks the file.

### Step 8. Create the tables and the first administrator
```
cd C:\xampp\apps\dtr
php bin\install.php admin "ChooseAnAdminPassword1"
```
**You should see:** `Tables are ready.` and `Created administrator 'admin'`.

**Check:** `http://localhost:8081/` shows **Sign in**. Log in. You see the Dashboard.
**Then immediately** change the password (initials button → Change password).

### Step 9. Open the firewall for the web page
1. *Windows Defender Firewall with Advanced Security → Inbound Rules → New Rule → Port → TCP → 8081 → Allow → tick **Domain** and **Private** only → name it `DTR web (8081)`*.
2. **Check:** from **another PC** open `http://192.168.1.50:8081/`.

### Step 10. Set up the terminals (summary)
On each terminal: set a **fixed IP**, subnet mask and gateway, keep **port 4370**, set the correct **date and time**, and note the **Comm Key** (0 if none). Full menu steps are in `SETUP_GUIDE.pdf`, Part I.
**Check from the server:**
```
ping 192.168.1.201
powershell -command "Test-NetConnection 192.168.1.201 -Port 4370"
```
`TcpTestSucceeded : True` is what you want.

### Step 11. Register the terminals in the system
1. Sign in → **Devices → + Add device**.
2. Enter the **name**, **IP**, **port** `4370` and **Comm Key**. Save.
3. Click **Test connection**. You should see the serial number, firmware and counts.
4. Click **Sync logs**. Watch **Sync history** for success.

### Step 12. Add employees and link them
Use **Employees → + Add employee**, or bulk import (CSV, `.mdb`, device user `.dat`). Link each person to the terminal (**Link / Enroll**). The **Employee Device ID** should equal the person's user ID on the terminal.

### Step 13. Schedule automatic downloads
1. **Task Scheduler → Create Task…**
2. **General:** name `DTR sync`; **Run whether user is logged on or not**; **Run with highest privileges**.
3. **Triggers → New:** Daily; **Repeat task every 30 minutes**, for **Indefinitely**.
4. **Actions → New:**
   - Program: `C:\xampp\php\php.exe`
   - Arguments: `C:\xampp\apps\dtr\bin\sync.php`
   - Start in: `C:\xampp\apps\dtr`
5. OK; enter the Windows password.

**Check:** right-click the task → **Run**; in the app **Sync history** shows a new row with trigger "cron".

### Step 14. Set up backups (Part 8) and test a restart
Do Part 8 **today**. Then restart the server PC and confirm that `http://192.168.1.50:8081/` works with nobody logged in to Windows.

### Install acceptance checklist
- [ ] Sign-in page opens from another PC
- [ ] Admin password changed
- [ ] Both terminals: **Test connection** OK
- [ ] Both terminals: **Sync logs** OK; second sync says 0 new
- [ ] A test punch appears on the DTR after a sync
- [ ] The PDF prints correctly at 100% on the office printer
- [ ] Task Scheduler job runs
- [ ] A backup file exists **and a restore was tested**
- [ ] Server restart test passed

---

## 4. The configuration file, line by line

File: `C:\xampp\apps\dtr\config\config.php`. After **any** change: save, then reload the browser (no restart needed for most settings; if in doubt, restart Apache).

### 4.1 `app`

| Setting | Meaning | Notes |
|---|---|---|
| `name` | Name shown in the title (overridden by the company name in Settings) | |
| `timezone` | Time zone for the whole program | **Must match the terminals' clocks.** Example `Asia/Manila`. |
| `secret` | 32+ random characters | **Encrypts the terminals' Comm Keys.** If you lose or change it, saved Comm Keys cannot be read; you would re-enter them. Back it up. |
| `session_name` | Name of the login cookie | Leave as is. |
| `debug` | Show detailed errors | **Keep `false` in real use.** |

### 4.2 `db`
`driver` (`mysql`), `host` (`127.0.0.1`), `port` (`3306`), `name` (`dtr_system`), `user` (`dtr_user`), `password`, `charset` (`utf8mb4`). Must match what you created in Step 6.

### 4.3 `devices`

| Setting | Meaning |
|---|---|
| `default_port` | `4370` |
| `default_timeout` | Seconds to wait for a terminal (raise if the network is slow) |
| `allow_public_ip` | `false`: only private LAN addresses accepted. Leave `false` unless you really have a terminal on a public address. |

### 4.4 `dtr` (rules and printing)

| Setting | Meaning |
|---|---|
| `agency_name` | Optional line above the form title |
| `regular_hours`, `saturday_hours`, `in_charge_label` | Text printed on CS Form 48 |
| `compute_undertime` | `true` shows undertime on screen (it is never printed) |
| `am_start`, `am_end`, `pm_start`, `pm_end` | **Default office hours** for people with no shift |
| `grace_minutes` | Default arrival grace (10). Each shift can override. |
| `duplicate_window_minutes` | Repeated press of the same kind within this many minutes is ignored (15) |
| `np_verified_by_label`, `np_approver_name`, `np_approver_title` | Wording on the non-permanent form |
| `time_format`, `pdf_time_format` | How times look |
| `name_format` | `last_first` or `first_last` |
| `mark_weekends` | Print SATURDAY/SUNDAY on empty weekend rows |
| `default_paper` | `letter` or `legal` (A4 is no longer offered) |
| `default_layout` | `double` (2 copies per sheet) or `single` |

### 4.5 `web_clock`

| Setting | Meaning |
|---|---|
| `enabled` | `false` switches the browser clock off completely |
| `allowed_networks` | List of networks (CIDR) allowed. Default: ordinary LAN ranges. Add your Wi-Fi/VPN range here. |
| `min_gap_seconds` | Double-tap guard (60) |
| `max_punches_per_day` | 12 |
| `min_pin_length` | 6 |
| `max_failed`, `lockout_minutes` | 5 wrong PINs lock that ID for 15 minutes |
| `ip_fail_limit`, `ip_window_minutes` | 10 failures from one address block it for 10 minutes |
| `require_login` | Add `'require_login' => true` to force a signed-in Super Admin/granted user to use the clock page (default `false`) |

### 4.6 `security`
`max_failed_logins` (5), `lockout_minutes` (15), `session_lifetime` (7200 seconds = 2 hours).

### 4.7 Example: let the Wi-Fi range 10.20.30.0/24 use the Web Clock
Open `config.php`, find `'allowed_networks'`, and add `'10.20.30.0/24'` inside the brackets, with quotes and a comma. Save. Test from a phone on that Wi-Fi.

---

## 5. The database

### 5.1 What lives where
Database name: `dtr_system`. Tables are created by `schema.mysql.sql` and upgraded automatically.

| Table | Holds | Notes |
|---|---|---|
| `users` | Application accounts, role, password **hash**, lockout fields, Web clock access flag, linked employee | Passwords are never stored in readable form |
| `employees` | People: names, device ID, employee ID, status, position, department, dates | |
| `departments` | The managed department list | Employees keep the department **name** as text; the program keeps both in step |
| `devices` | Registered terminals; Comm Key **encrypted** | Includes the virtual *Web Clock* device |
| `device_users` | Snapshot of users found on terminals | |
| `employee_device_map` | Which device user ID is which employee | The "link" |
| `attendance_logs` | **Every punch, original, never edited** | The most important table |
| `dtr_overrides` | HR corrections that replace a column for a day | |
| `dtr_day_remarks`, `dtr_half_remarks` | Remarks like LEAVE/OB and half-day remarks | |
| `dtr_audit` | Diary of every correction: old/new value, who, when, why | |
| `dtr_reports` | A snapshot of every PDF produced | |
| `shifts`, `employee_shifts` | Shift definitions and assignments | |
| `dar_groups`, `dar_tasks` | Accomplishment report groups and tasks | |
| `supervisor_scope`, `supervisor_grants` | Who a supervisor sees; 24-hour grants | |
| `employee_web_clock`, `web_clock_events` | PIN hashes and lockouts; every Web Clock try | |
| `sync_runs`, `sync_errors` | History of every download and its errors | |
| `audit_events` | General diary: logins, employee, device, user and department changes | |
| `app_settings` | Company name, logo setting | |

### 5.2 Table creation and upgrades
- A new install builds the tables with `php bin\install.php`.
- After copying a new version, the program **upgrades its own database once** on the first page load (it remembers the level in `storage\schema.version`). You can also run `php bin\install.php` yourself. It is **safe to repeat** and never deletes data.
- If you restore an old backup into a new version, delete `storage\schema.version` and reload any page (or run `php bin\install.php`) so the program re-checks the tables.

### 5.3 Looking inside (phpMyAdmin or the command line)
- Browser: `http://localhost/phpmyadmin/`, then database `dtr_system`.
- Command line: `mysql -u dtr_user -p dtr_system`

**Handy read-only questions (SELECT never changes anything):**
```sql
-- How many punches are stored, and the date range?
SELECT COUNT(*), MIN(punch_time), MAX(punch_time) FROM attendance_logs;

-- Last 10 sync runs
SELECT * FROM sync_runs ORDER BY id DESC LIMIT 10;

-- Last 20 diary events
SELECT * FROM audit_events ORDER BY id DESC LIMIT 20;

-- Who is locked out right now?
SELECT username, failed_logins, locked_until FROM users WHERE locked_until > NOW();

-- Employees with no department
SELECT id, last_name, first_name FROM employees WHERE is_active=1 AND (department IS NULL OR department='');
```

### 5.4 Safety rules for the database
1. **Never edit `attendance_logs`** by hand. It is the legal record.
2. Take a backup **before** any manual change (Part 8).
3. The app should use **only** `dtr_user`. Do not give it `root`.
4. Do not expose port 3306 to the network. Keep MySQL bound to the server itself.
5. Optional hardening: `database\optional_immutable_triggers.sql` blocks edits/deletes of original punches at the database level. Apply it only if you understand it, and test it on a copy first.

### 5.5 Routine database care

| Task | How often | How |
|---|---|---|
| Backup | Daily | Part 8 |
| Check size | Monthly | phpMyAdmin → database → size, or check the `.sql` backup size trend |
| Check tables | Quarterly | `mysqlcheck -u dtr_user -p --check dtr_system` |
| Optimise | Yearly (optional) | `mysqlcheck -u dtr_user -p --optimize dtr_system` |
| Check disk space | Monthly | Keep at least 20% free |

---

## 6. User accounts and access

### 6.1 The six roles

| Role | One-line description |
|---|---|
| **Super Admin** | Everything, including the Web Clock, role changes and granting Web clock access |
| **Admin** | Everything except the Web Clock (unless granted), granting that access, and managing Super Admins. Can add employees, manage devices, import. |
| **HR** | Employees (edit, not add), logs, DTR, corrections, printing, shifts, DAR, departments, supervisors. **No device features.** |
| **Supervisor** | View-only on an assigned team (Employees, Attendance, Needs review, Shifts); extra access only through 24-hour grants; never prints |
| **Viewer** | Read-only Employees and DTR; no Attendance, Devices, Sync history, printing or accomplishments |
| **Employee** | Only their own Dashboard and DTR; nothing else (all other pages return 403) |

All checks run on the server for every page and every form. Roles are re-read from the database on every request, so a role change applies immediately.

### 6.2 Add a user
1. **Users** (menu) → fill in **Username**, **Full name**, **Password** (10+ characters), **Role**.
2. For the **Employee** role, pick the **Employee** the account belongs to.
3. Click the add button.

**Check:** sign in as that user in a private browser window and confirm the menu matches the role.

### 6.3 Create accounts for all employees at once
1. **Users → Employee accounts → Create accounts for all employees without one.**
2. The username is the person's **Employee Device ID** (the number used on the terminal). If that number is shorter than 3 characters or already taken as a username, the system makes one like `emp12-5` instead. A **random password** is shown **once** next to each name.
3. **Print or copy it now.** It cannot be shown again.
4. Hand each password privately. Tell people to change it at first sign-in.

### 6.4 Reset a password
1. **Users**, find the person's row.
2. Type a new password (10+ characters) in the **new password** box.
3. Click **Save**.
4. Give it to the person and ask them to change it.

### 6.5 Unlock an account
Accounts unlock themselves after 15 minutes (a password reset does **not** clear the lock). To unlock **now**, run this in MySQL (phpMyAdmin → SQL tab, or the command line):
```sql
UPDATE users SET failed_logins=0, locked_until=NULL WHERE username='the.username';
```

### 6.6 Deactivate (instead of delete)
Click **Deactivate** on the user's row. They can no longer sign in; history stays. **Activate** brings them back. You cannot deactivate yourself, and the **last active Super Admin cannot be demoted**.

### 6.7 Web clock access
Only a **Super Admin** can tick **Web clock access** for another user (Users page). It lets that user manage Web Clock PINs, see the Web Clock log and see the *Source device* column. An Admin cannot see or change that tick.

### 6.8 Emergency: create an administrator from the command line
If nobody can sign in:
```
cd C:\xampp\apps\dtr
php bin\create_user.php recovery.admin "AVeryLongPassword12" super_admin "Recovery Admin"
```
Sign in, fix the real accounts, then **deactivate** the recovery account.

### 6.9 Access hygiene checklist (do quarterly)
- [ ] Remove or deactivate people who left
- [ ] Nobody has a higher role than they need
- [ ] Only trusted people have **Web clock access**
- [ ] Supervisors' assignments match the current org chart
- [ ] No shared accounts (one account per person)

---

## 7. System settings inside the application

### 7.1 Company name and logo
1. **Settings** (Super Admin / Admin).
2. Type the **Company name**. Choose a **logo** (PNG, JPG, JPEG or SVG, up to 2 MB). Save.
3. The logo appears faded on the sign-in page and small in the sidebar. SVGs with scripts or outside links are refused.
4. Files are stored in `storage\branding\`. **That folder must be writable by Apache.**

### 7.2 Devices
- **Add device** (name, IP, port, Comm Key, timeout).
- **Test connection**: shows serial, firmware, user count, record count.
- **Sync logs / Sync all devices**: download now.
- **Users** (per device): list of users on the terminal; create employees from them; delete users with no employee (the terminal is read live first; linked users and device administrators are never deleted).
- **Remove** a terminal (admin): type the device name to confirm. The terminal is not contacted. Its punches stay.

### 7.3 Departments
**Organization → Departments** (Super Admin/Admin/HR): add, rename, delete, assign employees.
- Renaming cascades to employees, DAR groups and supervisor scopes.
- Deleting leaves employees with no department and is **refused** while DAR groups use the name.

### 7.4 Shifts
**Shifts**: seven types (Fixed, Flexible, Flexible overnight, Overnight, Non-punching, Non-punching overnight, Device punch records). Assign with an **Effective from** date. The latest start date wins when assignments overlap; no assignment means the default office hours in `config.php`.

### 7.5 Web clock
**Web clock** menu: generate temporary PINs, view the log (last 100 tries with address and browser). To switch the browser clock off completely: set `'enabled' => false` in `config.php`.

### 7.6 Import / export tools
- **Attendance → Import .dat file** (Admin): review page first, then import. Duplicates are never created.
- **Employees → Import from ZKTime (.mdb)**, **Bulk import device users (.dat)** (Admin and Super Admin), **Bulk import (CSV)**.
- Large files may need `upload_max_filesize` and `post_max_size` raised in `php.ini`.

---

## 8. Backup and recovery

### 8.1 What to back up

| What | Why | How often |
|---|---|---|
| **The database** `dtr_system` | All punches, employees, corrections, users | **Daily** |
| **`config\config.php`** | Settings + the `secret` that decrypts Comm Keys | After every change |
| **`storage\branding\`** | The logo | After changes |
| The program folder | Optional (you can always re-copy from `dtr.zip`) | After upgrades |

**The 3-2-1 idea (easy version):** keep **3** copies, on **2** different kinds of storage, with **1** copy in a different place (another building or a cloud drive you trust). A **VM snapshot is not a backup**: it lives on the same disk and rolls back punches collected since it was taken.

### 8.2 Make one backup by hand
```
C:\xampp\mysql\bin\mysqldump.exe -u dtr_user -p --single-transaction dtr_system > D:\Backups\dtr_backup.sql
```
Type the password. A file appears.
**Check:** the file is not empty (more than a few KB) and ends with `-- Dump completed`.

### 8.3 Automatic daily backup (recommended)

**A. Make a private login file** so the password is not typed in the script.
Create `C:\xampp\apps\dtr_backup\my.cnf` with Notepad:
```
[client]
user=dtr_user
password=ChooseAStrongPassword
```
Right-click the file → **Properties → Security** and let only the backup account/Administrators read it.

**B. Make the script** `C:\xampp\apps\dtr_backup\backup.bat`:
```bat
@echo off
set STAMP=%date:~-4%%date:~4,2%%date:~7,2%_%time:~0,2%%time:~3,2%
set STAMP=%STAMP: =0%
set DEST=D:\Backups\DTR
if not exist "%DEST%" mkdir "%DEST%"
"C:\xampp\mysql\bin\mysqldump.exe" --defaults-extra-file="C:\xampp\apps\dtr_backup\my.cnf" --single-transaction dtr_system > "%DEST%\dtr_%STAMP%.sql"
copy "C:\xampp\apps\dtr\config\config.php" "%DEST%\config_%STAMP%.php" >nul
REM delete backups older than 30 days
forfiles /p "%DEST%" /m dtr_*.sql /d -30 /c "cmd /c del @path" 2>nul
forfiles /p "%DEST%" /m config_*.php /d -30 /c "cmd /c del @path" 2>nul
```
(The date format depends on your Windows region. Run it once and look at the file names. Adjust the `%date:~...%` numbers if they look wrong.)

**C. Schedule it:** Task Scheduler → Create Task → name `DTR backup`, **Run whether user is logged on or not**, daily at 11:30 PM, action = `C:\xampp\apps\dtr_backup\backup.bat`.

**D. Copy off the machine:** a second task (or a sync tool) copies `D:\Backups\DTR` to another PC, NAS or cloud drive each night.

**Check:** run the task by hand; a new `dtr_...sql` and `config_...php` appear in `D:\Backups\DTR`.

### 8.4 Restore (emergency)
> **Practice this once on a spare PC before you need it.** A backup you never restored is only a hope.

**Case 1: The database is damaged but the server is fine**
1. Tell users to stop using the system.
2. **Take a backup of whatever is there now** (even if damaged), just in case.
3. XAMPP Shell:
   ```
   mysql -u root -p -e "DROP DATABASE dtr_system; CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u dtr_user -p dtr_system < D:\Backups\DTR\dtr_YYYYMMDD_HHMM.sql
   ```
   (The first command needs the MySQL root password. The user `dtr_user` already exists and keeps its rights.)
4. Delete `C:\xampp\apps\dtr\storage\schema.version`, then run `php bin\install.php` (it adds anything new, safely).
5. Open the site, sign in, check the Dashboard and a recent DTR.
6. Press **Sync all devices**. Punches made since the backup come back from the terminals (the terminals still hold their recent records, and duplicates are skipped).

**Case 2: The whole server is lost**
1. Build a new server by following Part 3 **Steps 1 to 6** (same port, same database name and user).
2. Copy the program folder from `dtr.zip` into `C:\xampp\apps\dtr`.
3. Put back your saved **`config.php`** (the **same secret** so Comm Keys still decrypt). Update the database password inside it if it changed.
4. Restore the database (Case 1, step 3 second line).
5. Restore `storage\branding\` if you saved it. Otherwise re-upload the logo in Settings.
6. Re-do the firewall rule (Step 9) and the scheduled tasks (Part 3 Step 13 and Part 8.3).
7. Sync all devices.

**Case 3: Only one wrong change was made (for example, an employee set inactive by mistake)**
Fix it in the application. Do **not** restore the whole database for a small mistake.

### 8.5 What the terminals do for you
The terminals keep recent punches in their own memory. If you lose a day or two of database changes, a **sync** will bring the punches back. Do **not** clear the terminal's log unless you are sure the data is safely stored in the system.

---

## 9. Maintenance, monitoring and security

### 9.1 Daily (2 minutes)
- [ ] Open **Dashboard**: are all devices **online**? Is "Punches today" above zero on a working day?
- [ ] Open **Sync history**: no red errors.

### 9.2 Weekly (10 minutes)
- [ ] **Devices → Recent device errors** is empty or explained.
- [ ] A backup file from last night exists and is **not empty**.
- [ ] Windows updates are not waiting to reboot the server in the middle of the day.

### 9.3 Monthly (30 minutes)
- [ ] Disk space (keep 20% free) on `C:` and the backup drive.
- [ ] Check the **terminal clocks** against a trusted clock. Fix any drift.
- [ ] Look at **Needs review** before HR prints.
- [ ] Check the Apache error log size (see 9.5).
- [ ] Look at **Recent activity** on **Users** and **audit_events** for anything odd.

### 9.4 Every 3 months
- [ ] **Restore test** from a backup on a spare PC.
- [ ] Access hygiene checklist (Part 6.9).
- [ ] Update XAMPP/PHP to a supported 8.x release (back up first).
- [ ] Change the database passwords if staff changed.

### 9.5 Where the logs are

| Log | Location | Use |
|---|---|---|
| Application errors | `C:\xampp\apache\logs\error.log`. Lines starting with **`[dtr]`** show the real problem when a page says "Something went wrong" | First place to look |
| Web server access | `C:\xampp\apache\logs\access.log` | Who opened what |
| Sync history | In the app: **Sync history**, and **Devices → Recent device errors** | Terminal problems |
| Web Clock log | In the app: **Web clock → Recent activity** | Every try, with address and browser |
| Audit diary | In the app: **Users → Recent activity**; table `audit_events`; table `dtr_audit` for corrections | Who changed what |
| MySQL log | `C:\xampp\mysql\data\mysql_error.log` | Database server trouble |

**Read the last lines:** in Notepad open the log, press **Ctrl+End**. Or in PowerShell:
`Get-Content C:\xampp\apache\logs\error.log -Tail 50`

> Large logs: when `error.log` passes about 100 MB, stop Apache, rename the file to `error_old.log`, start Apache (a new one is made).

### 9.6 Security checklist
**Network**
- [ ] The system is on the **office network only**. **Never** forward port 8081 or 4370 from the internet.
- [ ] Firewall rule for 8081 is limited to **Domain and Private** profiles.
- [ ] MySQL (3306) is **not** reachable from other PCs.
- [ ] Terminals are on private IP addresses and have a **Comm Key** if possible.

**Server**
- [ ] Only `public\` is the DocumentRoot. `config\`, `src\`, `storage\` can **not** be opened in the browser (test: in a browser try `http://server:8081/config/config.php` and `http://server:8081/src/` - both must give an error such as *Not Found*, never your settings).
- [ ] `config\config.php` is readable only by Administrators and the Apache account.
- [ ] `debug` is `false`.
- [ ] MySQL `root` has a password. `dtr_user` has rights only on `dtr_system`.
- [ ] Windows and XAMPP updates are applied.
- [ ] The server PC is physically safe and locked.

**Application**
- [ ] The first admin password was changed.
- [ ] People have the **lowest role** that works.
- [ ] Employee accounts are used for staff (not Viewer or Admin).
- [ ] Web Clock PINs: temporary ones were replaced; locked IDs investigated.
- [ ] Backups are tested.

**What the program does for you:** passwords are hashed; the login locks after repeated failures; session cookies are `HttpOnly` and `SameSite`; every form has a CSRF token; all database queries use prepared statements; output is escaped; a strict Content-Security-Policy blocks injected scripts; Comm Keys are encrypted; devices must have private addresses; and important actions are written to the audit diary.

**What it can not do (be honest with management):**
- Plain `http://` on a LAN sends passwords and PINs **unencrypted**. For higher assurance, enable **HTTPS** on Apache with a certificate (a self-signed or internal CA certificate is fine for a LAN).
- A Web Clock PIN proves **who typed it**, not **where they are**. Anyone on the office network who knows a PIN can punch for that person. Limit `allowed_networks` to the wired/office subnet if that matters.
- The terminal protocol has **no command to add records** to a terminal. Web Clock punches live only in this system. To move them to other ZK software, use **Attendance → Export .dat**.

### 9.7 Time is everything
Wrong clocks cause wrong DTRs. Keep **three clocks** in agreement: the **server's Windows clock**, the **terminals' clocks**, and `app.timezone` in `config.php`. Turn on Windows time sync (*Settings → Time & language → Date & time → Sync now*) and compare the terminals to it each month.

---

## 10. Common administrator tasks (step-by-step)

### 10.1 Add a new terminal
1. Give the terminal a **fixed IP**, set its **date/time**, keep port 4370.
2. From the server: `ping <ip>` and `Test-NetConnection <ip> -Port 4370`.
3. **Devices → + Add device**: name, IP, port, Comm Key. Save.
4. **Test connection**, then **Sync logs**.
5. Link employees: **Devices → Users** → tick people → **Create employees from device users** (review the name split: it guesses "last word = surname"). Or link existing employees on their pages.

### 10.2 Replace a broken terminal (same IP)
1. If possible, **Sync logs** from the old one first. Then note its user IDs.
2. Give the new terminal the **same IP** and settings.
3. Enrol the fingerprints again on the new terminal using the **same user IDs** (the Device ID). Or use **Employees → Link / Enroll** to push names.
4. **Test connection** in the app. The links keep working because they are by user ID.

### 10.3 Remove an old terminal
**Devices → Remove**, type the device name. All punches already downloaded stay and still show on DTRs.

### 10.4 Add many employees
- From a spreadsheet: **Employees → Bulk import (CSV)** (download the template, fill, upload, **review**, confirm).
- From a terminal's user file: **Employees → Bulk import device users (.dat)** (preview, **Confirm** or **Cancel**; only name, device user ID, role and slot are read).
- From ZKTime: **Employees → Import from ZKTime (.mdb)**.

### 10.5 Link or enrol many employees on a terminal
**Employees** → tick people (or **Select all shown**) → **Link / Enroll selected on a device** → choose the device → tick *also create/update users on the device* if needed → confirm. Skipped people and errors are listed with reasons.

### 10.6 Fix an employee whose punches show "(not linked)"
1. **Attendance**: note the **Device user ID**.
2. Open that employee → device section → **Link** that user ID to the right device.
3. Reload the DTR.

### 10.7 Reload old months
The DTR reads from the database, so any month that was ever downloaded is available. For a month not yet downloaded press **Sync devices now**. Only what the terminal still holds can be fetched. For older files use **Import .dat** (Admin) or the **.mdb** import.

### 10.8 Issue Web Clock PINs
1. **Web clock** (menu).
2. Tick the employees → **Generate temporary PINs for ticked employees**.
3. Print the list (shown **once**).
4. Give each PIN privately. Staff must change it on first use.
5. To unlock or reset one person: open the employee → **Web clock-in** section.

### 10.9 Give a supervisor 24-hour access
**Supervisors** → **Manage** on the supervisor → tick what they need → save the grant. It ends by itself after 24 hours; **End it now** stops it early.

### 10.10 Change the company name or logo
**Settings** → change → **Save**. If the logo does not save, make `storage\branding` writable (Part 11, "Cannot save logo").

### 10.11 Change the default office hours or grace period
1. Open `config\config.php`.
2. Edit `am_start`, `am_end`, `pm_start`, `pm_end`, or `grace_minutes` under `'dtr'`.
3. Save and reload. For a specific group, create a **shift** instead (better).

### 10.12 Move the system to a new server
1. On the old server: take a **database backup** and copy `config.php` and `storage\branding\`.
2. On the new server: Part 3 Steps 1 to 6.
3. Restore (Part 8.4, Case 2).
4. Give the new server the **old server's IP** (or update the IP on every PC and bookmark).
5. Re-create the scheduled tasks and the firewall rule.
6. Sync and test a DTR.

### 10.13 Handle a staff member who left
**Employees**: open → set **inactive**. **Users**: **Deactivate** their account. Their punches and past DTRs stay. If they are on a terminal, an Admin can later remove them from the device (**Devices → Users**); the system syncs first so no punches are lost.

### 10.14 Print for many people
**DTR → Bulk print**: filter by Department/Office, Employment status and name, or tick people, choose paper and layout. Only active employees are included.

### 10.15 Run the built-in diagnostics
```
cd C:\xampp\apps\dtr
php bin\diagnose.php 192.168.1.201
```
It prints exactly what the terminal answers. (Add the port and Comm Key if different: `php bin\diagnose.php 192.168.1.201 4370 <commkey>`.) Send the output to support if the terminal still does not respond.

### 10.16 Run the self-tests (after an upgrade)
```
cd C:\xampp\apps\dtr
php tests\run.php
```
You should end with **ALL ... CHECKS PASSED**. (Some PDF checks need the `pdftotext` tool; without it those few checks may be skipped.)

---

## 11. Troubleshooting and error resolution

### 11.1 How to think about a problem
1. **What exactly did the user see?** Get the **exact message** and the **time**.
2. **Who is affected?** One person, one terminal, or everybody?
3. **What changed recently?** Update, reboot, new PC, IP change, power cut.
4. **Look at the logs** (Part 9.5). Search for `[dtr]` in the Apache error log.
5. **Change one thing at a time** and test.

### 11.2 Web server and page problems

| Symptom | Likely cause | Fix |
|---|---|---|
| Apache will not turn green | Port in use, or a typo in `httpd-vhosts.conf` | `C:\xampp\apache\bin\httpd.exe -t` shows the bad line. Close Skype/IIS/VMware that use ports; click **Netstat** in XAMPP. |
| `localhost:8081` fails but `localhost` works | vhost block missing, `Include` line commented, Apache not restarted | Part 3 Step 4 |
| Works on the server, not on other PCs | Firewall rule for the wrong port, or `:8081` missing in the address | Part 3 Step 9 |
| "Configuration file not found" | `config.php` missing | Part 3 Step 7 |
| "Something went wrong. The error was logged." | Any server-side error | Read the last `[dtr]` line in `error.log` |
| Blank page or "Class Normalizer not found" | `intl` is off | Enable `extension=intl`; restart Apache |
| "could not find driver" | `pdo_mysql` is off | Enable it; restart Apache |
| `sodium_` function error when saving a Comm Key | `sodium` is off | Enable `extension=sodium` (or use a newer XAMPP) |
| `PHP Warning: Module "openssl" is already loaded` | `extension=openssl` twice in php.ini | Harmless; put `;` before one |
| "Security token missing or expired" | Page open too long, or cookies blocked | Reload the page; check browser cookies |
| "Upload larger than the server allows" | PHP limits | Raise `upload_max_filesize` and `post_max_size`; restart Apache |
| After a PC restart nothing works | Services not set to start | XAMPP Control Panel: tick **Service** for Apache and MySQL |
| `Unknown column ...` or "table ... doesn't exist" | New files copied but not upgraded | Run `php bin\install.php`, delete `storage\schema.version` first if needed |
| Pretty layout missing / plain page | Old browser cache | **Ctrl + F5** |
| Cannot save logo | `storage\branding` not writable | Give the Apache service account **Modify** permission on `C:\xampp\apps\dtr\storage` |

### 11.3 Database problems

| Symptom | Likely cause | Fix |
|---|---|---|
| "Access denied for user 'dtr_user'" | Wrong password in `config.php` | Make `db.password` match Step 6 (no spaces or extra quotes). To reset: `ALTER USER 'dtr_user'@'localhost' IDENTIFIED BY 'NewPassword';` then update `config.php` |
| "Can't connect to MySQL server" | MySQL stopped | Start MySQL in XAMPP; check `mysql_error.log` |
| MySQL will not start after a power cut | Damaged table files | Check `mysql_error.log`. Restore from backup (Part 8.4). XAMPP also keeps a `mysql\backup` folder to help recover. Call a specialist before deleting any file in `mysql\data`. |
| "Too many connections" | Many tasks at once | Restart MySQL; check that only one sync is running |
| Disk full | Backups or logs | Delete old backups/logs; move backups elsewhere |

### 11.4 Terminal and sync problems

| Message / symptom | Meaning | Fix |
|---|---|---|
| *Cannot reach ip:4370* | Wrong IP, terminal off, cable, different subnet/VLAN, firewall | `ping`; `Test-NetConnection <ip> -Port 4370`; check cable and terminal IP; same subnet as the server |
| *rejected the Comm Key* | Key does not match | Terminal **Menu → Comm → Security** shows the key; edit the device in the app (`0` if none) |
| *did not answer (timeout)* | Busy network/terminal, or another program connected (ZKTime/BioTime) | Close the other program; restart the terminal; raise `devices.default_timeout`; run `php bin\diagnose.php <ip>` |
| *Not a ZKTeco TCP frame* | The port belongs to something else | Use the terminal's real port |
| *Only LAN addresses are accepted* | The IP is public | Use a private address (192.168.x.x, 10.x.x.x, 172.16-31.x.x) or set `allow_public_ip` (not recommended) |
| Sync says **0 new** but there should be more | Everything was already downloaded, or the terminal's clock is off | Compare record counts on the **Test connection** screen with the terminal's own count |
| Scheduled sync never runs | Task Scheduler setup wrong | Re-check: program `php.exe`, argument `...\bin\sync.php`, Start in `C:\xampp\apps\dtr`, **Run whether user is logged on or not**; look at the task's **History** tab |
| Terminals show offline on the Dashboard | Last sync failed | **Test connection** on each; fix the cause; the dot turns green after a success |
| Punches show "(not linked)" | User ID not linked to an employee | Part 10.6 |
| DTR times off by hours | Terminal clock or `app.timezone` wrong | Fix the terminal clock and/or `app.timezone`; **new** punches will be right |

### 11.5 Web Clock problems

| Symptom | Cause | Fix |
|---|---|---|
| "Only available from the office network" | Phone is on mobile data or a Wi-Fi outside `allowed_networks` | Connect to office Wi-Fi, or add the range in `config.php` |
| "ID or PIN is not correct" | Typo, no PIN, locked, or feature off for that person | **Web clock** page: check status, **Unlock**, or generate a new temporary PIN |
| Many failures from one address | Someone guessing PINs | The address is blocked for 10 minutes. Check **Recent activity** for the address/browser |
| `/clock` short link does not work | `.htaccess` not allowed | In the vhost block make sure `AllowOverride All`; otherwise use `/index.php?p=clock` |
| Web Clock completely off | `web_clock.enabled` is `false` | Set to `true` |

### 11.6 Access and account problems

| Symptom | Cause | Fix |
|---|---|---|
| User says "Invalid username or password" | Typo, caps lock, or locked after 5 tries | Wait 15 minutes, or reset the password (6.4), or clear the lock (6.5) |
| A menu item is missing | Role does not include it | Check the role (Part 6.1) |
| 403 / "Forbidden" | The role is not allowed | Expected; confirm the role is right |
| Supervisor sees nobody | No assignment | **Supervisors → Manage**, assign people/departments |
| Employee account opens other pages | **Should not happen** (403). If it does, report it immediately | Confirm the role is *Employee* and note the URL |
| Nobody can sign in | Everything locked or accounts inactive | Use `php bin\create_user.php` (Part 6.8) |

### 11.7 DTR and printing problems

| Symptom | Cause | Fix |
|---|---|---|
| A day shows **Incomplete** | A required punch is missing | **Needs review → Fill in** with a reason |
| Two punches in one column | They are more than 15 minutes apart (both kept) | Expected; correct manually if wrong |
| Overnight shift shows times on the "wrong" day | Filed under the day the shift **started** (+1 marks the next morning) | Expected |
| PDF layout is wrong | Print scaling | Use Letter or Legal, 100%, no headers/footers |
| "Accomplishment entries" check fails | Accomplishment groups do not cover the dates | Check **DAR** groups, period and assignee |
| Department delete refused | DAR groups still use it | Move or delete the DAR groups first |

### 11.8 When you must ask for help
Gather this **before** you write:
1. The exact error text and the time.
2. The last 20 lines of `error.log` (`[dtr]` lines).
3. The output of `php bin\diagnose.php <terminal ip>` for terminal problems.
4. A screenshot of **Sync history** and **Devices → Recent device errors**.
5. What changed before it broke.
Do **not** send passwords or `config.php`.

---

## 12. Upgrading to a new version

1. **Back up the database first** (Part 8.2) and copy `config\config.php`.
2. Tell users there will be a short pause (a minute or two).
3. Copy the **new** `dtr` folder contents over `C:\xampp\apps\dtr`.
   **Do not overwrite your existing `config\config.php`.**
4. Open the XAMPP Shell:
   ```
   cd C:\xampp\apps\dtr
   php bin\install.php
   ```
   You should see `Tables are ready.` and possibly lines starting `Upgraded:`; then `Users already exist; no administrator created.` Nothing is deleted. Safe to repeat.
5. Optional: compare your `config.php` with the new `config.sample.php`. Copy any new blocks you want to change (new settings have safe defaults).
6. Hard-refresh browsers (**Ctrl + F5**) so the new styles load.
7. Run the self-tests (10.16) and open the Dashboard, one DTR and one PDF.
8. If something is wrong, **restore** the backup and the old files (Part 8.4).

> The program also upgrades its own tables once, on the first page after an update. Running `bin\install.php` yourself makes it visible and immediate.

---

## 13. Quick reference

### 13.1 Commands (XAMPP Shell, folder `C:\xampp\apps\dtr`)

| Task | Command |
|---|---|
| Check PHP version | `php -v` |
| List PHP extensions | `php -m` |
| Test Apache config | `C:\xampp\apache\bin\httpd.exe -t` |
| Create / upgrade tables | `php bin\install.php` |
| First administrator | `php bin\install.php admin "Password"` |
| Emergency user | `php bin\create_user.php <user> "<password 10+>" <super_admin\|admin\|hr\|viewer> "<Full name>"` |
| Download punches now | `php bin\sync.php` |
| Test a terminal | `php bin\diagnose.php <ip> [port] [commkey]` |
| Self-tests | `php tests\run.php` |
| Make a secret code | `php -r "echo bin2hex(random_bytes(32));"` |
| Backup | `mysqldump.exe -u dtr_user -p --single-transaction dtr_system > file.sql` |
| Restore | `mysql -u dtr_user -p dtr_system < file.sql` |
| Check a terminal port | `powershell -command "Test-NetConnection <ip> -Port 4370"` |
| See the last log lines | `Get-Content C:\xampp\apache\logs\error.log -Tail 50` |

### 13.2 Important paths

| What | Path |
|---|---|
| Program | `C:\xampp\apps\dtr` |
| Web root | `C:\xampp\apps\dtr\public` |
| Settings | `C:\xampp\apps\dtr\config\config.php` |
| Logo and uploads | `C:\xampp\apps\dtr\storage` |
| Apache config | `C:\xampp\apache\conf\extra\httpd-vhosts.conf` |
| PHP config | `C:\xampp\php\php.ini` |
| Apache error log | `C:\xampp\apache\logs\error.log` |
| MySQL error log | `C:\xampp\mysql\data\mysql_error.log` |
| Backups | `D:\Backups\DTR` (your choice) |

### 13.3 Pages and who may open them (short)

| Page | Super Admin | Admin | HR | Supervisor | Viewer | Employee |
|---|---|---|---|---|---|---|
| Dashboard | ✔ | ✔ | ✔ | ✔ | ✔ | own |
| Employees | ✔ | ✔ | edit (no add) | view team | view | - |
| Departments | ✔ | ✔ | ✔ | - | - | - |
| Attendance | ✔ | ✔ | ✔ | view team | - | - |
| DTR | ✔ | ✔ | ✔ | by grant | view | own |
| Needs review | ✔ | ✔ | ✔ | view (edit by grant) | - | - |
| Shifts | ✔ | ✔ | ✔ | view | - | - |
| DAR | ✔ | ✔ | ✔ | - | - | - |
| Supervisors | ✔ | ✔ | ✔ | - | - | - |
| Devices, Sync history | ✔ | ✔ | - | - | - | - |
| Web clock admin | ✔ | if granted | if granted | - | - | - |
| Users | ✔ | ✔ | - | - | - | - |
| Settings | ✔ | ✔ | - | - | - | - |

### 13.4 Plain-words glossary for IT

| Word | Meaning |
|---|---|
| **Apache** | Web server program |
| **vhost** | A rule that says "on this port, show this folder" |
| **CIDR** | A short way to write a range of network addresses, like `192.168.1.0/24` |
| **Comm Key** | The terminal's communication password |
| **CSRF token** | A hidden code in each form proving the request came from the real page |
| **CSP** | A browser rule that blocks scripts the program did not intend |
| **Hash** | A one-way scramble of a password; it cannot be turned back |
| **Dump / mysqldump** | A text copy of the entire database |
| **Snapshot** | A saved state of a virtual machine (not a backup) |
| **Sync** | Downloading new punches from the terminals |

*End of the IT Administrator Guide.*
