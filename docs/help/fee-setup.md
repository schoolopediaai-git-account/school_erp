---
module: M08
title: Fee setup — the class fee chart, fee heads, instalments, classes, late fee and giving fees to students
roles: [super_admin, admin, principal, accountant]
abilities: [fees.setup]
requires: []
screens:
  - /fees/setup
  - /fees/setup?tab=fine
  - /fees/setup?tab=overview
  - /fees/setup/import
  - /fees/setup/give
keywords:
  - fee setup
  - fees setup
  - set up fees
  - fee head
  - fee heads
  - fee group
  - fee groups
  - fee structure
  - price list
  - instalment
  - instalment plan
  - due date
  - monthly fee
  - quarterly fee
  - late fee
  - fine
  - fine rule
  - bus fee
  - transport fee
  - assign fees
  - assign fee group
  - who pays what
  - no fees assigned
  - unassign fee
  - fees setup kaise kare
  - fees setup kaise hoga
  - fee head kaise banaye
  - fee group kaise banaye
  - fees assign kaise kare
  - late fee kaise lagaye
  - fine setup
  - late fee kab se lagegi
  - bus fees kaise lagaye
  - kis bachche ki kitni fees hai
  - mid-year admission
  - mid year admission fees
  - admitted in between
  - bill from session start
  - bill whole session
  - joining instalment
  - apply to existing mid-year admissions
  - beech saal mein admission ki fees
  - mid session admission fees kaise lagaye
  - beech session admission fees
  - ek bachche ko fees do
  - kis bachche ko fees lagi
  - give fees to one student
  - joined mid-session
  - class wise fees
  - class-wise fee
  - link fee group to class
  - give class fees to all students
  - class ki fees sab par
  - class ki fees sab bachchon par
  - new admission fees automatic
  - naye admission par fees apne aap
  - who pays
  - new admissions only
  - admission fee only for new students
  - admission fee sirf naye bachche
  - rename fee head
  - fee head ka naam badle
  - excel import fees
  - fees excel se
  - fees from excel
  - fill from excel
  - fee template download
  - excel se fees kaise bhare
  - monthly installment
  - quarter ko monthly
  - pay monthly
  - sibling monthly
  - assign to students
  - pick students
  - transport fees kuch bachchon ko
  - bus fees chune hue bachche
  - hostel fees kuch bachchon ko
  - fee for some students only
  - class fee chart
  - fees chart
  - fee chart
  - class wise fees table
  - fees ka chart
  - fees chart kaise bhare
  - quarterly fees table
  - start like most schools
  - add class to fee chart
  - class on two fee charts
  - move student to another fee chart
  - student ka fee chart badalna
  - ek class do chart
  - fee chart mein class jodna
  - class kaise jode fees chart
  - add fee head
  - add instalment
  - installment add karna
  - kisht jodna
  - due date change
  - fee settings
  - groups given by ticks
  - remove class from chart
audience: accounts, principal
---

# Fee setup

**Student fees → Fee setup.** This is where the school decides what it charges
for, when it falls due and how much each class pays — and then gives those fees
to the students. Nothing is charged to anybody until the fees are given.

The page opens on the **Class fee chart**, laid out like the school's paper fee
chart: a row for every class, a column for every instalment of every fee head,
then what an **Existing student** and a **New student** pay in **a year**.
Everything else is a shortcut on that same screen:

- **+ Fee head** — add a fee head (tuition, computer, exam…).
- **+ Instalment** — add, move or take out an instalment and its due date.
- **Add class** — put classes on the chart, several at once.
- **Settings** (top right) — mid-year admissions, and where the RTE settings are.
- **Print** and **Excel** (top right) — print the chart, **Download template**
  or **Fill from Excel**.
- **Assign fees to students** — tick classes on the chart, then this button
  beside **Save fees** opens a page that bills the students of those
  classes, and lists each class's students to give the fees to one at a time.

The other tab:

