# DTR System: Giya sa IT Administrator

**Para sa:** IT personnel nga nag-install, nagdagan, nagpanalipod ug nag-ayo sa DTR (Daily Time Record) system.
**Unsay kinahanglan nimo mahibaw-an una:** batakang Windows skills (File Explorer, Notepad, Command Prompt). Walay kinahanglan nga programming. Ang matag lakang nagsulti kung **unsay buhaton** ug **unsay angay nimong makita**.
**Mga kauban nga dokumento:** *User Guide* (para sa staff) ug *Step-by-Step Setup Guide* (`SETUP_GUIDE.pdf`, ang taas nga giya sa pag-install lakip ang terminal setup). Kini nga giya mao ang "owner's manual" nga imong tipigan sa tibuok kinabuhi sa system.

> **Unsaon paggamit ning giya.** Basaha ang Part 1 ug 2 kausa ra. Buhata ang Part 3 kung nag-install ka. Ipaduol ang Part 6 hangtod 10 para sa adlaw-adlaw nga trabaho. Gamita ang Part 11 (troubleshooting) kung naay nasira.

---

## Contents

1. Ang dakong hulagway: unsaon paglihok sa system
2. Lista sa mga piyesa ug layout sa mga file
3. Installation ug unang configuration
4. Ang configuration file, linya-linya
5. Ang database
6. Mga user account ug access (roles)
7. Mga system setting sulod sa application
8. Backup ug recovery
9. Maintenance, monitoring ug security
10. Kasagarang buluhaton sa administrator (step-by-step nga mga resipe)
11. Troubleshooting ug pag-ayo sa error
12. Pag-upgrade ngadto sa bag-ong version
13. Quick reference (commands, ports, folders, tables)

---

## 1. Ang dakong hulagway: unsaon paglihok sa system

### 1.1 Sa usa ka sentence
**Usa ka web application (PHP) nga mangutana sa mga fingerprint terminal kung unsa ilang mga punch pinaagi sa network sa opisina, tipigan kini sa MySQL database, himuon kining Daily Time Records, ug i-print isip PDF.**

### 1.2 Ang hulagway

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

### 1.3 Ang mga piyesa nga naglihok, sa simple nga pulong

| Piyesa | Unsa kini (simple) | Unsay ginabuhat niini dinhi |
|---|---|---|
| **Terminal** | Makina sa fingerprint | Mag-record sa matag pislit. Naay kaugalingong memory. |
| **ZK protocol / port 4370** | Ang pinulongan nga gigamit sa makina | Ang server mokonek sa terminal ug mag-download sa bag-ong mga punch. **Ang terminal dili gyud magpadala ug bisan unsa sa kaugalingon.** |
| **Apache** | Ang web server | Mohatag sa mga web page ngadto sa mga browser. Ang `public` folder lang ang naladlad. |
| **PHP** | Ang programming language | Mopadagan sa DTR program. |
| **MySQL / MariaDB** | Ang database | Mutipig sa mga empleyado, punch, correction, user, settings. |
| **Task Scheduler** | Alarm clock sa Windows | Mopadagan sa `bin\sync.php` matag 30 minutos aron mag-download ug mga punch. |
| **Web Clock** | Usa ka page sa samang program | Magtugot sa staff nga mo-punch gikan sa browser gamit ang Device ID + PIN. Natipig isip ordinaryong punch gikan sa virtual device nga *Web Clock*. |

### 1.4 Ang dalan sa usa ka punch (aron makita nimo kung asa kini naguba)
1. Gipislit ni Maria ang iyang tudlo. Gitipigan sa **terminal** ang punch.
2. Sa sunod nga sync, ang server **mokonek** sa terminal (TCP 4370) ug **mag-download** sa bag-ong mga record.
3. Ang matag record mosulod sa table nga **`attendance_logs`**. Ang duplicate (parehas nga device + user ID + oras) **ignorahon**, busa luwas ang pag-sync kaduha.
4. Ang device user ID gipares sa usa ka empleyado pinaagi sa **`employee_device_map`**.
5. Kung naay moabli sa DTR, kuhaon sa program ang mga punch nianang adlawa (gikan sa **tanang** device), ipadapat ang mga lagda sa **shift** sa empleyado, ug ipakita ang upat ka column. Walay natipig niining lakipana: kwentahon kini bag-o matag higayon.
6. Ang mga correction sa HR moadto sa **`dtr_overrides`** uban ang diary line sa **`dtr_audit`**. Ang orihinal nga mga punch **dili gyud usbon**.

> **Ngano importante kini:** kung naay punch nga nawala sa usa ka DTR, pangutan-a sa niining han-ay: *Naa ba sa terminal? Na-download ba sa sync? Naka-link ba sa empleyado? Gibalhin ba sa usa ka shift rule?*

### 1.5 Mga lagda sa disenyo nga angay hinumdoman
- **Walay Composer o dugang nga mga package.** Ang device client ug ang PDF writer gilakip na (plain PHP).
- **Ang tanan gi-check sa server.** Ang pagtago sa button dili gyud ang bugtong panalipod. Ang direktang URL makakuha ug **HTTP 403**.
- **Estrikto nga browser security policy (CSP).** Walay inline scripts o styles, walay gawas nga fonts o libraries. Kung magdugang kag gawas nga links o scripts, ma-block kini.
- **Ang Web Clock bukas sa LAN sa opisina** (Device ID + PIN, walay staff login) sa tinuyo.

---

## 2. Lista sa mga piyesa ug layout sa mga file

### 2.1 Mga kinahanglanon

| Butang | Minimum |
|---|---|
| Server | Windows 10/11 64-bit (o Ubuntu), 4 GB RAM, 5 GB nga libre nga disk |
| PHP | 8.1 o mas bag-o (XAMPP nga naay PHP 8.x) |
| PHP extensions | `pdo_mysql`, `mbstring`, `intl`, `iconv`, `sodium`, `zlib`, `openssl`, `ctype` |
| Database | MySQL 5.7+ / 8.x o MariaDB 10.3+ |
| Network | Server ug mga terminal naa sa parehas nga LAN; fixed (static o reserved) nga mga IP address |
| Browsers | Karon nga Chrome o Edge |

### 2.2 Mga folder (sa `C:\xampp\apps\dtr`)

| Folder / file | Unsay sulod | Naladlad ba sa web? |
|---|---|---|
| `public\` | `index.php` (ang pultahan sa unahan), `assets\` (CSS, JS), `.htaccess` | **Oo. Kini ra ang folder nga atubangan sa web.** |
| `src\` | Ang code sa program (Core, Device, Dtr, Services, Pdf, Web) | Dili |
| `views\` | Mga page template | Dili |
| `config\config.php` | **Imong mga setting ug sekreto** | **Dili. Ayaw gyud ilad-lad.** |
| `database\` | `schema.mysql.sql` (definition sa mga table), opsyonal nga triggers | Dili |
| `bin\` | Mga command-line tool: `install.php`, `sync.php`, `create_user.php`, `diagnose.php` | Dili |
| `storage\` | `imports\` (temporaryo nga uploads), `branding\` (logo), `schema.version` | Dili; kinahanglan **writable** sa Apache |
| `tests\` | Awtomatikong mga check (`php tests\run.php`) | Dili |
| `docs\` | Kini nga giya, user guide, setup guide | Dili |

> **Bulawang lagda:** Ang DocumentRoot sa Apache para ani nga app mao ang `C:/xampp/apps/dtr/public` ug wala nay lain.

### 2.3 Mga port (panatilihon kining updated ang table)

| Application | Port | Folder |
|---|---|---|
| DTR system | `8081` | `C:\xampp\apps\dtr` |
| XAMPP start page / phpMyAdmin | `80` | `C:\xampp\htdocs` |
| MySQL | `3306` | (kinahanglan lang maabot sa mismong server) |
| Mga terminal | `4370` | (naa sa mga terminal) |

---

## 3. Installation ug unang configuration

> Ang kompleto ug naay hulagway nga giya naa sa `SETUP_GUIDE.pdf` (Parts A hangtod L). Kini ang mubo ug nahan-ay nga checklist. Buhata ang matag lakang ug **i-tick ang check** una mag-uswag.

### Step 1. Planoha ang mga address
Pili ug tulo ka **fixed** nga address sa range sa opisina, pananglitan server `192.168.1.50`, WL20 `192.168.1.201`, K30 `192.168.1.202`. Pangayoa ang router admin nga **i-reserve** kini.
**Check:** motubag ang `ping 192.168.1.201`.

### Step 2. I-install ang XAMPP
1. Padagana ang XAMPP installer ngadto sa `C:\xampp` (dili sa Program Files).
2. Ablihi ang **XAMPP Control Panel**. I-click ang **Start** para sa **Apache** ug **MySQL**. Parehas moitom-berde.
3. I-tick ang **Service** tapad sa matag usa aron mag-start sila sa ilang kaugalingon human sa reboot.

**Check:** ang `http://localhost/` nagpakita sa XAMPP page.

