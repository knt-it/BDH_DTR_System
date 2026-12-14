# DTR System: User Guide

**For:** employees, supervisors, HR staff, viewers and office administrators who *use* the system every day.
**You do not need any computer skills beyond using a web browser.**
**Looking for installation or server help?** That is in the separate *IT Administrator Guide*.

> **How to read this guide.** Part 1 tells you what the system is. Part 2 shows you around. Then find *your* part: employees go to Part 4; supervisors to Part 5; HR and administrators to Parts 6 to 12. Parts 13 to 15 (mistakes, troubleshooting, questions) are for everybody.

---

## Contents

1. What is this system? (the big idea)
2. Words you will see (a small dictionary)
3. Signing in, signing out and your password
4. For every employee: clocking in, your Dashboard and your DTR
5. For supervisors
6. Employees page (HR and administrators)
7. Departments page
8. Attendance page (the original punches)
9. DTR page: checking, correcting and printing
10. Needs review: missing or doubtful punches
11. Shifts: telling the system when people work
12. Other tools: DAR, Web clock PINs, Users, Settings
13. Common mistakes and how to avoid them
14. Troubleshooting
15. Frequently asked questions
16. Who can do what (cheat sheet)

---

## 1. What is this system?

### The big idea
Think of a school attendance sheet. Every day the teacher writes down who came and at what time. At the end of the month the teacher counts the days.

This system does the same thing for the office, but with a computer:

1. **You press your finger on the fingerprint machine** (the *terminal*) when you arrive and when you leave. Or you use your phone or computer (the *Web Clock*).
2. **The system collects those times** and keeps them safely in a database (a big, organised, digital notebook).
3. **The system arranges the times into a form** called the **DTR**: *Daily Time Record*. It shows, for each day of the month, when you came in and when you went out.
4. **HR checks the DTR and prints it** on the official form, and you sign it.

### What the system does for you

| Task | Who uses it |
|---|---|
| Record when you arrive and leave | Everyone |
| Show you your own attendance | Everyone with an account |
| Collect punches from the fingerprint machines | Done by the system automatically |
| Fix a forgotten or wrong punch (with a written reason) | HR / Administrators |
| Print the official DTR form (PDF) | HR / Administrators |
| Keep a list of employees and departments | HR / Administrators |
| Tell the system each person's work hours (shifts) | HR / Administrators |

### Two golden rules
1. **The original punches are never erased.** If something is corrected, the system writes down *who* corrected it, *when*, and *why*. The original stays safe.
2. **What you can see depends on your role.** If a button or menu is missing for you, it is not broken. Your role simply does not include it (see the cheat sheet in Part 16).

---

## 2. Words you will see (a small dictionary)

| Word | Simple meaning |
|---|---|
| **Terminal** | The fingerprint machine on the wall (ZKTeco WL20 or K30). |
| **Punch** | One press on the machine. It records the exact date and time. |
| **DTR** | Daily Time Record: the month's table of your arrivals and departures. |
| **Employee Device ID** | The number you use on the fingerprint machine (digits only, up to 9). Also used to sign in to the Web Clock. |
| **Employee ID** | Your office's own ID number. It can be blank. It is not the same as the Device ID. |
| **A.M. Arrival / A.M. Departure** | When you came in and went out for lunch in the morning half. |
| **P.M. Arrival / P.M. Departure** | When you came back after lunch and when you went home. |
| **Shift** | The work-hours rule for a person (for example, 8:00 AM to 5:00 PM). |
| **Grace period** | Extra minutes after the start time when you are still counted on time (usually 10 minutes). |
| **Undertime** | Minutes you were late or left early. HR sees it on screen; it is **not** printed. |
| **Half day** | A day with punches only in the morning or only in the afternoon. It counts as **0.5** day. A full day counts **1**. |
| **Web Clock** | A page where you clock in or out on a phone or computer using your Device ID and a PIN. |
| **PIN** | A secret number (6 to 12 digits) for the Web Clock. |
| **Correction** | A change made by HR to a day's times, always with a written reason. |
| **Audit trail** | The system's diary of who did what, and when. |
| **Role** | The type of account you have (Employee, Viewer, Supervisor, HR, Admin, Super Admin). |

