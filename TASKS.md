# School ERP — Task Breakdown

**Companion to:** `PROJECT_PLAN.md` v3.2
**Version:** 1.1 · **Date:** 2026-09-09
**Status:** Draft — awaiting sign-off

`PROJECT_PLAN.md` is the *why and what*. This file is the *what next*. If the two disagree, **the plan wins** — and this file gets fixed.

---

## Who reads what

| Document | Role |
|---|---|
| [`PROJECT_PLAN.md`](PROJECT_PLAN.md) | The *why and what* — ADR-001…019, phase plan, board alignment (§2.5), delivery surfaces (§7), cross-cutting rules (§8), conventions (§13), Definition of Done (§14), open questions (§15) |
| **`TASKS.md`** (this file) | The *what next* — every task with an ID, points, dependencies, MVP tier, and each module's exit gate |
| [`.claude/agents/senior-fullstack.md`](.claude/agents/senior-fullstack.md) | **The implementation agent.** Works from the task IDs in this file: reads the module header, marks `◐`, builds the whole slice, runs its own self-test loop, updates this file, reports by task ID. Its engineering standards mirror plan §13.4 / §13.5 |
| [`.claude/agents/designer.md`](.claude/agents/designer.md) | **The design agent.** Owns screen and interaction design for `UI` tasks — works inside ADR-016's design language and ADR-018's three widths, never invents a second way to do the same thing |
| `docs/rules/` | Where every `Spec` task's output lands, with SME sign-off. **Board-derived numbers carry their circular reference** (ADR-019, R-21) |
| `docs/schema/` | ER diagram, table map, index plan (plan §6) |
| `design/reference/` | Design reference screenshots — the source of truth for colour **and** layout (ADR-016) |

> **Keep the three in sync.** These task IDs are the shared vocabulary: the user names one, the agent works it, this file records it. If a plan decision changes, the agent files change with it — they carry the stack, and a stale agent file builds against the wrong architecture.

---

## Standing rules

These are not per-task; they apply to everything in this file.

### 1. Responsive from day 1 — not a later pass

**Har page pehle din se teen widths par kaam karega: 360 / 768 / 1280** (ADR-018). This is an **acceptance condition on every screen**, not a phase, not a cleanup sprint, not something QA finds later.

What that means concretely, and it is deliberate:

- **There is no responsive phase, no responsive module and no responsive backlog.** Each module carries its own responsive work — either inside its `UI` tasks or as that module's own closing `Responsive pass` row (M03-15, M04-15, M05-15, …). It is priced where the screen is built, because that is where it is cheap. Retrofitting 200 screens later is a project, not a task.
- **A `UI` task cannot be `☑` until it has been reviewed at 360, 768 and 1280**, with screenshots on the PR. A screen that only works on desktop is not done — it is `⚠` at best.
- **The app shell is responsive before the first feature screen exists** (M02-08, M02-09, M02-14). Drawer nav, stacking tables and the Dusk three-viewport harness all land in M02, so that every module after it inherits responsive behaviour instead of re-inventing it.
- **360px is the design width, not the fallback.** The client reviews this product on a phone.
- **The body never scrolls sideways.** Matrix screens (register, timetable, monthly sheet) are an exception, not an exemption: horizontal scroll with a pinned identity column, decided deliberately.
- M28-04 is a **final audit**, not the first time anyone looks. If it finds real work, the process failed earlier.

### 2. Knowledge base grows with the code — not in a documentation sprint

The **teacher assistant (chatbot) is not in this project** (NG-9), but **its knowledge base is** (G-12, ADR-020). Same discipline as the API: the consumer comes later, the substrate is built now.

- **Every module ships its own help content** — task guides and error explanations in `docs/help/<module>/`, with structured front-matter (module, role, required ability, screen route, keywords). It is a **DoD item**, priced as that module's own `Doc` row.
- **Content is versioned with the code.** A screen changes → its help doc changes in the **same PR**. For an assistant, stale content is worse than no content — it answers confidently and wrongly (R-22).
- **The corpus has a user today**, not only a future bot: the in-app help drawer (M02-18) reads exactly these files. That is what keeps it honest — stale content is visible immediately.
- **Never put student or staff data in it.** It describes the product and the rules, never records. When the assistant is built it will run inside the teacher's own permissions.
- **Do not build retrieval plumbing now** — no LLM, no vector store, no embeddings. Write clean, structured, versioned content and log real questions. The model and hosting decision is Q-22, and it stays open.

### 3. Two surfaces, one service

Every MVP module's `/api/v1` surface is built **with** its screens, not after (ADR-002). A slice without its `API` task is half a slice, and the logic will not be in the service by the time anyone comes back for it (R-8).

### 4. Dates carry an explicit range

Every date field uses `<x-form.date>` with a `range` chosen by engineering judgement, not by asking:

| range | Bounds | For |
|---|---|---|
| `past` | ≤ today | Anything already done — TC date, signature, payment, issue dates |
| `lifetime` | 100y back → today | Date of birth |
| `recent` | 1y back → today | Backdated entry that must not reach a closed session |
| `session` | 1y back → 1y ahead | Admission date — next April's intake recorded today is normal |
| `future` | ≥ today | Due dates, exam dates, events |
| `any` | unbounded | Only when none of the above fits, and say why |

A future date where the event has already happened is always a typo or a lie, and here it lands on a receipt, a TC or a marksheet. The default is `any` on purpose, so every restriction is a decision someone made. **The picker is a convenience — the same bound is enforced again in the FormRequest.**

### 5. Specs before code

A `Spec` task's output is a written document plus SME sign-off — not code. In a greenfield build nobody has written these rules down yet, so an assumption made silently becomes the system's behaviour (ADR-015, R-1).

### 6. A student is shown with their face

Wherever a student is named, they are shown with their photograph through **`<x-student-photo :student size>`**. There is one photograph per student — the latest `student_photo` document on the private disk — and no screen keeps a second copy of it. Uploading it in the Documents tab is what makes it appear everywhere; no view is asked to remember.

Recognising a child is how a clerk knows they opened the right record out of three similar names, and it is what makes an identity card or a gate pass worth printing. **This does not need to be asked for per screen.** Where it is already owed:

| Where | Task | Falls back to |
|---|---|---|
| Student register | M03-02 ✓ | Initial |
| Student profile and its tabs | M03-04 | Initial |
| Attendance marking and the day sheet | M05-04, M05-05 | Initial |
| Identity card, gate pass, certificates | M14-04 | **Blocks the print** — a card with no face is not a card |
| Marksheet and report card | M12-05 | Board profile decides (ADR-019) |
| Fee receipt and the collection screen | M08-08 | Initial |
| Transport and dormitory rosters | M20-05, M21-04 | Initial |
| Parent and student portals | M25-03 | Initial |
| Online admission review | M27-05 | Initial |

Same rule for staff once M15 lands: `staff_photo`, one component, same fallback.

---

## How to read this file

**Status marks**

| Mark | Meaning |
|---|---|
| ☐ | Not started |
| ◐ | In progress |
| ☑ | Done — built, self-tested, verified (Rule 2), DoD checked |
| ⚠ | Done but knowingly incomplete — inline note says what is missing |
| ⊘ | Blocked — inline note names the blocker |
| ~~ID~~ | Cancelled — reason in the row, ID never reused |

**Task types**

| Type | Output |
|---|---|
| **Spec** | A written document in `docs/rules/` **plus school-SME sign-off**. Not code. Do not skip ahead to implementation (ADR-015) |
| **Design** | Schema, contract or API shape other modules will build on. Propose → agree → then migrate |
| **Infra** | Environment, CI, tooling, deployment |
| **Build** | Backend slice — migration, model, FormRequest, service, policy, events, tests |
| **UI** | Livewire component + Blade view + responsive pass at 360 / 768 / 1280 (ADR-018) |
| **API** | `/api/v1` surface over the same service, with its own feature tests + OpenAPI (ADR-002) |
| **Test** | Test suite, fixture, load test, verification session with an SME |
| **Ops** | Runbook, drill, alerting, backup |
| **Doc** | Documentation, catalogue, sign-off |

**Points:** roughly one ideal engineer-day each, on a 1 / 2 / 3 / 5 / 8 / 13 scale. Points are an estimate, never a promise — when actual differs materially, record it inline: `M08-15 … 8 pts (actual 13 — dues breakdown needed a rewrite)`. Those corrections are the input to **Q-19**.

**Rules for editing this file**

- Never renumber or reuse an ID. Cancelled work becomes `~~M13-05~~ CANCELLED (reason)`.
- Never mark `☑` on work you did not execute and verify.
- Do not silently lower a task's points to match what you spent — record actual alongside estimate.
- New tasks append to the **end** of their module with the next free number.
- A `UI` task is not `☑` until it has been reviewed at **360 / 768 / 1280** with screenshots on the PR (standing rule 1). A slice without its `API` task is half a slice (ADR-002).
- **Never defer help content.** A module without its `docs/help/` entry is not `☑` — it is `⚠`. There is no documentation sprint later; that is the failure mode ADR-020 exists to prevent.
- **Never push responsive work downstream.** Every module already owns its own responsive rows; if a screen is not responsive, the `UI` task that built it is not done — reopen that one. Do not open a new task in a later module, and never create a cross-module "responsive cleanup".

---

## Roadmap

| Module | Name | Phase | Tier | Status |
|---|---|---|---|---|
| **M00** | Foundation & Domain Design | P0 | MVP | ☐ |
| **M01** | Platform Core | P1 | MVP | ☐ |
| **M02** | Design System & App Shell | P2 | MVP | ☐ |
| **M03** | Student Information | P2 | MVP | ☐ |
| **M04** | Academics & Timetable | P3 | MVP | ◐ |
| **M05** | Attendance | P3 | MVP | ☐ |
| **M06** | Homework & Lesson | P3 | MVP | ☐ |
| **M07** | Session Rollover | P3 | MVP | ☐ |
| **M08** | Fees Collection | P4 | MVP | ☐ |
| **M09** | Payment Gateway | P4 | MVP | ☐ |
| **M10** | Accounts | P4 | MVP | ☐ |
| | **★ MVP go-live gate — M00…M10** | | | |
| M11 | Examination | P5 | — | ☐ |
| M12 | Results & Marksheets | P5 | — | ☐ |
| M13 | Online Exam | P5 | — | ☐ |
| M14 | Certificates & Print | P5 | — | ☐ |
| M15 | HR & Staff | P6 | — | ◐ |
| M16 | Payroll | P6 | — | ☐ |
| M17 | Leave | P6 | — | ☐ |
| M18 | Library | P6 | — | ☐ |
| M19 | Inventory | P6 | — | ☐ |
| M20 | Transport | P6 | — | ☐ |
| M21 | Dormitory | P6 | — | ☐ |
| M22 | System & Settings | P6 | — | ☐ |
| M23 | Communication | P7 | — | ☐ |
| M24 | Chat | P7 | — | ☐ |
| M25 | Parent & Student Portals | P7 | — | ☐ |
| M26 | Website CMS | P8 | — | ☐ |
| M27 | Online Admission | P8 | — | ☐ |
| M28 | Hardening & Go-Live | P9 | — | ☐ |

---

## Current state — 2026-09-09

The Laravel 12 skeleton is up at the repo root and the **design language is reviewable**: sign-in screen, app shell with drawer navigation, and a placeholder dashboard. Run it on **<http://localhost:8001>** (not 8000 — see `SETUP.md`), sign in as `admin@school.test` / `password`.

What is actually installed: Laravel 12.69 · Livewire 3.8 · Sanctum 4.3 · Tailwind 4.3 · Pest 3.8 · Pint. 14 feature tests green, Pint clean.

> **Masters and per-user sessions (2026-09-09).** **Class master** and **section master are separate screens** — a section belongs to the school, not to a class, and is run by many. The **class-section assignment** (FK `school_class_section`) with seats lives on the class screen and is visible from the section side too — admitting a student now only offers the sections that class actually runs. Academic session master: add, edit a previous one, and set the **school default**. **Per-user session switching** from the header writes to `users.academic_session_id` only, so an accountant opening last year does not move a teacher marking today; clearing it returns the user to the default. School profile with **logo through the shared UploadHandler**. `enrollments.class_code`/`section` strings **dropped** — the masters are the source of truth, and two answers to one question is how a report silently splits a class in half.

