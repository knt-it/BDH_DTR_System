# DTR System: Giya sa Tiggamit

**Para sa:** mga empleyado, supervisor, HR staff, viewer ug office administrator nga *naggamit* sa system matag adlaw.
**Dili nimo kinahanglan ang laing kahibalo sa kompyuter gawas sa paggamit og web browser.**
**Nangita og tabang sa pag-install o sa server?** Naa kana sa lahi nga *IT Administrator Guide*.

> **Unsaon pagbasa niini nga giya.** Ang Part 1 nagsulti kon unsa ang system. Ang Part 2 nagpakita sa palibot niini. Dayon pangitaa ang *imong* part: ang mga empleyado moadto sa Part 4; ang mga supervisor sa Part 5; ang HR ug mga administrator sa Parts 6 hangtod 12. Ang Parts 13 hangtod 15 (sayop, troubleshooting, pangutana) para sa tanan.

---

## Sulod

1. Unsa ang system? (ang dakong ideya)
2. Mga pulong nga imong makita (gamayng diksyonaryo)
3. Pag-sign in, pag-sign out ug imong password
4. Para sa matag empleyado: pag-clock in, imong Dashboard ug imong DTR
5. Para sa mga supervisor
6. Employees page (HR ug mga administrator)
7. Departments page
8. Attendance page (ang orihinal nga mga punch)
9. DTR page: pag-check, pag-correct ug pag-print
10. Needs review: nawala o duhaduha nga mga punch
11. Shifts: pagsulti sa system kanus-a nagtrabaho ang mga tawo
12. Uban pang himan: DAR, Web clock PINs, Users, Settings
13. Kasagarang sayop ug unsaon paglikay niini
14. Troubleshooting
15. Kasagarang mga pangutana
16. Kinsa ang makahimo og unsa (cheat sheet)

---

## 1. Unsa ang system?

### Ang dakong ideya
Hunahunaa ang attendance sheet sa eskwelahan. Matag adlaw gisulat sa magtutudlo kinsa ang miabot ug unsang orasa. Sa katapusan sa bulan, ihap-ihapon sa magtutudlo ang mga adlaw.

Kini nga system mao usab ang gibuhat para sa opisina, pero gamit ang kompyuter:

1. **Ipadapat nimo ang imong tudlo sa fingerprint machine** (ang *terminal*) kon moabot ka ug kon mopauli ka. O gamiton nimo ang imong telepono o kompyuter (ang *Web Clock*).
2. **Kolektahon sa system ang mga orasa** ug luwas nga tipigan kini sa usa ka database (usa ka dako, putli, digital nga notebook).
3. **Ihhan-ay sa system ang mga orasa ngadto sa usa ka porma** nga gitawag og **DTR**: *Daily Time Record*. Gipakita niini, matag adlaw sa bulan, kanus-a ka misulod ug kanus-a ka migawas.
4. **Susihon sa HR ang DTR ug i-print kini** sa opisyal nga porma, ug pirmahan nimo kini.

### Unsay buhaton sa system para nimo

| Buluhaton | Kinsa ang naggamit |
|---|---|
| I-record kon kanus-a ka miabot ug mipauli | Tanan |
| Ipakita ang imong kaugalingong attendance | Tanan nga may account |
| Kolektahon ang mga punch gikan sa fingerprint machine | Ang system na ang mohimo, awtomatiko |
| Ayuhon ang nakalimtan o sayop nga punch (uban ang sinulat nga rason) | HR / Administrators |
| I-print ang opisyal nga DTR form (PDF) | HR / Administrators |
| Magtipig og lista sa mga empleyado ug departamento | HR / Administrators |
| Sultihan ang system sa oras sa trabaho (shift) sa matag tawo | HR / Administrators |

### Duha ka bulawang lagda
1. **Ang orihinal nga mga punch dili gayud mapapas.** Kon naay giayo, isulat sa system *kinsa* ang miayo, *kanus-a*, ug *ngano*. Magpabilin nga luwas ang orihinal.
2. **Ang imong makita nagdepende sa imong role.** Kon nawala ang usa ka button o menu para nimo, dili kana sira. Wala lang gayud kana apil sa imong role (tan-awa ang cheat sheet sa Part 16).

---

## 2. Mga pulong nga imong makita (gamayng diksyonaryo)

| Pulong | Yano nga kahulugan |
|---|---|
| **Terminal** | Ang fingerprint machine sa dingding (ZKTeco WL20 o K30). |
| **Punch** | Usa ka pislit sa machine. Marekord niini ang eksaktong petsa ug oras. |
| **DTR** | Daily Time Record: ang table sa bulan sa imong pag-abot ug pagpauli. |
| **Employee Device ID** | Ang numero nga gamiton nimo sa fingerprint machine (numero lang, hangtod 9). Gamiton usab sa pag-sign in sa Web Clock. |
| **Employee ID** | Ang kaugalingong ID number sa imong opisina. Pwede kini nga walay sulod. Dili kini pareho sa Device ID. |
| **A.M. Arrival / A.M. Departure** | Kanus-a ka misulod ug migawas para sa kaon sa udto sa unang tunga sa adlaw (buntag). |
| **P.M. Arrival / P.M. Departure** | Kanus-a ka mibalik human sa udto ug kanus-a ka mipauli. |
| **Shift** | Ang lagda sa oras sa trabaho sa usa ka tawo (pananglitan, 8:00 AM hangtod 5:00 PM). |
| **Grace period** | Dugang nga minuto human sa oras sa pagsugod diin giisip ka gihapon nga sa oras (kasagaran 10 minutos). |
| **Undertime** | Ang minuto nga ulahi ka o sayo nga mipauli. Makita kini sa HR sa screen; **dili** kini ma-print. |
| **Half day** | Usa ka adlaw nga may punch lang sa buntag o sa hapon lang. Giisip kini nga **0.5** ka adlaw. Ang tibuok adlaw giisip nga **1**. |
| **Web Clock** | Usa ka page diin makapa-clock in o out ka gamit ang telepono o kompyuter, gamit ang imong Device ID ug usa ka PIN. |
| **PIN** | Usa ka tinago nga numero (6 hangtod 12 ka digit) para sa Web Clock. |
| **Correction** | Usa ka kausaban nga gihimo sa HR sa mga oras sa usa ka adlaw, kanunay uban ang sinulat nga rason. |
| **Audit trail** | Ang diary sa system kon kinsa ang nagbuhat og unsa, ug kanus-a. |
| **Role** | Ang klase sa account nga anaa nimo (Employee, Viewer, Supervisor, HR, Admin, Super Admin). |

