---
module: M12
title: Results and report cards — making, checking, publishing, printing
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher]
abilities: [exams.results, results.manage, results.remarks]
screens:
  - /exams/results
keywords:
  - result
  - report card
  - marksheet
  - rank
  - merit list
  - compartment
  - tabulation
  - publish result
  - remark
  - weightage
  - term result
  - annual result
audience: office, principal, class teachers
---

# Results

**Examination → Results** kholein. Result woh hai jo report card par jaata hai — *Term 1*,
*Annual*. Admin aur principal results set up karte hain, banate hain aur publish
karte hain. Heads aur class teachers inhe padhte hain, aur class teacher har
student ka remark likhta hai.

## Result set up karna

**Add result**:

| Box | Iska matlab |
|---|---|
| Name | *Term 1*, *Annual* |
| Report card heading | Card ki heading kya ho; khaali ho to naam |
| Exams and their weight | Kin exams se ye banta hai — *Term 1* 40 aur *Term 2* 60, ya ek exam 100 par |
| Classes | Kin classes ke liye hai |
| Compartment up to | Student kitne subjects mein fail hokar bhi compartment pa sakta hai. Khaali: koi compartment nahi |
| Attendance needed (%) | Isse kam par student *not eligible* hai. Khaali: koi niyam nahi |

## Kaise nikalta hai

- **Subject ke marks** uske exams ka weighted average hain. *Term 1* 40
  aur *Term 2* 60 ke saath, 100 mein se 90 aur 80 milkar **100 mein se 84** bante hain. Absent kuch nahi
  ginta. Jo subject report card par hai par kisi exam mein nahi, woh chhod diya jaata hai.
- **Total** marks wale subjects ka jod hai; **percentage** woh
  total unke maximum par. Seedhe grade wale subjects dikhte hain par jude nahi jaate.
- **Grades** **Grade scales** se aate hain: marks wala subject apne marks scale par,
  grade wala subject apne aakhri exam se.
- **Pass hona:** pass mark wale har subject (Subjects → Pass marks) mein woh mark
  laana zaroori hai. Grade wale aur bina pass mark wale subjects isse tay nahi karte.
  - Sab pass: **Passed**.
  - Compartment seema se zyada subjects mein fail nahi: **Compartment**.
  - Warna: **Not passed**.
- Kahin bhi **Marks missing**: result abhi tay nahi hua.
- **Rank** pass hone walon ko percentage se milta hai. Barabar percentage wale ek
  rank baant-te hain, aur agla chhoot jaata hai — 1, 1, 3. Section ka rank bhi dikhta hai.

## Banana aur publish karna

1. Marks bhar jaane ke baad **Make results** dabayein. Sab nikal kar store ho jaata hai.
2. Class check karne ke liye ise **Open** karein — tabulation har subject, total,
   percentage, grade, rank aur result dikhata hai. Jahan mark nahi hai wahan *missing* dikhta hai.
3. Zaroorat ho to Marks entry par marks theek karein, phir **Make again** dabayein. Remarks bane rehte hain.
4. **Publish** dabayein. Publish hua result read-only hota hai aur app wahi dikhata hai;
   badalne ke liye **Unpublish** karein.

Result banate samay store hota hai. Baad mein mark badalne se tab tak kuch nahi badalta
jab tak result dobara na banaya jaaye.

## Remarks

Section ka **class teacher** har student ke saath remark likhta hai aur
**Save** dabata hai. Admin aur principal koi bhi likh sakte hain. Result publish hone ke baad
remarks band ho jaate hain.

## Report cards

- Student ke saath **Report card ↗** unka card PDF ki tarah kholta hai.
- **All report cards (PDF)** poori class — ya chuna section —
  ek file mein maangta hai, har ek ka ek page. Ek class chaalis pages ki PDF hoti hai, isliye ye **background
  mein banti hai**: file **Report card files** ke neeche pehle *Waiting*,
  phir *Ready* dikhti hai, aur **Download** use kholta hai. Jab tak file ban rahi hai, page
  khud refresh hota rehta hai.
