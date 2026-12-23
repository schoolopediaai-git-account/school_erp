---
module: M03
title: Students — the register, admitting, editing, removing, exporting and photographs
roles: [super_admin, admin, principal, clerk, receptionist, accountant, teacher, parent]
abilities: [students.view, students.export, students.photos]
screens:
  - /students
  - /students/create
  - /students/{id}/edit
  - /students/photographs
keywords:
  - student
  - student board
  - change student board
  - students
  - student list
  - register
  - find a student
  - search student
  - new admission
  - add student
  - admit student
  - edit student
  - change student details
  - remove student
  - delete student
  - export students
  - excel
  - student excel with parents
  - siblings
  - brother
  - sister
  - parent id
  - link sibling
  - rte students
  - concession students
  - roll number
  - renumber rolls
  - documents
  - upload document
  - photograph
  - student photo
  - parent photo
  - naya student
  - bachcha add
  - student kaise add karein
  - student add karna
  - student edit kaise
  - student hatana
  - student delete kaise
  - student ki list
  - excel nikalo
  - bhai behan
  - photo lagana
  - photo kaise lagayein
  - roll number badalna
audience: office, teacher, principal
---

# Students (vidyarthi)

**Academics → Students** abhi ke academic session ka register hai. Office staff ko har student
dikhta hai. Teacher ko sirf un classes ke students dikhte hain jo wo padhata hai (classes
**Timetable setup** par di jaati hain). Parent ko sirf apne bachche dikhte hain, aur wo sirf
padh sakta hai.

## Student dhoondhna

1. **Academics → Students** par jaayein.
2. **Search** mein naam ya admission number likhein. Likhte-likhte list chhoti hoti jaati hai.
3. Ek class dekhne ke liye **Class** mein use chunein. Phir **Section** mein section chunein
   — dono alag hain, aur class chunne tak **Section** grey rehta hai (*Pick a class
   first*). Poori class dekhne ke liye **Section** ko *All sections* par rehne dein.
4. Jaise sirf active students dekhne ke liye **Status** use karein, aur taiyaar hisse ke liye
   **Show**: *RTE students*, *Students with siblings* ya *Students with a concession*.
5. Sort karne ke liye column heading (**Adm. no**, **Student**, **Class**, **Roll no**,
   **Father / guardian**, **Status**) par click karein; ulta karne ke liye dobara click karein.
6. Saare filter hatane ke liye **Clear** dabayein.

Filters ke paas ki ginti batati hai kitne students mile. Filters page ke address mein rehte
hain, isliye refresh, back button ya saathi ko bheja link wahi list kholta hai.

## Student ki details dekhna

1. **Academics → Students** par student ki row (ya unke naam) par click karein.
2. Ek side panel khulta hai jismein unki photo, class aur status, aur ye hisse hote hain:
   **School**, **Personal**, **Parents and guardians**, **Address and
   emergency**, **Health** (jab kuch record ho) aur **Documents**.
   Yahan Aadhaar chhupa hua dikhta hai.
3. Agar bachche ke bhai ya behen school mein hain, to **Brothers and sisters** unhe dikhata
   hai. Kisi ka record usi panel mein dekhne ke liye **Open →** dabayein.
4. **Documents** ke neeche kisi document par click karke use naye tab mein kholein.
5. Panel ke neeche buttons hain **Edit record**, **Transfer
   certificate**, **Character certificate** aur, sabse daayein laal mein,
   **Remove student**. Aapko sirf wahi dikhte hain jo aapka role allow karta hai.

Panel mein khud kuch nahin badalta — badlaav **Edit record** se hote hain.

Doosri screens se — Collect fees, fee assignment, RTE claims, transfer aur character
certificates, marks register — kisi bhi side panel mein student ke naam par click karke
unka record yahan naye tab mein kholein.

## Naya student jodna

<!-- ability: students.view:add -->

1. **Academics → Students** par jaayein aur **New admission** dabayein.
2. Step **Admission**: **Date of admission** (default mein aaj) aur **Admission type** dekhein,
   aur **Class** chunein. Pata ho to **Section** chunein (khaali chhod sakte hain). **Stream**
   class XI aur XII ke liye hai. Laagu ho to **Roll number**, **House** aur
   **Admission under RTE … quota** bharein (percentage school ka apna hai, **System → School
   details** se). **Board registration** ke neeche **Board** dekhein — ye sirf
   **System → School details** par tick kiye boards dikhata hai aur school ke main board se
   shuru hota hai; agar student kisi aur board mein padhta hai to wo chunein. Phir agar ho to
   **APAAR ID**, **PEN** aur **Board registration number** bharein.
   **Admission number** preview ki tarah dikhta hai — save karne par system deta hai, kabhi
   likha nahin jaata. (Student save hone ke baad ise **Edit** par theek kar sakte hain —
   *Student edit karna* dekhein.) **Continue** dabayein.
