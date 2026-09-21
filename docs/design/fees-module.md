# Fees module — proposed design

**Status:** proposal. Nothing here is built. It is the input to **M08-01**
(fee rules + accountant's written sign-off) and **M00-10** (financial schema),
and it stays a proposal until the accountant signs §7.

**Why it exists.** [docs/reference/sophia-fees-module.md](../reference/sophia-fees-module.md)
records how the old Schoolopedia ERP does fees. This file is the answer to it:
the same ground, rearranged so that setting a school up takes an afternoon
instead of a week, and so that no rupee moves without a rule and a trail behind it.

**Two promises this design is built around:**

1. **Setup is a wizard, not an archaeology dig.** A school that charges one
   tuition fee in four quarters should be collecting money within ten minutes of
   first login, without learning what a "fees master" is.
2. **Nobody types a number that the system could have worked out.** Amounts,
   concessions, fines and balances are computed and posted; humans approve,
   override with a reason, and collect.

---

## 1. What the old model got wrong, in one table

| Old | Consequence | Here |
|---|---|---|
| "Fees Group" is a class band (`CLASS (I-V) FEE`) | No tuition / transport / exam separation | **Fee head** = what you charge for. **Structure scope** = who it applies to |
| Amount lives on the price list and is edited in place | Last year's receipt changes when you edit this year's price | **Structure versions**, effective-dated (ADR-011) |
| Amount and fine editable inline from the collection counter, untracked | A concession, a waiver and a typo are indistinguishable afterwards | No editable amounts on the collect screen. **Adjustment** and **waiver** are separate, ability-gated, reasoned ledger entries |
| Balance computed in a `keyup` handler | Client-side only; the guard is dead code | `FeeCalculationService`, server-side, unit-tested (M08-06) |
| *Less* / *Discount* / *Waive-off* — one column, three names | Nobody knows which report means what | One vocabulary: **concession** (given up front), **waiver** (given up after it fell due), **adjustment** (a correction) |
| Fines typed by hand | Inconsistent, unauditable, forgotten | **Fine rules** — grace days + flat or per-day, computed |
| Carry-forward is a typed number | Two mechanisms that never reconcile | Carry-forward **derived** from unpaid demands at rollover |
| "Student take TC" clears all dues in one irreversible click | No role gate, no undo, no record | `fees.writeoff` ability, posts reversible `waiver` entries with a reason |
| Summary report hard-codes Qtr1–Qtr4 | Wrong-shaped sheet for a monthly school | Reports read the **plan**, so they take whatever shape the plan has |
| Whole student body rendered into one `<select>` | ~1 MB page | Search endpoint + typeahead |
| Receipt URL is `/…/{ids}/{student_id}`, no token | Anyone who can guess an id | Policy on the receipt, signed URL for parent downloads |

---

## 2. The model

Three things, kept apart on purpose:

* **What you charge for** → fee heads
* **When it falls due** → a fee plan and its instalments
* **How much, for whom** → a fee structure version with lines and scopes

```
FeeHead            Tuition · Admission · Transport · Exam · Hostel
    │
FeePlan            Quarterly (4) · Monthly (12) · Termly (2) · One-time
    └─ FeePlanInstalment   seq, name, due_date, grace_days      (per session)
    │
FeeStructure ── FeeStructureVersion  (effective_from / to, ADR-011)
                     ├─ FeeStructureLine   head × instalment × amount
                     └─ FeeStructureScope  class / category  (most specific wins)
                             │
                             ▼
                    FeeAssignment   student × session × structure version
                             │
                             ▼
                    FeeDemand       student × head × instalment × due_date
                             │      the thing that is *owed* — the anchor for
                             │      allocation, aging and reporting
                             ▼
                    FeeLedgerEntry  append-only (ADR-009)
                    charge · concession · fine · payment · waiver
                    adjustment · refund · carry_forward · reversal

Balance = SUM(fee_ledger_entries.amount)   ← derived, cached (M08-05)
```

**Sign convention, once, everywhere:** *positive means the student owes more.*
`charge`, `fine`, `refund`, `carry_forward` are positive. `payment`,
`concession`, `waiver` are negative. `adjustment` is either. A `reversal` is the
exact negation of the entry it points at. A balance is a `SUM`, never a
subtraction chain — that is what makes every report agree with every other one.

**Why `FeeDemand` exists** even though the ledger is the source of truth: you
need a stable object to allocate a part-payment against, to age ("45 days
overdue"), and to carry forward. It holds no money of its own — its balance is
the sum of the ledger entries that point at it.

---

## 3. Setting a school up

### 3.1 The ten-minute path

A single wizard at **Settings → Fees → Set up fees**, five steps, each one
resumable:

| Step | Screen | What the school does |
|---|---|---|
| 1 | **What do you charge for?** | Tick from a seeded list — Tuition, Admission, Exam, Transport, Hostel, Late fee — or add your own. Most schools tick two and move on |
| 2 | **How is the year split?** | Pick a cycle (One-time / Annual / Termly / **Quarterly** / Monthly / Custom) and the first due date. The instalments and their due dates are **generated**; edit any date inline |
| 3 | **Who pays what?** | Group the classes that pay the same — "Junior school: I to V". One group becomes one structure. An optional category on the row is the exception: *Class V + EWS* beats *Class V* |
| 4 | **How much?** | One grid. Rows = the groups, columns = heads, cell = the **annual** amount. The plan splits it across instalments; `Same for all` fills a column |
| 5 | **Review & publish** | "412 students · ₹4,71,20,000 for the year · first instalment ₹1,17,80,000 due 20 Apr", broken down per group. **Publish** writes the price list |

Nothing is charged until Publish. Before Publish the version is a `draft` and
can be thrown away.

**Built 2026-09-19 (M08-22)**, with two changes to the sketch above. Steps 3
and 4 swapped: a school names its price bands *before* it types amounts into a
grid whose rows are those bands. And a head carries `charge_once` — an
admission fee is a one-time head every year, so the wizard asks once in step 1
rather than per cell in step 4; a structure line can still override it. The
whole of Publish is one transaction, and the wizard stores nothing of its own
in between: reopening it brings back the plan and its dates, never a
half-finished set of amounts.

**Reworked the same day for private and convent schools.** Three of the
five steps asked the school to do work the software could do, and one of them
could lose a class:

| Step | Before | Now |
|---|---|---|
| 1 | Every head charged to every student | Each head says **who pays it** — every student, new admissions only, or continuing students only (a lookup the school can rename, ADR-017). An admission fee is new-admissions-only unless told otherwise, so a child here since Nursery is not charged it again in Class V |
| 2 | Fill the form, press *Lay the dates out*, press it again after changing the cycle | **The dates lay themselves out** as the cycle and first due date are chosen. A month can be **taken out** (no fee in June) or added; the plan becomes *custom* on its own. The first due date defaults to the 10th, not the day the session opens. A plan students are already billed on shows its dates movable and its instalments fixed |
| 3 | Add an empty group, name it, tick its classes from a list; repeat; a warning if a class was missed | **Every class starts in one group.** Press ✂ between two classes to split where the fee changes; *Join the group above* undoes it. Fee bands are runs of classes, so no class can be forgotten. Groups name themselves by their range until the school types a name. **Exceptions** — EWS/RTE, or a **stream** in XI–XII — sit apart and take the place of the class's group for those students only |
| 4 | A year's fee per cell | A year's fee **or one instalment's** — "₹2,500 a month". A monthly school is offered per-month without asking; switching converts what is typed. Publish always stores the year |
| 5 | Every student on the roll × every head | Students are placed the way billing places them (an EWS child counted once, under the exception), and a new-admissions head is counted only against the children who are new |

Re-publishing a live setup keeps each group's **structure** — a rename or a
split adds a version to the same price list rather than a rival beside it — and
**retires** a live structure the school folded into another, so no class ever
has two prices. Retired, never deleted: what was billed on it stays billed.

Starter shapes ("3 bands", "5 bands") were considered and left out. Classes
here have no stage or level, so the software would have to guess the bands from
class *codes* — and a convent school's "PG, KG-1, KG-2, Std 1" would defeat any
guess. Starting from one group and splitting is two clicks slower for a
standard school and never wrong for an unusual one.

**The screen explains itself (2026-09-20).** Every step carries a short
walk-through: a balloon on the thing it is talking about, four to a step, the
last one saying what the next step is for. It appears on its own the first time
a browser opens a step and not again; **Show me how** in the header replays it.
The balloons are the only place this design's reasoning is said to the person
using it — that nothing is charged until Publish, that an admission fee falls
on new admissions, that an exception takes the place of a class's group for
those students only.

### 3.1a Re-opening it

The wizard is not a one-shot. A school that opens it again sees **what it is
charging today** — the plan, the dates, the price groups and the amounts, read
back from the version in force. What it does *not* restore is an unfinished
draft: nothing typed is stored until Publish, so a half-filled setup cannot
charge anybody.

Two consequences worth stating, because both are invisible until they bite:

- **The effective date is the first day no live version already holds.** A
  structure takes one version per date, so re-publishing on the date the live
  one already has is refused — and the school never chose that date, so the
  refusal would be unreadable. It offers today, or the day after the latest
  live version, whichever is free.
- **Publishing adds a version; it never edits one.** The price list a parent
  holds a receipt against is left exactly as it is (ADR-011).

### 3.2 Starting from last year

**Settings → Fees → Copy from 2026-2027**, one dialog: pick the source session,
apply a blanket hike (`+8%`, or per-head), review the diff (old → new per class
per head), publish. This is the path every school takes from year two onward,
and it must be one screen.

### 3.3 Templates

Seeded structures a school can start from instead of a blank grid — *CBSE
quarterly*, *monthly with admission fee*, *two-term*. A template is just a
draft structure version; the school edits the numbers and publishes.

### 3.4 Assignment is automatic

A student does not get "assigned fees" by a human walking a checklist. On
`StudentAdmitted` and `StudentPromoted` (ADR-008 events), the module finds the
matching structure version by scope — **most specific scope wins**: class +
category beats class, which beats the catch-all — creates the `FeeAssignment`,
and raises the demands.

The manual screen still exists for exceptions (a mid-year admission on a
pro-rata structure, a student on a bespoke plan), and it is an **override with a
reason**, recorded as such.

**Mid-year admission — decided 2026-09-19.** Billing starts where the student
does. A student admitted on 3 October is assigned the price list from that day
and charged **the instalment they join in, and every one after it** — Quarters 3
and 4, plus the admission fee. Instalments whose due date has already passed are
never raised against them. The old system charged the full year regardless, and
then relied on somebody remembering to knock the difference off.

> **The one sub-point still to confirm:** the instalment they join *in* is
> charged **in full**, not pro-rated by the days left in it. A student joining on
> 3 October and one joining on 19 October both pay the whole of Quarter 3.

**Built 2026-09-19.** The owner's rule had been recorded as a constant
(`FeeRules::BILL_FROM_JOINING_INSTALMENT`) that no code read — a student
admitted in October was billed the whole year. `raiseDemands` now applies it:

- An instalment covers from the first of its due month until the next one
  begins; the first covers from the day the session opens. A child admitted on
  25 October joins in the October quarter.
- Instalments before that are never raised. The joining one falls due **no
  earlier than the day they joined** — nobody is late before they arrived.
- A **once-a-year** charge (a line pinned to one instalment — the admission
  fee) moves to the joining instalment rather than vanishing with the
  instalments skipped.
- A head for **new admissions only** is not charged to a continuing child;
  one for **continuing students only** is not charged to a new one. *New*
  means admitted within `FeeRules::NEW_ADMISSION_WINDOW_MONTHS` (four) before
  the session opens, or during it, and never enrolled in an earlier session —
  admissions for April are taken from December. Question 14 of the sign-off
  sheet.

### 3.4a Streams

A price list can be scoped to a **stream** as well as a class and a category:
*Class XI, Science* pays a lab fee *Class XI, Commerce* does not. The stream is
read from the student's enrolment, so a school that runs one Class XI with
streams does not have to invent a class per stream. Matching is still most
specific wins, now weighted **class 4, stream 2, category 1**: a class-and-
stream row beats a class-and-category row, which beats the class alone. Two
price lists at the same weight are refused, never guessed.

### 3.5 Add-ons: the fee that is given, not matched

Most of what a school charges falls out of which classroom a child sits in.
The bus does not. A structure marked **`is_addon`** carries prices and **no
scope at all**, so scope matching can never reach it — it applies to a student
only because somebody put them on it, and a child cannot pick up a bus fee by
being moved to the wrong section.

It is the one case where a price list with nobody scoped to it is correct
rather than a mistake, so `publish()` skips the scope requirement for add-ons
and enforces it for everything else. A student on the bus therefore carries two
assignments: their class price list, and the bus.

The seeder gives it to whoever the admission form marked `needs_transport`,
which is the general rule of this module — **what the student record already
says is what the fee setup acts on**, rather than a second list of the same
facts kept somewhere else.

### 3.6 Knowing the setup is finished

A price list looks finished when every class has a structure. It is finished
when **every child on the roll resolves to one**, and the gap between those two
is where a term's fees go missing quietly — every screen looks healthy while
twenty children are billed nothing.

`fees:check` is read-only and reports that gap:

| It asks | Because |
|---|---|
| Classes on the roll with no price list | Nobody in them will be billed at all |
| Class, stream and category combinations matching nothing | Usually an exception added with no catch-all behind it |
| Students two price lists both claim | The software refuses to guess; somebody must narrow a scope |
| Students who resolve but have no assignment | They would be billed — nobody has put them on it |
| Heads priced nowhere | Either price it or retire it |
| Plans whose instalment dates are not laid out | Billing refuses without a due date, at the worst moment |
| `needs_transport` / `is_rte` / `concession_type` not acted on | Somebody filled that in at admission expecting it to mean something |

`fees:assign` fixes the fourth of those for everybody at once, and is
idempotent, so it is safe as a nightly pass and safe to re-run after a late
correction. It runs at 01:00; `fees:accrue` follows at 01:10.

Both ask **as at today**, never the session start. A price list corrected in
June is effective from June (ADR-011), so asking about April reports a class
that has been priced for months as unpriced, and sends somebody hunting a bug
that is not there.

---

---

## 4. Day-to-day screens

### 4.1 Collect fees

Search a student (typeahead on name / admission no / mobile — **no full-list
select**), then:

```
┌ Yashvi Lalwani · V-A · Adm 8671 · Father: Love Lalwani · 99288 85131 ──────┐
│ Outstanding ₹22,748 · oldest due 20 Jul 2026 (61 days)                     │
├────────────────────────────────────────────────────────────────────────────┤
│ ☑ Q3 Tuition      due 20 Oct 26   11,374   −0 conc   +0 fine  = 11,374     │
│ ☑ Q4 Tuition      due 20 Jan 27   11,374   −0 conc   +0 fine  = 11,374     │
├────────────────────────────────────────────────────────────────────────────┤
│ Paying  [ 22,748 ]   ● Full   ○ Part   → allocates oldest first            │
│ Mode [Cash ▾]  Ref [____]  Remark [____]           [ Collect & print ]     │
└────────────────────────────────────────────────────────────────────────────┘
```

Rules that make this screen safe:

* Every figure in the row is **computed and read-only**. Concession comes from
  the grant, fine from the rule.
* A part payment is entered **once**, as one number, and allocated by the
  service — the cashier does not distribute it across rows by hand.
* Server re-computes the whole quote on submit and refuses if it differs from
  what the screen showed (stale-price guard). This is M08-08's "each step
  server-validated".
* Receipt number comes from `DocumentNumberService` **inside** the same
  transaction as the ledger insert (ADR-010, M08-09).
* Need to give relief? `Waive fine` and `Adjust` are buttons that open their own
  reasoned, ability-gated flows. They are not cells in this table.

### 4.2 Dues and defaulters

One screen, two tabs.

* **Dues** — filter by class / section / instalment / head, columns: student,
  class, due date, gross, concession, fine, paid, balance. Bulk actions: send
  reminder (staged, idempotent, consent-checked — M08-14), export.
* **Defaulters** — the same data bucketed by age: `0–30 · 31–60 · 61–90 · 90+`,
  which is what a principal actually asks for and what the old system could not
  produce (M08-12, `rpt_defaulter_aging`).

Both are one row per **student**, expandable to the individual demands — the old
system's defaulter screen got this right and it is worth keeping.

### 4.3 Bank slip approvals

Offline transfers arrive as a `fee_payment_request` with an uploaded slip.
Queue screen: pending / approved / rejected, with the slip viewable inline.
Approving posts the payment and issues the receipt; rejecting records a reason
and notifies the parent. Unchanged in spirit from the old system, which had this
right.

### 4.4 Receipt

Server-rendered PDF (ADR-005), numbered, **byte-identical on reprint**
(M08-10 / M08-18). Cancellation is a reversal entry plus a replacement receipt
(M08-11) — never a delete.

### 4.5 Student and parent views

The student profile's **Fees** tab and the parent portal show the same ledger,
read-only: demands with status, receipts with download links, and one honest
balance. Parent download links are signed and expire.

---

## 5. The rules, made explicit

These are the numbers the old system left to whoever was at the counter. Each
one below is a **default proposal**; §7 is where the accountant confirms or
changes it, and each becomes a unit-tested branch of `FeeCalculationService`.

### 5.1 Allocation of a part payment

Oldest **due date** first. Within one demand: **fine first, then principal.**
A payment larger than the total outstanding creates an `advance` — held as a
negative balance and auto-applied to the next demand raised.

### 5.2 Concessions

A concession is a rule, not a number typed on a receipt:

| Field | |
|---|---|
| Amount | **a flat rupee figure. Never a percentage** — owner's decision, 2026-09-19 |
| Applies to | all heads, or named heads |
| Cap | optional maximum rupees per instalment / per year |
| Reason | lookup (`concession_reason`) — sibling, staff ward, EWS, merit, principal's discretion |
| Approval | `fees.concession.approve` if the rule says so |
| Validity | from / to date, so a one-term concession expires by itself |

**Stacking:** two concessions on the same head **add up, and together can never
exceed the gross** — the bill reaches zero and stops. With no percentages there
is no order to argue about, which is most of why the decision went this way.

> **The cost of flat-only, recorded so nobody re-opens it by accident.** A
> percentage concession follows a fee rise on its own; a flat one does not. A
> ₹10,000 concession against ₹40,000 tuition is a quarter of the bill this year
> and a fifth of it after an 8% rise. **Every fee revision is therefore also a
> concession revision**, by hand. The school accepted that in exchange for a
> figure anybody can check without doing arithmetic. If it starts to bite, the
> place to fix it is a percentage basis on the concession — not a spreadsheet
> beside the system.

Every concession posts a `concession` ledger entry at charge time, pointing at
the grant. Revoking a concession posts a reversal, not a delete.

### 5.3 Fines

A fine rule attaches to a plan (and optionally a head):

| Field | Proposed default |
|---|---|
| Grace days after due date | 7 |
| Mode | flat / per-day / percent-per-month |
| Value | ₹50 per day |
| Cap | 10% of the instalment |
| Accrues on | the unpaid principal only, not on an earlier fine |
| Holidays | accrue anyway |

Computed by a nightly job **and** re-computed at collect time, so the counter
and the report never disagree. A fine is never typed; it can be **waived**, with
a reason, by `fees.fine.waive`.

### 5.4 Rounding

All money `decimal(12,2)`. Anything that comes out with paise — a fine per day,
a percent-per-month fine, an instalment share — rounds **half-up to the rupee**
at the point it is posted, never during intermediate arithmetic. One helper,
used everywhere. Concessions do not round at all: they are typed in rupees
(§5.2).

### 5.5 Carry-forward

At session rollover (M07), every demand with a positive balance is:

1. closed in the old session with a `carry_forward` entry (negative), and
2. re-raised in the new session as a single **Opening balance** demand per
   student (positive), linked back to the demands it came from.

No typing. The old system's manual lump-sum screen survives only as a
**one-time migration tool** for legacy balances (§8).

> **Open question for §7:** does a carried-forward balance keep accruing the
> old fine, start a new fine clock, or stop accruing?

### 5.6 Write-off / TC

`fees.writeoff` posts `waiver` entries against the open demands with a
mandatory reason, and is **reversible** by a reversal. A confirm dialog is not
a control; an ability plus an audit row is.

### 5.7 Refunds, and what a TC does

A refund posts a positive `refund` entry and a payment-out record with its own
document number. Refunds need `fees.refund` and a reason. Never a negative
receipt.

**On a transfer certificate — decided 2026-09-19: there is no refund rule.**
The school decides each case, so the system must not compute an answer and must
not imply one. What it does automatically is only the part that is not a
judgement:

| | |
|---|---|
| Instalments **not yet due** | cancelled, so the student stops being billed and drops off the dues and defaulter lists |
| Instalments **already due**, unpaid | left standing. They are a balance to collect, waive or write off — each its own named action |
| Money **already paid** | untouched. A refund of any part of it is a discretionary act: `fees.refund`, an amount somebody types, a reason, and an approval |

The TC screen therefore shows the position — paid, due, and not-yet-due — and
offers the actions. It never proposes a figure. That is the whole difference
between this and a rule: a rule would be wrong for some student every year, and
nobody would notice until the parent did.

---

## 6. Schema sketch

Following §6.4 of the plan: `snake_case` plural, `decimal(12,2)` money with an
`_amount` suffix, `datetime(3)` UTC timestamps, `school_id` + `academic_session_id`
on every business row, vocabularies as `lookups` via **code** (ADR-017).

| Table | Key columns |
|---|---|
| `fee_heads` | `code`, `name`, `kind_id`→lookup `fee_head_kind`, `applies_to_id`→lookup `fee_applies_to` + `applies_to` (ALL · NEW · CONTINUING, the behaviour billing reads), `is_refundable`, `charge_once`, `sort_order`, `is_active` |
| `fee_plans` | `code`, `name`, `cycle`, `instalment_count`, `is_active` |
| `fee_plan_instalments` | `fee_plan_id`, `academic_session_id`, `seq`, `name`, `due_date`, `grace_days` · `uq (fee_plan_id, academic_session_id, seq)` |
| `fee_structures` | `code`, `name`, `fee_plan_id`, `is_addon`, `is_active` |
| `fee_structure_versions` | `fee_structure_id`, `academic_session_id`, `effective_from`, `published_at`/`published_by`, `locked_at`, `note` · `uq (fee_structure_id, effective_from)` |
| `fee_structure_lines` | `fee_structure_version_id`, `fee_head_id`, `instalment_seq` (null = spread), `amount` |
| `fee_structure_scopes` | `fee_structure_version_id`, `school_class_id` (null = any), `stream_id` (null = any), `category_id` (null = any), `specificity` (class 4 + stream 2 + category 1, for the match) |
| `fee_assignments` | `student_id`, `enrollment_id`, `academic_session_id`, `fee_structure_version_id`, `source` (auto·manual), `note`, `status` · `uq (student_id, academic_session_id, fee_structure_version_id)` |
| `fee_demands` | `student_id`, `fee_assignment_id`, `fee_head_id`, `instalment_seq`, `fee_plan_instalment_id`, `due_date`, `grace_days`, `gross_amount`, `status` (open·cancelled·carried·written_off) · `idx (student_id, due_date)` |
| `fee_ledger_entries` | `student_id`, `fee_demand_id` (null for advances/refunds), `type`, `amount` (signed), `posted_at`, `value_date`, `reference_type`/`reference_id`, `reversal_of_id`, `reason`, `created_by` — **append-only**, `created_at` only |
| `fee_concessions` | `code`, `name`, `amount` (flat rupees — no percentage basis, §5.2), `cap_amount`, `reason_id`→lookup, `requires_approval`, `sort_order` |
| `fee_concession_heads` | `fee_concession_id`, `fee_head_id` |
| `fee_concession_grants` | `student_id`, `academic_session_id`, `fee_concession_id`, `valid_from`, `valid_to`, `status`, `approved_by`, `approved_at`, `reason` |
| `fee_fine_rules` | `code`, `name`, `fee_plan_id`, `fee_head_id` (null = all), `mode`, `value`, `grace_days`, `cap_percent`, `is_active` |
| `fee_receipts` | `receipt_no` (ADR-010), `receipt_date`, `student_id`, `mode_id`→lookup `payment_mode`, `bank_account_id`, `instrument_no`, `instrument_date`, `gateway_txn_id`, `total_amount`, `status` (issued·cancelled), `cancel_reason`, `replaced_by_receipt_id` |
| `fee_receipt_lines` | `fee_receipt_id`, `fee_demand_id`, `principal_amount`, `fine_amount` |
| `fee_payment_requests` | `student_id`, `slip_path`, `claimed_amount`, `claimed_date`, `status` (pending·approved·rejected), `reviewed_by`, `review_reason`, `fee_receipt_id` |
| `rpt_fee_daily_collection` | date × head × mode totals, `refreshed_at` |
| `rpt_fee_defaulter_aging` | student × bucket, `refreshed_at` |

**How a version's life is stored — built 2026-09-19.** The first sketch had
`effective_to` and a `status` column. What was built instead follows
`grade_scale_versions`, which had already answered the same question: a version
carries only `effective_from`, and the one in force on a day is the **latest
that had started by then**. `published_at` null means draft — charges nobody,
can be thrown away. `locked_at` is set the first time a demand is raised on it,
and from then on its lines and scopes are read-only. Three states, no `status`
column to disagree with them, and an end date that cannot drift out of step
with the next version's start.

**"Paid" is not a column — built 2026-09-19.** The sketch had `settled` among
the demand's statuses. What was built keeps `status` for **lifecycle only** —
open, cancelled, carried, written off — the facts the ledger cannot express.
Whether a demand is paid is `balance == 0`, derived from its entries and cached
in M08-05. A stored "paid" flag that can disagree with the ledger is how a fee
module starts lying, and it is the first thing an auditor finds.

**The caller never chooses a sign — built 2026-09-19.** `FeeLedgerService`
exposes `charge()`, `payment()`, `concession()`, `fine()`, `waive()`, each
taking a **magnitude**; the type decides the sign. Passing a negative is
refused rather than interpreted. `adjust()` is the single exception, because a
correction genuinely goes both ways — and it is also the one that always
demands a reason.

**Guards** (M08-04): `updating`/`deleting` model events on `fee_ledger_entries`,
`fee_receipts` and `fee_receipt_lines` throw `LedgerIsAppendOnly` — deliberately
**not** a `DomainRefusal`, because no screen offers to edit a ledger entry, so
reaching it means code went around the service and that belongs in the log with
a stack trace, not in a toast. The production DB user has no `UPDATE`/`DELETE`
grant on these tables either; a guard that lives only in the application is one
`DB::table()` away from being no guard at all.

**Lookup types this module adds** (ADR-017, and per
[[dropdowns-from-tables]] no hard-coded option lists): `fee_head_kind`,
`payment_mode`, `concession_reason`, `adjustment_reason`, `writeoff_reason`,
`refund_reason`.

**State columns kept out of lookups** — `fee_demands.status`,
`fee_receipts.status`, `fee_structure_versions.status`. These are state
machines; code branches on them. CHECK constraints, not settings.

---

## 7. What the accountant has to sign (M08-01)

Nothing here is a detail. Each line is a rupee difference on somebody's bill.
The sheet the accountant actually works from is
[`docs/rules/fees.md`](../rules/fees.md) — same questions, in their language,
with a worked example each.

### Settled by the owner, 2026-09-19

Not open in the meeting. Recorded here so nobody re-argues them by accident.

| | Decision |
|---|---|
| **Concessions are flat rupee amounts** | No percentages anywhere. Two concessions on one head add up and stop at the gross. The cost — a concession no longer follows a fee rise — is spelt out in §5.2 |
| **Mid-year admission bills from the current instalment onward** | Not the full year. The instalment they join in is charged in full; pro-rating *within* an instalment is the one sub-point still to confirm (§3.4) |
| **A TC carries no refund rule** | Not-yet-due instalments are cancelled; everything else is a judgement the school makes case by case, through named actions with a reason (§5.7) |

### Still open

1. **Allocation order** of a part payment — oldest-due-first, fine before
   principal? (§5.1)
2. **Advance money** — hold as a credit and auto-apply, or refuse over-payment?
3. **Ceiling on total concession** — none beyond the fee itself, or a cap per
   student per year? (§5.2)
4. **Concession on a fine** — can a concession reduce a fine, or only principal?
5. **Fine** — grace days, mode, rate, cap, and whether it accrues on holidays (§5.3)
6. **Fine on carried-forward dues** — continue, restart, or stop? (§5.5)
7. **Rounding** — half-up to the rupee at post time? (§5.4)
8. **Pro-rata inside the joining instalment** — a student joining on 3 October
   and one joining on 19 October: both pay the whole of Quarter 3? (§3.4)
9. **Write-off authority** — which role, and does it need a second approval? (§5.6)
10. **Receipt cancellation window** — same day only, or any time with a reason?
11. **Receipt series** — one per session? per mode? Does it reset on 1 April?
    Is a gapless series legally required — a question for the auditor, still open
    by the school's own decision
12. **Transport / hostel** — inside the same structure, or their own
    (M20-03, M21-03 assign into M08 via contract)?
13. **Splitting a yearly amount that will not divide** — ₹10,000 over three
    instalments. Built as: whole paise each, the remainder on the **first**
    instalment (₹3,333.34 · ₹3,333.33 · ₹3,333.33), so the school collects the
    odd paisa earliest and every later instalment is a round, repeatable
    figure. Confirm, or move the remainder to the last.

M08-17 says 50 real scenarios must reconcile to zero mismatch. The scenarios
come from this list and from the three settled above.

---

## 8. Migrating from the old ERP

The old data maps onto this model cleanly except in two places.

| Old | New |
|---|---|
| Fees Group (`CLASS (I-V) FEE`) | a `fee_structure` + a scope of those classes |
| Fees Type (`1st Quarter`) | a `fee_plan_instalment` (seq 1, due 20 Apr) |
| Fees Master row | a `fee_structure_line` — head `Tuition`, that instalment, that amount |
| Fees Assign row | `fee_assignment` + the `fee_demands` it raises |
| Fees Payment row | a `fee_receipt` + `fee_receipt_lines` + `payment` ledger entries |
| `Less` amount | a `concession` entry if it was granted up front, a `waiver` entry if after due date — **needs a human decision per row** |
| Fine amount | a `fine` entry, rule-ref null (historic, not recomputed) |
| `Outstanding Fees (2022-2023)` group | opening-balance demands in the session they belong to |
| Carry-forward typed balance | a one-time `carry_forward` + opening demand |

The two that need care:

* **`Less` is ambiguous.** The old column does not record whether it was a
  concession or a waiver, or why. Migration cannot guess; it imports them all
  as `adjustment` entries with `reason = 'migrated: legacy Less column'` and a
  flag, so they are visibly historical and never mistaken for a rule-driven
  figure.
* **Historic receipts must not change.** Imported receipts are frozen
  documents, stored as-issued. We do not recompute them against the new rules —
  that is the whole point of ADR-011, and M08-18 tests it.

---

## 9. Build order

Roughly the M08 task list, with this design's shape on it:

| # | | Depends on |
|---|---|---|
| 1 | Rules signed (§7) | accountant |
| 2 | Schema + append-only guards | 1 |
| 3 | `FeeCalculationService` — charges, concessions, fines, allocation, balance. **Unit tests before any screen** | 2 |
| 4 | Setup wizard + amount grid + publish (§3.1) | 3 |
| 5 | Auto-assignment on admission / promotion events | 4 |
| 6 | Collect screen + receipt numbering + PDF | 3 |
| 7 | Dues, defaulter aging, reminders | 6 |
| 8 | Bank slip queue | 6 |
| 9 | Adjust / waive / write-off / cancel / refund flows | 6 |
| 10 | Copy-from-last-year, templates | 4 |
| 11 | `rpt_` read models and reports | 7 |
| 12 | `/api/v1` dues + receipts (parent app) | 6 |
| 13 | Carry-forward at rollover | 7, M07 |

Step 3 before step 4 is not negotiable. Every rupee bug in the old system lives
in a screen because the screen was written first.

---

## 10. Improvements worth having that the old system has no answer for

Ordered by what a school will ask for first.

1. **Fee simulator** — "what if tuition goes up 8%?" Runs against real
   enrollment, shows the new annual total and the per-class bill, without
   touching anything. Turns the fee committee meeting into one screen.
2. **Sibling detection** — the system already knows the guardian; offer the
   sibling concession instead of waiting to be told.
3. **One reminder ladder** — 3 days before due, on due, +7, +15, +30, each
   staged, idempotent and consent-checked, with a stop on payment. The old
   system had a single "send dues email" button.
4. **Counter day-book and cash-drawer close** — what this counter collected
   today, by mode, signed off at close. This is the thing accountants ask for on
   day one and the old system never had.
5. **Receipt QR** — parent scans, sees the receipt on the portal. Kills the
   forged-receipt problem.
6. **Instalment-level "expected vs collected" chart** — collection health for
   the current instalment against the last two years.
7. **Concession register** — who gets what, total given up this year, by
   reason. Trustees ask for this at audit.
8. **Advance / credit balance as a first-class thing**, visible on the student
   card, auto-applied, not a negative surprise.
9. **Per-student payment plan** — a special arrangement (5 monthly instead of 4
   quarterly) as a structure override, approved and recorded, instead of the
   counter quietly accepting part payments forever.
10. **Fee-head-wise revenue split**, which falls out for free once heads exist
    and is what M10's accounts posting needs.

Items 1–5 are the ones to put inside M08. The rest are M08+ follow-ups, and
none of them require a schema change if this model is built as written.

---

## Related

* [The old system, as read](../reference/sophia-fees-module.md) — the study this design answers
* `PROJECT_PLAN.md` §6.3 financial model, ADR-009 (append-only), ADR-010
  (document numbers), ADR-011 (effective-dated masters), ADR-017 (lookups)
* `TASKS.md` M00-10, M00-17, M00-20, M08, M09, M10-04
