---
module: M27
title: Admissions — applications, paper forms and settings
roles: [super_admin, admin, principal, clerk, receptionist]
abilities: [admissions.applications, admissions.scan, admissions.settings]
screens:
  - /admissions
  - /admissions/{id}
  - /admissions/scan
  - /admissions/settings
  - /admission
keywords:
  - admission
  - online admission
  - application
  - apply
  - paper form
  - scan
  - approve
  - reject
  - needs review
  - fields to check
  - admissions open
  - admissions closed
  - last date
  - documents
  - required documents
  - photo only
audience: office, principal
---

# Admissions (daakhila)

Parents **/admission** par online apply karte hain (public admission page — login nahi
chahiye), ya printed paper form par. Har application **Admissions → Applications** par
aati hai. Jab tak koi application khol kar **Approve & admit** nahi dabata, koi student
nahi banta.

## Admission kholein ya band karein

1. **Admissions → Admission settings** kholein.
2. **Admissions are open** par tick lagayein, wo **session** chunein jismein applicant
   aayenge (aam taur par agla saal), aur admission ke liye khuli **classes** par tick lagayein.
3. Chahein to **last date** set karein aur **instructions** likhein (fees, test ki dates,
   kisse baat karein). Ye public page par dikhte hain.
4. **Save settings** dabayein.

Band hone par koi application shuru ya submit nahi kar sakta. Jin parents ki application
pehle se hai, wo use khol kar status dekh sakte hain.

## Parents kaun se documents upload karein, ye chunein

**Admissions → Admission settings** par **Documents to upload** card school ki list ka har
document type dikhata hai, har ek ki ek line.

1. Document maangne ke liye us par tick lagayein. Tick nahi hai to *Not asked* dikhta hai
   aur form use nahi maangta.
2. Chunein kab ye **required** hai: *Always required*, *Optional*, *Required
   unless the father (or mother) is absent (single parent)*, *Required for a
   reserved category*, *Required for RTE or EWS*, ya *Required when the child
   is CWSN*.
3. Jab PDF nahi chalega tab **Photo only** par tick lagayein. Chaar photo (student,
   father, mother, family) hamesha photo only hoti hain.
4. Ek chhota **note** likhein jo parent uske neeche padhe, jaise "The
   immunisation card".
5. Arrows se form mein poochne ka kram badlein.
6. **Save documents** dabayein.

Public page, form, review screen, acknowledgement aur printed paper form sab turant save
ki hui list ke hisaab se chalte hain.

- **Student photograph** band ya optional nahi ho sakta: application approve hone par
  student ki photo isi se banti hai.
- Naya document type **Settings → Lists → Student document types** par jodta hai
  (*Add a document type* link). Phir wo yahan *Not asked* ke roop mein dikhta hai jab tak
  aap tick na lagayein.
- Jo applications pehle se **submitted** hain, wo apne bhejne ke samay ke niyam rakhti hain.
  Jo document aap baad mein required banate hain wo unse nahi maanga jaata; jo aap optional
  banate hain wo turant maangna band ho jaata hai.

## Application check karein

1. **Admissions → Applications** kholein. Tabs (Draft, Submitted, Needs review, Approved,
   Rejected), **Class** aur **Section** filters use karein, ya naam, application number ya
   mobile se search karein. Sort karne ke liye heading par click karein.
2. Application kholein. Har field theek ki ja sakti hai. **Office** section mein wo hai jo
   school tay karta hai: date of admission, section, house, roll number, concession.
3. **Documents** card dekhein: *Missing* batata hai ki kya abhi bhi chahiye. Missing document
   aap khud upload kar sakte hain (paper form ke liye chipki photo aur certificates ki photo
   khinchein).
4. Agar peela box **Possibly already on the register** kehta hai, to usmein likha student
   kholein aur pakka karein ki ye wahi bachcha nahi hai.
5. Agar bhai ya behen pehle se school mein hai, to **Brother or sister already in this
   school?** ke neeche family dhoondein aur **Link** dabayein.
6. **Approve & admit** dabayein. Dialog batata hai kya hoga. Confirm karein, aur student
   admission number, parents, class aur section ke saath ban jaata hai, aur documents uske
   record mein copy ho jaate hain. Phir application student se jud jaati hai.

Application mana karne ke liye **Reject** dabayein aur kaaran likhein — parent use apne
status page par dekhte hain.

## Paper forms

1. Khaali form **Admissions → Applications → Blank paper form** (ya public page) se print
   karein. Har page par *ADM-F1 v1 · Page n of N* likha hota hai.
2. Bhara hua form wapas aane par **Admissions → Scan paper forms** kholein, scan ki hui PDF
   chunein (ya har page ki ek photo, kram mein) aur **Upload and read** dabayein.
3. Form ek application ban jaata hai jis par **Needs review** likha hota hai aur AI use
   padhta hai — aam taur par ek minute mein. Use kholein: scan baayein hai, fields daayein.
4. Jin fields mein AI pakka nahi tha, jo padh nahi paya, ya jo koi niyam todti hain, wo
   mark hoti hain, aur neeche ki bar unhe ginti hai (*3 fields to check*). Har ek ko paper se
   milayein: theek karein, ya **Looks right** dabayein.
5. **Approve & admit** tabhi khulta hai jab check karne ko koi field na bache aur har
   required document upload ho.

## Kya galat ho sakta hai

- **"The scan could not be read"** — kaaran dikhaya jaata hai. **Try again** dabayein.
  Scan kabhi nahi khota; aap pages dekh kar form khud bhi type kar sakte hain.
- **"AI reading is not set up"** — server par AI key nahi hai. Scans phir bhi rakhe jaate
  hain; har form uske pages se type karein.
- **Approve grey hai** — neeche ki bar kaaran batati hai: check karne wali fields, ya
  missing documents.
- **"Some answers need correcting"** — mark ki hui fields koi niyam todti hain (jaise 12
  digit ke bina Aadhaar number). Unhe theek karein aur phir approve karein.
- **Parent kehte hain PDF upload nahi hoti** — PDF zyada se zyada 1 MB ki ho sakti hai.
  Uski jagah document ki photo maangein; 5 MB tak ki photo apne aap chhoti ho jaati hai.

Poore niyam — kaun se document kab required hain, aur kyun — `docs/rules/online-admission.md`
mein hain.