---

## 3. Signing in, signing out and your password

### 3.1 Open the system
1. Open **Chrome** or **Edge** on a computer or phone **connected to the office network or office Wi-Fi**.
2. Type the address your IT person gave you into the address bar at the top. It looks like this:
   `http://192.168.1.50:8081/`
   (Yours may have different numbers. **Ask IT and save it as a bookmark.**)
3. The **Sign in** page appears.

### 3.2 Sign in
1. Type your **Username**.
2. Type your **Password**.
3. Click **Sign in**.

You will land on the **Dashboard**.

**Example.** Maria Reyes has Employee Device ID `102`. IT created her account with the username `102` and a first password. She types both and clicks **Sign in**.

> **Careful!** After **5 wrong tries** your account locks for **15 minutes**. If you are not sure of your password, stop and ask HR or IT. Do not keep guessing.

### 3.3 Change your password (do this the first time!)
1. Click your **round initials button** at the top right (for example **MR**).
2. Click **Change password**.
3. Type your **Current password**.
4. Type a **New password** (at least **10 characters**) and type it again in **Confirm new password**.
5. Click the save button.

**A good password** is long and easy for *you* to remember but hard for others to guess. Example idea: three random words and a number, like `blue-mango-river-42`. Do not use your birthday or `password123`.

### 3.4 Sign out
Click your initials button, then **Sign out**. Always do this on a shared computer.

> The system signs you out by itself after about **2 hours** of no activity. If that happens, just sign in again.

---

## 4. For every employee

### 4.1 Clocking in and out

There are two ways. Your office decides which you use (many offices allow both).

#### Way 1: The fingerprint terminal
1. Walk up to the machine when you **arrive** and put your enrolled finger on the scanner.
2. Wait for the **beep or voice** that says it worked ("Thank you" or similar).
3. Do the same when you **leave**, and also when you go out and come back at lunch if your office asks for it.

**Tips**
- Press **once** and wait for the confirmation. Pressing many times is not needed.
- Do not worry about the In/Out button on the machine. **The system ignores it** and decides what each punch means from your work hours. Pressing the wrong mode normally changes nothing.
- If the machine does not recognise your finger, clean and dry your finger and try again, or ask HR to re-enrol you.

#### Way 2: The Web Clock (phone or computer)
**You must be on the office network or office Wi-Fi.** It does not work from mobile data or home.

1. Open the Web Clock page. The address is the system address plus `/clock`, for example:
   `http://192.168.1.50:8081/clock`
   (You do **not** sign in with a username here.)
2. Type your **Employee Device ID** (the number from the fingerprint machine).
3. Type your **PIN**.
4. Tap **Time in** when you arrive, or **Time out** when you leave.
5. The screen shows the **time recorded** and your punches for today. After about 20 seconds it clears itself for the next person.

**The time is always the server's clock**, not your phone's. So you cannot change the time, and nobody else can either.

**First time?** HR gives you a **temporary PIN**. The system makes you choose your own PIN the first time. On the same page there is **Change my PIN** and **Show my punches today**.

**Good PINs:** 6 to 12 digits, no repeats (`111111`) and no sequences (`123456`). Never share your PIN. Anyone who knows it can punch for you, and **you** are responsible for it.

**Examples of Web Clock messages**

| Message | What it means | What to do |
|---|---|---|
| *Employee Device ID or PIN is not correct* | Typo, or no PIN issued for you, or your clock is locked | Try carefully once more. After 5 wrong tries you are locked for 15 minutes. Ask HR to unlock you. |
| *Only available from the office network* | You are on mobile data or guest Wi-Fi | Connect to the office Wi-Fi. |
| *Please wait before punching again* | You tapped twice within about a minute | Wait one minute. Your first punch already counted. |

