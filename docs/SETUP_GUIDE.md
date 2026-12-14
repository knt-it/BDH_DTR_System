# DTR System - Step-by-Step Setup Guide

**For:** desktop support / IT staff with basic Windows skills. No programming needed.
**Time needed:** about 1 to 1.5 hours for the first install.
**Layout:** the server is built so that **several web applications can live side by side**. Every application gets its own folder under `C:\xampp\apps\` and its own port number. The DTR system uses **port 8081**: `http://<server address>:8081/`.
**Result:** a working Daily Time Record system that collects punches from the ZKTeco WL20 and K30 terminals and prints DTR forms.

> **How to use this guide:** do the parts in order (A to L; Part N is for later). Each step tells you what to do and **what you should see**. If you do not see it, stop and go to Part M (Troubleshooting) before continuing. Text in `grey code boxes` is typed or pasted exactly as shown.

---

## What is what (read once)

| Piece | What it does | Where it lives |
|---|---|---|
| **Server PC** | The computer that runs the system 24/7 (can be an ordinary office PC) | Your office |
| **XAMPP** | A free package that installs the web server (Apache), the database (MySQL/MariaDB) and PHP in one go | On the server PC |
| **DTR system files** | The program itself (the folder from `dtr.zip`) | `C:\xampp\apps\dtr` |
| **Apps folder and ports** | One folder and one port per application, so a future second system never clashes with this one | `C:\xampp\apps\...` and ports `8081`, `8082`, ... |
| **Terminals (WL20, K30)** | The fingerprint machines. The system *asks them over the network* for the punches | On the office network |
| **Browsers on other PCs** | HR staff open the system in Chrome/Edge | Any PC on the network |

## Before you start - checklist

Tick every box before Part A.

- [ ] Server PC: Windows 10 or 11 (64-bit), 4 GB RAM or more, 5 GB free disk, you can log in as **Administrator**.
- [ ] The server PC and both terminals are connected to the **same office network** (same router/switch).
- [ ] The file **`dtr.zip`** (the system files).
- [ ] If the server is a **virtual machine**: its network adapter is set to **Bridged** (so it has its own address on the office network), and you know how to take a snapshot.
- [ ] The **XAMPP installer** for Windows with **PHP 8.1 or newer** - download from <https://www.apachefriends.org> (pick the newest 8.x version).
- [ ] You can physically reach both terminals and know how to open their menu (the person who administers the terminals can help).
- [ ] If the terminals have a **Comm Key** (communication password), you know it. If not, it is probably `0` (none).

---

## Part A - Plan the network addresses (10 minutes)

The server must always find the terminals, so **every device needs a fixed IP address that never changes**.

Ask your network person (or look at your router) for three **free** addresses in the office range. Write them here:

| Device | Example | Your value |
|---|---|---|
| Server PC | `192.168.1.50` | ______________ |
| WL20 terminal | `192.168.1.201` | ______________ |
| K30 terminal | `192.168.1.202` | ______________ |
| Subnet mask (same for all) | `255.255.255.0` | ______________ |
| Gateway / router | `192.168.1.1` | ______________ |

> The first three numbers (`192.168.1.`) must be the **same** for all three devices. Do not pick an address that another device already uses (ask the router admin to *reserve* these three so nobody else gets them).

**Fix the server PC's address too:** Windows *Settings -> Network & Internet -> (Ethernet or Wi-Fi) -> Properties -> IP assignment -> Edit -> Manual*, turn on IPv4 and enter the server address, mask and gateway. (Skip this if your router already reserves the address for this PC.)

**Check:** open *Command Prompt* and type `ipconfig`. The "IPv4 Address" must be the one you chose.

**Application ports.** Each web application on this server gets its own port number. Keep this table up to date and write down every new application here:

| Application | Port | Folder |
|---|---|---|
| DTR system | `8081` | `C:\xampp\apps\dtr` |
| (next application) | `8082` | `C:\xampp\apps\...` |
| (next application) | `8083` | `C:\xampp\apps\...` |

Port `80` stays with XAMPP's own start page and phpMyAdmin.

---

## Part B - Install XAMPP (10 minutes)

1. Run the XAMPP installer. If Windows warns about *User Account Control*, click **Yes**.
2. Keep the default components (Apache, MySQL, PHP are required). Install to **`C:\xampp`** (do not use "Program Files").
3. Finish the installer and open the **XAMPP Control Panel**.
4. Click **Start** next to **Apache** and next to **MySQL**. Both names turn **green**.
   - If Apache shows an error about port 80 or 443 being in use (often Skype, IIS, or VMware), close that program, or ask for help (see Part M).
5. Tick the small **"Service"** box (the red X) next to Apache and next to MySQL so they start automatically when the PC starts. Click **Yes** to confirm. Then **Stop** and **Start** them again.

**Check:** open a browser and go to `http://localhost/` - you should see the XAMPP welcome page. This page stays on port 80; the DTR system will use its own port (Part C).

> **Virtual machine tip:** take a snapshot now and name it `XAMPP installed`. If anything goes wrong later you can return to this clean point and repeat from Part C. After you restore any snapshot, check that Windows shows the correct date and time (*Settings -> Time & language -> Date & time -> Sync now*): the system stamps web clock punches with this PC's clock.

---

