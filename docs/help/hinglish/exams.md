---
module: M11
title: Exams, exam setup and exam subjects — setting up an exam in three steps
roles: [super_admin, admin, principal]
abilities: [exams.setup, exams.marks, exams.papers, exams.view]
screens:
  - /exams
  - /exams/marks
  - /exams/subjects
keywords:
  - exam
  - exam setup
  - exam subjects
  - class exam subjects
  - copy exam subjects
  - maximum marks
  - theory practical internal
  - periodic test
  - half yearly
  - term exam
  - marks distribution
  - mark distribution
  - periodic test notebook subject enrichment
  - internal assessment
  - theory practical
audience: office, principal
---

# Exams, exam setup aur exam subjects

Exam set karne ke teen step hain. **Examination** mein har step ka apna menu hai:

1. **Exam name** — exam ka naam likhein.
2. **Exam setup** — classes chunein aur marks baantein.
3. **Exam subjects** — har class ke subjects tick karein. Ek baar set, sab exams mein lagu.

Class ke marks aur subjects set hote hi marks bhare ja sakte hain.

## 1. Exam name

1. **Examination → Exam name** kholein. Left mein form hai, right mein list.
2. **Name** likhein, jaise *Half Yearly* ya *Term 1*.
3. **Save** dabayein. **Save and next** Exam setup bhi khol deta hai.

List batati hai kitni classes ke marks aur subjects set hain. **Ready** ka matlab
sab set hain. **Actions** se naam badlein, agle page kholein, marks bharein ya exam
hatayein.

Yahan classes nahi poochhi jaati. Unhe step 2 mein chunte hain.

## 2. Exam setup

**Examination → Exam setup** kholein.

Is page par exam ki classes chunte hain aur marks baantte hain.

1. **Exams** mein ek ya kai exams tick karein.
2. **Classes** mein classes tick karein. **All** sab classes, **Not set** chune hue
   exams ki woh classes jinke marks set nahi hain, aur **None** sab hata deta hai.
3. **Exam marks** zaroori nahi. Likhenge to hisson ka jod utna hi hona chahiye.
4. **Type** mein hissa chunein, jaise *Theory*, aur **Marks** likhein.
   Ek aur row ke liye **+ Add a part** dabayein.
5. **Save marks** dabayein.

Marks har tick kiye exam aur class mein save hote hain. Jo class exam mein nahi thi,
woh jud jaati hai. Jis class ke marks pehle set the, wahan yeh naye aa jaate hain.
Ek bhi class save na ho paaye to kuch save nahi hota, aur message wajah batata hai.

**Hissa list mein nahi hai?** Aakhri hisse ke neeche **+ Add** dabayein.

### Exam list

Sab exams aur classes ek hi list mein hain. **Show** se sirf ek exam dekhein.

Row ke **Actions** par click karein, yeh options milenge:

| Option | Kya karta hai |
|---|---|
| **Edit** ya **Set** | Us class ko form mein kholta hai |
| **Copy** | Wahi marks us exam ki doosri classes ko deta hai |
| **Clear** | Us class ka marks batwara hatata hai. Jin subjects ke apne numbers hain woh bhi hat jaate hain |
| **Remove** | Jab class ke marks set nahi hote tab dikhta hai. Class ko us exam se, uske subjects ke saath, hatata hai |

**Marks entered** ka matlab students ke marks bhare ja chuke hain. Us class ka
batwara nahi badlega.

### Pehle ke tests se marks lena

Misaal: PT, yaani PT-1, PT-2 aur PT-3 mein se best 2.

1. Aisa hissa chunein jo **From earlier tests** gina jaata hai.
2. **Take the marks from** mein tests tick karein. Sirf woh exams dikhte hain jo
   tick ki hui har class deti hai.
3. Ek se zyada test hon to likhein kitne best ginne hain.

## 3. Exam subjects

**Examination → Exam subjects** kholein.

### Class ke har exam ke liye

1. **Class** chunein. **Subjects for** ko **All exams** par rehne dein.
2. Subjects tick karein, ya **Select all subjects** dabayein.
3. **Order** likhein. 1 marksheet aur report card par sabse pehle print hota hai.

Har tick aur order apne aap save hota hai. Class ka har exam upar dikhta hai:

| Kya likha hai | Matlab |
|---|---|
| **Same as class** | Yahan tick kiye subjects hi lagte hain |
| **Has its own subjects** | Alag set hai. Yahan ke tick ise nahi badalte. Same karne ke liye **Use class subjects** dabayein |
| **Marks entered — not changed** | Students ke marks bhare hain, ya marks entry band hai. Yahan ke tick ise nahi badalte |

Baad mein kisi exam mein jodi gayi class ke subjects apne aap aa jaate hain. Subjects
har academic session ke alag hain, isliye naye session mein koi tick nahi hota.

**Copy to other classes** yahi subjects, isi order mein, doosri classes mein jodta
hai. Un classes se kuch hatta nahi.

Sirf woh subjects dikhte hain jo **Settings → Subjects** par **Exams and marks entry**
ke liye tick hain aur class mein padhaye jaate hain. **Pass marks** yahan dikhte hain, badalte wahin hain.

### Sirf ek exam ke liye

**Subjects for** mein exam chunein aur tick ya order badlein. Uske baad us class ke
liye woh exam apne subjects alag rakhta hai.

### Ek subject ke alag marks

Misaal: sab subjects 100 mein se hain, par IT mein Theory 50 + Practical 50.

1. **Subjects for** mein exam chunein.
2. Subject ki row par **Give it its own** dabayein.
3. Har hisse mein marks likhein. **0** us hisse ko chhod deta hai.
4. Naya hissa chahiye to **Add a part for this subject only** mein chunein, marks
   likhein aur **Add** dabayein.
5. **Save** dabayein. **Use the class's split** wapas class jaisa kar deta hai.

Sirf us exam aur class ka woh subject badalta hai. Uske marks bharne ke baad yeh
nahi badlega.

## Kuch na chale to

| Kya dikhta hai | Kya karein |
|---|---|
| Subject list mein nahi hai | Settings → Subjects par *Exams and marks entry* tick karein, aur dekhein class mein woh subject hai |
| "Marks are already entered for … so it cannot be taken out" | Us exam mein students ke marks bhare hain, isliye subject rahega |
| "Marks are already entered for … so its marks distribution stays as it is" | Us class ka tick hatayein aur baaki save karein |
| "Save these marks first, or press Cancel" | Aap marks likh rahe the. Save ya Cancel karke doosri row kholein |
| "The parts add up to …" | Kisi hisse ke marks ya exam marks badlein |
| "Class VI does not sit Periodic Test 2…" | Us test ka tick hatayein, ya us class ko alag set karein |
| All exams mein tick subject ek exam mein nahi hai | Us exam ke apne subjects hain ya marks bhare hain. *Subjects for* mein use chunein |
| Class hatate samay "… takes its marks from …" | Pehle doosre exam mein woh hissa badlein |

Yeh pages kaun use karega, woh **System → Permissions** par set hota hai.
