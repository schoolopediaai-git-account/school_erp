# Fees module of the Sophia / Schoolopedia ERP — a study

**What this is.** A read of the fees module in the existing Schoolopedia
(Infix-derived) ERP, made by logging into the live instance
(`sophiaschoolkota.com`) and the demo instance (`demo.schoolopedia.co.in`) as
admin and walking every screen the *Fees Collection*, *Accounts → Reports* and
*System Settings* menus expose. Screens are described as they behave, with the
route each one posts to, so this can be used as the requirement source when the
same ground is rebuilt here.

**Date read:** 2026-09-19. **Instances:** live (Sophia Girls Sr. Sec. School,
session 2026-2027) and demo. The demo build is *older* than live — live has a
fine waive-off feature the demo's invoice view still crashes on
(`Call to undefined method SmFeesAssign::feesWaiveOff()`), so where the two
differ, live is the newer truth.

**Not covered:** the parent/student-facing payment screens and the RazorPay
online flow were not opened (admin login only). Everything below is the admin
side.

**What came out of it:** [docs/design/fees-module.md](../design/fees-module.md) —
the proposed design for our own fees module, written against §7 and §8 below.

---

## 1. The shape of the thing

Five layers, each one a table, each one pointing at the one above it:

```
Fees Group            "CLASS (I-V) FEE", "ADMISSION FEE", "Outstanding Fees (2023-2024)"
  └─ Fees Type        "1st Quarter (Apr-Jun)" … "4th Quarter (Jan-Mar)", "Admission Fee"
       └─ Fees Master  a type + a due date + an amount      → the price list
            └─ Fees Assign   a master row attached to one student
                 └─ Fees Payment   money received against one assign row
```

The important thing to notice: **a "group" is a class band, not a fee head.**
Sophia's live groups are `ADMISSION FEE`, `KG (NUR-HKG) FEE`,
`CLASS (I-V) FEE`, `CLASS (VI-VIII) FEE`, `CLASS (IX-X) FEE`,
`CLASS (XI-XII) FEE`, plus two legacy `Outstanding Fees (YYYY-YYYY)` groups. The
types under them are the four quarters. So the model has no place for
"tuition vs transport vs exam" — a school that wants those has to create more
groups, and a student then carries several groups.

Real numbers observed on live: KG quarter ₹10,769 · Class I-V quarter ₹11,374 ·
Admission ₹20,000. Due dates 20/04, 20/07, 20/10, 20/01.

---

## 2. Setup screens

### 2.1 Fees Group — `/fees-group`

| Field | Type | Notes |
|---|---|---|
| Name | text | required |
| Description | textarea | |

Store `POST /fees-group-store`, delete `POST /fees-group-delete`. List columns:
Name · Description · Action. Edit is in-place (the same form, with a hidden `id`).

### 2.2 Fees Type — `/fees-type`

| Field | Type | Notes |
|---|---|---|
| Name | text | required |
| Fees Group | select | required, FK to group |
| Description | textarea | |

Store `POST /fees-type-store`. List: Name · Fees Group · Description · Action.

### 2.3 Fees Master — `/fees-master`

This is the price list. One row = one fees type, priced and dated.

| Field | Type | Notes |
|---|---|---|
| Fees Type | select | rendered as `Type [Group]`, so the group comes along |
| Due Date | date | |
| Amount | text | required |

Store `POST /fees-master` (self-post), delete `POST /fees-master-single-delete`
and `POST /fees-master-group-delete`. The list is grouped by fees group, each
type showing `Due Date: dd/mm/yyyy` and `₹ amount`, with **Select / Assign-View /
Delete** per group.

### 2.4 Fees Discount — `/fees-discount`

| Field | Type | Notes |
|---|---|---|
| Name | text | required |
| Discount Code | text | required |
| Type | radio | `Once` or `Year` |
| Amount | text | required — a flat rupee amount, **not** a percentage |
| Description | textarea | |