## Part C - Copy the system files and give the DTR system its own port (15 minutes)

### C1. Copy the files
1. Right-click **`dtr.zip` -> Extract All...** and extract to a temporary place.
2. In File Explorer create the folder **`C:\xampp\apps`** (right-click -> New -> Folder). All your web applications will live inside it.
3. Copy the extracted folder named **`dtr`** into **`C:\xampp\apps\`** so that this file exists:
   `C:\xampp\apps\dtr\public\index.php`

   > If you see `C:\xampp\apps\dtr\dtr\public\...` you copied one level too deep. Move the inner folder up.

### C2. Give the DTR system its own port (important for security and for adding more applications later)
Only the `public` folder of an application should be reachable from the network. The other folders hold the settings and the database passwords. A *virtual host* tells Apache: "on port 8081, show only this folder".

1. In the XAMPP Control Panel, on the **Apache** row click **Config -> Apache (httpd.conf)**. Notepad opens.
2. Press **Ctrl+F** and search for `httpd-vhosts`. You should find this line:
   ```
   Include conf/extra/httpd-vhosts.conf
   ```
   It must **not** start with a `#`. If it does, delete the `#`. Save and close Notepad.
3. Back in the XAMPP Control Panel click **Config -> Apache (httpd-vhosts.conf)**. Notepad opens a file that contains mostly example lines starting with `#`. Go to the **very end** of the file and paste this block:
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
   (Forward slashes `/`, keep the quotes. Do not change anything else in the file.)
4. **File -> Save**, close Notepad.
5. **Test the file before restarting:** in the XAMPP Control Panel click **Shell** and type
   ```
   C:\xampp\apache\bin\httpd.exe -t
   ```
   It must say **`Syntax OK`** (a warning about `ServerName` or `localhost` is harmless). If it shows an error with a line number, open the file again and compare with the block above.
6. In XAMPP, click **Stop** then **Start** on Apache.

**Check:** in the browser on this PC go to `http://localhost:8081/`. You should see an error like *"Configuration error: Configuration file not found..."*. **That is good** - it means the system is found and only needs its settings (Part F). `http://localhost/` still shows the XAMPP page and `http://localhost/phpmyadmin` still works.

> **Rule for the future:** the next application gets its own folder under `C:\xampp\apps\`, its own port (`8082`, ...), and its own block like the one above - see *Part N - Adding another web application*. Never change the DocumentRoot lines in `httpd.conf`.

---

## Part D - Switch on the PHP features the system needs (5 minutes)

> `php.ini` is shared by every application on this server. Switching these features on does no harm to other applications.

1. In XAMPP, on the **Apache** row click **Config -> PHP (php.ini)**. Notepad opens.
2. Press **Ctrl+F** and search for each word below. If the line starts with a semicolon `;`, **delete the semicolon** (that switches it on). If there is no semicolon, leave it alone.
   - `extension=intl`
   - `extension=sodium`
   - `extension=mbstring`
   - `extension=pdo_mysql`
   - `extension=zip` (optional)
   - `extension=openssl`
3. Press **Ctrl+F** and check `date.timezone`. Set it to: `date.timezone=Asia/Manila`
4. **File -> Save**. In XAMPP, **Stop** and **Start** Apache.

**Check the result** (this is the most useful test in the whole guide):
1. In the XAMPP Control Panel click **Shell** (right side). A black window opens.
2. Type this and press Enter:
   ```
   php -m
   ```
3. A long list appears. Confirm you can find all of these words in it: **intl, sodium, mbstring, pdo_mysql, openssl, zlib, iconv, ctype**.
4. Also type `php -v` - the first line must show **PHP 8.1** or higher.

If a word is missing, go back to step 2 for that word. (If `sodium` does not exist in your XAMPP list, see Part M.)

---

## Part E - Create the database (10 minutes)

All commands below are typed in the **XAMPP Shell** (black window from Part D).

1. Open the MySQL prompt (XAMPP's MySQL has no password for `root` at first, so just press Enter if asked for one):
   ```
   mysql -u root
   ```
   The prompt changes to `MariaDB [(none)]>`.
2. Paste these three lines **one at a time**, pressing Enter after each. **Replace `ChooseAStrongPassword` with a real password** (letters and numbers only, at least 10 characters; **write it down** - you need it in Part F; do not use a quote mark `'` in it):
   ```
   CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'dtr_user'@'localhost' IDENTIFIED BY 'ChooseAStrongPassword';
   GRANT ALL PRIVILEGES ON dtr_system.* TO 'dtr_user'@'localhost';
   ```
   Each should answer `Query OK`.
3. Leave the prompt:
   ```
   exit
   ```

> **One database and one database user per application.** The next application gets its own (for example `inventory_db` and `inventory_user`), so a mistake or a leaked password in one application cannot touch the others.

**Recommended (security):** give the database `root` account a password too, so nobody on the network can use it. Run: `mysqladmin -u root password "AnotherStrongPassword"` and write that password down as well. (From then on use `mysql -u root -p` and type it when asked.)

**Check:** `mysql -u dtr_user -p dtr_system` -> type the password -> you get the `MariaDB [dtr_system]>` prompt -> `exit`.

---

## Part F - Configure the system (10 minutes)