- **Who pays what** — every student this session with the fee groups and heads
  they carry, what that bills, what is paid and what is due.

The **Assign to students** tab is hidden for now (since 14/10/2026). Fees are
given by class with **Assign fees to students**, and a fee only some students
pay (bus, hostel) with **Pick students** — see below. An old link to that tab
opens the chart, or **Assign fees to students** for the class it named.

Do the work in this order, once a year before collection starts:
fee heads → classes → type the amounts and **Save fees** → tick the classes
→ **Assign fees to students**. Bus and hostel fees are picked student by student.

**Show me how** (top right) starts a short walk-through of the chart.

A parent who cannot pay a quarter at once can pay it month by month. That is
done for one student on **Collect fees** — see *Pay monthly instead of
quarterly* in the Collect fees guide.

## Start like most schools

<!-- ability: fees.setup:add -->

A school with no fee heads and no instalment plans sees **Start like most
schools**.

1. Press **Start like most schools**, then **Set them up**. The ERP makes:
   - the plan **Quarterly**, with *April-June*, *July-Sept*, *Oct-Dec* and
     *Jan-Mar*, due on the 10th of April, July, October and January;
   - the plan **One time**, due when the session starts;
   - the fee head **Tuition Fee**, for every student, paid quarterly;
   - the fee head **Admission Fee**, for new admissions only, paid once.
2. No student is charged. The chart now asks **Which classes go on the
   chart?** — add your classes (next section).

To make your own heads instead, press **Or add a fee head yourself**.

## Add your classes to the chart

<!-- ability: fees.setup:add -->

The chart shows only the classes you add to it.

1. Open **Choose classes** under **Add class** (on an empty chart it sits in
   the middle of the page, under **Add your classes**).
2. Tick each class — *P.Group*, *Nursery*, *Class I* and so on. **Tick every
   class** ticks them all. The box says how many are ticked.
3. Press **Add**. Each class gets its own row, in the school's class order.

Behind each row is the class's own fee group, named after it (for example
*Class I Fee*). It is made empty; its amounts are what you type on the chart.

To take a class off, press the **×** beside its name and confirm **Take it
off**. Its row and the amounts typed for it go. If any student of that class
was already given fees through its group this session, it is refused and the
message says how many — take the fees off those students on **Assign to
students** first, or keep the class. <!-- step-ability: fees.setup:delete -->

### One class on two fee charts

Sometimes some students of a class pay one set of fees and the others pay
another (for example a day scholar and a boarder in *Class I*). Put the class
on a second fee chart too:

1. Open the second chart with its button above the chart.
2. Open **Choose classes** under **Add class**. A class already on another
   chart shows as *Class I (also on Junior classes)*.
3. Tick it and press **Add**. It gets its own row and its own empty fee group
   on this chart (for example *Class I Fee - Boarders*). Type its fees and
   press **Save fees**.

Its row says *Also on …* with the class's first chart. Every student of the
class stays on the first chart until you move them on **Give fees to
students** (see *Move students to another fee chart* below). A new admission
into the class gets the first chart; you can move them later.

The **×** on that row takes the class off this chart only; its students on
this chart go back to the first chart. To take the class off its first chart,
take it off the second chart first. In **Change** (the chart's panel) the
ticks are each class's first chart; a class here as a second chart is listed
without a tick.

## Type the fees on the chart

<!-- ability: fees.setup:edit -->

1. Each fee head's name sits over its instalments (for example **Tuition
   Fee** over *April-June*, *July-Sept*, *Oct-Dec*, *Jan-Mar*). A head paid by
   new students only says *New students only* under its name.
2. Type the fee in a box. Type it once in the first instalment and the other
   instalments of that head follow. If the instalments of a row differ,
   **Same for all** copies the first one to the rest.
3. **Tab** moves right, **Enter** moves down to the next class. Leave a box
   empty or type 0 where a class does not pay that fee.
4. **Existing student** and **New student** add up as you type. A new student
   also pays the heads for new admissions only, such as the admission fee.