### Step 3. Kopyaha ang program
1. I-extract ang `dtr.zip`.
2. Himoa ang `C:\xampp\apps`.
3. Kopyaha didto ang na-extract nga `dtr` folder.

**Check:** naa kining file: `C:\xampp\apps\dtr\public\index.php`. (Kung `...\dtr\dtr\public...` ang makita, sobra ka ug usa ka lebel sa lawom.)

### Step 4. Hatagi ang app ug kaugalingong port (virtual host)
1. XAMPP Control Panel → Apache **Config → httpd.conf**. Siguroha nga kining linyaha walay **`#`**: `Include conf/extra/httpd-vhosts.conf`
2. Apache **Config → httpd-vhosts.conf**. Sa **kinaulahian gyud** dugangi ang:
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
3. Sa XAMPP **Shell** sulayi kini: `C:\xampp\apache\bin\httpd.exe -t` → kinahanglan moingon ug **Syntax OK**.
4. **Stop** dayon **Start** sa Apache.

**Check:** ang `http://localhost:8081/` nagpakita ug "Configuration file not found". **Husto kana sa karon.**

### Step 5. Ablihi ang mga feature sa PHP
1. Apache **Config → PHP (php.ini)**.
2. Tangtanga ang `;` sa atubangan sa: `extension=intl`, `extension=sodium`, `extension=mbstring`, `extension=pdo_mysql`, `extension=openssl`.
3. Ibutang ang `date.timezone=Asia/Manila` (o imong zone).
4. Para sa dagkong imports, taasi ang `upload_max_filesize=64M` ug `post_max_size=64M`.
5. I-save. Stop/Start sa Apache.

**Check:** sa XAMPP Shell padagana ang `php -m` ug pangitaa ang **intl, sodium, mbstring, pdo_mysql, openssl, zlib, iconv, ctype**. Padagana ang `php -v`: kinahanglan moingon ug 8.1 o mas taas.

### Step 6. Himoa ang database ug ang kaugalingon niining user
Sa XAMPP Shell:
```
mysql -u root
```
Dayon, **usa ka linya matag higayon** (ilisi ang password; labing menos 10 ka letra/numero, walay `'` nga karakter):
```sql
CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dtr_user'@'localhost' IDENTIFIED BY 'ChooseAStrongPassword';
GRANT ALL PRIVILEGES ON dtr_system.* TO 'dtr_user'@'localhost';
exit
```
**Check:** ang `mysql -u dtr_user -p dtr_system` mangayo sa password ug moabli ug prompt.

**Buhata pud ni:** hatagi ug password ang `root` sa MySQL: `mysqladmin -u root password "AnotherStrongPassword"`. Isulat ang duha ka password sa luwas nimong lugar.

### Step 7. Himoa ang settings file
1. Adtoa ang `C:\xampp\apps\dtr\config\`.
2. Kopyaha ang `config.sample.php` ug usba ang ngalan sa kopya ngadto sa **`config.php`**.
3. Sa XAMPP Shell paghimo ug sekretong code: `php -r "echo bin2hex(random_bytes(32));"`
4. Ablihi ang `config.php` sa **Notepad** (dili Word). Pun-a ang mga value (tan-awa ang Part 4): ang **secret**, ang **database name/user/password**, ang **timezone**.
5. I-save.

> **Ayaw kalimti ang single quotes ug commas.** Usa ra ka nawala nga quote makasira sa file.

### Step 8. Himoa ang mga table ug ang unang administrator
```
cd C:\xampp\apps\dtr
php bin\install.php admin "ChooseAnAdminPassword1"
```
**Angay nimong makita:** `Tables are ready.` ug `Created administrator 'admin'`.

**Check:** ang `http://localhost:8081/` nagpakita ug **Sign in**. Mag-login. Makita nimo ang Dashboard.
**Dayon dayon** usba ang password (initials button → Change password).

### Step 9. Ablihi ang firewall para sa web page
1. *Windows Defender Firewall with Advanced Security → Inbound Rules → New Rule → Port → TCP → 8081 → Allow → i-tick ang **Domain** ug **Private** lang → ngalani kini ug `DTR web (8081)`*.
2. **Check:** gikan sa **lain nga PC** ablihi ang `http://192.168.1.50:8081/`.

### Step 10. I-set up ang mga terminal (summary)
Sa matag terminal: ibutang ang **fixed IP**, subnet mask ug gateway, ipabilin ang **port 4370**, ibutang ang husto nga **petsa ug oras**, ug tigoma ang **Comm Key** (0 kung wala). Ang kompletong menu steps naa sa `SETUP_GUIDE.pdf`, Part I.
**Check gikan sa server:**
```
ping 192.168.1.201
powershell -command "Test-NetConnection 192.168.1.201 -Port 4370"
```
Ang `TcpTestSucceeded : True` mao ang gusto nimong makita.

### Step 11. I-register ang mga terminal sa system
1. Mag-sign in → **Devices → + Add device**.
2. Ibutang ang **name**, **IP**, **port** `4370` ug **Comm Key**. I-save.
3. I-click ang **Test connection**. Makita nimo ang serial number, firmware ug mga ihap.
4. I-click ang **Sync logs**. Bantayi ang **Sync history** kung nag-success.

### Step 12. Pagdugang ug mga empleyado ug i-link sila
Gamita ang **Employees → + Add employee**, o bulk import (CSV, `.mdb`, device user `.dat`). I-link ang matag tawo sa terminal (**Link / Enroll**). Ang **Employee Device ID** kinahanglan parehas sa user ID sa tawo sa terminal.

### Step 13. I-schedule ang awtomatikong downloads
1. **Task Scheduler → Create Task…**
2. **General:** ngalan `DTR sync`; **Run whether user is logged on or not**; **Run with highest privileges**.
3. **Triggers → New:** Daily; **Repeat task every 30 minutes**, for **Indefinitely**.
4. **Actions → New:**
   - Program: `C:\xampp\php\php.exe`
   - Arguments: `C:\xampp\apps\dtr\bin\sync.php`
   - Start in: `C:\xampp\apps\dtr`
5. OK; ibutang ang Windows password.

**Check:** i-right-click ang task → **Run**; sa app ang **Sync history** nagpakita ug bag-ong row nga naay trigger nga "cron".

### Step 14. I-set up ang mga backup (Part 8) ug sulayi ang restart
Buhata ang Part 8 **karong adlawa**. Dayon i-restart ang server PC ug siguroha nga mugana ang `http://192.168.1.50:8081/` bisan walay naka-login sa Windows.

### Checklist sa pagdawat sa install
- [ ] Moabli ang sign-in page gikan sa lain nga PC
- [ ] Giusab na ang admin password
- [ ] Duha ka terminal: **Test connection** OK
- [ ] Duha ka terminal: **Sync logs** OK; ang ikaduhang sync moingon ug 0 new
- [ ] Ang test punch makita sa DTR human sa sync
- [ ] Husto ang pag-print sa PDF sa 100% sa printer sa opisina
- [ ] Mudagan ang Task Scheduler job
- [ ] Naay backup file **ug na-test ang restore**
- [ ] Pasar ang server restart test

---

## 4. Ang configuration file, linya-linya

File: `C:\xampp\apps\dtr\config\config.php`. Human sa **bisan unsang** usba: i-save, dayon i-reload ang browser (dili na kinahanglan i-restart sa kadaghanang settings; kung nagduha-duha ka, i-restart ang Apache).

### 4.1 `app`

| Setting | Buot ipasabot | Mga timaan |
|---|---|---|
| `name` | Ngalan nga makita sa title (gipulihan sa ngalan sa kompanya sa Settings) | |
| `timezone` | Time zone para sa tibuok programa | **Kinahanglan parehas sa orasan sa mga terminal.** Pananglitan `Asia/Manila`. |
| `secret` | 32+ ka random nga karakter | **Ni-encrypt sa mga Comm Key sa mga terminal.** Kung mawala o usbon nimo, dili na mabasa ang mga na-save nga Comm Key; kinahanglan nimo nga i-type pag-usab. I-backup kini. |
| `session_name` | Ngalan sa login cookie | Pasagdi lang. |
| `debug` | Ipakita ang detalyadong mga error | **Himoa nga `false` sa tinuod nga paggamit.** |