1. Open File Explorer at `C:\xampp\apps\dtr\config\`.
2. Copy `config.sample.php` and paste it in the same folder; rename the copy to **`config.php`**.
   > If you cannot see the ".php" ending: File Explorer -> *View* -> tick **File name extensions**.
3. Right-click `config.php` -> **Open with -> Notepad** (do **not** use Word).
4. Generate a secret code: in the XAMPP Shell type
   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```
   It prints a long string of letters and numbers. Select it with the mouse and press **Enter** (copies in the shell) or **right-click -> Mark/Copy**.
5. Edit these lines in `config.php`. **Keep the single quotes `' '` and the commas.** Only change what is between the quotes:

   | Find this line | Change to |
   |---|---|
   | `'timezone' => 'Asia/Manila',` | leave as is (must match the terminals' clocks) |
   | `'secret'   => 'CHANGE-ME-...',` | paste the long string from step 4 (every application needs **its own** secret) |
   | `'host'     => '127.0.0.1',` | leave as is |
   | `'name'     => 'dtr_system',` | leave as is |
   | `'user'     => 'dtr_user',` | leave as is |
   | `'password' => 'change-me',` | the password you chose in Part E |
   | `'agency_name'   => '',` | your office name, e.g. `'DEPARTMENT OF EXAMPLE'` (printed on the DTR; optional) |
   | `'regular_hours' => '8:00 AM - 5:00 PM',` | your official hours |

6. **Save** (Ctrl+S).

> The default office hours are in the same file (`am_start`, `am_end`, `pm_start`, `pm_end`): they apply to employees who have no shift assigned. Set them to your office hours. (Different schedules are set up later under **Shifts** in the menu.)

---

## Part G - Create the tables and the first administrator (2 minutes)

In the XAMPP Shell:

```
cd C:\xampp\apps\dtr
php bin\install.php admin "ChooseAnAdminPassword1"
```

(Replace the text in quotes with the password the administrator will use to log in; at least 10 characters.)

**You should see:**
```
Tables are ready.
Created administrator 'admin'
```

**Check:** open a browser, go to `http://localhost:8081/` - the **Sign in** page appears. Log in with username `admin` and the password you just chose. You see the **Dashboard**.

> If you see "Access denied for user" -> the database password in Part F does not match Part E. If you see "could not find driver" -> `pdo_mysql` is not enabled (Part D).

**First thing after logging in:** click your name (top right) -> change the password to one only the administrator knows.

> **Virtual machine tip:** take a second snapshot now, named `DTR installed`. It is the point to return to if the terminal setup in the next parts goes wrong.

---

## Part H - Let other PCs open the system, and start automatically (10 minutes)

### H1. Allow other computers through the Windows firewall
1. Start menu -> type **Windows Defender Firewall with Advanced Security** -> open it.
2. Left side: **Inbound Rules** -> right side: **New Rule...**
3. **Port** -> Next -> **TCP**, Specific local ports: `8081` -> Next -> **Allow the connection** -> Next -> tick **Domain** and **Private** (leave Public unticked) -> Next -> Name: `DTR web (8081)` -> Finish.

> Each future application needs its own rule for its own port (`8082`, ...). Port `80` stays closed to the network unless you want other people to see the XAMPP start page (you do not).

**Check:** on **another PC** in the office, open a browser and go to `http://192.168.1.50:8081/` (use *your* server address from Part A, and do not forget `:8081`). The Sign in page must appear.

> Tip: give staff an easy shortcut - put that address on their desktop/bookmarks. Do **not** open the system to the internet; it is meant for the office network only.

### H2. Make sure it starts after a reboot
You ticked "Service" for Apache and MySQL in Part B. **Test it once:** restart the server PC, wait 2 minutes, then open `http://192.168.1.50:8081/` from another PC. It should work without anyone logging in to Windows. (If not, set the PC to sign in automatically, or start XAMPP Control Panel at login.)

---

## Part I - Set up the two terminals (15 minutes each)

You do this on the **terminal itself**. Menu names differ slightly between models and firmware versions; the words below are the usual ones.

1. Press **M/OK** to open the menu (you may need an administrator fingerprint/password).
2. Go to **Comm.** (sometimes "Communication" or "COMM") -> **Ethernet**:
   - **IP Address:** the terminal's address from Part A (WL20 `192.168.1.201`, K30 `192.168.1.202`)
   - **Subnet Mask:** `255.255.255.0`
   - **Gateway:** your router (`192.168.1.1`)
   - **DHCP:** **OFF**
   - **TCP/Port:** `4370` (leave as is)
3. In **Comm.** find **Comm Key** / "Connect Key" / "Password". Set it to `0` (no key) **unless your office policy requires one** - if it does, write the number down for Part J.
4. Go to **System -> Date/Time** and set the **correct date and time**. The system saves punch times exactly as the terminal shows them, so a wrong clock means wrong DTRs.
5. Save and exit the menu. If asked, restart the terminal.
6. Cable: make sure the network cable is plugged in (a light blinks at the network socket).

**Check from the server PC** (XAMPP Shell or *Command Prompt*):
```
ping 192.168.1.201
```
You should get replies ("Reply from ..."). Then in *PowerShell*:
```
Test-NetConnection 192.168.1.201 -Port 4370
```
**`TcpTestSucceeded : True`** means the server can talk to the terminal. Repeat both tests for the K30 (`192.168.1.202`).

> If `ping` fails: wrong IP, wrong cable/switch, or different network. Do not continue until both tests pass for both terminals.

---

## Part J - Connect the terminals in the system and try it (20 minutes)

Use a browser on the server PC (`http://localhost:8081/`) and log in as `admin`.

### J1. Add each device
1. Top menu **Devices** -> **+ Add device**.
2. Fill in:

   | Field | WL20 | K30 |
   |---|---|---|
   | Name | `WL20 Main Entrance` (anything clear) | `K30 Annex` |
   | Model | WL20 | K30 |
   | IP address | `192.168.1.201` | `192.168.1.202` |
   | Port | `4370` | `4370` |
   | Protocol | TCP | TCP |
   | Timeout | `10` | `10` |
   | Comm Key | blank (or the key from Part I) | blank (or the key) |
3. Click **Save**.

### J2. Test the connection
On the Devices page click **Test connection** next to each device.

**You should see (green message):** `Connected. Serial ..., firmware ..., N user(s), N attendance record(s) on the device.`
The device status shows **online**. If you see a red message, read it - it explains what to fix (see Part M).

### J3. Download the punches
Click **Sync logs** next to each device. The first download can take a few minutes if the terminal holds many records.

**You should see:** `Sync complete: N record(s) on device, N new, 0 already stored.`
Click **Sync logs** again: it should say `0 new` - that proves duplicates are not created.

### J4. Add employees (choose one way)
**Way 1 - Quick, from the terminal's users:** Devices -> **Users** (next to a device) -> tick the people -> **Create employees from the selected device users**. Then open **Employees** and correct the names/position/department (the machine's names are only a guess, e.g. it assumes the last word is the surname).