> **Every select is searchable (2026-09-09).** `<x-form.select>` now renders a combobox layered over a real `<select>` — the native element keeps `wire:model`, so no call site changed. Type-to-filter with prefix matches first, full keyboard operation, an honest "Nothing matches" state, and the search box appearing only once a list is long enough to need it. Recorded in plan §13.5 with the Livewire-hydration trap that bit both this and the date picker.

> **Student module has a backend (2026-09-09).** `schools`, `academic_sessions`, `students`, `enrollments`, `guardians`, `student_documents` — all with `school_id`, and **`Enrollment` first-class** so class and section never sit on the student (§6.2). `BelongsToSchool` global scope + auto-fill, `SchoolContext` resolving the current session. **10 seeded students** covering the awkward cases (transfer with a TC, CWSN with a UDID, RTE, single girl child, a long name, one inactive). Register with search/class/status filters and pagination; create, edit and soft delete. Validation lives once in `StudentRequest` and runs step by step in the form **and** again on save. **`UploadHandler` is the only way a file enters the system**: any image → WebP at ≥25% smaller, PDFs stored as-is, type sniffed not trusted, random path, private disk. Review step dropped — declaration and signature belong on a parent-facing form, not the admin panel.

> **Admission form UI landed (M03-03, 2026-09-09).** `/students/admission` — an 8-step form carrying the full CBSE/ICSE field set: admission and board registration (APAAR, PEN, board reg no.), student and statutory flags (category, CWSN/UDID, single girl child, RTE), parents and guardian, address and emergency contact, previous school and TC, medical/siblings/transport/concession, photographs plus a 15-document checklist, and a declaration with **separate communication consent** (DPDP). **Nothing is saved** — no model, migration, service, validation or upload behind it; the screen says so. It exists so the school can sign off the field set before the backend is built (ADR-015). Verified at 360 / 768 / 1280 with screenshots.

> **Design corrected against the reference (2026-09-09).** The first pass was built from `PROJECT_PLAN.md`'s *description* of the design reference rather than the reference itself, and the description was wrong in four places. The reference's own CSS is now captured in `design/reference/css/`, ADR-016 has been corrected against it (plan v3.4), and the tokens, components and both layouts were rebuilt: **Geist** sans and mono (no serif), warm near-black `#191918` panels (not brown), copper `#9F6104`, amber as decoration only, sand cards with a 3px brand top border. **Dusk now screenshots every primary screen at 360 / 768 / 1280**, so this is verified by looking, not by assuming.

> **Vocabularies moved into one table (2026-09-09).** Religion, category, mother tongue, blood group, nationality, gender and relationship were seven string columns with their allowed values written into a FormRequest; they are now rows in **`lookups`** and foreign keys on the student (ADR-017). Two tiers: `school_id IS NULL` is the national catalogue installed **by the migration** — production runs migrations and skips seeders, and a school with no categories cannot admit anybody — and a school adds its own rows on top. **Columns hold ids, everything else speaks codes**: `HasLookups` translates in one place, so the form, seeder, factory and future API were left as they were. Retired, never deleted. **`students.board_code` is gone** — the board belongs to the school (ADR-019), and the admission form now shows it read-only from School details. The admission number is shown on the form as the next in the series, marked as assigned on save.

> **Staff and roles (2026-09-09).** `/staff` is the directory, `/staff/create` the six-step appointment form, `/settings/roles` the role master. The staff record follows CBSE/CISCE affiliation requirements: designation and department, TET/CTET, UDISE+ teacher code, in-service training hours, PF/ESI/bank, and a personal file of 19 document types where **police verification and medical fitness expire**. **Roles are their own table** (`roles`, `users.role_id`, `staff.role_id`) with 21 system roles — staff roles plus student and parent, because they sign in to the same application — and the account that set the school up is its super admin. 11 staff seeded. Standing rule 6 applies here too: `<x-person-photo>` shows a face wherever somebody is named.

> ⚠️ **Two environment gaps are open and they block schema work**, not screen work: this machine has **PHP 8.2** (plan requires 8.4) and **MariaDB 10.11 on 3306** (plan requires **MySQL 8.4 LTS on 3307** — ADR-014). MariaDB has no `utf8mb4_0900_ai_ci`, and generated-column and `sql_mode` behaviour differ, so ADR-014 and ADR-017 cannot be honoured on it. Anything schema-shaped built before these are fixed is provisional. Details in `SETUP.md` → Known gaps. This is **R-18 arriving early**.

---

## M00 — Foundation & Domain Design

**Phase:** P0 · **Tier:** MVP · **Depends on:** —
**ADRs:** 001, 008, 009, 010, 011, 012, 014, 015, 017, 019 · **Risks:** R-1, R-2, R-4, R-21

> Greenfield ka sabse important module. Yahan galti karoge to P4 mein pata chalega, aur tab tak 20 modules upar khade honge. **Yahan koi feature nahi banta** — yahan wo cheezein tay hoti hain jo baad mein badalna sabse mehnga hai.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M00-01 | ☑ | Infra | Repo init — `laravel/laravel` skeleton repo root par, `.gitignore`, `.env.example` | 2 | — |
| M00-02 | ☐ | Infra | Branching model, PR template, commit conventions, review rules | 2 | M00-01 |
| M00-03 | ☐ | Infra | CI skeleton — job stubs for Pint / Larastan / Deptrac / Pest | 3 | M00-01 |
| M00-04 | ⚠ | Infra | Local dev environment native on Windows — PHP 8.4, MySQL 8.4 (port 3307), Node 22 — **PHP 8.2 + MariaDB 10.11 on 3306 installed, not PHP 8.4 + MySQL 8.4 on 3307 — SETUP.md "Known gaps"** | 5 | M00-01 |
| M00-05 | ⊘ | Infra | MySQL baseline — `STRICT_ALL_TABLES`, `utf8mb4_0900_ai_ci`, UTC; same across all three envs — **blocked — needs MySQL 8.4; `utf8mb4_0900_ai_ci` does not exist on MariaDB** | 3 | M00-04 |
| M00-06 | ☑ | Doc | `SETUP.md` — local environment, seed data, common commands | 2 | M00-04 |
| M00-07 | ☑ | Doc | `README.md` — what this is, how to run it, where to start | 1 | M00-06 |
| M00-08 | ☐ | Design | Domain model workshop — entity model across the 22 module groups (§2.1, §6.2) | 5 | — |
| M00-09 | ☐ | Design | Core schema — School, AcademicSession, User, Role, Ability, Lookup, Student, Guardian, Enrollment, Staff, Class, Section, Subject | 8 | M00-08 |
| M00-10 | ☐ | Design | Financial schema — FeeStructureVersion, FeeAssignment, FeeLedgerEntry, reversal, derived balance (§6.3) | 8 | M00-08 |
| M00-11 | ☐ | Design | **Board profile schema** — `boards`, effective-dated `board_profile_version`: grade scale, assessment components + weightage, subject groups, aggregate/eligibility rules, template variants (ADR-019) | 8 | M00-08 |
| M00-12 | ☐ | Design | Naming conventions, FK map, index plan; ER diagram into `docs/schema/` (§6.4) | 5 | M00-09, M00-10, M00-11 |
| M00-13 | ☐ | Design | Module boundary map — contracts + published events per module; event catalogue v1 (§8.1) | 5 | M00-08 |
| M00-14 | ☐ | Design | API surface map — shape of the endpoints the mobile app will need (ADR-002, G-10) | 3 | M00-13 |
| M00-15 | ☐ | Design | Ability catalogue draft — named abilities per module, default role mapping (ADR-004) | 3 | M00-13 |
| M00-16 | ☑ | Design | Lookup vocabulary catalogue — national-tier seed list, code scheme (ADR-017) | 3 | M00-09 |
| M00-17 | ☐ | Spec | **Fee rules** — discount stacking order, fine accrual, carry-forward, advance adjustment, waive-off, partial payment allocation. SME sign-off | 8 | — |
| M00-18 | ☐ | Spec | **Exam & grading rules** — board scheme, assessment components, grade bands, optional subjects, absent handling, rank ties, promotion criteria. **Circular reference per number** (ADR-019, R-21) | 8 | M00-11 |
| M00-19 | ☐ | Spec | **Attendance rules** — half-day, late, holidays, school week, staff attendance, eligibility % | 3 | — |
| M00-20 | ☐ | Test | Fee ledger paper walkthrough with the accountant — 5 real scenarios traced end to end | 5 | M00-10, M00-17 |
| M00-21 | ☐ | Test | Board profile walkthrough with the exam controller — does the school's board fully express inside it? | 3 | M00-11, M00-18 |
| M00-22 | ☐ | Doc | ADR sign-off — plan §4 walkthrough with stakeholders | 3 | — |
| M00-23 | ☐ | Doc | MVP scope sign-off (plan §10.2) + open-question triage (Q-1, Q-2, Q-14, Q-20) | 2 | M00-22 |
| M00-24 | ☐ | Doc | `TASKS.md` reconciled — bottom-up points vs §12.2 top-down, Q-19 answered | 2 | M00-23 |
| M00-25 | ☐ | Doc | **Help content structure** — front-matter schema (module, role, ability, screen route, keywords), authoring template, and where it lives. The format the future teacher assistant will consume (ADR-020) | 3 | M00-24 |

**Exit gate**

> Reviewed ER diagram exists; core-entity migrations run on MySQL 8.4; the **fee ledger paper walkthrough** is confirmed by the accountant across 5 scenarios (partial payment, discount, fine, waive-off, refund); the **board profile shape** is reviewed with the exam controller; ADRs and MVP scope are signed off.

---

## M01 — Platform Core

**Phase:** P1 · **Tier:** MVP · **Depends on:** M00
**ADRs:** 003, 004, 008, 010, 012, 013, 014, 017 · **Risks:** R-7, R-11, R-15, R-18

