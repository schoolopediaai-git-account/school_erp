---
module: M12
title: Exam reports — class sheets, report cards, UDISE+ and toolsheets from the marks
roles: [principal, vice_principal, head_of_department, admin, office]
abilities: [exams.reports, "exams.reports:edit"]
screens:
  - /exams/report/all-class
  - /exams/report/marksheet
  - /exams/report/ia-9-10
  - /exams/report/combine
  - /exams/report/cards
  - /exams/report/layouts
  - /exams/report/udise
  - /exams/report/toolsheets
  - /exams/report/notes
  - /exams/report/rules
keywords:
  - exam reports
  - consolidated sheet
  - con all class
  - all marksheet
  - print blank marksheet
  - ia 20 sheet
  - combine 11-12
  - report card
  - report card layout
  - upload report card
  - pre-printed report card
  - udise exam report
  - toolsheet
  - promoted to
  - remark on report card
  - height and weight
  - division
  - rank
  - card alignment
  - test print
audience: office, exam in-charge, principal
---

# Exam reports

Sidebar mein **Exam reports**. Purana ERP Marks register se jo reports print karta tha, woh
sab ek jagah: class sheets, report cards, UDISE+
list aur toolsheets. Har figure marks se **usi samay** nikalta hai **jab aap
report kholte hain**. Kuch store nahi hota, isliye register mein theek kiya gaya mark
agli print mein dikhta hai.

Har report sidebar mein **Exam reports** ke neeche alag entry hai, aakhir mein
**Report notes**, **Report layouts** aur **Report rules** ke saath. Report
layouts aur Report rules sirf unhe dikhte hain jinke paas page ka **Edit** hai.

## 1. Reports — report kholna

Sidebar mein report chunein. Uska page ek line mein batata hai ki ye kis kaam ka hai, aur
purane ERP ka kaun sa menu item iski jagah aaya, aur sirf wahi poochta hai jo us report ko chahiye.
**Toolsheets** ek page hai jismein teen prakaar hain — Subject-wise, Grades aur Skills by
category — upar chune jaate hain.

| Report | Ye kis kaam ka hai | Kya poochta hai |
|---|---|---|
| **Consolidated — all class** (purana *CON. All Class*) | Ek section ke liye ek exam: har subject ka har hissa, total aur grade, har student ki jaankari ke saath. Cards print karne se pehle check karne wali sheet | Ek exam, class, section, students, **students a page** (1 se 10, purana default 2) |
| **All marksheet** (purana *All Marksheet*) | Exam ka ek hissa (jaise *Periodic Test 1*), saare subjects ek line mein. Teachers ke haath se marks likhne ke liye khaali print karne ko **Blank** tick karein | Ek exam, class, section, **Marks of**, Blank |
| **Consolidated — IA and exam** (purana *CON. 9-10 CBSE (20)*) | Har student ki ek line: har subject ka internal assessment likhit paper ke saath, Board ke IA upload ke liye | Ek exam, class, section. Sirf woh classes milti hain jinke exam mein likhit paper ke alawa koi hissa hai |
| **Consolidated — exams combined** (purana *CON. Combine 11-12*) | Do ya zyada exams saath-saath, theory aur practical, grand total, percentage, division aur rank ke saath | Exams (ek ya zyada tick karein), class, section, stream |
| **Report cards** (purana *Report Card 1 & 2 / 3 to 5 / 6 to 8 / 9 to 12*) | Har student ka card, class ke **report layout** se print — school ka apna card, har value wahin jahan rakhi gayi (section 5) | **Exam 1, Exam 2, Exam 3**, class, section, stream, **Result date**, **School reopens**, **Print on plain paper** |
| **UDISE+ exam report** (purana *UDISE Exam Report*) | Har student ki ek line, exam total aur percentage ke saath, aur woh ginti jo UDISE+ maangta hai | Exams, class, section, **File** (PDF ya Excel) |
| **Toolsheet — subject-wise** | Teachers ke liye har subject ki Excel sheet: neeche students, aage hisse unke maximum ke saath | Ek exam, class, section, subject (ya har subject, har ek ki sheet), **With the marks already in** |
| **Toolsheet — grades** | Grade wale subjects ki Excel sheet | Ek exam, class, section, marks ke saath ya khaali |
| **Toolsheet — skills by category** (purana *Co-Scholastic (1 to 2)*) | Grade wali skills ki ek category ki Excel sheet | Ek exam, class, section, **Category**, marks ke saath ya khaali |

Aam chunav:

