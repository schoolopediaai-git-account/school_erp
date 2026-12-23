---
module: M23
title: Visitor report — every visitor between two dates, with totals and Excel
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk, receptionist]
abilities: [frontdesk.visitors.report]
screens:
  - /front-desk/visitors/report
keywords:
  - visitor report
  - visitors this month
  - visitor list
  - visitor excel
  - parents visited
  - time inside
  - visitor type
audience: office
---

# Visitor report

**Front desk → Visitor report** lists every visit between two dates: who the
visitor was, why they came, whom they met, the child for a parent, when they
came in and went out, and who wrote them in.

## See the visits

1. Open **Front desk → Visitor report**. It starts with this month so far.
2. Change **From** and **To** to see other days.
3. If you like, make the list shorter:
   - **Visitor type** — Parent, Vendor / Delivery, Guest and so on.
   - **Why they came** — the visit purpose.
   - **Staff met** — one member of staff.
   - **Class** and then **Section** — parents of that class's children. A
     child is shown in the class they were in on the day of the visit.
   - **Inside or out** — only those still inside, or only those marked out.
4. **Clear filters** goes back to this month with nothing picked.

## The totals on top

- **Visitors** — how many visits.
- **People** — everyone who came, counting the people who came together.
- **Still inside** — visits not marked out.
- **Average time inside** — of the visits that were marked out.

The totals are for the whole list, not just the page on screen.

## Each line

Photo, name, mobile, how many people, visitor type, why they came, the staff
member met, the child (class - section, roll number, and the RTE badge for an
RTE child), the note, the in and out time, the time inside, and who wrote the
visit in.

## Excel

The report is for reading on the screen; there is no print.
**Excel** saves every visit in the table as a spreadsheet, with a second
sheet of the totals.

## Who can use it

<!-- ability: frontdesk.visitors.report -->

- The **receptionist, clerk**, the heads, the principal and the admin.
- **Security** (the gate) does not get it — they keep the Visitor book only.
- Anybody else can be given it on **Settings → Permissions → Front desk →
  Visitor report**.