---

## 3. Pag-sign in, pag-sign out ug imong password

### 3.1 Ablihi ang system
1. Ablihi ang **Chrome** o **Edge** sa kompyuter o telepono nga **konektado sa office network o office Wi-Fi**.
2. I-type ang address nga gihatag sa imong IT person sa address bar sa ibabaw. Ingon ani ang hitsura:
   `http://192.168.1.50:8081/`
   (Posibleng lahi ang numero sa imoha. **Pangutan-a ang IT ug i-save kini isip bookmark.**)
3. Mogawas ang **Sign in** page.

### 3.2 Pag-sign in
1. I-type ang imong **Username**.
2. I-type ang imong **Password**.
3. I-klik ang **Sign in**.

Moadto ka dayon sa **Dashboard**.

**Pananglitan.** Si Maria Reyes adunay Employee Device ID `102`. Gihimo sa IT ang iyang account nga ang username kay `102` ug adunay unang password. I-type niya ang duha ug i-klik ang **Sign in**.

> **Pag-amping!** Human sa **5 ka sayop nga pagsulay** mo-lock ang imong account sulod sa **15 minutos**. Kon dili ka sigurado sa imong password, undang una ug pangutana sa HR o IT. Ayaw pagpadayon sa paghuga.

### 3.3 Usba ang imong password (buhata kini sa unang higayon!)
1. I-klik ang imong **lingin nga initials button** sa taas nga too (pananglitan **MR**).
2. I-klik ang **Change password**.
3. I-type ang imong **Current password**.
4. I-type ang usa ka **New password** (labing menos **10 ka karakter**) ug i-type pag-usab kini sa **Confirm new password**.
5. I-klik ang save button.

**Ang maayong password** taas ug sayon para *nimo* hinumdoman pero lisod para sa uban nga hugaon. Pananglitan nga ideya: tulo ka random nga pulong ug usa ka numero, sama sa `blue-mango-river-42`. Ayaw gamita ang imong birthday o `password123`.

### 3.4 Pag-sign out
I-klik ang imong initials button, dayon **Sign out**. Buhata kini kanunay sa gigamit nga kompyuter sa daghang tawo.

> Mo-sign out ang system nimo sa kaugalingon kon wala kay gibuhat sulod sa mga **2 ka oras**. Kon mahitabo kana, mag-sign in lang pag-usab.

---

## 4. Para sa matag empleyado

### 4.1 Pag-clock in ug out

Duha ang paagi. Ang imong opisina ang mopili kinsa ang imong gamiton (daghang opisina ang mopasagad sa duha).

#### Paagi 1: Ang fingerprint terminal
1. Duol sa machine kon **moabot** ka ug ipadapat ang imong na-enrol nga tudlo sa scanner.
2. Hulata ang **beep o tingog** nga nagsulti nga milampos ("Thank you" o susama).
3. Buhata ang pareho kon **mopauli** ka, ug usab kon mogawas ka ug mobalik sa udto kon gipangayo kini sa imong opisina.

**Mga tip**
- Pislita **kausa** ug hulata ang confirmation. Dili kinahanglan ang pagpislit og balikbalik.
- Ayaw kabalaka sa In/Out button sa machine. **Wala kini gipasagdan sa system** ug ang system ang mohukom kon unsay buot ipasabot sa matag punch base sa imong oras sa trabaho. Kasagaran walay mausab kon sayop ang mode nga imong napislit.
- Kon dili makaila ang machine sa imong tudlo, hinloan ug keringi ang imong tudlo ug sulayi pag-usab, o pangayoa ang HR nga i-enrol ka pag-usab.

#### Paagi 2: Ang Web Clock (telepono o kompyuter)
**Kinahanglan anaa ka sa office network o office Wi-Fi.** Dili kini molihok gamit ang mobile data o gikan sa balay.

1. Ablihi ang Web Clock page. Ang address mao ang address sa system dugangan og `/clock`, pananglitan:
   `http://192.168.1.50:8081/clock`
   (Dili ka mag-sign in gamit ang username dinhi.)
2. I-type ang imong **Employee Device ID** (ang numero gikan sa fingerprint machine).
3. I-type ang imong **PIN**.
4. I-tap ang **Time in** kon moabot ka, o ang **Time out** kon mopauli ka.
5. Ipakita sa screen ang **oras nga na-record** ug ang imong mga punch karong adlawa. Human sa mga 20 segundos, mag-clear kini sa kaugalingon para sa sunod nga tawo.

**Ang oras kay kanunay gikan sa orasan sa server**, dili sa imong telepono. Busa dili nimo mausab ang oras, ug dili usab ang bisan kinsa.

**Unang higayon?** Hatagan ka sa HR og **temporary PIN**. Papilion ka sa system nga maghimo sa imong kaugalingong PIN sa unang higayon. Sa samang page naa ang **Change my PIN** ug **Show my punches today**.

**Maayong mga PIN:** 6 hangtod 12 ka digit, walay balik-balik (`111111`) ug walay han-ay (`123456`). Ayaw gayud ipaambit ang imong PIN. Bisan kinsa nga nahibalo niini makapa-punch para nimo, ug **ikaw** ang manubag niini.

**Mga pananglitan sa mensahe sa Web Clock**

| Mensahe | Unsay buot ipasabot | Unsay buhaton |
|---|---|---|
| *Employee Device ID or PIN is not correct* | Sayop sa pag-type, o wala pay PIN nga gihatag nimo, o na-lock ang imong clock | Sulayi pag-usab nga mainampingon, kausa lang. Human sa 5 ka sayop, ma-lock ka sulod sa 15 minutos. Pangayoa ang HR nga i-unlock ka. |
| *Only available from the office network* | Naa ka sa mobile data o guest Wi-Fi | Konektar sa office Wi-Fi. |
| *Please wait before punching again* | Ni-tap ka og duha sulod sa mga usa ka minuto | Hulata ang usa ka minuto. Naisip na ang imong unang punch. |

