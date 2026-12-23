# Front Desk — Admission Enquiry, Visitor Book, Complaint — plan

**Status:** sirf plan hai. Abhi kuch bana nahi hai.
**Date:** 2026-10-10
**Kahan se aaya:** purane ERP ka "Admin Section" — [sophia-admin-section.md](../reference/sophia-admin-section.md).
**Purana plan:** [TASKS.md](../../TASKS.md) mein M23-06 (build) aur M23-07 (screens). Ye file unko poori detail mein todti hai.
**Task list:** [front-desk-tasks.md](front-desk-tasks.md)

---

## 1. Ek line mein

Reception pe jo roz hota hai — **admission ke liye poochh-taachh aur uska follow up**, **gate pe aane wale log**, aur
**shikayat** — sab register kaagaz se hat ke ERP mein aaye. Aur har enquiry ka **natija** (Registration / Admission /
Rejected) dikhe, taki pata chale kitni enquiry admission bani.

---

## 2. Kya banega (4 cheezein)

| # | Cheez | Menu mein kahan | Kaun use karega |
|---|---|---|---|
| 1 | **Admission Enquiry** — nayi enquiry | **Front desk** → Enquiries (sabse upar; owner 2026-10-11 — pehle Admissions mein tha) | Receptionist, Clerk, Admin |
| 2 | **Enquiry follow up + status** | Usi page pe, enquiry kholo to drawer mein | Receptionist, Clerk, Admin |
| 3 | **Visitor Book** | Naya group **Front desk** → Visitor book | Receptionist, Security (gate), Admin |
| 4 | **Complaint** | Front desk → Complaints | Receptionist, Admin, Principal |

> Enquiry ko Admissions ke andar rakha hai kyunki uska kaam hi admission tak le jaana hai. Wahin Applications bhi hai —
> enquiry → application → student, ek hi jagah.

---

## 3. Project ke niyam jo lagenge (pehle se tay)

- **Dropdown table se** — Source, Reference, Visit purpose, Complaint type, Reject reason sab **Settings → Lists**
  (lookups) se. Code mein koi list fixed nahi. Jahan behaviour chahiye (jaise "Other" pe reason likhna) wahan `maps_to`.
- **Form drawer mein** — har "Add / Edit" `<x-drawer>` mein, sidebar tak. Koi browser popup (alert/confirm) nahi, sirf app ka modal.
- **Remove = soft delete** — laal, alag button. Record mitega nahi, sirf chhupega.
- **Class aur Section alag dropdown** — jahan bhi class chunni ho.
- **Aasaan English** screen pe — class 10 ka bachcha samjhe. `lang/hi.json` mein Hindi bhi.
- **"Show me how" guide** — har naye page pe (jaisa abhi Admissions ke pages pe hai).
- **Live DB** — 1.6.0 live hai, isliye naye tables ka **update SQL** alag dena hoga, DB replace nahi.

---

## 4. Admission Enquiry

### 4.1 Nayi enquiry mein kya bharenge

| Field | Zaroori? | Kahan se |
|---|---|---|
| Bachche ka naam | ✅ | likhna |
| Parent / Guardian ka naam | ✅ | likhna |
| Mobile | ✅ | likhna — **10 digit**, dobara same number aaye to "ye pehle aa chuka hai" dikhao |
| Email | — | likhna |
| Class (kis class mein admission) | ✅ | Class table se |
| Kitne bachche | — | number (default 1) |
| Address | — | likhna (chhota) |
| Kya poocha (note) | — | likhna |
| Enquiry date | ✅ | aaj (badal sakte hain) |
| Next follow up date | — | khaali = follow up nahi |
| Kaun dekhega (assigned) | — | Staff list se |
| Source | ✅ | Lookup `enquiry_source` — Newspaper, Social media, Advertisement, Hoarding, Walk-in, Friend / Parent |
| Reference | — | Lookup `enquiry_reference` — Outsider, School staff, Current parent |
| Session | ✅ | abhi wala session (admission agle session ka ho to woh chuno) |

### 4.2 Follow up (har baat-cheet ki entry)

Enquiry kholo → drawer mein upar details, neeche **follow up ki history** (naya upar), aur "Follow up likho" form:

- Date (aaj)
- Kaise — Phone / School aaye / WhatsApp (lookup `followup_mode`)
- Kya baat hui (note) ✅
- Status badlo (optional — dropdown)
- Next follow up date (khaali = aur follow up nahi)
- Kisne baat ki — **login wala staff, apne aap**

Follow up **kabhi edit / delete nahi** — galti ho to naya follow up likho. (History saaf rahe.)

### 4.3 Status (natija)