**Way 2 - One by one:** Employees -> **+ Add employee** -> fill **Employee Device ID** (the User ID that is, or will be, entered on the terminal - numbers only), **Employee ID** (optional - your own ID number, may be left blank), Last name, First name, Position, Department -> **Save**. Then on the same page, under **Link / enrol on a device**:
- Pick the device, type the **device user ID** (the number the person uses on the terminal).
- **Untick** "create on the device" if the person already exists on the terminal.
- **Tick** it only for a **new** person. Afterwards the person must **enrol their fingerprint at the terminal** (Menu -> User Mgt -> choose the user -> Enroll FP). Fingerprints cannot be recorded from the web.
- Click **Link**.

### J5. Print the first DTR
1. Top menu **DTR** -> choose the employee, month and year -> **Show**.
2. Check the times in the table. Use **Review / correct** on a row if needed (a reason is required).
*To print many employees at once, open **Bulk print** on the same page: pick Department / Office and/or Employment Status, tick the employees (or **Print all N matching the filters**), then PDF / Print.*

3. Click **PDF / Print** (choose Letter or Legal / Long and "2 copies / sheet" or "1 copy / sheet"). Print at **100% / "Actual size"**.
4. Compare with your office's official DTR form.

### J4b. Link or enroll an employee from the Employees list, and export selected people
On **Employees**, the far-right buttons of each row (Super Admin and Admin): **Link / Enroll on a device** - pick the terminal, check the device user ID (it is filled with the Employee Device ID) and click **Link**; keep *also create / update this user on the device* ticked to create the person on the terminal. **Push name to device** - appears once the person is linked; pick the terminal and click **Push name** to send or correct only the name. To export only some people, tick their boxes and click **Export selected (CSV)**. In **Bulk import (CSV)** you may also choose a device (and fill the optional *Device User ID* column) to link everyone while importing; leave it empty to skip.

### J4c. How days worked are counted
A day with attendance in the morning *and* the afternoon is 1 day. Attendance in only one half (for example 8:00 and 12:00 only, or 13:00 and 17:00 only) is a **half day = 0.5**. The *Total days worked* on the DTR screen and the "Total: ... days" on the non-permanent DTR add them exactly (22.5, not 22 or 23). To mark a day as half, use *Review / correct* to clear the other half's times.

### J4d. Link, enroll or push names for many employees at once
On **Employees**, tick the people (or **Select all shown**), then click **Link / Enroll selected on a device** or **Push names of selected to a device**. Choose the terminal on the confirmation page and click the button. Link / Enroll uses the person's Employee Device ID as the terminal user ID (keep **Also create / update these users** ticked to create them on the terminal); Push names updates only the names of people already linked. Anyone skipped (for example a non-numeric Employee Device ID) is listed with the reason.

### J4e. Removing unused users from the terminal
**Devices -> Users** (Super Admin and Admin): users that are *not linked* to an employee have a **Delete** button, or tick several and click **Delete selected from device**. Linked users and device administrators are protected. Deleting also removes that person's fingerprints from the terminal, so only delete people who really should no longer be there.

### J4a. Adding many employees from a spreadsheet (optional)
Employees -> **Bulk import (CSV)**. Click **Download CSV template**, open it in Excel, delete the two example rows, fill one employee per row (Employee Device ID, Last Name and First Name are required; Employee ID is optional), and save as **CSV (Comma delimited)**. Back on the page choose the file and the default employment status, click **Upload and review**, check the list (rows with problems are shown first and are skipped), then **Import**. To change existing people in bulk, tick *Update employees whose Employee Device ID already exists*. **Bulk export (CSV)** on the Employees page downloads everyone in the same layout.