3. Step **Student**: **First name** aur **Last name** (aur **Middle name** agar ho) bilkul
   janm praman patra jaisa likhein — ye marksheet aur TC par chhapte hain. **Date of birth**,
   **Gender** aur **Category** (ye zaroori hain) aur baaki jo details hain bharein. Jo
   **Statutory flags** laagu hon unhe tick karein; agar **CWSN — child with special needs**
   tick karein, to **UDISE number** field aata hai aur zaroori ho jaata hai. **Continue**
   dabayein.
4. Step **Parents**: agar bhai ya behen pehle se yahan padhte hain, to pehle **Parent
   already in this school?** use karein — **Parent's mobile number** mein parent ka mobile
   number (ya Parent ID, bachche ka naam ya admission number) likhein aur **Find** dabayein,
   phir sahi parivaar par **Link** dabayein. Parents aur pata form ke khaali fields mein copy
   ho jaate hain; unhe dekhein. Nahin to **Father** (**Full name** aur **Mobile number**
   zaroori hain) aur **Mother** (**Full name** zaroori hai) bharein. **Continue** dabayein.
5. Step **Address**: **Permanent address** bharein — **House / flat number and
   street**, **State**, phir **District**, **City / town / village** aur **PIN
   code**. **Emergency contact** ke neeche **Who to call** chunein: *Father* ya *Mother*
   Parents step se unka naam aur mobile leta hai; *Someone else* **Contact name**,
   **Relationship** aur **Mobile number** maangta hai. **Continue** dabayein.
6. Step **Previous school**: transfer admission ke liye **School name** aur **TC
   number** zaroori hain; **Board**, **Last class attended** aur **TC date** bhi bharein.
   Naye admission ke liye khaali chhodein. **Continue** dabayein.
7. Step **Health & other**: agar ho to **Known allergies** aur **Chronic conditions** bharein,
   zaroorat ho to **Requires school transport** tick karein, aur **Fee concession** aur
   **Status** (default mein active) set karein. **Continue** dabayein.
8. Step **Documents** kehta hai *Save first* — documents tabhi jud sakte hain jab student ban
   jaaye. **Admit student** dabayein.
9. Ek message admission number ke saath confirm karta hai ki student ka admission ho gaya, aur
   form phir se **Documents** step par khulta hai. **Document type** chunein, **File** chunein,
   aur **Upload document** dabayein. Har document ke liye dohrayein (janm praman patra, pate
   ka saboot, photo…).

Baayein kisi bhi step par click karke wahan ja sakte hain, lekin aage jaane par beech ke steps
phir bhi check hote hain. **Back** kabhi kuch check nahin karta. Agar koi field galat hai, to
upar ek laal box har samasya dikhata hai aur field par nishaan lagta hai.

Jo aap likhte hain wo save hone tak is browser tab mein rehta hai, isliye galti se reload hone
par aadha bhara admission nahin khota — form kehta hai *Your unsaved changes on this form are
back.*

## Student se bhai ya behen jodna

<!-- ability: students.view:edit -->

1. Student ka form kholein — **New admission**, ya maujooda student par **Edit** — aur
   **Parents** step par jaayein.
2. **Parent already in this school?** ke neeche **Parent's mobile number** mein parent ka
   mobile number, Parent ID, ya doosre bachche ka naam ya admission number likhein, aur
   **Find** dabayein.
3. Har mila parivaar apna Parent ID, parents, pata aur bachche dikhata hai.
   Sahi wale par **Link** dabayein.
4. Ab box mein **Linked to Parent ID** likha hota hai aur bhai-behen dikhte hain. Galat link
   hatane ke liye bachche ke paas **Unlink** dabayein.
5. **Admit student** (naya) ya **Save changes** (edit) dabayein. Save karne tak kuch save
   nahin hota.

Jude hue bachche ek Parent ID share karte hain, isliye parent ki details aur photo sabke liye
same hoti hai.