5. The bar at the bottom says how many classes changed (*1 class changed*).
   **Undo changes** puts back what was saved.
6. Press **Save fees**. If something is wrong, the boxes turn red, the class
   says *Fix the red boxes*, and the list below says what is wrong and what to
   do — *nothing was saved*. Fix it and press **Save fees** again.
7. If everything is right, **Save these fees?** shows how many classes change,
   how many fee groups are made or changed, and each class's year for an
   existing and a new student. Press **Save fees**.

Saving the chart does not charge anyone. Then tick the classes and press
**Give fees to … classes** (below).

Leaving the tab or the page with changes not saved asks *Leave without
saving?* first. Opening **+ Fee head** or **+ Instalment** while typing keeps
what you typed.

**Print** prints only the chart, on A4 paper across, with the school's name
and *Fees for session …* at the top.

## Add a fee head

<!-- ability: fees.setup:add -->

A fee head is one thing on the bill — tuition, admission fee, computer fee,
bus fee.

1. Press **+ Fee head**. The **Add a fee head** panel opens.
2. Type the **Name** — it is the name on receipts and on the Excel sheet.
3. Pick the **Kind** (Tuition, Admission, Examination, Transport, Hostel,
   Activity, Other). An admission fee sets **Who pays** to *New admissions
   only* by itself.
4. Pick **Who pays**: *Every student*, *New admissions only*, *Continuing
   students only* or *Assign to students* (bus, hostel — see *A fee only some
   students pay*).
5. Pick **When it falls due** — one of the school's instalment plans. If the
   school does not have the right one yet, press one of **Or a new plan:**
   **Once**, **Four quarters**, **Every month** or **Two terms**. The plan is
   made when you save, with due dates on the 10th of each period; change them
   later with **+ Instalment**.
6. On a plan with more than one date, tick **Charged once a year, on the first
   date - not spread across the instalments** for a fee paid once a year.
7. Press **Add fee head**. Its columns appear on the chart; type each class's
   amount.

Two heads cannot have the same name. Capital letters and extra spaces do not
count, so *tuition  fee* is the same as *Tuition Fee*. A head removed earlier
comes back when its name is added again.

### Change or remove a fee head

<!-- ability: fees.setup:edit -->

Click a fee head's name on the chart (or on the strip under it). The same
panel opens with its answers. Change any of them and press **Save**. A change
applies to fees given from now on; students already billed keep their bill.

Once students have been billed for a head, its plan is locked. The panel says
*Already billed, so the plan stays. The name can change.* To charge it on other
dates, add a new fee head.

**Remove** (red, at the bottom right) asks first, then takes the head off the
chart and out of every fee group. A head never billed is deleted; a head that
was billed is kept for the receipts and bills, which stand as they are.
<!-- step-ability: fees.setup:delete -->

## Add, move or take out an instalment

<!-- ability: fees.setup:edit -->

1. Press **+ Instalment**, or the small **+** beside a fee head's name on the
   chart. The **Instalments and due dates** panel opens.
2. Pick the **Fee head**. Its plan's instalments in this session are listed:
   **Name**, **Due on** and **Grace days** (days after the due date before the
   late fee starts).
3. Change any name, date or grace days.
4. **Add instalment** adds one, a period after the last. <!-- step-ability: fees.setup:add -->
5. The **×** on a row takes that instalment out — usually June, when the
   school charges nothing. <!-- step-ability: fees.setup:delete -->
6. Press **Save dates**. The chart shows the new columns.

A plan belongs to every fee head on it. If another head falls due on the same
plan, the panel says *This also changes … - they fall due on the same plan.*

A class's yearly fee is split evenly over the instalments, so taking one out
makes each of the others larger; the year stays the same.

Once students have been billed on a plan, a date can still be moved, but an
instalment cannot be added or taken out. Once fees have been **collected** on
a plan, it is locked completely (see *Things that go wrong*).

