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

# Students

**Academics → Students** is the register for the current academic session.
Office staff see every student. A teacher sees only the students of the
classes they teach (classes are given on **Timetable setup**). A parent sees
only their own children, and can only read.

## Find a student

1. Go to **Academics → Students**.
2. Type a name or admission number in **Search**. The list narrows as you type.
3. To see one class, pick it in **Class**. Then pick the section in **Section**
   — the two are separate, and **Section** stays greyed out (*Pick a class
   first*) until a class is chosen. Leave **Section** on *All sections* to see
   the whole class.
4. Use **Status** to see, for example, only active students, and **Show** for a
   ready-made slice: *RTE students*, *Students with siblings* or *Students with
   a concession*.
5. Click a column heading (**Adm. no**, **Student**, **Class**, **Roll no**,
   **Father / guardian**, **Status**) to sort by it; click it again to reverse.
6. Press **Clear** to drop every filter.

The count next to the filters says how many students match. The filters are
kept in the page address, so a refresh, the back button or a link you send a
colleague opens the same list.

## Look at a student's details

1. On **Academics → Students**, click the student's row (or their name).
2. A side panel opens with their photograph, class and status, and the
   sections **School**, **Personal**, **Parents and guardians**, **Address and
   emergency**, **Health** (when anything is recorded) and **Documents**.
   Aadhaar is shown masked here.
3. If the child has brothers or sisters in the school, **Brothers and sisters**
   lists them. Press **Open →** on one to see their record in the same panel.
4. Click a document under **Documents** to open it in a new tab.
5. The buttons at the bottom of the panel are **Edit record**, **Transfer
   certificate**, **Character certificate** and, at the far right in red,
   **Remove student**. You only see the ones your role allows.

Nothing can be changed in the panel itself — changes are made with **Edit
record**.

From other screens — Collect fees, fee assignment, RTE claims, transfer and
character certificates, the marks register — click a student's name in any
side panel to open their record here in a new tab.

## Add a new student

<!-- ability: students.view:add -->

1. Go to **Academics → Students** and press **New admission**.
2. Step **Admission**: check the **Date of admission** (today by default) and
   the **Admission type**, and choose the **Class**. Choose the **Section** if
   you know it (it can be left blank). **Stream** is for classes XI and XII.
   Fill **Roll number**, **House** and **Admission under RTE … quota** if they
   apply (the percentage is the school's own, from **System → School
   details**). Under **Board registration**, check the **Board** — it offers only
   the boards ticked on **System → School details** and starts on the school's
   main board; pick another if the student studies under it. Then fill the
   **APAAR ID**, **PEN** and **Board registration number** if you have them.
   The **Admission number** is shown as a preview — it is given by
   the system when you save, never typed. (Once the student is saved, it can
   be corrected on **Edit** — see *Edit a student*.) Press **Continue**.
3. Step **Student**: type the **First name** and **Last name** (and **Middle
   name** if any) exactly as on the birth certificate — they print on the
   marksheet and the TC. Fill **Date of birth**, **Gender** and **Category**
   (these are required) and the other details you have. Tick the **Statutory
   flags** that apply; if you tick **CWSN — child with special needs**, a
   **UDISE number** field appears and becomes required. Press **Continue**.
4. Step **Parents**: if a brother or sister already studies here, use **Parent
   already in this school?** first — type the parent's mobile number (or a
   Parent ID, a child's name or admission number) in **Parent's mobile number**
   and press **Find**, then press **Link** on the right family. The parents and
   address are copied into the empty fields of the form; check them.
   Otherwise fill **Father** (**Full name** and **Mobile number** are required)
   and **Mother** (**Full name** is required). Press **Continue**.
5. Step **Address**: fill the **Permanent address** — **House / flat number and
   street**, **State**, then **District**, **City / town / village** and **PIN
   code**. Under **Emergency contact**, choose **Who to call**: *Father* or
   *Mother* takes their name and mobile from the Parents step; *Someone else*
   asks for **Contact name**, **Relationship** and **Mobile number**. Press
   **Continue**.
6. Step **Previous school**: for a transfer admission, **School name** and **TC
   number** are required; fill **Board**, **Last class attended** and **TC date**
   too. Leave it blank for a fresh admission. Press **Continue**.