- **Exam(s)**: sirf woh exams dikhte hain jinka marks distribution hai. Exam ke naam ke baad *— no
  marks yet* ka matlab hai uske liye kuch type nahi hua. Jahan
  sheet kai exams leti hai, unhe tick karein; woh usi kram mein print hote hain jismein session
  unhe rakhta hai, aap chahe kisi bhi kram mein tick karein. Report cards alag hain —
  neeche dekhein.
- **Class**: sirf woh classes jo aapke chune har exam ko deti hain.
- **Section** aur **Class** do alag lists hain. **All sections** poori
  class ko ek report par rakhta hai. Ek section wali class use khud chun leti hai.
- **Stream** tab dikhta hai jab section mein stream wale students hon (XI–XII).
  Khaali ka matlab har stream.
- **Students**: *Studying now*, *Left, with a TC*, ya *Both*.

Jab sab chun liya jaaye, **Open PDF** report ko nayi tab mein kholta hai, print ke liye
taiyaar; Excel report download hoti hai. Tab tak page batata hai ki abhi kya
chunna baki hai.

### Report cards

Card us **report layout** se print hota hai jo Report layouts par class ko diya gaya hai
(section 5). Page batata hai kaun sa: *Class VIII prints from the layout "Classes
VI to VIII"*, **Open the layout** ke saath. Jis class ka layout nahi, use chetavni
aur Report layouts ka link milta hai; layout milne tak uske cards print nahi hote.

**Exam 1, Exam 2, Exam 3** — kram zaroori hai. Layout kisi exam ki values
(uski marks table, uska total) *Exam 1*, *Exam 2* ya *Exam 3* ki tarah rakhta hai:
layout ki Exam 1 values yahan chune pehle exam ko print karti hain, Exam 2 values
dusre ko, Exam 3 values teesre ko. Term card ke liye ek exam chunein, year card ke liye do
ya teen. Exam 1 chunne ke baad Exam 2 khulta hai; koi jagah khaali karne par baad wale
upar aa jaate hain.

**Print on plain paper (with the layout picture)** upload kiya card values ke neeche print
karta hai — saade kaagaz ke liye. Untick ho to sirf values print hoti hain, school ke
apne chhape cards par. Ye layout ke kehne ke hisaab se shuru hota hai.

Ek PDF mein zyada se zyada 100 cards hote hain. Badi class ke liye page yahi batata hai aur **Print
all cards** section (ya stream) ka intezaar karta hai; har student ka apna **Print**
phir bhi chalta hai.

Page section ke students ki list bhi dikhata hai: roll, naam, admission no.,
attendance, total, percentage, division, rank aur promoted to. Row par **Print**
us student ka card print karta hai; **Print all cards** poora section print karta hai. Jab
student ka percentage nahi hota, list kaaran batati hai: *Absent*, *Below pass mark* ya
*Marks missing*.

## 2. Figures ka matlab

Ye niyam har sheet aur card par ek jaise hain.

| Figure | Kaise nikalta hai |
|---|---|
| **Subject total** | Type kiye gaye hisson ka seedha jod, jaise PT 7 + Notebook 5 + SE 5 + Term 46 = 63. Koi weighting nahi |
| Kisi hisse mein **AB** | Subject ka total aur grade chhod diye jaate hain: sheets par `--`, I–VIII cards par `-`. Hissa khud waise hi print hota hai jaise type hua |
| Koi hissa abhi **khaali** | Wahi: mark type hone tak subject ka total chhoda jaata hai |
| **Grade** | Subject ke total se, us grade scale par jo use cover karta hai (Examination → Grade scales). Grade wala subject type kiya grade print karta hai |
| **Grand total** | Chune exams mein har marks wale subject ka total. Yahan AB aur khaali 0 ginte hain |
| **Percentage** | Grand total ÷ student ke subjects ka maximum × 100 |
| **Theory pass mark** | Kisi subject ki theory uske theory maximum ke 33 % se kam ho (neeche round, 70 mein 23 pass, 22 fail), to fail hai |
| **No percentage** | AB, pass mark se kam theory, ya abhi bhi gayab mark wale student ko percentage, division ya rank nahi milta. Sheet `--` dikhati hai |
| **Division** | Percentage se: 75 se *Dist.*, 60 se *I*, 45 se *II*, 33 se *III* (Rules par badlein) |
| **Rank** | Report ke students mein, percentage ke hisaab se. Barabar percentage wale ek rank baant-te hain aur agla chhoot jaata hai (I, I, III). Sirf top 3 ko milta hai (Rules par badlein) |
| **Pichhle tests se nikla periodic test** | Upar round, jaise purana ERP karta tha (Rules par badlein) |
| **Attendance** | Roz ke attendance register se present din / mark kiye din, session shuru se chune aakhri exam ke ant tak |

## 3. Report notes — promoted to, remark, height aur weight

