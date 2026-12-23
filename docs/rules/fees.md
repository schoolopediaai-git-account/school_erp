# Fee rules — for sign-off

**Status:** awaiting the accountant's signature. This is task **M08-01**, and it
blocks everything in the fees module that calculates a number: the fee
calculation service, the collection screen, the dues and defaulter reports.
Nothing below is built yet.

**Who signs:** the accountant, countersigned by the principal.
**How long it takes:** about half an hour in one sitting.

---

## How to use this sheet

**Three are already settled** by the owner (below). Fourteen are left, and they
are yours. Each one is a question the software cannot answer for itself, and
each one changes a rupee figure on somebody's bill.

Every question comes with:

* a one-line reason it matters,
* a worked example in rupees,
* a **proposed answer**, already ticked, and the alternatives.

If the proposed answer is right, leave it. If it is wrong, tick another box or
write the real rule on the "Something else" line. An unanswered question is not
a small gap — the software will have to assume *something*, and an assumption
nobody chose is how a fee module ends up quietly wrong.

Once this is signed, each answer becomes a tested rule in one place in the code.
Changing it later is then a one-line change plus its test — not a hunt.

---

## Already decided — not up for debate

So you know the boundaries of what you are being asked:

| | |
|---|---|
| **Nothing is ever deleted from the fee record** | A mistake is corrected by posting the opposite entry. Both stay visible. This is what makes the record auditable |
| **Amounts cannot be edited at the collection counter** | The cashier collects. Changing what a student owes is a separate, named action with a reason against it — concession, waiver or adjustment |
| **A price list is frozen once anybody has been billed on it** | Raising fees is a new version from a new date. Last year's receipt reprints at last year's amount, always |
| **Every waiver, adjustment and refund needs a reason** | Typed at the time, by the person doing it, kept forever |
| **Receipts are never deleted** | A cancelled receipt is a cancellation entry plus a replacement receipt |

### Settled by the school's owner, 19 September 2026

Three questions have already been answered. They are printed here so you
can see them, not so you can change them — raise it with the owner if one looks
wrong.

| | Decision | What it means in practice |
|---|---|---|
| **Concessions are a flat rupee amount** | No percentages anywhere | A staff-ward concession is "₹10,000", never "25%". Two concessions on the same head add up, and together stop at the fee — the bill reaches zero and no further. **A fee revision is therefore also a concession revision:** the ₹10,000 does not grow when tuition does |
| **A mid-year admission is billed from where they join** — *by default; the school may choose otherwise since 6 October 2026, see below* | Not the whole year | A student joining 3 October is charged Quarter 3 and Quarter 4 plus the admission fee — ₹22,748 — and nothing for the quarters that have already passed |
| **A transfer certificate carries no refund rule** | The school decides each case | Instalments not yet due are cancelled automatically. Everything else — an unpaid balance, or money already paid — is a decision somebody makes, with a reason recorded. The system will never propose a refund figure |

### Settled by the school's owner, 6 October 2026 — where a mid-year bill starts

The first decision above is now the school's own setting, on **Fee setup →
Instalment plan → Mid-year admissions**. Design:
`docs/design/fees-mid-year-billing.md`.

| | Decision | What it means in practice |
|---|---|---|
| **Two options, one school-wide setting** | *From the instalment they join in* (`JOINING`, the default) or *From the start of the session* (`SESSION_START`). No per-student override | A school that never saves the setting bills exactly as before |
| **Back-instalments fall due on the admission date** | With `SESSION_START`, every instalment already due when the child joined falls due on the admission date | A student admitted 3 October owes April and July from 3 October; no fine is counted from 20 April or 20 July |
| **A once-a-year charge is charged once** | The admission fee and annual charges are never doubled by the setting | With `SESSION_START` it sits on its own instalment, due no earlier than the admission date. When the setting changes, a line already raised for it is kept rather than charged again — and a paid admission fee is never billed again |
| **Changing the setting applies to new bills automatically** | Bills already raised change only when somebody presses **Apply to existing mid-year admissions** | Apply shows a preview first (per student: amount and lines to add, to take off, due dates moved, paid lines kept) and writes nothing until confirmed |
| **Apply never touches money taken** | A line with a payment on it is kept as it is and listed | A refund is its own flow. Unpaid lines no longer owed are cancelled by reversing their entries — never deleted. A line the government was paying (RTE) loses its tick and its claim is reversed in Accounts with it; a re-dated RTE line keeps its tick |
| **Who Apply covers** | Students with an active fee assignment in the open session on screen, admitted after that session started | Running Apply twice changes nothing the second time |

---

## The fourteen decisions left to you

### 1. When a parent pays part of what is owed, what does it pay off first?

*Why it matters:* it decides which instalment shows as cleared, and therefore
who appears on the defaulter list.

> A parent owes ₹11,374 for Quarter 1 (overdue, with ₹350 fine) and ₹11,374 for
> Quarter 2. They pay ₹5,000.