Store `POST /fees-discount-store`. Assignment to students goes through
`fees-discount-assign-store`, and the payable figure is computed by a GET to
`fees-discount-amount-search`, which returns the discount amount; the JS then
sets `payable = fees − discount` (and, oddly, `discount − fees` when the discount
is the larger of the two — see §7.4).

Sophia's live discount list is **empty**. The school is doing its concessions
through the *Less* column on the collect screen instead (§4.2).

### 2.5 Payment Method Settings — `/payment-method-settings`

Gateway toggles (`gateways[1..8]`): Cash · Cheque · Bank · PayPal · Stripe ·
Paystack · Online. Per-gateway credential fields (`gateway_username`,
`gateway_password`, `gateway_signature`, `gateway_client_id`, `gateway_mode`,
`gateway_secret_key`, `gateway_publisher_key`, `account_status`), a
`cheque_details` textarea, and a bank-account table (Value · Bank Name · Account
Name · Account Number · Account Type). Saved via `POST /update-payment-gateway`
and `POST /is-active-payment`.

The bank accounts defined here are what the collect screen's *Bank Name*
dropdown offers.

---

## 3. Assigning fees to students — `/fees-assign/{fees_group_id}`

Reached from **Assign/View** on a fees-master group.

Filter form → `POST /fees-assign-search`: `fees_group_id` (hidden), `class`,
`section`, `category`, `group` (house — Sophia has RED/GREEN/BLUE/YELLOW HOUSE).

The result is two tables side by side:

* the group's fee types with their amounts (read-only, so you can see what you
  are about to attach);
* the students — `All` checkbox · Student Name · Admission Id · Class ·
  Father's Name · Category · Gender, each row a `student_checked[]` checkbox
  with a hidden `id[]`.

Submit → `POST /fees-assign-store`. There is no per-student amount here; every
ticked student gets the master amount. Overriding comes later, one student at a
time, on the collect screen.

**Re-read on live, 2026-11-01 (read only: login, GETs and the page's own
search; nothing saved).** Group 44 is `CLASS (I-V) FEE`, four quarters of
₹11,374 each.

* The list is **every student of the class** (section, category and house narrow
  it), and **the tick shows who has the group now**:
  * Class I under group 44 listed 123 students, all 123 ticked;
  * Class II listed 122, all ticked;
  * Nursery under the KG group listed 76, all ticked;
  * Class I under `ADMISSION FEE` listed 123, but only 3 were ticked, the new
    admissions.
* The header **All** box ticks and unticks the whole list.
* The real save is the button `#btn-assign-fees-group` (public/backEnd/js/custom.js).
  It sends an AJAX `GET /btn-assign-fees-group` with:
  * `checked_ids[]`, the ticked students;
  * `students[]`, every student on the list;
  * `fees_group_id`.

  So the save makes the list match the ticks: a ticked student without the
  group gets it, and an unticked student who had it loses it. One button does
  both assign and unassign. A hidden `assigned_status = 1` lets it save with
  nothing ticked, so a whole class can be unassigned. Toast: "Operation
  successful".
* The fee types and amounts of the group sit above the list as a read-only
  table, so the clerk sees what is being assigned.
* Not checked (it would need a write): what happens to an unticked student who
  has already paid.

---

## 4. Collect Fees — the heart of the module

### 4.1 Picking a student — `/collect-fees`

A single `student_id` dropdown rendered with every student in it, labelled
`Name | Admission ID: nnnn | Father Name: … | Mob. No.: …`. Posts to
`POST /fees-collect-student-wise`.

This is a full render of the student list in one `<select>` — on Sophia the
collect-fees page is ~1 MB of HTML. Worth not repeating.

### 4.2 The student screen

Left panel: Name · Father's Name · Mobile · Category · Class Section ·
Admission Id · Admission Date · Roll No.

Main table, two column groups:

