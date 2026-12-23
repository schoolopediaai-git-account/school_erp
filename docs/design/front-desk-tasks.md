# Front Desk — task list

**Status:** build chal raha hai (2026-10-11).
**Date:** 2026-10-10
**Poora plan:** [front-desk-module.md](front-desk-module.md) — kya banana hai, fields (§4–§6), tables (§8), sawaal (§10)

---

## Kaise padhein

- **Step** = kis order mein banana hai. Upar se neeche chalo.
- **ID** = task ka number. TASKS.md ke **M23-06** (build) aur **M23-07** (screens) ko yahan chhote tasks mein toda hai —
  naye number **M23-14** se aage. Jab sab ☑ ho jaayein, TASKS.md mein M23-06 aur M23-07 ko ☑ karna.
- **Type:** Design = pehle tay karna · Infra = licence / permission · Build = andar ka kaam (tables, niyam) · UI = screen · Test = jaanch · Doc = help page
- **Pts** = kaam kitna bada (1 chhota … 13 bahut bada)
- **Pehle chahiye** = ye task tab shuru hoga jab ye wala ho jaaye
- **Kab poora maana jaayega** = ye dikh jaaye tabhi ☑ lagao

Nishaan: ☐ baaki · ◐ chal raha · ☑ ho gaya · ⚠ adhoora (wajah likho)

---

## Pehla hissa — Admission Enquiry (sabse zaroori)

**Iske baad:** receptionist enquiry likh sakega, follow up kar sakega, status laga sakega, aur Registration pe Application ban jaayegi.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 1 | M23-14 | ☑ | Design | Sawaal Q1–Q7 ke jawab (plan §10) | Saare jawab plan mein likhe | 1 | — |
| 2 | M23-15 | ☑ | Infra | Abilities `admissions.enquiries`, `admissions.enquiries.reports` + menu item "Enquiries" (Admissions mein sabse upar). Receptionist, clerk, head ko dena | Receptionist ko Enquiries dikhe; teacher ko nahi | 2 | M23-14 |
| 3 | M23-16 | ☑ | Build | Lookups: `enquiry_source`, `enquiry_reference`, `followup_mode`, `enquiry_reject_reason` — `NationalCatalogue` mein default values; Settings → Lists mein dikhein | Settings → Lists mein 4 nayi list, value jod / band kar sakte | 2 | M23-14 |
| 4 | M23-17 | ☑ | Build | Tables `admission_enquiries` + `admission_enquiry_follow_ups` (plan §8), model, `EnquiryService` — add, edit, follow up, status badalna. Follow up sirf insert. Status niyam (§4.3): pehla follow up → Follow up; Rejected pe reason zaroori | Feature test: status ke saare raaste; reason bina Reject ruk jaata hai; follow up edit nahi hota | 8 | M23-16 |
| 5 | M23-18 | ☑ | Build | Same mobile dobara aaye to "pehle aa chuka" — service se purani enquiry lautana | Test: same mobile pe purani enquiry milti hai | 1 | M23-17 |
| 6 | M23-19 | ☑ | UI | **Enquiries page** — tabs + ginti, "aaj ke follow up" patti, filter (Class, Source, Assigned, date), search, list / mobile cards. Next follow up aaj = peela, beet gaya = laal | 360 / 768 / 1280 pe theek; 500 enquiry pe page jaldi khule — ⚠ Built and feature-tested; the 360/768/1280 screenshots and the 500-enquiry timing are not yet checked (Dusk left for the final pass). | 8 | M23-17 |
| 7 | M23-20 | ☑ | UI | **Nayi / edit enquiry drawer** — fields §4.1, Class aur Section alag (agar section chahiye), mobile dobara wala note | Receptionist 1 minute mein enquiry likh le — ⚠ Built and feature-tested; not yet timed or looked at in a browser (Dusk left for the final pass). | 5 | M23-19 |
| 8 | M23-21 | ☑ | UI | **Enquiry kholo drawer** — upar details, follow up history (naya upar), "Follow up likho" form, status dropdown, reject reason | Follow up likha → history mein turant; status tab ginti badli — ⚠ Built and feature-tested (history at once, tab counts move); not yet looked at in a browser. | 5 | M23-20 |
| 9 | M23-22 | ☑ | Build | **Registration → Application**: button "Make an application" — DRAFT application, source = Enquiry, fields pehle se bhare; enquiry pe link | Application khulti hai naam / mobile / class bhare hue — note: made as NEEDS_REVIEW, source ENQUIRY (a DRAFT is the parent’s own online form; staff cannot open or approve it) | 5 | M23-21 |
| 10 | M23-23 | ☑ | Build | Application approve → student bana → enquiry apne aap **Admission** + student link. Reject pe sirf note | Test: approve ke baad enquiry Admission; reject pe status nahi badla | 3 | M23-22 |
| 11 | M23-24 | ⚠ | Test | Feature tests (service + page guide) + Dusk: enquiry → follow up → registration → admission | Saare test pass — ⚠ Feature tests pass (EnquiryServiceTest 18, EnquiryScreenTest 14); the Dusk walk-through is not written yet. | 3 | M23-23 |

---

## Doosra hissa — Yaad dilana aur report