### 4.2 Your Dashboard (Employee account)
If you have an **Employee** account, the Dashboard shows **only your own** information: your recent punches, your days present, and your undertime.

> You can only see yourself. This is on purpose, so everyone's records stay private.

### 4.3 Your DTR (Employee account)
1. In the left menu click **DTR**.
2. The page opens on **your own** record. Choose the **Month** and **Year** and click **Show**.
3. You see one row per day with your arrival and departure times.

**How to read your DTR**

| Day | A.M. Arrival | A.M. Departure | P.M. Arrival | P.M. Departure |
|---|---|---|---|---|
| 1 | 7:55 | 12:02 | 12:51 | 5:04 |
| 2 | 8:21 | 12:00 | 12:55 | 5:10 |
| 3 | 7:58 | | | 12:03 |

- **Day 1:** a full day: all four times are there, counts as **1** day.
- **Day 2:** arrival at 8:21 is late. Whether it is "late" depends on your shift and grace period.
- **Day 3:** morning only (a half day, **0.5**). The afternoon cells are empty. If you had official business or leave in the afternoon, ask HR to add a **remark**.
- **Weekends** with no punches are marked **SATURDAY** / **SUNDAY**.
- A day with **more punches** than usual shows them stacked in the same column, earlier above later.

**What you cannot do as an Employee:** print the DTR, see accomplishment reports, make corrections, or see other people. If you need a correction, tell HR (see Part 9.3).

**Check your DTR every week.** It is much easier to fix a missing punch the same week than at the end of the month.

---

## 5. For supervisors

A **Supervisor** can *look* at their own team but cannot change anything (unless HR gives temporary access).

### 5.1 What you can see
Only the employees and departments **HR assigned to you**:
- **Employees** (view only, no add, edit, import or export)
- **Attendance** (view only)
- **Needs review** (view only)
- **Shifts** (view only)

People who are not assigned to you do not appear at all. If your list is empty, nobody has been assigned to you yet. Ask HR.

### 5.2 Temporary 24-hour access
HR can give you extra powers for **exactly 24 hours**. For each one separately:
- **Needs review:** fill in missing punches.
- **Shifts:** assign existing shifts to your people.
- **DTR:** view, or view and correct punches.

Then the extra access ends by itself. It never includes printing, exports, or changing employee records.

**Example.** It is the last day of the month and three people on your team forgot to punch out. You ask HR for "Needs review" access. HR turns it on at 9:00 AM. You fix the three days that day. At 9:00 AM the next day the extra access is gone again.

---

## 6. Employees page (HR and administrators)

Menu: **Employees**. HR can view, edit and deactivate employees. **Adding** new employees is only for **Super Admin and Admin**.

### 6.1 Find someone
1. Type a name, ID or department in the search box.
2. Choose **Active** (or all) in the drop-down.
3. Click **Filter**.

Each row shows a coloured initials circle, the name, position, department, status (**permanent**, **casual**, **contractual**...) Click a person's **name** to open their profile.

### 6.2 Add a new employee (Super Admin or Admin)
1. Click **+ Add employee**.
2. Fill in the form:
   - **Employee Device ID** (required): the number the person will use on the fingerprint machine. Digits only, up to 9, and must be unique.
   - **Employee ID** (optional): the office's own number.
   - **Employment status**, **Last name**, **First name** (required), **Middle name**, **Suffix**, **Position**, **Department**, **Date hired**, **Email**, **Notes**.
3. Click **Save**.
4. A profile page opens. Now link the person to a fingerprint machine (the IT person or administrator does this; see the IT guide).

**Example.** New hire Pedro Santos is given Device ID `103`. Type `103`, *Santos*, *Pedro*, status *contractual*, department *Billing Office*, then **Save**.