## The late fee

<!-- ability: fees.setup:edit -->

A late fee is added to an instalment that is not paid by its due date plus the
days you set. One rule covers every class and every plan.

1. On the class fee chart press **Settings** and scroll to **Late fee setting**
   (`/fees/setup?tab=fine` opens Settings too). The late fee had its own tab
   until 24/11/2026.
2. Choose **Late fee**: *No late fee*, *Fixed, once*, *Per day*, *% per month*
   (a percent of the unpaid fee), or *Grows each month* (the amount for the 1st
   month late, twice it in the 2nd, and so on, for the months you type).
3. Fill in **Starts after (days)** — days past the due date; 0 means from the
   next day.
4. Fill in the **Amount** (fixed), **For each day late** (per day), or **% of
   unpaid fee, each month** (percent).
5. Optionally set **Cap (% of instalment)** — leave it blank for no cap.
6. Read the example line under the boxes (*For example, an instalment of
   ₹6,000 paid … days after its due date: … late fee*) to check the rule does
   what you mean.
7. Check **When the late fee starts** below: every due date this session with
   the first day a late fee is added if the instalment is still unpaid. It
   follows the days you typed, before you save. Due dates themselves are
   changed on the class fee chart (**+ Instalment**).
8. Press **Save late fee**.

The late fee is worked out on the fee still unpaid, never on a late fee. A
change applies to late fees worked out from now on; a late fee already on a
receipt stays as it was. The rule belongs to the school, not to a session, so
it can be changed while a closed session is selected too.

## Settings: where a mid-year admission's bill starts

<!-- ability: fees.setup:edit -->

A mid-year admission is a child admitted after the session began. One setting
covers every student.

1. Press **Settings** and scroll to **Mid-year admissions**.
2. Under **Bill a mid-year admission**, choose:
   - *From the instalment they join in* — the default. A child admitted on
     3 October pays from the October instalment; instalments already past are
     not charged, and a once-a-year fee (admission fee) moves to the instalment
     they join in.
   - *From the start of the session* — every instalment from April is charged.
     The instalments already past fall due on the admission date, so no late
     fee is counted from before the child joined. A once-a-year fee is still
     charged once.
3. Press **Save setting**. *Not saved yet* disappears.

New bills follow the setting as soon as it is saved. Bills already raised do
not change until you apply it (next section).

### Apply the setting to bills already raised

1. Save the setting first (above). Apply always uses the saved setting.
2. Press **Apply to existing mid-year admissions**, under the setting.
3. The panel shows one row per student whose bill would change: **To add**
   (amount and lines), **To take off** (amount and lines; *on RTE* if a line
   the government pays is among them), **Due dates moved**, and **Paid, kept as
   is**. The totals are at the top and at the foot of the table. Nothing has
   changed yet.
4. Check the figures. **Back to settings** goes back without changing
   anything.
5. Press **Apply to … students**, read the confirmation (it names the amounts
   added and taken off) and confirm.
6. A message gives the totals. Each student's change is also recorded in the
   activity log.

What Apply does:

- Instalments now owed are billed, or brought back if they were taken off
  earlier.
- Unpaid instalments no longer owed are cancelled. Their entries are reversed,
  never deleted. An instalment the government paid (RTE) is taken off the RTE
  claim too, and its voucher in Accounts is reversed.
- Unpaid instalments get the right due date.
- An instalment that has taken any money is **never changed**. It is listed
  under *Paid, kept as is* — refund it first if it should go.

Pressing Apply again changes nothing.

## Settings: collect fees in order

<!-- ability: fees.setup:edit -->

1. Press **Settings** and find **Collect fees in order**.
2. Ticked (the default): fees are taken previous year first, then instalment
   by instalment. Instalment 4 cannot be taken while instalment 1 is unpaid.
   Library fines and store sales can be paid any time.
3. Untick it to let the cashier take any fee first, as before.
4. Press **Save setting**. *Not saved yet* disappears. It holds from the next
   payment. The change is kept in the activity log.

