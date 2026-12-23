# Purane ERP ka "Admin Section" — naye ERP mein kya nahi hai

**Kya hai yeh file:** Purane ERP (demo.schoolopedia.co.in) ka **Admin Section** menu khol ke dekha.
Phir naye ERP se milaya. Is file mein **sirf woh cheezein hain jo naye ERP mein abhi nahi hain**.

**Kab dekha:** 10 Oct 2026 · admin login se · sirf dekha, kuch save nahi kiya.

**Naye ERP mein yeh kaam kahan hai:** TASKS.md mein **M23-06** — "Complaints, visitors, phone log,
admission query" — abhi baaki hai (☐).

---

## Short mein — kya missing hai

| # | Purane ERP ka menu | Naye ERP mein |
|---|---|---|
| 1 | Admission Query | ❌ Nahi hai |
| 2 | Visitor Book | ❌ Nahi hai |
| 3 | Complaint | ❌ Nahi hai |
| 4 | Admission Enquiry — follow up + status | ❌ Nahi hai |

---

## 1. Admission Query (admission ke liye poochh-taachh)

**Kaam kya hai:** Koi parent phone ya visit karke admission ke baare mein poochhe, to uski entry. Baad mein usko
dobara call karna (follow up) yaad rahe.

**Nayi entry mein kya bharte hain:**
- Student ka naam *
- Guardian ka naam *
- Phone, Email
- Address, Description (kya poocha)
- Date * (kab aaya)
- Next follow up date * (agla call kab)
- Assigned * (kaun staff dekhega)
- Reference * — Outsider / School Staff
- Source * — Newspaper / Social Media / Advertisement
- Class * (kis class mein admission chahiye)
- Number of child * (kitne bachche)

**List mein kya dikhta hai:**
- Student name, Guardian name, Phone, Source
- Query date, **Last follow up date**, **Next follow up date**
- Actions (edit / delete / follow up)

**Search/filter:** Date From – Date To, Source, Status (Active / Inactive / Done).

**Dhyan dene wali baat:**
- Status 3 hai — **Active** (chal raha hai), **Inactive** (chhod diya), **Done** (admission ho gaya).
- Naye ERP mein online admission form (Applications) hai, par **phone/visit wali enquiry aur follow up** nahi hai.
  Achha rahega ki "Done" hone par enquiry se seedha Application ban jaaye.

---

## 2. Visitor Book (gate pe aane wale log)

**Kaam kya hai:** School mein jo bhi milne aaye, uska register.

**Entry mein kya bharte hain:**
- Whom to meet — kisse milna hai (staff list se chunte hain)
- Name *, Phone
- Purpose * (kyun aaye — Admission / Official Meeting / Enquiry)
- Visitor ka ID (Aadhaar no. jaisa), ID ki photo/file upload
- No. of person * (kitne log saath aaye)
- Date, **In time *** (kab aaye), **Out time *** (kab gaye)

**List mein:** Sl, Name, No. of person, Phone, Purpose, Whom to meet, Date, In time, Out time, **Status**, Actions.

**Dhyan dene wali baat:**
- Out time baad mein bharna padta hai — jab visitor jaaye tab "Out" mark karne ka ek button achha rahega.
- Status se pata chalta hai ki visitor abhi andar hai ya chala gaya.

---

## 3. Complaint (shikayat)

**Kaam kya hai:** Kisi ki bhi shikayat likhna aur usper kya kiya woh bhi.

**Entry mein kya bharte hain:**
- Complaint source * — Newspaper / Social Media / Advertisement
- Complaint by * (kisne kiya), Phone
- Description (shikayat kya hai), Date
- Type * — Property Damage / Transport issue
- Actions taken (kya kiya)
- Assigned (kaun dekhega)
- File upload (photo ya letter)

**List mein:** Complaint by, Complaint type, Source, Phone, Date, Actions.

**Dhyan dene wali baat:**
- Purane mein **status nahi hai** (open / band). Naye mein "Khula / Band" status rakhna achha rahega.

---

## 4. Admission Enquiry — follow up aur uska status

**Kaam kya hai:** Har enquiry ke baad parent ko baar-baar call/milna hota hai. Har baar kya baat hui woh
likhna, aur aakhir mein enquiry ka **natija** (result) kya hua — woh status lagana.

**Har follow up mein kya bharte hain:**
- Date (aaj kab baat hui)
- Kaise baat hui — Phone / School aaye / WhatsApp
- Kya baat hui (short note)
- Next follow up date (agla call kab) — khaali chhodo to follow up band
- Kisne baat ki (staff ka naam, apne aap bhar jaaye)

**Enquiry ka status (natija):**

| Status | Matlab |
|---|---|
| **New** | Abhi enquiry aayi hai, koi baat nahi hui |
| **Follow up** | Baat chal rahi hai, agla call pending hai |
| **Registration** | Parent ne registration form bhar diya / fee de di |
| **Admission** | Bachche ka admission ho gaya |
| **Rejected** | Parent ne mana kar diya, ya school ne seat nahi di — **reason likhna zaroori** |

**List mein kya dikhna chahiye:**
- Student name, Guardian, Phone, Class, Status
- Last follow up date, **Next follow up date**, kitni baar follow up hua
- Status ke tab — New / Follow up / Registration / Admission / Rejected (har tab pe ginti)

**Dhyan dene wali baat:**
- Ek enquiry ke saare follow up ek ke neeche ek dikhe (poori history), purana delete na ho.
- **Aaj ke follow up** Dashboard / To-do pe yaad dilaye — "aaj 5 parents ko call karna hai".
- **Registration** pe enquiry se seedha naye ERP ki **Application** ban jaaye (naam, phone, class dobara na bharna pade).
- **Admission** pe student record se jud jaaye — taki pata chale kis Source (Newspaper / Social Media…) se kitne admission aaye.
- **Rejected** ke reason ki list table se aaye (jaise: fees zyada, door hai, seat full, doosra school) — code mein likhi hui nahi.
- Purane ERP mein status sirf Active / Inactive / Done tha — Registration aur Rejected alag nahi the, aur follow up ki history nahi thi.

---

## Ek nazar mein — kya banana hai (zaroori pehle)

1. **Admission Query** + follow up (seedha admission se juda hai — sabse kaam ka).
2. **Visitor Book** (gate pe roz chalta hai).
3. **Admission Enquiry follow up + status** (Registration / Admission / Rejected).
4. **Complaint** (status ke saath).