### 4.2 `db`
`driver` (`mysql`), `host` (`127.0.0.1`), `port` (`3306`), `name` (`dtr_system`), `user` (`dtr_user`), `password`, `charset` (`utf8mb4`). Kinahanglan parehas sa gihimo nimo sa Step 6.

### 4.3 `devices`

| Setting | Buot ipasabot |
|---|---|
| `default_port` | `4370` |
| `default_timeout` | Pila ka segundo maghulat sa terminal (dugangi kung hinay ang network) |
| `allow_public_ip` | `false`: private LAN addresses lang ang madawat. Pasagdi nga `false` gawas kung tinuod nga naa kay terminal sa public address. |

### 4.4 `dtr` (mga lagda ug pag-print)

| Setting | Buot ipasabot |
|---|---|
| `agency_name` | Opsyonal nga linya sa ibabaw sa title sa form |
| `regular_hours`, `saturday_hours`, `in_charge_label` | Teksto nga ma-print sa CS Form 48 |
| `compute_undertime` | Kung `true`, ipakita ang undertime sa screen (dili gyud ma-print) |
| `am_start`, `am_end`, `pm_start`, `pm_end` | **Default nga oras sa opisina** para sa mga tawo nga walay shift |
| `grace_minutes` | Default nga grace sa pag-abot (10). Mahimong usbon sa matag shift. |
| `duplicate_window_minutes` | Gibalewala ang balik-balik nga pagpindot sa parehas nga klase sulod niining mga minutos (15) |
| `np_verified_by_label`, `np_approver_name`, `np_approver_title` | Mga pulong sa non-permanent nga form |
| `time_format`, `pdf_time_format` | Unsaon pagpakita sa mga oras |
| `name_format` | `last_first` o `first_last` |
| `mark_weekends` | I-print ang SATURDAY/SUNDAY sa walay sulod nga mga laray sa weekend |
| `default_paper` | `letter` o `legal` (wala na gitanyag ang A4) |
| `default_layout` | `double` (2 ka kopya matag sheet) o `single` |

### 4.5 `web_clock`

| Setting | Buot ipasabot |
|---|---|
| `enabled` | Ang `false` mopalong sa browser clock hingpit |
| `allowed_networks` | Lista sa mga network (CIDR) nga gitugotan. Default: ang ordinaryong LAN ranges. Idugang dinhi ang imong Wi-Fi/VPN range. |
| `min_gap_seconds` | Panalipod batok sa duha ka beses nga tap (60) |
| `max_punches_per_day` | 12 |
| `min_pin_length` | 6 |
| `max_failed`, `lockout_minutes` | 5 ka sayop nga PIN, ma-lock ang ID nga kini sulod sa 15 ka minuto |
| `ip_fail_limit`, `ip_window_minutes` | 10 ka kapakyasan gikan sa usa ka address, ma-block kini sulod sa 10 ka minuto |
| `require_login` | Idugang ang `'require_login' => true` aron obligahon ang naka-sign in nga Super Admin/gihatagan nga user nga mogamit sa clock page (default `false`) |

### 4.6 `security`
`max_failed_logins` (5), `lockout_minutes` (15), `session_lifetime` (7200 ka segundo = 2 ka oras).

### 4.7 Pananglitan: tugoti ang Wi-Fi range nga 10.20.30.0/24 nga mogamit sa Web Clock
Ablihi ang `config.php`, pangitaa ang `'allowed_networks'`, ug idugang ang `'10.20.30.0/24'` sulod sa mga bracket, nga naay quotes ug comma. I-save. Sulayi gikan sa telepono nga naka-konek niana nga Wi-Fi.

---

## 5. Ang database

### 5.1 Unsay naa asa
Ngalan sa database: `dtr_system`. Ang mga table gihimo sa `schema.mysql.sql` ug awtomatikong ma-upgrade.

| Table | Unsay sulod | Mga timaan |
|---|---|---|
| `users` | Mga account sa aplikasyon, role, password **hash**, lockout fields, Web clock access flag, konektadong empleyado | Ang mga password dili gyud tipigan sa mabasa nga porma |
| `employees` | Mga tawo: ngalan, device ID, employee ID, status, position, department, mga petsa | |
| `departments` | Ang gi-manage nga lista sa mga department | Ang mga empleyado magtipig sa **ngalan** sa department isip teksto; ang programa maoy mopahiangay sa duha |
| `devices` | Mga narehistro nga terminal; ang Comm Key **naka-encrypt** | Apil ang virtual nga *Web Clock* device |
| `device_users` | Snapshot sa mga user nga nakit-an sa mga terminal | |
| `employee_device_map` | Asa nga device user ID ang asa nga empleyado | Ang "link" |
| `attendance_logs` | **Matag punch, orihinal, dili gyud usbon** | Ang labing importante nga table |
| `dtr_overrides` | Mga pagtul-id sa HR nga mopuli sa usa ka column para sa usa ka adlaw | |
| `dtr_day_remarks`, `dtr_half_remarks` | Mga remarks sama sa LEAVE/OB ug remarks sa half-day | |
| `dtr_audit` | Diary sa matag pagtul-id: daan/bag-ong value, kinsa, kanus-a, ngano | |
| `dtr_reports` | Snapshot sa matag PDF nga nahimo | |
| `shifts`, `employee_shifts` | Mga kahulugan sa shift ug mga assignment | |
| `dar_groups`, `dar_tasks` | Mga grupo ug buluhaton sa accomplishment report | |
| `supervisor_scope`, `supervisor_grants` | Kinsa ang makita sa supervisor; 24-oras nga grants | |
| `employee_web_clock`, `web_clock_events` | Mga PIN hash ug lockout; matag sulay sa Web Clock | |
| `sync_runs`, `sync_errors` | Kasaysayan sa matag download ug mga error niini | |
| `audit_events` | Kinatibuk-ang diary: mga login, kausaban sa empleyado, device, user ug department | |
| `app_settings` | Ngalan sa kompanya, setting sa logo | |

### 5.2 Paghimo sa mga table ug mga upgrade
- Ang bag-ong install maghimo sa mga table gamit ang `php bin\install.php`.
- Human makopya ang bag-ong version, ang programa **mo-upgrade sa kaugalingong database makausa** sa unang page load (nahinumdom kini sa lebel sa `storage\schema.version`). Mahimo mo usab nga ipadagan ang `php bin\install.php`. **Luwas kini balikon** ug dili gyud mag-delete og data.
- Kung mag-restore ka og daang backup sa bag-ong version, i-delete ang `storage\schema.version` ug i-reload ang bisan unsang page (o ipadagan ang `php bin\install.php`) aron susihon pag-usab sa programa ang mga table.

### 5.3 Pagsilip sa sulod (phpMyAdmin o command line)
- Browser: `http://localhost/phpmyadmin/`, dayon ang database `dtr_system`.
- Command line: `mysql -u dtr_user -p dtr_system`

**Mapuslanon nga read-only nga mga pangutana (ang SELECT dili gyud mag-usab og bisan unsa):**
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

### 5.4 Mga lagda sa kaluwasan sa database
1. **Ayaw gyud i-edit ang `attendance_logs`** gamit ang kamot. Kini ang legal nga rekord.
2. Mag-backup **una** sa bisan unsang manwal nga pag-usab (Part 8).
3. Ang app kinahanglan mogamit **lamang** sa `dtr_user`. Ayaw hatagi og `root`.
4. Ayaw ibutang ang port 3306 sa network. Pabilin ang MySQL nga naka-bind sa server mismo.
5. Opsyonal nga pagpalig-on: ang `database\optional_immutable_triggers.sql` mobabag sa pag-edit/pag-delete sa orihinal nga mga punch sa lebel sa database. I-apply lang kini kung asdang nimo ang buot ipasabot niini, ug sulayi una sa kopya.

### 5.5 Naandan nga pag-atiman sa database

| Buluhaton | Kanus-a | Unsaon |
|---|---|---|
| Backup | Adlaw-adlaw | Part 8 |
| Susiha ang gidak-on | Binulan | phpMyAdmin → database → size, o tan-awa ang trend sa gidak-on sa `.sql` backup |
| Susiha ang mga table | Kada quarter | `mysqlcheck -u dtr_user -p --check dtr_system` |
| Optimise | Tinuig (opsyonal) | `mysqlcheck -u dtr_user -p --optimize dtr_system` |
| Susiha ang disk space | Binulan | Pabilin og labing menos 20% nga libre |

---

## 6. Mga user account ug access

### 6.1 Ang unom ka role