> Ye wo parat hai jispar baaki sab kuch khada hai. Yahan ka koi shortcut har module mein dikhega.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M01-01 | ⚠ | Infra | Laravel 12 + MySQL 8.4 wiring; Redis P2 mein, tab tak `database` drivers — **wired and running, but against MariaDB — see M00-04** | 3 | M00-04 |
| M01-02 | ☐ | Infra | Module skeleton (`app/Modules/*`) + **Deptrac boundary rules in CI from day 1** (ADR-008) | 5 | M00-13 |
| M01-03 | ⚠ | Build | Core models + migrations: School, AcademicSession, User, Role, Ability, Lookup — **School, AcademicSession shipped with per-user session selection; User, Role, Ability, Lookup pending** | 8 | M00-09 |
| M01-04 | ⚠ | Build | Core models + migrations: Student, Guardian, Enrollment, Staff, SchoolClass, Section, Subject — **School, AcademicSession, Student, Guardian, Enrollment shipped; Staff, SchoolClass, Section, Subject pending** | 8 | M01-03 |
| M01-05 | ☐ | Build | **Board + board profile version models** and resolver (school-level, class-level override) (ADR-019) | 5 | M00-11, M01-03 |
| M01-06 | ☑ | Build | `BelongsToSchool` + `BelongsToSession` traits, global scopes, `SessionContext` resolver (ADR-012) | 5 | M01-03 |
| M01-07 | ☐ | Test | **Scoping test suite** — model registry assert, two-school leak test, `withoutGlobalScopes()` grep rule (§6.5, R-7) | 8 | M01-06 |
| M01-08 | ⚠ | Build | Session auth — login, logout, password reset, remember, idle timeout (ADR-003) — **login, logout, remember, rate limiting done; password reset and idle timeout pending** | 5 | M01-03 |
| M01-09 | ☐ | Build | Named abilities + Gates/Policies + `can:` middleware; ability catalogue in code (ADR-004) | 5 | M00-15 |
| M01-10 | ⚠ | Build | **Sanctum personal access tokens** — issue, list, revoke (ADR-003) — **Sanctum installed, `HasApiTokens` on User, migration run; issue/list/revoke pending** | 3 | M01-08 |
| M01-11 | ☐ | UI | Token / device management screen for the user | 3 | M01-10 |
| M01-12 | ☐ | API | `/api/v1` standards — prefix, JSON Resources, pagination shape, error envelope, rate limits | 5 | M01-09 |
| M01-13 | ☐ | API | OpenAPI generation (Scramble) + CI diff on breaking change | 3 | M01-12 |
| M01-14 | ⚠ | Infra | Livewire 3 install, `wire:navigate` layout base, **temporary upload disk on a private disk** (§8.7) — **installed, `wire:navigate` layout done; private temporary-upload disk pending** | 3 | M01-01 |
| M01-15 | ☐ | Build | Cache + queue + **queue tiers** (`money`, `notify`, `reports`, `imports`) on `database` driver, Redis-ready (§8.4) | 5 | M01-01 |
| M01-16 | ☐ | Build | `DocumentNumberService` — per (school, session, series), `SELECT … FOR UPDATE` (ADR-010) | 5 | M01-03 |
| M01-17 | ☐ | Test | Document number concurrency test — 20 parallel, 20 unique (R-11) | 3 | M01-16 |
| M01-18 | ☑ | Build | `LookupCatalogue` + national seed + `<x-lookup-select>` backing (ADR-017) — **catalogue, `lookups` table, national tier and the master screen (`/settings/lists`) done. `<x-lookup-select>` was not needed: `<x-form.select>` takes catalogue options, so a component that only proxies would be a second way to do one thing** | 5 | M00-16 |
| M01-19 | ☐ | Build | Feature flags (Pennant) — one flag read by nav, route and API (ADR-013) | 3 | M01-09 |
| M01-20 | ⚠ | Build | Private file storage + signed short-lived URLs + upload validation pipeline (§8.7) — **`UploadHandler` + private disk + streamed download done; signed short-lived URLs pending** | 5 | M01-14 |
| M01-21 | ☐ | Build | **Immutable audit trail** — field-level history on mutable business tables (F-13) | 5 | M01-03 |
| M01-22 | ☐ | Ops | Observability baseline — structured JSON logs, Sentry, Pulse, health endpoint, alert routing (§8.6) | 5 | M01-01 |
| M01-23 | ☐ | Ops | **binlog on + nightly dump + verified restore drill** with measured RTO (ADR-014, §8.2) | 5 | M01-01 |
| M01-24 | ☐ | Infra | CI full pipeline — Pint, Larastan 8, Deptrac, Pest, scoping suite, InnoDB/charset check, hex+radius grep, `withoutGlobalScopes` grep, OpenAPI diff, `composer audit` (§13.3) | 8 | M01-02, M01-07 |
| M01-25 | ☐ | API | `GET /api/v1/students` reference endpoint — proves the standards end to end | 3 | M01-12, M01-04 |
| M01-26 | ☐ | Build | **Error catalogue** — every user-facing error gets a code, a plain-language meaning and a fix; help content and Sentry both link to it (ADR-020) | 5 | M01-25 |

**Exit gate**

> Login karke student list screen **aur** `GET /api/v1/students` dono chalein with correct ability enforcement (bina ability wale user ko **dono** par 403); scoping test suite green; ek deliberate job failure par **alert actually aaye**; restore drill measured RTO ke saath pass ho.

---

## M02 — Design System & App Shell

**Phase:** P2 · **Tier:** MVP · **Depends on:** M01
**ADRs:** 007, 016, 018 · **Risks:** R-9, R-20

> Poora screen architecture ek chhote module par prove hota hai taaki pattern lock ho jaaye. Yahan jo component ban gaya, wo 200 screens par repeat hoga — aur jo nahi bana, wo 200 baar haath se likha jaayega.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M02-01 | ⚠ | Design | **Reference capture** — reference ki apni CSS aur markup `design/reference/` mein captured (`tokens.css` samet), plus ek README jisme exact values likhi hain — **page screenshots (home, inner, table, form, card grid) abhi baaki hain** (ADR-016) | 3 | — |
| M02-02 | ☑ | Build | Tailwind 4 + Vite; design tokens as CSS custom properties on `:root`; three palettes (`schoolopedia`, `meadow`, `lagoon`) | 5 | M02-01 |
| M02-03 | ⚠ | UI | Base components — `<x-button>`, `<x-badge>`, `<x-card>`, `<x-page-header>`, `<x-empty-state>`, `<x-modal>` — **`<x-button>`, `<x-card>`, `<x-page-header>`, `<x-stat>` done; `<x-badge>`, `<x-empty-state>`, `<x-modal>` pending** | 8 | M02-02 |
| M02-04 | ⚠ | UI | Form kit — `<x-form.field>` (label + input + error + helper), error summary, dirty-state guard, autosave hook — **`<x-form.field>` and error summary done; dirty-state guard and autosave hook pending** | 8 | M02-03 |
| M02-05 | ☑ | UI | **Mandatory field components** — `<x-form.phone>` (+91), `<x-form.date>` (`dd/MM/yyyy` ↔ `Y-m-d`), `<x-form.address>` (State → District → City → PIN) | 8 | M02-04 |
| M02-06 | ☐ | Build | Geography tables + seed (state, district, city, PIN) backing `<x-form.address>` | 5 | M02-05 |
| M02-07 | ☐ | UI | **Shared `DataTable` Livewire component** — server pagination, filters, sort, column visibility, sticky header, `#[Url]` state, export trigger | 13 | M02-03 |
| M02-08 | ☑ | UI | `<x-table data-stack>` — one card per row on phone, `data-label` from column headings (ADR-018) | 5 | M02-07 |
| M02-09 | ⚠ | UI | App shell — layout, role-based nav, breadcrumbs, user menu, `wire:navigate`, drawer nav on mobile — **layout, drawer nav + scrim, header band, `wire:navigate` done; role-based nav and breadcrumbs pending (need M01-09)** | 8 | M02-03 |
| M02-10 | ☐ | UI | Permission-aware rendering — `@can` for visibility **plus** `authorize()` in every component's `mount()` | 3 | M01-09 |
| M02-11 | ☐ | UI | Error pages, flash/toast, `wire:loading` conventions, Sentry wiring for component errors | 3 | M02-09 |
| M02-12 | ☐ | Build | i18n setup — English source strings through the translation layer | 3 | M02-03 |
| M02-13 | ☐ | Infra | Docker Compose for staging/production parity; Redis + Horizon; local containers optional | 5 | M01-15 |
| M02-14 | ☑ | Test | **Dusk responsive smoke harness** — 360 / 768 / 1280, primary screens, body must not scroll sideways (ADR-018). Screenshots per screen per width into `tests/Browser/screenshots/` | 5 | M02-09 |
| M02-15 | ☐ | Test | Accessibility baseline + CI check — labelled inputs, focus rings, contrast, keyboard operability | 5 | M02-09 |
| M02-16 | ☐ | Infra | Design token CI check — hex value or hand-set radius in a Blade view fails the build (ADR-016) | 3 | M02-02 |
| M02-17 | ☐ | Doc | Component catalogue page — what exists, when to use it, what not to hand-roll | 3 | M02-08 |
| M02-18 | ☐ | UI | **In-app help drawer** — context-aware, reads the current screen's task guide from `docs/help/` (F-18, ADR-020) | 5 | M02-17 |
| M02-19 | ☐ | Doc | Help content — app shell, navigation and the shared controls every module inherits (ADR-020) | 2 | M02-17 |

**Exit gate**

> App shell aur `DataTable` + form kit **bina modification ke** ek real module par reuse ho rahe hon; hex/radius CI check green; Dusk responsive harness teenon widths par pass; accessibility baseline pass.

---

## M03 — Student Information

**Phase:** P2 · **Tier:** MVP · **Depends on:** M01, M02
**ADRs:** 002, 011, 012, 017, 018 · **Risks:** R-7, R-20

> Pehla real module. Iska kaam feature dene se zyada **pattern prove karna** hai — list, form, import, documents, API. Baaki 25 modules isi shape ko copy karenge.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M03-01 | ☑ | Build | Student + Guardian + Enrollment services and contracts; `StudentAdmitted` event | 8 | M01-04 |
| M03-02 | ⚠ | UI | Student list — filters (class, section, status, category), search, column visibility, export — **list with photographs, search, class/status filters, pagination, edit/delete done; column visibility and export pending** | 5 | M02-07 |
| M03-03 | ⚠ | UI | **Admission form** — multi-step, autosave, resume, dirty-state guard — ****UI only — nothing is saved.** 8 steps, full CBSE/ICSE field set incl. UDISE+/APAAR/PEN, statutory flags, photographs and 15-document checklist, verified at 360/768/1280. No model, migration, service, validation, upload or submit. Needs SME sign-off on the field set (ADR-015) before the backend is built** | 13 | M02-04, M03-01 |
| M03-04 | ☐ | UI | Student profile view — tabs (profile, guardians, documents, enrollment history, timeline) | 8 | M03-02 |
| M03-05 | ☐ | UI | Student edit + status transitions (state machine, not a lookup) | 5 | M03-04 |
| M03-06 | ☑ | Build | Student documents — private disk, signed URLs, type + expiry, versioned (F-11) | 8 | M01-20 |
| M03-07 | ☐ | UI | Document vault screen — upload, preview, replace, expiry reminders | 5 | M03-06 |
| M03-08 | ☐ | Build | Categories, groups, houses — lookup-backed where vocabulary, tables where entity (ADR-017) | 3 | M01-18 |
| M03-09 | ☐ | Build | **Bulk import** — upload → validate → preview → commit, chunked and resumable (F-08) | 13 | M01-15 |
| M03-10 | ☐ | UI | Bulk import screen with row-level error preview | 8 | M03-09 |
| M03-11 | ☑ | Build | Admission number via `DocumentNumberService` (ADR-010) | 2 | M01-16 |
| M03-12 | ☐ | API | `/api/v1/students` — list, show, create, update, documents (ADR-002) | 8 | M03-01, M01-12 |
| M03-13 | ☐ | Build | **Onboarding seed tooling** — school setup wizard: school, board, session, classes, sections, subjects, staff, students | 13 | M03-09 |
| M03-14 | ☐ | Test | Feature tests on both surfaces + scoping tests + Livewire component tests | 8 | M03-12 |
| M03-15 | ☐ | UI | Responsive pass — every Student screen at 360 / 768 / 1280 (ADR-018) | 5 | M03-10 |
| M03-16 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 3 | M03-15 |

**Exit gate**

> Ek real school clerk naye UI se student admit kar de aur record + guardian + enrollment sahi bane — **phone par bhi**. Wahi admission `POST /api/v1/students` se bhi ho aur **bilkul wahi record** bane. `DataTable` aur form kit bina modification ke reuse hue hon.

---

## M04 — Academics & Timetable

