# DTR Management System (PHP + MySQL + ZKTeco WL20 / K30)

Web application that downloads attendance punches from ZKTeco **WL20** and **K30** terminals over the LAN, stores them permanently in MySQL, sorts each day's punches into the four DTR columns, lets HR correct them (with an audit trail) and prints **Civil Service Form No. 48 (Daily Time Record)** as PDF.

* PHP 8.1+ (developed on 8.3), MySQL 5.7+/8.x or MariaDB 10.3+
* **No Composer packages are required.** Device protocol client and PDF writer are included (pure PHP).
* Extensions: `pdo_mysql`, `mbstring`, `intl`, `iconv`, `sodium`, `zlib` (the `sockets` extension is *not* needed).

> **Read this first - what has and has not been verified.** The device client implements the public ZKTeco "ZK" protocol (TCP/UDP port 4370) used by the WL20/K30 family, with auto-detection of the different record layouts found across firmware versions. It was tested here against a **protocol simulator** (`tests/fake_zk_server.php`), not against physical WL20/K30 units, and the MySQL schema was syntax-checked but not run on a MySQL server (the automated tests use SQLite). Before go-live, run **Devices -> Test connection** and one **Sync** against each real terminal; see *Acceptance checklist* below.

> **New to this? Follow `docs/SETUP_GUIDE.pdf` (or `docs/SETUP_GUIDE.md`)** - a beginner-friendly, step-by-step Windows/XAMPP installation guide with checks after every step. The section below is the short technical version.

---------------------------------------------------------------------

## 1. Install

```bash
# 1. put the project outside the web root, point the web server's document root at /public
# 2. create the database and a dedicated user
mysql -u root -p -e "CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
                     CREATE USER 'dtr_user'@'localhost' IDENTIFIED BY 'a-strong-password';
                     GRANT ALL ON dtr_system.* TO 'dtr_user'@'localhost';"
# 3. configure
cp config/config.sample.php config/config.php      # edit db.*, app.secret, app.timezone
php -r "echo bin2hex(random_bytes(32)),PHP_EOL;"   # paste into app.secret
# 4. create tables + first administrator (password is printed once if you do not supply one)
php bin/install.php admin 'YourStrongPassword'
```

Alternative to step 4: `mysql -u root -p < database/schema.mysql.sql`, then `php bin/create_user.php admin 'password' super_admin 'Administrator'`.

Optional hardening - make the raw log table append-only at database level (needs the TRIGGER privilege):
`mysql -u root -p dtr_system < database/optional_immutable_triggers.sql`

### Web server

* **Apache**: one virtual host per application on its own port, e.g. `Listen 8081` + `<VirtualHost *:8081> DocumentRoot "/path/to/apps/dtr/public"` with `AllowOverride All` and `Require all granted` (the Windows/XAMPP layout, `C:\xampp\apps\dtr` on port 8081, is in `docs/SETUP_GUIDE.md`). Enable HTTPS where possible.
* **nginx**: `root /path/to/dtr/public; location / { try_files $uri /index.php?$query_string; } location ~ \.php$ { fastcgi_pass ...; }`
* **Quick local try-out**: `php -S 127.0.0.1:8080 -t public` then open <http://127.0.0.1:8080/>.
* Set PHP `max_execution_time` >= 120 s: a first download of a full terminal can take a while. Sync also raises its own limit.
* The web server host must be able to reach the terminals (same LAN/subnet or routed, TCP 4370 open). Windows/XAMPP works the same way.

## 2. Configure the terminals (WL20 and K30)

On each device: **Menu -> Comm.**

| Setting | Value |
|---|---|
| IP address | Static address on your LAN, e.g. `192.168.1.201` (WL20) / `192.168.1.202` (K30). Reserve it in the router so it never changes. |
| Port (TCP) | `4370` (default) |
| Comm Key | `0` = none. If you set one, enter the same number in the app (stored encrypted). |
| Date / time | Must be correct and in the same timezone as `app.timezone`. Punch times are stored **exactly as the device recorded them**. |

Then in the app (admin): **Devices -> Add device**, enter model, IP, port, protocol (TCP unless the model only answers on UDP), Comm Key -> **Test connection**. The result shows serial number, firmware, number of users and records on the device. Errors are explained in plain language (unreachable / wrong Comm Key / wrong port / incomplete transfer) and written to the error log.

### Device-specific notes

* **Fingerprints cannot be enrolled remotely.** The web app can create/update/remove the *user* (ID + name) on the terminal; the employee then enrols a finger on the terminal itself (Menu -> User Mgt -> select user -> Enroll FP). The app says so after pushing a new user.
* Device user ID is numeric, 1-9 digits. Names are sent in plain ASCII (accents removed) because the terminal font cannot show them; older firmware truncates names to 8 characters, newer to 24.
* Very old firmware that reports 8-byte attendance records carries only the internal slot number, not the user ID; the app then uses the slot number as "device user ID". Link employees accordingly (the Device users page shows both).
* Terminals have limited log capacity (often 100k-200k punches) and may overwrite oldest records when full. **Sync regularly** - the app keeps everything it has already downloaded forever, but can only fetch what is still on the device.