### 4.2 Imong Dashboard (Employee account)
Kon **Employee** ang imong account, ipakita sa Dashboard ang **imong kaugalingon lang** nga impormasyon: imong bag-ong mga punch, imong mga adlaw nga present, ug imong undertime.

> Ikaw ra ang imong makita. Tinuyo kini, aron magpabilin nga pribado ang rekord sa tanan.

### 4.3 Imong DTR (Employee account)
1. Sa wala nga menu i-klik ang **DTR**.
2. Mabuksan ang page sa **imong kaugalingong** rekord. Pilia ang **Month** ug **Year** ug i-klik ang **Show**.
3. Makita nimo ang usa ka laray matag adlaw uban ang imong mga oras sa pag-abot ug pagpauli.

**Unsaon pagbasa sa imong DTR**

| Day | A.M. Arrival | A.M. Departure | P.M. Arrival | P.M. Departure |
|---|---|---|---|---|
| 1 | 7:55 | 12:02 | 12:51 | 5:04 |
| 2 | 8:21 | 12:00 | 12:55 | 5:10 |
| 3 | 7:58 | | | 12:03 |

- **Day 1:** tibuok adlaw: kompleto ang upat ka oras, giisip nga **1** ka adlaw.
- **Day 2:** ang pag-abot sa 8:21 ulahi na. Kon "ulahi" ba kini nagdepende sa imong shift ug grace period.
- **Day 3:** buntag lang (half day, **0.5**). Walay sulod ang mga cell sa hapon. Kon aduna kay official business o leave sa hapon, pangayoa ang HR nga magdugang og **remark**.
- Ang mga **hinapos sa semana** nga walay punch gimarkahan og **SATURDAY** / **SUNDAY**.
- Ang adlaw nga may **mas daghang punch** kay sa naandan ipakita kini nga gipundok sa samang column, ang mas sayo anaa sa ibabaw sa mas ulahi.

**Dili nimo mahimo isip Employee:** ang pag-print sa DTR, pagtan-aw sa accomplishment reports, paghimo og corrections, o pagtan-aw sa ubang tawo. Kon kinahanglan nimo ang correction, sultihi ang HR (tan-awa ang Part 9.3).

**I-check ang imong DTR kada semana.** Mas sayon pag-ayo ang nawala nga punch sa samang semana kay sa katapusan sa bulan.

---

## 5. Para sa mga supervisor

Ang **Supervisor** makatan-aw *lang* sa iyang kaugalingong team pero dili makausab og bisan unsa (gawas kon hatagan siya sa HR og temporaryo nga access).

### 5.1 Unsay imong makita
Ang mga empleyado ug departamento lang nga **gi-assign kanimo sa HR**:
- **Employees** (pagtan-aw lang, walay add, edit, import o export)
- **Attendance** (pagtan-aw lang)
- **Needs review** (pagtan-aw lang)
- **Shifts** (pagtan-aw lang)

Ang mga tawo nga wala ma-assign kanimo dili gayud makita. Kon walay sulod ang imong lista, wala pa'y gi-assign kanimo. Pangutan-a ang HR.

### 5.2 Temporaryo nga 24-oras nga access
Makahatag ang HR kanimo og dugang nga gahum sa **eksakto nga 24 ka oras**. Matag usa gihatag nga lahi:
- **Needs review:** pun-a ang nawala nga mga punch.
- **Shifts:** i-assign ang anaa nang mga shift sa imong mga tawo.
- **DTR:** pagtan-aw, o pagtan-aw ug pag-correct sa mga punch.

Dayon mahuman sa kaugalingon ang dugang nga access. Wala gayud kini apil ang pag-print, mga export, o pag-usab sa rekord sa empleyado.

**Pananglitan.** Katapusang adlaw sa bulan ug tulo ka tawo sa imong team ang nakalimot og punch out. Mangayo ka sa HR og "Needs review" access. Ablihan kini sa HR sa 9:00 AM. Ayuhon nimo ang tulo ka adlaw nianang adlawa. Sa 9:00 AM sa sunod nga adlaw, mawala na usab ang dugang nga access.

---

## 6. Employees page (HR ug mga administrator)

Menu: **Employees**. Ang HR makakita, makausab ug makapa-inactive sa mga empleyado. Ang **pagdugang** og bag-ong empleyado para ra sa **Super Admin ug Admin**.

### 6.1 Pagpangita og tawo
1. I-type ang ngalan, ID o department sa search box.
2. Pilia ang **Active** (o tanan) sa drop-down.
3. I-klik ang **Filter**.

Ang matag laray nagpakita og kolor nga lingin nga adunay initials, ang ngalan, posisyon, department, status (**permanent**, **casual**, **contractual**...) I-klik ang **ngalan** sa tawo aron maablihan ang iyang profile.

### 6.2 Pagdugang og bag-ong empleyado (Super Admin o Admin)
1. I-klik ang **+ Add employee**.
2. Pun-a ang form:
   - **Employee Device ID** (kinahanglan): ang numero nga gamiton sa tawo sa fingerprint machine. Numero lang, hangtod 9, ug kinahanglan lahi sa tanan.
   - **Employee ID** (opsyonal): ang kaugalingong numero sa opisina.
   - **Employment status**, **Last name**, **First name** (kinahanglan), **Middle name**, **Suffix**, **Position**, **Department**, **Date hired**, **Email**, **Notes**.
3. I-klik ang **Save**.
4. Mo-abli ang profile page. Karon i-link ang tawo sa fingerprint machine (ang IT nga tawo o administrator ang mobuhat niini; tan-awa ang IT guide).

**Panig-ingnan.** Ang bag-ong empleyado nga si Pedro Santos gihatagan og Device ID nga `103`. I-type ang `103`, *Santos*, *Pedro*, status *contractual*, department *Billing Office*, dayon **Save**.