7. Step **Health & other**: fill **Known allergies** and **Chronic conditions**
   if any, tick **Requires school transport** if needed, and set **Fee
   concession** and **Status** (active by default). Press **Continue**.
8. Step **Documents** says *Save first* — documents can only be attached once
   the student exists. Press **Admit student**.
9. A message confirms the student has been admitted with their admission
   number, and the form opens again on the **Documents** step. Choose the
   **Document type**, pick the **File**, and press **Upload document**. Repeat
   for each document (birth certificate, address proof, photograph…).

You can jump to any step by clicking it on the left, but jumping forward still
checks the steps in between. **Back** never checks anything. If a field is
wrong, a red box at the top lists every problem and the field is marked.

What you type is kept in this browser tab until you save, so an accidental
reload does not lose a half-done admission — the form says *Your unsaved
changes on this form are back.*

## Link a brother or sister to a student

<!-- ability: students.view:edit -->

1. Open the student's form — **New admission**, or **Edit** on an existing
   student — and go to the **Parents** step.
2. Under **Parent already in this school?**, type the parent's mobile number,
   a Parent ID, or the other child's name or admission number in **Parent's
   mobile number**, and press **Find**.
3. Each family found shows its Parent ID, its parents, address and children.
   Press **Link** on the right one.
4. The box now says **Linked to Parent ID** with the brothers and sisters
   listed. To undo a wrong link, press **Unlink** next to the child.
5. Press **Admit student** (new) or **Save changes** (edit). Nothing is stored
   until you save.

Linked children share one Parent ID, so a parent's details and photograph are
the same for all of them.

## Edit a student

<!-- ability: students.view:edit -->

1. Go to **Academics → Students** and find the student.
2. Open **Actions** on their row and choose **Edit** — or open their side
   panel and press **Edit record**.
3. Move to the step you need by clicking it on the left, or with **Continue**.
4. Change what is needed.
5. Press **Save changes** — it is at the top of the page and in the bar at the
   bottom, on every step.

To correct an **Admission number** that was given or typed wrongly, change it
on the **Admission** step and press **Save changes**. Change it only to fix a
mistake: the number must not belong to another student, and the form says so
under the field if it does.

To move a student to another board, change **Board** on the **Admission**
step. A board the school no longer offers shows as *(no longer offered)*; it
stays as it is unless you pick another.

If you change the **Date of admission**, the fees are worked out again for the
new date and the message says what was added or taken off. Instalments
already paid are kept as they are.

To add or remove a document, go to the **Documents** step: **Upload document**
adds one; **Remove** next to a document takes it off the record (it asks
first).

## Quick edit a student

<!-- ability: students.view:edit -->

For the details you see on the list, you do not need the full form.

1. Go to **Academics → Students** and find the student.
2. Open **Actions** on their row and choose **Quick edit**.
3. A panel **Quick edit** opens with: **Admission no**, **First name**,
   **Middle name**, **Last name**, **Date of birth**, **Admission under RTE**,
   **Class**, **Section**, **Board**, **Roll no**, **Father's name**,
   **Father's mobile**, **Mother's name** and **Mother's mobile**.
4. Change what is needed. **Section** shows only the sections of the chosen
   class; if you change **Class**, pick the **Section** again.
5. Press **Save**. The row on the list shows the new details. If something is
   wrong, the message is under that field.

Changing the father or the mother here changes them for every brother and sister, because
they share the same parents.

For anything else — address, documents and the rest — press **Open
full form** in the panel. **Cancel** closes the panel without saving.

**Quick edit** is its own tick under Students, on Permissions and on a person's
Login access, apart from **Edit**. A teacher can quick edit only the students of
the classes they teach, and can move a student only to a class they teach.
Parents do not see **Quick edit**.

## Remove a student

<!-- ability: students.view:delete -->

1. Go to **Academics → Students** and find the student.
2. Open their side panel and press the red **Remove student** button at the
   far right of the bottom bar — or open **Actions** on their row and choose
   the red **Delete** at the end of the menu.
3. The dialog **Remove this student?** names the student and their admission
   number. Check it is the right child.
