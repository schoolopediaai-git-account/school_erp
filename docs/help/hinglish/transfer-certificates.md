---
module: M14
title: Transfer certificates — prepare, issue, print and cancel a TC
roles: [super_admin, admin, principal, clerk]
abilities: [students.tc, students.tc.dues]
screens:
  - /students/transfer-certificates
  - /students/transfer-certificates/{id}/pdf
keywords:
  - tc
  - transfer certificate
  - school leaving certificate
  - leaving certificate
  - issue tc
  - prepare tc
  - print tc
  - reprint tc
  - cancel tc
  - discard draft
  - tc number
  - tc register
  - fees due tc
  - tc with dues
  - student left
  - transferred
  - tc kaise banayein
  - tc kaise
  - tc nikalna
  - tc banana
  - tc print kaise
  - tc cancel kaise
  - school chhod raha hai
  - bachcha school chhod raha
  - fees baaki tc
audience: office, principal
---

# Transfer certificates

**Academics → Transfer certificates** wo jagah hai jahan TC taiyaar, issue,
print aur zaroorat ho to cancel hota hai. TC teen haalaton se guzarta hai: **Draft**
(taiyaar, abhi issue nahi), **Issued** (number mila aur saunp diya) aur
**Cancelled** (number rakha jaata hai aur kabhi dobara use nahi hota).

Upar ke teen tiles — **Drafts**, **Issued**, **Cancelled** — batate hain kitne
hain; sirf wahi dekhne ke liye tile par click karein.

## TC taiyaar karein

<!-- ability: students.tc:add -->

1. **Academics → Transfer certificates** par jaayein.
2. **Prepare a TC** mein, **Student** mein student ke naam ke kam se kam do akshar ya
   uska admission number type karein — ya poora section dekhne ke liye **Class** aur phir
   **Section** chunein.
3. Student ke aage **Prepare TC** dabayein. (Agar unka pehle se draft hai, to
   button **Open draft** kehta hai; agar pehle se issued TC hai, to iske badle
   us TC ka number dikhta hai.)
4. TC ek side panel mein khulta hai, har item student ke record se pehle se bhara hua —
   subjects, attendance, result aur fees samet. Ye **Draft** ki tarah
   save hota hai; abhi koi number nahi milta.

Aap **Academics → Students** se bhi shuru kar sakte hain: student ki row (ya unke side panel) par
**Actions** kholein aur **Transfer certificate** chunein. Ye
unka TC kholta hai, ya agar nahi hai to naya draft taiyaar karta hai.

## Draft check karein aur theek karein

<!-- ability: students.tc:edit -->

1. Draft kholein: register mein uski row par click karein (ya **Actions → Open**).
2. Har numbered item ko student ki file se milayein aur jo galat hai use theek karein.
   **PEN** khaali ho to bharein. Jahan item ke neeche taiyaar jawab diye hain,
   bharne ke liye ek par click karein.
3. Subjects item ke neeche, **×** se subject hatayein, **↑** se upar karein,
   ya **Add a subject** mein type karke **Add** dabayein.
4. TC issue hone se pehle pupil ka naam, date of birth, class last studied, date of application,
   date of issue aur reason for leaving bhare hone chahiye.
5. **Save draft** dabayein. Jab tak badlav save nahi hote, bar
   *Unsaved changes* dikhati hai.
6. PDF jaisa print hoga waisa dekhne ke liye **Preview** dabayein. Preview
   print mein nahi gina jaata.

Agar draft banne ke baad student ka record theek kiya gaya, to **Fill
again from record** dabayein aur confirm karein. Har item record se dobara bharta hai;
items 17 se 23 mein aapka type kiya rehta hai.

## TC issue karein

<!-- ability: students.tc:edit -->

1. Draft kholein aur check karein (upar dekhein).
2. Agar laal box *… in fees is due* kehta hai, to pehle **Collect
   fees** se fees lein, ya kisi aise vyakti se kahein jo baaki fees ke saath issue kar sakta hai. <!-- step-ability: fees.collect -->
3. **Issue TC** dabayein.
4. Dialog **Issue TC no. …?** wo number dikhata hai jo TC ko milega, aur batata hai ki
   student Transferred mark hoga aur class roll se hat jaayega.
5. Agar fees baaki hai aur aapko phir bhi issue karne ki ijaazat hai, to
   **Why issue it anyway?** mein kaaran likhein (kam se kam kuch shabd). <!-- step-ability: students.tc.dues -->
