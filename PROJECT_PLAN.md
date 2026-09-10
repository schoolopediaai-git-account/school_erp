# School ERP — Greenfield Build Plan

**Project:** School Management ERP (new build)
**Target:** Laravel 12 / PHP 8.4 / MySQL 8.4 LTS / Blade + Livewire 3 + Alpine + Tailwind 4
**Plan version:** 3.5
**Date:** 2026-09-09
**Status:** Draft — awaiting sign-off
**Approach:** Greenfield build. Naya folder, naya codebase, naya database. Koi purana code, data ya schema carry nahi ho raha.
**Architecture:** Modular monolith — ek Laravel application jo screens bhi deti hai aur JSON API bhi. Event-driven, append-only financial ledger.
**Deployment:** **Ek school, ek deployment.** Multi-branch / head-office hierarchy scope mein nahi hai — par har table par `school_id` aur `academic_session_id` din 1 se hain (ADR-012).
**Board:** Academic model **CBSE aur ICSE/ISC (CISCE)** dono ke hisab se chalega. Board ek **configurable profile** hai — grading, assessment structure, subject groups, marksheet aur certificate formats wahin se aate hain, code se nahi (ADR-019, §2.5).
**Repository:** **Ek repo, ek application, root par.** Laravel app repo root hai (`app/`, `resources/`, `routes/`); `docs/` aur `design/` uske bagal mein. Koi nested app folder nahi, koi archive folder nahi (Section 7.5).
**Design reference:** <https://insidedigit.com/schoolpedia-theme-3/> — colour combination aur layout wahan se aate hain (ADR-016).
**Responsive:** Har page teen widths par kaam karega — desktop, tablet, mobile. Koi exception nahi (ADR-018).

> **Chaar decisions jo baaki sab kuch tay karti hain:**
>
> 1. **MySQL 8.4 LTS**, InnoDB only (ADR-014). Uske gaps — materialized views, RLS, partial index, transactional DDL — explicitly handle hue hain, chhupaye nahi gaye.
> 2. **Ek Laravel 12 application, do surfaces** — screens Blade + Livewire 3 se, aur usi app mein `/api/v1` future mobile app ke liye. Dono ek hi service layer ke upar patli parat hain (ADR-002). Koi alag frontend application nahi, koi alag origin nahi, koi CORS nahi.
> 3. **Single school, scoped schema** — ek school ek deployment, par `school_id` + `academic_session_id` din 1 se har business table par (ADR-012).
> 4. **Har page responsive** — 360 / 768 / 1280, acceptance condition ke roop mein, baad ka quality pass nahi (ADR-018).
>
> Domain scope (Section 2) ek chalte hue school ERP ki study se aaya hai — 22 module groups. Us system ka koi code ya data use nahi ho raha; sirf ye samajh ki ek school ko roz kya chahiye.

---

## Table of Contents