### 6.3 Pag-usab o pag-deactivate sa tawo
1. I-klik ang **ngalan** sa tawo sa lista.
2. Usba ang mga field ug i-klik ang **Save**.
3. Aron dili na magpakita ang usa ka tawo sa active nga lista (pananglitan, nag-resign na siya), himoa siyang inactive. **Magpabilin ang iyang karaang mga punch ug DTR.**

### 6.4 Ang employee profile page
Naay summary card sa wala (initials, status, Device ID, department, email) ug ang form sa tuo. Sa ubos sa form (para sa mga administrator) ang mga device link, shift assignment ug Web Clock PIN nga mga kapilian.

### 6.5 Pagdugang og daghang empleyado sa usa ka higayon
- **Bulk import (CSV):** Para sa spreadsheet sa mga tawo.
  1. I-klik ang **Bulk import (CSV)**.
  2. I-download ang **template**, pun-a gamit ang Excel, ug i-save isip **CSV**.
  3. I-upload kini. Ang **review page** nagpakita sa matag laray isip *new*, *existing* o *problem* (uban ang rason). **Wala pa gihapoy na-save.**
  4. Susiha, dayon i-confirm.
  - Ang HR magamit lang ang CSV aron **mo-update** sa mga tawo nga naa na. Ang bag-ong tawo sa file dili modawat para sa HR.
  - I-tick ang **Update existing** kon gusto nimo usbon ang mga tawo nga naa na sa sistema (ang walay sulod nga cell magpabilin sa karaang value).
- **Bulk export (CSV):** nag-download sa tanan aron mausab nimo ug ma-import balik.
- **Export selected (CSV):** i-tick una ang pipila ka tawo.
- Ang **Bulk import device users (.dat)** ug **Import from ZKTime (.mdb)** para ra sa **Super Admin / Admin**. Kanunay silang magpakita og **preview** nga naay **Confirm** ug **Cancel** sa dili pa mo-save.

---

## 7. Departments page

Menu: **Organization → Departments** (Super Admin, Admin ug HR).

Ang **department** (o opisina) usa ka grupo sama sa *Nursing Service* o *Billing Office*. Ang matag empleyado naapil sa **usa** ka department.

### 7.1 Unsay imong makita
Mga card, usa matag department, nga nagpakita sa gidaghanon sa active nga empleyado ug pipila ka ngalan. Ang mga department nga nahisulat na sa employee record awtomatikong mugawas.

### 7.2 Pagdugang og department
1. I-klik ang **+ Add department**.
2. I-type ang **name** (kinahanglan) ug mubo nga **description** (opsyonal).
3. I-klik ang **Add department**.
4. Sa sunod nga screen makapili ka sa mga empleyado niini (tan-awa ang 7.4).

### 7.3 Pag-usab sa ngalan sa department
1. I-klik ang **Manage** sa card niini.
2. Usba ang **name** ug i-klik ang **Save changes**.

Ang tanang tawo, accomplishment-report nga mga grupo ug supervisor assignment nga naggamit sa karaang ngalan awtomatikong mobalhin sa bag-o. Dili na nimo kinahanglan nga ayohon ang bisan unsa sa kamot.

### 7.4 Pagpili kinsa ang naapil sa department
1. I-klik ang **Manage** sa card.
2. Sa **Employees in this department**, **i-tick** ang matag tawo nga angay maapil.
   - Ang pag-tick sa tawo nga naa sa lain nga department **mobalhin** niya. Ang lista nagpakita og "now in *other department*" tapad kaniya.
   - Ang **pag-untick** sa tawo mopagawas kaniya (wala na siyay department).
   - Ang **Select all** mo-tick sa tanan.
3. I-klik ang **Save employees**. Ang mensahe moingon kon pila ang gidugang ug gikuha.

### 7.5 Pagbura og department
1. I-klik ang **Manage**, i-scroll hangtod sa **Delete department**, i-klik ang button ug i-confirm.
2. Mawala ang department. Magpabilin ang mga empleyado niini sa sistema pero **wala nay department**.

**Kon dili kini motugot:** moingon kini nga ang department gigamit sa mga grupo sa accomplishment report (DAR). Balhini o ibura una kadtong mga grupo sa **DAR** page, dayon sulayi pag-usab.

---

## 8. Attendance page (ang orihinal nga mga punch)

Menu: **Attendance** (dili para sa mga Viewer o Employee).

Kini ang **raw list** sa matag pislit nga natala, eksakto sama sa gi-report sa machine. **Dili gyud kini usbon.**

### 8.1 Pagpangita sa lista
Gamita ang filter bar: employee, device, mga petsa sa **From** ug **To**, **Month**, **Year**, o **Device user ID**. I-klik ang **Search**.

Mga column: Employee, Device user ID, Date, Time, Device label (Check-In / Check-Out), ug (para sa gitugotan nga mga user) Verified by ug Source device.

**Panig-ingnan.** Aron makita ang tanan nga gibuhat ni Pedro gikan sa 5 hangtod 7 sa Marso: pilia si Pedro, ibutang ang **From** 2026-03-05 ug **To** 2026-03-07, i-klik ang **Search**.

### 8.2 "Not linked"
Ang dilaw nga label nga **not linked** nagpasabot nga ang punch gikan sa Device ID nga wala konektado sa bisan kinsang empleyado. Sultihi ang administrator. Dili makita ang mga punch sa tawo sa iyang DTR hangtod ma-link siya.

### 8.3 Pag-export o pag-import og `.dat` nga mga file
Kining mga button para sa HR/administrator (export) ug Admin ra (import). Gigamit kini sa pagbalhin og punch file tali sa mga sistema. Kon wala ka kahibalo, dili nimo kini kinahanglan.

---

## 9. DTR page: pagsusi, pagtul-id ug pag-print

Menu: **DTR**.

### 9.1 Pagtan-aw sa DTR sa usa ka tawo
1. Pilia ang **employee**.
2. Pilia ang **Month** ug **Year** (makapili ka usab og range sa adlaw o usa lang ka adlaw).
3. I-klik ang **Show** (o **Apply filters**).
4. Basaha ang table (tan-awa ang 4.3 kon unsaon).