Report cards aur all-class sheet inhe marks ke saath print karte hain. Ye
session ke liye ek baar type hote hain aur har report inhe use karti hai.

1. **Class** aur **Section** chunein.
2. Student ki row par **Promoted to**, **Remark**, **Height (cm)** aur **Weight (kg)**
   bharein.
3. Us row par **Save** dabayein. Jo row badli par save nahi hui, woh
   *Not saved* dikhati hai.

Galat value save nahi hoti, aur box ke neeche kaaran dikhta hai: height
30 se 250 cm, weight 5 se 200 kg, promoted to zyada se zyada 60 akshar, remark
zyada se zyada 500 akshar. Khaali box woh note hata deta hai.

**Fill promoted to with** school ke kram mein agli class is section ke saath suggest karta hai,
jaise *Class IX-A*. Zaroorat ho to text badlein, phir **Fill the
empty ones** dabayein. Ye har us student ko save karta hai jiska promoted to abhi khaali hai. Jo boxes
pehle se bhare hain, jaise *Detained*, woh bane rehte hain.

Page ke **Edit** ke bina notes padhe ja sakte hain par badle nahi. Session
band hone ke baad koi inhe nahi badal sakta.

## 4. Rules

Ye page sirf unhe dikhta hai jinke paas page ka **Edit** hai. Badlav har
report par agli baar kholne se laagu hota hai.

- **Divisions**: ek naam aur woh percentage jahan se ye shuru hoti hai. Rows jodein ya hatayein.
  Sabse neeche wali se kam par koi division nahi. Do divisions ek hi
  percentage se shuru nahi ho sakti.
- **Theory pass mark (%)**: khaali ka matlab theory ki koi seema nahi.
- **How many get a rank**: purani sheets ki tarah 3; 0 sabko rank deta hai.
- **Rank written as**: I, II, III ya 1, 2, 3.
- **A mark worked out from tests**: upar round (purana ERP), aadhe se upar round, ya
  do decimal rakhein.

## 5. Report layouts — school ka apna card

Ye page sirf unhe dikhta hai jinke paas page ka **Edit** hai. Layout school ka
report card hai jaisa woh chhapta hai, har value us par rakhi hui, classes ki ek range ke liye
— jaise *Classes I to V*, *VI to VIII*, *IX to XII*.

**New layout** naam, **paper** (A4, A3, Letter) aur kis taraf
seedha, kaun si **classes** ise print karti hain, aur kya **upload ki gayi picture values ke
neeche print karni hai (plain paper)** poochta hai. School ke jitne prakaar ke card hain utne
layouts banayein.

Classes ek range hain: **From class** aur **To class** chunein (To kabhi From se
pehle nahi) aur unke beech ki har class tick ho jaati hai. Ya neeche ek-ek karke classes
tick karein — jab ticks classes ki ek lagataar line hon to range uske saath chalti hai. Ek class
ek hi layout se print hoti hai: jo class kisi aur layout mein hai woh *In "…"* dikhati hai, aur
save se pehle form saaf batata hai kya badlega — *Class VI moves from "Primary
card".* List har layout ki classes range ki tarah dikhati hai, *Class I – Class V*,
ya alag-alag classes jab woh lagataar na hon.

**Start from a sample** values rakhe hue taiyaar card ko install karta hai; baad mein
uske pages par apna card upload karein.

**Edit** designer kholta hai (laptop ya desktop par — phone par page
sirf details aur test print deta hai):

1. **Add page** — khaali card ka scan ya photo (PNG ya JPG), ya PDF.
   PDF ke pages aapke computer par pictures mein badle jaate hain, har page ek. Zyada se zyada
   chaar pages, har picture 10 MB. **Replace**, **Earlier**, **Later** aur
   **Remove** dikh rahe page par kaam karte hain. Picture badalne se har value
   wahin rehti hai jahan rakhi thi; page hatane se us par ki values hat jaati hain. Jo picture
   paper ke aakar ki nahi hai, use fit karne ke liye kheencha jaata hai, aur designer
   yahi batata hai.
2. Baayein **Values** se koi value page par kheenchein — student ka naam,
   roll no, marks table, grand total, apna text. Ya use dabayein taaki woh
   dikh rahe hisse ke upar-baayein aa jaaye.
3. Box ko hilane ke liye kheenchein; size badalne ke liye uska kona kheenchein. Box chuna ho to
   arrow keys use ½ mm (Shift ke saath 5 mm) hilati hain aur Delete use hatata hai.
   **Snap to 1 mm** ise poore millimetre par rakhta hai; **5 mm grid** grid banata hai.