| Fees Details | | | | | Payment Details | | | | | | |
|---|---|---|---|---|---|---|---|---|---|---|---|
| # | Fees | Due Date | Status | Amount (₹) | Payment ID | Mode | Date | Less (₹) | Fine (₹) | Paid (₹) | Balance |

One row per **fees assign** record. `#` is a checkbox `fees_group[]` carrying
the `fees_assign_id`. Status is a `Paid` / `Unpaid` pill. Payment ID prints as a
pair — `153/34865` — i.e. a receipt number and a payment row id.

Everything is disabled until the row's checkbox is ticked. Ticking enables:

| Input | Name | What it is |
|---|---|---|
| Amount | `assigned_fees[id]` | the per-student override of the master amount |
| Less | `fees_less[id]` | concession / waiver on this instalment |
| Fine | `fine[id]` | late fee, typed by hand |
| Paid | `paid_amount[id]` | what is being received now |
| (hidden) | `balance_amount[id]` | computed, posted along |
| (hidden) | `fees_due_date[id]` | the row's due date |

**The arithmetic** (client-side, in the page's inline script):

```
balance = (assigned_fees + fine) − fees_less − paid_amount
```

If `balance < 0` the page raises `Fees Less amount not allowed more then assign
amount` and refuses. The same message is used for the fine and paid fields too,
which is misleading (§7.1).

Two of these inputs save on their own, without submitting the payment:

* **Amount** → `POST /update-assigned-fees` `{student_id, assign_fees_id, updated_fees_amount}`
* **Fine** → `POST /update-assigned-fine` `{student_id, assign_fees_id, updated_fine_amount, actual_fine_amount, carry_forward}`

So the price a student owes can be edited silently from the collection screen.

Payment footer → `POST /fees-payment-store`:

| Field | Values |
|---|---|
| Pay Date | `payment_date` |
| Pay Mode | `payment_mode` — `CASH`, `BANK`, `ONLINE` |
| Bank Name | `bank_name` — FK to the bank accounts in §2.5, enabled only for BANK |
| Remark | `remark` |

The script also enables `cheque_no`, `cheque_date`, `branch_name` and
`upload_copy` for a mode called `DD` — but `DD` is not in the dropdown. Dead
code from an older build.

### 4.3 Row-level actions

**Fees Carry Forward** (per row) — a confirm modal, then
`POST /fees-carry-forward-to-next-year {fees_assign_id}`. Moves that unpaid
instalment into the next academic year.

**Student take TC** (per unpaid row) — checkbox → confirm modal →
`POST /clear-fees-student-take-tc {student_id, fees_assign_id}`. The modal's own
words: *"This action cannot be reverted. Once confirmed, all unpaid fees for
this student will be permanently cleared as TC taken."* One click, no approval
step, no reversal.

**Delete a payment** — `POST /fees-payment-delete`
`{student_id, fees_assign_id, fees_payment_id, payment_amount, delete_reason}`.
The reason is mandatory and enforced in the JS. Good behaviour; keep it.

**Remove an assignment** — `POST /remove-assign-fees {assign_fees_id}`.

### 4.4 Log tab

Below the collections table, a second tab:

`# · Fees Type · Due Date · Ass. Amount · Fine Amount · Fine Waive-off Amount ·
Less Amount · Paid Amount · Remark · Action By`

with `Created at: YYYY-MM-DD HH:MM:SS` under the actor's name. This is the only
audit trail in the module — and it is an audit of *payments*, not of the silent
`update-assigned-fees` / `update-assigned-fine` edits.

### 4.5 Invoice / receipt print

`GET /fees-payment-invoice-print/{assignIds joined by "-"}/{student_id}` —
e.g. `/fees-payment-invoice-print/98540-98541/268`. The ids come from whichever
row checkboxes are ticked. On demo this route 500s (older build); on live it is
the receipt the counter hands over.

Note the shape: student id and fee-row ids straight in the URL with no token.
Whether the controller checks that those assign rows belong to that student —
and to the logged-in user's school — was not verified.

---

## 5. Operational screens

### 5.1 Search Fees Due — `/search-fees-due` → `POST /fees-due-search`

Filters: `fees_group` (value is `groupId-typeId`, e.g. `44-152`), `class`,
`section`, `fees_group_type[]`.

Columns: Admission Id · Roll No · Class-Section · Name · Due Date · Amount (₹) ·
Deposit (₹) · Discount (₹) · Fine (₹) · Balance (₹) · Action.

Also carries `POST /send-dues-fees-email` — a bulk dues reminder.

### 5.2 Search Fees Defaulter — `/fees-defaulter-search`

Renders straight on GET, no filter. Columns: Admission Id · Roll No ·
Class-Section · Name · **Details** · Total Amount (₹). *Details* is a stack of
`due-date: amount` lines, so one row shows every missed instalment and their
sum. On live this is a long list — e.g. a Class V student at ₹22,748 across two
quarters.

### 5.3 Bank Payment — `/bank-payment-slip`

The approval queue for slips uploaded against bank transfers.

Filters: `class`, `section`, `payment_date`, `approve_status`.
Columns: Student Name · Fees Type · Date · Amount · Note · Slip · Status ·
Actions. Actions post to `POST /approve-fees-payment` and
`POST /reject-fees-payment` (the latter takes `payment_reject_reason`).

### 5.4 Fees Carry Forward — `/fees-forward` → `POST /fees-forward-search`

Filters: `class`, `section` (both required). The result is the class list with
two free-text inputs per student:

* `balance[student_id]` — the previous session's balance, **typed by hand**
* `notes[student_id]` — a short note

Submit → `POST /fees-forward-store`. Columns: Student Name · Admission No ·
Roll No · Father's Name · Balance (₹) · Short Note.

This is separate from the per-row `fees-carry-forward-to-next-year` in §4.3.
One carries a single instalment forward as a fee row; this one records a lump
opening balance. Sophia's legacy `Outstanding Fees (2022-2023)` /
`(2023-2024)` groups are what that lump becomes.

---

## 6. Reports

| Report | Route | Filters | Columns |
|---|---|---|---|
| Collection Report | `/transaction-report` → `transaction-report-search` | date_from, date_to, class, section | Payment Id · Date · Admission Id · Name · Class · Fees Type · Mode · Amount · Waive-Off · Fine · Total |
| Collection Report, date-range basis | `/transaction-report-date-wise` → `…-search` | from_date, to_date, fees_carry_forward (All/NO/YES), admission_id | *not seen — 500s on demo* |
| Collection Summary | `/fees-collection-summary-report` → `…-search` | academic_year, class[], section, student_type | Academic Year · Admission Id · Name · Class-Section · Admission Fees · Qtr1 Fees · W/Off · Fine · Qtr2 · W/Off · Fine · Qtr3 · W/Off · Fine · Qtr4 · W/Off · Fine · Payable Total · Total Paid · Balance |
| Fees Statement | `/fees-statement` → `fees-statement-search` | class, section, student | Fees Group · Due Date · Status · Amount · Payment ID · Mode · Date · Discount · Fine · Paid · Balance |
| Balance Fees Report | `/balance-fees-report` → `balance-fees-search` | class, section | Name · Admission No · Roll No · Father's Name · Amount · Discount · Fine · Paid Fees · Balance |
| Fees Carry Forward Report | `/fees-carry-forward-report` → `…-search` | from_date, to_date (both on *fees due date*) | *not seen* |
| Advance Fees Report | `/advance-fees-report` | — | renders an **empty page** on live |
| Transaction (Accounts) | `/transaction` → `transaction-search` | date_range, type (Income/Expense), payment_method (All/Cash/Cheque/Bank/PayPal/Stripe/Paystack/RazorPay/Online) | ledger rows |

The **Collection Summary** is the one to look at hardest: its columns hard-code
four quarters plus an admission fee. It is not a report over the fee structure,
it is a report over *this school's* fee structure. Any school on a monthly or
two-term cycle gets a wrong-shaped sheet.

### The student's own ledger

`GET /student-view/{id}`, **Fees** tab — the same ledger without the payment
controls: Fees Group · Fees Code · Due Date · Status · Amount · Payment ID ·
Mode · Date · Discount · Fine · Paid · Balance, closed by a **Grand Total**
row. Note this tab calls the column *Discount* where the collect screen calls it
*Less* — same number, two names.

---

## 7. What is worth not repeating

### 7.1 The balance guard is broken

In the collect screen's script, the over-payment guard reads:

```js
if (balance_amount < 0) {
    toastr.error('Fees Less amount not allowed more then assign amount', …);
    return false;
    $('#fees_less_' + id).val(0);                 // unreachable
    $('#balance_amount_' + id).val(fees_amount);  // unreachable
}
```

The reset lines sit *after* the `return`, so they never run: the field keeps the
bad value, only the toast appears, and the same wording fires whether the
offending field was Less, Fine or Paid. And it is client-side only — nothing
observed stops the same payload being posted directly.

### 7.2 One name, three meanings

*Less*, *Discount* and *Waive-off* are the same column wearing different labels
on different screens (collect screen → Less; student ledger and due search →
Discount; collection report and the log → Waive-Off). Meanwhile the actual
**Fees Discount** master (§2.4) is unused at Sophia. Pick one word and one
mechanism.

### 7.3 Amounts are editable without a trail

`update-assigned-fees` and `update-assigned-fine` change what a student owes via
a bare AJAX post from the collection counter, and the Log tab only records
payments. A concession, a fine waiver and a typo all look the same afterwards.

### 7.4 The discount maths is suspect

`fees-discount-amount-search` feeds this:

```js
if (discount > fees) { payable = discount − fees } else { payable = fees − discount }
```

A discount larger than the fee produces a positive payable instead of zero.

### 7.5 Fines are manual

There is no late-fee rule anywhere — no per-day rate, no grace period. Somebody
types the fine into each row. The due date is stored per fees-master row, so the
data to automate it is there; the automation is not.

### 7.6 Irreversible one-click destruction

*Student take TC* clears every unpaid row for a student, by design, with a
confirm dialog as the only gate. No role check observed, no undo, and no record
of who did it beyond whatever the controller writes.

### 7.7 Carry-forward is typed, not derived

A human reads last year's balance and types it into `balance[student_id]`. Two
different mechanisms (lump opening balance vs per-instalment forward) coexist
and do not reconcile with each other.

### 7.8 Structural

* No fee **heads** (tuition / transport / exam / hostel) — the group is a class
  band, so a school with heads must multiply groups.
* No instalment **plan** as an object: due dates live on the price list, so
  changing a plan means editing every master row.
* Dropdown values like `44-152` (group-type pairs) are string-concatenated into
  option values and split on the server.
* Payment mode is a free string on the payment row (`CASH`/`BANK`/`ONLINE`)
  while the settings screen manages a different, larger set of gateways.
* The collect-fees student picker renders the entire student body into one
  `<select>` (~1 MB of HTML on a single-school instance).

---

## 8. If we rebuild this here

Keep, with our conventions:

1. **The five-layer spine** — group → type → priced master → per-student assign
   → payment. It is the right decomposition; only the naming is off. Rename to
   *fee head → fee component → fee plan/instalment → student fee → receipt*.
2. **Assign by filter** (class / section / category / house) with a student
   checklist — it matches how a school actually thinks.
3. **Mandatory reason on payment delete.**
4. **A defaulter view that shows the individual missed instalments**, not just a
   total.
5. **The bank-slip approval queue** — a real need for offline transfers.
6. **Per-student ledger reachable from the student profile.**

Change:

1. One vocabulary for concession/waiver, and make the **Fees Discount** master
   actually drive it — a flat rupee amount with a reason code, an approval and
   a validity window. (Percentages were considered and **rejected** by the
   owner on 2026-09-19; `docs/design/fees-module.md` §5.2 records what that
   costs.) Per
   [[dropdowns-from-tables]], the discount kinds, payment modes and fee heads
   are lookup rows, not hard-coded lists.
2. **Server-side money rules.** `balance = (amount + fine) − concession − paid`
   belongs in a service with tests, not in a keyup handler.
3. **Audit every amount change**, not just payments — who, when, old value, new
   value, reason.
4. **Late fee as a rule** on the instalment (grace days + per-day or flat),
   computed, overridable with a reason.
5. **Instalment plans as first-class objects** so a plan can be monthly, termly
   or quarterly and the reports follow the plan instead of hard-coding
   `Qtr1..Qtr4`.
6. **Carry-forward derived from unpaid rows**, with the manual lump reserved for
   the one-time migration of legacy balances.
7. **TC clearance behind a role and reversible** — or at minimum written to an
   approval log.
8. **Receipt numbering** as an explicit, gapless, per-session series — Sophia's
   `153/34865` pair suggests one exists, but it is not visible or configurable.
9. **No full-student-list selects.** A search endpoint and a typeahead.
10. **Authorisation on the print route** — a receipt URL is `.../ids/student_id`
    with nothing else to it.

---

## Appendix — route map

| Screen | GET | POST |
|---|---|---|
| Fees Group | `/fees-group` | `/fees-group-store`, `/fees-group-delete` |
| Fees Type | `/fees-type` | `/fees-type-store` |
| Fees Master | `/fees-master` | `/fees-master`, `/fees-master-single-delete`, `/fees-master-group-delete` |
| Fees Discount | `/fees-discount` | `/fees-discount-store`, `/fees-discount-assign-store` |
| Discount amount lookup | `/fees-discount-amount-search` | — |
| Fees Assign | `/fees-assign/{group}` | `/fees-assign-search`, `/fees-assign-store`, `/remove-assign-fees` |
| Collect Fees | `/collect-fees` | `/fees-collect-student-wise`, `/fees-payment-store`, `/fees-payment-delete` |
| Inline amount / fine edit | — | `/update-assigned-fees`, `/update-assigned-fine` |
| Carry one instalment forward | — | `/fees-carry-forward-to-next-year` |
| Clear on TC | — | `/clear-fees-student-take-tc` |
| Receipt print | `/fees-payment-invoice-print/{ids}/{student}` | — |
| Search Fees Due | `/search-fees-due` | `/fees-due-search`, `/send-dues-fees-email` |
| Search Fees Defaulter | `/fees-defaulter-search` | — |
| Bank Payment | `/bank-payment-slip` | `/bank-payment-slip`, `/approve-fees-payment`, `/reject-fees-payment` |
| Fees Carry Forward | `/fees-forward` | `/fees-forward-search`, `/fees-forward-store` |
| Carry Forward Report | `/fees-carry-forward-report` | `/fees-carry-forward-report-search` |
| Collection Report | `/transaction-report` | `/transaction-report-search` |
| Collection Report (date range) | `/transaction-report-date-wise` | `/transaction-report-date-wise-search` |
| Collection Summary | `/fees-collection-summary-report` | `/fees-collection-summary-report-search` |
| Fees Statement | `/fees-statement` | `/fees-statement-search` |
| Balance Fees Report | `/balance-fees-report` | `/balance-fees-search` |
| Advance Fees Report | `/advance-fees-report` | — |
| Transaction ledger | `/transaction` | `/transaction-search` |
| Payment Method Settings | `/payment-method-settings` | `/update-payment-gateway`, `/is-active-payment` |
| Sections for a class | `/ajaxStudentPromoteSection?id={class}` | — |