## Student edit karna

<!-- ability: students.view:edit -->

1. **Academics → Students** par jaayein aur student dhoondhein.
2. Unki row par **Actions** kholein aur **Edit** chunein — ya unka side panel kholein aur
   **Edit record** dabayein.
3. Jis step ki zaroorat hai wahan baayein click karke, ya **Continue** se jaayein.
4. Jo badalna hai badlein.
5. **Save changes** dabayein — ye har step par page ke upar aur neeche ki bar mein hai.

Galat diya ya likha **Admission number** theek karne ke liye, use **Admission** step par
badlein aur **Save changes** dabayein. Ise sirf galti theek karne ke liye badlein: number kisi
aur student ka nahin hona chahiye, aur agar hai to form field ke neeche batata hai.

Student ko doosre board mein bhejne ke liye **Admission** step par **Board** badlein. Jo board
school ab nahin padhata wo *(no longer offered)* dikhta hai; jab tak aap doosra na chunein wo
waisa hi rehta hai.

Agar aap **Date of admission** badlein, to nayi tareekh ke liye fees dobara nikalti hai aur
message batata hai kya juda ya hata. Pehle se pay kiye instalments waise hi rehte hain.

Document jodne ya hatane ke liye **Documents** step par jaayein: **Upload document** ek jodta
hai; document ke paas **Remove** use record se hatata hai (pehle poochhta hai).

## Student ko jaldi edit karna

<!-- ability: students.view:edit -->

List par dikhne wali details ke liye poora form zaroori nahin.

1. **Academics → Students** par jaayein aur student dhoondhein.
2. Unki row par **Actions** kholein aur **Quick edit** chunein.
3. **Quick edit** panel khulta hai jismein hain: **Admission no**, **First name**,
   **Middle name**, **Last name**, **Date of birth**, **Admission under RTE**,
   **Class**, **Section**, **Board**, **Roll no**, **Father's name**,
   **Father's mobile**, **Mother's name** aur **Mother's mobile**.
4. Jo badalna hai badlein. **Section** sirf chuni class ke sections dikhata hai; agar
   **Class** badlein, to **Section** dobara chunein.
5. **Save** dabayein. List ki row nayi details dikhati hai. Agar kuch galat hai, to message
   us field ke neeche hota hai.

Yahan pita ya mata badalne se har bhai aur behen ke liye badal jaata hai, kyonki unke parents
same hain.

Baaki kisi bhi cheez ke liye — pata, documents aur baaki — panel mein **Open
full form** dabayein. **Cancel** bina save kiye panel band karta hai.

**Quick edit** Students ke neeche apna alag tick hai, Permissions aur kisi vyakti ke Login
access par, **Edit** se alag. Teacher sirf apni padhayi classes ke students ko quick edit kar sakta hai, aur student ko sirf
apni padhayi class mein bhej sakta hai. Parents ko **Quick edit** nahin dikhta.

## Student hatana

<!-- ability: students.view:delete -->

1. **Academics → Students** par jaayein aur student dhoondhein.
2. Unka side panel kholein aur neeche ki bar mein sabse daayein laal **Remove student** button
   dabayein — ya unki row par **Actions** kholein aur menu ke ant mein laal **Delete** chunein.
3. **Remove this student?** dialog student aur unka admission number dikhata hai. Dekhein ki
   sahi bachcha hai.
4. **Remove student** dabayein.

Student register se hat jaata hai, lekin record rakha jaata hai, mitaya nahin jaata — transfer
certificate ya receipt ko saalon baad bhi unhe dhoondhna pad sakta hai. Is screen par hataye
gaye student ko wapas laane ka koi button nahin hai.

School chhod rahe student ko aam taur par iski jagah **transfer certificate** dena chahiye
(*Transfer certificates* dekhein): wo unhe Transferred mark karta hai aur record mein theek se
rakhta hai.

## Section ke roll number dobara dena

<!-- ability: students.view:edit -->

1. **Academics → Students** par jaayein.
2. **Class** chunein, phir **Section** (sections wali class mein ek chunna zaroori hai,
   kyonki har section 1 se ginta hai).
3. Ginti ke paas **Renumber rolls** dabayein.
4. Dialog naya kram dikhata hai — pehle naam se, phir surname se — abhi ke number ke paas
   naya number.
5. Save karne ke liye **Renumber** dabayein, ya **Cancel**.