## RTE settings

The RTE quota and the government's rate per child are set on **System →
School details**, card **RTE** (see the School details guide). **Settings** on
Fee setup has a link to it. Which instalments the government pays is marked
for each RTE student on **Collect fees**.

## Fill the class fees from Excel

<!-- ability: fees.setup:edit -->

Type every class's fees in one sheet and upload it. Nothing is saved until
you press **Save fees**.

Before you start, the ERP must already have every class, every fee head (with
its due dates) and every instalment name. The import never makes a class, a
head or an instalment for you.

1. Press **Excel** (top right) → **Download template**. The sheet has a row
   for every class and a column for every fee head and instalment, for
   example *Tuition Fee - April-June*. A head charged once has one column
   (*Admission Fee*). Today's amounts are filled in.
2. Type each class's amounts. Type **0** where a class does not pay a fee. Do
   not change the class names or the column names.
3. Press **Excel** → **Fill from Excel**. On **Fees from Excel**, choose the
   file under **Excel file (.xlsx or .csv, up to 10 MB)** and press **Check
   the sheet**.
4. If anything is wrong, you see *… things to fix* with the **Row**,
   **Column**, **What is wrong** and **What to do**. *Nothing was imported.*
   Fix the sheet and press **Upload the corrected sheet**.
5. If everything matches, you see **Check before saving**: how many
   **Classes**, **New fee groups**, **Fee groups changed** and **Students
   already billed**, and each class's amounts and year.
6. Press **Save fees**, read the box and press **Save fees** again.
7. **Fees saved** says how many groups were made or updated. Press **Back to
   Fee setup**.

The rules the sheet must follow:

- **Names must match the ERP.** Only capital letters and extra spaces are
  forgiven. One wrong name anywhere and nothing is imported.
- **No extra columns.** A column the ERP does not know (such as an old year's
  fee) stops the import. Delete it.
- **Every instalment of a head the same.** The ERP splits a head's year
  evenly over its instalments. The message says what each one should be.
- **0 means "this class does not pay it".** If students were already billed
  for it through the class's group, the import stops; type the amount back.
- **Classes that share a group need the same amounts.**
- **A class not on the chart yet** with amounts in the sheet is added to the
  chart, with its own group (for example *Class I Fee*).
- **Students already billed keep their bill.** The new amounts apply to
  students given the fees from now on.

## Assign fees to students

<!-- ability: fees.setup:add -->

This gives the students of a class their fees, and takes them off again. It is
one class at a time, one list and one **Save**, like the school's old ERP.

1. Save the chart first. While changes are not saved the button is greyed out
   and says *Save the fees first*. Fees are given at the saved amounts.
2. Tick the box before a class and press **Assign fees to students**, beside
   **Save fees**. The page opens on that class. With several classes ticked,
   it opens on the first; pick the others in **Class** at the top.
3. **Section**, **Category**, **House** and **Search** (name or admission
   number) make the list shorter.