Ang **Sync devices now** mohangyo sa fingerprint machines sa bisan unsang bag-ong punch dayon (para sa mga administrator). Kasagaran kini awtomatiko matag 30 minutos.

### 9.2 Unsay buot ipasabot sa mga status nga pulong

| Word | Meaning |
|---|---|
| **half day** badge | Punch sa buntag ra o sa hapon ra. Maihap nga 0.5. |
| **Short** | Ang tawo nga flexible ang oras wala makakompleto sa gikinahanglan nga oras. |
| **Incomplete** | Naay kulang nga punch nga gikinahanglan (pananglitan walay time-out). |
| **+1** tapad sa oras | Overnight nga shift: ang oras human sa tungang gabii, sa sunod nga adlaw sa kalendaryo. Gi-file kini sa adlaw diin **nagsugod** ang shift. |
| Gilaktawan nga oras (struck-through) | Doble nga pislit (tan-awa ang 9.5). Wala kini giisip ug dili i-print. |
| Orange nga highlight | Gihimo ang usa ka pagtul-id sa HR. |

### 9.3 Pagtul-id sa usa ka adlaw (HR / mga administrator)
Gamita kini kon nakalimot ang tawo og punch, nag-punch sa sayop nga oras, o ang duha ka column sukwahi ang pagkabutang.

1. Sa DTR page, pangitaa ang adlaw ug i-klik ang **Review / correct**.
2. Makita nimo ang **original punches** ug ang upat ka column.
3. Himoa ang pagbag-o:
   - **I-type** ang nawala nga oras sa saktong box.
   - **I-clear** ang sayop nga oras (biyaan nga walay sulod ang box).
   - Gamita ang **Swap** button kon sukwahi ang duha ka column (pananglitan A.M. In ug A.M. Out).
   - I-type ang **Remark** sama sa `LEAVE` o `OB` (official business) kon kinahanglan.
4. **Kinahanglan ka mosulat og Reason for correction.** (Pananglitan: *"Forgot to punch out; confirmed by supervisor Ms. Cruz on 3 March."*)
5. I-klik ang **Save correction**.

Ang pagbag-o natala sa **Corrections made this month** uban sa imong ngalan, karaang value, bag-ong value ug ang rason. Ang **Revert** mobalik sa awtomatikong value bisan unsang oras.

**Panig-ingnan.** Niadtong 12 sa Marso si Ana miabot 8:00, miadto sa lunch 12:00, mibalik 1:00 apan nakalimot og punch out sa 5:00. Gikumpirma sa iyang supervisor nga mibiya siya 5:00. Giabli sa HR kanang adlawa, gi-type ang `5:00 PM` sa *P.M. Departure*, gisulat ang rason, ug gi-save. Ang adlaw maihap na karon isip full day.

### 9.4 Mga remark para sa nawala nga half-day
Kon ang usa ka tawo nagtrabaho sa usa ra ka tunga (pananglitan, buntag ra, ug ang hapon official business), ang correction screen nagpakita og **Remark for P.M. (second half)** nga box. Pag-type og mubo (hangtod 60 ka karakter, pananglitan `Official business`). I-print kini puli sa mga walay sulod nga cell. Ang adlaw maihap gihapon nga **0.5**. Dili ka makadugang og half-day remark sa tunga nga naa nay punch.

### 9.5 Ang duha ka awtomatikong lagda nga angay nimong mahibaloan
1. **10-minute grace:** ang pag-abot hangtod 10 minutos human sa gitakda nga oras giisip gihapon nga sakto sa oras. Kon mas tarong pa niana, ang tibuok nga paglangan maihap nga undertime. (Ang imong shift tingali lahi ang numero.)
2. **15-minute duplicate rule:** kon ang tawo nagpislit sa machine kaduha sulod sa 15 minutos para sa parehas nga katuyoan, ang una ra ang maihap. Ang ikaduha gilaktawan ug dili i-print.

Hinumdomi usab: ang In/Out nga label sa machine wala gikonsiderar. Ang shift ang magdesisyon kon unsay buot ipasabot sa matag punch.

### 9.6 Pag-print sa DTR (HR / mga administrator)
1. Ipakita ang tawo ug bulan sa screen.
2. Pilia ang **Paper**: *Letter* o *Legal / Long*.
3. Pilia ang **Layout**: *2 copies per sheet* (putlon sa dashed nga linya) o *1 copy* kada panid.
4. I-klik ang **PDF / Print** aron maabli kini, o **Download** aron ma-save.
5. I-print sa **100% scale** (ayaw pilia ang "Fit to page").
6. Pirmahi ug i-file.

Ang **mga permanent nga empleyado** nag-print sa Civil Service **Form No. 48**. Ang **ubang status** (casual, contractual, job order...) nag-print sa **non-permanent form**, nga naay *Accomplishment Report* nga column ug linya nga "Total: n days".

**Pag-print og daghang tawo sa usa ka higayon:** abli ang **Bulk print** sa DTR page.
1. Pilia ang **Department / Office**, usa ka **Employment status**, ug/o i-type ang ngalan. Nagkombinar ang mga filter.
2. Mo-tick og piho nga mga tawo, o i-tick ang **Print all N matching the filters**.
3. Pilia ang paper ug layout.
4. I-klik ang **PDF / Print** o **Download**.

Ang **active** nga mga empleyado ra ang apil.

---

## 10. Needs review: nawala o duhaduha nga mga punch

Menu: **Needs review**.

Kini nga lista nagpakita sa mga adlaw nga murag naay sayop (pananglitan, nawala nga punch).

1. Pilia ang **month** ug, kon gusto nimo, usa ka **department**. I-klik ang **Show**.
2. I-klik ang **Fill in** tapad sa usa ka adlaw.
3. Idugang ang nawala nga oras uban ang rason, sama sa Part 9.3.

**Labing maayong batasan:** abli kini nga page **matag Biyernes** ug usab **duha ka adlaw sa dili pa matapos ang bulan**. Walay stress ang pag-print kon walay sulod kini nga lista.

---

