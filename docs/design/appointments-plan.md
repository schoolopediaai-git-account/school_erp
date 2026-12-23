# Parent Appointment — plan

> Status: **built** (2026-11-10) — ERP + API + mobile app. Live: appointments-update.sql.
> Front desk module ka hissa (docs/design/front-desk-module.md).

---

## 1. Ek line mein

Parent mobile app se **Front office / Accounts / Principal** se milne ka time maangta hai → request ERP mein
**Front desk → Appointments** list mein aati hai → receptionist ko **bell + desktop popup + phone push** milta hai →
receptionist time pakka (Confirm) ya mana (Decline) karta hai → parent ko app pe push aata hai.

---

## 2. Kya banega

| # | Cheez | Kahan |
|---|---|---|
| 1 | "Book appointment" screen + "My appointments" list | Parent mobile app |
| 2 | Appointments page (list + drawer: Confirm / Decline / Done) | ERP → Front desk |
| 3 | Dashboard tile "Appointments today" | ERP dashboard + staff app home |
| 4 | Notification: bell + **desktop popup** + phone push | ERP web + mobile app |
| 5 | Staff app screen "Appointments" (confirm / decline phone se) | Mobile app (staff login) |
| 6 | Permissions: sab kuch Settings → Permissions se on/off | ERP |

---

## 3. Project ke niyam jo lagenge (pehle se tay)

- "Kisse milna hai" aur "Time slot" **tables se** (lookups), hard-coded list nahi.
- Drawer sidebar tak (`<x-drawer>`), button "Cancel", koi native alert/confirm nahi — app ka apna modal.
- Parent sirf **apne bachchon** ke liye maang sakta hai (`ParentScope`). Staff ka scope alag class.
- Licence: `frontdesk.*` already `front_desk` module mein — naya module nahi chahiye.
- Live DB pe: migration + **incremental update SQL**, DB replace nahi.
- API badle to `docs/api.md` mobile app repo mein copy.
- Chatbot: `Data/Topics/Appointments.php` (parent: "meri appointment kab hai", staff: "aaj kitni appointments").
- Screen ke shabd aasaan English; hi.json mein keys.

---

## 4. Parent app (mobile)

### 4.1 Book appointment — kya bharenge

| Field | Kaisa | Zaroori |
|---|---|---|
| Child | Dropdown (ek hi bachcha ho to apne aap chuna, chhupa) | Haan |
| Meet with | Front office / Accounts / Principal — lookup `appointment_with` | Haan |
| Date | Calendar: aaj se aage, Sunday + Holiday list ke din band, max **14 din** aage (setting) | Haan |
| Time | Lookup `appointment_slot` (jaise 9–10, 10–11, 12–1 …) | Haan |
| Reason | Text, 500 akshar tak | Haan |

- Submit pe "Request sent. The school will confirm the time." — status **Waiting**.
- Ek parent ki ek din mein ek hi "Meet with" ke liye ek khuli request (dobara bheje to rok de).

### 4.2 My appointments

- List: date, time, kisse, status badge (Waiting / Confirmed / Declined / Cancelled / Done).
- Confirmed pe school ka diya hua **pakka time** + note dikhe.
- Waiting ya Confirmed ko parent **Cancel** kar sake (reason optional) → receptionist ko notification.

---

## 5. ERP — Front desk → Appointments

### 5.1 List

- Filters: Status (default "Waiting"), Date (Today / Upcoming / custom), Meet with.
- Columns: Student (+ class-section, `<x-rte-badge>`), Parent + mobile, Meet with, Asked date/time, Confirmed time, Status, Source (App / Desk).
- Upar patti: "3 waiting · 5 today".

### 5.2 Drawer (row pe click)

- Poori detail + history (kisne kab kya kiya).
- **Confirm**: date + time pehle se parent wala bhara, badal sakte; "Who will meet" (staff, optional); note to parent.
- **Decline**: reason (lookup `appointment_decline_reason` + note).
- **Done** (mil liye) / **No show** — sirf Confirmed ke baad, us din ya baad mein.
- Confirm ke baad bhi time badal sakte (Reschedule) → parent ko phir push.

### 5.3 Desk se entry (Add)

- Parent ne phone kiya → receptionist khud appointment bana de (Source = Desk), seedha Confirmed.

### 5.4 Visitor book se jodna

- Done karte waqt "Add to visitor book" tick → Visitor book mein entry (naam, mobile, purpose, meet staff) bhar jaaye.

---

## 6. Notifications