### 6.3 Edit or deactivate someone
1. Click the person's **name** in the list.
2. Change the fields and click **Save**.
3. To stop someone from showing in the active list (for example, they resigned), set them inactive. **Their old punches and DTRs are kept.**

### 6.4 The employee profile page
It has a summary card on the left (initials, status, Device ID, department, email) and the form on the right. Below the form (for administrators) are the device links, shift assignments and Web Clock PIN options.

### 6.5 Adding many employees at once
- **Bulk import (CSV):** For a spreadsheet of people.
  1. Click **Bulk import (CSV)**.
  2. Download the **template**, fill it in with Excel, and save it as **CSV**.
  3. Upload it. A **review page** shows every row as *new*, *existing* or *problem* (with the reason). **Nothing is saved yet.**
  4. Check, then confirm.
  - HR can use CSV only to **update** people who already exist. New people in the file are refused for HR.
  - Tick **Update existing** if you want to change people already in the system (empty cells keep the old value).
- **Bulk export (CSV):** downloads everyone so you can edit and import again.
- **Export selected (CSV):** tick some people first.
- **Bulk import device users (.dat)** and **Import from ZKTime (.mdb)** are for **Super Admin / Admin** only. They always show a **preview** with **Confirm** and **Cancel** before saving.

---

## 7. Departments page

Menu: **Organization → Departments** (Super Admin, Admin and HR).

A **department** (or office) is a group such as *Nursing Service* or *Billing Office*. Each employee belongs to **one** department.

### 7.1 What you see
Cards, one per department, each showing the number of active employees and a few names. Departments already written on employee records appear automatically.

### 7.2 Add a department
1. Click **+ Add department**.
2. Type the **name** (required) and a short **description** (optional).
3. Click **Add department**.
4. The next screen lets you choose its employees (see 7.4).

### 7.3 Rename a department
1. Click **Manage** on its card.
2. Change the **name** and click **Save changes**.

All people, accomplishment-report groups and supervisor assignments that used the old name switch to the new one automatically. You do not need to fix anything by hand.

### 7.4 Choose who belongs to a department
1. Click **Manage** on the card.
2. In **Employees in this department**, **tick** each person who should belong.
   - Ticking someone who is in another department **moves** them. The list shows "now in *other department*" next to them.
   - **Unticking** someone takes them out (they will have no department).
   - **Select all** ticks everyone.
3. Click **Save employees**. A message tells you how many were added and removed.

### 7.5 Delete a department
1. Click **Manage**, scroll to **Delete department**, click the button and confirm.
2. The department disappears. Its employees stay in the system but have **no department**.

**If it refuses:** it says the department is used by accomplishment report (DAR) groups. Move or delete those groups on the **DAR** page first, then try again.

---

## 8. Attendance page (the original punches)

Menu: **Attendance** (not for Viewers or Employees).

This is the **raw list** of every press ever recorded, exactly as the machine reported. It is **never edited**.

### 8.1 Search the list
Use the filter bar: employee, device, **From** and **To** dates, **Month**, **Year**, or **Device user ID**. Click **Search**.

Columns: Employee, Device user ID, Date, Time, Device label (Check-In / Check-Out), and (for allowed users) Verified by and Source device.

**Example.** To see everything Pedro did on 5 to 7 March: choose Pedro, set **From** 2026-03-05 and **To** 2026-03-07, click **Search**.

### 8.2 "Not linked"
A yellow **not linked** label means the punch came from a Device ID that is not connected to any employee. Tell an administrator. The person's punches will not show on their DTR until the link is made.

### 8.3 Export or import `.dat` files
These buttons are for HR/administrators (export) and Admin only (import). They are used for moving punch files between systems. If you are not sure, you do not need them.

---

## 9. DTR page: checking, correcting and printing

Menu: **DTR**.

### 9.1 Look at one person's DTR
1. Choose the **employee**.
2. Choose **Month** and **Year** (you can also pick a day range or a single day).
3. Click **Show** (or **Apply filters**).
4. Read the table (see 4.3 for how).