## 11. Shifts: pagsulti sa sistema kon kanus-a nagtrabaho ang mga tawo

Menu: **Shifts** (HR ug mga administrator; ang mga supervisor makatan-aw).

Ang **shift** mao ang lagda sa oras sa trabaho. Kon ang tawo **walay shift**, gamiton sa sistema ang default sa opisina (pananglitan 8:00 hangtod 12:00 ug 1:00 hangtod 5:00).

### 11.1 Mga matang sa shift

| Type | Use it for | How a day is judged |
|---|---|---|
| **Fixed** (standard) | Regular nga oras sa opisina | Ang mga punch gipares sa pag-abot, lunch out, lunch in ug pag-biya. Gikuwenta ang late ug sayo nga minutos. |
| **Flexible** | "Trabaho og 8 ka oras bisan unsang oras" | Ang oras nga nagtrabaho kinahanglan moabot sa gikinahanglan nga total. Kon **0 unpaid break** ang *una* ug *katapusan* ra nga punch ang igo-igo. |
| **Non-punching** | Mga tawo nga wala magkinahanglan og attendance check | Ang walay sulod nga adlaw dili absent. Ang mga punch nga naa makita gihapon. |
| **Overnight** (past midnight) | Night crew, pananglitan 10:00 PM hangtod 6:00 AM | Gi-file sa adlaw diin nagsugod ang shift. Ang mga oras sa buntag nagpakita og "+1". |
| **Flexible overnight** | Night crew nga flexible ang oras | Sama sa ibabaw, uban ang gikinahanglan nga oras. |
| **Non-punching overnight** | Night staff nga walay attendance check | Sama sa non-punching. |
| **Device punch records** | Kon gusto nimo ipakita ang mga punch sa machine **eksakto** | Walay gidugang, gikuha o gihukman. Walay lateness. Ang sobra nga mga punch magpundok sa parehas nga column. |

### 11.2 Paghimo og shift
1. I-klik ang **+ New shift**.
2. Pilia ang **type**. Ang form nagpakita lang sa mga setting nga gikinahanglan sa maong type.
3. Pun-a ang mga oras, break ug grace minutes.
4. I-save.

**Panig-ingnan.** "Night Watch": type *Overnight shift*, arrival 22:00, departure 06:00, break 02:00 hangtod 03:00, grace 10. I-save.

### 11.3 Paghatag og shift sa mga tawo
- **Usa ka tawo:** abli ang empleyado, pangitaa ang **Shift assignment**, pilia ang shift ug ang petsa sa **Effective from**.
- **Daghang tawo:** **Shifts → Assign to employees**.

Ang **Effective from** mao ang petsa sa pagsugod. Makatabang kini nga masugdan ang bag-ong iskedyul sa usa ka petsa **nga dili mausab ang mga naunang bulan**. Kon magsapaw ang mga assignment, mmodaog ang **pinakabag-o** nga petsa sa pagsugod.

---

## 12. Uban pang gamit

### 12.1 DAR: Daily Accomplishment Reports (HR / mga administrator)
Ang mga non-permanent nga DTR adunay kolum nga *Accomplishment Report*. Ang matag adlaw nga tinuod nga nagtrabaho ang tawo adunay **eksaktong usa** ka buluhaton.

1. Sa menu, i-klik ang **DAR → + New group**.
2. I-type ang **usa ka buluhaton matag linya** (kutob sa gusto ninyo).
3. Pilia kung kinsa ang para niini (usa o daghang empleyado, o tibuok **department**) ug ang **period**.
4. I-save.

Sa DTR page, pilia kung unsaon pagbutang ang mga buluhaton:
- **Sequential:** ang buluhaton 1 sa unang adlaw sa trabaho, ang buluhaton 2 sa sunod nga adlaw, ug mao nay padayon; magsugod usab gikan sa sinugdanan human sa kataposang buluhaton.
- **Random:** random nga buluhaton matag adlaw. Ang parehas nga pagpili mao gihapon ang ma-print kada higayon. Usba ang **Shuffle #** aron mopili pag-usab.
- **Do not print.**

Aron ibutang ang usa ka buluhaton sa piho nga adlaw, sugdi ang linya sa petsa: `2026-03-12 | Prepared the monthly billing summary`.

### 12.2 Web Clock PINs (Super Admin o mga user nga adunay Web clock access)
1. Sa menu, i-klik ang **Web clock**.
2. I-tick ang mga empleyado ug i-klik ang **Generate temporary PINs**.
3. Mogawas ang listahan nga pwede i-print **kausa ra**. I-print kini ug ihatag ang matag PIN sa tag-iya niini sa pribado nga paagi.
4. Kinahanglan usbon sa empleyado ang PIN sa unang higayon nga mogamit niini.

Aron i-unlock ang usa ka tawo o mag-set og PIN para sa usa ka tawo, ablihi ang maong empleyado ug gamita ang **Web clock-in** nga seksyon. Ang listahan sa **Recent activity** nagpakita sa matag sulay (malampuson o napakyas) uban ang oras ug device.

### 12.3 Users (Super Admin / Admin)
Menu **Users**.
- **Add user:** username, tibuok nga ngalan, password (10+ ka karakter), **role**.
  - Alang sa **Employee** nga role, pilia usab kung kinsang empleyado ang tag-iya sa account.
- **Create accounts for all employees without one:** usa ka klik ra. Ang username mao ang **Employee Device ID** sa tawo, ug ang random nga password ipakita **kausa ra**. Kopyaha o i-print dayon kini.
- **Usba ang password o i-deactivate** ang user sa iyang row.
- Dili ninyo mausab ang inyong kaugalingong role o ma-deactivate ang inyong kaugalingon.

### 12.4 Supervisors (Super Admin, Admin, HR)
Menu **Organization → Supervisors**. Ang matag supervisor adunay card.
1. I-klik ang **Manage**.
2. I-tick ang mga **employees** ug/o **departments** nga ilang gibantayan ug i-klik ang **Save assignment**.
3. Aron hatagan og 24-oras nga dugang access, i-tick ang ilang kinahanglan ug i-save ang grant. Ang **End it now** mohunong niini sa dili pa matapos ang oras.

