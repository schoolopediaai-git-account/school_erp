# School ERP

A school management system for Indian **CBSE / ICSE** schools, built from
scratch as one Laravel application serving both the browser screens and a
`/api/v1` surface from the same services.

The board is treated as a **profile**, not as code: grade scales, assessment
components, subject groups and certificate templates are data, so supporting
CBSE and CISCE does not mean two branches of the same feature.

---

## Tech stack

### Application

| | | |
|---|---|---|
| Language | **PHP** | 8.2 (8.4 is the target) |
| Framework | **Laravel** | 12 |
| UI layer | **Livewire** | 3 |
| Client-side behaviour | **Alpine.js** | ships with Livewire |
| Styling | **Tailwind CSS** | 4 |
| Asset build | **Vite** | 7 |
| Templating | **Blade** | components, no separate SPA |

### Data and storage

| | | |
|---|---|---|
| Database | **MySQL 8.4 LTS** | InnoDB, `utf8mb4`, UTC |
| API authentication | **Laravel Sanctum** | personal access tokens for `/api/v1` |
| Screen authentication | **Session guard** | cookie + CSRF |
| Image processing | **Intervention Image 3** | every upload converted to WebP |
| File storage | **Private disk** | streamed by the app, never served statically |

### Quality

| | | |
|---|---|---|
| Tests | **Pest 3** | feature tests run against MySQL, not SQLite |
| Browser tests | **Laravel Dusk 8** | every screen checked at 360 / 768 / 1280 |
| Code style | **Laravel Pint** | |
| Logs | **Laravel Pail** | |

### Conventions the codebase holds to

- **One application, two surfaces.** A screen and an API endpoint call the same
  service. Neither owns business logic.
- **Responsive from day one.** Mobile 360, tablet 768, desktop 1280 are each an
  acceptance condition, not a later pass.
- **Controlled vocabularies live in one `lookups` table.** Columns store ids;
  every caller — form, API, import, seeder — speaks stable codes.
- **Money is `decimal`, never float. Financial records are append-only.**
- **Documents are private.** Uploads go to a private disk and are streamed after
  an authorisation check; nothing is copied into `public/`.

---

## Modules

29 modules, delivered in phases. The first eleven form the go-live scope.

### Foundation

| | Module | What it covers |
|---|---|---|
| M00 | Foundation & Domain Design | Entity model, core and financial schema, board profile, business-rule specs |
| M01 | Platform Core | Auth, roles and abilities, scoping, document numbering, lookups, file storage, audit trail |
| M02 | Design System & App Shell | Tokens, Blade component library, tables, form kit, navigation, help drawer |

### Academics

| | Module | What it covers |
|---|---|---|
| M03 | Student Information | Register, admission, documents, bulk import, student API |
| M04 | Academics & Timetable | Classes, sections, subjects and marks schemes, periods, routine builder |
| M05 | Attendance | Student and staff attendance, registers, absentee alerts |
| M06 | Homework & Lesson | Homework, lesson plans, syllabus tracking |
| M07 | Session Rollover | Promotion, carry-forward, opening a new academic session |

### Finance

| | Module | What it covers |
|---|---|---|
| M08 | Fees Collection | Fee structures, assignment, discounts, fines, receipts, dues |
| M09 | Payment Gateway | Online payment, reconciliation, refunds |
| M10 | Accounts | Ledger, income and expense, day book, reports |

### Examinations

| | Module | What it covers |
|---|---|---|
| M11 | Examination | Exam scheme, marks entry, grade bands |
| M12 | Results & Marksheets | Result processing, ranks, board-shaped marksheets |
| M13 | Online Exam | Question bank, online tests |
| M14 | Certificates & Print | Transfer certificate, character certificate, identity cards |

### People and operations

| | Module | What it covers |
|---|---|---|
| M15 | HR & Staff | Staff records, personal file, documents with expiry |
| M16 | Payroll | Salary structure, payslips, statutory deductions |
| M17 | Leave | Leave types, applications, approvals, balances |
| M18 | Library | Catalogue, issue and return, fines |
| M19 | Inventory | Stock, purchase, issue |
| M20 | Transport | Routes, vehicles, stops, student allocation |
| M21 | Dormitory | Hostel blocks, rooms, allocation |
| M22 | System & Settings | School profile, masters, configuration |

### Communication and portals

| | Module | What it covers |
|---|---|---|
| M23 | Communication | Notices, SMS, email, push |
| M24 | Chat | Internal messaging |
| M25 | Parent & Student Portals | Self-service views of attendance, fees, results |

### Public-facing

| | Module | What it covers |
|---|---|---|
| M26 | Website CMS | Public school website |
| M27 | Online Admission | Public enquiry and application flow |
| M28 | Hardening & Go-Live | Performance, security review, backup drills, launch |

---

## Where things are

| | |
|---|---|
| `docs/DEPLOY.md` | Deploying to the live server |
| `docs/help/` | End-user help content, written with each module |
| `design/reference/` | The approved visual reference and its tokens |

The local setup notes, the architecture decisions and the task-level plan are
kept outside this repository.