**Sync devices now** asks the fingerprint machines for any new punches right away (administrators). Normally this happens automatically every 30 minutes.

### 9.2 What the status words mean

| Word | Meaning |
|---|---|
| **half day** badge | Only morning or only afternoon punches. Counts 0.5. |
| **Short** | A flexible-hours person did not complete the required hours. |
| **Incomplete** | A needed punch is missing (for example no time-out). |
| **+1** next to a time | An overnight shift: the time is after midnight, on the next calendar day. It is filed under the day the shift **started**. |
| Struck-through time | A duplicate press (see 9.5). It is ignored and not printed. |
| Orange highlight | A correction was made by HR. |

### 9.3 Correct a day (HR / administrators)
Use this when someone forgot to punch, punched at the wrong time, or two columns are the wrong way round.

1. On the DTR page, find the day and click **Review / correct**.
2. You see the **original punches** and the four columns.
3. Make the change:
   - **Type** the missing time in the right box.
   - **Clear** a wrong time (leave the box empty).
   - Use a **Swap** button if two columns are reversed (for example A.M. In and A.M. Out).
   - Type a **Remark** such as `LEAVE` or `OB` (official business) if needed.
4. **You must write a Reason for correction.** (For example: *"Forgot to punch out; confirmed by supervisor Ms. Cruz on 3 March."*)
5. Click **Save correction**.

The change is recorded in **Corrections made this month** with your name, the old value, the new value and the reason. **Revert** puts back the automatic value any time.

**Example.** On 12 March Ana arrived 8:00, went for lunch at 12:00, came back at 1:00 but forgot to punch out at 5:00. Her supervisor confirms she left at 5:00. HR opens that day, types `5:00 PM` in *P.M. Departure*, writes the reason, and saves. The day now counts as a full day.

### 9.4 Remarks for a missing half-day
If someone worked only one half (for example, mornings only, and the afternoon was official business), the correction screen shows a **Remark for P.M. (second half)** box. Type something short (up to 60 characters, e.g. `Official business`). It prints in place of the empty cells. The day still counts **0.5**. You cannot add a half-day remark to a half that already has punches.

### 9.5 The two automatic rules you should know
1. **10-minute grace:** arriving up to 10 minutes after the scheduled time is still on time. Later than that, the whole delay counts as undertime. (Your shift may use a different number.)
2. **15-minute duplicate rule:** if someone presses the machine twice within 15 minutes for the same purpose, only the first counts. The second is struck through and does not print.

Also remember: the machine's In/Out label is ignored. The shift decides what each punch means.

### 9.6 Print the DTR (HR / administrators)
1. Show the person and month on screen.
2. Choose **Paper**: *Letter* or *Legal / Long*.
3. Choose **Layout**: *2 copies per sheet* (cut along the dashed line) or *1 copy* per page.
4. Click **PDF / Print** to open it, or **Download** to save it.
5. Print at **100% scale** (do not choose "Fit to page").
6. Sign and file.

**Permanent employees** print the Civil Service **Form No. 48**. **Other statuses** (casual, contractual, job order...) print the **non-permanent form**, which has an *Accomplishment Report* column and a "Total: n days" line.

**Print many people at once:** open **Bulk print** on the DTR page.
1. Pick a **Department / Office**, an **Employment status**, and/or type a name. Filters combine.
2. Either tick specific people, or tick **Print all N matching the filters**.
3. Choose paper and layout.
4. Click **PDF / Print** or **Download**.

Only **active** employees are included.

---

## 10. Needs review: missing or doubtful punches

Menu: **Needs review**.

This list shows the days where something looks wrong (a missing punch, for example).

1. Choose the **month** and, if you like, a **department**. Click **Show**.
2. Click **Fill in** next to a day.
3. Add the missing time with a reason, as in Part 9.3.

**Best habit:** open this page **every Friday** and again **two days before month-end**. Printing is stress-free when this list is empty.

---