- [x] **Oldest due date first; within one instalment, the fine before the fee.**
      So: ₹350 to the fine, ₹4,650 to Quarter 1. Quarter 1 still shows ₹6,724 owing.
- [ ] Oldest due date first, but the fee before the fine
- [ ] The parent (or the cashier) chooses which instalment it goes against
- [ ] Something else: ______________________________________________

---

### 2. What happens when somebody pays more than they owe?

*Why it matters:* it decides whether the counter can accept a round figure.

> A parent owes ₹11,374 and hands over ₹12,000.

- [x] **Hold the ₹626 as an advance on the student's account, and apply it
      automatically to the next instalment when it falls due.**
- [ ] Refuse the payment — the counter takes the exact amount only
- [ ] Accept it and refund the ₹626 separately
- [ ] Something else: ______________________________________________

---

### 3. Is there a ceiling on how much concession one student can get?

*Why it matters:* concessions are flat amounts that add up, so two or three on
one student can take a large bill to almost nothing.

> Tuition ₹40,000. The student has a ₹10,000 staff-ward concession and a ₹5,000
> sibling concession, so they pay ₹25,000.

- [x] **No ceiling beyond the fee itself** — concessions can take a bill to
      zero, and never below it
- [ ] No more than ______ % of the fee
- [ ] No more than ₹ ______ per student per year
- [ ] Something else: ______________________________________________

---

### 4. Can a concession reduce a fine, or only the fee?

*Why it matters:* a student on a ₹10,000 concession pays late — does any of it
come off the fine?

- [x] **Only the fee. A fine is never reduced by a concession** — it is reduced
      by a waiver, case by case, with a reason.
- [ ] A concession eats into the fine too, once the fee is covered
- [ ] Something else: ______________________________________________

---

### 5. The late fee

*Why it matters:* this is the number the office is asked about most often, and
the one the legacy system left to whoever was at the counter.

**5a. How many days after the due date before a fine starts?**

- [x] **7 days**
- [ ] ______ days
- [ ] None — the fine starts on the due date itself

**5b. How is it calculated?**

> Quarter 1 of ₹11,374 was due 20 April. The parent pays on 15 May — 25 days
> late, so 18 days past a 7-day grace.

- [x] **₹50 per day late** → 18 × ₹50 = **₹900**
- [ ] A flat ₹ ______ however late it is
- [ ] ______ % of the instalment per month or part month
- [ ] Something else: ______________________________________________

**5c. Is there a maximum fine?**

- [x] **Yes — 10% of the instalment.** On ₹11,374 that caps the fine at ₹1,137.
- [ ] Yes — ₹ ______ per instalment
- [ ] No cap

**5d. Do Sundays, holidays and the summer break count as late days?**

- [x] **Yes, every calendar day counts**
- [ ] No — only days the school is open
- [ ] Something else: ______________________________________________

**5e. Does a fine itself attract a fine if it goes unpaid?**

- [x] **No. The fine is calculated on the unpaid fee only**
- [ ] Yes

---

### 6. A balance carried into the next year — does the fine keep running?

*Why it matters:* a student who ends the year owing ₹22,748 starts the next one
owing it. Does April's clock keep ticking, or start again?

- [x] **The fine stops. The carried-forward balance is an opening balance and
      accrues nothing new.**
- [ ] The fine keeps accruing from the original due date, without a break
- [ ] A new fine clock starts from the first day of the new session
- [ ] Something else: ______________________________________________

---

### 7. Rounding

*Why it matters:* a fine of 10% of ₹11,374 is ₹1,137.40. Concessions are typed
in whole rupees, so they never need rounding — fines and instalment shares do.

- [x] **Round to the nearest rupee, half going up.** ₹1,137.40 becomes ₹1,137;
      ₹1,137.50 becomes ₹1,138. Rounding happens once, when the figure is
      recorded — never part way through a calculation.
- [ ] Round down to the rupee, always
- [ ] Keep paise throughout
- [ ] Something else: ______________________________________________

---

### 8. The quarter a mid-year admission joins in — full, or part?

*Why it matters:* the owner has settled that billing starts where the student
joins (the default; a school billing the whole session — see 6 October 2026
above — charges every quarter whole anyway). What is left is whether the
quarter they land in is charged whole.

> Quarter 3 runs October to December and costs ₹11,374. One student joins on
> 3 October, another on 19 December.

- [x] **Both pay the whole of Quarter 3.** The instalment they join in is
      charged in full, whatever the date.
- [ ] Pro-rate that quarter by the days left in it — the December admission
      pays about ₹1,200 of it
- [ ] Pro-rate by the months left — the December admission pays a third
- [ ] Something else: ______________________________________________

*How "the quarter they join in" is read today:* a quarter runs from the first
of its due month until the next one begins, so a Quarter 3 due on 20 October
covers October to December. A student admitted on 25 October is in Quarter 3,
and that bill falls due on **25 October**, not the 20th — nobody is late for a
day before they arrived. A charge that comes once a year (the admission fee)
moves to the quarter they join in rather than disappearing with the quarters
they missed.