**Phase:** P3 · **Tier:** MVP · **Depends on:** M03
**ADRs:** 005, 011, 018 · **Risks:** R-9

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M04-01 | ☑ | Build | Class, section, stream CRUD; class-section assignment | 5 | M01-04 |
| M04-02 | ⚠ | Build | Subject master + `class_subject`; optional subjects; **board subject codes and group membership** (ADR-019) — **subject master with theory / practical / both, scholastic vs co-scholastic, electives, a per-subject marks scheme and a per-class override are done; board subject codes and subject groups wait on the board profile (M01-05)** | 8 | M01-05 |
| M04-03 | ☐ | Build | Class teacher and subject teacher assignment | 5 | M04-01 |
| M04-04 | ☐ | Build | Class rooms, periods, period times | 3 | M04-01 |
| M04-05 | ☐ | Spec | **School week and bell timings** — working days, short days, break and assembly slots | 3 | — |
| M04-06 | ☐ | Build | School week + bell timing configuration, read by attendance and homework | 5 | M04-05 |
| M04-07 | ☐ | Build | Timetable inputs — periods per subject per week; teacher capability, daily/weekly ceiling, unavailability | 8 | M04-03 |
| M04-08 | ☐ | UI | **Class routine builder** — drag/assign with teacher and room clash detection | 13 | M04-07 |
| M04-09 | ☐ | Build | **Timetable effective-from** — a changed routine supersedes, never overwrites (ADR-011) | 5 | M04-08 |
| M04-10 | ☐ | UI | Timetable views — class-wise, teacher-wise, student-wise (matrix screens: horizontal scroll + pinned column) | 8 | M04-09 |
| M04-11 | ☐ | Build | **Routine print** — class-wise and teacher-wise PDF (ADR-005) | 5 | M04-10 |
| M04-12 | ☐ | Build | Timetable auto-generator — constraint-based draft with manual override (F-07) | 13 | M04-08 |
| M04-13 | ☐ | API | `/api/v1` — routine read (class, teacher, student) | 3 | M04-10 |
| M04-14 | ☐ | Test | Clash-detection test matrix + effective-from regression | 5 | M04-09 |
| M04-15 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 5 | M04-10 |
| M04-16 | ⚠ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) — **`docs/help/subjects.md` written; timetable and class-teacher screens still to come** | 2 | M04-15 |
| M04-17 | ☑ | UI | **Subject master screen** — list, add / edit, class assignment and the per-class marks override, at 360 / 768 / 1280 | 5 | M04-02 |

**Exit gate**

> Ek poora class routine clash-free ban jaaye, print ho, aur uska ek naya version banane par purane period ka historical record na badle.

---

## M05 — Attendance

**Phase:** P3 · **Tier:** MVP · **Depends on:** M03, M04
**ADRs:** 002, 007, 018 · **Risks:** R-9, R-10