4. Press **Remove student**.

The student leaves the register, but the record is kept, not erased — a
transfer certificate or a receipt may still need to find them years later.
There is no button on this screen to bring a removed student back.

A student who is leaving the school should normally get a **transfer
certificate** instead (see *Transfer certificates*): that marks them
Transferred and keeps them in the records properly.

## Renumber the roll numbers of a section

<!-- ability: students.view:edit -->

1. Go to **Academics → Students**.
2. Pick the **Class**, then the **Section** (a class with sections needs one
   picked, since each section counts from 1).
3. Press **Renumber rolls** next to the count.
4. The dialog shows the new order — by first name, then surname — with the
   new number beside the current one.
5. Press **Renumber** to save it, or **Cancel**.

Students who have left keep the number they left with. A teacher can do this
only for a section they teach.

## Export

<!-- ability: students.export -->

1. Go to **Academics → Students**.
2. Set the filters for the students you want — **Class**, **Section**,
   **Status**, **Show**, **Search**. With no filter, the whole register is
   exported.
3. Press **Export to Excel**. The button says *Preparing…* while the file is
   made.
4. An Excel file named like `students-2026-10-04.xlsx` downloads.

The file has every student the filters leave — all pages, not only the one on
screen — with every detail of the student and their parents (Parent ID,
father's and mother's name, mobile, email, occupation, income) and their
brothers and sisters. Aadhaar is masked. A teacher's export holds only the
classes they teach.

## Add or change photographs

<!-- ability: students.photos:edit -->

1. Go to **Academics → Photographs**.
2. Pick the **Class**, then the **Section**. Use **Show** → *Photograph missing*
   to see only students where the student's, father's or mother's photograph
   is still missing, or **Search** by name or admission number.
3. Each row has three columns: **Student's photograph**, **Father** and
   **Mother**. Under a face, press **Add** (or **Change** if there is one
   already) and pick an image.
4. The photograph saves at once — there is no Save button. A message confirms
   it.
5. To take one off, press **Remove** under it and confirm.
6. If a cell says *No father on record* or *No mother on record*, press **Add
   on Parents** to add the parent first, then come back. <!-- step-ability: parents.view -->

A parent's photograph belongs to the family: added or changed for one child,
it is the same for every brother and sister, and the cell says *Shared with
brothers and sisters*.

Without Edit on Photographs, or in a closed session, the page is read-only:
each face just says **Recorded** or **Missing**.

## Things that go wrong

- **I can't see the New admission, Edit or Remove buttons** — your role has
  only View on Students. Add, Edit and Delete are given on **System →
  Permissions**.
- **Section is greyed out** — pick a **Class** first. On the admission form, a
  class with no sections yet says *Pick a class first, or assign sections to it
  in Settings*.
- **A teacher can't find a student** — teachers see only the classes they
  teach. Ask the office to check the classes given on **Academics → Timetable setup**.
- **"You can only put a student in a class you teach."** — a teacher tried to
  admit or move a student into a class they do not teach.
- **Continue does nothing but shows red fields** — something on the step is
  missing or wrong. The red box at the top lists every problem. Mobile numbers
  are 10 digits starting with 6–9; Aadhaar is 12 digits; PIN code is 6 digits.
- **"A transfer admission needs the previous school" / "…needs the TC
  number"** — the **Admission type** is a transfer, so the **Previous school**
  step needs the school name and TC number.
- **"A UDISE number is required once the student is marked CWSN."** — fill the
  **UDISE number** on the **Student** step, or untick CWSN.
- **The Documents step says "Save first"** — documents attach to a saved
  student. Press **Admit student**; you land back on Documents to upload.
- **"That file is larger than 8 MB." / "Upload an image or a PDF."** — the
  form takes images or PDFs up to 8 MB. Images are stored as smaller WebP
  files automatically.
- **"The photograph must be under 4 MB."** (Photographs page) — use a smaller
  image; JPG, PNG or WebP.
- **Find shows "No parent found for this"** — check the number, or the parents
  may not be on the register yet; fill them in on the form.
- **"No students found"** — the filters leave nobody. Press **Clear filters**.