## 11. Shifts: telling the system when people work

Menu: **Shifts** (HR and administrators; supervisors can view).

A **shift** is the work-hours rule. If a person has **no shift**, the system uses the office default (for example 8:00 to 12:00 and 1:00 to 5:00).

### 11.1 Shift types

| Type | Use it for | How a day is judged |
|---|---|---|
| **Fixed** (standard) | Regular office hours | Punches are matched to arrival, lunch out, lunch in and departure. Late and early minutes are worked out. |
| **Flexible** | "Work 8 hours any time" | Hours worked must reach the required total. With **0 unpaid break** only the *first* and *last* punch matter. |
| **Non-punching** | People who need no attendance check | A blank day is not an absence. Punches that exist still show. |
| **Overnight** (past midnight) | Night crews, e.g. 10:00 PM to 6:00 AM | Filed under the day the shift starts. Morning times show "+1". |
| **Flexible overnight** | Night crews with flexible hours | Same, with required hours. |
| **Non-punching overnight** | Night staff with no attendance check | Same as non-punching. |
| **Device punch records** | When you want to show the machine's punches **exactly** | Nothing is added, removed or judged. No lateness. Extra punches stack in the same column. |

### 11.2 Create a shift
1. Click **+ New shift**.
2. Choose the **type**. The form shows only the settings that type needs.
3. Fill in the times, break and grace minutes.
4. Save.

**Example.** "Night Watch": type *Overnight shift*, arrival 22:00, departure 06:00, break 02:00 to 03:00, grace 10. Save.

### 11.3 Give a shift to people
- **One person:** open the employee, find **Shift assignment**, choose the shift and an **Effective from** date.
- **Many people:** **Shifts → Assign to employees**.

**Effective from** is a start date. It lets you begin a new schedule on a date **without changing earlier months**. If assignments overlap, the **latest** start date wins.

---

## 12. Other tools

### 12.1 DAR: Daily Accomplishment Reports (HR / administrators)
Non-permanent DTRs have an *Accomplishment Report* column. Every day the person actually worked gets **exactly one** task.

1. Menu **DAR → + New group**.
2. Type **one task per line** (as many as you like).
3. Choose who it is for (one or more employees, or a whole **department**) and the **period**.
4. Save.

On the DTR page, choose how tasks are placed:
- **Sequential:** task 1 on the first work day, task 2 on the next, and so on; it starts again after the last task.
- **Random:** a random task each day. The same draw prints every time. Change **Shuffle #** to draw again.
- **Do not print.**

To fix a task on a certain day, start the line with a date: `2026-03-12 | Prepared the monthly billing summary`.

### 12.2 Web Clock PINs (Super Admin or users with Web clock access)
1. Menu **Web clock**.
2. Tick the employees and click **Generate temporary PINs**.
3. A printable list appears **only once**. Print it and hand each PIN to its owner privately.
4. The employee must replace it the first time.

To unlock someone or set a PIN for one person, open that employee and use the **Web clock-in** section. The **Recent activity** list shows every try (success or fail) with time and device.

### 12.3 Users (Super Admin / Admin)
Menu **Users**.
- **Add user:** username, full name, password (10+ characters), **role**.
  - For an **Employee** role also choose which employee the account belongs to.
- **Create accounts for all employees without one:** one click. The username is the person's **Employee Device ID**, and a random password is shown **once**. Copy or print it right away.
- **Change a password or deactivate** a user in their row.
- You cannot change your own role or deactivate yourself.

### 12.4 Supervisors (Super Admin, Admin, HR)
Menu **Organization → Supervisors**. Each supervisor has a card.
1. Click **Manage**.
2. Tick the **employees** and/or **departments** they supervise and click **Save assignment**.
3. To give 24-hour extra access, tick what they need and save the grant. **End it now** stops it early.

### 12.5 Settings (Super Admin / Admin)
- **Company name** and **logo** (PNG, JPG or SVG, up to 2 MB). The logo appears as a faded background on the sign-in page and a small mark at the top.