| Status | Matlab | Kaise aata hai |
|---|---|---|
| **New** | Abhi aayi, koi baat nahi | nayi enquiry pe apne aap |
| **Follow up** | Baat chal rahi hai | pehla follow up likhte hi apne aap |
| **Registration** | Form bhara / registration fee di | staff chune — **Application ban jaaye** (§4.4) |
| **Admission** | Admission ho gaya | jab us Application se student ban jaaye — **apne aap** |
| **Rejected** | Parent ne mana kiya / seat nahi | staff chune — **Reject reason zaroori** (lookup `enquiry_reject_reason`: Fees zyada, Door hai, Seat full, Doosra school, Jawab nahi diya, Other) |

- Status ka code fixed hai (behaviour hai), par **naam screen pe** easy English mein.
- Rejected ko wapas "Follow up" kar sakte hain (parent dobara aaya) — history mein dikhega.

### 4.4 Admissions se jodna

- **Registration** pe button: "**Make an application**" → naye ERP ki Application (DRAFT, source = Enquiry)
  ban jaaye; naam, parent, mobile, class pehle se bhare. Enquiry pe Application ka link.
- Jab Application **Approve** hoke student bane → enquiry apne aap **Admission**, student ka link lage.
- Application **Reject** ho → enquiry pe note aaye, status staff khud tay kare (apne aap Rejected nahi).
- Online form se seedha aaye application ka enquiry banana zaroori nahi.

### 4.5 List (Enquiries page)

- **Tabs:** All · New · Follow up · Registration · Admission · Rejected — har tab pe ginti.
- **Aaj ka follow up** — upar ek patti: "Aaj 5 parents ko call karna hai · 2 reh gaye (kal ke)" → click = wahi list.
- Columns: Bachcha, Parent, Mobile, Class, Source, Status, Last follow up, **Next follow up** (aaj = peela, beet gaya = laal), Kitni baar.
- Filter: Class, Source, Assigned, Date se – tak. Search: naam / mobile.
- Mobile pe card list.

### 4.6 Yaad dilana

- **Dashboard** pe tile: "Aaj ke follow up" (ginti, click = list).
- **To-do** mein nahi daalna (do jagah same cheez se confusion) — sirf Dashboard tile + Enquiries ki patti. *(Sawaal Q2)*
- Bell notification — assigned staff ko subah ek baar: "Aaj 3 follow up".

### 4.7 Report

- Source ke hisaab se: kitni enquiry → kitni Registration → kitne Admission (%). Isse pata chale paisa kahan lagaana hai.
- Reject reason ke hisaab se ginti.
- Excel export.

---

## 5. Visitor Book

### 5.1 Entry ("Visitor in")

| Field | Zaroori? | Kahan se |
|---|---|---|
| Naam | ✅ | likhna |
| Mobile | — | likhna; purana visitor ho to naam apne aap |
| Kitne log | ✅ | number (default 1) |
| Kyun aaye (purpose) | ✅ | Lookup `visit_purpose` — Admission, Meeting, Parent meeting, Delivery, Interview, Other |
| Kisse milna hai | — | Staff list (search wala) |
| Bachcha (agar parent hai) | — | Student search — Class aur Section alag dropdown |
| ID proof no. | — | likhna (Aadhaar ke aakhri 4 hi dikhe) |
| ID / visitor ki photo | — | upload / camera (phone pe) |
| Date + In time | ✅ | abhi ka time apne aap |

- **Out** — list mein har andar wale visitor pe "**Mark out**" button → out time abhi ka. Out time baad mein bhi likh sakte.
- Purpose = Admission ho to button: "**Make an enquiry**" → enquiry form pehle se bhara.

### 5.2 List

- Tabs: **Inside now** (abhi andar) · Today · All.
- Columns: Naam, Kitne, Mobile, Purpose, Kisse mile, In, Out, Kitni der.
- Filter: date, purpose. Search: naam / mobile.
- Print: aaj ka register (A4).

---

## 6. Complaint

### 6.1 Entry

| Field | Zaroori? | Kahan se |
|---|---|---|
| Kisne kiya | ✅ | likhna — ya Parent / Staff / Student chuno (search) |
| Mobile | — | likhna / apne aap |
| Type | ✅ | Lookup `complaint_type` — Transport, Property damage, Teacher, Fees, Canteen, Cleanliness, Other |
| Kaise aayi (source) | — | Lookup `complaint_source` — In person, Phone, Letter, App |
| Kya shikayat hai | ✅ | likhna |
| Date | ✅ | aaj |
| Kaun dekhega (assigned) | — | Staff list |
| File / photo | — | upload |

### 6.2 Status

| Status | Matlab |
|---|---|
| **Open** | Abhi aayi |
| **In progress** | Kaam chal raha hai |
| **Resolved** | Theek ho gaya — **"Kya kiya" likhna zaroori** |
| **Closed** | Band (bina theek kiye — reason likho) |

- Har update ki history (kisne, kab, kya likha) — follow up jaisa, edit nahi.
- Assigned staff ko bell notification.
- List: tabs Open / In progress / Resolved / Closed + ginti; **kitne din se open** dikhe (7 din se zyada = laal).