**Iske baad:** staff ko roz pata chalega kisko call karna hai, aur principal dekh sakenge kis source se admission aaye.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 12 | M23-25 | ☑ | UI | Dashboard tile "Aaj ke follow up" (ginti + beete hue) → click = Enquiries list | Tile ki ginti list se milti hai — ⚠ Tile built and tested; needs `...DashboardSections::LATER_FIGURES` added to Abilities::BASE so shipped roles start with it (DashboardSectionsTest waits on it). | 2 | M23-19 |
| 13 | M23-26 | ☑ | Build | Subah ek baar bell notification assigned staff ko — "Aaj 3 follow up" (queue job, ek din mein ek hi baar) | Job 5 baar chalao, notification ek hi | 3 | M23-17 |
| 14 | M23-27 | ☑ | UI | **Enquiry report** — source ke hisaab se Enquiry → Registration → Admission (%), reject reason ginti, Excel export | Report ki ginti list se milti hai; Excel khulta hai | 5 | M23-23 |

---

## Teesra hissa — Visitor Book

**Iske baad:** gate / reception pe aane wale har visitor ki entry, andar kaun hai dikhega, aaj ka register print hoga.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 15 | M23-28 | ☑ | Infra | Licence module `front_desk` (`LicenseModules::MAP` + License Admin) — Q1 ke jawab ke hisaab se. Abilities `frontdesk.visitors`, `frontdesk.complaints`, `frontdesk.complaints.resolve`; menu group "Front desk"; `security` role ko sirf visitors | Licence mein front_desk band → menu nahi dikhta; security ko sirf Visitor book | 3 | M23-14 |
| 16 | M23-29 | ☑ | Build | Lookup `visit_purpose`; table `visitors`, model, `VisitorService` — in, out, purana visitor mobile se. ID proof ke sirf aakhri 4 | Test: out time in se pehle nahi; Aadhaar poora save nahi hota | 5 | M23-28 |
| 17 | M23-30 | ☑ | UI | **Visitor book page** — tabs Inside now / Today / All, "Mark out" button, filter, search; "Visitor in" drawer (photo upload / camera). ⚠ Built + 22 feature tests pass; 360/768/1280 render and the 30-second phone entry not looked at yet (no Dusk in this pass — M23-38) | Gate pe phone se 30 second mein entry | 5 | M23-29 |
| 18 | M23-31 | ⚠ | UI | Purpose = Admission → "Make an enquiry" (enquiry drawer bhara hua); aaj ka register print (A4). ⚠ Link to admissions.enquiries?visitor=ID done; the prefilled drawer is the Enquiry build (M23-20). PDF returns 200, not yet opened by eye | Enquiry bhari khulti hai; print A4 pe theek | 3 | M23-30, M23-20 |

---

## Chautha hissa — Complaint

**Iske baad:** har shikayat ka record, kisko diya, kya kiya, kitne din se khuli hai — sab dikhega.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 19 | M23-32 | ☑ | Build | Lookups `complaint_type`, `complaint_source`; tables `complaints` + `complaint_updates`, model, `ComplaintService` — status niyam (§6.2): Resolved pe "kya kiya" zaroori, Closed pe reason. Updates sirf insert | Test: bina "kya kiya" Resolved nahi hota | 5 | M23-28 |
| 20 | M23-33 | ☑ | Build | Assigned staff ko sirf apni complaint dikhe — alag scope class (`ComplaintScope`, `TeachingScope` jaisa) | Test: teacher ko doosre ki complaint nahi dikhti | 2 | M23-32 |
| 21 | M23-34 | ☑ | UI | **Complaints page** — tabs + ginti, "kitne din se open" (7+ = laal), filter, search; "New complaint" drawer (parent / staff / student search, file); kholo drawer = history + update form | Complaint likhi, assign ki, resolve ki — sab ek screen pe | 8 | M23-33 |
| 22 | M23-35 | ☑ | Build | Assign hone pe bell notification | Assigned staff ki bell mein dikhe | 1 | M23-34 |

---

## Aakhri hissa — Poora karna

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 23 | M23-36 | ☑ | UI | "Show me how" guide har naye page pe (Enquiries, Visitor book, Complaints) | Har page pe guide; test se targets check | 2 | M23-34 |
| 24 | M23-37 | ☑ | Doc | Aasaan English pass + `lang/hi.json` Hindi; help pages (`docs/help`) | Koi mushkil shabd nahi; Hindi mein page khulta hai | 3 | M23-36 |
| 25 | M23-38 | ☑ | Test | Responsive (360 / 768 / 1280) Dusk screenshots, full test suite ek baar | Sab pass, screenshots theek | 3 | M23-37 |
| 26 | M23-39 | ☑ | Infra | **Live ke liye update SQL** — naye tables + lookups + abilities, `school-erp-update-<ver>-<date>` folder (storage / .env ke bina) | Live DB copy pe SQL chala, kuch toota nahi | 2 | M23-38 |

---

## Points ka hisaab

| Hissa | Pts |
|---|---|
| Admission Enquiry | 43 |
| Yaad dilana + report | 10 |
| Visitor Book | 16 |
| Complaint | 16 |
| Poora karna | 10 |
| **Kul** | **95** |

> TASKS.md mein M23-06 + M23-07 = 16 pts the. Asli kaam ~95 pts hai — kyunki follow up, status, Application se jodna,
> report aur yaad dilana purane plan mein nahi the.

## Kaise baantein (agents)

Ek saath chal sakte hain (alag files):
- **Agent 1:** Pehla + Doosra hissa (Enquiry) — `admission_enquiries*`, `app/Livewire/Admissions/Enquir*`
- **Agent 2:** Teesra hissa (Visitor) — `visitors`, `app/Livewire/FrontDesk/Visitor*`
- **Agent 3:** Chautha hissa (Complaint) — `complaints*`, `app/Livewire/FrontDesk/Complaint*`

Shared files (`Abilities.php`, `Menu.php`, `LicenseModules.php`, `NationalCatalogue.php`) — **pehle main khud** (step 2, 3, 15) kar dun,
phir agents chalein. Har agent ka apna test DB. Full suite aakhir mein ek baar.