### 12.6 Page looks
- The **moon/sun** button switches between light and dark mode.
- The **☰** button hides or shows the side menu. On a phone it slides in and out.

---

## 13. Common mistakes and how to avoid them

| Mistake | Why it hurts | How to avoid it |
|---|---|---|
| Forgetting to punch out | The day shows **Incomplete** and may count only half | Make it a habit: punch out *before* picking up your bag. Check your DTR weekly. |
| Punching many times "to be sure" | Extra presses within 15 minutes are ignored, but may confuse you | Press once, wait for the beep. |
| Sharing your Web Clock PIN | Someone could punch for you and you are responsible | Keep it secret. Change it if you think someone knows it. |
| Using a Web Clock PIN of `123456` | Not allowed (no sequences or repeats) | Pick a random 6 to 12 digit number. |
| Using mobile data for the Web Clock | It only works on the office network | Connect to the office Wi-Fi. |
| Pressing "wrong mode" on the machine | Nothing bad; the system ignores it | Do not worry, no need to punch again. |
| Typing the wrong Device ID when adding an employee | Punches will not match the person | The Device ID must be the **same number as enrolled on the machine**. Double-check. |
| Leaving the **Reason** empty in a correction | The system refuses to save | Write a clear reason: who confirmed it and when. |
| Correcting the wrong employee or month | Creates a wrong record | Look at the **name and month in the page heading** before you click Save. Use **Revert** if you slip. |
| Printing with "Fit to page" | The form is the wrong size | Print at **100%** on Letter or Legal. |
| Deleting a department that is still in use | Refused, or people end up with no department | Move people first, or read the message the system gives. |
| Giving everyone **Admin** | Too much power | Use the smallest role that does the job (Part 16). |
| Not signing out on a shared computer | Others can act as you | Always **Sign out**. |
| Writing the password on a sticky note on the monitor | Anyone can read it | Use a password you can remember, or keep notes somewhere private. |
| Editing the shift **after** the month was printed | Past months can change | Use **Effective from** so earlier months are not touched. |

---

## 14. Troubleshooting

Try the steps **in order**. If it still fails, write down the **exact message** and the **time**, and send it to IT.

### 14.1 I cannot open the system
1. Are you on the **office network** or Wi-Fi? (Not mobile data.)
2. Did you type the whole address, including `:8081`?
3. Try another computer or phone. If that works, the problem is your first device.
4. If nobody can open it, tell IT: the server may be off.

### 14.2 "Invalid username or password"
1. Check **Caps Lock**.
2. Type the password slowly. Remember it must be 10+ characters.
3. Your username is usually your **Employee Device ID** (the number you use on the fingerprint machine). Ask HR if unsure.
4. After 5 failures you are locked for 15 minutes. Wait, or ask an administrator.
5. If you forgot your password, ask an administrator to set a new one for you.

### 14.3 A menu item or button is missing
That is normal. Your role does not include it (see Part 16). If you *need* it, ask your administrator to review your role.

### 14.4 "Forbidden" (403) or "not found"
You tried to open a page your role is not allowed to see (or someone outside your team, if you are a supervisor). Go back to the **Dashboard**.

### 14.5 "Security token missing or expired"
The page was open too long. **Reload the page** (press F5) and try again.

### 14.6 My punch is not on my DTR
1. **Wait a little.** Terminal punches arrive when the system collects them (about every 30 minutes). Web Clock punches appear immediately.
2. Reload the DTR page.
3. Look under **Attendance**. If your punch is there but marked **not linked**, your Device ID is not linked to your employee record. Tell IT or HR.
4. If it is not in Attendance either, the machine may not have recorded it (no beep?). Ask HR to add a correction with a reason.

### 14.7 My times are wrong by several hours
The machine's clock may be wrong. Tell IT. They fix the clock; **new** punches will be right. Old ones stay as recorded and HR can correct them.

