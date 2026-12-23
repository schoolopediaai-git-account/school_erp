# Mid-year admissions: where billing starts

Status: **built 2026-10-06** (task M08-40). Decisions by the owner on 2026-10-06.

## Today

A mid-year admission is billed from the instalment the child joins in.
`FeeRules::BILL_FROM_JOINING_INSTALMENT` is a fixed constant (owner, 2026-09-19),
so a school cannot change it.

- A child admitted in October is billed from the October instalment. April to
  September are never raised.
- A once-a-year head, such as the admission fee or annual charges, moves to the
  joining instalment, so it is still charged.
- The joining instalment falls due no earlier than the admission date.

Code: `FeeLedgerService::joiningInstalment()` and `planDemands()`.

## What the school wants

The school should decide this itself:

- **Keep today's rule.** Bill from the joining instalment.
- **Bill the whole session.** A child admitted mid-year pays every instalment
  from April.

## Decisions (owner, 2026-10-06)

1. **Back-instalment due dates:** every instalment that was already due when
   the child joined falls due on the admission date. Fines are not counted from
   the original dates.
2. **Changing the setting:** it applies to new bills automatically, **and**
   Fee setup gets an "Apply to existing mid-year admissions" button with a
   preview for bills already raised.
3. **One school-level setting only.** There is no per-student override.

## Plan

### 1. A school setting on Fee setup

Add a "Mid-year admissions" section under the late fee on Fee setup, step 2,
with two options:

| Option | Code | Effect |
|---|---|---|
| From the joining instalment (default) | `JOINING` | Same as today |
| From the start of the session | `SESSION_START` | Every instalment is raised |

- **Storage:** a new `fee_billing_rules` table, with one row per school:
  `school_id` (unique) and `mid_year_from`.
- **Model:** `FeeBillingRule::current()`, built like `FeeFineRule::current()`.
  It is cached per request. With no row, the shipped default applies.
- **The default is `JOINING`.** Nothing changes for a school that does not save
  the setting.
- **Options in code:** the two options are system behaviours, not a list a
  school renames or extends. They stay in code, like the late-fee modes
  (`FeeSetup::fineModes()`).
- **Constants:** `FeeRules::BILL_FROM_JOINING_INSTALMENT` becomes
  `MID_YEAR_FROM`, plus the two option codes.

### 2. Billing logic

- **`joiningInstalment()`** reads `FeeBillingRule::current()` instead of the
  constant. With `SESSION_START` and an admission after the session began, it
  returns instalment 1 together with the admission date.
- **`planDemands()`:** the due date of any line becomes the later of the
  instalment's date and the admission date. Today that rule applies only to the
  joining instalment. For `JOINING` the result is the same as today, because
  later instalments already fall after the admission date.
- **One rule set:** `planDemands()` stays the only place these rules live.
  `raiseDemands()`, the assignment preview and the rebill all use it, so they
  cannot disagree.
- **Once-a-year heads:** the admission fee and annual charges are still charged
  once.

### 3. Apply to existing mid-year admissions

The button sits next to the setting on Fee setup.

**Who it covers:** students with an active fee assignment in the current open
session whose admission date is after the session start.

**Preview (writes nothing):** a drawer with one row per student, showing:

- the amount to be added and the number of lines
- the amount to be taken off and the number of lines
- any paid lines that will be kept as they are

The drawer also shows the totals.

**Apply:** runs the rebill for each listed student. This is the existing
`rebillForAdmissionChange()`, given a dry-run mode so the preview and the apply
share one code path. It does the following:

- Newly owed instalments are raised.
- Cancelled lines that are owed again are reopened.
- Unpaid lines that are no longer owed (after switching back to `JOINING`) are
  cancelled. Their entries are reversed, not deleted.
- Unpaid lines get their due dates corrected.
- A line that has taken money is never touched. It is reported instead,
  because a refund is its own flow.
- Each student's rebill is logged in the activity log, and the totals appear in
  a toast.

**Permission:** the button needs `fees.setup:edit`, the same permission as
saving the late fee.

### 4. Tests

- With no setting saved, billing matches today's.
- With `SESSION_START`, an October admission gets every instalment, and the
  April and July instalments fall due on the admission date.
- A once-a-year head is still charged once.
- A child admitted before the session started is unaffected by either option.
- The preview's figures match what the apply writes.
- Applying raises and reopens lines, cancels unpaid lines and leaves paid lines
  alone. Running it twice changes nothing.
- The assignment preview (`FeeAssignmentService::preview`) matches the bill.
- The Fee setup screen saves the setting, and the button opens the preview and
  applies it.

## Files expected to change

- `database/migrations/…_create_fee_billing_rules_table.php` (new)
- `app/Models/FeeBillingRule.php` (new)
- `app/Support/Fees/FeeRules.php`
- `app/Services/FeeLedgerService.php`
- `app/Livewire/Fees/FeeSetup.php` and
  `resources/views/livewire/fees/fee-setup.blade.php`
- `tests/Feature/FeeWhoIsBilledTest.php`, plus a Fee setup screen test
- `docs/rules/fees.md` (record the decision)