| Role | Usa ka linya nga paghulagway |
|---|---|
| **Super Admin** | Tanan, apil ang Web Clock, pag-usab sa role ug paghatag og Web clock access |
| **Admin** | Tanan gawas sa Web Clock (gawas kung gihatagan), paghatag niana nga access, ug pag-manage sa mga Super Admin. Maka-add og empleyado, maka-manage og devices, maka-import. |
| **HR** | Mga empleyado (edit, dili add), logs, DTR, mga pagtul-id, pag-print, shifts, DAR, departments, supervisors. **Walay device features.** |
| **Supervisor** | View-only sa gi-assign nga team (Employees, Attendance, Needs review, Shifts); dugang access pinaagi lang sa 24-oras nga grants; dili gyud mag-print |
| **Viewer** | Read-only sa Employees ug DTR; walay Attendance, Devices, Sync history, pag-print o accomplishments |
| **Employee** | Ang iyang kaugalingong Dashboard ug DTR lang; walay lain (ang tanang ubang page mobalik og 403) |

Ang tanang pagsusi gihimo sa server alang sa matag page ug matag form. Ang mga role gibasa pag-usab gikan sa database sa matag request, busa ang pag-usab sa role molihok dayon.

### 6.2 Pagdugang og user
1. **Users** (menu) → pun-a ang **Username**, **Full name**, **Password** (10+ ka karakter), **Role**.
2. Para sa **Employee** nga role, pilia ang **Employee** nga iya sa account.
3. I-click ang add button.

**Check:** mag-sign in isip kanang user sa private browser window ug siguroha nga ang menu motakdo sa role.

### 6.3 Paghimo og account para sa tanang empleyado sa usa ka higayon
1. **Users → Employee accounts → Create accounts for all employees without one.**
2. Ang username mao ang **Employee Device ID** sa tawo (ang numero nga gigamit sa terminal). Kung ang numero mubo pa sa 3 ka karakter o gigamit na isip username, ang sistema maghimo og sama sa `emp12-5` puli niana. Ang **random nga password** ipakita **makausa** tapad sa matag ngalan.
3. **I-print o kopyaha na dayon.** Dili na kini mapakita pag-usab.
4. Ihatag ang matag password nga pribado. Sultihi ang mga tawo nga usbon kini sa una nilang sign-in.

### 6.4 Pag-reset sa password
1. **Users**, pangitaa ang laray sa tawo.
2. I-type ang bag-ong password (10+ ka karakter) sa **new password** nga box.
3. I-click ang **Save**.
4. Ihatag kini sa tawo ug sultihi nga usbon kini.

### 6.5 Pag-unlock sa account
Ang mga account mo-unlock sa ilang kaugalingon human sa 15 ka minuto (ang pag-reset sa password **dili** mopahawa sa lock). Aron mo-unlock **karon dayon**, ipadagan kini sa MySQL (phpMyAdmin → SQL tab, o ang command line):
```sql
UPDATE users SET failed_logins=0, locked_until=NULL WHERE username='the.username';
```

### 6.6 Pag-deactivate (puli sa pag-delete)
I-click ang **Deactivate** sa laray sa user. Dili na siya maka-sign in; magpabilin ang kasaysayan. Ang **Activate** mobalik kaniya. Dili nimo ma-deactivate ang imong kaugalingon, ug ang **kataposang active nga Super Admin dili ma-demote**.

### 6.7 Web clock access
**Super Admin** lang ang makahimo og tick sa **Web clock access** alang sa lain nga user (Users page). Kini motugot sa user nga mo-manage sa mga Web Clock PIN, motan-aw sa Web Clock log ug motan-aw sa *Source device* nga column. Ang Admin dili makakita o makausab niana nga tick.

### 6.8 Emerhensya: paghimo og administrator gikan sa command line
Kung walay maka-sign in:
```
cd C:\xampp\apps\dtr
php bin\create_user.php recovery.admin "AVeryLongPassword12" super_admin "Recovery Admin"
```
Mag-sign in, ayuha ang tinuod nga mga account, dayon **i-deactivate** ang recovery account.

### 6.9 Checklist sa kalimpyo sa access (buhata kada quarter)
- [ ] Tangtanga o i-deactivate ang mga tawo nga mibiya na
- [ ] Walay naay mas taas nga role kay sa iyang gikinahanglan
- [ ] Mga kasaligan lang nga tawo ang naay **Web clock access**
- [ ] Ang mga assignment sa mga supervisor motakdo sa karon nga org chart
- [ ] Walay shared nga account (usa ka account matag tawo)

---

## 7. Mga setting sa sulod sa application