6. **Issue TC** dabayein. Message *TC … issued to …* confirm karta hai.

Issue hone ke baad TC ko number milta hai aur badla nahi ja sakta — panel use
bilkul waisa dikhata hai jaisa print hua. Student ka status *Transferred* ho jaata hai aur wo
class roll se hat jaata hai, isliye wo registers, marks lists ya fee
runs mein nahi dikhta. Issued TC par galti ka matlab hai use cancel karke doosra taiyaar karna.

## TC print ya dobara print karein

1. **Academics → Transfer certificates** par jaayein.
2. Register mein TC dhoondein — **Search** (TC no., naam ya admission no.),
   **Status**, **Class** aur **Section** use karein.
3. Uski row par **Actions** kholein aur **Print** chunein — ya TC kholein aur panel ke neeche
   **Print** dabayein.
4. PDF naye tab mein khulti hai. Wahan se print karein.

**Printed** column *Not yet*, *Once*, ya kitni baar dobara
print hua ye dikhata hai. Issued TC ka har print wahi file hai jo issue hote samay bani thi.
Draft mein sirf **Preview** hota hai, aur cancelled TC print nahi ho sakta.

## Issued TC cancel karein

<!-- ability: students.tc:delete -->

1. **Academics → Transfer certificates** par jaayein aur TC dhoondein.
2. Uski row par **Actions** kholein aur laal **Cancel TC** chunein — ya
   TC kholein aur panel ke neeche daayein **Cancel TC** dabayein.
3. Dialog **Cancel TC no. …?** batata hai kya hoga. **Reason** likhein
   (zaroori, kam se kam kuch shabd).
4. **Cancel TC** dabayein. Message confirm karta hai ki TC cancel ho gaya aur student
   wapas roll par hai.

Cancelled TC register mein apna number rakhta hai — wo number kabhi
doosre TC ko nahi milta — aur dobara print nahi ho sakta. Student TC issue hone se pehle wale
status aur class mein wapas chala jaata hai. Zaroorat ho to phir aap uske liye naya
TC taiyaar kar sakte hain.

## Draft hatayein

<!-- ability: students.tc:delete -->

1. Draft kholein.
2. Panel ke neeche daayein laal **Discard draft** dabayein.
3. **Discard draft** se confirm karein.

Draft ko kabhi number nahi mila ya issue nahi hua, isliye register se kuch nahi khota.
Sirf draft hataya ja sakta hai; issued TC iske badle cancel hota hai.

## Kya galat ho sakta hai

- **"… already has TC …, issued on …. Cancel it before preparing another."** —
  ek student ka sirf ek chalu TC ho sakta hai. Issued wala kholein; agar sach mein naya chahiye
  to pehle use cancel karein.
- **"… owes ₹… in fees due by …. Collect it before issuing the TC."** — aaj tak
  due hui fees nahi chukayi gayi (TC par type ki gayi date se ye nahi
  badalta). Unhe **Collect fees** par lein, ya kisi aise vyakti se jiske paas
  **System → Permissions** par *Issue a TC with fees due* hai, kaaran ke saath issue karne ko kahein.
- **"₹… is outstanding. Say why the TC is issued anyway."** — **Why issue it anyway?**
  ke neeche kaaran khaali ya bahut chhota hai. Is tarah issue hua TC register mein
  laal **Fees due** mark dikhata hai, aur kaaran aur amount us par
  rakhe jaate hain.
- **"Fill in … before issuing."** — zaroori items mein se ek khaali hai: naam,
  date of birth, class last studied, date of application, date of issue, ya
  reason for leaving.
- **"The TC cannot be issued before it was applied for."** — date of issue
  date of application se pehle hai.
- **"This date cannot be in the future."** — TC par dates aaj ki ya
  pehle ki honi chahiye.
- **"No student status works as “Transferred”."** — school ke student
  statuses mein Transferred ka matlab wala koi nahi hai. Administrator pehle master lists mein
  Student statuses ke neeche ek jodta hai.
- **"Say why the TC is being cancelled."** — **Cancel TC** dabane se pehle
  kaaran likhein.
- **Mujhe Prepare a TC, Issue TC ya Cancel TC nahi dikhte** — aapka role sirf TCs
  dekh sakta hai. Taiyaar karna (Add), issue karna (Edit) aur cancel ya hatana (Delete)
  **System → Permissions** par diye jaate hain.
- **Search karne par koi nahi milta** — kam se kam do akshar type karein, ya
  class chunein. Teacher sirf apni padhayi classes ke students dekhta hai.