### 6.3 Baad mein (abhi nahi)

- Parent mobile app se shikayat bhej sake → yahi list mein "App" source se aaye. *(Sawaal Q4)*

---

## 7. Kaun kya kar sakta hai (abilities)

| Ability | Kya | Kise default |
|---|---|---|
| `admissions.enquiries` (+ add / edit / delete actions) | Enquiry, follow up | receptionist, clerk, head, admin |
| `admissions.enquiries.reports` | Enquiry report | head, admin |
| `frontdesk.visitors` | Visitor book | receptionist, clerk, security, head, admin |
| `frontdesk.complaints` | Complaint dekhna / likhna | receptionist, clerk, head, admin |
| `frontdesk.complaints.resolve` | Resolved / Closed karna | head, admin (aur jisko assigned hai) |

- Assigned staff (teacher bhi) ko **sirf apni** assigned complaint / enquiry dikhe — alag scope class (jaise `TeachingScope`).
- **Licence:** enquiry `admissions.*` mein aa jaayega (admissions module). Visitor + complaint ke liye naya module code
  **`front_desk`** — `LicenseModules::MAP` + License Admin dono mein. *(Sawaal Q1)*

---

## 8. Tables (andar ka dhaancha)

| Table | Khaas columns |
|---|---|
| `admission_enquiries` | school_id, academic_session_id, child_name, guardian_name, mobile, email, address, school_class_id, children_count, note, enquired_on, next_follow_up_on, assigned_staff_id, source_id (lookup), reference_id (lookup), status, reject_reason_id (lookup), reject_note, admission_application_id, student_id, created_by, soft delete |
| `admission_enquiry_follow_ups` | enquiry_id, followed_on, mode_id (lookup), note, status_from, status_to, next_follow_up_on, staff_id / user_id — **sirf insert** |
| `visitors` | school_id, name, mobile, people_count, purpose_id (lookup), meet_staff_id, student_id, id_proof_last4, photo (stored file), visited_on, in_at, out_at, note, created_by, soft delete |
| `complaints` | school_id, complainant_type (parent / staff / student / other), complainant_id, complainant_name, mobile, type_id, source_id (lookups), description, complained_on, assigned_staff_id, status, resolution, closed_at, created_by, soft delete |
| `complaint_updates` | complaint_id, note, status_from, status_to, user_id — **sirf insert** |
| `complaint_files` / visitor photo | baaki ERP jaisa stored-file pattern |

- Naye lookup types: `enquiry_source`, `enquiry_reference`, `followup_mode`, `enquiry_reject_reason`, `visit_purpose`,
  `complaint_type`, `complaint_source` — `NationalCatalogue` mein default values ke saath.
- Indexes: (school_id, status, next_follow_up_on), (school_id, mobile).

---

## 9. Mobile app (baad mein)

- Abhi koi API nahi. Baad mein: staff app pe "Aaj ke follow up" aur "Visitor in / out".
- API badle to `docs/api.md` mobile app repo mein copy karna.

---

## 10. Sawaal (aapko tay karna hai)

| # | Sawaal | Default (jawab na mile to) |
|---|---|---|
| Q1 | Visitor + Complaint ka licence alag module `front_desk` ho, ya `admissions` / `notices` mein hi? | Alag `front_desk` |
| Q2 | Aaj ke follow up To-do list mein bhi aayein? | Nahi — sirf Dashboard tile + Enquiries patti |
| Q3 | Registration fee ERP mein leni hai (Fees module se) ya sirf status? | Sirf status |
| Q4 | Parent app se complaint bhejna is baar ya baad mein? | Baad mein |
| Q5 | Visitor ki photo camera se leni hai (phone / webcam)? | Haan, optional |
| Q6 | Gate pe security wale ko login dena hai (sirf Visitor book dikhe)? | Haan — pehle se bana role `security` ko `frontdesk.visitors` |
| Q7 | Hostel ke visitor / shikayat (Dormitory plan) isi mein jodna? | Nahi — hostel ka alag rahega, baad mein jod sakte |

### Jawab (M23-14, 2026-10-11)

Owner ne "file ke hisaab se build karo" kaha — har sawaal ka **default** hi jawab maana:

| # | Jawab |
|---|---|
| Q1 | Alag module `front_desk` (`frontdesk.*`). Enquiry `admissions` mein hi. Library / inventory jaisa: abhi sirf `LicenseModules::MAP` mein — licence package ke `MODULES` aur License Admin mein jodna baad mein (warna live licence jisme modules ki list hai, uspe Front desk band ho jaata) |
| Q2 | Nahi — sirf Dashboard tile + Enquiries patti |
| Q3 | Sirf status, fee nahi |
| Q4 | Baad mein |
| Q5 | Haan, optional (`<input type=file accept=image/* capture>`) |
| Q6 | Haan — `security` role ko sirf `frontdesk.visitors` |
| Q7 | Nahi — hostel ka alag |