| Kab | Kisko | Bell + desktop popup | Phone push |
|---|---|---|---|
| Parent ne request bheji | Har active user jiske paas `frontdesk.appointments` (default: receptionist) | Haan | Haan |
| Parent ne cancel kiya | Wahi | Haan | Haan |
| Confirm / Reschedule / Decline | Parent | — (parent ka web nahi) | Haan |
| Appointment ke din subah (7 baje ke baad) | Parent (Confirmed) | — | Haan (yaad dilana) — bina cron, §6.3 |

- Pattern wahi jo `ChildLeaveAsked`: `toDatabase` (bell) + `PushesToPhones` (FCM), push response ke baad (live pe queue nahi).
- Push ka text lock screen layak: sirf bachche ka first name, reason nahi.

### 6.1 Desktop popup (naya, ERP web)

Abhi bell har 60 sec poll karta hai, par popup nahi aata. Plan:
- Bell poll mein **naya unread** mile (pichhle poll ke baad wala) → neeche-daayein app ka apna popup card:
  icon + title + body + **Open** / **Cancel**, 10 sec mein khud band, ek saath 3 se zyada nahi.
- Poll 60s → **30s** (sirf jab tab khula ho).
- Tab background mein ho to browser ka OS notification (permission ek baar maangna) — *Sawaal Q5*.
- Halki "ding" awaaz — *Sawaal Q6*.

### 6.2 Mobile popup

- App band / background: FCM heads-up notification (Android high-importance channel), tap → Appointments screen.
- App khula ho: upar in-app banner (abhi foreground mein dikhta hai ya nahi — mobile repo `push_host.dart` check karke pakka karna).
- Receptionist **phone ya desktop, dono se** Confirm / Decline / Done kar sake (Q9). Jo pehle kare wahi chalega;
  doosri jagah se dobara dabaye to "Already confirmed by <naam>" — dono jagah list turant taaza.

### 6.3 Yaad-dilana bina cron (live pe sirf FTP)

Live host pe cron / worker nahi chal sakta, isliye `Schedule::` pe bharosa nahi:
- **Pehli request se chalu:** din mein 7 baje ke baad ERP web ya API pe jo bhi pehli request aaye (koi bhi user, parent
  app ka khulna bhi), uske **response ke baad** (`dispatch()->afterResponse()`, push jaisa) aaj ki Confirmed
  appointments ke parents ko push jaata hai.
- Dobara na jaaye: har appointment pe `reminded_at` column, aur ek din ka cache flag `appointments-reminded:<date>` taaki
  har request pe DB query na ho.
- Agar appointment **aaj** ki hi confirm hui → reminder alag nahi, confirm wala push hi kaafi (`reminded_at` bhar do).
- Local / jahan cron hai wahan bhi yahi tareeka — ek hi raasta, do nahi.
- Ye ab ek alag general cheez hai — **docs/design/web-scheduler-plan.md** (saare cron kaam codebase se chalein);
  appointment reminder us list ka ek kaam `appointments:remind` (07:00) banega.

---

## 7. Dashboard

- Naya section `dashboard.appointments` — "Appointments": aaj ki Confirmed list (time ke kram mein) + Waiting ginti, click → list.
  Web dashboard + staff app home dono. Dikhe sirf `frontdesk.appointments` ke saath.
- Parent app home: agli Confirmed appointment ka chhota card (`dashboard.child-appointments`).

---

## 8. Kaun kya kar sakta hai (abilities)

| Ability | Kya | Default kise |
|---|---|---|
| `appointments.child` | Parent app: book + apni list (PARENT_APP mein ek tick) | parent |
| `frontdesk.appointments` (+ add / edit / delete) | Appointments page, confirm / decline / done, **notification bhi isi se** | receptionist, principal, admin |
| `dashboard.appointments` | Dashboard tile | receptionist, principal, admin |

- Notification ability se jaata hai, role ke naam se nahi — school Settings → Permissions mein accountant ko tick de to use bhi aayega.

---

## 9. Tables

| Table | Khaas columns |
|---|---|
| `appointments` | school_id, academic_session_id, student_id, guardian_id, requested_by (user), meet_with_id (lookup), slot_id (lookup), asked_on, reason, status (waiting / confirmed / declined / cancelled / done / no_show), confirmed_on, confirmed_time, meet_staff_id, note_to_parent, decline_reason_id (lookup), decline_note, source (app / desk), visitor_id, decided_by, decided_at, reminded_at, created_by, soft delete |
| `appointment_updates` | appointment_id, status_from, status_to, note, user_id — **sirf insert** |