---

### 9. Writing off a balance

*Why it matters:* the legacy system cleared every unpaid rupee for a student in
one click — no undo, no record of who did it. A student leaving on a transfer
certificate while still owing money is the commonest reason this gets pressed.

> A student takes a TC on 10 November still owing ₹11,374 from Quarter 2.

**9a. Who may write a balance off?**

- [x] **The principal only**
- [ ] The accountant
- [ ] The accountant, with the principal's approval recorded against it
- [ ] Something else: ______________________________________________

**9b. Does a write-off need a second person's approval?**

- [x] **Yes, above ₹5,000. Below that, one person with a reason is enough**
- [ ] Always, whatever the amount
- [ ] Never — one authorised person with a reason is enough
- [ ] Yes, above ₹ ______

**9c. Can a write-off be reversed?**

- [x] **Yes, by the same authority, with a reason. Both entries stay on record**
- [ ] No — once written off it is final

---

### 10. Cancelling a receipt

*Why it matters:* a cheque bounces, or the cashier picks the wrong student.

- [x] **Any time, with a reason. The original receipt is cancelled and a
      replacement issued; both numbers stay in the series.**
- [ ] Same day only; after that it must be an adjustment instead
- [ ] Within ______ days
- [ ] Something else: ______________________________________________

---

### 11. Receipt numbers

*Why it matters:* an auditor will ask whether the series has gaps.

**11a. One continuous series, or one per payment mode?**

- [x] **One continuous series for the whole school**
- [ ] A separate series for cash, cheque, bank and online
- [ ] Something else: ______________________________________________

**11b. Does the series restart each session?**

- [x] **Yes, on 1 April, with the session in the number — e.g. `2026-27/00142`**
- [ ] No, it runs on forever
- [ ] Something else: ______________________________________________

**11c. Is a gapless series legally required for this school?**

- [ ] Yes — confirmed with our auditor on ______________ (date)
- [ ] No
- [x] **To be confirmed with the auditor**

---

### 12. Transport and hostel fees

*Why it matters:* it decides whether one receipt covers everything a family owes.

- [x] **Part of the same bill.** Transport and hostel are fee heads like any
      other, on the same instalment dates, on one receipt.
- [ ] Separate — their own bill, their own receipt, their own dues list
- [ ] Same bill, but their own due dates
- [ ] Something else: ______________________________________________

---

### 13. When a year's fee does not divide evenly

*Why it matters:* it decides which instalment carries the odd paisa.

> ₹10,000 of tuition across three instalments. ₹10,000 ÷ 3 = ₹3,333.33 each,
> leaving one paisa over.

- [x] **The remainder goes on the first instalment:** ₹3,333.34 · ₹3,333.33 ·
      ₹3,333.33. The school collects the odd amount earliest, and every later
      instalment is a round, repeatable figure.
- [ ] The remainder goes on the last instalment
- [ ] Round each instalment up to the rupee and reduce the last one
- [ ] Something else: ______________________________________________

---

### 14. Who counts as a new admission?

*Why it matters:* an admission fee is charged to new admissions only — a child
who has been here since Nursery does not pay it again in Class V. The software
has to decide who is new, and a school takes next year's admissions months
before next year begins.

> Session 2026–27 starts on 1 April 2026. Aarav was admitted on 10 February
> 2026 for Class I. Bhavya was admitted in June 2023 and is moving up to
> Class IV. Chirag was on last year's roll, left, and was re-admitted in
> March 2026.

- [x] **New = admitted within the four months before the session starts, or
      during it — and never on the roll in an earlier session.** Aarav pays
      the admission fee; Bhavya does not; Chirag does not (he was on an
      earlier roll).
- [ ] A different window: admissions for a session open ______ months before it
- [ ] Re-admissions pay the admission fee again (Chirag pays)
- [ ] Something else: ______________________________________________

*Who pays a fee head follows its kind: an admission fee is charged to new
admissions only, every other head to every student. Fee setup does not ask.*

---

## Anything this sheet has missed

Rules the school follows that are not asked about above — write them here, and
they will be added:

```


```

---

## Signatures

| | Name | Signature | Date |
|---|---|---|---|
| **Accountant** | | | |
| **Principal** | | | |

---

## After signing

Each answer becomes a tested rule in `FeeCalculationService`, and this file is
rewritten as the record of what was decided — the same shape as
[`attendance.md`](attendance.md): the rule, and where in the code it lives.

The next task after that is **M08-17**: fifty real fee scenarios traced with the
accountant against the built system, with zero rupee mismatch. The scenarios
come from these answers, so a decision changed later is a decision
re-tested, not re-argued.

Related: [`docs/design/fees-module.md`](../design/fees-module.md) §7 is where
these questions came from; [`docs/reference/sophia-fees-module.md`](../reference/sophia-fees-module.md)
records how the legacy system answered them, which in most cases was "whoever
was at the counter decided".