Above the list, **Fees of …** says what the class pays - each fee head with its
yearly amount, one line for each fee chart the class is on - and how a student
who joined mid-session pays (the school's setting, changed under **Settings**).

### The list

- Every student of the class is listed. **A ticked student has the fees now.**
- **Fees** says, for each student: **Has fees** with *Billed … · Paid …*;
  **Partly** when only some of the fees are on them; **Not given yet** with
  *Will be billed …*; or **Nothing to give** with the reason.
- A student admitted after the session began shows **Joined mid-session**.

To change who has the fees:

1. **Tick** a student to give them the fees; **untick** one to take them off.
   The box in the heading ticks everyone; press it again to untick everyone
   whose fees can come off.
2. The row says what will happen - *Gets the fees when you save*, *Fees come
   off when you save* - and the bar at the foot counts it: *… students get the
   fees (₹…) · … students lose them*.
3. Press **Save**, then **Save** in the box.

- Taking fees off cancels the student's **unpaid** bills of these fees; nothing
  is deleted.
- **A student who has paid any of these fees cannot change here**: the box is
  greyed out and the row says *Paid some, so it cannot change here*. Change
  their fees on **Collect fees**.
- Giving needs the **Add** permission on Fee setup; taking off needs
  **Delete**.

### A class on two fee charts

<!-- ability: fees.setup:add -->

A class can be on two or more fee charts, for example *All classes* and
*Akashwani*. Then some of its students pay by one chart and the rest by the
other. The page works on **one chart at a time** - the chart you opened it
from, named over the title (*Fee chart: AKASHWANI*):

- **Fees of …** shows only that chart's fees.
- A ticked student has **that chart's** fees. Tick to give them, untick to take
  them off.
- A student of the class on another chart shows **On All classes**:
  - with no fees there, they can be ticked - **Save** moves them to this chart
    and gives its fees;
  - with that chart's fees, there is no box. Untick them on that chart's page
    first, then tick them here.
- A new admission starts on the class's first chart.

So, to give Class I some students All classes fees and others Akashwani fees:
open **All classes** on Fee setup, tick Class I, **Assign fees to students**,
tick the All classes students, **Save**. Then open **Akashwani**, tick Class I,
**Assign fees to students**, tick the Akashwani students, **Save**.

Each student's chart also shows on **Collect fees**, beside the class.

## A fee only some students pay (bus, hostel)

<!-- ability: fees.setup:add -->

### Pick students (Who pays: Assign to students)

The quickest way. Such a head is **never on the chart** and never given by
class — not by **Assign fees to students**, not to a new admission,
not by the Excel sheet. Only the students you pick pay it.

1. Press **+ Fee head**, set **Who pays** to *Assign to students*, type its
   **Amount** (what each picked student pays) and press **Add fee head**.
   **Pick students** opens at once. (Changing an existing head to *Assign to
   students* opens it too.)
2. **1 · Pick the class and section** — choose the **Class**, and a
   **Section** if you like. You can also type a name in **Search**.
3. **2 · Tick the students who pay it** — students who already have it are
   ticked. **All** ticks everybody shown. The bar at the foot says what will
   happen, for example *3 to add · 1 to remove*.
4. Press **Save**. A box names the counts and the students; press **Save and
   bill**.
5. Close the panel. Under the chart, **For picked students** lists the head
   with its amount and **Pick students (12)** — the number of students who
   have it. Press it to come back any time. The amount can be changed there; it
   shows *✓ Saved*.

Ticking new students needs the **Add** permission; unticking needs **Delete**.
A box that cannot be changed says why (money paid, came with a fee group, an
old price list).

A head on the chart cannot become *Assign to students* while classes carry it:
type 0 for it in every class on the chart and save first.

### Fee groups given by ticks (hidden for now)

The **Assign to students** tab — which gave a fee group to ticked students and
kept the **Groups given by ticks** — is hidden for now (since 14/10/2026). Use
**Pick students** (above) for a fee only some students pay, and **Give fees to
students** for a class's fees. Groups given that way earlier stay on the
students' bills and show on **Who pays what**.

A student cannot carry the same head twice: if two groups share a head, the
second one is refused for that student (*Already has … from …*).

## Check who pays what

1. Open the **Who pays what** tab.
2. The figures on top show **Students**, **With fees**, **No fees yet**,
   **Billed this year**, **Paid** and **Due now**.
3. Narrow the list with **Class**, **Section**, **Fee group**, **Show** or
   **Search**. **Clear** resets them.
4. Each row shows the student's **Fee groups**, **Heads**, **Billed**,
   **Paid** and **Due**. **Collect fees** on a row opens the student at the
   counter. <!-- step-ability: fees.collect --> **Assign fees** opens **Give
   fees to students** for the student's class, where a student without the
   class fees can be ticked and given them.
5. Press **Export to Excel** to download the list as it is filtered.

To take off a fee given by mistake, press the **×** on the group (or head) and
confirm **Unassign**. This works only while nothing has been collected from
the student this session. <!-- step-ability: fees.setup:delete -->

## Who can do what

- Anyone with Fee setup can look at the chart, open the panels and print.
- **+ Fee head**, **Add class**, **Add instalment**, **Start like most
  schools**, the class tick boxes and **Assign fees to students** need the
  **Add** permission.
- **Save fees**, changing a fee head, moving a due date, **Save late fee** and
  **Settings** need **Edit**.
- **Remove** on a fee head, the **×** on a class or an instalment, and
  **Delete group** need **Delete**.
- In a closed session everything is read only, except the late fee, which
  belongs to the school rather than to a session.

## Things that go wrong

- **"You can look at the chart, but changing fees needs the Edit permission on
  Fee setup."** — your role can only view this page. Ask the admin to give
  Add or Edit on Fee setup under **Settings → Permissions**.
- **A fee head is missing from the chart** — it is listed under the chart in
  **Not on the chart yet**: its plan has no due dates in this session. Press
  **Give it dates**. A head for picked students only is never on the chart; it
  is under **For picked students**.
- **"… cannot come off the chart: … given fees through "…" this session."** —
  take those fees off the students on **Who pays what** (**Unassign**) first,
  or keep the class.
- **"Fees have been collected on this plan, so it is locked"** — receipts have
  been issued against these dates. The receipts are listed; cancel them with a
  reason on each student's fee record first.
- **"Students have already been billed on these instalments…"** — you can move
  a date, but not add or take out an instalment. Add a new fee head on a new
  plan if the year really has to be split differently.
- **"… falls due before the instalment above it"** — put the dates in order.
- **"This session is closed…"** — a closed session's fees can only be looked
  at. Switch to the current session at the top of the page.
- **"Students have already been billed for …, so its instalment plan cannot
  change."** — a billed head keeps its plan. Its name can change.
- **"“…” is already on the list, with the short code …"** — two heads cannot
  have the same name. Give the new head a different name.
- **"… is in the fee group "…", which is given by class…"** — type 0 for that
  head in every class on the chart and save, then choose *Assign to students*.
- **A group will not assign / is greyed out** — the reason is written on it
  (*No heads in this group yet*, *… has no amount in this group*, *… has no due
  dates*). Fix it on the chart or under **Groups given by ticks**.
- **A student is listed as refused after Save** — the reason is beside the name:
  *Already has … from …*, *Not on the roll this session*, or *Money has already
  been taken on …*.
- **A changed amount did not change a student's bill** — amounts and dates
  apply to fees given from now on. Fees already given keep what they were
  billed.
- **"Save the mid-year setting first. Apply uses the saved setting."** — press
  **Save setting**, then **Apply to existing mid-year admissions**.
- **A mid-year admission's old bill did not change after the setting was
  saved** — press **Apply to existing mid-year admissions**.
- **"Nothing to give: every student already has their class fees."** — nothing
  was changed.
- **"Not given, the group is not ready: …"** — a class's row has no amount, or
  a head has no due dates. Type the amounts on the chart and **Save fees**, then
  press the button again.
- **"There is no class called "…" in the ERP."** / **"There is no fee head
  called "…" in the ERP."** / **"… has no instalment called "…"."** (Excel) —
  a name in the sheet does not match. Fix the spelling, or add it in the ERP
  first, then download the template again.
- **"… for …: every instalment must be the same amount (the ERP splits the
  year evenly)."** — type the same amount in each instalment of that head.
- **"… and … share the fee group "…", so their … must be the same."** — make
  the amounts the same.
- **"… for … is 0, but … students were already billed for it through "…"."** —
  type the amount back. To stop charging it, take it off those students first
  on **Who pays what** (**Unassign**).
- **An RTE student still owes an instalment** — press **Govt pays (RTE)** on
  its row on **Collect fees**.