- Naye lookup types (`NationalCatalogue` mein defaults): `appointment_with` (Front office, Accounts, Principal),
  `appointment_slot` (9–10, 10–11, 11–12, 12–1, 2–3), `appointment_decline_reason` (Not available that day, Please come another day, Other).
- Setting: "Book up to N days ahead" (default 14).
- Indexes: (school_id, status, asked_on), (school_id, confirmed_on).

---

## 10. API (`/api/v1`)

| Method | Path | Kaun |
|---|---|---|
| GET | `/appointments/options` | parent — children, meet-with, slots, band din |
| GET | `/appointments` | parent — apni list |
| POST | `/appointments` | parent — nayi request |
| POST | `/appointments/{id}/cancel` | parent |
| GET | `/frontdesk/appointments` | staff (`frontdesk.appointments`) |
| POST | `/frontdesk/appointments/{id}/confirm` · `/decline` · `/done` | staff |

---

## 11. Tests (sirf inke + related)

- Parent: sirf apne bachche ke liye, band din / past date / 14 din se aage rokna, ek din ek khuli request, cancel.
- Staff: list scope, confirm / decline / done, history row, permission ke bina 403 (web + API).
- Notification: request pe ability wale users ko, decision pe parent ko; push payload mein reason nahi.
- Bell popup: naya unread → popup event, purana nahi.

---

## 12. Sawaal (aapko tay karna hai)

| # | Sawaal | Default (jawab na mile to) |
|---|---|---|
| Q1 | Accounts / Principal wali request bhi receptionist ke paas hi jaaye, ya seedha accountant / principal ko bhi notification? | Sab receptionist (ability wale) ko; principal ko bhi kyunki uske paas ability hai |
| Q2 | Time: parent slot chune (9–10 jaisa) ya sirf date, time school de? | Slot chune, school confirm kare / badle |
| Q3 | Desk se appointment banana (phone wale parent) is baar? | Haan |
| Q4 | Desktop popup **har** notification pe (leave, complaint, task …) ya sirf appointment pe? | Har notification pe |
| Q5 | Tab background mein ho to browser/Windows notification bhi? (browser ek baar permission maangega) | Haan |
| Q6 | Popup ke saath awaaz? | Nahi |
| Q7 | Appointment ke din subah parent ko yaad-dilana push? (cron chahiye — live pe FTP only, cron hai ya nahi?) | Haan agar live pe cron chal sake, warna baad mein |
| Q8 | Done pe Visitor book mein entry ka tick? | Haan, optional tick |
| Q9 | Staff app mein Appointments screen is baar, ya receptionist sirf push dekhe aur kaam ERP desktop pe kare? | Is baar — push tap karke phone se confirm ho sake |

### Jawab (owner, 2026-11-10)

| # | Jawab |
|---|---|
| Q1 | Haan — sab request `frontdesk.appointments` wale users ko (receptionist; principal / admin bhi kyunki unke paas ability). Kisi aur ko chahiye to Settings → Permissions mein tick |
| Q2 | Default — parent slot chune, school confirm kare / badle |
| Q3 | Default — haan, desk se bhi banegi |
| Q4 | **Har notification pe** popup (leave, complaint, task, appointment …) — bell ka kaam, kisi ek module ka nahi |
| Q5 | Default — haan, tab background mein ho to browser / Windows notification (permission ek baar) |
| Q6 | Default — awaaz nahi |
| Q7 | **Sirf FTP** — cron nahi. Reminder "din ki pehli request ke baad" chalega (§6.3) |
| Q8 | Default — haan, optional tick |
| Q9 | **Dono** — mobile app ya desktop, kahin se bhi confirm / decline / done |

### Baad ke faisle (owner, 2026-11-10, build ke baad)

| # | Faisla |
|---|---|
| R1 | **Remove** button rahega (soft delete, history rakhi rehti hai, parent ko nahi bataya jaata). Alag permission `frontdesk.appointments:delete` — default sirf admin + principal; kisi aur role ko Settings → Permissions se. Button sirf usi ko dikhe jiske paas ye tick ho — ERP drawer aur staff app dono (`can_remove`, `DELETE /frontdesk/appointments/{id}`) |
| R2 | Fees: `fees:assign` fail ho tab bhi `fees:accrue` chale — theek hai |
| R3 | Desktop popup: phone width (640px se kam) pe ek saath **2** card, badi screen pe 3 |
| R4 | **Who checks appointments** (2026-11-11): Permissions wala admin / principal Appointments page se ek staff chun sakta hai. Tab notification aur dashboard card sirf usi ko; use page + Add + Edit apne aap milte hain. Khaali = pehle jaisa, page wale sab. Chuna hua staff block ho jaaye to wapas sabko. |