### 7.1 Ngalan sa kompanya ug logo
1. **Settings** (Super Admin / Admin).
2. I-type ang **Company name**. Pili og **logo** (PNG, JPG, JPEG o SVG, hangtod 2 MB). I-save.
3. Ang logo makita nga malaw-ay sa sign-in page ug gamay sa sidebar. Ang mga SVG nga naay script o link gikan sa gawas dili madawat.
4. Ang mga file gitipigan sa `storage\branding\`. **Kana nga folder kinahanglan nga masulatan sa Apache.**

### 7.2 Mga device
- **Add device** (ngalan, IP, port, Comm Key, timeout).
- **Test connection**: ipakita ang serial, firmware, ihap sa user, ihap sa record.
- **Sync logs / Sync all devices**: i-download dayon karon.
- **Users** (kada device): lista sa mga user sa terminal; makahimo ka og employee gikan niini; i-delete ang mga user nga walay employee (unang basahon live ang terminal; ang mga user nga konektado na ug ang mga device administrator dili gayod ma-delete).
- **Remove** sa usa ka terminal (admin): i-type ang ngalan sa device aron makumpirma. Dili kontakon ang terminal. Magpabilin ang mga punch niini.

### 7.3 Mga department
**Organization → Departments** (Super Admin/Admin/HR): mag-add, mag-rename, mag-delete, mag-assign og mga employee.
- Ang pag-rename mosunod usab sa mga employee, DAR group ug supervisor scope.
- Ang pag-delete mobiya sa mga employee nga walay department ug **dili tugutan** samtang gigamit pa sa mga DAR group ang ngalan.

### 7.4 Mga shift
**Shifts**: pito ka klase (Fixed, Flexible, Flexible overnight, Overnight, Non-punching, Non-punching overnight, Device punch records). I-assign gamit ang **Effective from** nga petsa. Kung magsapaw ang mga assignment, ang pinakabag-o nga start date ang modaog; kung walay assignment, ang gamiton mao ang default nga office hours sa `config.php`.

### 7.5 Web clock
**Web clock** nga menu: maghimo og temporaryo nga mga PIN, tan-awa ang log (ang katapusang 100 ka sulay uban ang address ug browser). Aron hingpit nga i-off ang browser clock: i-set ang `'enabled' => false` sa `config.php`.

### 7.6 Mga himan sa import / export
- **Attendance → Import .dat file** (Admin): review page una, dayon import. Dili gayod maghimo og duplicate.
- **Employees → Import from ZKTime (.mdb)**, **Bulk import device users (.dat)** (Admin ug Super Admin), **Bulk import (CSV)**.
- Ang dagko nga mga file mahimong magkinahanglan nga taasan ang `upload_max_filesize` ug `post_max_size` sa `php.ini`.

---

## 8. Backup ug recovery

### 8.1 Unsa ang i-backup

| Unsa | Ngano | Kanus-a | 
|---|---|---|
| **Ang database** `dtr_system` | Tanang punch, employee, correction, user | **Adlaw-adlaw** |
| **`config\config.php`** | Mga setting + ang `secret` nga mo-decrypt sa mga Comm Key | Human sa matag usab |
| **`storage\branding\`** | Ang logo | Human sa mga usab |
| Ang program folder | Optional (mahimo nimo kanunay i-copy pag-usab gikan sa `dtr.zip`) | Human sa mga upgrade |

**Ang 3-2-1 nga ideya (simple nga bersyon):** magtipig og **3** ka kopya, sa **2** ka lahi nga klase sa storage, ug **1** ka kopya naa sa lahi nga lugar (laing building o cloud drive nga masaligan nimo). Ang **VM snapshot dili backup**: naa kini sa parehas nga disk ug mobalik kini sa kaniadto, mao nga mawala ang mga punch nga nakolekta human gikuha ang snapshot.

### 8.2 Maghimo og usa ka backup nga manual
```
C:\xampp\mysql\bin\mysqldump.exe -u dtr_user -p --single-transaction dtr_system > D:\Backups\dtr_backup.sql
```
I-type ang password. Makita ang usa ka file.
**Check:** ang file dili walay sulod (labaw sa pipila ka KB) ug nagtapos sa `-- Dump completed`.

### 8.3 Awtomatikong adlaw-adlaw nga backup (girekomenda)

**A. Maghimo og pribadong login file** aron ang password dili na i-type sa script.
Himoa ang `C:\xampp\apps\dtr_backup\my.cnf` gamit ang Notepad:
```
[client]
user=dtr_user
password=ChooseAStrongPassword
```
I-right-click ang file → **Properties → Security** ug tugoti lang ang backup account/Administrators nga makabasa.

**B. Himoa ang script** `C:\xampp\apps\dtr_backup\backup.bat`:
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
(Ang format sa petsa nagdepende sa Windows region nimo. Padagana kini kausa ug tan-awa ang mga ngalan sa file. Usba ang mga numero sa `%date:~...%` kung morag sayop.)

**C. I-schedule kini:** Task Scheduler → Create Task → ngalan `DTR backup`, **Run whether user is logged on or not**, adlaw-adlaw sa 11:30 PM, action = `C:\xampp\apps\dtr_backup\backup.bat`.

**D. I-copy sa gawas sa makina:** ang ikaduhang task (o sync tool) mokopya sa `D:\Backups\DTR` ngadto sa laing PC, NAS o cloud drive matag gabii.

**Check:** padagana ang task nga manual; makita ang bag-ong `dtr_...sql` ug `config_...php` sa `D:\Backups\DTR`.

### 8.4 Restore (emergency)
> **Praktisa kini kausa sa extra nga PC sa dili pa nimo kini kinahanglan.** Ang backup nga wala nimo gayod na-restore paglaum ra.

**Case 1: Nadaot ang database apan maayo ang server**
1. Sultihi ang mga user nga undangan una ang paggamit sa sistema.
2. **Pag-backup sa bisan unsa nga naa karon** (bisan kung nadaot), para lang sigurado.
3. XAMPP Shell:
   ```
   mysql -u root -p -e "DROP DATABASE dtr_system; CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u dtr_user -p dtr_system < D:\Backups\DTR\dtr_YYYYMMDD_HHMM.sql
   ```
   (Ang unang command nagkinahanglan sa MySQL root password. Ang user nga `dtr_user` naa na ug magpabilin ang iyang mga katungod.)
4. I-delete ang `C:\xampp\apps\dtr\storage\schema.version`, dayon padagana ang `php bin\install.php` (mo-add kini sa bisan unsa nga bag-o, nga luwas).
5. Ablihi ang site, mag-sign in, i-check ang Dashboard ug usa ka bag-ong DTR.
6. Pindota ang **Sync all devices**. Ang mga punch nga nahimo human sa backup mobalik gikan sa mga terminal (ang mga terminal naghuput gihapon sa ilang bag-ong mga record, ug ang mga duplicate gilaktawan).

**Case 2: Nawala ang tibuok server**
1. Paghimo og bag-ong server pinaagi sa pagsunod sa Part 3 **Steps 1 to 6** (parehas nga port, parehas nga ngalan sa database ug user).
2. I-copy ang program folder gikan sa `dtr.zip` ngadto sa `C:\xampp\apps\dtr`.
3. Ibalik ang gitipigan nimo nga **`config.php`** (ang **parehas nga secret** aron ma-decrypt gihapon ang mga Comm Key). Usba ang database password sa sulod niini kung nausab.
4. I-restore ang database (Case 1, step 3 ikaduhang linya).
5. I-restore ang `storage\branding\` kung natipigan nimo. Kung wala, i-upload pag-usab ang logo sa Settings.
6. Buhata pag-usab ang firewall rule (Step 9) ug ang mga scheduled task (Part 3 Step 13 ug Part 8.3).
7. Sync all devices.

**Case 3: Usa ra ka sayop nga usab ang nahimo (pananglitan, usa ka employee gi-set nga inactive sa sayop)**
Ayuha kini sa application. **Ayaw** i-restore ang tibuok database tungod sa gamay nga sayop.

### 8.5 Unsa ang gihimo sa mga terminal alang nimo
Ang mga terminal nagtipig og bag-ong mga punch sa ilang kaugalingong memory. Kung mawala nimo ang usa o duha ka adlaw nga mga usab sa database, ang **sync** makabalik sa mga punch. **Ayaw** limpyohi ang log sa terminal gawas kung sigurado ka nga luwas nga natipigan ang data sa sistema.

---

## 9. Maintenance, monitoring ug security

### 9.1 Adlaw-adlaw (2 minutos)
- [ ] Ablihi ang **Dashboard**: ang tanang device ba **online**? Ang "Punches today" ba labaw sa zero sa adlaw nga naay trabaho?
- [ ] Ablihi ang **Sync history**: walay pula nga error.

### 9.2 Matag semana (10 minutos)
- [ ] **Devices → Recent device errors** walay sulod o naay klaro nga rason.
- [ ] Naa ang backup file sa miaging gabii ug **dili walay sulod**.
- [ ] Ang mga Windows update dili maghulat nga mo-reboot sa server sa tunga sa adlaw.

### 9.3 Matag bulan (30 minutos)
- [ ] Disk space (pabilini nga 20% ang libre) sa `C:` ug sa backup drive.
- [ ] I-check ang **terminal clocks** batok sa masaligan nga orasan. Ayuha ang bisan unsang drift.
- [ ] Tan-awa ang **Needs review** sa dili pa mo-print ang HR.
- [ ] I-check ang gidak-on sa Apache error log (tan-awa ang 9.5).
- [ ] Tan-awa ang **Recent activity** sa **Users** ug ang **audit_events** kung naay katingad-an.

### 9.4 Matag 3 ka bulan
- [ ] **Restore test** gikan sa backup sa extra nga PC.
- [ ] Access hygiene checklist (Part 6.9).
- [ ] I-update ang XAMPP/PHP ngadto sa gisuportahan nga 8.x nga release (mag-backup una).
- [ ] Usba ang mga database password kung nausab ang mga staff.

### 9.5 Asa ang mga log

| Log | Lokasyon | Gamit |
|---|---|---|
| Mga error sa application | `C:\xampp\apache\logs\error.log`. Ang mga linya nga nagsugod sa **`[dtr]`** nagpakita sa tinuod nga problema kung ang page nag-ingon og "Something went wrong" | Unang lugar nga tan-awon |
| Web server access | `C:\xampp\apache\logs\access.log` | Kinsa ang nag-abli og unsa |
| Sync history | Sa app: **Sync history**, ug **Devices → Recent device errors** | Mga problema sa terminal |
| Web Clock log | Sa app: **Web clock → Recent activity** | Matag sulay, uban ang address ug browser |
| Audit diary | Sa app: **Users → Recent activity**; table `audit_events`; table `dtr_audit` alang sa mga correction | Kinsa ang nag-usab og unsa |
| MySQL log | `C:\xampp\mysql\data\mysql_error.log` | Problema sa database server |

**Basaha ang katapusang mga linya:** sa Notepad ablihi ang log, pindota ang **Ctrl+End**. O sa PowerShell:
`Get-Content C:\xampp\apache\logs\error.log -Tail 50`

> Dagko nga mga log: kung ang `error.log` molapas sa mga 100 MB, i-stop ang Apache, i-rename ang file ngadto sa `error_old.log`, i-start ang Apache (mohimo kini og bag-o).

### 9.6 Security checklist
**Network**
- [ ] Ang sistema naa sa **office network lang**. **Ayaw gayod** i-forward ang port 8081 o 4370 gikan sa internet.
- [ ] Ang firewall rule alang sa 8081 limitado sa **Domain ug Private** nga mga profile.
- [ ] Ang MySQL (3306) **dili** maabot gikan sa ubang mga PC.
- [ ] Ang mga terminal naa sa pribadong IP address ug naay **Comm Key** kung mahimo.

**Server**
- [ ] Ang `public\` lang ang DocumentRoot. Ang `config\`, `src\`, `storage\` **dili** maablihan sa browser (test: sa browser sulayi ang `http://server:8081/config/config.php` ug `http://server:8081/src/` - parehas kinahanglan mohatag og error sama sa *Not Found*, dili gayod ang imong mga setting).
- [ ] Ang `config\config.php` mabasa lang sa Administrators ug sa Apache account.
- [ ] Ang `debug` kay `false`.
- [ ] Ang MySQL `root` naay password. Ang `dtr_user` naay katungod sa `dtr_system` lang.
- [ ] Na-apply na ang mga update sa Windows ug XAMPP.
- [ ] Luwas ug naka-lock ang server PC sa pisikal nga paagi.