Jo students chale gaye wo apna jaate samay ka number rakhte hain. Teacher ye sirf apne padhaye
section ke liye kar sakta hai.

## Export

<!-- ability: students.export -->

1. **Academics → Students** par jaayein.
2. Jo students chahiye unke filters lagayein — **Class**, **Section**,
   **Status**, **Show**, **Search**. Koi filter na ho to poora register export hota hai.
3. **Export to Excel** dabayein. File banne tak button *Preparing…* kehta hai.
4. `students-2026-10-04.xlsx` jaise naam ki Excel file download hoti hai.

File mein filters ke baad bacha har student hota hai — sab pages, sirf screen wala nahin —
student aur unke parents ki har detail ke saath (Parent ID, pita aur mata ka naam, mobile,
email, kaam, aamdani) aur unke bhai-behen. Aadhaar chhupa hota hai. Teacher ke export mein
sirf uski padhayi classes hoti hain.

## Photo jodna ya badalna

<!-- ability: students.photos:edit -->

1. **Academics → Photographs** par jaayein.
2. **Class** chunein, phir **Section**. Sirf wo students dekhne ke liye jinki, ya jinke pita
   ya mata ki photo abhi nahin hai, **Show** → *Photograph missing* use karein, ya naam ya
   admission number se **Search** karein.
3. Har row mein teen column hain: **Student's photograph**, **Father** aur
   **Mother**. Chehre ke neeche **Add** dabayein (ya pehle se ho to **Change**) aur image
   chunein.
4. Photo turant save hoti hai — Save button nahin hai. Ek message confirm karta hai.
5. Hatane ke liye uske neeche **Remove** dabayein aur confirm karein.
6. Agar cell mein *No father on record* ya *No mother on record* likha ho, to pehle parent
   jodne ke liye **Add on Parents** dabayein, phir wapas aayein. <!-- step-ability: parents.view -->

Parent ki photo parivaar ki hoti hai: ek bachche ke liye jodi ya badli, to har bhai aur behen
ke liye same hoti hai, aur cell mein *Shared with brothers and sisters* likha hota hai.

Photographs par Edit ke bina, ya band session mein, page sirf padhne ke liye hai: har chehre
par bas **Recorded** ya **Missing** likha hota hai.

## Kya galat ho sakta hai

- **Mujhe New admission, Edit ya Remove buttons nahin dikhte** — aapke role ke paas Students
  par sirf View hai. Add, Edit aur Delete **System → Permissions** par diye jaate hain.
- **Section grey hai** — pehle **Class** chunein. Admission form par, jis class ke abhi section
  nahin hain wo kehti hai *Pick a class first, or assign sections to it in Settings*.
- **Teacher ko student nahin milta** — teachers ko sirf unki padhayi classes dikhti hain.
  Office se **Academics → Timetable setup** par di gayi classes check karne ko kahein.
- **"You can only put a student in a class you teach."** — teacher ne student ko aisi class
  mein admission dene ya bhejne ki koshish ki jo wo nahin padhata.
- **Continue kuch nahin karta lekin laal fields dikhata hai** — step par kuch chhoota ya galat
  hai. Upar laal box har samasya dikhata hai. Mobile number 10 ank ka hota hai aur 6–9 se shuru
  hota hai; Aadhaar 12 ank ka; PIN code 6 ank ka.
- **"A transfer admission needs the previous school" / "…needs the TC
  number"** — **Admission type** transfer hai, isliye **Previous school** step mein school ka
  naam aur TC number chahiye.
- **"A UDISE number is required once the student is marked CWSN."** — **Student** step par
  **UDISE number** bharein, ya CWSN ka tick hatayein.
- **Documents step "Save first" kehta hai** — documents save hue student se judte hain.
  **Admit student** dabayein; aap upload ke liye wapas Documents par aa jaate hain.
- **"That file is larger than 8 MB." / "Upload an image or a PDF."** — form 8 MB tak ki
  images ya PDF leta hai. Images apne aap chhoti WebP files mein save hoti hain.
- **"The photograph must be under 4 MB."** (Photographs page) — chhoti image use karein;
  JPG, PNG ya WebP.
- **Find "No parent found for this" dikhata hai** — number dekhein, ya ho sakta hai parents
  abhi register mein na hon; unhe form mein bharein.
- **"No students found"** — filters ke baad koi nahin bacha. **Clear filters** dabayein.