### 12.5 Settings (Super Admin / Admin)
- **Company name** ug **logo** (PNG, JPG o SVG, hangtod 2 MB). Ang logo makita isip malumo nga background sa sign-in page ug gamay nga marka sa ibabaw.

### 12.6 Hitsura sa page
- Ang **moon/sun** nga button mag-ilis tali sa light ug dark mode.
- Ang **☰** nga button mohatag o mopatago sa side menu. Sa telepono, mosulod ug mogawas kini nga slide.

---

## 13. Kasagarang sayop ug unsaon paglikay niini

| Sayop | Nganong makadaot | Unsaon paglikay |
|---|---|---|
| Nakalimot mag-punch out | Ang adlaw magpakita og **Incomplete** ug basin tunga ra ang maihap | Himoa kini nga batasan: mag-punch out *una pa nimo kuhaa ang imong bag*. Susiha ang imong DTR kada semana. |
| Daghang beses nga punch "aron sigurado" | Ang sobra nga pindot sulod sa 15 minutos dili ihap, apan basin makalibog kanimo | Pindota kausa ra, ug hulata ang beep. |
| Pagpaambit sa imong Web Clock PIN | Basin may mo-punch para nimo ug ikaw ang mananagot | Ipahimutang kini nga sekreto. Usba kung gihunahuna nimo nga may nakahibalo niini. |
| Paggamit og Web Clock PIN nga `123456` | Dili gitugotan (walay sunod-sunod o balik-balik nga numero) | Pili og random nga 6 hangtod 12 ka digit nga numero. |
| Paggamit og mobile data para sa Web Clock | Molihok ra kini sa office network | Konektar sa office nga Wi-Fi. |
| Pagpindot og "wrong mode" sa machine | Walay problema; wala kini ikonsiderar sa system | Ayaw kabalaka, dili na kinahanglan mag-punch pag-usab. |
| Sayop nga pag-type sa Device ID sa pagdugang og empleyado | Dili motugma ang mga punch sa tawo | Ang Device ID kinahanglan **parehas nga numero sa na-enroll sa machine**. Doble-a ang pagsusi. |
| Pagbiya nga walay sulod sa **Reason** sa correction | Dili mo-save ang system | Sulati og klaro nga rason: kinsa ang nagkumpirma ug kanus-a. |
| Pagtul-id sa sayop nga empleyado o bulan | Maghimo og sayop nga record | Tan-awa ang **ngalan ug bulan sa heading sa page** sa dili pa ka mo-klik sa Save. Gamita ang **Revert** kung nasayop ka. |
| Pag-print gamit ang "Fit to page" | Sayop ang gidak-on sa form | I-print sa **100%** sa Letter o Legal. |
| Pagtangtang og department nga gigamit pa | Dili tugotan, o mawad-an og department ang mga tawo | Ibalhin una ang mga tawo, o basaha ang mensahe nga gihatag sa system. |
| Paghatag sa tanan og **Admin** | Sobra ang gahum | Gamita ang pinakagamay nga role nga igo para sa trabaho (Part 16). |
| Wala mo-sign out sa gipaambit nga kompyuter | Makagamit ang uban ingon nimo | Pirmi nga **Sign out**. |
| Pagsulat sa password sa sticky note sa monitor | Mabasa kini sa bisan kinsa | Gamita ang password nga mahinumdoman nimo, o ibutang ang imong notes sa pribadong lugar. |
| Pag-usab sa shift **human** ma-print ang bulan | Mausab ang miaging mga bulan | Gamita ang **Effective from** aron dili matandog ang mga naunang bulan. |

---

## 14. Pag-troubleshoot

Sulayi ang mga lakang **sunod-sunod**. Kung dili gihapon molihok, isulat ang **eksaktong mensahe** ug ang **oras**, ug ipadala kini sa IT.

### 14.1 Dili nako maablihan ang system
1. Anaa ba kamo sa **office network** o Wi-Fi? (Dili mobile data.)
2. Gi-type ba ninyo ang tibuok address, lakip ang `:8081`?
3. Sulayi ang lain nga kompyuter o telepono. Kung molihok, ang problema naa sa inyong unang device.
4. Kung walay makaabli niini, sultihi ang IT: basin gipalong ang server.

### 14.2 "Invalid username or password"
1. Susiha ang **Caps Lock**.
2. I-type ang password nga hinay-hinay. Hinumdomi nga kinahanglan kini 10+ ka karakter.
3. Ang inyong username kasagaran mao ang inyong **Employee Device ID** (ang numero nga gigamit ninyo sa fingerprint machine). Pangutana sa HR kung dili kamo sigurado.
4. Human sa 5 ka kapakyasan, ma-lock kamo sulod sa 15 minutos. Paghulat, o pangayo og tabang sa administrator.
5. Kung nakalimot kamo sa password, pangayo sa administrator nga mag-set og bag-o para kaninyo.

### 14.3 Nawala ang usa ka menu item o button
Normal ra kana. Wala kini apil sa inyong role (tan-awa ang Part 16). Kung *kinahanglan* gyud ninyo kini, pangayo sa administrator nga susihon ang inyong role.

### 14.4 "Forbidden" (403) o "not found"
Misulay kamo pag-abli og page nga dili tugotan sa inyong role (o sa usa ka tawo nga gawas sa inyong team, kung supervisor kamo). Balik sa **Dashboard**.

### 14.5 "Security token missing or expired"
Dugay na kaayo nga bukas ang page. **I-reload ang page** (pindota ang F5) ug sulayi pag-usab.

### 14.6 Wala sa akong DTR ang akong punch
1. **Paghulat og gamay.** Ang mga punch sa terminal moabot kung kolektahon na kini sa system (mga matag 30 minutos). Ang mga punch sa Web Clock makita dayon.
2. I-reload ang DTR page.
3. Tan-awa sa ilalom sa **Attendance**. Kung naa didto ang inyong punch apan gimarkahan og **not linked**, wala ma-link ang inyong Device ID sa inyong employee record. Sultihi ang IT o HR.
4. Kung wala usab kini sa Attendance, basin wala kini girekord sa machine (walay beep?). Pangayo sa HR nga magdugang og correction nga may rason.