- Bani file **ek hafte** tak rakhi jaati hai; download link **30 minute** chalta hai.
  Dobara banane mein kuch second lagte hain.
- Ek saath paanch files intezaar kar sakti hain. Agar woh *Waiting for the queue* par hi rahein, to
  school ka cron nahi chal raha — docs/DEPLOY.md dekhein.

Card ke upar school ka **letterhead** hota hai — **Settings → School details** par
upload kiya print header, ya woh na ho to school ke logo, naam, pate, contact aur
affiliation se bana header. Wahi letterhead school ki har print mein
use hota hai.

Card kya print karta hai, aur kis kram mein, ye uska **design** hai: result set up karte samay
*Report card design* mein ek chunein, ya school ke default ke liye khaali chhodein.
Results ke upar **Report card designs** inhe banata aur
badalta hai — [Report card designs](report-card-designs.md) dekhein. Standard
design school, student, report card ke hisse ke hisaab se har subject har exam ke
marks ke saath, grades, total, percentage, rank, result, attendance aur
remark dikhata hai, class teacher aur principal ke sign ki lines ke saath.

## Ek nazar mein class, aur office ki sheets

Tabulation ke upar **Class summary** (jab tak aap na kholein, band) poori
class aur har section ki jaankari deta hai — kitne baithe, pass hue, compartment aaya ya
pass nahi hue, pass percentage, average aur sabse zyada — aur har
subject ki: pass percentage, average, sabse zyada, sabse kam, kitne absent the aur
kitno ko kaun sa grade mila.

Ye figures result **banate samay** nikalte hain, har baar kholne par nahi,
aur *Figures as of …* line batati hai kab. Ye har raat bhi dobara bante hain.
Agar koi number result se purana lage, to result dobara banayein — ya
server chalane wale se `php artisan exams:rebuild-summary` chalwayein.

Jis subject ka pass mark nahi (jaise Moral Science), uska pass percentage nahi dikhta: woh
kisi ko pass ya fail nahi karta.

Class ke saath ke buttons:

| Button | Aapko kya milta hai |
|---|---|
| **Tabulation sheet** | Class ek landscape page par: har student ek row, har subject ek column (short codes, neeche key ke saath), total, %, grade, rank, result, class ke figures aur class teacher, exam controller aur principal ke sign ki lines |
| **Consolidated** | Is session ke sabhi bane results saath-saath — *Term 1*, *Term 2*, *Annual* — har ek ke marks, %, grade aur result, har student ki ek line |
| **All report cards (PDF)** | Background mein banta hai; upar *Report cards* dekhein |

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| "Make the results before publishing them." | Abhi bana nahi | Pehle results banayein |
| "… is published. Unpublish it …" | Ye read-only hai | Unpublish, badlein, dobara banayein, publish |
| Student ke liye *Marks missing* | Koi mark ya grade nahi bhara | Marks entry par bharein aur dobara banayein |
| Grade nahi dikh raha | Koi grade scale laagu nahi | Grade scales par ek set karein |
| "The remark is written by the class teacher." | Aap is section ke class teacher nahi | Class teacher ya principal se kahein |
| File *Waiting for the queue* par hi hai | Queue ko koi khaali nahi kar raha | `schedule:run` chalane wali cron entry check karein |
| "Nobody in that class has a result." | Us class ka result nahi bana | Results banayein, phir dobara maangein |
| Download link kehta hai page expire ho gaya | Links 30 minute chalte hain | Download dobara dabayein |
| *Class summary* nahi hai | Is class ka result nahi bana | Results banayein |
| Tabulation sheet ya Consolidated "not found" page kholta hai | Us class ya section mein abhi kisi ka result nahi | Results banayein, ya koi aur section chunein |
| "… is closed. Its marks and results cannot change …" | Saal band ho chuka hai | Session dobara kholein, ya badlav chalu saal mein karein — [Promotion](promotion.md) dekhein |