**Application**
- [ ] Giusab na ang password sa unang admin.
- [ ] Ang mga tawo naay **pinakaubos nga role** nga mogana.
- [ ] Ang mga employee account gigamit alang sa mga staff (dili Viewer o Admin).
- [ ] Mga Web Clock PIN: gipulihan na ang mga temporaryo; giimbestigahan ang mga ID nga na-lock.
- [ ] Gisulayan ang mga backup.

**Unsa ang gihimo sa programa alang nimo:** ang mga password gi-hash; ang login mo-lock human sa balik-balik nga mga kapakyasan; ang session cookies kay `HttpOnly` ug `SameSite`; ang matag form naay CSRF token; ang tanang database query migamit og prepared statements; ang output gi-escape; ang estrikto nga Content-Security-Policy mobabag sa gisulod nga mga script; ang mga Comm Key naka-encrypt; ang mga device kinahanglan naay pribadong address; ug ang importante nga mga aksyon gisulat sa audit diary.

**Unsa ang dili niya mahimo (magmatinud-anon sa management):**
- Ang plain `http://` sa LAN nagpadala sa mga password ug PIN nga **walay encryption**. Alang sa mas taas nga seguridad, i-enable ang **HTTPS** sa Apache gamit ang certificate (ang self-signed o internal CA certificate okay ra para sa LAN).
- Ang Web Clock PIN nagpamatuod kung **kinsa ang nag-type**, dili kung **asa siya**. Bisan kinsa sa office network nga nakaila sa PIN makapa-punch alang sa maong tawo. Limitahi ang `allowed_networks` sa wired/office subnet kung importante kini.
- Ang terminal protocol **walay command nga mo-add og record** sa terminal. Ang mga Web Clock punch naa lang sa kini nga sistema. Aron ibalhin kini sa ubang ZK software, gamita ang **Attendance → Export .dat**.

### 9.7 Ang oras importante kaayo
Ang sayop nga orasan nagdala og sayop nga DTR. Pabilini nga **tulo ka orasan** ang magkasabot: ang **Windows clock sa server**, ang **clock sa mga terminal**, ug ang `app.timezone` sa `config.php`. I-on ang Windows time sync (*Settings → Time & language → Date & time → Sync now*) ug itandi ang mga terminal niini matag bulan.

---

## 10. Kasagarang buhat sa administrator (lakang-lakang)

### 10.1 Pagdugang og bag-ong terminal
1. Hatagi ang terminal og **fixed IP** (dili mausab nga IP address), i-set ang **date/time** niini, ug ipabilin ang port 4370.
2. Gikan sa server: `ping <ip>` ug `Test-NetConnection <ip> -Port 4370`.
3. **Devices → + Add device**: ngalan, IP, port, Comm Key. I-save.
4. **Test connection**, dayon **Sync logs**.
5. I-link ang mga empleyado: **Devices → Users** → i-tick ang mga tawo → **Create employees from device users** (tan-awa ang pagbahin sa ngalan: manghunahuna kini nga "katapusang pulong = apelyido"). O i-link ang mga naa nang empleyado sa ilang mga panid.

### 10.2 Pulihan ang nadaot nga terminal (parehas nga IP)
1. Kung mahimo, **Sync logs** una gikan sa daan. Dayon i-note ang mga user ID niini.
2. Hatagi ang bag-ong terminal og **parehas nga IP** ug mga setting.
3. I-enrol pag-usab ang mga fingerprint sa bag-ong terminal gamit ang **parehas nga user ID** (ang Device ID). O gamita ang **Employees → Link / Enroll** aron ipadala ang mga ngalan.
4. **Test connection** sa app. Molihok gihapon ang mga link kay base kini sa user ID.

### 10.3 Pagtangtang og daan nga terminal
**Devices → Remove**, i-type ang ngalan sa device. Ang tanang punch nga na-download na magpabilin ug makita gihapon sa mga DTR.

### 10.4 Pagdugang og daghang empleyado
- Gikan sa spreadsheet: **Employees → Bulk import (CSV)** (i-download ang template, pun-a, i-upload, **review**, kumpirmaha).
- Gikan sa user file sa terminal: **Employees → Bulk import device users (.dat)** (preview, **Confirm** o **Cancel**; ngalan, device user ID, role ug slot ra ang basahon).
- Gikan sa ZKTime: **Employees → Import from ZKTime (.mdb)**.

### 10.5 Pag-link o pag-enrol og daghang empleyado sa terminal
**Employees** → i-tick ang mga tawo (o **Select all shown**) → **Link / Enroll selected on a device** → pilia ang device → i-tick ang *also create/update users on the device* kung kinahanglan → kumpirmaha. Ang mga gilaktawan ug mga error gilista uban ang rason.

### 10.6 Ayohon ang empleyado nga ang iyang mga punch nagpakita og "(not linked)"
1. **Attendance**: i-note ang **Device user ID**.
2. Ablihi kanang empleyado → device section → **Link** ang user ID sa saktong device.
3. I-reload ang DTR.

### 10.7 Pag-reload sa daan nga mga bulan
Ang DTR nagbasa gikan sa database, mao nga ang bisan unsang bulan nga na-download na magamit. Para sa bulan nga wala pa na-download, pindota ang **Sync devices now**. Ang mga naa pa sa terminal ra ang makuha. Para sa mas daan nga mga file gamita ang **Import .dat** (Admin) o ang **.mdb** import.

### 10.8 Paghatag og Web Clock PIN
1. **Web clock** (menu).
2. I-tick ang mga empleyado → **Generate temporary PINs for ticked employees**.
3. I-print ang lista (makita **kausa** ra).
4. Ihatag ang matag PIN nga pribado. Kinahanglan nga ilisan kini sa staff sa unang paggamit.
5. Aron i-unlock o i-reset ang usa ka tawo: ablihi ang empleyado → **Web clock-in** section.

### 10.9 Paghatag sa supervisor og 24-oras nga access
**Supervisors** → **Manage** sa supervisor → i-tick ang iyang kinahanglan → i-save ang grant. Mohunong kini sa kaugalingon human sa 24 ka oras; ang **End it now** mohunong niini nga mas sayo.

### 10.10 Pag-usab sa ngalan o logo sa kompanya
**Settings** → usba → **Save**. Kung dili ma-save ang logo, himoa nga writable (mahimong sulatan) ang `storage\branding` (Part 11, "Cannot save logo").

### 10.11 Pag-usab sa default nga oras sa opisina o grace period
1. Ablihi ang `config\config.php`.
2. Usba ang `am_start`, `am_end`, `pm_start`, `pm_end`, o `grace_minutes` ilalom sa `'dtr'`.
3. I-save ug i-reload. Para sa piho nga grupo, mas maayo nga maghimo og **shift**.