4. Chune box ki settings values ke upar dikhti hain: exam ki values ke liye kaun sa exam dikhata hai
   (**Exam 1, 2, 3**); text ka size, alignment aur bold;
   mm mein jagah, jo aap type kar sakte hain; table ke columns, kram mein, har ek ki
   chaudai ka hissa (2 ka matlab 1 se do guna chauda — columns ko card ki chhapi
   lines se milane ke liye), row ki unchai aur heading row; category table kaun si subject category
   dikhati hai; date kaise likhi jaaye. **Duplicate** thik neeche ek copy banata hai — jaise agle exam ki table.
5. **Save layout** (ya Ctrl+S) dabayein. Jo box print nahi hoga — paper se bahar,
   bina column ki table, bina kuch likhe text — woh mana hota hai, aur kaaran
   uska naam batata hai. Bina save kiye jaane par pehle poochta hai.

Designer ke neeche **Test print** layout se ek student ka card print karta hai
jaisa aakhri baar save hua, har box ki outline aur neeche picture ke saath:
class, section, student aur exams chunein. Ise khaali card ke saath milakar dekhein kya
hilana hai.

## Purane ERP se kya alag hai

- **Har report ke liye ek hi engine.** Purane ERP mein *CON. 9-10*
  sheet aur card ka IA ek mark se alag ho sakta tha, aur combined
  sheet ka rank card se alag ho sakta tha. Yahan har report wahi figures padhti hai.
- **Rank** hamesha section ko percentage se ginta hai, chahe ek exam chuna ho ya
  kai. Purani combined sheet ek exam ke saath ajeeb rank deti thi
  (I ya II ke bina III). Barabar wale ek rank baant-te hain.
- **Attendance** roz ke register se aati hai, type kiye box se nahi.
- **Divisions, pass mark, ranks aur rounding** settings hain, purani values se
  shuru. Purane ERP mein ye code mein the.
- **Dikhayi gayi classes aur exams** sirf wahi hain jo report ke liye theek hain.
  Purana ERP har card aur toolsheet par har class deta tha.
- **Excel exports aur toolsheets chalte hain.** Purane ERP mein har ek
  *Student Not Found* ke saath fail hota tha.
- **Report layouts** fixed cards aur purane *Edit Margins*
  pop-up ki jagah hain: school apna card upload karta hai aur us par har value rakhta hai,
  test print ke saath.
- Infix ki apni reports (Tabulation Sheet, Merit List, Progress Card, Mark Sheet
  Report, Previous Result) dobara nahi banayi gayi. Unhone is school ke liye kabhi kuch nahi banaya,
  aur Results woh kaam karta hai jiske liye woh thi.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| "No exam this session has a marks distribution yet" | Kisi exam ke hisse set nahi hain | Office unhe Examination → Marks distribution par set karta hai |
| Class list mein koi class nahi | Koi class aapke chune har exam ko nahi deti, ya IA sheet ke liye kisi class mein likhit paper ke alawa koi hissa nahi | Kam exams chunein, ya woh exam chunein jismein IA hisse hain |
| "… has no marks distribution in …" | Class exam deti hai, par uske hisse set nahi | Us class ka marks distribution set karein |
| "No marks are entered … yet" | Us exam mein class ke liye kuch type nahi hua | Marks register ya Marks entry par marks bharein; report phir bhi khaali boxes ke saath khulti hai |
| **Open** grey hai | Abhi kuch chunna baki hai | Uske saath ki line batati hai kya |
| Subject `--` ya `-` dikhata hai | Koi hissa AB ya khaali hai | Marks register check karein |
| No percentage, *Below pass mark* | Theory pass mark se kam hai | Yahi hona chahiye; Rules par pass mark tabhi badlein jab school ka niyam alag ho |
| "Height is in centimetres, 30 to 250." | Height box range se bahar hai | Height cm mein likhein |
| Promoted to card par nahi | Type kiya par save nahi kiya | Row par Save dabayein |
| "… has no report layout, so its cards cannot print" | Kisi layout mein ye class nahi | Report layouts → kisi layout ko class dein (Details), ya naya banayein |
| "The layout … has no pages yet" | Layout bana par card upload nahi hua | Report layouts → Edit → Add page |
| "That is … cards — more than 100 print at once" | Poori class ek PDF ke liye bahut badi hai | Section ya stream chunein aur section-dar-section print karein |
| Values card ke boxes se bahar print hoti hain | Box wahan nahi jahan card par jagah hai | Report layouts → Edit, box hilayein, Save, phir Test print |
| Box dusra exam print nahi karta | Box Exam 1 par set hai, ya sirf ek exam chuna | Box chunein aur **Exam 2** set karein; print karte samay do exams chunein |
| Sidebar mein Report rules nahi | Aapke paas page ka Edit nahi | Admin se kahein (Settings → Permissions) |
