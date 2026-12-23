---
module: M23
title: Visitor book — write visitors in at the gate, mark them out, print the day's register
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk, receptionist, security]
abilities: [frontdesk.visitors, frontdesk.visitors:add, frontdesk.visitors:edit, frontdesk.visitors:delete]
screens:
  - /front-desk/visitors
keywords:
  - visitor
  - visitor book
  - visitor register
  - gate entry
  - gate pass
  - mark out
  - who is inside
  - security
  - guest
  - aadhaar
  - id proof
  - visitor type
  - parent visit
  - gate app
audience: office, gate
---

# Visitor book

**Front desk → Visitor book** keeps the visitor register: everyone who comes
to the gate or the front desk, why they came, whom they met, and when they
came in and went out. It works on a phone, so the gate can use it.

## Write a visitor in

1. Open **Front desk → Visitor book** and press **Visitor in**.
2. Type the **mobile** number first. If this person came before, their name
   fills by itself and the page says when they last came.
3. Check the **name**, and write **how many people** came together.
4. Pick the **visitor type** — who the visitor is: Parent, Vendor /
   Delivery, Guest, Job applicant, Government official or Other. It must be
   picked.
5. Pick **why they came** — Admission, Meeting, Parent meeting, Delivery,
   Interview or Other.
6. The **date** and **in time** are now already. Change them only if you are
   writing a visit late.
7. If they came to meet someone, pick the **staff member**.
8. When the visitor type is **Parent**, three more boxes show: pick the
   **class**, then the **section**, then the **child** (each child shows the
   roll number, and RTE for an RTE child). All three must be picked. For any
   other visitor type these boxes stay hidden and no child is kept.
9. Press **Save — visitor is in**. Enter in any box saves too.

Both lists are the school's own: **Settings → Lists → Front desk → Who the
visitor is** and **Visit purposes**. Add or rename values there. A visitor
type that **works as Parent** asks for the child.

## From the gate app

A guard with the Visitor book (and its Add and Edit) can write visitors in
from the **mobile app**. The app takes the visitor's photo with the camera —
it must show one clear face — and asks for the visitor type, why they came,
the staff member and a short note on why they came to meet. The in time is
the server's time. Visitors written on the app show here at once, and the
other way round.

## ID number and photo

- **ID number** — type it if the visitor shows an ID card. Only the **last 4
  digits** are kept; the full number (an Aadhaar, usually) is never saved.
  The list and the printed register show it as XXXX1234.
- **Photo** — on a phone, **Take photo** opens the camera. **Choose file**
  picks a photo already on the phone or computer. A photo of the visitor or
  of their ID card is fine. The photo is private: only people who can open
  the visitor book can see it.

## Mark a visitor out

1. Open the **Inside now** tab. It lists today's visitors who have not left.
2. When a visitor leaves, press **Mark out** on their row. The out time is
   written by itself.

Forgot to mark someone out? Click their name, write the **out time**, and
press **Save**. The out time can never be before the in time, and neither
time can be later than now.

## Find a visit

- **Inside now** — today's visitors still inside.
- **Today** — everyone who came today, with how long they stayed.
- **All** — every visit. Pick a **date** to see one day.
- **Search** by name or mobile. **Why they came** shows only one kind of
  visit.

A visitor from an earlier day who was never marked out shows **Not marked
out** on the All tab.

## Admission visitors — make an enquiry

When the reason works as **Admission**, the row shows **Make an enquiry**. It
opens **Front desk → Enquiries** with the visitor's name and mobile already
filled, so the school can follow the family up. Only people who can write
enquiries see this link.

## Visitor report

**Front desk → Visitor report** shows every visit between two dates, with
the totals, and downloads them in Excel or prints them on A4. See the
Visitor report guide.

## Print the day's register

Press **Print today's register**. It makes an A4 page (landscape) with every
visit of the day in the order they came in, and a column for the visitor to
sign. On the **All** tab with a date picked, the button prints that day.

## Change or remove a visit

- Click the visitor's **name** (or **Edit** in the row's menu) to change
  anything — a name spelt wrong, the out time written later, a new photo.
- **Remove** asks first. The visit leaves every list, but the record is kept,
  not erased. Removing needs the page's **Delete** permission (admin and
  principal to start with).

## Who can use it

<!-- ability: frontdesk.visitors -->

- **Receptionist, clerk, security**, the heads and admin can open it, write
  visitors in and mark them out.
- **Security** sees only the Visitor book from the front desk — not
  Complaints or Enquiries.
- Removing a visit is for admin and principal, unless given on
  **Settings → Permissions**.

## Things that go wrong

- **"The out time cannot be before the in time."** — check the in time; if
  it is wrong, fix it in the same form.
- **"The in time cannot be later than now."** — the phone's clock or the
  time typed is ahead. Write the real time.
- **"Write at least the last 4 digits of the ID."** — type 4 or more digits,
  or leave the box empty.
- **Name did not fill by itself** — it fills only when the mobile number
  matches an earlier visit exactly, all 10 digits.
- **No Make an enquiry link** — the reason picked does not work as Admission
  (Settings → Lists), or you do not have the Enquiries page.