### 10.12 Pagbalhin sa sistema ngadto sa bag-ong server
1. Sa daang server: himoa ang **database backup** ug kopyaha ang `config.php` ug `storage\branding\`.
2. Sa bag-ong server: Part 3 Steps 1 hangtod 6.
3. I-restore (Part 8.4, Case 2).
4. Hatagi ang bag-ong server sa **IP sa daang server** (o usba ang IP sa matag PC ug bookmark).
5. Himoa pag-usab ang mga scheduled task ug ang firewall rule.
6. Mag-sync ug sulayi ang usa ka DTR.

### 10.13 Pagdumala sa staff nga mihawa na
**Employees**: ablihi → i-set nga **inactive**. **Users**: **Deactivate** ang ilang account. Ang ilang mga punch ug kanhing mga DTR magpabilin. Kung naa pa sila sa terminal, ang Admin makatangtang unya kanila gikan sa device (**Devices → Users**); mag-sync una ang sistema aron walay punch nga mawala.

### 10.14 Pag-print para sa daghang tawo
**DTR → Bulk print**: i-filter pinaagi sa Department/Office, Employment status ug ngalan, o i-tick ang mga tawo, pilia ang papel ug layout. Aktibo nga mga empleyado ra ang apil.

### 10.15 Pagpadagan sa built-in nga diagnostics
```
cd C:\xampp\apps\dtr
php bin\diagnose.php 192.168.1.201
```
Ipakita niini kung unsa gyud ang tubag sa terminal. (Idugang ang port ug Comm Key kung lahi: `php bin\diagnose.php 192.168.1.201 4370 <commkey>`.) Ipadala ang output sa support kung wala gihapon motubag ang terminal.

### 10.16 Pagpadagan sa self-tests (human sa upgrade)
```
cd C:\xampp\apps\dtr
php tests\run.php
```
Kinahanglan mo-human kini sa **ALL ... CHECKS PASSED**. (Ang pipila ka PDF check nagkinahanglan sa `pdftotext` tool; kung wala kini, mahimong malaktawan kadtong pipila ka check.)

---

## 11. Troubleshooting ug pag-ayo sa mga error

### 11.1 Unsaon paghunahuna sa usa ka problema
1. **Unsa gyud ang nakita sa user?** Kuhaa ang **eksaktong mensahe** ug ang **oras**.
2. **Kinsa ang naapektuhan?** Usa ka tawo, usa ka terminal, o tanan?
3. **Unsa ang bag-o lang nausab?** Update, reboot, bag-ong PC, pag-ilis sa IP, brownout.
4. **Tan-awa ang mga log** (Part 9.5). Pangitaa ang `[dtr]` sa Apache error log.
5. **Usba ang usa ka butang matag higayon** ug sulayi.

### 11.2 Mga problema sa web server ug mga panid

| Symptom (timailhan) | Posibleng hinungdan | Fix (pag-ayo) |
|---|---|---|
| Dili mo-green ang Apache | Gigamit na ang port, o sayop nga type sa `httpd-vhosts.conf` | Ang `C:\xampp\apache\bin\httpd.exe -t` mopakita sa sayop nga linya. Sirhi ang Skype/IIS/VMware nga naggamit og mga port; i-click ang **Netstat** sa XAMPP. |
| Dili mo-work ang `localhost:8081` pero mo-work ang `localhost` | Nawala ang vhost block, naka-comment ang `Include` nga linya, wala ma-restart ang Apache | Part 3 Step 4 |
| Mo-work sa server, pero dili sa ubang PC | Sayop nga port ang firewall rule, o nawala ang `:8081` sa address | Part 3 Step 9 |
| "Configuration file not found" (wala makita ang configuration file) | Nawala ang `config.php` | Part 3 Step 7 |
| "Something went wrong. The error was logged." (Naay nasayop. Na-log na ang error.) | Bisan unsang error sa server | Basaha ang katapusang `[dtr]` nga linya sa `error.log` |
| Blank nga panid o "Class Normalizer not found" | Naka-off ang `intl` | I-enable ang `extension=intl`; i-restart ang Apache |
| "could not find driver" | Naka-off ang `pdo_mysql` | I-enable kini; i-restart ang Apache |
| `sodium_` function error kung mag-save og Comm Key | Naka-off ang `sodium` | I-enable ang `extension=sodium` (o gamita ang mas bag-ong XAMPP) |
| `PHP Warning: Module "openssl" is already loaded` | Duha ka `extension=openssl` sa php.ini | Dili makadaot; butangi og `;` ang usa |
| "Security token missing or expired" (nawala o expired na ang security token) | Dugay na kaayong bukas ang panid, o gi-block ang cookies | I-reload ang panid; susiha ang cookies sa browser |
| "Upload larger than the server allows" (mas dako ang gi-upload kaysa gitugot sa server) | Mga limit sa PHP | Taasa ang `upload_max_filesize` ug `post_max_size`; i-restart ang Apache |
| Human ma-restart ang PC wala nay molihok | Wala na-set nga mo-start ang mga service | XAMPP Control Panel: i-tick ang **Service** para sa Apache ug MySQL |
| `Unknown column ...` o "table ... doesn't exist" | Gikopya na ang bag-ong mga file pero wala pa na-upgrade | Padagana ang `php bin\install.php`, papasa una ang `storage\schema.version` kung kinahanglan |
| Nawala ang ganda sa layout / plain nga panid | Daang browser cache | **Ctrl + F5** |
| Dili ma-save ang logo | Dili writable ang `storage\branding` | Hatagi ang Apache service account og **Modify** permission sa `C:\xampp\apps\dtr\storage` |

### 11.3 Mga problema sa database

| Symptom (timailhan) | Posibleng hinungdan | Fix (pag-ayo) |
|---|---|---|
| "Access denied for user 'dtr_user'" | Sayop nga password sa `config.php` | Himoa nga parehas ang `db.password` sa Step 6 (walay space o sobra nga quotes). Aron i-reset: `ALTER USER 'dtr_user'@'localhost' IDENTIFIED BY 'NewPassword';` dayon usba ang `config.php` |
| "Can't connect to MySQL server" | Nahunong ang MySQL | I-start ang MySQL sa XAMPP; susiha ang `mysql_error.log` |
| Dili mo-start ang MySQL human sa brownout | Nadaot ang mga table file | Susiha ang `mysql_error.log`. I-restore gikan sa backup (Part 8.4). Ang XAMPP naghimo usab og `mysql\backup` nga folder aron makatabang sa pag-recover. Tawag og espesyalista una ka magtangtang og bisan unsang file sa `mysql\data`. |
| "Too many connections" | Daghang task nga sabay-sabay | I-restart ang MySQL; siguroha nga usa ra ang sync nga nagdagan |
| Puno ang disk | Mga backup o log | Papasa ang daang mga backup/log; ibalhin sa lain ang mga backup |

### 11.4 Mga problema sa terminal ug sync

| Message / symptom (mensahe / timailhan) | Meaning (buot ipasabot) | Fix (pag-ayo) |
|---|---|---|
| *Cannot reach ip:4370* | Sayop nga IP, patay ang terminal, kable, lahi nga subnet/VLAN, firewall | `ping`; `Test-NetConnection <ip> -Port 4370`; susiha ang kable ug IP sa terminal; parehas nga subnet sa server |
| *rejected the Comm Key* | Dili parehas ang key | Ang **Menu → Comm → Security** sa terminal nagpakita sa key; usba ang device sa app (`0` kung walay key) |
| *did not answer (timeout)* | Busy ang network/terminal, o naay lain nga programa nga konektado (ZKTime/BioTime) | Sirhi ang laing programa; i-restart ang terminal; taasa ang `devices.default_timeout`; padagana ang `php bin\diagnose.php <ip>` |
| *Not a ZKTeco TCP frame* | Ang port iya sa lain nga butang | Gamita ang tinuod nga port sa terminal |
| *Only LAN addresses are accepted* | Public ang IP | Gamita ang private nga address (192.168.x.x, 10.x.x.x, 172.16-31.x.x) o i-set ang `allow_public_ip` (dili girekomendar) |
| Ang sync nag-ingon og **0 new** pero angay naay dugang | Na-download na tanan, o sayop ang orasan sa terminal | Itandi ang record counts sa **Test connection** screen sa kaugalingong count sa terminal |
| Dili gyud modagan ang scheduled sync | Sayop ang setup sa Task Scheduler | Susiha pag-usab: program `php.exe`, argument `...\bin\sync.php`, Start in `C:\xampp\apps\dtr`, **Run whether user is logged on or not**; tan-awa ang **History** tab sa task |
| Offline ang mga terminal sa Dashboard | Napakyas ang katapusang sync | **Test connection** sa matag usa; ayoha ang hinungdan; mo-green ang tuldok human sa malampusong sync |
| Ang mga punch nagpakita og "(not linked)" | Wala ma-link ang User ID sa empleyado | Part 10.6 |
| Sayop og pila ka oras ang oras sa DTR | Sayop ang orasan sa terminal o ang `app.timezone` | Ayoha ang orasan sa terminal ug/o `app.timezone`; ang **bag-ong** mga punch mahimong saktong |

### 11.5 Mga problema sa Web Clock

| Symptom (timailhan) | Cause (hinungdan) | Fix (pag-ayo) |
|---|---|---|
| "Only available from the office network" (magamit ra gikan sa network sa opisina) | Naka-mobile data ang telepono o naka-Wi-Fi sa gawas sa `allowed_networks` | Konekta sa Wi-Fi sa opisina, o idugang ang range sa `config.php` |
| "ID or PIN is not correct" (sayop ang ID o PIN) | Sayop sa type, walay PIN, naka-lock, o naka-off ang feature para sa tawo | **Web clock** nga panid: susiha ang status, **Unlock**, o paghimo og bag-ong temporary PIN |
| Daghang kapakyasan gikan sa usa ka address | Naay nanag-an-an sa mga PIN | Gi-block ang address sulod sa 10 minutos. Tan-awa ang **Recent activity** para sa address/browser |
| Dili mo-work ang `/clock` nga short link | Dili gitugotan ang `.htaccess` | Sa vhost block siguroha nga naa ang `AllowOverride All`; kung dili, gamita ang `/index.php?p=clock` |
| Hingpit nga patay ang Web Clock | Ang `web_clock.enabled` kay `false` | I-set sa `true` |

### 11.6 Mga problema sa access ug account

| Symptom (timailhan) | Cause (hinungdan) | Fix (pag-ayo) |
|---|---|---|
| Ang user nag-ingon og "Invalid username or password" | Sayop sa type, caps lock, o na-lock human sa 5 ka sulay | Hulata og 15 minutos, o i-reset ang password (6.4), o limpyohi ang lock (6.5) |
| Nawala ang usa ka menu item | Wala apila sa role | Susiha ang role (Part 6.1) |
| 403 / "Forbidden" | Dili tugotan ang role | Normal ra kini; kumpirmaha nga sakto ang role |
| Walay makita ang Supervisor | Walay assignment | **Supervisors → Manage**, i-assign ang mga tawo/department |
| Ang account sa empleyado makaabli og ubang panid | **Dili angay mahitabo** (403). Kung mahitabo, i-report dayon | Kumpirmaha nga ang role kay *Employee* ug i-note ang URL |
| Walay makasulod | Na-lock tanan o inactive ang mga account | Gamita ang `php bin\create_user.php` (Part 6.8) |

### 11.7 Mga problema sa DTR ug pag-print

| Symptom (timailhan) | Cause (hinungdan) | Fix (pag-ayo) |
|---|---|---|
| Ang usa ka adlaw nagpakita og **Incomplete** | Nawala ang gikinahanglan nga punch | **Needs review → Fill in** uban ang rason |
| Duha ka punch sa usa ka column | Sobra sa 15 minutos ang gilay-on (gipabilin ang duha) | Normal ra kini; ayoha sa kamot kung sayop |
| Ang overnight shift nagpakita sa oras sa "sayop" nga adlaw | Gi-file ilalom sa adlaw nga **nagsugod** ang shift (ang +1 nagpaila sa sunod buntag) | Normal ra kini |
| Sayop ang layout sa PDF | Print scaling | Gamita ang Letter o Legal, 100%, walay headers/footers |
| Napakyas ang "Accomplishment entries" check | Wala masakop sa mga accomplishment group ang mga petsa | Susiha ang mga **DAR** group, period ug assignee |
| Gi-refuse ang pagpapas sa Department | Gigamit pa kini sa mga DAR group | Ibalhin o papasa una ang mga DAR group |

### 11.8 Kung kinahanglan na gyud ka mohangyo og tabang
Tipuna kini **una** ka mosulat:
1. Ang eksaktong text sa error ug ang oras.
2. Ang katapusang 20 ka linya sa `error.log` (mga `[dtr]` nga linya).
3. Ang output sa `php bin\diagnose.php <terminal ip>` para sa mga problema sa terminal.
4. Screenshot sa **Sync history** ug **Devices → Recent device errors**.
5. Unsa ang nausab sa wala pa kini madaot.
**Ayaw** ipadala ang mga password o ang `config.php`.

---

## 12. Pag-upgrade ngadto sa bag-ong version

1. **Pag-backup una sa database** (Part 8.2) ug kopyaha ang `config\config.php`.
2. Pahibaloa ang mga user nga adunay mubo nga paghunong (usa o duha ka minuto).
3. Kopyaha ang sulod sa **bag-ong** `dtr` folder ibabaw sa `C:\xampp\apps\dtr`.
   **Ayaw i-overwrite ang imong naa nang `config\config.php`.**
4. Ablihi ang XAMPP Shell:
   ```
   cd C:\xampp\apps\dtr
   php bin\install.php
   ```
   Makita nimo ang `Tables are ready.` ug basin pipila ka linya nga nagsugod sa `Upgraded:`; unya ang `Users already exist; no administrator created.` Walay madelete. Luwas nga balikon.
5. Opsyonal: itandi ang imong `config.php` sa bag-ong `config.sample.php`. Kopyaha ang bisan unsang bag-ong block nga gusto nimong usbon (ang mga bag-ong setting adunay luwas nga default).
6. I-hard-refresh ang mga browser (**Ctrl + F5**) aron ma-load ang bag-ong styles.
7. Padagana ang self-tests (10.16) ug ablihi ang Dashboard, usa ka DTR ug usa ka PDF.
8. Kung naay sayop, i-**restore** ang backup ug ang daan nga mga file (Part 8.4).

> Ang programa mismo mag-upgrade usab sa iyang mga table kausa, sa unang panid human sa update. Kung ikaw mismo ang mopadagan sa `bin\install.php`, makita nimo kini ug mahitabo dayon.

---

## 13. Dali nga reference

### 13.1 Mga command (XAMPP Shell, folder `C:\xampp\apps\dtr`)

| Buhat | Command |
|---|---|
| Susiha ang PHP version | `php -v` |
| Ilista ang PHP extensions | `php -m` |
| Sulayi ang Apache config | `C:\xampp\apache\bin\httpd.exe -t` |
| Paghimo / pag-upgrade sa mga table | `php bin\install.php` |
| Unang administrator | `php bin\install.php admin "Password"` |
| Emergency user | `php bin\create_user.php <user> "<password 10+>" <super_admin\|admin\|hr\|viewer> "<Full name>"` |
| I-download dayon ang mga punch | `php bin\sync.php` |
| Sulayi ang usa ka terminal | `php bin\diagnose.php <ip> [port] [commkey]` |
| Self-tests | `php tests\run.php` |
| Paghimo og sekreto nga code | `php -r "echo bin2hex(random_bytes(32));"` |
| Backup | `mysqldump.exe -u dtr_user -p --single-transaction dtr_system > file.sql` |
| Restore | `mysql -u dtr_user -p dtr_system < file.sql` |
| Susiha ang port sa terminal | `powershell -command "Test-NetConnection <ip> -Port 4370"` |
| Tan-awa ang katapusang linya sa log | `Get-Content C:\xampp\apache\logs\error.log -Tail 50` |

### 13.2 Importanteng mga path

| Unsa | Path |
|---|---|
| Programa | `C:\xampp\apps\dtr` |
| Web root | `C:\xampp\apps\dtr\public` |
| Mga setting | `C:\xampp\apps\dtr\config\config.php` |
| Logo ug mga upload | `C:\xampp\apps\dtr\storage` |
| Apache config | `C:\xampp\apache\conf\extra\httpd-vhosts.conf` |
| PHP config | `C:\xampp\php\php.ini` |
| Apache error log | `C:\xampp\apache\logs\error.log` |
| MySQL error log | `C:\xampp\mysql\data\mysql_error.log` |
| Mga backup | `D:\Backups\DTR` (ikaw ang mopili) |

### 13.3 Mga panid ug kinsa ang mahimong moabli niini (mubo)

| Panid | Super Admin | Admin | HR | Supervisor | Viewer | Employee |
|---|---|---|---|---|---|---|
| Dashboard | ✔ | ✔ | ✔ | ✔ | ✔ | iya ra |
| Employees | ✔ | ✔ | edit (dili makadugang) | tan-awon ang team | tan-awon | - |
| Departments | ✔ | ✔ | ✔ | - | - | - |
| Attendance | ✔ | ✔ | ✔ | tan-awon ang team | - | - |
| DTR | ✔ | ✔ | ✔ | kung gihatagan | tan-awon | iya ra |
| Needs review | ✔ | ✔ | ✔ | tan-awon (edit kung gihatagan) | - | - |
| Shifts | ✔ | ✔ | ✔ | tan-awon | - | - |
| DAR | ✔ | ✔ | ✔ | - | - | - |
| Supervisors | ✔ | ✔ | ✔ | - | - | - |
| Devices, Sync history | ✔ | ✔ | - | - | - | - |
| Web clock admin | ✔ | kung gihatagan | kung gihatagan | - | - | - |
| Users | ✔ | ✔ | - | - | - | - |
| Settings | ✔ | ✔ | - | - | - | - |

### 13.4 Glossary sa simple nga pulong para sa IT

| Pulong | Kahulugan |
|---|---|
| **Apache** | Programa nga web server |
| **vhost** | Usa ka lagda nga nag-ingon nga "sa kini nga port, ipakita kini nga folder" |
| **CIDR** | Mubo nga paagi sa pagsulat sa usa ka range sa mga network address, sama sa `192.168.1.0/24` |
| **Comm Key** | Ang communication password sa terminal |
| **CSRF token** | Tinago nga code sa matag form nga nagpamatuod nga ang request gikan sa tinuod nga panid |
| **CSP** | Usa ka lagda sa browser nga nagbabag sa mga script nga wala tuyoa sa programa |
| **Hash** | Usa ka one-way nga pagbaligtad sa password; dili na kini mabalik sa original |
| **Dump / mysqldump** | Usa ka text nga kopya sa tibuok database |
| **Snapshot** | Usa ka na-save nga kahimtang sa virtual machine (dili kini backup) |
| **Sync** | Pag-download sa mga bag-ong punch gikan sa mga terminal |

*Tapos na ang Giya para sa IT Administrator.*