1. [Executive Summary](#1-executive-summary)
2. [Product Scope — School ERP Domain](#2-product-scope--school-erp-domain)
3. [Goals & Non-Goals](#3-goals--non-goals)
4. [Architecture Decisions](#4-architecture-decisions)
5. [Target Stack](#5-target-stack)
6. [Data Model & Schema Design](#6-data-model--schema-design)
7. [Delivery Surfaces — Livewire kahan, Blade kahan, API kahan](#7-delivery-surfaces--livewire-kahan-blade-kahan-api-kahan)
8. [Cross-Cutting Architecture & NFRs](#8-cross-cutting-architecture--nfrs)
9. [Phase Plan](#9-phase-plan)
10. [Module Scope & MVP Tiers](#10-module-scope--mvp-tiers)
11. [Risk Register](#11-risk-register)
12. [Team, Timeline & Estimates](#12-team-timeline--estimates)
13. [Environments, CI/CD & Conventions](#13-environments-cicd--conventions)
14. [Definition of Done](#14-definition-of-done)
15. [Open Questions — Decisions Needed](#15-open-questions--decisions-needed)
16. [Appendix — Domain Reference](#16-appendix--domain-reference)

---

## 1. Executive Summary

### Kya bana rahe hain

Ek **school management ERP** — zero se. Ek Laravel 12 application jo **dono kaam karti hai**: staff, students aur parents ke liye screens (Blade + Livewire 3), aur future mobile app ke liye JSON API (`/api/v1`). Database MySQL 8.4 LTS. Domain scope **22 module groups** hai: academics, attendance, fees, exams, results, HR/payroll, library, inventory, transport, dormitory, communication, public website aur online admission.

Ye scope kisi kalpana se nahi aaya — ek chalte hue school ERP (Shopia/InfixEdu, 267 tables, 3,000+ students, 22 modules) ko study karke nikala gaya hai. Us study ka nateeja Section 2 aur Appendix hai. **Us system ka code ya data use nahi ho raha** — sirf ye samajh ki ek school ko roz kya chahiye.

### Ek application hone ka fayda

Do applications ka shape — ek Laravel API aur ek alag SPA client — is team size par ek asli tax hai: CORS, `SANCTUM_STATEFUL_DOMAINS`, `VITE_API_URL`, do deploy pipelines, TypeScript types generate karna, aur ek hi validation rule do jagah likhna (FormRequest + Zod). Wo seam khud apne aap mein kaam hai.

Ek application mein wo seam hai hi nahi:

- **Ek session auth** — Laravel ka apna session. Na `/sanctum/csrf-cookie` ka pehla round trip, na cross-origin cookie ka jhanjhat
- **Ek validation** — FormRequest rules, aur Livewire component wahi rules use karta hai. Zod mirror maintain nahi karna
- **Ek deploy** — ek tag, ek release, ek rollback
- **Ek permission check** — server par `can()`, aur wahi Blade mein `@can`. Client par permission logic duplicate nahi hota
- **Chhoti team ke liye sahi shape** — har developer poora feature ship karta hai, do repos ke beech handoff nahi

### JSON API phir bhi banegi

Mobile app baad mein aayega, aur wo **usi service layer** par baithega. Isliye har module mein do delivery surfaces hain — Livewire components (screens) aur API controllers (JSON) — aur **dono ek hi service class call karte hain**. Business logic kisi bhi surface par nahi rehti.

Ye plan ka sabse important structural niyam hai. Legacy ki sabse badi galti yahi thi: fee logic web controller, API controller aur report generator — teen jagah likha tha, aur teenon thoda-thoda alag tha.

**Keemat imaandari se:** har module par API surface ~25–30% extra backend kaam hai. Ye jaan-boojh kar liya gaya hai (Q-15).

### Design, retrofit nahi

Jo cheezein legacy mein retrofit karni padti, wo ab **schema design ka hissa** hain:

- **Append-only financial ledger** (ADR-009) — balance derived hai, mutable column nahi
- **Effective-dated master data** (ADR-011) — fee structure ya grade scale badalne se purana receipt/marksheet nahi badalta
- **Central document numbering** (ADR-010) — receipt/TC numbers par race condition possible hi nahi
- **Module boundaries** (ADR-008) — din 1 se CI mein enforced
- **Scoping columns** (ADR-012) — `school_id` aur `academic_session_id` har business table par
- **InnoDB, foreign keys, transactions** — MyISAM jaisi koi cheez chhui hi nahi jayegi (ADR-014)

### Naya risk: koi reference implementation nahi hai

Migration plan mein "done" ki definition aasan thi — *legacy jaisa output do*. Ab wo baseline nahi hai. **Fee rules, grading rules, promotion rules — sab likhne padenge, nikalne nahi.**

Iska matlab: **school SME (accountant, exam controller, principal) ab optional nahi hain.** Har module ka pehla deliverable ek written spec hai jispar unka sign-off ho. Ye plan ka R-1 hai.

### Timeline

| Setup | Team | MVP (P0–P4) | Full scope |
|---|---|---|---|
| Minimum viable | 1 senior + 1 mid | 11–13 mahine | 18–22 mahine |
| **Recommended** | **3 full-stack + 1 QA + PT PM** | **~7 mahine** | **12–14 mahine** |
| Aggressive | 5 full-stack + 2 QA + PM | 5 mahine | 9–11 mahine |

> Ye numbers ek single-application build ke hain. Alag frontend application ka toolchain, cross-origin auth flow aur type-generation ka kaam isme nahi hai — par `/api/v1` surface har MVP module par hai, aur wo ~25–30% extra backend kaam hai (Q-15). Dono ek doosre ko kaafi haad tak cancel kar dete hain.

### Agar ek hi cheez sahi karni ho

**P0 mein schema aur domain model par pura time do (4–5 hafte).** Greenfield mein schema hi wo ek decision hai jo baad mein badalna sabse mehnga hai. Fee ledger, academic session model, aur scoping — ye teen agar galat design hue, to phase 4 mein pata chalega aur tab tak 20 modules unpar khade honge.

---

## 2. Product Scope — School ERP Domain

> Ye section legacy system ki study ka nateeja hai. Ye batata hai ki ek chalte hue Indian school ERP mein **actually kya hota hai** — kaunse modules roz use hote hain, kaunse saal mein ek baar, aur kahan paisa involve hai.

### 2.1 Module groups

| # | Module group | Kya hota hai isme | Usage frequency |
|---|---|---|---|
| 1 | **Academics** | Class, section, subject, stream, class rooms, periods, **school week aur bell timings**, timetable, routine, class teacher aur subject teacher assignment, **teacher availability aur weekly load**, **har subject ke hafte ke periods**, optional subjects, **routine print** | Setup + roz |
| 2 | **Student Information** | Admission, profile, documents, category, group, timeline, promotion, bulk import | Roz |
| 3 | **Attendance** | Daily student attendance, subject-wise, staff attendance, biometric sync, absent notification | **Roz, sabse zyada** |
| 4 | **Examination** | Exam types, setup, schedule, seat plan, exam attendance, marks register, grade setup, result store, merit list | Term-wise, peak load |
| 5 | **Marksheet & Reports** | Marksheet templates, consolidated marksheet, tabulation sheet, progress card, bulk print | Term-wise |
| 6 | **Online Exam** | Question bank, MCQ, levels, assign, timed attempt, auto-marking | Occasional |
| 7 | **Fees Collection** | Fee groups, types, master, assign, discount, fine, carry forward, advance, waive-off, collection, receipt | **Roz, paisa** |
| 8 | **Payment Gateways** | Online payment, webhooks, reconciliation | Roz, paisa |
| 9 | **Accounts** | Chart of accounts, income/expense heads, bank accounts, transfer, profit-loss | Weekly, paisa |
| 10 | **HR & Payroll** | Staff, designation, department, salary template, payroll, earnings/deductions | Monthly, paisa |
| 11 | **Leave** | Leave types, allocation, request, approval workflow, deduction | Weekly |
| 12 | **Library** | Books, categories, members, issue/return, fine, e-library | Roz (chhota) |
| 13 | **Inventory** | Items, stores, suppliers, purchase, issue, sell, stock | Weekly |
| 14 | **Transport** | Routes, vehicles, vehicle documents, student allotment | Setup + monthly |
| 15 | **Dormitory** | Dormitory, room types, room allotment | Setup + occasional |
| 16 | **Communicate** | Notice board, SMS/WhatsApp/email, templates, complaints, visitors, postal, admission query | Roz |
| 17 | **Chat** | 1-to-1 aur group messaging, realtime | Roz |
| 18 | **Homework & Lesson** | Homework assign/submit/evaluate, lesson planner, study materials | Roz |
| 19 | **Website CMS** | Pages, news, events, gallery, testimonials, courses, menus | Occasional, SEO-critical |
| 20 | **Online Admission** | Application form, documents, payment, seat control, merit list, conversion | Season-based, peak load |
| 21 | **Certificates & Print** | ID card, TC, bonafide/character certificates, bulk print | Occasional, **legal** |
| 22 | **System & Settings** | School settings, session/academic year, roles & permissions, languages, gateways, user logs, access control | Setup + occasional |

Do aur cross-cutting concerns jo module ki tarah treat hone chahiye:

| # | Module group | Kya hota hai isme |
|---|---|---|
| 23 | **Session Rollover / Year-end Close** | Promotion, carry-forward, opening balances, session lock, archive snapshot |
| 24 | **Platform & Compliance** | Observability, feature flags, DPDP consent & retention, file security, onboarding/seed tooling |

### 2.2 Role panels

| Role | Kya dekhta hai |
|---|---|
| Super admin / Admin | Sab kuch, settings, reports |
| Teacher | Attendance, marks entry, homework, routine, apni classes |
| Student | Homework, results, attendance, fees, notices |
| Parent | Same as student + payment + multiple children |
| Accountant | Fees collection, accounts, payroll, financial reports |
| Receptionist | Admission query, visitors, phone log, postal |
| Librarian | Library issue/return |
| Driver / Transport | Route, vehicle, student list |

### 2.3 Scale ka andaza (ek school)

| Cheez | Order of magnitude |
|---|---|
| Students | 3,000–5,000 |
| Users (students + parents + staff) | 6,000–10,000 |
| Staff | 100–200 |
| Attendance rows | ~170k/saal, cumulative badhta hai |
| Fee payment rows | ~36k/saal |

> **Ye enterprise scale nahi hai.** Database size performance ka issue nahi banega — aur yahi wajah hai ki MySQL is build ke liye bilkul kaafi hai (ADR-014). Design ka focus **correctness aur maintainability** par hona chahiye, premature scaling par nahi. Jo peak matter karte hain wo teen din hain: result publish, fee due date, aur admission open — inhe Section 8.2 mein SLO targets ke roop mein likha gaya hai.

### 2.4 Legacy study se seekhe hue sabak

> Ye wo cheezein hain jo ek chalte hue school ERP mein **galat** thin. Naye build ka aadha value inhe repeat na karne mein hai.

| Legacy mein kya galat tha | Naye build mein iska jawab |
|---|---|
| 230 tables MyISAM — na transactions, na foreign keys | **MySQL 8.4, InnoDB only**, FKs din 1 se, engine migration mein explicit (ADR-014) |
| Business logic 10,000–25,000 line ke controllers mein | Service/action classes, module contracts, thin controllers **aur thin Livewire components** (ADR-008) |
| Fee, marks, attendance logic web/API/reports mein **teen jagah duplicate** | Ek service layer — Livewire, API controller aur report generator teenon wahi call karte hain |
| 440 numeric permission IDs (`userRolePermission:4097`) | Named abilities, Gates/Policies (ADR-004) |
| Student ka balance ek mutable column tha | Append-only ledger, derived balance (ADR-009) |
| Receipt number `MAX(id)+1` — race condition | Central `DocumentNumberService` (ADR-010) |
| Fee master edit karne se purana receipt badal jaata tha | Effective-dated master data (ADR-011) |
| Student documents `public/uploads` mein — guessable URL par khule | Private disk + signed URLs (Section 8.7) |
| Marksheet layout = 1,856-line hardcoded Blade file | Template designer (M05) |
| 0 tests, 0 FormRequests, 0 migrations | CI din 1 se — Pest, Larastan, Deptrac, Dusk |
| Har query mein `school_id`/`academic_id` manually repeat | Global scopes (ADR-012) |
| Bulk import seedha DB mein likhta tha | Upload → validate → preview → commit |
| 917 Blade views bina kisi component library ke — har screen apna markup | Blade component library + design tokens (ADR-016). Ek `<x-table>`, ek `<x-form.field>` |

### 2.5 Board alignment — CBSE aur ICSE

> Ye ERP **Indian affiliated schools** ke liye hai. Academic model **CBSE** aur **ICSE / ISC (CISCE)** dono ko support karega.

Board sirf school ke letterhead par chhapne wala ek naam nahi hai — wo system ka behaviour **teen jagah** badalta hai, aur teenon jagah wo sabse mehngi jagah hai (exam, result, legal documents):

| Kya | CBSE | ICSE / ISC (CISCE) |
|---|---|---|
| **Class range** | Pre-primary → XII | Pre-primary → X (ICSE), XI–XII (ISC) |
| **Assessment structure** | Scholastic components (internal + annual/board) **plus co-scholastic** areas, apne alag grade scale par | Subject-wise internal + external weightage, jo subject se subject badalta hai |
| **Subject organisation** | Board subject codes; XI–XII par streams | **Subject groups** — compulsory / elective, group-wise minimum ke saath |
| **Result rules** | Grade bands, eligibility, attendance shart | Percentage + subject grades, "best of" aggregate rules |
| **Statutory documents** | Board-prescribed TC format; registration aur candidate list | Council-prescribed TC format; council registration |
| **External submissions** | UDISE+ / APAAR, board portal | UDISE+ / APAAR, council portal |

Do cheezein dono par ek jaisi hain aur unhe maan kar chalna theek hai: **academic session April–March**, aur class nomenclature (Pre-primary, I–XII, XI–XII par streams).

**Isse jo follow hota hai:**

1. **Board ek school-level setting hai** (`schools.board_id`). Kuch schools do board chalate hain — isliye board **class level par override** ho sakta hai. Ye schema mein din 1 se hai; baad mein retrofit karna wahi mistake hai jo `academic_session_id` ke saath hoti hai.
2. **Board ke rules code mein hardcode nahi honge** — wo ek effective-dated **profile** hain (ADR-019). Board circular se scheme badalti rehti hai; ADR-011 ka versioning isi ke liye hai, taaki 2026-27 ka marksheet 2026-27 ke scheme se regenerate ho, aaj ke scheme se nahi.
3. **Board ke exact rules ek `Spec` deliverable hain** (ADR-015), aur unka source school ka exam controller + **current board circular** hai — ye plan nahi. Koi bhi board-derived number (weightage, grade band, attendance %, group minimum) jo code mein bina circular reference ke aaye, review mein reject hai. Ye R-21 hai.

---

## 3. Goals & Non-Goals

### 3.1 Goals

| # | Goal | Success Metric |
|---|---|---|
| G-1 | Ek usable ERP jaldi live ho | MVP (Section 10.2) ~7 mahine mein production mein |
| G-2 | Financial correctness | Ledger-based, append-only; regenerate kiya gaya purana receipt hamesha identical |
| G-3 | Ek business-logic source of truth | Fee/marks/attendance logic service classes mein; **Livewire screens, JSON API aur reports teenon wahi call karein** |
| G-4 | Module boundaries hold karein | Cross-module direct model access = 0, CI mein enforced |
| G-5 | Testable codebase | Money aur marks paths par ≥80% coverage; CI green on every PR |
| G-6 | System observable ho | Money-path failure 5 min ke andar alert kare |
| G-7 | SLOs meet hon | Section 8.2 ke latency aur uptime targets |
| G-8 | Scoping din 1 se sahi ho | `school_id` + `academic_session_id` har business table par, global scope se enforced, CI test se verified |
| G-9 | DPDP-compliant | Consent, retention aur data-subject-request flow live (Section 8.9) |
| G-10 | API mobile-ready ho | Har MVP module ka `/api/v1` surface OpenAPI mein documented, aur uske apne feature tests hon |
| G-12 | **Teacher assistant ka corpus taiyaar ho** | Har shipped module ka help content + error explanations repo mein, structured aur code ke saath versioned. Bot ke din corpus already maujood ho (ADR-020) |
| G-11 | **Board-correct academic output** | School ke board ke liye ek poore term ka result, marksheet aur TC exam controller se field-by-field verified. Board scheme badalne par purana marksheet **regenerate identical** (§2.5, ADR-019) |

### 3.2 Non-Goals

| # | Non-Goal | Kyun |
|---|---|---|
| NG-1 | Legacy code ya legacy data ka koi use | Ye greenfield hai. Legacy sirf domain reference thi |
| NG-2 | Mobile app is project mein | Baad mein banega. **API is project mein banegi** (G-10), app nahi |
| NG-3 | **Multi-branch / head office hierarchy** | Ek school, ek deployment (ADR-012). Scoping columns rehte hain, hierarchy nahi |
| NG-4 | Multi-school SaaS activate karna | Scoping columns rahenge, par onboarding/billing/tenant admin nahi |
| NG-5 | Microservices | Modular monolith is scale par sahi hai |
| NG-6 | SPA / React / alag frontend application | ADR-002. Screens Blade + Livewire se aati hain |
| NG-7 | Data warehouse / BI platform | Reports app ke andar, read model ke through (Section 8.5) |
| NG-8 | Sab 22 modules ek saath launch | Phased release — Section 10.2 |
| NG-9 | **Teacher assistant / chatbot is project mein** | Baad mein banega. **Uska knowledge base is project mein banega** (G-12), bot nahi — bilkul wahi pattern jo API ke saath hai (NG-2). ADR-020 |

---

## 4. Architecture Decisions

> ADR-style decisions. Har ek sign-off ke liye hai. Badalna ho to isi table mein version update karo.

### ADR-001 — Greenfield build, phased release

**Decision:** Naya codebase, naya database. Koi legacy code, data ya schema reuse nahi. Release **phased** hoga — MVP pehle, modules uske baad.

**Rationale:** Legacy sirf domain samajhne ke liye study kiya gaya tha. Uske saath koi coupling rakhne ka matlab hai uski saari technical debt import karna. Aur kyunki koi chalta hua system replace nahi ho raha, 100% parity din 1 se chahiye hi nahi — isliye MVP jaldi live ho sakta hai.

**Consequences:** Koi reference implementation nahi hai. Har business rule **design karna padega**, aur school SME se confirm karana padega. Ye is project ka sabse bada risk hai (R-1) aur har module ka pehla task.

**Alternatives rejected:** Strangler-fig migration, legacy schema reuse.

---

### ADR-002 — Ek Laravel application, do delivery surfaces

**Decision:** **Ek Laravel 12 application**, repo root par (Section 7.5). Wo hi screens render karti hai (Blade + Livewire 3) aur wo hi `/api/v1` par JSON deti hai. Koi alag frontend application nahi, koi alag origin nahi, koi CORS nahi.

Dono surfaces **ek hi service layer** ke upar patli parat hain:

```
Livewire component  ─┐
API controller      ─┼──▶  Modules\Fees\Services\FeeCollectionService  ──▶  ledger
Report generator    ─┘
Console command     ─┘
```

**Rationale:** Mobile app ke liye ek stable contract aur ek hi business logic chahiye. Wo goal do **applications** se nahi, do **surfaces** se milta hai — asli guarantee service layer se aati hai, deployment boundary se nahi.

Do applications ki keemat asli hoti: cross-origin auth, do version streams, do pipelines, TypeScript types generate karna, aur har validation rule do jagah. Ek chhoti team ke liye wo tax feature velocity se seedha kat-ta hai.

**Consequences:**

- **Business logic Livewire component mein likhna banned hai.** Component input leta hai, service call karta hai, result dikhata hai. Larastan aur code review dono ye pakadte hain. Ye ADR ka poora point hai — iske bina ye decision legacy wali galti hi hai
- **Har MVP module ka API surface uske Livewire screens ke saath hi banega**, baad mein nahi. "Baad mein API bana lenge" ka matlab hai logic wahan tak service mein nahi rahi hogi
- **`/api/v1` din 1 se versioned hai.** Mobile app ka build API se peeche ho sakta hai
- API resources **domain-shaped** hain, screen-shaped nahi. Ek endpoint jo sirf ek screen ke layout ke liye bana ho, wo review mein reject hai
- Ek hi codebase mein do surfaces hone ka risk: koi jaldi mein logic Livewire mein likh de aur API usse miss kar jaaye. Iska control ek CI test hai — har MVP module ke money/marks path par **dono** surfaces ke feature tests

**Alternatives rejected:** Do applications — Laravel API + React SPA (is team size par tax fayde se bada). Inertia + React (React wapas aa jaata, aur mobile ke liye API phir bhi alag se banti). Sirf Blade, koi API nahi (mobile ke din poora contract zero se, aur tab tak logic controllers mein bas chuki hoti).

---

### ADR-003 — Session auth for screens, Sanctum tokens for the API

**Decision:** Screens ke liye **Laravel ka apna session guard** — HttpOnly cookie, CSRF token, `auth` middleware. Future mobile app ke liye **Sanctum personal access tokens** (`auth:sanctum`) `/api/v1` par.

**Rationale:** Ek hi origin hone ke baad session auth sabse simple sahi jawab hai — na `/sanctum/csrf-cookie` ka pehla round trip, na `SANCTUM_STATEFUL_DOMAINS`, na `SameSite` ka jhanjhat. Livewire wahi session use karta hai jo baaki app.

Token `localStorage` mein rakhne ka raasta **reject** hai — wo sirf mobile app ke liye hai, browser ke liye nahi. Ek accountant ke fee-collection screen par ek XSS us token ko padh sakta hai; HttpOnly session cookie ko nahi.

**Consequences:**

- Do guards, do middleware groups. `routes/web.php` par `web` + `auth`, `routes/api.php` par `auth:sanctum` + `throttle`
- Ability check **dono** par same — `can:` middleware aur Policies (ADR-004). Ek ability jo screen par lagti hai, API par bhi lagti hai
- Token issue/revoke ka ek admin screen chahiye (device list, revoke) — P1 mein, mobile se pehle
- Session lifetime, `remember me`, aur idle logout school ki policy se aayenge (Q-16)

---

### ADR-004 — Named abilities, din 1 se

**Decision:** Permissions named abilities honge (`fees.collect`, `attendance.mark`, `exam.marks.enter`), Gates/Policies ke through enforce honge. DB-backed roles, taaki school apne roles bana sake.

**Rationale:** Legacy mein 440 numeric IDs the (`userRolePermission:4097`) — unreadable aur unreviewable. Ability naam se route dekhkar hi pata chalna chahiye ki kya protect ho raha hai.

**Consequences:** Ek ability catalogue maintain karna hoga (naam, description, default roles). Blade mein `@can('fees.collect')`, Livewire component ke `mount()` mein `authorize()`, API par `can:` middleware — teenon ek hi ability naam bolte hain.

---

### ADR-005 — Print artifacts server-side

**Decision:** Marksheet, TC, ID card, fee receipt, admission form — sab server par render honge (Blade template → headless Chromium → PDF).

**Rationale:** Ye pixel-exact A4 documents hain, aur inme se kuch **legal** hain (TC). Browser print CSS par depend karna page-break, margin aur font rendering issues laata hai jo har browser mein alag hote hain.

**Consequences:** PDF rendering service (Gotenberg container ya Browsershot) infra mein. Ab ek fayda mila hai: print Blade templates aur screen Blade templates ek hi codebase mein hain, ek hi design tokens padhte hain — par print ka apna stylesheet hai (mm units, koi Tailwind reset nahi).

---

### ADR-006 — Public website usi app mein, server-rendered

**Decision:** Public site (`routes/web.php` ke guest hisse) usi Laravel app mein Blade se render hoga. Livewire sirf wahan jahan interactivity ho (admission form, contact).

**Rationale:** SEO. Admission season mein organic traffic seedha revenue hai. App khud server-rendered hai, isliye "public site alag Next.js mein rakho" wala sawaal hi nahi uthta — ek codebase, ek design language, ek deploy.

**Consequences:** Public routes ka apna layout, apna cache (full-page cache), aur apna rate limit. **Admin ka koi bhi Livewire component public layout par mount nahi hoga.** Public pages par heavy queries CDN/full-page cache ke peeche.

---

### ADR-007 — Livewire 3 for stateful screens, Alpine for local interactions

**Decision:** **Livewire 3** har us screen ke liye jiska server-side state hai — lists with filters aur pagination, multi-step forms, attendance aur marks grids, fee collection, dashboards. **Alpine** sirf local UI behaviour ke liye — dropdown khulna, tab switch, modal ka show/hide, confirm dialog. Plain Blade + form POST wahan jahan koi state hi nahi (settings ka chhota form, login).

**Rationale:** 22 modules aur ~200 screens ka bada hissa "table + filter + form" hai. Livewire mein wo screen ek PHP class aur ek Blade file hai jo **wahi FormRequest rules, wahi Policy aur wahi service** use karti hai jo API karti hai. React ke saath wo teenon duplicate hote.

Jahan Livewire theek nahi baithta wo bhi saaf hai, aur usko pehle se maan lena zaroori hai — Section 7.2 dekho.

**Consequences:**

- **Payload discipline.** Livewire har request par component ka public state serialize karta hai. 40 students × 8 subjects ka marks grid agar poora public property mein baithe to har keystroke bhaari ho jaata hai. Niyam: bade grids `wire:model.blur` / `.lazy` par, row-level `wire:key`, aur bulk save ek explicit action se — har cell par nahi
- **Har list screen server-paginated hai.** `#[Url]` attributes se filter/page URL mein — taaki back button aur bookmark kaam karein
- `wire:navigate` se SPA jaisa navigation, bina SPA ke
- **Component thin rehta hai** (ADR-002). Component mein query builder chalana bhi utna hi galat hai jitna business logic likhna
- Testing Livewire ke apne test helpers se (`Livewire::test()`), aur critical flows par Dusk

**Alternatives rejected:** Sirf Blade + Alpine (attendance grid, marks grid aur bulk import preview haath se likhne padte — wahi kaam, kam tooling). Filament (bahut tez CRUD, par look Filament ka hai aur client ne ek specific design reference chuna hai — ADR-016).

---

### ADR-008 — Modular monolith with domain events

**Decision:** Har module ek namespaced module (`App\Modules\Fees`) jiska ek **public contract** ho — service interface + published events. Doosre module ke Eloquent models ko directly query karna **banned**; cross-module baat sirf contract ya event ke through. CI mein enforced (Deptrac).

Core domain events: `StudentAdmitted`, `StudentPromoted`, `AttendanceMarked`, `FeePaymentRecorded`, `FeeAdjusted`, `MarksPublished`, `StaffJoined`, `SalaryProcessed`. Notification, audit log, ledger posting, absent alert — sab **queued listeners**.

**Rationale:** 22 module groups hain. Legacy mein boundary na hone ki wajah se ek 25,000-line controller ban gaya tha aur fee logic teen jagah duplicate ho gaya tha. Microservices ki zaroorat nahi (NG-5) — **boundaries ki zaroorat hai.** Greenfield mein ye almost free hai; baad mein retrofit karna mahino ka kaam.

**Consequences:** Event catalogue maintain karna padega. Har listener **idempotent** — queue retry par dobara chalega. Module ke andar ab uske Livewire components aur Blade views bhi rehte hain (Section 7.3) — wo bhi usi boundary rule ke under hain: `Modules\Exams` ka koi view `Modules\Fees` ka model nahi chhu sakta.

---

### ADR-009 — Financial records append-only (ledger-style)

**Decision:** `payments`, `discounts`, `fines`, `waivers`, `adjustments` — sab **append-only**. Correction = **reversal entry**, `UPDATE`/`DELETE` nahi. Student ka `due`/`paid`/`balance` **derived** hai (ledger se compute + cache), stored mutable column nahi.

**Rationale:** Legacy mein balance ek column tha — ek galat `UPDATE` history chupchaap corrupt kar deta tha aur audit impossible ho jaata tha. Receipt ek legal artifact hai: jo chhap kar parent ke paas gaya, wo badalna nahi chahiye.

**Consequences:** Receipt cancel = void entry + naya receipt. Saare fee reports ledger se derive honge. Balance cache `FeePaymentRecorded` par invalidate hoga. MySQL mein append-only ko **application layer + code review** enforce karta hai (model par `updating`/`deleting` events jo exception fenkte hain), aur production DB user ke paas ledger tables par `UPDATE`/`DELETE` grant nahi hoga.

---

### ADR-010 — Document numbering ek central, concurrency-safe service se

**Decision:** Receipt no., admission no., TC no., invoice no., voucher no. — sab `DocumentNumberService` se, per **(school, session, series)**. Counter table par row lock (`SELECT … FOR UPDATE`), calling transaction ke andar.

**Rationale:** `MAX(id)+1` pattern race condition hai — do accountants ek saath collect karein to duplicate receipt number. Ye classic silent-corruption bug hai jo mahine baad audit mein pakda jaata hai.

**Consequences:** InnoDB par `SELECT … FOR UPDATE` sahi kaam karta hai, par transaction ke andar hi — isliye service ko hamesha ek open transaction ke andar call kiya jaayega, aur uska ek concurrency test hoga (20 parallel collect, 20 unique numbers). Gapless series legally chahiye (Q-8) to numbering commit ke saath bandhni padegi; warna gap-allowed policy likhkar sign-off lo.

---

### ADR-011 — Master data effective-dated

**Decision:** Fee structure, grade scale, salary template, discount aur fine rules — **versioned / effective-dated**. Har transaction us rule-version ka reference store karega jo us waqt lagu tha.

**Rationale:** Agar fee master edit karne se pichle saal ka receipt regenerate karne par alag amount aata hai, to audit jhooth bol raha hai. Wahi baat grade scale par — scale badalne se purani marksheet ke grades nahi badalne chahiye.

**Consequences:** Master data screens par "edit" ka matlab "naya version, effective from date". Typo fix ke liye alag `correct` action jo audit log karta hai.

---

### ADR-012 — Single school deployment, scoped schema

**Decision:** **Ek school, ek deployment.** Head office + branches ka concept **scope se bahar** hai (NG-3).

Par schema mein:

- **`school_id` har business table par**, `NOT NULL`, FK `schools` par, global scope se enforced
- **`academic_session_id` har academic record par** (enrollment, attendance, marks, fee ledger, timetable), global scope se enforced
- Deployment mein ek hi `schools` row hoga aur ek "current session" setting

**Rationale:** Ye do column aaj add karna almost free hai. Baad mein 150 tables mein retrofit karna mahino ka kaam hai aur har query audit karni padti hai. Legacy mein ye columns the — wo unka sabse achha decision tha.

Aur `academic_session_id` ka fayda single-school mein bhi turant milta hai: "pichle saal ka attendance", "pichle saal ka marksheet", session rollover (8.3) — teenon isi column par khade hain. Wo multi-tenancy ki cheez hai hi nahi.

**Consequences:**

- Har query scoped honi chahiye. Ek bhi unscoped query aaj ek reporting bug hai (galat session ka data) aur kal ek data leak — isliye ye CI test ka hissa hai, sirf convention nahi
- **MySQL mein RLS nahi hai.** PostgreSQL wali doosri safety layer available nahi — isliye scoping ki poori zimmedari application par hai, aur uska control ek automated test suite hai (Section 6.5). Ye ADR-014 ka ek asli trade-off hai, ise chhupana nahi
- "Current session" kabhi implicit na ho — resolver ek jagah (`SessionContext`), aur har report screen par session picker
- Multi-branch wapas laana ho to wo ek naya plan version hoga, retrofit nahi (Section 15, Q-4)

---

### ADR-013 — Feature flags for release control

**Decision:** Laravel Pennant — per module, per role, per user cohort. Phased release (ADR-001) isi ke through hoga; rollback ka pehla lever flag off hai, deploy nahi.

**Rationale:** Phased release ka matlab hai ki adhoore modules production code mein maujood honge. Flags ke bina ya to long-lived branches banenge (merge hell) ya adhoora feature user ko dikh jaayega.

**Consequences:** Flag catalogue maintain hoga. Ek hi flag **teenon jagah** padha jaayega — nav menu, route, aur API endpoint — warna module menu se gayab hoga par uski URL khuli rahegi. Phase settle hone ke baad flag cleanup ek explicit task hai.

---

### ADR-014 — MySQL 8.4 LTS

**Decision:** **MySQL 8.4 LTS**, InnoDB only, `utf8mb4` / `utf8mb4_0900_ai_ci`.

> *Note:* PostgreSQL is scale par ek valid alternative tha, par decisive nahi — Section 2.3 ka data volume (~300 MB) par wo kuch cheezein aasan karta, itna hi. Jo cheezein wo free mein deta aur MySQL nahi deta, wo neeche **saari** likhi hain, har ek ke jawab ke saath. Ye list chhupane ki cheez nahi hai — ye is decision ki keemat hai.

**Rationale:**

- **Team aur hosting familiarity** — shared/VPS hosting, backup tooling, aur har Indian host par MySQL default hai. Ye asli operational fayda hai
- 8.4 **LTS** hai — 2032 tak support, is project ke poore lifecycle se lamba
- Laravel ka MySQL support sabse zyada chala hua raasta hai — Eloquent, migrations, queue, Horizon, Scout, sab

**Kya nahi milta, aur uska jawab kya hai:**

| PostgreSQL mein tha | MySQL 8.4 mein iska jawab |
|---|---|
| Materialized views (`rpt_*` read model) | **Summary tables** + scheduled refresh job (Section 8.5). Zyada code, wahi nateeja |
| Row-Level Security (scoping ki doosri layer) | **Kuch nahi.** Scoping poori tarah application par — global scopes + CI test suite (6.5). ADR-012 ka trade-off |
| Partial index (`WHERE is_active = true`) | **Generated column + index** — `is_active_key` type column, ya bas poora index (170k rows par farq nahi padta) |
| `NULLS NOT DISTINCT` unique (ADR-017 ke lookups) | **Generated column** `school_scope AS (COALESCE(school_id, 0))`, unique `(school_scope, type, code)` par |
| `tsvector` + GIN full-text | **InnoDB `FULLTEXT`** index. Student aur book search ke liye kaafi. Zaroorat pade to Meilisearch |
| `numeric` (exact) | **`decimal(12,2)`** — InnoDB mein exact hai. **Float kabhi nahi** |
| `timestamptz` | **`datetime(3)`, hamesha UTC mein store**, display par IST. `timestamp` column type se bacho (2038, aur implicit TZ conversion) |
| Native enum types | **Lookup tables** (ADR-017) ya CHECK constraint. MySQL 8.0.16+ mein CHECK enforce hota hai — `ENUM` column type use nahi karenge |
| Transactional DDL | **Nahi.** Migration beech mein fail ho to partial reh sakti hai. Isliye: ek migration = ek table/ek concern, aur staging par pehle chalti hai |

**Consequences (jo din 1 se karne hain):**

- `sql_mode` mein `STRICT_ALL_TABLES` — silent truncation MySQL ki purani sabse badi galti thi, wo off karni hai
- Har migration mein engine InnoDB explicit; ek CI check jo koi non-InnoDB table pakde
- Index prefix limit (3072 bytes) ke chakkar mein `string()` ki default length 255 — long unique strings par explicit length do
- MySQL default `ONLY_FULL_GROUP_BY` on rehne do; report queries usi ke hisab se likho
- Backup: nightly logical dump **+ binlog** on, PITR ke liye. `RPO ≤ 15 min` (8.2) binlog par khada hai — ye setup optional nahi hai

---

### ADR-015 — Business rules pehle likho, phir code

**Decision:** Har module ka **pehla deliverable** ek written spec hai jispar school SME ka sign-off ho — code nahi.

**Rationale:** Migration plan mein "done" ki definition legacy output thi. Greenfield mein wo baseline nahi hai. Fee discount stacking order, fine calculation, carry-forward behaviour, grade boundaries, promotion criteria — inka koi source of truth exist hi nahi karta jab tak koi likh na de.

**Consequences:** Accountant, exam controller aur principal ka time project ka **dependency** hai, courtesy nahi. Agar wo available nahi hain, module block hai — aur usse aage badhna ka matlab hai baad mein rework.

**Ye is project ka R-1 hai.**

---

### ADR-016 — Tailwind 4 + CSS variables, ek Blade component library

**Decision:** **Tailwind 4** utility layer, aur design tokens **CSS custom properties** ke roop mein `:root` par. Uske upar ek **Blade component library** (`resources/views/components/`) — `<x-button>`, `<x-form.field>`, `<x-form.phone>`, `<x-form.date>`, `<x-table>`, `<x-page-header>`, `<x-filter-panel>`, `<x-empty-state>`.

**Design reference — <https://insidedigit.com/schoolpedia-theme-3/>.** Ye client ka chuna hua reference hai, mood board nahi. **Colour combination aur layout dono wahan se aate hain** — sirf palette nahi.

> **Reference ki apni CSS repo mein capture ho chuki hai** — `design/reference/css/` (`tokens.css`, `base.css`, `layout.css`, `components.css`, `pages.css`) aur `design/reference/index.html`. **Colour chhoone se pehle `tokens.css` padho** — wo reference ka apna single source of truth hai aur commented hai: har value ke saath likha hai ki wo kis kaam ke liye hai.
>
> Site **plain curl ko 403 deti hai.** Full browser headers ke saath fetch karo (`User-Agent`, `Accept`, `Sec-Fetch-*`), warna lagega ki page exist hi nahi karta.
>
> **Neeche ke values reference se literally aayi hain, description se nahi.** v3.3 tak is ADR mein kuch cheezein galat likhi thi (dark brown panels, "koi gradient nahi", serif heading) aur pehla build usi galat description se bana tha. Agar ye section aur `design/reference/` kabhi alag bolein, **folder jeetta hai** — wo reference hai, ye uska description hai.

| Cheez | Reference ka asli value |
|---|---|
| **Type** | **`Geist`** (sans) aur **`Geist Mono`**. **Koi serif nahi, kahin nahi.** Headings sans hain, weight 500, tight tracking (`-0.01em`) |
| **Page ground** | `#FAF9F5` *paper* — warm off-white, kabhi pure white nahi |
| **Sunk surfaces** | `#EFEEEA` sand · `#F7F6F2` paper-cool · `#F0E9DC` sand-warm · `#FFFFFF` — ek hi pure white, sirf lifted card ke liye |
| **Dark panels** | Reference: `#191918` warm **near-black**, ramp `#26241f → #100f0e`. **⚠️ Yahan override hai — neeche dekho** |
| **Action colour** | `#9F6104` copper (fill; white text 5.0:1) · `#7D4E03` copper-deep (hover, aur paper par copper text) |
| **Amber** | `#F9A321` — **sirf decorative.** White on amber 1.94:1 hai, isliye wo kabhi text nahi carry karta |
| **Stone** | `#67665F` — secondary text aur hairlines |
| **Lines** | `#D3CEC6` line · `#E9E6DF` soft · `#BAB9AD` strong |
| **Radius** | **0.** Sharp rectangles, har jagah |
| **Shadow** | **Poore system mein ek** — `--shadow-navbar`, sticky header ke liye. Aur kuch shadow nahi daalta |
| **Gradients** | **Hain** — par sirf brand hue ke andar: `--gradient-brand`, `--gradient-dark`, `--gradient-tint`, `--gradient-band`. Bars, rules aur poore panels par; **body copy ke peeche kabhi nahi, button par kabhi nahi** |
| **Container** | `1280px`, gutter `24px` (mobile `16px`), navbar height `64px` |
| **Buttons** | Mono uppercase 14px / `0.04em`, height **48px** (small 36px), copper fill + 1px copper border, icon `space-between` se dayein |
| **Inputs** | **Underlined** — `border-bottom: 1px` line-strong, transparent background, **20px sans weight 500**. Focus par underline copper |
| **Field labels** | Mono **10px**, `0.1em` tracking, uppercase, stone |
| **Cards** | Sand fill, **`border-top: 3px`** brand colour ka, aur koi border nahi. Hover `translateY(-3px)` + fill warm. Chaar cards ki row mein top border positionally step karta hai: amber → copper → stone → ink |

**Deliberate overrides — jahan hum jaan-boojh kar reference se hatte hain**

Reference default hai, contract nahi. Client kuch cheezein alag maang sakta hai, aur wo theek hai — par har divergence **yahan likhi jaayegi, uske reference value ke saath**. Warna agli baar koi (ya koi agent) "reference wins" rule follow karke ise chup-chaap revert kar dega. Ye list ke bahar koi bhi divergence ek bug hai.

| Token | Reference | **Hum** | Kyun |
|---|---|---|---|
| `--color-surface-dark` | `#191918` warm near-black | **`#362419` dark coffee brown** | Client ki direct maang (2026-09-09). Warm paper palette ke saath coffee brown behtar baithta hai; contrast bana rehta hai — `ink-invert` **14.0:1**, `ink-invert-muted` **7.5:1** |
| `--gradient-dark` | `#26241f → #100f0e` | **`#43301f → #1f1309`** | Upar wale override ke saath consistent coffee ramp |
| **Input font-size** | 20px / weight 500 | **15px / weight 400** | Reference ka 20px ek teen-field marketing form ke liye hai. 60-field admission form par 20px semibold chillata hai aur har form ek screen lamba kar deta hai. Data entry ko density chahiye |
| **Field label** | mono 10px / `0.1em` | **mono 11px / `0.08em`** | 10px ek marketing eyebrow hai. Yahan wo har field ke upar hai, aur 10px par wo squint hai |
| **Button label** | mono 14px / `0.04em` | **mono 13px / `0.04em`** | Hero CTA ke liye 14px theek, toolbar ke liye bhaari |

> **Teen palettes (`schoolopedia`, `meadow`, `lagoon`) reference mein nahi hain** — reference ka ek hi palette hai. Wo is plan ki apni addition thi. Mechanism rakha ja sakta hai, par `meadow` aur `lagoon` ke values **kahin se derived nahi hain** — Q-17 par sign-off chahiye, ya unhe drop kar do.

**Layout bhi reference se aata hai**, sirf rang nahi — ye wo hissa hai jo aksar chhoot jaata hai:

| Cheez | Reference se kya lena hai |
|---|---|
| **Page ki chaudai** | Content ek max-width container mein, kinare par chipka hua nahi. Wahi container har screen par |
| **Header band** | Upar ek band — school ka naam/logo bayein, actions dayein, neeche patli border. Har page par wahi shape |
| **Section rhythm** | Heading → patli rule → content. Spacing scale reference ki hai, har screen ki apni nahi |
| **Card grid** | Stat/feature cards even grid mein, sand fill + 3px top border se alag hote hain — shadow se nahi |
| **Table** | Header row ka apna fill, row separator sirf horizontal, vertical grid lines nahi |
| **CTA / button** | Flat copper block, mono uppercase label, square, 48px. Ek page par ek primary |
| **Typography scale** | **Sab `Geist`** — heading sans weight 500 tight-tracked, body sans, label/button `Geist Mono` uppercase tracked. **Koi serif face nahi** |

**Rationale:** Tailwind + CSS variables is design language ke liye seedha fit hai — palette switch ka matlab hai `:root` par variable set badalna, aur Tailwind theme unhi variables ko padhta hai (`--color-*`), isliye ek hi source of truth rehta hai.

Blade components isliye zaroori hain kyunki utility classes apne aap consistency nahi dete — 917 legacy Blade views isi ka nateeja the. Screen `<x-form.field>` compose karti hai; wo component label, input, error aur helper ko ek jagah rakhta hai, isliye "form kehta hai 1 field galat hai par border kahin red nahi" wala bug likha hi nahi ja sakta.

**Consequences:**

- **Screen mein hex value likhna banned.** Colour `var(--color-...)` se aata hai. Ek CI grep test source sweep karta hai
- **Radius sirf token se.** Wahi CI test `rounded-lg` type classes bhi pakadta hai
- Phone, date aur address fields ke apne components hain aur wo **mandatory** hain — dus digit typed, `+91` painted; `dd/MM/yyyy` in, `Y-m-d` out; State → District → City → PIN. Ye product ke niyam hain, screen ki choice nahi
- **Har page responsive hai — desktop, tablet, mobile.** ADR-018. Reference ka layout teenon widths par hold karna chahiye, sirf desktop par nahi
- `<x-table data-stack>` phone par ek card per row banati hai, aur har body cell ka `data-label` uske heading se aata hai — `<x-table>` ye column definition se khud karta hai
- **Reference repo mein rehta hai** (`design/reference/` — uski apni CSS aur markup, aur screenshots), taaki "reference kya kehta tha" ek yaad-daasht na ho. Naya screen banate waqt uska closest reference page saath khola jaata hai. **Reference dekhe bina design build karna is ADR ka violation hai**, chahe description kitni bhi detailed lage — v3.3 mein wo galti ho chuki hai aur uska nateeja ek poora rebuild tha
- Tailwind ka JIT build Vite se — **par ye asset build hai, application nahi.** `npm run build` sirf CSS aur thoda JS (Alpine, Livewire) deta hai

**Alternatives rejected:** Plain CSS (200 screens par utility layer ka fayda chhod dena). Bootstrap 5 (square/flat/mono look ke liye poora override). Filament (apna design system laata hai — ADR-007).

---

### ADR-017 — Controlled vocabularies in one `lookups` table

**Decision:** Gender, category, blood group, religion, mother tongue, guardian relationship aur occupation — sab ek `lookups` table mein. Columns unke **id** rakhte hain (`students.gender_id`, `student_guardian.relationship_id`, `guardians.occupation_id`).

**Do tier, `school_id` se:** `NULL` = national catalogue jo har school ko milta hai (22 scheduled languages, reservation categories, aath blood groups). Set = us school ke apne additions.

**MySQL note:** Postgres ka `NULLS NOT DISTINCT` yahan nahi hai — do national rows same `(NULL, type, code)` par unique index ko chakma de jaate. Isliye table par ek **generated column** hai:

```sql
school_scope BIGINT UNSIGNED AS (COALESCE(school_id, 0)) STORED,
UNIQUE KEY uq_lookup (school_scope, type, code)
```

**Sabse zaroori niyam: API aur UI sirf `code` bolte hain, `id` kabhi nahi.** Id ek database ke andar hi stable hai. Ek rule jo EWS students ke baare mein hai, use database rebuild ke baad bhi wahi matlab rakhna hai — `category_id = 4` nahi rakhta, aur chup-chaap galat ho jaata hai. Isliye: **codes andar-bahar, ids sirf column mein.**

**Consequences:**

- Har list query par vocabulary resolve karni padti hai. `LookupCatalogue` poora catalogue (~100 rows) ek request ke liye cache mein rakhta hai, to 50 students ke 250 codes bina extra query ke resolve hote hain
- API `{ code, label }` deti hai, bare string nahi. Blade `<x-lookup-select type="religion">` se render hota hai — list server par banti hai, isliye school ki nayi value turant dikhti hai
- Retire hota hai, delete nahi (`is_active`). Jo record pehle se wo value rakhta hai wo resolve hota rehta hai, bas naye logon ko offer nahi hota

**Jo jaan-boojh kar bahar rakhe:** `students.status` aur `enrollments.status`. Ye vocabulary nahi, **state machine** hain — code inpar branch karta hai (muted row, dashboard counts, TC flow). Settings se "SUSPENDED" jud jaata to system ko pata hi nahi hota usse kya karna hai. Unpar CHECK constraint hi sahi jagah hai.

---

### ADR-018 — Har page responsive: desktop, tablet, mobile

**Decision:** **Har page** teen widths par kaam karega — desktop, tablet aur mobile. Ye ek quality pass nahi hai jo baad mein hota hai; ye har screen ki **acceptance condition** hai. Ek screen jo sirf desktop par theek dikhti hai, wo adhoori hai — "done" nahi.

**Teen breakpoints, teen zimmedariyan:**

| Band | Width | Design target | Layout kya karta hai |
|---|---|---|---|
| **Mobile** | 360-767px | **360px** par design karo | Ek column. Sidebar ek drawer ban jaata hai (scrim ke saath, `position: fixed`). Table `data-stack` se ek card per row. Filter panel band, button par count. Long form `fullscreen` modal. Page header: ek action heading ke saath, do ya zyada apni row mein edge-to-edge |
| **Tablet** | 768-1023px | **768px** par check karo | Do column jahan content deta hai. Sidebar collapsed rail (icon-only) ya drawer — dono acceptable, par poore app mein ek hi. Table horizontal scroll par jaati hai (stack nahi), identity column pinned. Modal card rehta hai |
| **Desktop** | 1024px+ | **1280px** par design karo | Reference ka poora layout — sidebar khula, content max-width container mein, multi-column forms, table poori |

**Rationale:** Client is product ko **phone par review karta hai** — layout faults screen-by-screen report hote rahe hain: crushed title, ragged half-width fields, placeholder jo prompt karna band kar deta hai, buttons jo edge se 12px pehle ruk jaate hain. Wo saare round trips is ek niyam se sasta hote hain: 360px ko first-class width maano, baad ka pass nahi.

Tablet isliye alag likha hai kyunki wo aksar chhoot jaata hai — log desktop aur phone dekhte hain aur maan lete hain ki beech mein apne aap theek hoga. 768px par aksar wahi layout tootta hai: sidebar jagah kha jaata hai, do-column form crush hota hai, aur table na stack hoti hai na comfortably scroll.

**Consequences:**

- **Har screen ki review teen widths par hoti hai** — 360, 768, 1280. Ye Definition of Done (Section 14) ka ek item hai, aur PR par screenshot maanga jaata hai
- **Dusk responsive smoke test** primary screens par teenon viewports mein CI mein chalta hai — page horizontally scroll na kare, aur primary action click ho sake
- **Faults families mein aate hain.** Ek file mein ragged field mili to uske siblings bhi wahi bug rakhte hain — sweep karo, ek jagah fix mat karo
- **Body kabhi horizontally scroll nahi karti.** Wide content (table, timetable, code) apne `overflow-x` container ke andar scroll karta hai
- **Matrix screens exception hain, chhoot nahi** — register, timetable aur monthly sheet phone par stack nahi hote (row across hi information hai). Wo horizontal scroll + pinned identity column lete hain, aur ye jaan-boojh kar decide hota hai, bhoolkar nahi
- Print templates (ADR-005) is ADR ke bahar hain — unka target A4 hai, viewport nahi

---

### ADR-019 — Board (CBSE / ICSE) ek profile hai, code nahi

**Decision:** **CBSE aur ICSE/ISC dono supported hain.** Board ek **effective-dated profile** hai jo school par set hota hai (zaroorat pade to class par override), aur wo drive karta hai:

- grade scale aur grade bands (ADR-011 ke tehat versioned)
- assessment components aur unka weightage — internal / external, aur co-scholastic areas jahan board unhe maangta hai
- subject organisation — board subject code, aur group membership + group-wise minimum
- result computation rules — aggregate mein kaunsa subject counted hai, "best of N", absent handling, eligibility (attendance shart samet)
- report card / marksheet template
- TC aur baaki statutory certificate formats (ADR-005)
- board-facing exports — registration, candidate list, UDISE+ / APAAR

**Result engine board-agnostic hai; wo profile padhta hai.**

**Rationale:** Board rules teen properties rakhte hain jo teenon hardcoding ke against hain: wo **school se school badalte hain** (ek hi product do board ke schools ko bechna hai), **saal se saal badalte hain** (circular se scheme revise hoti hai), aur wo **legal output** produce karte hain (marksheet, TC) jo baad mein regenerate karna padta hai — bilkul waisa ka waisa.

Agar `if (board === 'CBSE')` result engine mein ghus gaya, to teen cheezein ek saath tootti hain: doosra board ek rewrite ban jaata hai, purana marksheet naye scheme se regenerate hone lagta hai (ADR-011 ka poora point khatam), aur ek circular change 20 files chhoo jaata hai.

**Consequences:**

- Schema mein `boards`, aur ek **effective-dated `board_profile_version`** — grade scale, assessment components, subject groups, aggregate rules uske andar. P0 ka design deliverable
- **`if (board == …)` result, marksheet, TC ya certificate code mein banned.** Branch profile ki value par hota hai, board ke naam par nahi. Naya board add karna ek **data row** hona chahiye, ek code change nahi — aur ye ADR ka poora point hai
- Har board-derived number ka source `docs/rules/` mein circular reference ke saath likha hoga (ADR-015). "Ye number sahi lag raha tha" ek acceptable source nahi hai
- Marksheet aur TC ke **board-wise template variants** honge — ek template ke andar flags nahi
- Testing: **dono boards ka ek-ek full-term result fixture**, aur dono par regenerate-identical test (grade scale ka naya version banao, purani marksheet na badle)
- Board portal exports (registration / candidate list) apne module mein rehte hain, result engine ke andar nahi
- **Q-20** khula hai: is school ka board kaun sa hai, aur dono din 1 se chahiye ya nahi. Schema dono ko support karega chahe jawab kuch bhi ho; sirf P5 ka build aur test scope badalta hai

**Alternatives rejected:** Ek board hardcode karna (doosra board = rewrite; aur circular change bhi rewrite). Board rules har module mein bikher dena (result, marksheet aur TC teen jagah apne-apne rules rakhte, aur teenon drift karte).

---

### ADR-020 — Teacher assistant baad mein, uska knowledge base aaj se

**Decision:** Teachers ke liye ek **guided assistant (chatbot)** — jo teacher ko uske kaam mein guide kare jab kuch atak jaaye — **is project ke scope mein nahi hai** (NG-9). Par uska **knowledge base din 1 se banega**, har module ke saath, aur wo har module ka ek **explicit deliverable** hai — Definition of Done ka item, optional documentation nahi.

**Rationale:** Ye bilkul wahi pattern hai jo ADR-002 ne API ke saath liya: **consumer baad mein aata hai, uska substrate aaj banta hai** — kyunki baad mein banane ka matlab hai 26 modules dobara kholna, jab unka context ja chuka hoga.

Ek assistant ki quality uske **corpus** se aati hai, model se nahi. Aur corpus tab tak likha hi nahi jaata jab tak wo kisi ka aaj ka kaam na ho: "documentation baad mein" ka nateeja hamesha "documentation kabhi nahi" hota.

Aur ye content waise bhi chahiye. Training aur role-wise user manuals already P9 mein ek bada block hain — aur P9 ka block hamesha compress hota hai. Usi content ko module ke saath likhne se **teen cheezein ek kaam se milti hain**: in-app help, training manual, aur assistant ka corpus.

**Kya banta hai — aaj:**

| Cheez | Kahan | Kab |
|---|---|---|
| **Task guides** — "kaise karein": attendance mark karo, marks enter karo, galat entry correct karo, homework assign karo | `docs/help/<module>/*.md`, structured front-matter ke saath — module, role, required ability, screen route, keywords | Module ke saath |
| **Rule answers** — "kya allowed hai": marks lock ke baad edit, waiver kaun de sakta hai, attendance backdate | `docs/rules/` — ye already ADR-015 ka output hai, bas ab wo consumable shape mein likhi jaayegi | Spec ke saath |
| **Error explanations** — har user-facing error ka matlab aur uska fix, error code se linked | Error catalogue (P1) | Module ke saath |
| **Question log** — teachers ne actually kya poocha aur jawab kya nikla, module + screen tag ke saath | Support / complaint log (P7), usse pehle manual | Go-live se |

**Kya nahi banta — aaj:** koi LLM, koi vector database, koi embedding pipeline, koi retrieval layer, koi bot UI. Ye baad ka decision hai, aur ise aaj ka schema ya stack constrain nahi karna chahiye.

**Consequences:**

- **Har module ke DoD mein ek help-content item hai.** Ye is ADR ka enforcement hai — iske bina ye sirf ek achhi neeyat reh jaati hai
- **Help content code ke saath versioned hai.** Screen badli to usi PR mein uska help doc badlega. **Ek assistant ke liye stale content, no content se bura hai** — wo confidently galat jawab deta hai, aur teacher usi par bharosa karke aage badh jaata hai (R-22)
- Content **structured hai, prose ka dher nahi.** Front-matter ka metadata (module, role, ability, route, keywords) baad mein do kaam karta hai: retrieval, aur **permission-aware filtering**
- **Corpus mein kabhi student ya staff ka data nahi jaayega.** Ye product aur rules ke baare mein hai, records ke baare mein nahi. Aur jab assistant banega, wo **teacher ki apni permissions ke andar** chalega — ek assistant jo permission bypass kar de wo ek data leak hai, feature nahi (§8.9, R-7)
- Content **English source strings** hain, i18n ke through display (Rule: repo English). Teacher Hinglish mein poochega — wo assistant ke understanding layer ka kaam hai, corpus ka nahi
- P9 ka training block ab content **assemble** karta hai, zero se likhta nahi — ye us phase ka risk kam karta hai
- In-app help drawer (P2) isi content ko padhta hai. Yaani corpus ka **aaj ek user hai**, sirf ek future bot nahi — aur yahi wo cheez hai jo use zinda rakhti hai

**Alternatives rejected:** Baad mein ek documentation sprint (26 modules ka context tab tak ja chuka hoga, aur wo sprint hamesha cut hota hai). Wiki / Notion mein content rakhna (code se drift karta hai aur drift dikhta nahi). Assistant ko seedha database par chhod dena ("kaise karein" ka jawab data mein hai hi nahi, aur permission boundary toot-ti hai).

---

## 5. Target Stack

| Layer | Choice | Kyun |
|---|---|---|
| Framework | **Laravel 12 (LTS-track)** | Active support. P1 kickoff par latest stable verify karo — Q-9 |
| Runtime | **PHP 8.4** | Typed properties, enums, performance |
| Database | **MySQL 8.4 LTS**, InnoDB, `utf8mb4` | ADR-014 |
| Application shape | **Ek app, do surfaces** — Blade/Livewire + `/api/v1` | ADR-002 |
| Screens | **Blade + Livewire 3** | ADR-007 |
| Local interactivity | **Alpine 3** (Livewire ke saath aata hai) | Dropdown, modal, tab — server trip ki zaroorat nahi |
| Styling | **Tailwind 4 + CSS custom properties** | ADR-016 |
| Component library | **Blade components** (`resources/views/components/`) | ADR-016 |
| Icons | **Blade Icons** (Lucide set) | Inline SVG, koi icon font nahi |
| Screen auth | **Session guard**, HttpOnly cookie + CSRF | ADR-003 |
| API auth | **Sanctum personal access tokens** | ADR-003 |
| Authorization | **Named Gates/Policies**, DB-backed roles | ADR-004 |
| Validation | **FormRequest classes** — Livewire wahi rules use kare | Ek jagah, do surfaces |
| Controlled vocabularies | **`lookups`** — national + per-school, code bolti hai | ADR-017 |
| Business logic | **Service + Action classes, module contracts** | ADR-008 |
| Module boundaries | **Deptrac in CI** | ADR-008 enforcement |
| Domain events | **Laravel events + queued listeners** | ADR-008 |
| ORM | **Eloquent + query scopes** | Raw SQL sirf justified performance case mein |
| Money type | **`decimal(12,2)`** | Exact. **Never float** |
| Financial records | **Append-only ledger** | ADR-009 |
| Document numbering | **Central `DocumentNumberService`** | ADR-010 |
| Feature flags | **Laravel Pennant** | ADR-013 |
| Asset build | **Vite 7** — sirf CSS + Alpine/Livewire JS | Application nahi, asset pipeline |
| Tables | **Livewire component + server pagination** | `<x-table>` + `#[Url]` filters |
| Charts | **Chart.js** (Alpine wrapper) | Halka, koi React dependency nahi |
| PDF | **Gotenberg / Browsershot** | ADR-005 |
| Excel | **maatwebsite/excel** | Server-side |
| Queue | **Redis + Horizon**, tiered | Section 8.4 |
| Cache / session | **Redis** | — |
| Realtime | **Laravel Reverb + Echo** | Self-hosted WebSockets, chat aur notifications |
| SMS / WhatsApp | **MSG91 + WhatsApp Business API** | India-focused |
| Payment gateway | **Razorpay** (primary) | India-focused — Q-7 |
| API contract | **OpenAPI (Scramble)** | Future mobile app ke liye single source |
| File storage | **Private disk + signed short-lived URLs** | Section 8.7 |
| Search | **InnoDB `FULLTEXT`** | Meilisearch baad mein agar zaroorat pade |
| Read model | **`rpt_*` summary tables + scheduled refresh** | Section 8.5 |
| Testing | **Pest** (unit + feature), **Livewire test helpers**, **Dusk** (critical flows) | — |
| Static analysis | **Larastan level 8** (greenfield — koi baseline debt nahi) | Naya code loose na ho |
| Error tracking | **Sentry** | Section 8.6 |
| App health | **Laravel Pulse + Horizon** | Queues, slow queries, slow jobs |
| Logging | **Structured JSON** (request id, user id, school id, session id) | Section 8.6 |
| Load testing | **k6** | Peak scenarios |
| Version control | **Git + PR review + CI** | Din 1 se |
| Secrets | **`.env.example` + secret manager** | Repo mein kabhi nahi |

> **Larastan level 8 din 1 se.** Greenfield ka ek chhota par asli fayda: koi legacy baseline nahi hai, isliye strictest setting shuru se possible hai. Baad mein level badhana practically kabhi nahi hota.

> **Jo is stack mein jaan-boojh kar nahi hai:** React / Vue / koi SPA framework, TypeScript, MUI, TanStack Query ya Table, react-hook-form, Zod, React Router, axios, Vitest, `config/cors.php`, Sanctum stateful domains, generated TS types. Ye sab tab chahiye hote hain jab frontend ek alag application ho — ADR-002 ke baad inka koi kaam nahi. Inme se kisi ko wapas laane ka matlab hai ADR-002 dobara kholna, chup-chaap ek package add karna nahi.

---

## 6. Data Model & Schema Design

> Greenfield mein **schema hi wo decision hai jo baad mein badalna sabse mehnga hai.** P0 ka 4–5 hafta yahin jaata hai, aur wo sahi investment hai.

### 6.1 Design principles

| Principle | Matlab |
|---|---|
| **Har business table par `school_id`** | ADR-012. `NOT NULL`, FK, global scope se enforced, CI test se verified |
| **Har academic record par `academic_session_id`** | Saal-wise data isolation. "Current session" kabhi implicit na ho |
| **InnoDB, hamesha** | Har migration mein explicit. CI ek non-InnoDB table par fail karta hai |
| **Money kabhi mutable nahi** | Ledger entries append-only (ADR-009). Balance derived. `decimal(12,2)` |
| **Master data versioned** | ADR-011. Transaction apne rule-version ko point kare |
| **Board profile versioned** | ADR-019. `schools.board_id`, class-level override possible; grading aur assessment rules profile version se aate hain, code se nahi |
| **Soft delete sirf jahan zaroorat ho** | Har table par blanket soft-delete query bugs paida karta hai. Financial records delete hote hi nahi (reversal hota hai) |
| **FKs har relation par** | InnoDB mein ye free hai. Orphan rows database level par rok do |
| **`created_by` / `updated_by` har mutable table par** | Audit trail ka base |
| **Vocabularies lookup table se, state machines CHECK se** | ADR-017. `ENUM` column type use nahi hoga |
| **Timestamps `datetime(3)`, UTC mein store** | `timestamp` type se bacho — 2038 aur implicit TZ conversion. Display par IST |
| **`utf8mb4` everywhere** | Naam, address aur notes mein Hindi/Bangla aur emoji dono aate hain |

### 6.2 Core entities (P0 mein design honge)

```
School ──┬── AcademicSession ──┬── SchoolClass ── Section
         │                     │        │
         │                     │        └── Subject (via class_subject)
         │                     │
         │                     ├── Student ──┬── Guardian
         │                     │             ├── StudentDocument
         │                     │             └── Enrollment (student × session × class × section)
         │                     │
         │                     ├── Staff ──── StaffAssignment (class teacher / subject teacher)
         │                     │
         │                     └── FeeStructureVersion ── FeeLedgerEntry
         │
         └── User ── Role ── Ability
```

**Sabse important design decision:** `Enrollment` ko ek first-class entity banao — `Student` ko directly `class_id`/`section_id` mat do. Student ek permanent identity hai; uski class har saal badalti hai. Legacy mein ye galat tha aur isliye promotion, historical reports aur "pichle saal ka marksheet" sab tedhe the.

**`schools` table single-school deployment mein bhi rahegi** — usme ek row hoga. Wo row bekaar nahi hai: school ka naam, logo, address, affiliation number, principal ka naam — ye sab har marksheet, TC aur receipt header par chhapte hain, aur unhe settings se badalna aata hai. **Board bhi wahin baithta hai** (`schools.board_id`), aur uska effective-dated profile grading, assessment structure aur template variants deta hai (ADR-019, §2.5) — class-level override ke saath, un schools ke liye jo do board chalate hain.

### 6.3 Financial model (sabse zyada dhyan yahan)

```
FeeStructureVersion   (effective_from, effective_to)   ← ADR-011
        │
        ▼
FeeAssignment  (student × session × structure_version)
        │
        ▼
FeeLedgerEntry   type: charge | payment | discount | fine | waiver | adjustment | reversal
                 amount (decimal 12,2, signed)
                 reference (receipt_id, gateway_txn_id, …)
                 posted_at, created_by
                 reversal_of_id  (nullable, self-FK)
        │
        ▼
Balance = SUM(entries)   ← derived, cached, invalidated on FeePaymentRecorded
```

**Rules jo enforce honge:**
- Ledger entry kabhi `UPDATE` ya `DELETE` nahi hoti — model events exception fenkte hain, aur **production DB user ke paas in tables par `UPDATE`/`DELETE` grant nahi hai**
- Har `payment` entry ka ek receipt number hai jo `DocumentNumberService` se aaya (ADR-010)
- Reversal ek nayi entry hai jo original ko `reversal_of_id` se point karti hai
- `decimal(12,2)`, kabhi float nahi
- Ledger insert hamesha ek transaction ke andar, aur us transaction mein document number bhi

### 6.4 Naming conventions

| Cheez | Convention |
|---|---|
| Tables | `snake_case`, plural — `students`, `fee_ledger_entries` |
| Pivot | Alphabetical singular — `class_subject` |
| PK | `id` (`bigint unsigned auto_increment`) |
| FK | `<singular>_id` — `student_id` |
| Booleans | `is_` / `has_` prefix — `is_active` |
| Timestamps | `<verb>_at` — `posted_at`, `published_at`. `datetime(3)`, UTC |
| Money | `<name>_amount`, `decimal(12,2)` |
| Index | `idx_<table>_<cols>`, unique `uq_<table>_<cols>`, FK `fk_<table>_<col>` |
| Read model | `rpt_` prefix — `rpt_fee_ledger_daily` |
| Legacy `sm_` prefix | **Nahi.** Wo InfixEdu ki cheez thi |

### 6.5 Scoping enforcement — MySQL mein RLS nahi hai

PostgreSQL RLS `school_id` par ek doosri safety net deta — agar koi global scope bypass ho jaaye (raw query, console command, `withoutGlobalScopes()`), DB khud rok deta. **MySQL mein wo layer available nahi hai** (ADR-014).

Iska matlab: scoping ki poori zimmedari application par hai, aur usko convention ki tarah treat karna kaafi nahi. Teen control:

1. **`BelongsToSchool` + `BelongsToSession` traits** — global scope + `creating` par auto-fill. Har business model inhe use karta hai
2. **Ek CI test suite** jo har business model par chalti hai: do schools ka data seed karo, school A ke user ke roop mein har model ka `::count()` maaro, aur assert karo ki B ka ek bhi row nahi aaya. Naya model add karna aur is list mein na hona = test failure (registry par assert)
3. **`withoutGlobalScopes()` ka grep test** — usage allowed hai (rollover, admin console), par har call site par ek `// scope-exempt: <reason>` comment mandatory hai, aur bina comment wala call CI fail karta hai

> Ye teen milkar RLS ke barabar nahi hain, aur ye plan wo dava nahi karta. Ye MySQL choose karne ki asli keemat hai — aur single-school deployment mein us keemat ka blast radius chhota hai (galat session ka data, cross-school leak nahi). Multi-school kabhi activate hua to Q-4 par ye dobara khulega.

---

## 7. Delivery Surfaces — Livewire kahan, Blade kahan, API kahan

> Ise galat kheencha to marksheet ko browser se print karwane ke chakkar mein mahine kho jaayenge — aur ek 40-student marks grid ko har keystroke par server bhejne ke chakkar mein aur mahine.

### 7.1 Livewire component (stateful screens)

| Area | Kyun Livewire |
|---|---|
| **Saari list screens** | Filter, sort, server pagination, column toggle. `#[Url]` se state URL mein |
| **Admission / multi-step forms** | Step state server par, autosave, resume. Validation wahi FormRequest rules |
| **Attendance grid** | Mark-all-present default, bulk save ek action se, offline-tolerant draft |
| **Marks entry grid** | Keyboard-first, per-subject validation, autosave per row (per cell **nahi** — ADR-007) |
| **Fee collect screen** | Student search → dues → allocation → mode → confirm. Har step server-validated |
| **Bulk import preview** | Upload → validate → preview → commit. State server par rehta hai |
| **Dashboards** | Widget, filter, drill-down |
| **Chat** | Reverb + Livewire events |

### 7.2 Plain Blade (koi component state nahi)

| Area | Kyun Livewire nahi |
|---|---|
| **Login, logout, password reset** | Ek form POST. Livewire yahan sirf attack surface hai |
| **Public website pages** | SEO + full-page cache. ADR-006 |
| **Chhote settings forms** | Ek POST, ek redirect, ek flash message |
| **Print templates** | ADR-005 — inhe browser render karta hi nahi, PDF service karti hai |

### 7.3 Server-rendered artifacts (koi interactivity nahi)

| Area | Kyun |
|---|---|
| **Marksheet / report card PDF** | Pixel-exact A4. ADR-005 |
| **Transfer Certificate (TC)** | Legal document |
| **Student ID card** | Print layout, bulk batch printing |
| **Fee receipt / invoice** | Financial document |
| **Excel exports** | Server par generate, queue par, download link |
| **Payment gateway callbacks** | Server-to-server. Kabhi UI ke through mat le jao |
| **Email / SMS templates** | Server-side render |

### 7.4 `/api/v1` (future mobile)

| Rule | Matlab |
|---|---|
| **Har MVP module ka API surface uske screens ke saath banega** | Baad mein nahi. ADR-002 |
| **Resources domain-shaped** | Ek endpoint jo sirf ek screen ka layout serve kare, review mein reject |
| **Wahi service, wahi Policy, wahi FormRequest rules** | API controller Livewire component jitna hi patla hai |
| **Versioned din 1 se** | `/api/v1`. Breaking change = `v2`, ya mobile ka purana build tootega |
| **Auth: Sanctum token** | ADR-003 |
| **OpenAPI mein documented** | Scramble se generate, CI mein diff |

### 7.5 Repository layout

**Ek repo, ek application, root par.** Laravel app hi repo hai — koi nested `app-folder/`, koi second package, koi archive folder nahi.

```
<repo root>              Laravel 12 — the whole application
├── app/                 Modules/, Support/, Providers/
├── resources/           views (components, layouts, modules, print, public), css, js
├── routes/              web.php, public.php, api.php, console.php
├── database/            migrations, seeders, factories
├── tests/               Unit, Feature, Livewire, Browser
├── design/              approved screen designs
│   └── reference/       design reference screenshots (ADR-016)
├── docs/                schema notes, business rule specs (ADR-015), runbooks
├── PROJECT_PLAN.md      this file — the why and what
├── TASKS.md             module-wise task breakdown — the what next
└── SETUP.md             local dev environment (Section 13.1)
```

> `docs/` aur `design/` app ke bagal mein rehte hain, `app/` ke andar nahi — wo deploy artifact ka hissa nahi hain. `PROJECT_PLAN.md`, `TASKS.md` aur `SETUP.md` root par isliye hain ki repo kholte hi dikhein.

### 7.6 Application structure

```
<repo root>
├── app/
│   ├── Modules/
│   │   ├── Core/                      # School, AcademicSession, User, Role, Ability, Lookup
│   │   ├── Students/
│   │   │   ├── Contracts/             # doosre modules sirf ye dekh sakte hain
│   │   │   ├── Events/
│   │   │   ├── Domain/                # entities, value objects, calculators
│   │   │   ├── Models/                # sirf is module ke andar
│   │   │   ├── Services/              # business logic — ek hi jagah
│   │   │   ├── Http/
│   │   │   │   ├── Requests/          # FormRequest — Livewire aur API dono ke rules
│   │   │   │   ├── Controllers/Api/   # JSON surface
│   │   │   │   └── Resources/
│   │   │   ├── Livewire/              # screen components
│   │   │   └── Listeners/
│   │   ├── Attendance/
│   │   ├── Fees/
│   │   └── ...                        # ek folder per module group
│   ├── Support/                       # DocumentNumberService, SessionContext, LookupCatalogue
│   └── Providers/
├── resources/
│   ├── views/
│   │   ├── components/                # <x-button>, <x-form.field>, <x-table>, … (ADR-016)
│   │   ├── layouts/                   # app, auth, public, print
│   │   ├── modules/<module>/          # module ki Livewire views
│   │   ├── print/                     # PDF templates (ADR-005)
│   │   └── public/                    # website CMS templates (ADR-006)
│   ├── css/app.css                    # tokens (:root) + Tailwind layers
│   └── js/app.js                      # Alpine + Livewire + Echo. Bas
├── routes/
│   ├── web.php                        # authenticated screens
│   ├── public.php                     # guest / CMS
│   ├── api.php                        # /api/v1
│   └── console.php
├── database/migrations/
├── tests/
│   ├── Unit/                          # services, calculators
│   ├── Feature/                       # HTTP + API
│   ├── Livewire/                      # component tests
│   └── Browser/                       # Dusk — critical flows
├── design/                            # screen designs + design/reference/ screenshots
└── docs/                              # schema notes, business rule specs, runbooks
```

**Rule:** har module folder self-contained — apne models, services, requests, API controllers, Livewire components. Views `resources/views/modules/<module>/` mein (Blade ka namespace resolution isi ko pasand karta hai). Shared cheezein `Support/` aur `views/components/` mein hi. Ye ADR-008 ka structural mirror hai.

---

## 8. Cross-Cutting Architecture & NFRs

> Ye cheezein kisi ek phase ki nahi hain — har phase mein carry hoti hain. ERP mein failure yahin hoti hai: features ban jaate hain, cross-cutting concerns reh jaate hain.

### 8.1 Module boundaries

**Rules (CI mein enforced — Deptrac):**

- `Modules\Exams` kabhi `Modules\Fees\Models\LedgerEntry` import nahi karega — `FeesService` contract use karega
- Ek module doosre ke tables par direct join nahi karega. Zaroorat pade to read model (8.5)
- Shared entities (`School`, `AcademicSession`, `Student`, `User`, `Lookup`) `Modules\Core` mein — sabke liye readable
- **Blade views bhi boundary ke under hain** — ek module ki view doosre module ka model resolve nahi karti. View ko jo chahiye wo component ya service se milta hai
- Naya cross-module dependency = PR mein explicit justification

**Event catalogue** ek file mein maintain hoga: event ka naam, payload shape, consumers.

### 8.2 Non-functional requirements (SLOs)

| Concern | Target | Kyun ye number |
|---|---|---|
| List screens (p95) | < 800 ms | Clerk din mein 200 baar khol raha hai |
| Livewire action round-trip (p95) | < 400 ms | Filter badalna ya row select karna — isse dheema "laggy" mehsoos hota hai |
| Fee collect save (p95) | < 1.5 s | Counter par parent line mein khada hai |
| Marks grid save (40 students) | < 2 s | Teacher ek baithak mein poori class enter karta hai |
| Attendance mark (full section) | < 1 s | Roz 9 baje sab teachers ek saath |
| Livewire payload per request | < 100 KB | Grid screens par ye asli budget hai (ADR-007) |
| Availability (school hours 7am–6pm IST) | 99.5% | Planned maintenance sirf Sunday |
| **RPO** (max data loss) | ≤ 15 min | **binlog on** + nightly dump |
| **RTO** (max downtime) | ≤ 2 hours | Restore runbook rehearsed |
| Peak concurrency — fee counter | 120 staff sessions | Fee due date ka peak |
| Peak concurrency — result publish | 800 parents | Result din ka spike — Q-11 se confirm |
| Sync export limit | 5,000 rows | Usse bada = queue par, download link |

> **Peak events teen hain:** result publish day, fee due date, admission open. Load test in teeno ke against chalega — average traffic par nahi. Livewire ke saath load test mein **request count** bhi dekhna hai, sirf latency nahi: ek screen jo har keystroke par server jaati hai, wo 800 parents par apne aap ek DoS hai.

### 8.3 Academic session rollover (year-end close)

Ye ERP ka **period close** hai — saal ka sabse risky din. Ek hi raat mein har student, har ledger aur har class ka state badalta hai.

1. **Dry-run preview** — kaun promote, kaun detain, kiska due carry. Approve hone ke baad hi execute
2. **Immutable snapshot** closed session ka — fee ledger, marks, attendance summary
3. **Opening balance** — unpaid dues aging ke saath naye session mein carry forward, **ledger entries ke roop mein** (ADR-009), silent column copy nahi
4. Enrollment rollover — naya `Enrollment` row per student per session (6.2)
5. Staff assignment aur salary template rollover
6. Library, inventory, transport, dormitory year cutoff
7. **Session close** — closed session ke financial aur exam data par write **deny by default**. Reopen ek alag ability (`session.reopen`) ke peeche, audited

> MySQL mein DDL transactional nahi hai (ADR-014) — isliye rollover ka koi step schema nahi chhuta. Rollover sirf data likhta hai, ek transaction ke andar, chunked.

### 8.4 Queue tiers

Ek hi queue par sab daalna sabse aam galti hai — ek bada export saare SMS block kar deta hai.

| Queue | Kya chalta hai | Rules |
|---|---|---|
| `money` | Gateway webhooks, ledger posting, receipt generation | Highest priority. Retry with backoff. Fail → dead-letter **+ immediate alert** |
| `notify` | SMS / WhatsApp / email / push | **Idempotency key per (recipient, template, reference)** |
| `reports` | Exports, bulk marksheet, tabulation, **`rpt_*` refresh** | Long timeout, low priority |
| `imports` | Bulk student / attendance / marks import, onboarding seed | Chunked aur resumable |

**Rule:** har listener idempotent; jahan double-run ka side effect hai wahan unique-job lock.

### 8.5 Reporting read model

OLTP tables par heavy report queries mat maaro.

MySQL mein materialized views nahi hain (ADR-014), isliye ye **explicit summary tables** hain:

- `rpt_fee_ledger_daily`, `rpt_attendance_monthly`, `rpt_exam_results`, `rpt_defaulter_aging`
- Refresh do tarah se: **event-driven incremental** (jahan possible — `FeePaymentRecorded` par us din ka row update) aur **nightly full rebuild** `reports` queue par (drift ka safety net)
- Har `rpt_*` table par `refreshed_at`; screen wo timestamp dikhati hai, taaki "ye number purana kyun hai" ka jawab screen par ho
- Dashboards aur analytics inhi se; transactional screens live tables se
- Bade exports queue par → file → signed download link
- Read replica baad mein optional — pehle read model, phir hardware

### 8.6 Observability

Iske bina production mein "fee payment fail ho raha hai" ka pata **parent ke phone karne se** chalega.

- **Structured JSON logs** — request id, user id, school id, session id har line par
- **Sentry**, release-tagged. Livewire ke uncaught component errors bhi wahin
- **Laravel Pulse + Horizon** — slow queries, slow jobs, queue depth, failed jobs
- **Synthetic checks** teen critical flows par: login, fee collect, marks save
- **Business metrics dashboard** — aaj ka collection, attendance %, failed webhooks, queue depth, `rpt_*` staleness
- **Alert routing:** money-path job failure aur webhook failure = **turant page karo**. Baaki daily digest

### 8.7 File & document security

Student documents minors ka data hain.

- Saare student/staff documents **private disk** par, sirf **signed short-lived URLs** ke through, policy check ke baad. `public/` mein kabhi nahi
- Upload validation: MIME sniffing (extension par bharosa nahi), extension allowlist, size cap, image re-encode (EXIF strip), bulk uploads par antivirus scan
- **Livewire temporary uploads** apni jagah hain — `livewire.temporary_file_upload` private disk par point kare, aur uske signed URL ki umr chhoti ho. Default config isko public disk par chhod deta hai; wo is app mein galat hai

### 8.8 Rollback playbook

Phased release (ADR-001) ka matlab hai ki rollback ek routine operation hai, emergency nahi.

| Level | Action | Time | Kab |
|---|---|---|---|
| **L1** | Feature flag off (ADR-013) | ~30 sec | Default pehla step |
| **L2** | App deploy rollback (previous tag) | ~15 min | Flag se cover na ho |
| **L3** | DB restore from binlog PITR | hours | **Last resort** — sirf data corruption par |

Har release ke pehle: tagged release + restore point + us release ke flags ki list. Har phase ke exit gate mein ek **rollback drill**.

> MySQL mein migration transactional nahi hai — isliye **har release ke migrations pehle staging par**, aur destructive migration (column drop, type change) ka apna rollback plan likha hua ho. "Rollback = `migrate:rollback`" is project mein ek assumption hai, guarantee nahi.

### 8.9 Data protection (DPDP Act, 2023)

School minors ka data handle karti hai — greenfield mein ye din 1 se design ho sakta hai, jo bahut sasta hai.

- **Consent record** — parental consent capture, aur SMS/WhatsApp ke liye alag communication consent + opt-out (DLT registration ke saath)
- **Purpose limitation** — kaunsa role kaunsa PII field dekh sakta hai, policy mein define (driver ko parent ka phone chahiye, marks nahi)
- **Retention schedule** — alumni data, financial records, documents kitne saal (Q-12). Uske baad archive ya purge, automated
- **Data subject requests** — access / correction / erasure ka admin flow
- **PII anonymization** — staging aur local seed data anonymized/synthetic

---

## 9. Phase Plan

> Har phase ka apna **exit gate** hai. Gate pass nahi hua to agle phase mein mat jao.
>
> **P5 se aage modules independently ship ho sakte hain** — flags ke through (ADR-013).

### Dependency graph

```
P0 Foundation & Domain Design
     │
     ▼
P1 Platform (Laravel 12 + MySQL + Auth + RBAC + API skeleton + Observability)
     │
     ▼
P2 Design System + App Shell + Students
     │
     ▼
P3 Academics + Attendance + Timetable + Homework
     │
     ├──────────────────────────┐
     ▼                          ▼
P4 Fees + Accounts        P6 Support modules
     │                     (Library, Inventory, Transport,
     ▼                      Dormitory, HR/Payroll, Leave)
P5 Exams + Results               │
     │                           │
     ├───────────────────────────┤
     ▼                           ▼
P7 Communication + Portals   P8 Public Site + Online Admission
     │                           │
     └─────────────┬─────────────┘
                   ▼
         P9 Hardening & Go-Live

   ★ MVP go-live gate: P0–P4 complete
```

---

### P0 — Foundation & Domain Design

**Duration:** 4–5 hafte · **Team:** 1 tech lead + 1 dev + BA/PM + school SME

> Greenfield ka sabse important phase. Yahan galti karoge to P4 mein pata chalega.

**Tasks**

- **Repo init** — `laravel/laravel` skeleton repo root par (Section 7.5), module folder scaffold, `docs/` aur `design/` banao
- `.gitignore`, branching, PR rules, CI skeleton
- **`TASKS.md` likho** — is plan ke phases ko module-wise task breakdown mein todo: har task ka ID, points, dependencies, MVP tier aur module ka exit gate. Ye plan ka execution layer hai aur P1 se pehle maujood hona chahiye
- **Local dev environment native on Windows** (PHP 8.4, **MySQL 8.4** on port 3307, Node 22) — `SETUP.md`. Docker Desktop needs admin rights aur is machine par bhaari hai, isliye `docker-compose.yml` staging/production ke liye likha jaata hai aur local containers P2 mein aate hain
- **`sql_mode` aur charset baseline** — `STRICT_ALL_TABLES`, `utf8mb4_0900_ai_ci`, timezone UTC. Ye `docker-compose` aur production dono mein same ho
- **Domain model workshop** — 22 module groups ka entity model (6.2)
- **Schema design** — core entities, financial model (6.3), naming conventions (6.4), FK map, index plan
- Module boundary map — kaunsa module kis contract aur event ko expose karega (8.1)
- **API surface map** — kaunse endpoints mobile app ko chahiye honge (ADR-002, G-10). Poori list nahi, shape
- Ability catalogue draft — named permissions per module (ADR-004)
- **Board profile design (ADR-019)** — `boards` + effective-dated `board_profile_version`: grade scale, assessment components aur weightage, subject groups, aggregate/eligibility rules, template variants. Kaunse modules ise padhte hain wo bhi yahin tay hota hai (§2.5)
- **Business rule specs** shuru — Fees aur Exams ke liye (ADR-015). Ye sabse lambe hain, isliye sabse pehle shuru. **Exam spec ka source school ka exam controller + current board circular hai** — har number ke saath uska reference `docs/rules/` mein
- ADR sign-off (Section 4)
- MVP scope sign-off (10.2)

**Exit gate**

> Schema ka ek reviewed ER diagram maujood ho, core entities ki migrations MySQL 8.4 par chal rahi hon, **fee ledger model ka ek paper walkthrough** ho jisme accountant ne 5 real scenarios (partial payment, discount, fine, waive-off, refund) trace karke confirm kiya ho, aur **board profile ka shape exam controller ke saath ek baar review ho** — school ka apna board uske andar poora express ho jaata hai ya nahi (ADR-019).

---

### P1 — Platform

**Duration:** 3–4 hafte · **Team:** 2 dev

**Tasks**

- Laravel 12 + MySQL 8.4 setup. **Redis P2 mein** — uska koi Windows build nahi hai, tab tak `database` drivers
- Module skeleton + **Deptrac boundary rules CI mein din 1 se**
- Core models: `School`, `AcademicSession`, `User`, `Role`, `Ability`, `Lookup`, `Student`, `Enrollment`, `Staff`, `SchoolClass`, `Section`, `Subject`
- **`BelongsToSchool` + `BelongsToSession` traits** + global scopes + `SessionContext` resolver
- **Scoping test suite** (6.5) — model registry par assert, `withoutGlobalScopes()` grep rule
- Session auth — login, logout, password reset, remember, idle timeout (ADR-003)
- **Sanctum token issue/revoke** + device list screen (mobile se pehle taiyaar)
- Named abilities + Gates/Policies + `can:` middleware + ability catalogue
- **API standards** — `/api/v1` prefix, JSON Resources, pagination shape, error envelope, rate limits
- OpenAPI spec generation (Scramble) + CI diff
- Livewire 3 install + `wire:navigate` layout + temporary upload disk config (8.7)
- Cache + queue + **queue tiers** (8.4). Tiers yahan bante hain aur `database` driver par bilkul waise hi chalte hain; **Redis aur Horizon P2 ke saath** aate hain. Har job aise likho jaise Redis pehle se ho
- `DocumentNumberService` + concurrency test (ADR-010)
- `LookupCatalogue` + national seed (ADR-017)
- Feature flags (Pennant) — flag ek jagah, teen consumers (nav, route, API)
- **Observability baseline** — structured logs, Sentry, Pulse, health endpoint, alert routing
- Private file storage + signed URLs + upload validation pipeline (8.7)
- **binlog on + nightly dump + verified restore drill** (ADR-014)
- CI: Pint, Larastan 8, Deptrac, Pest, `composer audit`, InnoDB check, hex/radius grep test

**Exit gate**

> Login karke student list screen aur `GET /api/v1/students` **dono** correct permission enforcement ke saath chalein (bina permission wale user ko 403 mile — dono par), scoping test suite pass ho, ek deliberate job failure par **alert actually aaye**, aur restore drill measured RTO ke saath pass ho.

---

### P2 — Design System + App Shell + Students

**Duration:** 4–5 hafte · **Team:** 3 dev

Poora screen architecture ek chhote module par prove karo taaki pattern lock ho jaaye.

**Tasks**

- Tailwind 4 + design tokens `:root` par — teen palettes, square/flat/mono (ADR-016)
- **Blade component library** — `<x-button>`, `<x-form.field>`, `<x-form.phone>`, `<x-form.date>`, `<x-form.address>`, `<x-page-header>`, `<x-filter-panel>`, `<x-empty-state>`, `<x-modal>`, `<x-table>`
- App shell: layout, role-based nav, breadcrumbs, user menu, `wire:navigate`
- **Shared `DataTable` Livewire component** — server pagination, filters, sort, column visibility, sticky header, export trigger, `#[Url]` state, `data-stack` mobile cards
- **Form kit** — FormRequest rules Livewire mein reuse, dirty-state guard, autosave hook, error summary jo field ko highlight kare
- Permission-aware rendering (`@can`) + component-level `authorize()`
- Error pages, flash/toast, Sentry wiring
- i18n setup (English source strings)
- **Reference capture** — <https://insidedigit.com/schoolpedia-theme-3/> ke screenshots `design/reference/` mein (home, inner page, table, form, card grid). Tokens aur layout wahi se derive hote hain (ADR-016)
- **Responsive pass** — app shell aur har Student screen 360 / 768 / 1280 par (ADR-018): drawer nav, stacked tables, filter panel collapse, tablet par do-column form
- **Dusk responsive smoke harness** — teen viewports, primary screens, body sideways scroll na kare
- Accessibility baseline + CI check
- Dusk harness
- **Student Information module — poora:** list, admission form (multi-step, autosave, documents), student view (tabs), edit, categories/groups, bulk import with preview
- **Student module ka `/api/v1` surface** — list, show, create, documents (ADR-002)
- **In-app help drawer** — context-aware, current screen ka task guide `docs/help/` se padhta hai (F-18, ADR-020)
- **Onboarding seed tooling** — school setup wizard: school, session, classes, sections, subjects, staff, students import

**Exit gate**

> Ek real user (school clerk) naye UI se student admit kar de aur uska record + guardian + enrollment sahi bane — **phone par bhi**. `DataTable` aur form kit **bina modification ke** reuse ho rahe hon. Wahi admission `POST /api/v1/students` se bhi ho aur **bilkul wahi record** bane.

---

### P3 — Academics, Attendance, Timetable, Homework

**Duration:** 8–10 hafte · **Team:** 3 dev + 1 QA

Roz use hone wala hissa. Teacher panel yahan usable hota hai.

**Tasks**

- Class, section, subject, stream CRUD; class-section assignment
- Class teacher aur subject teacher assignment; optional subjects
- Class rooms, periods, times
- **School week aur bell timings** — kaunse din chalte hain, kaunse chhote, break aur assembly ke slots. Attendance aur homework dono isi ko padhte hain
- **Timetable ke inputs** — har subject ko hafte mein kitne periods chahiye; har teacher kya padha sakta hai, din/hafte ka ceiling, aur kab available nahi hai
- **Class routine builder** — clash detection (teacher aur room)
- Timetable views: class-wise, teacher-wise, student-wise
- **Routine ka print** — class-wise aur teacher-wise PDF (ADR-005)
- **Timetable effective-from** — routine badalti hai to purani supersede hoti hai, overwrite nahi, warna July ka marked period aaj ke teacher ka naam dikhayega
- **Daily attendance grid** — keyboard-first, mark-all-present default, autosave, offline-tolerant. Student aur staff dono. **Payload budget 8.2 se** — poora section ek save action mein
- Subject-wise attendance (timetable ke baad)
- Attendance bulk import; biometric device sync (idempotent ingestion)
- Absent notification job (idempotent, consent-checked)
- Attendance reports + server-side export; defaulter list
- Homework assign / submit / evaluate; question bank
- Lesson planner, study materials
- **Session rollover** — promotion dry-run + execute, enrollment rollover, session close/lock (8.3)
- **API surface** — attendance mark/read, routine read, homework list/submit (teacher aur parent app ke liye sabse zaroori endpoints)

**Exit gate**

> Teachers **ek poora hafta** sirf naye panel se attendance mark karein — zero data loss, SLO targets par, aur Livewire payload budget ke andar. Session rollover ka ek full rehearsal staging par pass ho.

---

### P4 — Fees + Accounts

**Duration:** 8–10 hafte · **Team:** 3 dev + 1 QA (dedicated)

> ⚠️ **Sabse zyada risk wala phase.** Yahan galat calculation ka matlab hai parent ko galat bill.
>
> **Pre-work (pehla task, aakhri nahi):** P0 mein shuru hui fee rule spec finalize karo aur accountant ka **written sign-off** lo — discount stacking order, fine calculation, carry-forward, advance adjustment order, waive-off ka effect, partial payment allocation. **Sign-off ke bina coding shuru nahi.**

**Tasks**

- Fee structure versions (ADR-011), groups, types, assignment
- **Append-only ledger** — charge, payment, discount, fine, waiver, adjustment, reversal (6.3)
- Model-level `updating`/`deleting` guards + **production DB grants** (ADR-009)
- Derived balance + cache invalidation on event
- `FeeCalculationService` — single source of truth, **full unit test coverage**
- Discount, fine (per-day accrual), waive-off, advance payment, carry forward
- **Fee collect screen** — student search → dues → partial/full → payment mode → confirm
- Receipt PDF (numbered, reprint byte-identical)
- Due list, defaulter list with aging buckets
- Razorpay integration + **idempotent webhooks** + reconciliation job
- Fee reminders (idempotent, consent-checked)
- Accounts: chart of accounts, income/expense heads, bank accounts, transfer, profit-loss
- Fee → accounts posting via event listener (idempotent)
- `rpt_fee_ledger_daily` + `rpt_defaulter_aging` (8.5)
- Immutable audit log on every money-mutating action
- **API surface** — dues read, payment initiate, receipt list (parent app ka core)
- Load test: 120 concurrent collection sessions

**Exit gate**

> 50 real fee scenarios accountant ke saath manually verify hon — **zero rupee mismatch**. Fee master edit karke pichle mahine ka receipt regenerate karo, **amount na badle**. Ek webhook 5 baar replay karo, **ek hi credit lage**. 20 parallel collect par 20 unique receipt numbers. Load test SLO par pass ho.

### ★ MVP go-live gate

> **P0–P4 complete = usable ERP.** Students, academics, attendance, fees aur accounts live ja sakte hain. Baaki modules uske baad flags ke through land karte rahenge. Go-live se pehle P9 ka security review aur load test subset chalao.

---

### P5 — Exams, Results, Marksheets

**Duration:** 6–8 hafte · **Team:** 3 dev + 1 QA

> ⚠️ Academic calendar ke hisab se time karo — exam season ke beech mein release mat karna.
>
> **Pre-work:** grading aur result rules ka spec, exam controller / principal se sign-off (ADR-015). **Spec board ke circular se derive hoti hai, yaad-daasht se nahi** — har weightage, grade band aur eligibility rule ka reference likha hua ho (ADR-019, R-21).

**Tasks**

- Exam types, setup, schedule (clash detection), seat plan, exam attendance
- **Board profile + versioned grade scale** (ADR-011, ADR-019) — grade bands, assessment components aur weightage, subject groups aur group minimums, sab profile version se
- **Marks register fast-entry grid** — keyboard nav, per-subject validation, **autosave per row**, resume (ADR-007 payload rule)
- Marks entry lock per class/section/exam; marks change log
- **Result calculation engine** — **board profile se driven** (ADR-019; `if (board == …)` banned): grade boundaries, internal/external weightage, counted-vs-not-counted subjects, best-of-N aggregate, optional subjects, rank ties, absent handling, attendance eligibility. Full unit coverage, dono board ke fixtures ke saath
- Result store, merit list, result publish (staged/embargoed)
- Consolidated marksheet, tabulation sheet, progress card (server-side PDF) — **board-wise template variants**, ek template ke andar flags nahi
- **Report card template designer** — drag-drop, no hardcoded layouts
- Bulk print on `reports` queue
- Online exam: question bank, MCQ, assign, timed attempt runner, auto-marking
- `rpt_exam_results` (8.5)
- **API surface** — result read, marksheet download (parent app)
- Load test: 800 concurrent parents at result publish

**Exit gate**

> Ek poore term ka data enter karke har marksheet generate karo aur exam controller **school ke board ke against** field-by-field verify kare (G-11). Grade scale / board profile ka naya version banao aur purani marksheet regenerate karo — **output na badle** (ADR-011, ADR-019). Result engine mein board ka naam kahin branch na kar raha ho — grep clean.

---

### P6 — HR, Payroll, Leave, Support Modules

**Duration:** 6–8 hafte · **Team:** 2 dev (**P4 ke baad parallel chal sakta hai**)

**Tasks**

- Staff, designation, department, staff profile documents (private disk), staff attendance
- Leave types, allocation, deduction rules, request + approval workflow, student leave
- Salary templates (effective-dated), earnings/deductions, hourly rate
- **Payroll generate** — transactional, append-only, payslip PDF
- Library: books, categories, members, issue/return, fine, e-library
- Inventory: items, stores, suppliers, purchase, issue, sell, stock movements
- Transport: routes, vehicles (document expiry alerts), student allotment
- Dormitory: rooms, room types, allotment with capacity enforcement
- System settings: school, session, roles & permissions UI, languages, gateways, user logs, access control, **2FA for admin/accountant/principal**

**Exit gate**

> Har module ka SME UAT sign-off. Payroll ka ek full month accountant ke saath verify ho.

---

### P7 — Communication + Portals

**Duration:** 4–6 hafte · **Team:** 2–3 dev

**Tasks**

- Notification service — MSG91 + WhatsApp, `notify` queue, idempotency, consent + opt-out, DLT templates
- Notice board, templates, targeted send with preview + recipient count
- Complaints, visitors, phone log, postal, admission query
- Chat — Reverb + Echo, 1-to-1 + group, private channel auth
- **Parent portal** — attendance, marks, homework, fees, notices, payment. Mobile-first Blade + Livewire, **installable PWA** (manifest + service worker)
- Student portal
- Role-wise dashboards

**Exit gate**

> Parent portal ek real parent ke phone par install hokar kaam kare. Duplicate notification ka koi case na aaye (idempotency verified).

---

### P8 — Public Site + Online Admission

**Duration:** 4–6 hafte · **Team:** 2–3 dev

> 📅 **Admission season se pehle release karo.**

**Tasks**

- CMS: pages, news, events, gallery, testimonials, courses, menus, home settings
- SEO: meta tags, sitemap, structured data, canonical URLs, OG tags
- **Full-page cache** public routes par + Core Web Vitals pass on mobile
- Online application form — public, mobile-first, autosave, resume via link
- Document upload (private disk, camera capture)
- Admission payment (idempotent, no phantom applications)
- Admission control: windows, seat limits per class
- Merit list generation
- **Application → student conversion** — student + guardian + enrollment + fee assignment ek transaction mein
- Load test: admission-open spike

**Exit gate**

> Ek test admission cycle end-to-end chale — application → payment → merit list → student conversion — aur student record P2 ke admission flow jaisa hi bane.

---

### P9 — Hardening & Go-Live

**Duration:** 4–6 hafte · **Team:** full team + external security reviewer

**Tasks**

- **Security review / pentest** — auth (session + token), RBAC, scoping, IDOR on student/parent screens **aur API**, Livewire component authorization (har component ka apna `authorize()`), file access, payment paths
- **Full load test** — teeno peak scenarios (8.2)
- **Responsive audit** — saare live screens 360 / 768 / 1280 par sweep, reference ke layout ke against (ADR-016, ADR-018)
- **DR drill** production scale — binlog PITR, RTO/RPO measure
- **DPDP readiness** — consent live, retention configured, DSR flow working
- Onboarding runbook — school setup end-to-end
- **Training** — role-wise user manuals **har module ke `docs/help/` se assemble** hoti hain (ADR-020), zero se nahi likhi jaatin; video walkthroughs, train-the-trainer
- Feature flag cleanup
- Hypercare plan — go-live ke pehle 4 hafte ka on-call roster

**Exit gate**

> Security review ke saare high/critical findings closed. Load test SLO par pass. DR drill measured. School staff trained aur UAT signed off.

---

## 10. Module Scope & MVP Tiers

### 10.1 Full scope

> **Sab kuch `☐` hai.** Fresh build hai — koi module part-done nahi hai, aur kisi purane kaam ka credit yahan nahi liya gaya. Status ka source of truth `TASKS.md` hai: ek module `☑` tab hota hai jab uska exit gate pass ho, uske task ☑ hon, nahi to nahi.

| # | Module group | Phase | Status |
|---|---|---|---|
| 1 | Academics | P3 | ☐ |
| 2 | Student Information | P2 | ☐ |
| 3 | Attendance | P3 | ☐ |
| 4 | Examination | P5 | ☐ |
| 5 | Marksheet & Reports | P5 | ☐ |
| 6 | Online Exam | P5 | ☐ |
| 7 | Fees Collection | P4 | ☐ |
| 8 | Payment Gateways | P4 | ☐ |
| 9 | Accounts | P4 | ☐ |
| 10 | HR & Payroll | P6 | ☐ |
| 11 | Leave | P6 | ☐ |
| 12 | Library | P6 | ☐ |
| 13 | Inventory | P6 | ☐ |
| 14 | Transport | P6 | ☐ |
| 15 | Dormitory | P6 | ☐ |
| 16 | Communicate | P7 | ☐ |
| 17 | Chat | P7 | ☐ |
| 18 | Homework & Lesson | P3 | ☐ |
| 19 | Website CMS | P8 | ☐ |
| 20 | Online Admission | P8 | ☐ |
| 21 | Certificates & Print | P5 / P6 | ☐ |
| 22 | System & Settings | P1 / P6 | ☐ |
| 23 | Session Rollover | P3 / P4 | ☐ |
| 24 | Platform & Compliance | P1 / P4 / P9 | ☐ |

> **Multi-branch / head-office ka koi module nahi hai** — NG-3.

### 10.2 MVP definition (P0–P4)

**MVP = ek school ise actually chala sakti hai.**

| In MVP | Bahar (baad mein) |
|---|---|
| Student information + admission | Online admission (P8) |
| Academics, class, section, subject, routine | Online exam (P5) |
| Attendance (daily + staff) | Library, inventory, transport, dormitory (P6) |
| Homework | Payroll (P6) |
| **Fees collection + receipts + online payment** | Chat (P7) |
| Accounts basics | Public website (P8) |
| Roles & permissions, settings | Report card designer (P5) |
| Notice board + basic SMS | Parent portal (P7) |
| Session rollover | Mobile app (kabhi bhi — API taiyaar hai) |
| **`/api/v1` for every MVP module** | |

> **Note on exams:** MVP mein exams **nahi** hain (P5 mein hain). Agar school ka pehla term MVP go-live ke baad aata hai, to exams ko MVP mein kheenchna padega — ye pura ~8 hafte add karta hai. **Ye Q-1 hai, aur iska jawab go-live ki timing par depend karta hai.**

### 10.3 Naye features (legacy mein nahi the)

Ye greenfield mein natural fit hain — inhe apne module ke saath hi banao, alag backlog mein mat daalo.

| ID | Feature | Phase | Effort |
|---|---|---|---|
| F-01 | **UPI + auto-reconciliation** — per-student VPA / dynamic QR, payment aate hi ledger mein auto-post | P4 | M |
| F-02 | **WhatsApp fee reminders** — staged (7 din pehle → due date → overdue) with payment link | P4 | M |
| F-03 | Defaulter aging + collection forecast | P4 | S |
| F-04 | **Parent portal (installable PWA)** | P7 | M |
| F-05 | Gate attendance → instant parent alert (RFID/QR) | P3 | M |
| F-06 | **Report card template designer** | P5 | L |
| F-07 | Timetable auto-generator (constraint-based draft + manual override) | P3 | L |
| F-08 | Bulk import with preview (upload → validate → preview → commit) | P2 | S |
| F-09 | Transport live tracking | P6 | L |
| F-10 | At-risk student early warning (attendance + marks + fee default) | P7 | M |
| F-11 | Document vault — student-wise, versioned, expiry reminders | P2 | M |
| F-12 | Role-wise custom dashboards (widget-based) | P7 | M |
| F-13 | **Immutable audit trail** (field-level history) | P1 | M |
| F-14 | UDISE+ / APAAR export | P6 | S |
| F-15 | **2FA + session control** | P6 | S |
| F-16 | **Mobile-ready `/api/v1`** — har MVP module par | P1–P4 | M |
| F-17 | **Board data exports** — registration / candidate list apne board ke format mein, UDISE+ / APAAR ke saath (ADR-019) | P5 / P6 | M |
| F-18 | **In-app help drawer** — context-aware, current screen ka task guide dikhata hai; assistant corpus ka pehla consumer (ADR-020) | P2 | S |
| F-19 | **Teacher assistant (chatbot)** — guided help, teacher ki apni permissions ke andar. **Is project ke bahar** (NG-9); corpus yahin banta hai (ADR-020) | Future | L |

**Effort:** S = 1–2 hafte · M = 2–4 hafte · L = 4–8 hafte

---

## 11. Risk Register

| ID | Risk | Impact | Likelihood | Control | Owner |
|---|---|---|---|---|---|
| **R-1** | **Business rules kahin likhe nahi hain** — greenfield mein koi reference implementation nahi hai | **Critical** | **High** | ADR-015: har module ka pehla deliverable ek written spec + SME sign-off. SME ka time project dependency hai, courtesy nahi | Tech Lead / BA |
| R-2 | **Schema galat design** — P4 mein pata chalta hai, 20 modules upar khade hote hain | Critical | Medium | P0 mein 4–5 hafte, ER review, fee ledger ka accountant ke saath paper walkthrough | Tech Lead |
| R-3 | **Fees calculation galat** — parent ko galat bill | Critical | Medium | Append-only ledger, `FeeCalculationService` full unit coverage, 50 scenarios accountant ke saath verified | Tech Lead |
| R-4 | **SME availability** — accountant/exam controller ka time na mile | High | **High** | Project kickoff par committed hours lo. SME unavailable = module blocked, aage mat badho | PM |
| R-5 | **Scope creep** — "ye bhi add kar do" | High | High | MVP scope sign-off (10.2). Naya feature = naya phase, current phase mein nahi | PM |
| R-6 | **Academic calendar collision** — exam ya admission season mein release | High | Medium | Release calendar school calendar par map karo. Exam aur admission windows = freeze periods | PM |
| **R-7** | **Scoping leak — aur MySQL mein doosri layer nahi hai** | **Critical** | Medium | 6.5 ke teen control: traits + global scopes, model-registry scoping test suite, `withoutGlobalScopes()` grep rule. **RLS ka koi substitute nahi hai — ye ADR-014 ki keemat hai** | Backend Lead |
| **R-8** | **Business logic Livewire component mein likh diya jaana** — deadline pressure mein sabse aasan shortcut, aur API surface usse chup-chaap khaali reh jaati hai | **High** | **High** | ADR-002 ka niyam. Larastan rule (component se model/DB call), code review checklist, aur money/marks path par **dono** surfaces ke feature tests | Tech Lead |
| R-9 | **Livewire payload / round-trip blowup** — 40×8 marks grid ya poora section attendance har keystroke par server jaana | High | Medium | 8.2 ka payload budget SLO hai. `wire:model.blur`/`.lazy`, row-level `wire:key`, bulk save action. P3/P5 exit gate mein measured | Tech Lead |
| R-10 | **Duplicate notifications** — parent ko do baar SMS | Medium | Medium | `notify` queue par idempotency key; listener idempotency ek DoD item hai | Backend Lead |
| R-11 | **Receipt number collision / gapless break** | High | Low | ADR-010 central service, `FOR UPDATE`, 20-parallel concurrency test | Backend Lead |
| R-12 | **Master data edit se historical documents badal jaana** | High | Medium | ADR-011; P4/P5 exit gates mein explicitly test | Tech Lead |
| R-13 | **Payment gateway webhook double-credit** | High | Medium | Idempotency key, signature verification, replay window, reconciliation job | Backend Lead |
| R-14 | **Session rollover mishandled** — saal ka sabse bada single-day risk | High | Medium | Dry-run preview mandatory, pre-rollover snapshot, session lock (8.3) | Tech Lead |
| R-15 | **Module boundaries erode** | Medium | High | Deptrac CI mein din 1 se. Violation = PR block | Tech Lead |
| R-16 | **Peak-load failure** — result publish ya fee due date par system baithna | High | Medium | SLO targets (8.2), k6 load test **request-count ke saath**, P4/P5/P9 gates | Backend Lead |
| R-17 | **DPDP non-compliance** — minors ka data | High | Medium | 8.9, P9 gate ka hissa | PM |
| **R-18** | **MySQL ke gaps chup-chaap bite karein** — non-transactional DDL par aadhi migration, `rpt_*` summary tables drift, `sql_mode` production par alag | Medium | Medium | ADR-014 ka checklist P1 mein implement ho: strict mode CI check, InnoDB check, `rpt_*` par `refreshed_at` + nightly full rebuild, migrations staging par pehle | Backend Lead |
| R-19 | **Estimate slip on P4/P5** — rules jitne soche usse deep niklein | Medium | High | P0 ke baad estimate refine karo. Buffer included | PM |
| **R-22** | **Knowledge base kabhi likha hi na jaaye — ya stale ho jaaye.** "Documentation baad mein" ka nateeja hamesha "kabhi nahi" hota; aur ek stale help doc ek assistant ke liye no content se bura hai, kyunki wo confidently galat jawab deta hai | Medium | **High** | ADR-020: help content har module ka **DoD item** hai, optional nahi; content code ke saath versioned — screen badle to usi PR mein doc badle; in-app help drawer (F-18) corpus ko ek **aaj ka user** deta hai, isliye stale content turant dikhta hai | Tech Lead / BA |
| **R-21** | **Board rules galat ya purane** — CBSE/ICSE scheme circular se badalti hai, aur ek galat weightage ya grade band ka matlab hai galat marksheet, jo ek **legal document** hai | **Critical** | Medium | ADR-019: rules ek effective-dated profile mein, code mein nahi; har number ka circular reference `docs/rules/` mein; `if (board == …)` par grep check; P5 exit gate mein exam controller ka field-by-field verification aur regenerate-identical test | Tech Lead / BA |
| R-20 | **Design language drift** — 200 Blade screens par har koi apna spacing aur apna hex | Medium | High | ADR-016 ke component library se compose karna mandatory; reference screenshots `design/reference/` mein taaki "reference kya kehta tha" yaad-daasht na ho; hex/radius grep test CI mein; responsive pass (ADR-018) har screen par | Tech Lead |

---

## 12. Team, Timeline & Estimates

### 12.1 Options

> Ek monolith mein role split "backend/frontend" nahi rehta — ek developer poora feature ship karta hai (migration → service → Livewire component → Blade view → API endpoint → tests). Isliye team **full-stack Laravel** developers mein gini gayi hai.

| Setup | Team | MVP (P0–P4) | Full scope | Note |
|---|---|---|---|---|
| Minimum viable | 1 senior + 1 mid | 11–13 mahine | 18–22 mahine | Chalta hai, par bahut lamba |
| **Recommended** ✅ | 3 full-stack + 1 QA + PT PM | **~7 mahine** | **12–14 mahine** | P6 P4 ke baad parallel — **staffing dekho** |
| Aggressive | 5 full-stack + 2 QA + PM | 5 mahine | 9–11 mahine | P4 waise bhi compress nahi hota — wo SME-bound hai |

### 12.2 Phase timeline (Recommended)

| Phase | Duration | Cumulative | Parallel? |
|---|---|---|---|
| P0 — Foundation & Domain Design | 4–5 wk | wk 5 | — |
| P1 — Platform | 3–4 wk | wk 9 | — |
| P2 — Design system + Students | 4–5 wk | wk 14 | — |
| P3 — Academics + Attendance | 8–10 wk | wk 24 | — |
| P4 — Fees + Accounts | 8–10 wk | **wk 32 ★ MVP** | — |
| P5 — Exams + Results | 6–8 wk | wk 40 | — |
| P6 — HR/Payroll + Support | 6–8 wk | (parallel) | ⚠️ staffing |
| P7 — Communication + Portals | 4–6 wk | wk 46 | — |
| P8 — Public site + Admission | 4–6 wk | wk 52 | P7 ke saath ho sakta hai |
| P9 — Hardening + Go-Live | 4–6 wk | **wk 56** | — |

**MVP: ~32 weeks (~7 mahine).** **Full scope: ~56 weeks + buffer = 12–14 mahine.**

> ⚠️ **Ye top-down numbers hain, aur bottom-up total inse kaafi bada hai.** `TASKS.md` v1.2 (350 tasks) par **MVP = 1,054 points**, full scope 2,100 — jahan ~1 point ≈ 1 ideal engineer-day. 3 FTE ki realistic velocity (~14 pts/week) par wo **MVP ~75 hafte** banta hai, upar ke 32 nahi; 4 FTE par bhi ~55 hafte.
>
> Farq isliye hai ki bottom-up estimate mein wo kaam bhi gina gaya hai jo phase-level sizing chhod deti hai: specs aur SME verification sessions, load tests, responsive passes, aur **har module par dono delivery surfaces**. Ye wahi items hain jo asal mein slip karte hain.
>
> **Ise points ghatakar band mat karo.** Teen asli lever hain — MVP scope kam karo, engineers badhao, ya date aage karo. Ye **Q-19** hai, aur ab uska magnitude pehle se bada hai. M00 aur M01 ke baad actual velocity se dobara calculate karo.

> ⚠️ **Staffing note:** P5, P6, P7 aur P8 sab poori team claim karte hain. Do imaandar options: **(a)** P6 ke liye +2 dev 6–8 hafte ke liye add karo → timeline upar wali rehti hai, ya **(b)** sab sequential chalein → **+3 mahine**. Ye budget decision hai, technical nahi → **Q-13**.

> **Single application hone ka timeline par asar:** alag frontend application ka toolchain, cross-origin auth, TS type generation aur duplicate validation nahi hai (~−6 hafte), par `/api/v1` surface har MVP module par hai (~+3 hafte). Net ~−2 hafte — aur ek chhoti team ke liye coordination overhead bhi kam.

### 12.3 Roles

| Role | FTE | Responsibility |
|---|---|---|
| Tech Lead / Senior Full-stack | 1.0 | Architecture, ADRs, schema design, code review |
| Full-stack Engineer (Laravel + Livewire) | 2.0 | Modules end-to-end: migration → service → screen → API → tests |
| QA Engineer | 1.0 | Test plans, scenario verification, regression, Dusk suite |
| BA / Product | 0.5 | **Business rule specs (ADR-015)** — ye is project mein critical role hai |
| Project Manager | 0.5 | Calendar coordination, stakeholder comms, scope control |
| UI/UX (part-time) | 0.3 | Screen design in the approved language (ADR-016), mobile review |
| DBA (consultant) | 0.2 | P0 schema review, MySQL tuning, backup/binlog strategy |
| DevOps / SRE (consultant) | 0.2 | P1 infra, CI/CD, observability, load tests, DR drills |
| **School SME** (accountant, exam controller, principal) | **0.3** | **Rule definition aur UAT — school ki taraf se. Project dependency hai** |

### 12.4 Estimate confidence

| Phase | Confidence | Kyun |
|---|---|---|
| P0, P1, P2 | **High** | Standard, well-understood work |
| P3, P6, P7, P8 | **Medium** | Scope clear, module count zyada |
| P4, P5 | **Low** | Rules abhi likhi nahi gayi hain — SME ke saath discovery se scope badal sakta hai |

> **Imaandar note:** sabse zyada uncertainty P4 aur P5 mein hai. P0 ke baad estimate refine karo.

---

## 13. Environments, CI/CD & Conventions

### 13.1 Environments

| Env | Purpose | DB | Deploy |
|---|---|---|---|
| Local | Development | **Native** MySQL 8.4 (port 3307), synthetic seed. Containers P2 se | — |
| **Staging** | UAT, phase rehearsals, **migration rehearsal** | Synthetic/anonymized data | Auto on `main` merge |
| **Production** | Live | Live, binlog on | Manual, tagged release |

> **Teenon environments ka `sql_mode`, charset, collation aur timezone same hon.** MySQL ka default per-host alag hota hai, aur is farq ka pehla symptom production par ek silent truncation hota hai.

### 13.2 Branching

```
main            → production-ready, protected, PR-only
development     → integration branch
feature/*       → per-ticket
hotfix/*        → production fixes
```

### 13.3 CI pipeline (every PR)

```
1.  Pint (code style)                → fail on violation
2.  Larastan level 8                 → fail on any error
3.  Deptrac module boundaries        → fail on cross-module violation (ADR-008)
4.  Pest (unit + feature + Livewire) → fail on any test failure
5.  Scoping test suite               → fail if any model leaks school_id / session (R-7)
6.  InnoDB + charset check           → fail if a migration creates a non-InnoDB or non-utf8mb4 table
7.  Design token grep                → fail on a hex colour or hand-set radius in a Blade view (ADR-016)
8.  withoutGlobalScopes() grep       → fail on a call site without a "// scope-exempt:" reason
9.  OpenAPI diff                     → breaking API change = mandatory review
10. Migration review flag            → schema change = mandatory human review
11. composer audit / npm audit       → fail on new high/critical CVE
12. Dusk responsive smoke        → primary screens at 360/768/1280; fail if body scrolls sideways (ADR-018)
```

**Release candidate par:** k6 load test peak scenarios ke against, Dusk full suite, aur staging par migration rehearsal.

### 13.4 Backend conventions

| Concern | Convention |
|---|---|
| Models | `app/Modules/<Module>/Models/`, singular, typed properties, explicit `$fillable` |
| Validation | FormRequest per action — **never inline**. Livewire wahi rules `rules()` se leta hai |
| Business logic | `Services/` (stateful) or `Actions/` (single-purpose) |
| Controllers | Thin — validate → call service → return Resource. Max ~150 lines |
| **Livewire components** | **Thin — same rule.** Property + action + `render()`. Koi query builder, koi calculation. Har component `mount()` mein `authorize()` |
| API responses | JSON Resource always. `/api/v1` |
| Queries | Eloquent + scopes. Raw SQL sirf justified performance case mein, comment ke saath |
| Money | `decimal(12,2)` — **never float**. Financial rows append-only (ADR-009) |
| Dates | `Carbon`, `datetime(3)` UTC in DB, IST on screen |
| Permissions | Named abilities via Gates/Policies — screen, API aur console teenon par |
| Cross-module calls | Sirf contract ya event. Doosre module ka model import = CI failure (ADR-008) |
| Events & listeners | Listener hamesha **idempotent** |
| Document numbers | Hamesha `DocumentNumberService` (ADR-010) |
| Master data edit | Naya version + effective date (ADR-011) |
| File uploads | Private disk + signed URL. `public/` mein kabhi nahi. Livewire temp uploads bhi private |
| Outbound messages | Idempotency key + consent check |
| Tests | Pest. Har service class par unit tests. Har money path par feature tests **screen aur API dono par** |

### 13.5 Screen conventions (Blade + Livewire)

| Concern | Convention |
|---|---|
| Components | `resources/views/components/` se compose karo. Naya markup likhne se pehle dekho ki component hai ya nahi |
| Styling | Tailwind utilities + `var(--color-*)` tokens. **Hex value ya hand-set radius Blade mein banned** — CI test hai |
| Interactivity | Server state = Livewire. Local UI = Alpine. Dono ka mix ek component mein theek hai, teesra tareeka nahi |
| List screens | Hamesha server-paginated, filters `#[Url]` mein, `<x-table>` se |
| Tables on phone | `<x-table data-stack>` — ek card per row; har body cell ka `data-label` column heading se. `<x-table>` khud karta hai |
| Matrix tables | Register, timetable, monthly sheet **stack nahi hote** — horizontal scroll + pinned identity columns |
| Forms | `<x-form.field>` — label, input, error, helper ek hi component mein |
| Phone / date / address | `<x-form.phone>` (10 digits, `+91` painted), `<x-form.date>` (`dd/MM/yyyy` in, `Y-m-d` out), `<x-form.address>` (State → District → City → PIN, ids from geography tables). Ye **mandatory** hain — native `<input type="date">` use nahi hoga |
| **Responsive** | **Har page teen widths par** — 360 / 768 / 1280 (ADR-018). Ek bhi screen desktop-only nahi |
| Mobile (360-767) | Ek column. Sidebar drawer + scrim. PageHeader: ek action heading ke saath, do ya zyada apni row mein edge-to-edge. Fields apni line par poori line lein. Long forms `fullscreen` modal below `sm` |
| Tablet (768-1023) | Do column jahan content deta hai. Sidebar rail ya drawer — poore app mein ek hi. Table scroll par, stack nahi |
| Desktop (1024px+) | Reference ka poora layout. Content max-width container mein, kinare se chipka hua nahi |
| Horizontal scroll | **Body kabhi nahi.** Wide content apne `overflow-x` container ke andar |
| Design reference | <https://insidedigit.com/schoolpedia-theme-3/> — colour aur layout dono. Screenshots `design/reference/` mein |
| Permissions | `@can` for visibility + `authorize()` in the component. **Sirf `@can` kaafi nahi** — chhupa hua button ka action phir bhi call ho sakta hai |
| UI copy | English source strings, i18n layer ke through |
| Loading states | `wire:loading` har action par. Ek button jo click par kuch nahi kehta, do baar click hota hai |
| **Selects** | **Har select searchable hai** — `<x-form.select>` ek combobox render karta hai jo ek asli `<select>` ke upar baitha hai (native element `wire:model` rakhta hai, isliye Livewire binding waisi ki waisi). ERP lambi controlled lists se bhara hai; "Uttarakhand" tak scroll karna "utt" type karne se dheema hai. Search box tab dikhta hai jab list lambi ho (default 8+) — teen options par wo shor hai |
| **Livewire + Alpine controls** | Livewire `wire:model` inputs ko Alpine ke `init()` ke **baad** hydrate karta hai. Jo bhi custom control ek bound input ko wrap kare, wo `$nextTick`, `livewire:initialized`, `livewire:navigated` aur `morphed` par value dobara padhega — warna record mein value hone ke bawajood control khaali dikhta hai. Ye do baar ho chuka hai (date picker, select) |
| **Date bounds** | Har date field par ek explicit `range` — `past` (ho chuki cheezein: TC date, signature, payment), `lifetime` (date of birth), `recent`, `session` (admission date), `future` (due/exam dates), `any` (sirf jab baaki koi fit na ho, aur wajah likho). **Jahan event ho chuka hai wahan future date hamesha ya typo hai ya jhooth** — aur wo ek legal artifact par chhapti hai. Picker convenience hai; **wahi bound FormRequest mein dobara enforce hoga** |

---

## 14. Definition of Done

Ek module "done" tab hai jab **sab** tick ho:

- [ ] Business rules **written** hain aur school SME se **confirmed** hain (ADR-015)
- [ ] Migrations — InnoDB, utf8mb4, FKs, indexes, `school_id` + `academic_session_id`
- [ ] Backend: models, FormRequests, service/action classes, Gates
- [ ] **Screens: Livewire components thin hain** — logic service mein (ADR-002)
- [ ] **API: `/api/v1` surface maujood hai aur wahi service call karta hai** (MVP modules ke liye mandatory)
- [ ] Tests: service unit tests + feature tests on critical paths — **screen aur API dono par**
- [ ] Livewire component tests primary screens par
- [ ] **Scoping test** pass (R-7)
- [ ] **Responsive pass** — har screen 360 / 768 / 1280 par review hui, screenshots PR mein (ADR-018)
- [ ] Design tokens respected — hex/radius grep test clean, aur screen reference ke layout se match karti hai (ADR-016)
- [ ] **Board-affected modules** (exams, results, marksheet, certificates, TC) **profile se chalte hain** — koi board-name branching nahi, aur har board-derived number ka circular reference `docs/rules/` mein (ADR-019)
- [ ] **Help content likha hua hai** — is module ki task guides aur error explanations `docs/help/<module>/` mein, structured front-matter ke saath, aur in-app help drawer se readable (ADR-020)
- [ ] Exports/prints (agar module mein hain) server-side working
- [ ] API documented in OpenAPI
- [ ] Audit log wired (money/marks modules ke liye mandatory)
- [ ] **Module boundaries respected** — Deptrac clean
- [ ] Events published, listeners **idempotent**
- [ ] Observability wired — errors Sentry par, critical failures alert par
- [ ] SLO check — primary screens 8.2 ke targets par, **Livewire payload budget ke andar**
- [ ] **Rollback tested** — flag off karke previous behaviour wapas aata hai
- [ ] Files/documents private disk par, signed URLs ke through
- [ ] CI green
- [ ] Deployed to staging, **school SME ne UAT sign off kiya**

---

## 15. Open Questions — Decisions Needed

| ID | Question | Options | Impact | Default |
|---|---|---|---|---|
| **Q-1** | **MVP mein exams chahiye ya nahi?** Go-live ki timing school ke term calendar par depend karti hai | (a) MVP = P0–P4 (b) MVP mein P5 bhi | **+8 hafte agar (b)** | (a), jab tak go-live kisi term ke aakhir se na takraye |
| **Q-2** | **Hosting** — kaunsa? MySQL 8.4 + Redis + queue workers + Reverb + PDF service chahiye. Managed MySQL par **binlog access** confirm karo (8.2 ka RPO usi par khada hai) | (a) VPS (b) Managed cloud | Infra cost aur ops effort | (a) VPS — is scale ke liye kaafi hai |
| Q-5 | **Initial data** — students, staff, classes kaise aayenge? | (a) Seed import tool (b) Manual entry | Onboarding tooling ka scope (P2) | (a) — 3,000 students haath se nahi honge |
| Q-6 | **Freeze periods** — school ka exam aur admission calendar? | — | P4, P5, P8 ka scheduling (R-6) | School se calendar chahiye |
| Q-7 | **Payment gateway** — sirf Razorpay? | (a) Razorpay (b) + others | P4 effort | (a) |
| Q-8 | **Gapless receipt numbering** legally mandatory hai? | (a) Gapless (b) Gap allowed | ADR-010 implementation | Auditor se confirm karo |
| Q-9 | **Laravel version** — P1 kickoff par latest stable kya hai? | (a) 12 (b) latest | Support window | Kickoff par decide, LTS-track prefer |
| Q-11 | **Result publish peak** — kitne parents ek saath? | — | 8.2 load test target | 800 assume kiya hai |
| Q-12 | **Data retention** — alumni, financial records kitne saal? | — | 8.9 retention schedule | Financial 8 saal, academic permanent — confirm chahiye |
| **Q-13** | **P6 parallel chalega ya nahi?** (12.2) | (a) +2 dev (b) Sequential | **~3 mahine ka farq** | (a) |
| Q-14 | **SME ka committed time** milega? | — | **R-1 aur R-4 ka pura control isi par hai** | 0.3 FTE chahiye — kickoff par commit karao |
| **Q-15** | **API surface kitni?** Har MVP module par (aaj ka decision), ya sirf wo endpoints jo parent/teacher app ko chahiye | (a) Har module (b) Sirf mobile-facing subset | (b) MVP se ~2–3 hafte bachata hai, par baad mein module dobara kholna padta hai | (a) — decision liya ja chuka hai; (b) tab dekho jab timeline dabaav mein ho |
| Q-16 | **Session policy** — idle logout kitne minute? "Remember me" allowed? Fee counter par alag policy? | — | ADR-003 | Idle 60 min, accountant role par 20 min — school confirm kare |
| **Q-20** | **Board kaun sa?** Is school ka board CBSE hai, ICSE/ISC, ya dono? Aur dono ka **build** din 1 se chahiye ya sirf schema support? | (a) School ka apna board build karo, doosra profile-ready chhodo (b) Dono build + verify din 1 se | Schema dono case mein same (ADR-019). (b) **P5 ka build aur test matrix double kar deta hai** | (a) — profile dono ko support karega; doosra board tab build ho jab doosra school aaye |
| Q-22 | **Teacher assistant kab aur kis shape mein?** Corpus to aaj se ban raha hai (ADR-020) — par bot khud kab, aur hosted model se ya self-hosted? | (a) Go-live ke baad, ek alag chhota project (b) P9 mein ek basic version | Aaj kuch nahi badalta — ye sirf tay karta hai ki corpus kab consume hoga. **Model/hosting ka decision aaj mat lo** | (a) — pehle 6 mahine ka question log jama hone do, wahi bot ka scope define karega |
| Q-21 | **Board portal exports kitne scope mein?** Registration / candidate list, UDISE+, APAAR — kaunse aur kis phase mein? | (a) UDISE+ + registration export P6 mein (b) Sab P5 ke saath | F-17 ka scope | (a) — ye MVP ke bahar hain, par format board se aata hai to spec P5 mein hi likh lo |
| Q-17 | **Default palette aur branding** — `schoolopedia`, `meadow`, ya `lagoon`? Logo, letterhead, marksheet header | — | ADR-016, print templates | `schoolopedia` default; school se assets chahiye |
| **Q-19** | **MVP capacity gap — ab measured hai.** `TASKS.md` v1.2: 350 tasks, **MVP 1,054 points**, full scope 2,100 (~1 pt ≈ 1 engineer-day). 3 FTE par MVP **~75 hafte**, 4 FTE par ~55 — Section 12.2 ka ~32 nahi. Points ghatakar ise band karna banned hai | (a) **MVP scope kam karo** — M06 (Homework) aur M07 (Rollover) P5 mein, ya accounts fees ke baad (b) Team badhao — 5–6 FTE (c) MVP date aage karo, ~12–16 mahine maano | **~40 hafte ka farq** | Koi default nahi — **ye kickoff ka pehla business decision hai.** M00 aur M01 ke actuals se estimate refine karo, phir teenon lever par ek saath baat karo |

### Resolved

| ID | Question | Decision |
|---|---|---|
| Q-3 | Public website Blade ya alag Next.js? | **Blade, usi app mein** (ADR-006). App khud Blade hai, ab ye sawaal hi nahi bachta |
| Q-4 | Ek school ya multi-school/multi-branch? | **Ek school, ek deployment** (ADR-012, NG-3). Scoping columns rahenge. Wapas laana ho to wo ek naya plan version hoga, retrofit nahi |
| Q-10 | Postgres RLS adopt karein? | **Applicable nahi** — MySQL mein RLS hai hi nahi (ADR-014). Iski jagah 6.5 ke teen application-level control |
| Q-18 | Purana build reference ke liye repo mein rakhein? | **Nahi.** Ye ek naye folder mein fresh build hai — koi archive folder nahi, koi legacy path nahi (ADR-001, Section 7.5) |

---

## 16. Appendix — Domain Reference

> Ye legacy system (Shopia / InfixEdu-derived, Laravel 8) ki study se aaya hai. **Us system ka koi code ya data use nahi ho raha** — ye sirf domain ka reference hai: ek chalte hue school ERP mein kya-kya hota hai aur kis scale par.

### 16.1 Legacy system ka size (scope ka andaza dene ke liye)

```
Database tables            267    (230 MyISAM, 37 InnoDB)
Routes                   2,574    (admin 1,370 · api 805 · web 292 · student 71 · parent 36)
Blade views                917
Controller files           221
Models                    ~250
Permission IDs (distinct)  440
Roles                        9
Module groups               22
```

> **Ye numbers scope batate hain, target nahi.** 267 tables mein bahut duplication aur dead schema tha. Ek achhe design mein ye domain **~130–160 tables** mein aata hai. Isi tarah 917 Blade views mein bahut kuch ek component library se ~250 views mein aa jaata hai (ADR-016).

### 16.2 Live data volume (typical school)

| Entity | Rows |
|---|---:|
| Students | 3,036 |
| Users (students + parents + staff) | 6,196 |
| Staff | 110 |
| Student attendance | 170,533 |
| Fee payments | 36,494 |
| Parents | ~1,500 |

### 16.3 Roles

```
1  Super admin      6  Accountant
2  Student          7  Receptionist
3  Parents          8  Librarian
4  Teacher          9  Driver
5  Admin
```

### 16.4 Related documents

Repo abhi khaali hai — neeche wali cheezein **banni hain**, aur unka phase likha hua hai. Jo maujood nahi hai use maujood mat maano.

| Document | Kya hai | Kab banega |
|---|---|---|
| `PROJECT_PLAN.md` | Ye file. *Why aur what* — ADRs, phases, cross-cutting rules, conventions, risks, open questions | ✅ maujood |
| `TASKS.md` | *What next* — module-wise task breakdown: ID, points, dependencies, MVP tier, module exit gate. Is plan ka execution layer | **P0** (repo init ke saath) |
| `SETUP.md` | Local dev environment — PHP 8.4, MySQL 8.4 (port 3307), Node 22, seed data | **P0** |
| `README.md` | Repo ka entry point — kya hai, kaise chalta hai, kahan se shuru karein | **P0** |
| `docs/schema/` | ER diagram, table map, index plan (Section 6) | **P0** |
| `docs/rules/` | Business rule specs + SME sign-off — fees, exams, promotion, payroll (ADR-015). **Board-derived rules yahan circular reference ke saath likhi jaati hain** (ADR-019, R-21) | **P0 se shuru, module ke saath** |
| `docs/runbooks/` | Restore drill, session rollover, release + rollback (8.3, 8.8) | **P1** |
| `docs/help/<module>/` | Task guides aur error explanations, structured front-matter ke saath. In-app help drawer padhta hai; training manual aur future teacher assistant dono isi se bante hain (ADR-020) | **Har module ke saath, P2 se** |
| `design/reference/` | <https://insidedigit.com/schoolpedia-theme-3/> ke screenshots — colour aur layout ka source of truth (ADR-016) | **P2** |
| `design/` | Approved screen designs | **P2 se aage** |
| `.claude/agents/*.md` | Implementation aur design agent definitions. **In par is plan ka stack likha hona chahiye** — Laravel 12 + MySQL 8.4 + Blade/Livewire/Tailwind. Plan badle to ye bhi badlein | ⚠️ maujood, par **stale** — refresh karna hai |

> **Jo jaan-boojh kar nahi hai:** multi-branch / head-office ka koi design document (NG-3), aur do-application setup ke koi scripts — ek app, ek deploy (ADR-002).

---

## Change Log

| Version | Date | Change |
|---|---|---|
| 1.0 | 2026-08-29 | Initial plan — legacy Shopia migration (strangler-fig, shared MySQL DB) |
| 1.1 | 2026-08-31 | Architecture review: cross-cutting section, ADR-008…013, staffing/dependency contradictions fixed |
| 2.0 | 2026-08-31 | **Greenfield rewrite.** Legacy codebase aur database out of scope. PostgreSQL 18, multi-tenant-ready schema, two applications (Laravel API + React 19 SPA), phased MVP release. Phases P0–P9 |
| **3.0** | **2026-09-08** | **Stack aur delivery model rewrite — build zero se dobara shuru.** Teen decisions: **(1) MySQL 8.4 LTS** PostgreSQL ki jagah (ADR-014 dobara likha; materialized views → `rpt_*` summary tables, RLS → application-level scoping ke teen control 6.5, `NULLS NOT DISTINCT` → generated column, `numeric` → `decimal(12,2)`). **(2) Ek Laravel 12 application** — screens Blade + Livewire 3 + Alpine + Tailwind 4, aur usi app mein `/api/v1` future mobile app ke liye (ADR-002 dobara likha, ADR-007 ab Livewire, ADR-016 ab Tailwind + Blade components). React 19, TypeScript, MUI, TanStack, Zod, CORS aur Sanctum stateful domains hata diye gaye. **(3) Single school** — multi-branch scope se bahar (NG-3), `MULTI_BRANCH.md` superseded, par `school_id` + `academic_session_id` har table par bane hue hain (ADR-012). Naye risks R-8 (logic Livewire mein leak), R-9 (Livewire payload), R-18 (MySQL ke gaps), R-20 (design drift). Section 10.1 ke saare module statuses **reset**. Naya **ADR-018** — har page desktop/tablet/mobile teenon par responsive, 360/768/1280 acceptance widths ke saath, DoD aur CI dono mein. **ADR-016** mein design reference explicit: <https://insidedigit.com/schoolpedia-theme-3/> se colour **aur layout** dono. MVP ~7 mahine, full scope 12–14 mahine |
| **3.1** | **2026-09-09** | **Fresh-folder pass — build ek naye khaali repo mein shuru ho raha hai.** Koi architecture decision nahi badli (ADR-001…018 waise ke waise hain); document ko us repo ke hisab se sach kiya gaya hai. **Repository layout badla:** Laravel app ab **repo root** par hai, `erp/` subfolder nahi (Section 7.5, 7.6) — `docs/` aur `design/` uske bagal mein. **`_archive/`, `erp_backend/`, `erp_frontend/` hata diye gaye** — kuch carry nahi ho raha, isliye archive ka concept hi nahi (Q-18 resolved). Purane build se comparison wali narrative hatayi gayi; jahan wo ek decision justify karti thi wahan rationale bina us build ka naam liye rakha gaya hai. **`TASKS.md` ab P0 ka explicit deliverable hai** — pehle wo maujood maani ja rahi thi; Q-19 aur 12.2 ke capacity numbers ab uske ban-ne par reconcile honge. Purane task IDs (`P0-15`, `P2-13`) forward references se hataye gaye. Section 16.4 ab ek document manifest hai jisme har file ka phase likha hai, aur `.claude/agents/*.md` ko **stale** mark kiya gaya hai (wo abhi PostgreSQL + React describe karti hain). Section 1 ki timeline table ka ek broken row aur baaki dangling references theek |
| **3.5** | **2026-09-09** | **ADR-016 mein "Deliberate overrides" section add hua**, aur pehla entry: `--color-surface-dark` ab **`#362419` dark coffee brown** hai, reference ke `#191918` warm near-black ki jagah — client ki direct maang par. `--gradient-dark` bhi coffee ramp par (`#43301f → #1f1309`). Contrast verified: `ink-invert` 14.0:1, `ink-invert-muted` 7.5:1. Section ka poora point ye hai ki reference **default** hai, contract nahi — par har divergence likhi jaayegi, warna "reference wins" rule use chup-chaap revert kar dega. Is list ke bahar koi bhi divergence ab ek bug hai |
| **3.4** | **2026-09-09** | **ADR-016 reference ke against corrected — plan galat tha.** Reference (<https://insidedigit.com/schoolpedia-theme-3/>) ki apni CSS ab `design/reference/css/` mein captured hai, aur uske against ADR-016 ke chaar statements galat nikle: dark panels **warm near-black `#191918`** hain, dark brown `#3a2614` nahi; **gradients exist karte hain** (brand hue ke andar, chaar), "koi gradient nahi" nahi; **ek shadow hai** (`--shadow-navbar`), zero nahi; aur typography **poori `Geist` sans + `Geist Mono`** hai, koi serif display face nahi. Ab exact hex values, container/gutter/navbar dimensions, button aur input specs, aur card ka 3px top-border pattern likhe hain. **Teen palettes (`meadow`, `lagoon`) reference mein nahi hain** — flag kiya gaya ki wo plan ki apni addition thi aur unpar Q-17 se sign-off chahiye. Ek naya consequence: reference dekhe bina design build karna is ADR ka violation hai. Site plain curl ko 403 deti hai — full browser headers chahiye, ye bhi likh diya |
| **3.3** | **2026-09-09** | **Teacher assistant ka knowledge base din 1 se — naya ADR-020.** Bot khud scope se bahar hai (**NG-9**), par uska corpus har module ke saath banega: `docs/help/<module>/` mein structured task guides aur error explanations, `docs/rules/` ke rule answers, aur go-live se ek question log. Ye wahi pattern hai jo ADR-002 ne API ke saath liya — consumer baad mein, substrate aaj. Enforcement **DoD ka ek item** hai, aur corpus ka **aaj ka user** in-app help drawer (**F-18**) hai, isliye stale content turant dikhta hai. Naya goal **G-12**, naya risk **R-22** (KB kabhi likha na jaaye ya stale ho jaaye), naye features **F-18** aur **F-19** (assistant, future), naya **Q-22** (bot kab aur kis shape mein — aaj koi model/hosting decision nahi). Corpus mein student/staff data kabhi nahi jaayega, aur bot teacher ki apni permissions ke andar chalega. P9 ka training block ab content assemble karta hai, zero se likhta nahi |
| **3.2** | **2026-09-09** | **Board alignment added — ERP CBSE aur ICSE/ISC dono ke hisab se chalega.** Naya **§2.5** (board kya-kya badalta hai: assessment structure, subject groups, result rules, statutory document formats, external submissions) aur naya **ADR-019 — board ek effective-dated profile hai, code nahi**: `schools.board_id` + `board_profile_version` grading, assessment components aur weightage, subject groups, aggregate/eligibility rules aur template variants drive karte hain; result engine board-agnostic hai aur `if (board == …)` banned hai. Naya goal **G-11** (board-correct academic output), naya risk **R-21** (board rules galat ya purane — circular se scheme badalti hai, aur marksheet legal document hai), naya feature **F-17** (board data exports). P0 mein board profile design ek explicit task, aur P0 exit gate mein uska review; P5 ka grade scale, result engine, marksheet templates aur exit gate profile ke hisab se dobara likhe gaye. Naye open questions **Q-20** (school ka board kaun sa, dono build karein ya nahi) aur **Q-21** (board portal exports ka scope). DoD mein board-affected modules ka item |