### 14.8 There are two punches in the same column
When punches of the same kind are **more than 15 minutes** apart, both are kept and stacked. HR can correct it if it is a mistake.

### 14.9 A day shows "Short" or "Incomplete"
Ask HR to open **Review / correct** for that day. Tell them what really happened.

### 14.10 The Web Clock says my ID or PIN is wrong
1. Check you typed your **Device ID** (not Employee ID).
2. Type the PIN again slowly.
3. If you made 5 mistakes you are locked for 15 minutes.
4. If you never received a PIN, HR must issue one.

### 14.11 The PDF will not print correctly
1. Use **Letter** or **Legal**.
2. Print at **100% / Actual size**.
3. In the print window, turn **off** "Headers and footers".
4. Try **Download** and print the saved file.

### 14.12 The screen looks strange
Press **Ctrl + F5** (hard refresh). Make sure the browser is up to date.

### 14.13 When to call IT
- Nobody can open the system.
- A fingerprint machine shows an error or is off.
- Many people's punches are missing.
- The date or time on a machine is wrong.

---

## 15. Frequently asked questions

**Q: Why does the machine not matter if I choose In or Out?**
A: The system works out what each punch is from your work hours. So pressing the wrong button is harmless.

**Q: Can someone delete my punches?**
A: No. Original punches are never edited or deleted. HR can only add a *correction* on top, and it is written down with a reason.

**Q: Why does my day count 0.5?**
A: You have punches in only one half of the day. Ask HR to add a remark if the other half was official business or leave.

**Q: I forgot to punch. What do I do?**
A: Tell your supervisor and HR the same day. HR adds a correction with a reason.

**Q: Can I see other people's DTRs?**
A: Only if your role allows it (HR, Admin, Viewer; supervisors only their team).

**Q: Is my fingerprint stored in this system?**
A: Fingerprints stay on the terminal. This system stores names, IDs and punch times. Imports of user files never read fingerprints, face data, cards or passwords.

**Q: Why can I only use the Web Clock at the office?**
A: To make sure punches come from inside the office network. If it is blocked for you but you really are at the office, tell IT.

**Q: Can I print my own DTR?**
A: Employee and Viewer accounts cannot print. HR prints it for you.

**Q: How long are records kept?**
A: Every month that was ever collected stays in the system. The machine itself may delete old records, but the system keeps its copy.

---

## 16. Who can do what (cheat sheet)

**Yes** = allowed. **View** = look only. A dash means not available.

| Feature | Employee | Viewer | Supervisor | HR | Admin | Super Admin |
|---|---|---|---|---|---|---|
| Dashboard | Yes (own data) | Yes | Yes | Yes | Yes | Yes |
| DTR page | Own only | View (any employee) | Only via 24-hr grant (own team) | Yes | Yes | Yes |
| Employees list | - | View | View (own team) | View + edit | Yes | Yes |
| **Add** employees | - | - | - | - | Yes | Yes |
| Attendance | - | - | View (own team) | Yes | Yes | Yes |
| Source device column | - | - | - | Only with Web clock access | Only with Web clock access | Yes |
| Needs review | - | - | View (edit with grant) | Yes | Yes | Yes |
| Correct DTR | - | - | With grant | Yes | Yes | Yes |
| Print / download DTR | - | - | Never | Yes | Yes | Yes |
| Accomplishments (DAR) | - | - | - | Yes | Yes | Yes |
| Shifts | - | - | View (assign with grant) | Yes | Yes | Yes |
| Departments | - | - | - | Yes | Yes | Yes |
| Supervisors | - | - | - | Yes | Yes | Yes |
| Devices / Sync history | - | - | - | - | Yes | Yes |
| Users and roles | - | - | - | - | Yes (not Super Admins) | Yes |
| Settings (name, logo) | - | - | - | - | Yes | Yes |
| Web clock administration | - | - | - | If granted | If granted | Yes |

*End of the User Guide.*