### J6a. Loading a ZKTime database (`att2000.mdb`) and its employees (optional)
Attendance logs -> **Import** accepts `att2000.mdb` from ZKTime/ZKAccess as well as `.dat` files: choose the device, pick the file, review, import. To create the employees first, use Employees -> **Import from .mdb**, choose an employment status, optionally link them to a terminal, review the list and confirm. If the file is bigger than 40 MB, raise `upload_max_filesize` and `post_max_size` in `C:\xampp\php\php.ini` and restart Apache.

### J6. Loading an exported `.dat` file (optional, administrator)
Attendance logs -> **Import .dat file** -> choose the device the file came from -> pick the file -> **Upload and review** -> read the summary -> **Import**.

### J7. Let employees clock in from their phones or PCs (optional)
1. Top menu **Web clock**. At the top you see the address employees will use, for example `http://192.168.1.50:8081/clock` (it uses the address you used to open the page, so open the system by the server's address - not `localhost` - when you issue PINs).
2. In the table, **tick the employees** who may use it, then click **Generate temporary PINs for ticked employees**.
3. A page appears with each employee's temporary PIN. **Print it now (Print button) - it is shown only once.** Hand each person only their own PIN. (You can also do one person from **Employees -> open the person -> Web clock-in**.)
4. Tell employees: *open the address on your phone or PC (the phone must be on the office Wi-Fi), type your Employee Device ID and the PIN, then choose your own PIN when asked.* After that: type ID + PIN, tap **TIME IN** or **TIME OUT**, wait for the green confirmation.
5. **Test it yourself first** with one employee on your own phone. Then open **DTR** for that employee: the punch is there, and the raw punches list shows the source as "Web Clock".

Good to know:
- It works only from the office network (private addresses). A phone on mobile data cannot use it - by design.
- The time recorded is always the **server PC's** clock. Keep the server PC's clock correct (Windows: *Settings -> Time & language -> Date & time -> Sync now*) and the same as the terminals'.
- Wrong PIN 5 times locks that employee for 15 minutes; HR can press **Unlock** on the employee page. The **Web clock** page lists every attempt with the device address.
- It is a convenience, not as strong as a fingerprint: someone who knows a colleague's PIN can punch for them. Tell staff to keep PINs private.
- To switch the feature off completely, set `'enabled' => false,` in the `web_clock` block of `config.php`.

**Need the web punches in ZKTeco software too?** The terminals themselves cannot accept punches from outside (ZKTeco gives no way to add attendance records to the machine). Instead: open **Logs**, click **Export .dat file**, choose *Web Clock only* (or *Terminals and Web Clock*), pick the terminal whose user IDs should be used, and click **Download attlog.dat**. That file can be imported into ZKTeco PC software. Employees who are not yet linked to that terminal are listed as "skipped" - link them first (Employees, open the person, Link).

**Setup is complete when:** both devices show *online*, a sync reports the right number of records, and one employee's DTR prints correctly.

---

### J8. Shift schedules (optional, HR or administrator)

If everyone works the same hours you can skip this: the office hours from `config.php` apply to everybody.

1. Click **Shifts** in the top menu -> **+ New shift**.
2. Pick the type: **Standard / fixed** (set arrival, break, departure and the grace minutes - 10 is normal), **Flexible** (the number of hours to complete each day) or **Non-punching** (for people who do not clock in).
3. Save, then click **Assign to employees**, tick the people, choose the **Effective from** date (the first day the shift applies) and press **Assign**. You can also open one employee and use the **Shift schedule** box to assign, change or remove their shift.
4. Open the **DTR** page: the shift's name is shown under each day.

How punches are read: a repeated punch within **15 minutes** of the first one is ignored; a punch more than 15 minutes later is kept and printed under the same date. Arrivals up to **10 minutes** late are not late. Undertime is shown on the screen for HR but is **never printed**.

### J9b. Explaining a missing half day (remark)
When an employee worked only the morning or only the afternoon, open the day with **Review / correct**. A box appears for the half with no punches (for example "Remark for P.M. (second half)"). Type the reason (*Official business*, *Sick leave*...) and **Save correction**. The remark is printed in that half of the DTR. It cannot be added to a half that already has punches.

### J9d. Supervisors and 24-hour access
1. **Users** -> add the person with the role **Supervisor**.
2. **Supervisors** -> **Manage** -> choose the departments and/or employees they supervise -> **Save assignment**. They then see only those employees (view-only) in Employees, Attendance, Needs Review and Shifts.
3. Need more for a day? On the same page tick what to allow (Needs Review fill-ins, Shifts assignment, DTR view or view + correct) and press **Grant for 24 hours**. It ends by itself after exactly 24 hours, or press **End it now**. Printing the DTR is never included.
Only Super Admin, Admin and HR can assign or grant. The Verified by column on Attendance is visible to Super Admin only.

### J9c. Who can open the Web clock, and the company logo
Only a signed-in **Super Admin**, or a user a Super Admin gave **Web clock access** (Users page, tick the box), can open `/clock`. Anyone else sees "This page does not exist" and is sent back to the homepage. Sign in on the clock computer with such an account. The Web Clock device row appears on the Dashboard and Devices pages for Super Admin only.

To brand the system open **Settings** (Super Admin or Admin): type the company name and choose a PNG, JPG or SVG logo, then **Save**. To replace the logo, upload another; to take it away tick *Remove the current logo*. The logo shows faintly behind the login form and small beside the company name in the header.

### J9. Printing: permanent and non-permanent employees

The DTR page picks the form by itself: *Permanent* employees print the Civil Service Form No. 48 (two copies per sheet); everybody else (temporary, casual, contractual, job order...) prints the non-permanent form (one portrait page, with the accomplishment report). Check each person's **Employment status** on their employee page. To change the "Approved by" name and title on the non-permanent form, edit `np_approver_name` and `np_approver_title` in `config.php`.

### J9. Employees punched in the wrong mode, or forgot to punch
You do not need them to scan again. The terminal's In/Out mode is ignored; the system places each punch by the employee's shift. Open menu **Needs review** to see days with a missing or doubtful punch. Click **Open & correct**, open the day, then either type the missing time or press a **Swap** button when two columns are reversed. Enter a reason (required) and save. All changes are recorded in the audit trail and the original device logs stay untouched. Super Admin, Admin and HR only.

### J9a. Daily Accomplishment Reports for the non-permanent DTR (optional)
Non-permanent employees' DTRs have an *Accomplishment Report* column. Menu **DAR** -> **+ New group**: choose the employee(s) or a department, the period, then type the accomplishments **one per line** (as many as you like). **Create group**. Open a group any time to **add more tasks**, edit or delete tasks, or change its settings. On the **DTR** page choose the mode: *Sequential* (listed order, starting again after the last task) or *Random* (change *Shuffle #* to draw again), or *Do not print*. Every day the employee actually worked gets exactly one task, and tasks are reused as often as needed, so no working day is blank (20 working days and 5 tasks: 1,2,3,4,5 repeated four times). To fix a task to a date start its line with `2026-10-12 | text`. Available to Super Admin, Admin and HR.

### J10. Removing an old terminal (administrator)

**Devices** -> **Remove** next to the terminal -> read the page -> type the device's name -> **Remove device**. The terminal itself is not changed, and every punch already downloaded stays in the system. Use this only for a terminal you no longer use.

## Part K - Automatic downloads every 30 minutes (10 minutes, recommended)

So HR never has to press Sync, set a scheduled task on the server PC:

1. Start menu -> **Task Scheduler** -> **Create Task...** (not "Basic").
2. **General:** Name `DTR sync`; tick **Run whether user is logged on or not**; tick **Run with highest privileges**.
3. **Triggers -> New...:** *Daily*, then tick **Repeat task every: 30 minutes** for **a duration of: Indefinitely** -> OK.
4. **Actions -> New...:**
   - Program/script: `C:\xampp\php\php.exe`
   - Add arguments: `C:\xampp\apps\dtr\bin\sync.php`
   - Start in: `C:\xampp\apps\dtr`
5. OK -> type the Windows password when asked.

**Check:** right-click the task -> **Run**. Then in the system open **Sync history**: a new line appears with "cron" as the trigger.

---

## Part L - Backups (the most important habit)

The punches live in the database. Make a copy **every day** (Task Scheduler can run it too) and store it on **another drive or PC**.

In the XAMPP Shell (adjust the folder; it must already exist):
```
C:\xampp\mysql\bin\mysqldump.exe -u dtr_user -p dtr_system > D:\Backups\dtr_backup.sql
```
Enter the database password when asked. A file appears - that is your backup. Also copy `C:\xampp\apps\dtr\config\config.php` somewhere safe (it holds the settings and the secret code; without it saved device passwords cannot be read).

> **Virtual machine tip:** a snapshot is not a backup. It lives on the same disk as the VM and it also rolls back every punch collected since it was taken. Keep taking database backups to another machine.

**Restore** (only in an emergency): `mysql -u dtr_user -p dtr_system < D:\Backups\dtr_backup.sql`

---

## Upgrading when you already have the system installed

1. You do not need to stop Apache. Copy the new `dtr` folder contents over `C:\xampp\apps\dtr`, **but keep your existing** `C:\xampp\apps\dtr\config\config.php` (do not overwrite it).
2. Open the XAMPP **Shell** and run: `cd C:\xampp\apps\dtr` then `php bin\install.php`
3. You should see `Tables are ready.` and possibly `Upgraded: devices.is_virtual added` or `Upgraded: devices.deleted_at added` (and the new shift tables are created), then `Users already exist; no administrator created.` Nothing is deleted - this step is safe to repeat.
4. (Optional) To change web clock options, copy the `'web_clock' => [ ... ]` block from the new `config.sample.php` into your `config.php`. The new `grace_minutes`, `duplicate_window_minutes` and `np_*` lines under `'dtr'` are optional too: without them the defaults (10, 15 and the sample form's wording) are used.
5. Reload the browser. Back up the database first (Part L) if you want to be extra careful.

---

## Part M - Troubleshooting

| What you see | Likely cause | What to do |
|---|---|---|
| Apache will not turn green | Port 80 or 8081 used by another program, or a typo in `httpd-vhosts.conf` | Run `C:\xampp\apache\bin\httpd.exe -t` in the XAMPP Shell: it names the line with the mistake. Otherwise close Skype/IIS/VMware services, or click **Netstat** in XAMPP to see who uses the port |
| `http://localhost:8081/` does not open, but `http://localhost/` does | The vhost block is missing, or Apache was not restarted | Part C2 steps 2-6: check the `Include` line has no `#`, the block is at the end of `httpd-vhosts.conf`, `httpd.exe -t` says Syntax OK, then Stop/Start Apache |
| Works on the server, not from other PCs | Firewall rule is for the wrong port, or the address lacks `:8081` | Part H1 (port **8081**); use `http://<server IP>:8081/` |
| "Configuration file not found" | `config.php` missing | Do Part F (copy `config.sample.php` to `config.php` in `C:\xampp\apps\dtr\config`) |
| Page says "Something went wrong. The error was logged." | Any server-side error | Open `C:\xampp\apache\logs\error.log` in Notepad, go to the last lines and find the one starting with `[dtr]`: it names the real problem. Send that line when asking for help |
| `PHP Warning: Module "openssl" is already loaded` when running `php` commands | `extension=openssl` appears twice in php.ini | Harmless; ignore it (or put a `;` before one of the two lines) |
| "Access denied for user 'dtr_user'" | Wrong DB password in `config.php` | Make it match Part E (no extra spaces/quotes) |
| "could not find driver" | `pdo_mysql` off | Part D, remove `;` before `extension=pdo_mysql`, restart Apache |
| Blank page / "Class Normalizer not found" | `intl` off | Part D, enable `extension=intl`, restart Apache |
| "Call to undefined function sodium_..." when saving a device Comm Key | `sodium` off | Part D, enable `extension=sodium`. If the line does not exist, install a newer XAMPP |
| "Cannot reach 192.168.1.201:4370" | Wrong IP, terminal off, cable, other network | Repeat the `ping` and `Test-NetConnection` tests (Part I) |
| "rejected the Comm Key" | Key differs from the terminal | Enter the terminal's **Comm Key** in Devices -> Edit; `0`/blank if none |
| "did not answer (timeout)" | Busy network/terminal, another program (ZKTime/BioTime) connected, or firmware that needs special handling | Close ZKTime/BioTime, restart the terminal, retry. Then run `php bin\diagnose.php <terminal IP>` in the XAMPP Shell (folder `C:\xampp\apps\dtr`) - it prints exactly what the terminal answers; send that output when asking for help |
| "Only LAN addresses ... are accepted" | IP is not a private address | Use a 192.168.x.x / 10.x.x.x / 172.16-31.x.x address |
| Other PCs cannot open the page | Firewall | Part H1; check you use the server's IP and `http://` |
| Punches show "(not linked)" / DTR is empty | Device user ID not linked to an employee | Employees -> open the person -> **Link** with the correct device user ID |
| Times wrong by hours | Terminal clock wrong | Fix Date/Time on the terminal; new punches will be right (old ones stay as recorded) |
| Page says "Security token missing or expired" | Page was open too long | Reload the page and try again |
| Import says "upload is larger than the server allows" | PHP upload limit | Part D: in php.ini raise `upload_max_filesize` and `post_max_size` (e.g. `64M`), restart Apache |
| Employee gets "only available from the office network" on the clock page | Phone on mobile data / guest Wi-Fi, or `allowed_networks` too narrow | Connect to the office Wi-Fi; or add the network to `web_clock.allowed_networks` in `config.php` |
| Employee says "Employee Device ID or PIN is not correct" | Typo, PIN not issued, feature disabled for them, or locked after 5 tries | Web clock page / employee page: check status, **Unlock**, or generate a new temporary PIN |
| `Unknown column 'is_virtual'` or "table employee_web_clock doesn't exist" | New files copied but the upgrade step not run | Run `php bin\install.php` (see *Upgrading*) |
| After a PC restart nothing works | Services not started | Open XAMPP Control Panel -> Start Apache and MySQL; tick **Service** (Part B step 5) |

**Where to look for details:** *Devices* page (red messages + "Recent device errors") and *Sync history* (every run, with the exact error). Copy that text when asking for support.

---

## Handing over to the users (5 minutes)

Give HR / the administrator:
- The address to open: `http://<server IP>:8081/` (put it in their bookmarks).
- Their username and password. Create separate accounts: **Users -> Add user** (Super Admin or Admin). Roles: **Super Admin** (everything, including the Web clock and roles), **Admin** (everything except the Web clock and Super Admin accounts), **HR** (employees, shifts, logs and DTR - no device features), **Viewer** (read only). The first account created by the installer is a Super Admin; only a Super Admin can give another user Web clock access (tick the box on the Users page). If you are upgrading an older installation, run `php bin\install.php` once from the DTR folder - it adds the new setting and promotes the first administrator to Super Admin.
- The one-page rule: *"Press Devices -> Sync all (or wait for the 30-minute automatic sync), then DTR -> choose employee and month -> PDF / Print."*
- Remind them: terminals keep only a limited number of punches; this system keeps everything it has already downloaded.

---

## Part N - Adding another web application later (about 15 minutes)

Do this for every new application. Example: an inventory system on port `8082`. **Nothing about the DTR system changes.**

1. **Choose a port** - the next free one in the table in Part A (`8082`). Add the new application to that table.
2. **Copy its files** to its own folder: `C:\xampp\apps\inventory\` (the folder that contains `public` or `index.php`; if the application has no `public` folder, use the folder that holds `index.php`).
3. **Add a virtual host.** XAMPP Control Panel -> Apache **Config -> Apache (httpd-vhosts.conf)** -> paste at the very end (change the three names/paths):
   ```
   # ===== Inventory - port 8082 =====
   Listen 8082
   <VirtualHost *:8082>
       ServerName inventory
       DocumentRoot "C:/xampp/apps/inventory/public"
       <Directory "C:/xampp/apps/inventory/public">
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```
   Save. In the XAMPP Shell run `C:\xampp\apache\bin\httpd.exe -t` (must say `Syntax OK`), then **Stop/Start** Apache.
4. **Create its own database and database user** (Part E, with new names such as `inventory_db` / `inventory_user` and a different password) and put them in that application's own settings.
5. **Open its port in the firewall** (Part H1, port `8082`, name `Inventory web (8082)`).
6. **Check:** `http://localhost:8082/` on the server, then `http://<server IP>:8082/` from another PC. The DTR system at `:8081` must still work.
7. Add the new application's database to your daily backup (Part L) and take a snapshot.

> Two applications must never share a port, a database user or a settings file. If an application needs PHP features that are switched off (Part D), switch them on in `php.ini` and restart Apache; this does not affect the others.

---

## Appendix - Setup on Ubuntu Linux (for the technically comfortable)

```bash
sudo apt update
sudo apt install apache2 mariadb-server php php-mysql php-mbstring php-intl libapache2-mod-php unzip
sudo mkdir -p /var/www/apps
sudo unzip dtr.zip -d /var/www/apps/       # creates /var/www/apps/dtr
sudo mysql -e "CREATE DATABASE dtr_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
               CREATE USER 'dtr_user'@'localhost' IDENTIFIED BY 'ChooseAStrongPassword';
               GRANT ALL ON dtr_system.* TO 'dtr_user'@'localhost';"
cd /var/www/apps/dtr && sudo cp config/config.sample.php config/config.php && sudo nano config/config.php   # Part F
php -m | grep -E "intl|sodium|mbstring|pdo_mysql"                                                    # all four must appear
sudo -u www-data php bin/install.php admin 'ChooseAnAdminPassword1'
sudo chown -R www-data:www-data storage
# own port: add 'Listen 8081' to /etc/apache2/ports.conf and a <VirtualHost *:8081> with DocumentRoot /var/www/apps/dtr/public
# (AllowOverride All, Require all granted), then:  a2enmod rewrite && systemctl reload apache2
# scheduled sync:  */30 * * * *  www-data  php /var/www/apps/dtr/bin/sync.php
```
Then continue from **Part I**.


## Flexible and overnight shifts

* **Flexible shift, unpaid break = 0:** only the minimum hours per day are checked. An employee need not punch all four times; a time-in and a time-out are enough. The DTR shows *Short* only when the hours are not completed, and *Incomplete* only when there is a single punch.
* **Flexible shift with a break:** the punches must be complete **and** the minimum hours met.
* **Overnight shift:** *Shifts > New shift > Overnight shift (past midnight)*. Enter the evening arrival and the next-morning departure (e.g. 22:00 and 06:00). The shift is recorded on the date it starts; morning times show on that row (with "+1" on screen). Assign it to the employee with an *effective from* date as usual.
* The web clock page lists punches by calendar day, so a night worker's morning punch shows as that day's first punch there; the DTR itself files it under the shift's start date.
* **Flexible midnight shift / Non-punching midnight shift:** for night crews with no fixed times. Enter the earliest start (e.g. 18:00) and latest end (e.g. 10:00) so punches are filed under the right night. The flexible one checks the required hours (zero-break and with-break rules as above); the non-punching one measures nothing.
* **Device punch records:** shows the terminal's actual punches unchanged (no generated or adjusted times, no duplicate rule, no lateness). Punches are placed by the terminal's check-in / check-out label and by morning (before 12:00) or afternoon; extra punches of the same kind stack in the same column, in time order, on screen and in the printout.

## Employee accounts and access

* **Users > Create accounts for all employees without one** makes an Employee account per employee (username = Employee ID, random password shown once: print or copy it). Each Employee account sees only its own Dashboard and DTR.
* **Viewer** can view the DTR (no printing/accomplishments) and Employees; it cannot open Attendance, Sync History or Devices.
* The **Source device** column in Attendance is shown only to Super Admin and users with *Web clock access*.

## Bulk import of device users (.dat)

*Employees > Bulk import device users (.dat)* (Super Admin and Admin only). Upload the `user.dat` exported from the ZK Bio terminal, choose the employment status for the new employees (and optionally a terminal to link them to), check the **preview**, then **Confirm** or **Cancel**. Only the name, device user ID, device role and slot are imported; no passwords, cards, fingerprints or faces. Existing employees are never changed; duplicates and invalid records are skipped and listed with the reason in the summary.

Adding employees (the *Add employee* button, ZKTime .mdb import and creating employees from device users) is also limited to Super Admin and Admin. HR can still edit and manage existing employees.

## Changing the look

All colours, radii and the sidebar width are variables at the top of `public/assets/app.css` (`--brand`, `--radius`, `--side`). Change `--brand` to re-colour the whole interface. No rebuild is needed; refresh the browser (Ctrl+F5).
