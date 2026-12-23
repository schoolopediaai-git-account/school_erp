---
module: M15
title: Staff incomplete data — the details staff records still lack
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk, receptionist, accountant, librarian]
abilities: [staff.incomplete, staff.incomplete:edit]
screens:
  - /staff/incomplete
  - /staff/incomplete/staff
keywords:
  - staff incomplete data
  - staff missing data
  - staff missing details
  - pan missing
  - bank account missing
  - pf uan
  - staff photo missing
  - fill in
audience: office, principal
---

# Staff incomplete data

**Staff → Staff incomplete data** shows which details are missing from staff
records, designation by designation — and lets you fill them in without
opening each record.

## Read the table

- Each **row** is a detail: date of birth, gender, blood group, department,
  highest qualification, mobile, email, Aadhaar, PAN, photograph, address +
  PIN, PF UAN, and bank account + IFSC.
- Each **column** is a designation. The number is how many staff with that
  designation do not have that detail. **On roll** at the top is how many
  staff it has.
- **Total** adds the row up; **Complete** means nobody is missing it.
- Pick a **Designation**, or **Teaching** / **Non-teaching**, to count only
  those staff.

Only staff **on the roll** are counted: status Active or On leave. Somebody
who has resigned, retired or been removed is not counted.

## Fill in a missing detail

1. Click a number. The staff missing that detail open, with a box for it in
   each row.
2. Type or pick the value. It saves **on its own** — text when you move to
   the next box (Tab), a list or a date as soon as you pick it. There is no
   Save button.
3. The row turns **green** with **Saved**. It stays on the list until you
   open the page again.

The same checks as the staff form apply: Aadhaar and PF UAN are 12 digits, a
PAN looks like ABCDE1234F, an IFSC like HDFC0001234, a mobile number is 10
digits starting with 6–9, and an email cannot be another staff member's.

- **Address + PIN** and **Bank account + IFSC** have two boxes; each saves
  on its own.
- **Aadhaar**, **PAN** and the **bank account number** are shown masked once
  saved.
- **Photograph**: choose an image (up to 4 MB). It is stored as the staff
  photograph straight away.

## Who can do this

- **View** on *Staff incomplete data* (Settings → Permissions) shows the page.
- **Edit** on it lets you fill the gaps. Without it the list can be read only.