> Sabse zyada use hone wala screen. Roz subah 9 baje har teacher ek saath. Speed aur payload dono SLO hain.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M05-01 | ☐ | Build | Attendance schema + `AttendanceService`; `AttendanceMarked` event | 8 | M00-19 |
| M05-02 | ☐ | UI | **Daily attendance grid** — keyboard-first, mark-all-present default, one bulk save action, payload under budget (ADR-007, §8.2) | 13 | M05-01, M02-07 |
| M05-03 | ☐ | Build | Offline-tolerant draft — a lost connection must not lose a marked section | 5 | M05-02 |
| M05-04 | ☐ | Build | Staff attendance | 5 | M05-01 |
| M05-05 | ☐ | Build | Subject-wise attendance (needs the timetable) | 8 | M04-09, M05-01 |
| M05-06 | ☐ | Build | Attendance bulk import, chunked and idempotent | 5 | M03-09 |
| M05-07 | ☐ | Build | Biometric device sync — idempotent ingestion, replay-safe | 8 | M05-04 |
| M05-08 | ☐ | Build | **Absent notification job** — idempotent, consent-checked, `notify` queue (R-10) | 5 | M01-15 |
| M05-09 | ☐ | UI | Attendance reports — class/section/date range, defaulter list, monthly register (matrix screen) | 8 | M05-02 |
| M05-10 | ☐ | Build | Server-side attendance export (queued above 5,000 rows) | 3 | M05-09 |
| M05-11 | ☐ | Build | `rpt_attendance_monthly` summary table + incremental refresh + nightly rebuild (§8.5) | 8 | M05-01 |
| M05-12 | ☐ | Build | Gate attendance → instant parent alert (RFID/QR) (F-05) | 8 | M05-08 |
| M05-13 | ☐ | API | `/api/v1` — attendance mark and read (teacher app's core endpoint) | 5 | M05-01 |
| M05-14 | ☐ | Test | Payload + latency test — full section save under SLO; 40×8 grid request-count check (R-9) | 5 | M05-02 |
| M05-15 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 5 | M05-09 |
| M05-16 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 3 | M05-15 |

**Exit gate**

> Teachers **ek poora hafta** sirf naye panel se attendance mark karein — zero data loss, SLO targets par, Livewire payload budget ke andar. Duplicate absent notification ka ek bhi case na aaye.

---

## M06 — Homework & Lesson

**Phase:** P3 · **Tier:** MVP · **Depends on:** M04
**ADRs:** 002, 018

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M06-01 | ☐ | Build | Homework assign / submit / evaluate; attachments on private disk | 8 | M01-20, M04-03 |
| M06-02 | ☐ | UI | Teacher homework screens — assign, list, evaluate | 8 | M06-01 |
| M06-03 | ☐ | UI | Student/parent homework view + submission | 5 | M06-01 |
| M06-04 | ☐ | Build | Lesson planner — syllabus, unit, period mapping against the routine | 8 | M04-09 |
| M06-05 | ☐ | Build | Study materials library — upload, class/subject scoping, signed URLs | 5 | M01-20 |
| M06-06 | ☐ | API | `/api/v1` — homework list, detail, submit | 3 | M06-01 |
| M06-07 | ☐ | Test | Feature tests both surfaces + responsive pass | 5 | M06-06 |
| M06-08 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M06-07 |

**Exit gate**

> Ek teacher homework assign kare, student phone se submit kare, teacher evaluate kare — teenon steps 360px par usable hon.

---

## M07 — Session Rollover

**Phase:** P3 → P4 · **Tier:** MVP · **Depends on:** M03, M04, M05 (fee carry-forward needs M08)
**ADRs:** 009, 011, 012 · **Risks:** R-14

> Saal ka sabse risky din — ek raat mein har student, har ledger aur har class ka state badalta hai. **Dry-run pehle, hamesha.**

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M07-01 | ☐ | Spec | Promotion criteria and detention rules; SME sign-off (ADR-015) | 5 | M00-18 |
| M07-02 | ☐ | Build | **Dry-run preview engine** — who promotes, who is detained, whose dues carry | 8 | M07-01 |
| M07-03 | ☐ | UI | Rollover preview + approve screen; execute only after approval | 8 | M07-02 |
| M07-04 | ☐ | Build | Enrollment rollover — a new `Enrollment` row per student per session, chunked in a transaction | 8 | M07-02 |
| M07-05 | ☐ | Build | **Immutable snapshot** of the closed session — fee ledger, marks, attendance summary | 8 | M07-04 |
| M07-06 | ☐ | Build | **Opening balances as ledger entries** with aging — never a column copy (ADR-009) | 8 | M08-03 |
| M07-07 | ☐ | Build | Staff assignment and salary template rollover | 5 | M07-04 |
| M07-08 | ☐ | Build | Library, inventory, transport, dormitory year cutoff hooks | 5 | M07-04 |
| M07-09 | ☐ | Build | **Session close** — deny writes on a closed session's financial and exam data; `session.reopen` ability, audited | 8 | M07-05 |
| M07-10 | ☐ | Ops | Rollover runbook + staging rehearsal with measured duration | 5 | M07-09 |
| M07-11 | ☐ | Test | Full rollover rehearsal on staging with production-scale data (R-14) | 8 | M07-10 |
| M07-12 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M07-11 |

**Exit gate**

> Session rollover ka ek full rehearsal staging par pass ho: dry-run preview approve hua, execute chala, closed session par write deny ho, aur opening balances ledger entries ke roop mein aayen — silent column copy ke roop mein nahi.

---

## M08 — Fees Collection

**Phase:** P4 · **Tier:** MVP · **Depends on:** M03
**ADRs:** 009, 010, 011, 013 · **Risks:** R-3, R-11, R-12

> ⚠️ **Sabse zyada risk wala module.** Yahan galat calculation ka matlab hai parent ko galat bill.
> **M08-01 ke bina koding shuru nahi** — accountant ka written sign-off pehla task hai, aakhri nahi.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M08-01 | ☐ | Spec | **Fee rules finalised + accountant's written sign-off** — discount stacking, fine, carry-forward, advance, waive-off, partial allocation (ADR-015, R-3) | 8 | M00-17 |
| M08-02 | ☐ | Build | Fee groups, types, structure **versions** (effective-dated), assignment to students (ADR-011) | 13 | M08-01 |
| M08-03 | ☐ | Build | **Append-only ledger** — charge, payment, discount, fine, waiver, adjustment, reversal (§6.3) | 13 | M08-02 |
| M08-04 | ☐ | Build | Model-level `updating`/`deleting` guards **+ production DB grants** on ledger tables (ADR-009) | 5 | M08-03 |
| M08-05 | ☐ | Build | Derived balance + cache, invalidated on `FeePaymentRecorded` | 8 | M08-03 |
| M08-06 | ☐ | Build | **`FeeCalculationService`** — the single source of truth, full unit coverage | 13 | M08-01, M08-03 |
| M08-07 | ☐ | Build | Discount, fine (per-day accrual), waive-off, advance payment, carry-forward | 13 | M08-06 |
| M08-08 | ☐ | UI | **Fee collect screen** — student search → dues → partial/full → mode → confirm, each step server-validated | 13 | M08-06 |
| M08-09 | ☐ | Build | Receipt number via `DocumentNumberService` inside the collect transaction (ADR-010) | 3 | M01-16 |
| M08-10 | ☐ | Build | **Receipt PDF** — numbered, byte-identical on reprint (ADR-005) | 8 | M08-09 |
| M08-11 | ☐ | Build | Receipt cancellation as a reversal entry + replacement receipt | 5 | M08-10 |
| M08-12 | ☐ | UI | Due list and **defaulter list with aging buckets** (F-03) | 8 | M08-05 |
| M08-13 | ☐ | Build | `rpt_fee_ledger_daily` + `rpt_defaulter_aging` with `refreshed_at` (§8.5) | 8 | M08-05 |
| M08-14 | ☐ | Build | Fee reminders — staged, idempotent, consent-checked (F-02) | 5 | M01-15 |
| M08-15 | ☐ | Build | Immutable audit log on every money-mutating action | 5 | M01-21 |
| M08-16 | ☐ | API | `/api/v1` — dues read, receipt list, payment initiate (parent app's core) | 8 | M08-06 |
| M08-17 | ☐ | Test | **50 real fee scenarios verified with the accountant — zero rupee mismatch** (R-3) | 13 | M08-08 |
| M08-18 | ☐ | Test | Master-data regression — edit the fee master, regenerate last month's receipt, **amount must not change** (R-12) | 5 | M08-10 |
| M08-19 | ☐ | Test | Load test — 120 concurrent collection sessions at SLO (§8.2) | 5 | M08-08 |
| M08-20 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 5 | M08-12 |
| M08-21 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 3 | M08-20 |

**Exit gate**

> 50 real fee scenarios accountant ke saath verified — **zero rupee mismatch**. Fee master edit karke pichle mahine ka receipt regenerate karo, **amount na badle**. 20 parallel collect par 20 unique receipt numbers. Load test SLO par pass.

---

## M09 — Payment Gateway

**Phase:** P4 · **Tier:** MVP · **Depends on:** M08
**ADRs:** 009, 010 · **Risks:** R-13 · **Blocked on:** Q-7

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M09-01 | ☐ | Build | Razorpay integration — order create, checkout handoff, status polling fallback | 8 | M08-16 |
| M09-02 | ☐ | Build | **Idempotent webhook handler** — signature verification, replay window, `money` queue (R-13) | 8 | M09-01 |
| M09-03 | ☐ | Build | Gateway transaction → ledger posting as an event listener, idempotent | 5 | M09-02 |
| M09-04 | ☐ | Build | Reconciliation job — gateway settlement vs ledger, daily, with a mismatch alert | 8 | M09-03 |
| M09-05 | ☐ | UI | Payment status screens — pending, success, failed, and the "paid but not posted" case | 5 | M09-01 |
| M09-06 | ☐ | Build | **UPI + auto-reconciliation** — per-student VPA / dynamic QR, auto-post on receipt (F-01) | 13 | M09-04 |
| M09-07 | ☐ | UI | Gateway settings, keys in the secret store, sandbox toggle | 3 | M09-01 |
| M09-08 | ☐ | Test | **Replay one webhook 5 times → exactly one credit** (R-13) | 5 | M09-02 |
| M09-09 | ☐ | Test | Failure-path tests — timeout, duplicate order, amount mismatch, out-of-order callbacks | 5 | M09-02 |
| M09-10 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M09-09 |

**Exit gate**

> Ek webhook 5 baar replay karo — **ek hi credit lage**. Reconciliation job ek deliberate mismatch par alert kare. Ek phantom payment (gateway success, app timeout) reconciliation se recover ho jaaye.

---

## M10 — Accounts

**Phase:** P4 · **Tier:** MVP · **Depends on:** M08
**ADRs:** 008, 009

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M10-01 | ☐ | Spec | Chart of accounts structure with the accountant; income/expense head mapping | 5 | — |
| M10-02 | ☐ | Build | Chart of accounts, income and expense heads, bank accounts | 8 | M10-01 |
| M10-03 | ☐ | Build | Vouchers — income, expense, transfer; append-only with reversal (ADR-009) | 8 | M10-02 |
| M10-04 | ☐ | Build | **Fee → accounts posting via event listener**, idempotent, no direct model access (ADR-008) | 8 | M08-03 |
| M10-05 | ☐ | UI | Voucher entry and ledger browse screens | 8 | M10-03 |
| M10-06 | ☐ | UI | Profit & loss, day book, bank book, head-wise summary | 8 | M10-03 |
| M10-07 | ☐ | Build | Server-side export for all account reports | 3 | M10-06 |
| M10-08 | ☐ | API | `/api/v1` — account summary read | 3 | M10-06 |
| M10-09 | ☐ | Test | Reconciliation test — fee collection total equals posted income for a date range | 5 | M10-04 |
| M10-10 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 3 | M10-06 |
| M10-11 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M10-10 |

**Exit gate**

> Ek mahine ka fee collection aur accounts ka income head **exactly** match kare, aur ye ek automated test ho — manual tally nahi.

> ### ★ MVP go-live gate — M00 … M10
>
> Students, academics, attendance, homework, session rollover, fees, gateway aur accounts live ja sakte hain. Go-live se pehle **M28 ka security review aur load-test subset** chalao (plan §10.2).

---

## M11 — Examination

**Phase:** P5 · **Depends on:** M04, M07
**ADRs:** 011, 015, 019 · **Risks:** R-9, R-21 · **Blocked on:** Q-20

> ⚠️ Academic calendar ke hisab se time karo — exam season ke beech mein release mat karna (R-6).

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M11-01 | ☐ | Spec | **Exam and grading spec finalised** with the exam controller — **circular reference per number** (ADR-019, R-21) | 8 | M00-18 |
| M11-02 | ☐ | Build | Exam types, exam setup, term structure driven by the board profile | 8 | M11-01, M01-05 |
| M11-03 | ☐ | Build | Exam schedule with clash detection; seat plan | 8 | M11-02 |
| M11-04 | ☐ | Build | Exam attendance | 3 | M11-03 |
| M11-05 | ☐ | Build | **Versioned grade scale + assessment components** from the board profile (ADR-011, ADR-019) | 8 | M11-01 |
| M11-06 | ☐ | UI | **Marks register fast-entry grid** — keyboard nav, per-subject validation, **autosave per row** (never per cell), resume (ADR-007) | 13 | M11-05, M02-07 |
| M11-07 | ☐ | Build | Marks entry lock per class/section/exam; marks change log | 5 | M11-06 |
| M11-08 | ☐ | UI | Exam schedule and seat plan screens (matrix: horizontal scroll + pinned column) | 5 | M11-03 |
| M11-09 | ☐ | API | `/api/v1` — exam schedule read | 3 | M11-03 |
| M11-10 | ☐ | Test | Marks grid payload + latency test — 40 students × 8 subjects under SLO (R-9) | 5 | M11-06 |
| M11-11 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 5 | M11-08 |
| M11-12 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 3 | M11-11 |

**Exit gate**

> Ek poore term ke marks enter ho jaayen — grid SLO par, autosave se koi entry na khoye, aur lock ke baad koi silent edit possible na ho.

---

## M12 — Results & Marksheets

**Phase:** P5 · **Depends on:** M11
**ADRs:** 005, 011, 019 · **Risks:** R-12, R-16, R-21

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M12-01 | ☐ | Build | **Result calculation engine — board-profile driven** (`if (board == …)` banned): grade boundaries, internal/external weightage, counted-vs-not-counted subjects, best-of-N, optional subjects, absent handling, rank ties, attendance eligibility (ADR-019) | 13 | M11-05 |
| M12-02 | ☐ | Test | Result engine unit coverage — **one full-term fixture per board** | 8 | M12-01 |
| M12-03 | ☐ | Build | Result store, merit list, staged/embargoed publish | 8 | M12-01 |
| M12-04 | ☐ | Build | **Marksheet PDF — board-wise template variants**, not one template with flags (ADR-005, ADR-019) | 13 | M12-03 |
| M12-05 | ☐ | Build | Consolidated marksheet, tabulation sheet, progress card | 8 | M12-04 |
| M12-06 | ☐ | UI | **Report card template designer** — drag-drop, no hardcoded layouts (F-06) | 13 | M12-04 |
| M12-07 | ☐ | Build | Bulk print on the `reports` queue → file → signed download link | 5 | M12-05 |
| M12-08 | ☐ | Build | `rpt_exam_results` summary table (§8.5) | 5 | M12-03 |
| M12-09 | ☐ | API | `/api/v1` — result read, marksheet download (parent app) | 5 | M12-03 |
| M12-10 | ☐ | Test | **Regenerate-identical test** — new grade scale / board profile version, old marksheet unchanged (R-12) | 5 | M12-04 |
| M12-11 | ☐ | Test | Load test — 800 concurrent parents at result publish (§8.2, Q-11) | 5 | M12-09 |
| M12-12 | ☐ | Test | Field-by-field verification with the exam controller against the school's board (G-11) | 8 | M12-05 |
| M12-13 | ☐ | UI | Responsive pass at 360 / 768 / 1280 | 5 | M12-06 |
| M12-14 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 3 | M12-13 |

**Exit gate**

> Ek poore term ka result generate ho aur exam controller **school ke board ke against** field-by-field verify kare. Board profile ka naya version banao, purani marksheet regenerate karo — **output na badle**. Result engine mein board ka naam kahin branch na kare — grep clean. 800-parent load test SLO par pass.

---

## M13 — Online Exam

**Phase:** P5 · **Depends on:** M11

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M13-01 | ☐ | Build | Question bank — subject, topic, difficulty level, tagging | 8 | M04-02 |
| M13-02 | ☐ | Build | MCQ authoring + import | 5 | M13-01 |
| M13-03 | ☐ | Build | Online exam setup, assignment to class/section, window and duration | 5 | M13-01 |
| M13-04 | ☐ | UI | **Timed attempt runner** — resume-safe, autosave per answer, clock authoritative on the server | 13 | M13-03 |
| M13-05 | ☐ | Build | Auto-marking + result feed into M12 | 5 | M13-04 |
| M13-06 | ☐ | API | `/api/v1` — attempt lifecycle for a future mobile client | 5 | M13-04 |
| M13-07 | ☐ | Test | Attempt integrity tests — refresh, disconnect, double submit, expiry | 5 | M13-04 |
| M13-08 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M13-07 |

**Exit gate**

> Ek class ka online exam chale, ek student ka browser beech mein band ho aur resume par uska time aur answers sahi hon.

---

## M14 — Certificates & Print

**Phase:** P5 · **Depends on:** M03, M12
**ADRs:** 005, 010, 019 · **Risks:** R-21

> ⚠️ TC ek **legal document** hai aur uska format board prescribe karta hai.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M14-01 | ☐ | Spec | TC, bonafide and character certificate content and format per board (ADR-019) | 5 | M11-01 |
| M14-02 | ☐ | Build | **Transfer Certificate** — board-wise template, numbered via `DocumentNumberService`, immutable once issued | 8 | M14-01, M01-16 |
| M14-03 | ☐ | Build | TC issue workflow — eligibility, dues clearance check, approval, reprint audit | 8 | M14-02 |
| M14-04 | ☐ | Build | Bonafide and character certificates | 5 | M14-01 |
| M14-05 | ☐ | Build | Student and staff ID cards — template + bulk batch print | 8 | M03-06 |
| M14-06 | ☐ | Build | Bulk print jobs on the `reports` queue with signed download links | 5 | M12-07 |
| M14-07 | ☐ | Test | Reissue test — a TC regenerated a year later is byte-identical | 3 | M14-02 |
| M14-08 | ☐ | UI | Certificate screens + responsive pass | 5 | M14-04 |
| M14-09 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M14-08 |

**Exit gate**

> Ek TC issue ho, dues check enforce ho, aur ek saal baad regenerate karne par wo **bilkul wahi** document de.

---

## M15 — HR & Staff

**Phase:** P6 · **Depends on:** M01

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M15-01 | ☑ | Build | Designation, department, staff master + profile — **`staff` table shaped to CBSE/CISCE personal-file requirements; designation, department, employment type, qualification and marital status are `lookups` rows, so no separate master screen was needed** | 8 | M01-04 |
| M15-02 | ⚠ | Build | Staff documents on the private disk with expiry reminders — **`staff_documents` with `issued_on`/`expires_on`, an 19-type CBSE checklist, expiry shown on the record; the scheduled reminder job is pending (needs M01-15 queues)** | 5 | M01-20 |
| M15-03 | ⚠ | UI | Staff list, profile, edit; `StaffJoined` event — **directory with filters, six-step add/edit, delete, photographs; the standalone profile view and the `StaffJoined` event are pending** | 8 | M15-01 |
| M15-04 | ☐ | Build | Staff attendance link into M05 via contract, not direct model access | 3 | M05-04 |
| M15-05 | ☐ | Build | Staff bulk import with preview | 5 | M03-09 |
| M15-06 | ☐ | API | `/api/v1` — staff read | 3 | M15-01 |
| M15-07 | ☑ | UI | Responsive pass at 360 / 768 / 1280 — **directory stacks to cards below 768 and pins code + name on a tablet; six-step form fits 360; screenshots in `tests/Browser/screenshots/`** | 3 | M15-03 |
| M15-08 | ☑ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) — **`docs/help/staff.md`** | 2 | M15-07 |
| M15-09 | ☑ | Build | **Role table** (ADR-004) — `roles` + `users.role_id` + `staff.role_id`; 21 system roles including student and parent; the first account becomes super admin at migration | 5 | M01-03 |
| M15-10 | ☑ | UI | Role master — add, rename, delete; built-in roles are rename-only and a role in use cannot be deleted | 3 | M15-09 |

**Exit gate** — Staff master complete, documents private + signed, expiry reminders firing.

---

## M16 — Payroll

**Phase:** P6 · **Depends on:** M15, M17
**ADRs:** 009, 010, 011 · **Risks:** R-3

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M16-01 | ☐ | Spec | Salary structure, earnings, deductions, statutory rules; accountant sign-off (ADR-015) | 8 | — |
| M16-02 | ☐ | Build | **Effective-dated salary templates** (ADR-011) | 8 | M16-01 |
| M16-03 | ☐ | Build | Earnings and deductions, hourly rate, attendance/leave linkage | 8 | M16-02, M17-03 |
| M16-04 | ☐ | Build | **Payroll generate** — transactional, append-only, reversal on correction (ADR-009) | 13 | M16-03 |
| M16-05 | ☐ | Build | Payslip PDF, numbered (ADR-005, ADR-010) | 5 | M16-04 |
| M16-06 | ☐ | UI | Payroll run screen — preview → approve → generate | 8 | M16-04 |
| M16-07 | ☐ | Build | Payroll → accounts posting via event listener, idempotent | 5 | M10-04 |
| M16-08 | ☐ | Test | **One full month verified with the accountant — zero mismatch** | 8 | M16-06 |
| M16-09 | ☐ | UI | Responsive pass | 3 | M16-06 |
| M16-10 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M16-09 |

**Exit gate** — Ek poora mahina accountant ke saath verified, zero mismatch; payroll rows append-only.

---

## M17 — Leave

**Phase:** P6 · **Depends on:** M15

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M17-01 | ☐ | Spec | Leave types, allocation, accrual, deduction rules; SME sign-off | 5 | — |
| M17-02 | ☐ | Build | Leave types + allocation per staff per session | 5 | M17-01 |
| M17-03 | ☐ | Build | Leave request + approval workflow with balance enforcement | 8 | M17-02 |
| M17-04 | ☐ | Build | Student leave application | 5 | M17-03 |
| M17-05 | ☐ | UI | Leave screens — apply, approve queue, balance view | 8 | M17-03 |
| M17-06 | ☐ | API | `/api/v1` — leave apply and status | 3 | M17-03 |
| M17-07 | ☐ | UI | Responsive pass | 3 | M17-05 |
| M17-08 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M17-07 |

**Exit gate** — Ek leave request apply → approve → balance deduct → payroll mein reflect (M16-03) end to end chale.

---

## M18 — Library

**Phase:** P6 · **Depends on:** M03, M15
**ADRs:** 009, 010

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M18-01 | ☐ | Build | Books, categories, copies, members (student + staff) | 8 | — |
| M18-02 | ☐ | Build | Issue / return with due date; availability enforcement | 8 | M18-01 |
| M18-03 | ☐ | Build | Library fine — **posted as ledger entries**, never a mutable column (ADR-009) | 5 | M08-03 |
| M18-04 | ☐ | Build | E-library — documents on private disk with signed URLs | 5 | M01-20 |
| M18-05 | ☐ | UI | Librarian screens — catalogue, issue/return counter, overdue list | 8 | M18-02 |
| M18-06 | ☐ | Build | Book search on InnoDB `FULLTEXT` | 3 | M18-01 |
| M18-07 | ☐ | API | `/api/v1` — catalogue search, my issues | 3 | M18-02 |
| M18-08 | ☐ | UI | Responsive pass | 3 | M18-05 |
| M18-09 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M18-08 |

**Exit gate** — Issue → overdue → fine → fine ledger mein posted, aur wo fee dues ke saath dikhe.

---

## M19 — Inventory

**Phase:** P6 · **Depends on:** M10

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M19-01 | ☐ | Build | Items, categories, units, stores, suppliers | 8 | — |
| M19-02 | ☐ | Build | Purchase, issue, sell, return — **stock movements append-only**, stock derived | 13 | M19-01 |
| M19-03 | ☐ | Build | Inventory → accounts posting via event listener | 5 | M10-04 |
| M19-04 | ☐ | UI | Stock screens — movement entry, stock register, low-stock list | 8 | M19-02 |
| M19-05 | ☐ | Test | Stock reconciliation test — movements sum equals reported stock | 3 | M19-02 |
| M19-06 | ☐ | UI | Responsive pass | 3 | M19-04 |
| M19-07 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M19-06 |

**Exit gate** — Stock ledger se derive ho, aur ek reconciliation test us equality ko lock kare.

---

## M20 — Transport

**Phase:** P6 · **Depends on:** M03

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M20-01 | ☐ | Build | Routes, stops, vehicles, drivers | 8 | — |
| M20-02 | ☐ | Build | **Vehicle documents with expiry alerts** (insurance, fitness, permit, PUC) | 5 | M01-20 |
| M20-03 | ☐ | Build | Student route allotment + transport fee link into M08 via contract | 8 | M08-02 |
| M20-04 | ☐ | UI | Transport screens — route builder, allotment, driver's student list | 8 | M20-03 |
| M20-05 | ☐ | Build | Transport live tracking (F-09) | 13 | M20-01 |
| M20-06 | ☐ | API | `/api/v1` — route read for the parent app | 3 | M20-03 |
| M20-07 | ☐ | UI | Responsive pass — driver screen is phone-first | 3 | M20-04 |
| M20-08 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M20-07 |

**Exit gate** — Route allotment se transport fee automatically assign ho, aur vehicle document expiry ka alert actually aaye.

---

## M21 — Dormitory

**Phase:** P6 · **Depends on:** M03

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M21-01 | ☐ | Build | Dormitories, room types, rooms, beds | 5 | — |
| M21-02 | ☐ | Build | Allotment with **capacity enforcement** at the database and service level | 5 | M21-01 |
| M21-03 | ☐ | Build | Hostel fee link into M08 via contract | 3 | M08-02 |
| M21-04 | ☐ | UI | Dormitory screens — occupancy view, allotment, vacate | 5 | M21-02 |
| M21-05 | ☐ | UI | Responsive pass | 2 | M21-04 |
| M21-06 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M21-05 |

**Exit gate** — Over-allotment possible hi na ho (concurrent allotment test ke saath).

---

## M22 — System & Settings

**Phase:** P6 (some in P1) · **Depends on:** M01
**ADRs:** 004, 013, 019

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M22-01 | ☑ | UI | School settings — profile, logo, letterhead, affiliation, **board selection** (ADR-019) | 5 | M01-05 |
| M22-02 | ⚠ | UI | Academic session management — create, set current, close, reopen (audited) — **create, edit, set default and per-user switching done; close/reopen arrives with M07 session lock** | 5 | M07-09 |
| M22-03 | ☐ | UI | **Roles & permissions UI** — named abilities, role builder, ability catalogue browse | 8 | M01-09 |
| M22-04 | ☐ | UI | Lookup management — per-school vocabulary additions, retire not delete (ADR-017) | 5 | M01-18 |
| M22-05 | ☐ | UI | Feature flag admin — flags, cohorts, kill switch (ADR-013) | 5 | M01-19 |
| M22-06 | ☐ | UI | User logs / access control / active session list | 5 | M01-21 |
| M22-07 | ☐ | Build | **2FA for admin, accountant and principal roles** (F-15) | 8 | M01-08 |
| M22-08 | ☐ | UI | Language management (i18n source strings) | 3 | M02-12 |
| M22-09 | ☐ | Build | **UDISE+ / APAAR export** (F-14) | 5 | M03-01 |
| M22-10 | ☐ | Build | **Board data exports** — registration / candidate list in the board's format (F-17, Q-21) | 8 | M11-02 |
| M22-11 | ☐ | UI | Responsive pass | 3 | M22-06 |
| M22-12 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M22-11 |

**Exit gate** — Ek naya role banao, usse ek ability do, aur wo ability screen, API aur console teenon par consistently enforce ho.

---

## M23 — Communication

**Phase:** P7 · **Depends on:** M03, M15
**Risks:** R-10, R-17

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M23-01 | ☐ | Build | **Notification service** — MSG91 + WhatsApp + email, `notify` queue, **idempotency key per (recipient, template, reference)** (R-10) | 13 | M01-15 |
| M23-02 | ☐ | Build | **Consent + opt-out** capture and enforcement; DLT template registry (§8.9) | 8 | M23-01 |
| M23-03 | ☐ | Build | Message templates with variables and per-channel variants | 5 | M23-01 |
| M23-04 | ☐ | UI | Targeted send — audience builder with **preview + recipient count before send** | 8 | M23-03 |
| M23-05 | ☐ | UI | Notice board — publish, target by role/class, expiry | 5 | M23-04 |
| M23-06 | ☐ | Build | Complaints, visitors, phone log, postal, admission query | 8 | — |
| M23-07 | ☐ | UI | Front-desk screens for the above | 8 | M23-06 |
| M23-08 | ☐ | Build | **At-risk student early warning** — attendance + marks + fee default (F-10) | 8 | M12-08 |
| M23-09 | ☐ | API | `/api/v1` — notices read, push token registration | 5 | M23-05 |
| M23-10 | ☐ | Test | Idempotency test — the same reminder job run 5 times sends exactly once (R-10) | 5 | M23-01 |
| M23-11 | ☐ | UI | Responsive pass | 3 | M23-07 |
| M23-12 | ☐ | Build | **Question log** — teacher questions and their resolutions, tagged by module + screen; the assistant's corpus and its future eval set (ADR-020) | 3 | M23-11 |
| M23-13 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M23-11 |

**Exit gate** — Duplicate notification ka koi case na aaye (idempotency verified), aur opt-out ke baad ek bhi message na jaaye.

---

## M24 — Chat

**Phase:** P7 · **Depends on:** M23

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M24-01 | ☐ | Infra | Laravel Reverb + Echo, private channel authorization | 5 | M01-08 |
| M24-02 | ☐ | Build | 1-to-1 and group conversations, membership rules by role | 8 | M24-01 |
| M24-03 | ☐ | UI | Chat screen — Livewire + Echo, unread state, attachments | 13 | M24-02 |
| M24-04 | ☐ | Build | Moderation and retention policy hooks (§8.9) | 5 | M24-02 |
| M24-05 | ☐ | Test | Channel authorization test — a parent cannot join another class's group | 3 | M24-02 |
| M24-06 | ☐ | UI | Responsive pass — chat is phone-first | 3 | M24-03 |
| M24-07 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M24-06 |

**Exit gate** — Do users realtime baat karein, aur ek unauthorized user private channel par subscribe na kar sake.

---

## M25 — Parent & Student Portals

**Phase:** P7 · **Depends on:** M05, M08, M12, M23
**ADRs:** 018 · **Risks:** R-7, R-16

> Mobile-first. Ek parent apne **sirf apne** bachchon ka data dekhe — IDOR yahan sabse likely bug hai.

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M25-01 | ☐ | Build | Parent ↔ student linkage, multi-child switching, row-level authorization | 8 | M03-01 |
| M25-02 | ☐ | UI | Parent home — children, dues, attendance %, recent notices | 8 | M25-01 |
| M25-03 | ☐ | UI | Attendance, marks, homework, fees, notices views | 13 | M25-02 |
| M25-04 | ☐ | UI | **Online payment from the portal** with receipt download | 8 | M09-01 |
| M25-05 | ☐ | Build | **Installable PWA** — manifest, service worker, offline shell (F-04) | 8 | M25-02 |
| M25-06 | ☐ | UI | Student portal — homework, results, attendance, notices | 8 | M25-03 |
| M25-07 | ☐ | UI | **Role-wise dashboards** — widget-based, per role (F-12) | 13 | M25-02 |
| M25-08 | ☐ | Test | **IDOR test suite** — every portal route probed with another parent's ids (R-7) | 8 | M25-03 |
| M25-09 | ☐ | Test | Real-device check on a mid-range Android phone | 3 | M25-05 |
| M25-10 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M25-09 |

**Exit gate**

> Parent portal ek real parent ke phone par install hokar kaam kare, aur IDOR suite green ho — ek parent doosre ke bachche ka ek bhi record na dekh paaye.

---

## M26 — Website CMS

**Phase:** P8 · **Depends on:** M02
**ADRs:** 006

> 📅 **Admission season se pehle release karo** (R-6).

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M26-01 | ☐ | Build | Pages, menus, home settings; guest route group with its own layout | 8 | M02-09 |
| M26-02 | ☐ | Build | News, events, gallery, testimonials, courses | 8 | M26-01 |
| M26-03 | ☐ | Build | **SEO** — meta tags, sitemap, structured data, canonical URLs, OG tags | 5 | M26-01 |
| M26-04 | ☐ | Infra | **Full-page cache** on public routes + separate rate limit; no admin component on a public layout (ADR-006) | 5 | M26-01 |
| M26-05 | ☐ | UI | Public templates in the design language, mobile-first | 8 | M26-02 |
| M26-06 | ☐ | Test | **Core Web Vitals pass on mobile** | 5 | M26-05 |
| M26-07 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M26-06 |

**Exit gate** — Public site cached, SEO complete, Core Web Vitals mobile par pass.

---

## M27 — Online Admission

**Phase:** P8 · **Depends on:** M03, M09, M26
**Risks:** R-13, R-16

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M27-01 | ☐ | Spec | Admission process, seat rules, merit criteria; principal sign-off | 5 | — |
| M27-02 | ☐ | Build | **Public application form** — mobile-first, autosave, resume via signed link | 13 | M26-01 |
| M27-03 | ☐ | Build | Document upload including camera capture, private disk | 5 | M01-20 |
| M27-04 | ☐ | Build | **Admission payment** — idempotent, no phantom applications (R-13) | 8 | M09-02 |
| M27-05 | ☐ | Build | Admission windows and seat limits per class | 5 | M27-01 |
| M27-06 | ☐ | Build | Merit list generation | 8 | M27-05 |
| M27-07 | ☐ | Build | **Application → student conversion** — student + guardian + enrollment + fee assignment in one transaction | 13 | M03-01, M08-02 |
| M27-08 | ☐ | UI | Admission admin screens — applications, review, shortlist, convert | 8 | M27-06 |
| M27-09 | ☐ | Test | Load test — admission-open spike (§8.2) | 5 | M27-02 |
| M27-10 | ☐ | Test | End-to-end cycle test — application → payment → merit → conversion | 5 | M27-07 |
| M27-11 | ☐ | Doc | **Help content** — task guides + error explanations for this module's screens, structured front-matter for the future teacher assistant (ADR-020) | 2 | M27-10 |

**Exit gate**

> Ek test admission cycle end-to-end chale, aur converted student ka record **M03 ke admission flow jaisa hi** bane — ek bhi field kam nahi.

---

## M28 — Hardening & Go-Live

**Phase:** P9 · **Depends on:** all shipped modules
**Risks:** R-7, R-16, R-17

| ID | | Type | Task | Pts | Deps |
|---|---|---|---|---|---|
| M28-01 | ☐ | Test | **External security review / pentest** — session + token auth, RBAC, scoping, IDOR on screens **and** API, Livewire component authorization, file access, payment paths | 13 | — |
| M28-02 | ☐ | Build | Remediate all high/critical findings | 13 | M28-01 |
| M28-03 | ☐ | Test | **Full load test** — all three peak scenarios: result publish, fee due date, admission open (§8.2) | 8 | — |
| M28-04 | ☐ | Test | **Responsive audit** — every live screen swept at 360 / 768 / 1280 against the reference (ADR-016, ADR-018) | 8 | — |
| M28-05 | ☐ | Ops | **DR drill at production scale** — binlog PITR, measured RTO/RPO (§8.2) | 8 | — |
| M28-06 | ☐ | Build | **DPDP readiness** — consent live, retention schedule configured, data-subject-request flow working (§8.9, Q-12) | 13 | — |
| M28-07 | ☐ | Ops | Onboarding runbook — school setup end to end | 5 | M03-13 |
| M28-08 | ☐ | Doc | **Training** — role-wise user manuals **assembled from each module's `docs/help/`** (ADR-020, not written from scratch), video walkthroughs, train-the-trainer | 8 | — |
| M28-09 | ☐ | Build | Feature flag cleanup — settled flags removed from nav, route and API together | 5 | — |
| M28-10 | ☐ | Ops | Hypercare plan — 4-week on-call roster, escalation path, daily health review | 3 | — |
| M28-11 | ☐ | Ops | Release + rollback drill on staging (L1 flag → L2 deploy → L3 PITR) (§8.8) | 5 | M28-05 |

**Exit gate**

> Security review ke saare high/critical findings closed; load test SLO par pass; DR drill measured; responsive audit clean; school staff trained aur UAT signed off.

---

## Definition of Done — per module

Ek module `☑` tab hai jab **sab** tick ho (plan §14 ka mirror; wo authoritative hai):

- [ ] Business rules **written** hain aur school SME se **confirmed** (ADR-015)
- [ ] Migrations — InnoDB, utf8mb4, FKs, indexes, `school_id` + `academic_session_id`
- [ ] Backend: models, FormRequests, service/action classes, Gates/Policies
- [ ] **Livewire components thin hain** — logic service mein (ADR-002)
- [ ] **`/api/v1` surface maujood hai aur wahi service call karta hai** (MVP modules ke liye mandatory)
- [ ] Tests: service unit tests + feature tests on critical paths — **screen aur API dono par**
- [ ] Livewire component tests on primary screens
- [ ] **Scoping test** pass (R-7)
- [ ] **Responsive pass** — har screen 360 / 768 / 1280 par review hui, screenshots PR mein (ADR-018)
- [ ] Design tokens respected — hex/radius grep clean, layout reference se match
- [ ] **Board-affected modules profile se chalte hain** — koi board-name branching nahi, har board-derived number ka circular reference `docs/rules/` mein (ADR-019)
- [ ] **Help content likha hua hai** — task guides + error explanations `docs/help/<module>/` mein, structured front-matter ke saath, in-app help drawer se readable (ADR-020)
- [ ] Exports/prints server-side working
- [ ] API documented in OpenAPI
- [ ] Audit log wired (money/marks modules ke liye mandatory)
- [ ] **Module boundaries respected** — Deptrac clean
- [ ] Events published, listeners **idempotent**
- [ ] Observability wired — errors to Sentry, critical failures to alerts
- [ ] SLO check — primary screens at §8.2 targets, **within the Livewire payload budget**
- [ ] **Rollback tested** — flag off restores previous behaviour
- [ ] Files/documents on the private disk, through signed URLs
- [ ] CI green
- [ ] Deployed to staging, **school SME ne UAT sign off kiya**

---

## Blocked-on-decision index

Ye tasks ek open question par khade hain (plan §15). **Guess mat karo — raise karo.**

| Question | What it blocks | Default if unanswered |
|---|---|---|
| **Q-1** — MVP mein exams chahiye? | M11, M12 ka phase | (a) MVP = M00…M10; exams P5 mein |
| **Q-2** — Hosting; managed MySQL par **binlog access**? | M01-23, M28-05 | (a) VPS |
| Q-5 — Initial data kaise aayega? | M03-13 | (a) Seed import tool |
| Q-6 — School ka exam/admission calendar (freeze periods) | M11, M27 ki release timing (R-6) | School se calendar chahiye |
| **Q-7** — Payment gateway | M09 poora | (a) Razorpay only |
| **Q-8** — Gapless receipt numbering legally mandatory? | M08-09, M01-16 | Auditor se confirm |
| Q-9 — Laravel version at kickoff | M01-01 | LTS-track, verify at kickoff |
| Q-11 — Result publish peak concurrency | M12-11 ka target | 800 parents assumed |
| Q-12 — Data retention periods | M28-06 | Financial 8 yrs, academic permanent — confirm |
| **Q-13** — P6 parallel chalega? | M15…M22 ki timeline | (a) +2 dev |
| Q-14 — SME ka committed time | **M00-17, M00-18, M08-01, M11-01, M16-01 — sab** (R-1, R-4) | 0.3 FTE, kickoff par commit |
| Q-15 — API surface kitni? | Har `API` task | (a) Har MVP module par |
| Q-16 — Session policy / idle logout | M01-08 | Idle 60 min, accountant 20 min |
| Q-17 — Default palette and branding | M02-02, print templates | `schoolopedia` default |
| **Q-19** — MVP capacity gap | Staffing, poori timeline | (a) Ek chautha engineer |
| **Q-20** — **Board — CBSE, ICSE/ISC, ya dono?** | M11, M12, M14 ka **build aur test scope** (schema dono case mein same) | (a) School ka apna board build karo, doosra profile-ready chhodo |
| Q-21 — Board portal exports ka scope | M22-10, F-17 | (a) UDISE+ + registration export P6 mein |

---

## Points summary

> Bottom-up totals. In numbers ko plan §12.2 ke top-down ~32 hafte ke against milao — **Q-19 wahi gap hai.** Points ghatakar us gap ko band mat karo.

| Scope | Modules | Tasks | Points |
|---|---|---|---|
| **MVP** | M00 … M10 | 192 | **1,054** |
| Post-MVP | M11 … M28 | 158 | 1,046 |
| **Total** | M00 … M28 | **350** | **2,100** |

**Per module**

| | | | | | |
|---|---|---|---|---|---|
| M00 103 | M01 126 | M02 100 | M03 115 | M04 96 | M05 102 |
| M06 44 | M07 78 | M08 **167** | M09 62 | M10 61 | M11 74 |
| M12 104 | M13 48 | M14 49 | M15 37 | M16 68 | M17 39 |
| M18 45 | M19 42 | M20 50 | M21 22 | M22 62 | M23 81 |
| M24 39 | M25 79 | M26 41 | M27 77 | M28 89 | |

**Velocity assumption:** ~1 point ≈ 1 ideal engineer-day; a 3-FTE team lands roughly **13–15 points/week** after meetings, review and rework.

### ⚠️ The gap is bigger than the plan assumed — this is Q-19

At 14 points/week, **MVP = 1,054 points ≈ 75 weeks**, not the ~32 weeks in `PROJECT_PLAN.md` §12.2. Full scope ≈ 150 weeks.

Three honest readings, and the answer is probably a mix:

1. **The top-down phase durations were optimistic.** §12.2 already admits its 32-week number assumes four engineers hiding inside "3 FTE". Even at 4 FTE (~19 pts/week) MVP is ~54 weeks.
2. **These estimates are conservative.** They include specs, SME verification sessions, load tests, responsive passes and both delivery surfaces per module — work that top-down phase sizing habitually forgets. That is deliberate: those are the items that actually slip.
3. **MVP scope is genuinely large.** 11 modules including a design system, a ledger, a timetable builder, a gateway and accounts. M08 alone is 167 points.

**Do not close this gap by lowering points.** The three real levers are: cut MVP scope (drop M06 and M07 to P5, or ship fees before accounts), add engineers, or move the date. That is a decision for the user and the PM — recalculate from actuals after M00 and M01, when the first real velocity exists.

---

## Change Log

| Version | Date | Change |
|---|---|---|
| 1.0 | 2026-09-09 | Initial breakdown against `PROJECT_PLAN.md` v3.2. 29 modules (M00–M28) mapped to phases P0–P9, MVP = M00…M10. Board profile work (ADR-019) threaded through M00, M01, M04, M11, M12, M14 and M22. Blocked-on-decision index includes the new Q-20 and Q-21 |
| 1.10 | 2026-09-09 | **Live saves now say so, everywhere.** One `<x-toast>` in the app layout, driven by an `InteractsWithToasts` trait — no screen builds its own banner and none can forget to. Messages name what happened ("Section C added to Nursery", "Class VI section A set to 45 seats"), and **refusals render as refusals**, not in success green. Two silent saves given a voice: the class-section checkbox and the seat limit. Two messages that were being set on the server and **never rendered anywhere** now appear: the flash after admitting a student, and the document-upload confirmation. Found while looking at a screenshot: after a refused toggle the **checkbox showed the opposite of the database** — the server state had not changed, so Livewire's diff patched nothing and the browser's own toggle stood; fixed with a revision counter in the row key |
| 1.21 | 2026-09-09 | **Subjects, and the marks that decide a pass.** A subject records whether it is examined as theory, practical or both, and carries the school's marks scheme — theory, practical and internal, each with its own maximum and pass mark. Co-scholastic subjects carry a grade and no marks at all, and the boxes disappear rather than sitting there meaning nothing. **Marks live at two levels**: the subject's own scheme, and an override on the class-subject row, because CBSE marks Class X English at 80 + 20 and Class VI English out of 100, and one number cannot be both. An empty override box means "use the subject's number", not zero. A pass mark above its maximum is refused at both levels — a whole class failed by a typo is not an edge case — and switching a subject away from practical **clears** its practical marks, so no marksheet prints a paper nobody sat. Two Blade traps on the way: a public `$selected` property shadowed the model `render()` passed to the view, and a `$component` loop variable collided with the name Blade uses for the component being rendered |
| 1.20 | 2026-09-09 | **Master lists.** Designation, department and employment type are now editable from `/settings/lists` — not three screens, because they are not three kinds of thing: one `lookups` table, one screen, a type picker that also reaches qualification, category, religion and the rest. Two tiers behave differently on purpose: **built-in values can be deactivated but not renamed** ("OBC" meaning something else in one school is how a UDISE+ return goes wrong), school values are fully editable. **Nothing in use can be deleted** — `LookupUsage` maps every column that points at a vocabulary and counts them in one query per model, so the refusal names how many records hold it. A test caught a real hole: uniqueness was scoped to the school's own rows, so a school could add a second `PRINCIPAL` beside the built-in one and the catalogue would resolve whichever it read first |
| 1.19 | 2026-09-09 | **Staff module, and the role table under it.** `staff` shaped by what a CBSE/CISCE inspection asks for in a personal file — qualification, TET/CTET, UDISE+ teacher code, PF and bank, plus a 19-document checklist where **police verification and medical fitness carry expiry dates**, because a reminder cannot exist without one. Designation, department, employment type, qualification and marital status went into `lookups` rather than five new masters (ADR-017). **Roles are a real table, not a vocabulary**: code branches on them, so a value invented in Settings would be an account that can do nothing, silently — 21 system roles ship with the migration, including student and parent, and the first account becomes super admin there rather than in a seeder production would skip. Built-in roles are rename-only; a role somebody holds cannot be deleted. Directory, six-step form, delete and 11 seeded staff covering the awkward cases (non-teaching, guest faculty, no TET, resigned, CWSN). One real bug found by looking: every Livewire validation message read **"The form.first name field is required"** — the binding prefix leaked into the field name on the student form too, now fixed for both in `PrefixedRules` |
| 1.18 | 2026-09-09 | **The student's face, and the school's name on a phone.** A photograph uploaded in the Documents tab now shows on the register through the new `<x-student-photo>`, and standing rule 6 records every screen that owes it, so it does not have to be asked for again. The `photo()` relation was carrying the **latestOfMany trap** a second time — the `where('type', ...)` chained ahead of it is dropped, so it meant "the latest document of any type" and would have put a caste certificate on the register. On a phone the bar showed nothing of whose school this is (the sidebar is a closed drawer there): it now carries the crest and the school name, the menu button became an icon to pay for the room, and the session pill stopped wrapping "2026-27" onto two lines. One flaky test fixed: `waitForText('Students')` is satisfied by the sidebar on every page |
| 1.17 | 2026-09-09 | **Admission form: the stepper, and what a photo upload shows you.** Seven named steps do not fit a phone, and the row that scrolled sideways hid four of them behind an edge nobody knows to drag for. `<x-form.steps>` now renders one list in two presentations — numbered segments that always fit with the current step named underneath, or the full list beside the form from lg — and marks a step that failed validation in both. The footer says where **Continue** goes next, since the stepper already says where you are. On a new admission the header's submit is hidden below lg: "Continue" and "Admit student" side by side is how somebody on step 3 submits an empty form. Documents tab gained **father, mother and guardian photographs**, a **preview of the picked file before it is stored** (`<x-form.pending-file>`) and **thumbnails** of what is already attached. Two test faults fixed with it: a sixth `assertSee` defeated by CSS uppercasing (now a `waitForLabel` macro) and the upload tests leaving 32 fixture documents in the development database |
| 1.16 | 2026-09-09 | **Record tables at three widths.** Two attributes on the `<table>` and one shared block of CSS: `data-stack` turns each row into a labelled card below 768, `data-pin` keeps the identity column on screen while a tablet scrolls sideways. No screen writes its own responsive table rules. Applied to the student register, the academic session list and the dashboard token table; the class and section masters already hand-roll their own phone cards, so they take the pin only — they can drop the duplicate markup when the shared `DataTable` lands (M02-07). Two real bugs found by looking: `data-pin="2"` needs the first column pinned to an explicit width or the scrolled content shows through the strip between the pinned pair, and a box-shadow seam renders as a stub on a sub-pixel column edge — a border does not. Dusk's `resize()` sets the window, not the viewport, so a test named 768 was testing 752; `resizeViewport()` corrects for it |
| 1.15 | 2026-09-09 | **One table for every vocabulary (ADR-017).** `lookups` + `LookupCatalogue` + the `HasLookups` trait; seven student columns became FKs. The rule that made it cheap: **codes in and out, ids only in the column** — a rule about EWS students has to keep meaning that after a restore, and `category_id = 4` does not. Validation reads the catalogue, so a school adding "Odia" needs no deployment; retired values still validate so editing an old record cannot fail on a value it already holds. An unknown code **throws** rather than writing NULL. Board removed from the student — it is the school's (ADR-019). Admission number now previewed on the form, and its ordering fixed so the ten-thousandth admission does not reuse a number |
| 1.14 | 2026-09-09 | **Account menu, drawer toggle.** Sign out moved out of the sidebar foot into a dropdown under the avatar at the top right, with the signed-in name and email above it — it is a rare action, and a permanent button beside the nav invites the mis-click. The collapse control moved to the head of the sidebar as a drawer icon: the control now sits on the edge it moves, and in the rail it drops below the crest, where there is room. The sidebar foot is gone entirely |
| 1.13 | 2026-09-09 | **Collapsible sidebar, 80px crest.** The school mark is now 80px in its own brand block — at 28px a badge is a smudge, and this is the one place the school sees its own identity all day. The sidebar collapses to a 96px rail on desktop, and the choice persists per browser (a viewing preference, not data). Collapsing needed **icons on every nav item**, drawn inline on a shared 20px box, because a rail of text-less rows is a column of nothing; group headings become rules. The width lives in one CSS variable so the aside and the content offset cannot disagree. The phone keeps its drawer and no collapse toggle — two ways to hide the same thing is one too many |
| 1.12 | 2026-09-09 | **School logo: preview, then everywhere.** Choosing a file shows a side-by-side **Now / After save** preview from Livewire's temporary URL, with the panel saying plainly that nothing is stored yet and offering Discard. A shared `<x-school-mark>` renders the logo (or the school initial as fallback) in the sidebar and on the sign-in screen, reading the name from the school master rather than `config('app.name')`. The logo route **moved outside the auth group** — it is public branding and the sign-in screen is a guest page; it still lives on the private disk and is streamed by the app. Saving a logo now navigates, because the layout is not re-rendered by a Livewire update and the sidebar would otherwise keep the old mark until the next page load; the URL carries a version stamp so the hour-long cache cannot mask a replacement. Long school names wrap to two lines instead of truncating. Added a test proving **WebP conversion keeps transparency**, since crests are transparent PNGs sitting on a dark panel |
| 1.11 | 2026-09-09 | **Class master rebuilt for phones.** Cards instead of a table whose Delete sat off the right edge; the add/edit form opens on demand (`$showClassForm`, server state) instead of pushing a fifteen-row list off the screen; and the **section assignment now lives inside the class card** rather than in a panel below every other class. Assignment markup extracted to `<x-class-sections>` so the phone and desktop views cannot drift. Browser tests assert no button lands outside the viewport at 360 |
| 1.9 | 2026-09-09 | **Section master layout reworked for real use.** Class chips capped at six with an expandable counter — fifteen codes per row was a wall at 360 and noise everywhere. Phone gets one card per section with edge-to-edge actions instead of a table whose Delete button sat off-screen. The add/edit panel opens on demand and is **server state** (`$showForm`), not an Alpine flag that drifts out of step with `$editing`; header says "New section", the panel says "Save section", so neither a user nor a test confuses them. The long explanation moved into a `<details>`. Added `assertSeeLabel()` / `pressLabel()` Dusk helpers — CSS-uppercased labels had broken four tests, so it is a helper now rather than a fifth patch |
| 1.8 | 2026-09-09 | **Sections split into their own master** (`/settings/sections`). A section belongs to the school and is run by many classes, so it gets its own list rather than living inside the class screen. The class-section link stays a foreign key and is now readable from both sides — the section master shows which classes run it, and refuses deletion with the reason. Class screen keeps classes plus the assignment. 5 feature tests and 1 browser test added |
| 1.7 | 2026-09-09 | **Five masters.** `school_classes`, `sections`, `school_class_section`, plus per-user `users.academic_session_id` and the school profile/logo columns. `AcademicStructureService` carries the rules a screen must not be trusted with (nothing with enrolments is deleted; exactly one session is the default). Three settings screens and a header session switcher. `SchoolContext` now resolves **user choice → school default**. Enrolment moved onto the class/section foreign keys and the old string columns were dropped. Three real bugs caught by browser tests: `latestOfMany` discarding a chained `where` (wrong year's class), MySQL refusing to drop an index a foreign key leans on, and `is_int()` misreading a `pluck('name','id')` map as a list so every option carried its label as its value |
| 1.6 | 2026-09-09 | **Searchable selects everywhere.** `<x-form.select>` rewritten as a combobox over a real native `<select>`, so Livewire binding and every existing call site are untouched. Prefix-first filtering, arrow/Enter/Escape/type-ahead, empty-result state, optional clear, search box above an 8-option threshold. Two conventions written to memory and to plan §13.5: **every select is searchable**, and **Alpine controls must re-read after Livewire hydrates** (the same trap that left the date picker blank on edit). 6 browser tests added |
| 1.5 | 2026-09-09 | **Student backend.** Core + student schema (6 tables, scoped, `Enrollment` first-class), models with `BelongsToSchool`/`BelongsToSession`, `SchoolContext`, `StudentService` (admit/update/delete/documents, transactional, sequential admission numbers), `StudentRequest` as the one rule set, `StudentList` and `StudentForm` Livewire screens, `DocumentController` streaming private files, 10-student seeder. **`UploadHandler`** added (`M01-20`): any image → WebP ≥25% smaller, PDF as-is, byte-sniffed, random path. Type scale tuned for data entry (input 20→15px, label 10→11px, button 14→13px) and recorded in ADR-016 → Deliberate overrides. Review step removed from the form. **M03-01, M03-06, M03-11, M01-06 `☑`**; M01-04, M01-20, M03-02, M03-03 `⚠` with what remains |
| 1.4 | 2026-09-09 | **Admission form UI (M03-03) and the mandatory field components.** `<x-form.phone>` / `<x-form.date>` / `<x-form.address>` shipped, so **M02-05 is `☑`**; `<x-form.select>`, `<x-form.textarea>`, `<x-form.checkbox>`, `<x-form.radio-group>`, `<x-form.photo>`, `<x-form.document>` and `<x-fieldset>` added to M02-03. M03-03 is `⚠` — UI only, nothing persisted. 12 feature tests and 3 browser tests added; screenshots of all 8 steps captured. Flagged on M02-04: the **dirty-state guard and autosave are still missing**, and this is the screen that most needs them |
| 1.3 | 2026-09-09 | **First code landed.** Laravel 12 skeleton at the repo root, Livewire 3, Sanctum, Tailwind 4, Pest, Pint. Design tokens (ADR-016), first Blade components, app shell with drawer nav (ADR-018), session-guard sign-in (ADR-003, plain Blade + POST per §7.2) and a placeholder dashboard. Statuses set: M00-01/06/07 and M02-02 `☑`; M00-04, M01-01/08/10/14, M02-03/04/09 `⚠` with what is still missing; **M00-05 `⊘`** — blocked on MySQL 8.4. Added a **Current state** section recording the two environment gaps (PHP 8.2, MariaDB 10.11) |
| 1.2 | 2026-09-09 | **Knowledge base tasks added (ADR-020)** — the teacher assistant stays out of scope, its corpus does not. New standing rule 2; a `Doc` **Help content** row on every feature module (M02…M27); `docs/help/` structure and authoring template in M00; **error catalogue** in M01; **in-app help drawer** in M02 (F-18); **question log** in M23; M28-08 training now *assembles* module help content instead of writing manuals from scratch (13 → 8 pts). New DoD item and an editing rule forbidding deferred documentation. **350 tasks, MVP 1,054 pts, total 2,100** |
| 1.1 | 2026-09-09 | Added **Who reads what** — links `PROJECT_PLAN.md`, both agent definitions (`senior-fullstack`, `designer`) and the `docs/` + `design/` outputs, so the task IDs stay the shared vocabulary between plan, agent and execution. Added **Standing rules**, with **responsive from day 1** stated explicitly: 360 / 768 / 1280 is an acceptance condition on every `UI` task, there is deliberately **no responsive pass module or backlog** in this file, the responsive app shell lands in M02 before the first feature screen, and M28-04 is a final audit rather than the first look. Editing rules now forbid creating a "make it responsive" task |