## 3. Daily use

1. **Employees -> Add employee**, then on the employee page **Link / enrol on a device** (tick *create on device* for a new person, untick to attach an ID that already exists on the terminal). *Or*: sync, open **Devices -> Users**, tick people and **Create employees from device users** (names come from the terminal; split guess is "last word = surname", so review them).
2. **Devices -> Sync logs** (or *Sync all*). A scheduled sync is available: `php bin/sync.php` from cron / Task Scheduler (e.g. `*/30 * * * * php /var/www/dtr/bin/sync.php`).
3. **DTR**: choose employee, month, year (and optionally a day range or a single day). Review the table; **Review / correct** shows the original punches and lets you change any of the four columns, blank one, set a remark (LEAVE, OB...) - a reason is mandatory. **PDF / Print** opens the form; *Download* saves it; *All employees* produces one page per active employee.
4. **Attendance logs**: search the untouched original records by employee, device, date range, month, year, device user ID.

### Browser clock-in / clock-out (any phone, tablet or PC on the LAN)
Employees open **`http://<server-ip>:<port>/clock`** (e.g. `http://192.168.1.50:8081/clock`; Apache's `.htaccess` provides the short address, otherwise use `http://<server-ip>:<port>/index.php?p=clock`), type their **Employee Device ID** (the User ID they use on the terminal) and personal **PIN**, and tap **TIME IN** or **TIME OUT**. The confirmation shows the recorded time and the day's punches; the screen returns to the start after 20 s so the next person sees an empty form. "Show my punches today" and "Change my PIN" are on the same page.
* **Set-up (Super Admin, or a user a Super Admin has granted Web clock access):** *Web clock* menu -> tick employees -> **Generate temporary PINs** (printable list, shown once), or open an employee -> *Web clock-in* -> generate / set / disable / unlock. Temporary PINs must be replaced by the employee on first use. PINs are stored only as hashes.
* **How it is stored:** an ordinary punch against the built-in virtual device **"Web Clock"** (verify mode "Web PIN"), so it is merged with terminal punches by the normal rules (chronological, 4 columns + extras) and needs no sync. The button pressed is stored as the In/Out state for reference only. **The time is always the server's clock**, never the browser's.
* **Safeguards:** LAN-only (`web_clock.allowed_networks` CIDR list, default private ranges); PIN policy (6-12 digits, no repeats/sequences); 5 wrong PINs lock that ID for 15 minutes; 10 failures from one address block it for 10 minutes; generic error messages (no ID enumeration); minimum 60 s between punches; daily cap of 12; every attempt (success or failure, with address and browser) is listed on the *Web clock* page; switch the whole feature off with `web_clock.enabled => false`. Pages are public (no staff login) but protected by CSRF tokens and the rules above.
* **Getting web punches into ZKTeco tools:** ZKTeco terminals can read and clear their attendance log but the protocol has **no command to add attendance records**, so web punches cannot be written into a terminal's own memory (doing it blindly could corrupt the device). Instead use **Logs -> Export .dat file** (Super Admin, Admin and HR): it writes terminal and/or Web Clock punches in the standard `attlog.dat` layout, with each person's ID as used on the terminal you choose, ready for ZKTime/BioTime-style import or for another installation of this system. Employees without an ID on that terminal are reported as skipped.
* **Know the limits:** a PIN proves *who* typed it, not *where they are*: anyone on the office network who knows a colleague's PIN can punch for them, and phones on the office Wi-Fi can punch from the car park. Plain `http://` on a LAN also sends the PIN unencrypted. Browsers only allow location/camera capture on HTTPS, so no location check is built in. If these matter, enable HTTPS on Apache, restrict `allowed_networks` to the wired/office subnet, and treat web punches as a policy question (HR can see the address and browser of every web punch).
* **Upgrading an existing installation:** copy the new files over the old ones (keep `config/config.php`), add the `web_clock` block from `config.sample.php` if you want to change the defaults, then run **`php bin/install.php`** once - it adds the new table/column safely and never touches existing data.

### Importing a ZKTime database (`.mdb`)
The same screen (**Attendance logs -> Import**, Super Admin and Admin) also accepts the Access database written by ZKTeco's PC software (**ZKTime / ZKAccess**, usually `att2000.mdb`, Access 97 to 2019 formats). Punches come from its `CHECKINOUT` table and are matched to people through `USERINFO` by **badge number** (`I`/`O` become check-in/check-out), then go through the same review, duplicate protection and commit as a `.dat` file; imports are listed as `[.mdb import]`. Encrypted / password-protected databases are refused with a clear message. The reader is plain PHP (no ODBC, no Access driver, no extra extension), tested against about 540,000 rows of real Access files from 50 databases.

**Employees from the same database:** **Employees -> Import from .mdb** (Super Admin, Admin and HR). Everyone in `USERINFO` is listed for review (badge number = Employee Device ID, must be numeric; name split as `LAST, First` or by last word; position from `TITLE`; department from `DEPARTMENTS`; hire date when present). You choose the employment status for the new employees. Existing Employee Device IDs are never changed. Admins can also tick a terminal to link the new employees to it with the same number, which lets imported punches find them (HR cannot, because that is a device feature). Large databases may need `upload_max_filesize` and `post_max_size` raised in php.ini.

**Employee ID vs Employee Device ID.** Every employee has an **Employee Device ID** (required, digits only, up to 9, unique): the User ID typed when enrolling the person on the ZKTeco terminal. It is the default ID used for device links, sync, the Web clock sign-in and the `.mdb` badge number. The separate **Employee ID** (optional, unique when given, letters/digits and `. _ / -`) is the organisation's own number and may be left blank by Super Admin, Admin and HR. The Employees list shows both and searches both. Upgrading: the database column `employee_no` is renamed to `employee_device_id` and `employee_code` is added automatically on the first page load (or run `php bin/install.php`); existing data is kept, and old non-numeric device IDs keep working until you change them.

**Bulk import / export (Employees page; Super Admin, Admin, HR).** *Bulk import (CSV)* offers a downloadable template (`Employee Device ID, Employee ID, Last Name, First Name, Middle Name, Suffix, Position, Department, Employment Status, Date Hired, Email, Notes, Active`; required: Employee Device ID, Last Name, First Name), accepts many rows per file (up to 20,000; UTF-8 or Excel CSV; comma, semicolon or tab), and shows a review of every row (new / existing / problems with the reason) before anything is saved. Duplicate IDs inside the file or already in use are rejected row by row. Tick *Update existing* to change employees matched by Employee Device ID (blank cells keep current values). Imported employees are not linked to a terminal automatically. *Bulk export (CSV)* downloads all employees (active and inactive) in the same layout, so the file can be edited and imported back.

#**Employees list actions (Super Admin and Admin - HR has no device features).** Each row has, at the far right, **Push name to device** (shown when the employee is linked; choose which linked terminal to update - only the name changes) and **Link / Enroll on a device** (choose the device and the device user ID, pre-filled from the Employee Device ID; tick *also create / update this user on the device* to enroll). You return to the list afterwards. **Export selected (CSV)**: tick employees (or *Select all shown*) and export only those, in the same layout as the full export (Super Admin, Admin, HR).

**Bulk device actions on the Employees list (Super Admin and Admin).** Tick employees (or *Select all shown*) and click **Link / Enroll selected on a device** or **Push names of selected to a device**. A confirmation page lists the selection and lets you pick the device. One connection to the terminal is used for the whole batch (up to 500 people). *Link / Enroll* uses the device user ID the person already has there, otherwise the Employee Device ID (must be 1-9 digits); tick *also create / update these users on the device* to enroll. *Push names* only touches employees already linked to that device. Existing terminal users keep their access level, password and card (verified, and undone if the terminal did not keep them). Skipped people (inactive, non-numeric ID, ID owned by someone else, not linked) and failures are listed with the reason and never stop the others.

**Deleting device users that have no employee (Devices -> Users, Super Admin and Admin).** On a device's *Users* page, users with no linked employee have a checkbox and a **Delete** button, plus **Delete selected from device** for bulk (with *Select all not linked*). The terminal is read live first, so a stale list cannot delete the wrong person. Linked users and device administrators are never deleted from here; deleting removes the user's fingerprints, card and password from the terminal, while attendance already stored in the web app is kept. Each deletion is audit-logged.

**CSV import - optional device linking (Super Admin, Admin).** Step 2 of *Bulk import (CSV)* has an optional **device** selector and an optional **Device User ID** column in the file. When a device is chosen each employee is linked to it using their Device User ID, or the Employee Device ID if that cell is blank (an employee already linked on that device keeps their link). Problems (non-numeric, duplicate, or an ID already owned by someone else on that device) never block the import - the employee is still created and the problem is listed. Tick *also create / update each person's name on that device* to push names (up to 100 per import). Without a device the column is ignored. HR can import but cannot link devices.

**Days worked.** A day with attendance in both halves counts **1**; attendance in only the morning columns or only the afternoon columns counts **0.5** (a "half day" badge shows on the DTR screen). The total is added exactly (e.g. 22.5) on screen and in the non-permanent DTR's "Total: ... days" line. A manual correction that clears one half turns a full day into a half day.

## Supervisor role
Roles are now Super Admin, Admin, HR, **Supervisor** and Viewer. Create the account on **Users** (role *Supervisor*), then on **Supervisors** (Super Admin, Admin, HR) assign the employees and/or whole departments it supervises. A supervisor with no assignment sees nobody.
* **By default (view-only, assigned employees only):** Employees (no add/edit/delete, no import/export), Attendance (no `.dat` export or import), Needs Review and Shifts (no changes). Employees and departments that are not assigned do not appear anywhere in the account, and opening them by URL gives "not found". The **Verified by** column on Attendance is now shown to Super Admin only, for everyone.
* **No DTR page by default**, and **never DTR printing**: printing (`DTR PDF`) is limited to Super Admin, Admin and HR (and the existing Viewer role).
* **Temporary access, 24 hours.** On the supervisor's page, Super Admin, Admin or HR can grant, each separately: *Needs Review* (fill in missing punches), *Shifts* (assign existing shifts to employees; shift definitions stay with Admin/HR) and *DTR* (view only, or view + correct punches). The grant ends by itself exactly 24 hours later (checked on every request, nothing to schedule), can be ended early, and replacing it restarts the 24 hours. It never includes printing, exports, employee changes or device features. Employees stay limited to the supervisor's assignment; a grant may optionally add extra employees/departments, only for those 24 hours.
* Every check is made on the server for each page and each form post, so direct URLs and hand-made requests get the same answer as the menu. All grants and assignments are audited.

## Web clock access (/clock) and company branding
**Employees need no application login.** `/clock` is open to anyone on the office network: the employee types their Device ID and PIN only. Safeguards: LAN-only rule, PIN lockouts, address throttling, and the `web_clock.enabled` switch. Setting PINs, the clock log and the *Web clock* menu remain for Super Admin / users with *Web clock access*.

* **Web clock access.** Applies to *administering* the clock (the Web clock menu, PIN generation, clock log): Super Admin, or a user a Super Admin ticked **Web clock access** for (Users page). The employee clock pages themselves (`clock`, `clock_submit`, `clock_done`, `clock_pin`) are open on the office network with Device ID + PIN.
* **Web Clock in Devices.** The built-in "Web Clock" device row is shown on the Dashboard and Devices pages to Super Admin only.
* **Settings > Company branding** (Super Admin and Admin): company name and one logo (PNG, JPG, JPEG or SVG, up to 2 MB; replace or remove any time). The logo is a large faded background on the login page and a small mark with the company name in the header (long names wrap or are shortened with "..." so the header never overflows on phones). SVGs with scripts, event handlers or outside links are refused. The file is kept in `storage/branding/` (make `storage` writable by the web server).

## Wrong terminal mode / forgotten punches
The terminal's In/Out setting is **ignored**: times are placed in the A.M./P.M. columns by the employee's shift, so scanning in the wrong mode normally changes nothing. For the rest, nobody has to scan again:
* **Needs review** (Super Admin, Admin, HR): lists days with a missing or doubtful punch for a month/department, with a link to correct each.
* On the DTR page, open a day (Correct): type the missing time, clear a wrong one, or use the **Swap** buttons (A.M. In/Out, P.M. In/Out, A.M. Out/P.M. In, both Arrivals, both Departures) when two columns are the wrong way round. A reason is required; every change is audited and the original device logs are never modified. *Revert* restores the automatic value.

## Half-day remarks
On **DTR > Review / correct**, a day worked in only one half (morning or afternoon) shows a remark box for the half that has **no punch logs** ("Remark for P.M. (second half)", for example *Official business*, *Sick leave*). The remark prints in that half of the DTR, in place of the empty arrival/departure cells, on screen and on both the CS Form 48 and the non-permanent DTR. It is not allowed on a half that has punches, or on a day with no attendance at all (use the ordinary day remark there). Up to 60 characters; clearing the text removes it. If a punch is later added to that half the remark is hidden (and comes back if the punch is removed). Every change is audited. The day still counts 0.5.

## Daily Accomplishment Reports (DAR)
**DAR** menu (Super Admin, Admin and HR only; Viewers get no menu item and a 403 on direct URLs). A DAR is a list of **tasks**; tasks live in **groups**.
* **Unlimited tasks.** Write one task per line (up to 300 characters each) in **+ New group**; paste as many as you need.
* **Groups.** A group is assigned to one or several employees (one group per person) or to a whole department, and covers a period. Open a group to **add more tasks** (no new group is created), edit or delete single tasks, change the period/assignee, or delete the group. Tick groups on the list to reassign or delete them in bulk.
* **Fixed dates (optional).** Start a line with `YYYY-MM-DD | text` to pin that task to a day. The employee must have attendance on that day, and it must be inside the group's period.
* **On the DTR** (non-permanent employees only): **every day the employee actually worked gets exactly one accomplishment**, never none and never two, so the number of entries always equals the number of working days in the DTR. The DTR page has the assignment mode:
  * **Sequential** - tasks in their listed order: task 1 on the first working day, task 2 on the next, and back to task 1 after the last task, repeating as often as needed (20 working days with 5 tasks = 1,2,3,4,5 four times).
  * **Random** - one randomly chosen task per working day; tasks are reused freely. The draw is the same on every print; change *Shuffle #* to draw again.
  * **Do not print.**
  The same mode is used on screen and in the PDF. Tasks are always reused, so a group never "runs out" (even a single task covers every day). Printing 1-15 and 16-31 separately gives the same result as the whole month. A day with a fixed date (`YYYY-MM-DD | text`) uses that task and the rotation continues on the other days. If several groups cover a day, the employee's own group wins over the department's, then the earliest period. The DTR screen shows "Accomplishment entries: N for N working days", and the system refuses to print if that check ever fails.
Groups from the earlier DAR version are converted automatically on upgrade.

## Importing an exported `.dat` file (admin only)
**Attendance logs -> Import .dat file.** Use it for files copied from a terminal with a USB drive (`attlog.dat`, `*_attlog.dat`) or when a terminal cannot be reached over the network.
1. Pick the device the file came from (employees are matched through *that device's* user-ID links) and upload the file.
2. A review page shows readable/unreadable lines, date range, records per month, how many are new vs already stored, which user IDs are not linked to an employee, and a preview of the first lines. Nothing is saved yet.
3. **Import** saves it (all-or-nothing); **Cancel** discards the upload.
Format accepted: `UserID  YYYY-MM-DD HH:MM:SS  MachineNo  InOutState  VerifyMode  WorkCode`, separated by tabs, spaces or commas, padded user IDs, CRLF/LF, BOM, blank lines; mixed tab/space lines in one file are fine (the supplied sample has both). Only the first two columns are required. Unreadable lines are counted and skipped. Duplicate protection is the same as for live sync (same device + user ID + time), so re-importing a file, overlapping files, or punches later synced from the terminal never create duplicates. Each import is listed on the import page and in *Sync history* (`[.dat import]`). The file has no names; link the user IDs to employees afterwards. Uploaded files are held in `storage/imports/` (outside the web root, deleted after import/cancel, or after 2 hours). The upload size limit is the smaller of 256 MB and PHP's `upload_max_filesize` / `post_max_size`.

### Historical retrieval (any month/year)
The DTR page reads from the application database, so any month that was ever downloaded is available even after the terminal deleted it. For months not yet downloaded, press **Sync devices now**: whatever is still stored on the terminal is fetched. Nothing older than the terminal's own memory can be recovered.

### How punches are read (shift-aware rules)
Per employee and calendar date, punches from **all linked devices** are merged (identical timestamps count once) and processed under the employee's **shift** for that date (see *Shift schedules*). The device's In/Out label is ignored, because staff often press the wrong mode; the schedule decides what each punch is.

* **Fixed shift:** each punch belongs to the scheduled event it is closest to (arrival, break start, break end, departure; the boundary between two events is their midpoint) and goes in that column.
* **Flexible / non-punching shift:** punches are paired in order (1st in, 2nd out, 3rd in, 4th out ...); a 5th and later punch continues on a further line.
* **10-minute grace period:** an arrival (start of shift or return from the break) up to `grace_minutes` (default 10, set per shift) after the scheduled time is on time. Later than that, the whole delay since the scheduled time counts as undertime. Early departures count in full.
* **15-minute duplicate rule:** of punches of the same kind (several clock-ins, or several clock-outs), the first is kept and any following punch **no more than 15 minutes** after it is *disregarded*; a punch more than 15 minutes later is kept as well. Kept punches appear under the same date, earlier above later. Disregarded punches never appear on a printed DTR (HR still sees them struck through under *Review / correct*). The window is `dtr.duplicate_window_minutes`.

Manual corrections live in `dtr_overrides` (+ `dtr_audit` with old value, new value, user, IP, time, reason) and replace everything shown in that column for the day; original rows in `attendance_logs` are never updated or deleted by the application. A shift that crosses midnight is not supported (the two parts would be two dates).

### Enrolling employees and bulk device-user import (Super Admin and Admin only)
* **Add employee**, **Import from ZKTime (.mdb)**, *Create employees from device users* and **Bulk import device users (.dat)** are limited to **Super Admin and Admin** (permissions `employees.create`, `employees.import_users`), in the interface and on the server (direct URLs and POSTs return 403). **HR** keeps viewing, editing, deactivating, the CSV export and the CSV import *for updating existing employees* (new rows in a CSV are refused for HR).
* **Bulk import device users (.dat)** (Employees page): upload the user file exported from the ZK Bio terminal (`user.dat`: the key=value text layout, the classic 72-byte binary layout, or tab/comma text with a header row). The preview lists every record with its result; **Confirm** imports, **Cancel** discards the file. Only **name, device user ID, device role and slot** are read and stored (role/slot appear on the employee page): passwords, cards, fingerprint and face data are never read. Validation: unsupported or attendance (`attlog.dat`) files are refused; missing name / missing or non-numeric ID is invalid; an ID repeated in the file or already used by an employee is skipped and the existing employee is never changed; valid records import even when others fail. The summary shows totals detected, imported, skipped/duplicate and invalid, with the reason for each.

### Employee accounts, Viewer, Source device
* **Employee role (new):** every employee can have their own account (Users > *Create accounts for all employees without one*: username = Employee ID, a random password is shown once; or add a single user with role *Employee* and pick the employee). An Employee account opens only the **Dashboard** (their own punches, days present, undertime) and **DTR** (their own record, without the accomplishments, PDF/Print, Download, All employees, bulk print, corrections or correction history). Everything is limited on the server: the DTR is forced to their own employee id (another id gives 403), and a central lock refuses every other page (Attendance, Devices, Employees, Users, ... all 403), however the URL is typed. They can change their password.
* **Viewer:** keeps Employees and DTR (read-only), but DTR has no accomplishments, PDF/Print, Download or All employees; Attendance, Sync History and Devices are removed (403 by URL too).
* **Source device column** (Attendance) and the device name beside raw punches follow the **Web clock permission** (Super Admin, or a user a Super Admin ticked *Web clock access*), not the role name. Others do not receive the data at all.
* Web clock: the employee kiosk page (`/clock`, Device ID + PIN) is open on the office network by default. To require a signed-in Super Admin / granted user for the clock page itself, add `'web_clock' => ['require_login' => true]` to `config/config.php`.

### Flexible and overnight shifts
* **Flexible, zero unpaid break** (*Unpaid break = 0*): only the minimum hours are checked (last punch minus first punch). The four punches are **not** required: in/out is enough, break punches are paid time. A day is **Short** only when the hours are not met, and **Incomplete** only when there is no second punch. The first punch prints under A.M. In and the last under P.M. Out, so the day counts as a whole day.
* **Flexible, with an unpaid break:** the punches must be complete (in/out pairs; a missing time-in or time-out is **Incomplete**) **and** the hours must be met after the break (otherwise **Short**).
* **Overnight shift (past midnight)**, a new shift type: arrival in the evening, departure the next morning (e.g. 22:00 to 06:00, optional break such as 02:00-03:00, grace period for arrivals). The whole shift is recorded on the date it **starts**; the morning times print on that date's row (marked "+1" on screen). Each punch belongs to exactly one date (the cut-off is half-way between the end of one shift and the start of the next), including across month ends: the 1st-of-month morning punches of a shift that started on the 31st appear on the 31st. Create it under *Shifts* with the type *Overnight shift*, then assign it with an effective date.
* **Device punch records** (new shift type): the DTR shows exactly what the terminal recorded. Nothing is generated, adjusted or dropped (not even punches a minute apart); no lateness or undertime; blank days are not absences. Each punch is filed by the terminal's check-in / check-out label and the part of the day: in before 12:00 = A.M. In, in from 12:00 = P.M. In, out before 12:00 = A.M. Out, out from 12:00 = P.M. Out (a check-out between 12:00 and 12:59 right after a morning check-in is the lunch check-out, A.M. Out). Extra punches of the same kind stay in the same column, one below the other (an 11:00 PM check-out under the 9:00 PM one), on screen and on both printed forms. If the terminal gave no in/out label, punches alternate in/out. Manual corrections by HR still work and are marked.
* **Flexible midnight shift** and **Non-punching midnight shift**: the same two rules (flexible hours / no punches required) for night crews without fixed times. You also enter the *earliest start* (e.g. 18:00) and *latest end* (e.g. 10:00): they only decide which night a punch belongs to. Recorded on the date the night starts, like the overnight shift.

### Shift schedules (admin, HR)
**Shifts** in the menu. Three types ship with the system:

| Type | Settings | How the day is judged |
|---|---|---|
| Standard / fixed | arrival, optional unpaid break (start, end), departure, grace minutes | punches matched to the schedule; late/early minutes (grace applies to arrivals) |
| Flexible | required hours per day, automatic break deduction | hours worked = sum of in/out pairs; compliant when hours >= required |
| Non-punching | none | nothing is measured; a blank day is not an absence; punches that exist are still shown |

Assign shifts on the employee page (assign / edit / remove, with effective dates) or to many employees at once from **Shifts -> Assign to employees**. Where assignments overlap, the latest *effective from* wins; dates with no assignment follow the default office hours (`dtr.am_start` ... `dtr.pm_end`). Everything is calculated from the stored punches when a DTR is shown or printed, so a changed shift or assignment is reflected immediately for the dates it covers (use *effective from* to start a new schedule without touching earlier dates).

**Adding a new shift type later:** write one class implementing `src/Dtr/Shifts/ShiftType.php` (settings form fields, validation, how a day is processed) and list it in `ShiftTypes::TYPES`. The shift form, assignment and both DTR forms need no change.

### Undertime
Undertime is calculated for HR's review on the DTR screen (only for days where every scheduled punch exists) and is **never printed**: the Undertime columns on the PDF are always empty and there is no total. `compute_undertime = false` also hides it on screen.

### PDF / printing

**Bulk print:** on the DTR page open *Bulk print*, filter by Department / Office, Employment Status and/or name, tick specific employees (or tick *Print all N matching the filters*), choose paper and layout, then PDF / Print or Download. Filters combine; only active employees are printed.

**Menu:** the ☰ button hides / shows the side menu (shown by default; a slide-in drawer on phones).
* **Template follows employment status.** *Permanent* employees print Civil Service Form No. 48 (below). Every other status (temporary, casual, contractual, job order, coterminous, consultant) prints the **non-permanent form** modelled on `Sample Non-Permanent Employee DTR Form.pdf`: one portrait page with the time record on the left (12-hour times), an *Accomplishment Report* column on the right, "Total: n days", certification, employee signature, Verified by / Approved by (edit `np_approver_name`, `np_approver_title`, `np_verified_by_label` in `config.php`). Both kinds can be mixed in one PDF (e.g. *All employees*).
* Form layout (permanent): Civil Service Form No. 48 - title, name, month, official hours, Day / A.M. (Arrival, Departure) / P.M. (Arrival, Departure) / Undertime (Hours, Minutes - left blank, never printed), certification text, signature and "In Charge" lines. Several kept punches of one day print on consecutive lines under the same date. Exactly the right number of date rows for the month (28-31). Empty Saturdays/Sundays print SATURDAY / SUNDAY.
* Paper: Letter or Legal / Long (A4 is no longer offered; an old `default_paper => 'a4'` in your config silently becomes Letter). Layout: **2 copies per sheet** (landscape, cut at the dashed line) or **1 copy** per portrait sheet. Row height shrinks automatically when a day has many extra punches so the sheet always fits one page.
* Compare the first printout with your agency's current official form and adjust `agency_name`, `regular_hours`, `saturday_hours`, `in_charge_label` in `config.php`. If your office requires a different template, the single file `src/Pdf/DtrPdf.php` controls the drawing.
* Every PDF generated is snapshotted in `dtr_reports` so it can be audited later.

## 4. Roles

There are exactly four roles. Roles are re-read from the database on every request, so a change by a Super Admin applies immediately, and every restriction is enforced on the server (direct URLs and form posts get HTTP 403), not just hidden in the menu.

| Role | Can |
|---|---|
| `super_admin` | Everything, with no restriction: devices, the **Web clock**, application users, roles, and granting Web clock access |
| `admin` | Everything an administrator could do before (devices incl. remove, push/remove users on terminals, import/export .dat, shifts, DTR, application users) **except**: the Web clock (unless granted), granting Web clock access, and seeing or managing Super Admin accounts |
| `hr` | Employees (database), search logs, generate and correct DTR, **shifts**, **accomplishment reports (DAR)**, export .dat. **No device features**: no Devices or Sync history menu, no sync, no device list, and the device columns/filters are hidden |
| `viewer` | Read-only: employees, devices status, logs, DTR/PDF (unchanged) |

**Web clock access.** The Web clock menu and its PIN administration are available to Super Admins and to any other user a Super Admin has ticked **Web clock access** for (Users page). An Admin cannot see or change that tick, and cannot see Super Admin accounts. The employees' own `/clock` page is a separate public page used by staff on the office network; it is no longer linked from the sign-in page.

**Safeguards.** You cannot change your own role or deactivate yourself, and the last active Super Admin cannot be demoted. When upgrading an existing installation run `php bin/install.php` once: it adds the new column and promotes the first administrator account to Super Admin.

**Removing a terminal** (admin): Devices -> Remove, then type the device name. The terminal is not contacted; it stops being a registered terminal (no sync, test or linking, address can be registered again) but every punch already downloaded is kept and still counts in DTRs.

Removing an employee **from a device** (admin, needs typing `REMOVE`) is separate from **deactivating** them in the web app (HR); neither deletes attendance history or generated DTRs. Before removing from a device the app first syncs that device so the person's punches are stored.

## 5. Security summary
Passwords hashed with `password_hash`; login lockout after repeated failures; session cookie `HttpOnly`/`SameSite`; CSRF token on every POST; all SQL uses prepared statements; output escaped; strict Content-Security-Policy (no inline scripts); Comm Keys encrypted with libsodium using `app.secret`; devices must have private/LAN addresses unless `devices.allow_public_ip` is set; role checks on every action; audit of logins, device and employee changes. Use HTTPS, keep `config/` outside the web root, restrict DB user to this database, and back up the database.

## 6. Tests

```bash
php tests/run.php          # 139 checks, ~20 s, needs php + pdftotext/pdfinfo (poppler) for the PDF text checks
```
Covers: ZK protocol parsing (72/28-byte users, 40/16/8-byte records), buffered and direct downloads, Comm Key auth, unreachable device, sync + duplicate prevention + incremental sync, history retained after the device is gone, scenarios A-F, merging two devices, correction/audit/revert, month lengths 28/29/30/31, PDF validity for A4/Letter/Legal single & double, access control, enrol/update/remove on a (simulated) device, `.dat` parsing (tab/space/comma, BOM, bad lines), import review/commit, re-import and overlap with device sync, web clock (PIN policy, lockouts, address throttling, LAN rule, punch rules, merge with terminal punches, forced PIN change, virtual-device guards).
An additional HTTP smoke test (login, add device, test, sync, DTR, correction, PDF, viewer 403s, CSRF 419) was run with `php -S` during development.

### Acceptance checklist on the real hardware
1. Devices -> Test connection on the WL20 and on the K30 (serial/firmware appear; user and record counts match the screen).
2. Sync each; compare record counts and a few known punch times with the terminal's own attendance report. Sync again -> "0 new".
3. Make 4 test punches on one device (any In/Out mode) at the scheduled times -> the DTR shows them in the 4 columns. Punch twice within 15 minutes -> the second is disregarded; punch again 20+ minutes later -> both kept, stacked under the same date.
4. Punch the same person on both devices; confirm one merged row.
5. Create a test user via the app, enrol a finger on the terminal, punch, sync, see it in the DTR. Remove the user from the device; history stays.
6. Print the PDF on the office printer at 100 % scale and compare against the official form.
If a terminal's firmware speaks a variant the client does not recognise, the error is shown on the Devices page and in *Sync history* (stage + message) - send that text for a fix.

## 7. Project layout
```
public/            web root (index.php router, assets)
src/Core/          config, DB (PDO), auth/RBAC, CSRF/validation helpers, crypto
src/Device/        ZkClient (protocol), ZkException
src/Services/      WebClockService (browser punches), SyncService (download + dedup), EmployeeService (CRUD + device enrol/remove), AttlogParser + ImportService (.dat import)
src/Dtr/           DtrBuilder, Corrections (+audit), Shifts/ (shift types, punch rules)
src/Pdf/           PdfWriter (dependency-free PDF), DtrPdf (CS Form 48)
src/Web/           Controller (all pages)      views/  templates
database/          schema.mysql.sql, optional_immutable_triggers.sql, schema.sqlite.sql (tests only)
bin/               install.php, sync.php, create_user.php
tests/             run.php, fake_zk_server.php, TestEnv.php
```

## 8. Troubleshooting
| Message | Meaning / fix |
|---|---|
| *Cannot reach ip:4370* | Wrong IP, device off, different subnet/VLAN, or firewall. `ping` it; check TCP 4370 from the web server. |
| *rejected the Comm Key* | Enter the terminal's Comm Key (Menu -> Comm -> Security) in the device settings. |
| *did not answer (timeout)* | Increase timeout, try UDP, or the terminal is busy; retry. |
| *Not a ZKTeco TCP frame* | The port belongs to something else; use the terminal's configured port. |
| Punches show "(not linked)" | The device user ID is not linked to an employee; link on the employee page. |
| Times off by hours | Terminal clock/timezone wrong, or `app.timezone` differs. |
| Two punches in the same column | Expected when they are more than 15 minutes apart: both print, stacked under the date. Within 15 minutes the second is disregarded. Correct with *Review / correct* if needed. |

## Interface theme (Novera-style)

The UI follows the Novera HR template: a full-height white sidebar with a brand box and grouped sections (Workspace / Organization / More), an in-content top bar (menu, search, theme toggle, account), teal primary colour, rounded cards, avatar initials and pill badges. Dashboard, Employees, Attendance, Supervisors (card directory) and the Employee profile (summary card + form) have page-specific layouts; every other page inherits the same cards, tables, forms and buttons. Dark mode, the mobile drawer and the desktop sidebar collapse still work, and everything stays CSP-safe (no external fonts or scripts). Colours live in the `:root` tokens at the top of `public/assets/app.css`.

## Departments page

Super Admin, Admin and HR (permission `departments.manage`) can add, rename and delete departments and choose which employees belong to each (Organization → Departments). Departments already typed on employee records appear automatically. Renaming updates employees, DAR groups and supervisor assignments; deleting leaves the employees without a department and is refused while DAR groups still use it. The table is created automatically on the first page load after the update.

## Guides

`docs/USER_GUIDE.pdf` (staff, HR, supervisors, administrators using the system), `docs/IT_ADMIN_GUIDE.pdf` (installation, database, accounts, backup/recovery, maintenance, security, troubleshooting) and `docs/SETUP_GUIDE.pdf` (illustrated first-install walkthrough). Markdown sources are next to the PDFs.

Cebuano versions: `docs/USER_GUIDE_CEB.pdf` (Giya sa Tiggamit) and `docs/IT_ADMIN_GUIDE_CEB.pdf` (Giya sa IT Administrator).