### 14.7 Sayop og pipila ka oras ang akong mga oras
Basin sayop ang orasan sa machine. Sultihi ang IT. Ila kining i-ayo; ang **bag-ong** mga punch husto na. Ang daan magpabilin sa pagkarekord ug pwede kining tul-iron sa HR.

### 14.8 Duha ka punch sa parehas nga kolum
Kung ang mga punch nga parehas og matang **sobra sa 15 minutos** ang gilay-on, pareho nga gitipigan ug gi-stack. Pwede kining tul-iron sa HR kung sayop kini.

### 14.9 Ang adlaw nagpakita og "Short" o "Incomplete"
Pangayo sa HR nga ablihan ang **Review / correct** para sa maong adlaw. Sultihi sila kung unsay tinuod nga nahitabo.

### 14.10 Ang Web Clock nag-ingon nga sayop ang akong ID o PIN
1. Susiha nga gi-type ninyo ang inyong **Device ID** (dili Employee ID).
2. I-type pag-usab ang PIN nga hinay-hinay.
3. Kung 5 ka sayop ang nahimo ninyo, ma-lock kamo sulod sa 15 minutos.
4. Kung wala gyud kamo nadawat nga PIN, kinahanglan nga mohatag ang HR.

### 14.11 Dili husto ang pag-print sa PDF
1. Gamita ang **Letter** o **Legal**.
2. I-print sa **100% / Actual size**.
3. Sa print window, i-**off** ang "Headers and footers".
4. Sulayi ang **Download** ug i-print ang na-save nga file.

### 14.12 Katingad-an ang hitsura sa screen
Pindota ang **Ctrl + F5** (hard refresh). Siguroha nga updated ang browser.

### 14.13 Kanus-a motawag sa IT
- Walay makaabli sa system.
- Ang fingerprint machine nagpakita og error o gipalong.
- Daghang tawo ang nawad-an og punch.
- Sayop ang petsa o oras sa machine.

---

## 15. Kanunay nga gipangutana

**Q: Nganong dili hinungdan sa machine kung In o Out ang akong gipili?**
A: Ang system ang nagtino kung unsa ang matag punch base sa inyong oras sa trabaho. Mao nga walay problema kung nasayop ang pagpindot sa button.

**Q: Pwede ba nga may mutangtang sa akong mga punch?**
A: Dili. Ang orihinal nga mga punch dili gayud usbon o tangtangon. Ang HR makadugang lang og *correction* sa ibabaw niini, ug gisulat kini uban ang rason.

**Q: Nganong 0.5 ang ihap sa akong adlaw?**
A: Aduna ra kamoy punch sa usa ka tunga sa adlaw. Pangayo sa HR nga magdugang og remark kung ang laing tunga official business o leave.

**Q: Nakalimot ko og punch. Unsay buhaton nako?**
A: Sultihi ang inyong supervisor ug HR sa samang adlaw. Ang HR magdugang og correction nga may rason.

**Q: Makita ba nako ang DTR sa uban?**
A: Kung tugotan lang sa inyong role (HR, Admin, Viewer; ang mga supervisor sa ilang team ra).

**Q: Gitipigan ba sa system ang akong fingerprint?**
A: Ang mga fingerprint magpabilin sa terminal. Ang system nagtipig lang og mga ngalan, ID ug oras sa punch. Ang pag-import sa mga user file dili gayud mobasa og fingerprint, face data, card o password.

**Q: Nganong sa office ra ko makagamit sa Web Clock?**
A: Aron masiguro nga ang mga punch gikan sa sulod sa office network. Kung gi-block kini para kaninyo apan anaa gyud kamo sa office, sultihi ang IT.

**Q: Pwede ba nako i-print ang akong kaugalingong DTR?**
A: Ang mga account sa Employee ug Viewer dili makapag-print. Ang HR ang mag-print niini para kaninyo.

**Q: Hangtod kanus-a gitipigan ang mga record?**
A: Ang matag bulan nga nakolekta gayud magpabilin sa system. Basin tangtangon sa machine ang daan nga mga record, apan gitipigan sa system ang kopya niini.

---

## 16. Kinsa ang makahimo og unsa (cheat sheet)

**Oo** = gitugotan. **Tan-aw lang** = pagtan-aw ra. Ang dash nagpasabot nga dili available.

| Feature | Employee | Viewer | Supervisor | HR | Admin | Super Admin |
|---|---|---|---|---|---|---|
| Dashboard | Oo (iya ra nga data) | Oo | Oo | Oo | Oo | Oo |
| DTR page | Iya ra | Tan-aw lang (bisan kinsang empleyado) | Pinaagi ra sa 24-hr grant (iyang team) | Oo | Oo | Oo |
| Employees list | - | Tan-aw lang | Tan-aw lang (iyang team) | Tan-aw + usba | Oo | Oo |
| **Add** employees | - | - | - | - | Oo | Oo |
| Attendance | - | - | Tan-aw lang (iyang team) | Oo | Oo | Oo |
| Source device column | - | - | - | Kung naay Web clock access ra | Kung naay Web clock access ra | Oo |
| Needs review | - | - | Tan-aw lang (pwede usbon kung naay grant) | Oo | Oo | Oo |
| Correct DTR | - | - | Kung naay grant | Oo | Oo | Oo |
| Print / download DTR | - | - | Dili gayud | Oo | Oo | Oo |
| Accomplishments (DAR) | - | - | - | Oo | Oo | Oo |
| Shifts | - | - | Tan-aw lang (makapa-assign kung naay grant) | Oo | Oo | Oo |
| Departments | - | - | - | Oo | Oo | Oo |
| Supervisors | - | - | - | Oo | Oo | Oo |
| Devices / Sync history | - | - | - | - | Oo | Oo |
| Users and roles | - | - | - | - | Oo (dili ang mga Super Admin) | Oo |
| Settings (name, logo) | - | - | - | - | Oo | Oo |
| Web clock administration | - | - | - | Kung gihatagan | Kung gihatagan | Oo |

*Katapusan sa User Guide.*
