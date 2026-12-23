# Mobile app

The plan for the School ERP's phone app: what it is, what it is built with,
which screens it has and which `/api/v1` endpoints feed them, and how it is
run and tested on this machine.

The API contract itself is [`docs/api.md`](docs/api.md). This file does not
repeat it; it says how the app uses it.

---

## 1. What the app is

| | |
|---|---|
| **Targets** | **Android** and **iOS**. Nothing else ships. |
| **Local testing** | **Chrome** (Flutter's web target) on this Windows machine, against the local Laravel server |
| **Backend** | This application's `/api/v1`, and nothing else — no Firebase database, no second backend |
| **Auth** | Sanctum personal access tokens (ADR-003) |
| **Code lives in** | **A separate repository** (`school_erp_mobile`). This repo stays one Laravel app at the root (PROJECT_PLAN §7.5, NG-2) |

**The Chrome build is a development tool, not a product.** It is never
deployed, never linked from the website and never given to a school. A browser
user of this ERP uses the Livewire screens with a session cookie; a bearer
token sitting in a browser's storage is exactly what ADR-003 rejects for the
browser. The web target exists only so the app can be run, clicked through and
debugged in seconds without an emulator.

### Who it is for, in order

1. **Staff app (phase 1)** — teacher, class teacher, office, heads. Every
   endpoint it needs already exists.
2. **Parent & student app (phase 2)** — waits on M25-01 (parent ↔ student
   linkage and row-level authorisation), M08-16 (fees API), M12-09 (results
   for parents) and M23-09 (push token registration). Parent and student are
   not roles in `Abilities::DEFAULTS` today, because they do not use the staff
   application.

One app, one binary, both audiences: what a person sees is decided by the
`abilities` their token carries, not by a separate "parent app" build.

---

## 2. Stack

| | Choice | Why |
|---|---|---|
| Framework | **Flutter** (stable channel, Dart 3) | One codebase for Android and iOS, and `flutter run -d chrome` is a first-class target — that is the local testing loop the owner wants |
| HTTP | **dio** | Interceptors for the bearer token, the error envelope and 401 handling in one place |
| State | **Riverpod** | Testable providers, no `BuildContext` gymnastics |
| Navigation | **go_router** | Declarative routes with a redirect guard for signed-out and for missing abilities |
| Models | **freezed + json_serializable** | Immutable models, generated `fromJson`; unknown fields ignored (docs/api.md §5) |
| Token storage | **flutter_secure_storage** | Keychain on iOS, Keystore-backed on Android. On web it falls back to browser storage — acceptable only because the web build is dev-only |
| Push (phase 2) | **firebase_messaging** (FCM, which also delivers to iOS via APNs) | Only the push transport. Messages are decided and sent by the Laravel `notify` queue |
| PDFs | **open_filex / printing** | Report card PDF from `/results/cards/{id}` |
| Tests | `flutter_test`, `integration_test`, **mocktail** | See §8 |
| Lints | `flutter_lints` + `very_good_analysis` | |

Deliberately not in it: a local database as a source of truth, Firebase
Auth/Firestore, any business rule copied from the server (§6).

---

## 3. Project layout

```
school_erp_mobile/
├── lib/
│   ├── main.dart                  # reads API_BASE_URL, boots ProviderScope
│   ├── app/
│   │   ├── router.dart            # go_router + auth / ability redirects
│   │   ├── theme.dart             # copper / forest / royal, light & dark, type sizes
│   │   └── env.dart               # --dart-define values
│   ├── core/
│   │   ├── api/
│   │   │   ├── api_client.dart    # dio, base URL, Accept: application/json
│   │   │   ├── auth_interceptor.dart
│   │   │   └── api_error.dart     # the envelope: message, code, errors
│   │   ├── auth/                  # session, token store, abilities
│   │   └── widgets/               # shared form fields, empty / refusal states
│   └── features/
│       ├── auth/
│       ├── home/
│       ├── attendance/
│       ├── timetable/
│       ├── notices/
│       ├── exams/
│       ├── marks/
│       ├── results/
│       ├── leave/
│       ├── students/
│       ├── staff/
│       └── settings/              # appearance, sign out, sign out everywhere
├── test/
├── integration_test/
└── pubspec.yaml
```

Each feature folder holds `data/` (repository + models), `providers.dart` and
`ui/`. A feature never calls dio directly; it goes through its repository.

---

## 4. Screens and the endpoints behind them

The ability in brackets is what the token must carry. **If it is missing the
entry is not shown at all** — the app reads `abilities` from the login
response and `/auth/me`, rather than finding out through a 403.

### Phase 1 — staff

| Screen | Endpoints | Ability |
|---|---|---|
| Sign in | `POST /auth/login` (`device_name` = phone model) | — |
| Home (teacher dashboard) | `GET /dashboard` | — |
| My profile | `GET /auth/profile`, `GET /auth/profile/photo` | — |
| Mark attendance — class | `GET /attendance/calendar?month=`, `GET /attendance/section`, `POST /attendance/section` | `attendance.mark` |
| Mark attendance — staff | `GET /attendance/staff`, `POST /attendance/staff` | `attendance.staff.mark` |
| My timetable | `GET /timetable/mine` | `timetable.view` |
| Class timetable | `GET /timetable/section` — the classes they teach, beside their own week | `timetable.view` |
| Teacher timetable | `GET /timetable/teacher/{staff}` — waits on the staff directory, the only place another teacher is named | `staff.view` |
| Notices & events | `GET /notices`, `GET /notices/upcoming`, `GET /notices/{id}` | `notices.view` |
| Date sheet | `GET /exams`, `GET /exams/{id}/date-sheet?class=` | `exams.view` |
| Marks entry | `GET /marks/sheets`, `GET /marks/sheet`, `POST /marks/sheet`, `POST /marks/sheet/submit` | `exam.marks.enter` |
| Results & report card | `GET /results`, `GET /results/{r}/students/{s}`, `GET /results/cards/{id}` | `exams.results` |
| My leave | `GET /leave/types`, `/leave/balances`, `/leave/requests`, `POST /leave/requests`, `POST …/cancel` | `leave.apply` |
| Approve leave | `GET /leave/requests?status=PENDING`, `POST …/approve`, `POST …/reject` | `leave.approve` |
| Students | `GET /students`, `GET /students/{id}`, `GET /students/{id}/subjects` | `students.view` |
| Staff directory | `GET /staff`, `GET /staff/{id}` | `staff.view` |
| Appearance | `GET /appearance`, `PUT /appearance`, `PUT /appearance/mode` | — |
| Sign out | `DELETE /auth/logout`; "Sign out of every device" → `DELETE /auth/logout/all` | — |

**What is built so far** (2026-09-23): sign in, home, my profile, attendance,
timetable, notices, students, my leave, the date sheet and marks entry — the
whole of a **teacher's** panel. Still open for the office and the heads: the
staff register, the staff directory, approving leave, and results.

**Home is one request, not six.** `GET /dashboard` answers with the blocks
this token may have - today's registers with what is still to mark,
today's periods, the board, the diary, their own list - each gated by the
ability that owns the screen behind it, and **absent rather than empty**
when the token may not have it. A teacher opens this on a staircase
between periods; six round trips on a school's Wi-Fi is the difference
between a dashboard and a spinner.

**My profile** is their own staff file, and carries no ability: `staff.view`
is the directory - everybody else's record - and a teacher never has it,
yet their own file is theirs to read. It is read-only; anything wrong on
it is changed by the office at a desk. No payroll is in it, and Aadhaar
and PAN arrive masked.

Bottom navigation (max five): **Home · Attendance · Timetable · Notices ·
More**. Tabs the person has no ability for drop out, and More holds the rest.

### Phase 2 — parent & student (needs server work first)

| Screen | Needs on the server | Task |
|---|---|---|
| Child switcher (multi-child) | parent ↔ student linkage, every endpoint scoped to own children | M25-01, M25-08 |
| Attendance % and calendar | parent-scoped attendance read | M25-03 |
| Fees due, receipts, pay online | dues read, receipt list, payment initiate | M08-16, M09 |
| Results & report card | result read for parents | M12-09 |
| Homework | list, detail, submit | M06-06 |
| Transport route | route read | M20-06 |
| Push notifications | push token registration endpoint | M23-09 |

**IDOR is the bug to fear here** (M25). The app never builds a URL with
another child's id "because the list had it"; it only uses ids the server
returned for this token, and the server's IDOR suite is what actually
guarantees it.

---

## 5. Talking to the API

### Base URL

Passed at build time, never hard-coded:

```bash
flutter run -d chrome --dart-define=API_BASE_URL=http://localhost:8001/api/v1
```

| Where the app runs | `API_BASE_URL` |
|---|---|
| Chrome on this PC | `http://localhost:8001/api/v1` |
| Android emulator | `http://10.0.2.2:8001/api/v1` (the emulator's name for the host PC) |
| Real phone on the same Wi-Fi | `http://<PC's LAN IP>:8001/api/v1`, with the server started as `php artisan serve --host=0.0.0.0 --port=8001` |
| Live | `https://<host>/<subfolder>/api/v1` — the app is served from a subfolder (docs/DEPLOY.md), so **the subfolder is part of the base URL** |

Release builds must use `https`. Android blocks cleartext by default and iOS
ATS does too; allow `http` only in the debug manifest / debug `Info.plist`.

### Every request

- `Accept: application/json`
- `Authorization: Bearer <token>` once signed in

### The error envelope

`api_error.dart` turns every non-2xx into one type, keyed by `code`
(docs/api.md §2). The app branches on `code`, **never on `message`** (it is
translated), and shows `message` to the person as it is.

| `code` | What the app does |
|---|---|
| `unauthenticated` (401) | Clear the token, go to sign-in. Happens after "sign out everywhere", or when an admin takes an ability away from the role (that signs the role out of the app) |
| `missing_ability` (403) | Refresh `/auth/me` — abilities have changed — and rebuild the menu |
| `forbidden` (403) | "You can't open this one." Stay on the screen |
| `not_found` (404) | Empty state with `message` |
| `validation_failed` (422) | Put each `errors[field]` under its input |
| `domain_refusal` (422) | **The school said no.** Show `message` prominently — it is written for a person ("Sunday — the weekly holiday") |
| `too_many_requests` (429) | Wait `Retry-After`, then let the person try again. Login allows 6 attempts a minute |
| `server_error` (500) | Generic "Something went wrong, try again"; nothing else is disclosed |

Marks entry is the one partial-success case: a `422` there still carries
`data.saved`. Mark those rows saved and put `errors["rows.<student>.<part>"]`
on the refused cells.

---

## 6. Rules the app must not reimplement

Straight from docs/api.md §4. Ask the server, show the answer:

- which days can be marked (`/attendance/calendar`, and `refusal` on the roll);
- what a leave costs, and whether it is left — use `days` from the response;
- what a student studies — `/students/{id}/subjects`, never the class list;
- pass marks and results — `pass`, `status` come from the server;
- who a notice is for — whatever `/notices` returns is the answer;
- attendance and leave status codes — read `statuses` from the response,
  do not hard-code `P A L H LV OD`.

Attendance sends **only the exceptions**; everyone not sent is present, same
as the grid on screen.

---

## 7. Look and feel

- `GET /appearance` returns `brand`, `mode` and `sizes`. The app maps `brand`
  to its own `ColorScheme`, from the same tokens the web uses
  (`resources/css/app.css`):

  | brand | primary | primary deep |
  |---|---|---|
  | `copper` | `#9f6104` | `#7d4e03` |
  | `forest` | `#2f6b4f` | `#22503b` |
  | `royal` | `#2d5da8` | `#21477f` |

  Ink `#191918`, paper-ish off-white `#faf9f5` for text on dark.
- `sizes` (px per text role) become the app's `TextTheme`, so a teacher who
  bumped body text on the web gets the same on the phone.
- Light/dark follows `mode`; changing it in the app calls `PUT /appearance/mode`.
- Design for **360 px wide** first (ADR-018's phone width). Touch targets at
  least 48 dp. Long lists (roll, marks sheet) scroll with a sticky header and a
  sticky Save.
- The design language is the approved reference in `design/reference/`:
  **square** (`--radius: 0`), flat, underlined inputs, uppercase mono
  overlines. Do not pull in Material defaults wholesale — override shapes and
  input decoration in `theme.dart`. **Nothing in the app is rounded**, so a
  teacher who uses the web and the app sees one product (owner, 2026-09-23).

### The home screen's shape

The owner picked the arrangement out of a working school app (2026-09-23) and
it is followed top to bottom — **the layout is the reference's; everything
drawn into it is the ERP's**:

1. **A brand bar** across the top, fixed: the school's initial on a plate, its
   name, the date as an overline, and their photograph on the right, which is
   the way into My profile. It closes on the web's three-colour brand bar.
2. **An identity card** on the brand gradient: photograph, greeting, name,
   post, and the employee code on a plate.
3. **Two figures side by side** — **`x-stat` ported whole**: a 3 px rule in
   the accent along the top, the wash fading out of the top-left corner, the
   overline and the accent icon square, the figure at display size, the bar
   for a share of a whole, and two small tinted facts under it. Present today,
   and My roll.
4. **Quick services**: a grid three across, **each one its own button** with
   its own accent rule, gradient face and shadow, sinking under a thumb. Eight,
   then More. One list with the More screen (`app/destinations.dart`), so the
   two cannot disagree.
5. **The day**: registers, periods, the list, the board, the diary — each a
   heading with the brand mark and a lifted card under it.

### What the phone adds to the ERP's language

Same square, same two faces, same colour tokens — and then the things a desk
screen does not need:

| | |
|---|---|
| **Depth** | A card is the same hairline rectangle with a soft shadow under it instead of sitting flat. On dark, where a shadow is invisible, the hairline alone does it |
| **The brand, as a gradient** | The bar and the identity card run deep-to-light across; an action's face and the chip that wants attention carry amber into copper. `ErpColors.gradientBand` / `gradientTile` / `gradientBrand` |
| **Motion** | A tap sinks 6% and comes back; each block settles in a step behind the one above it; a share-of-a-whole bar grows into place; the bottom bar's rule slides onto the tab you land on. All of it under a third of a second |
| **Figures, large** | Mono at ~26 px on a stat, read at arm's length |
| **A bottom bar that says where you are three ways** | The brand rule above the tab, the filled icon, and the label in the brand colour — colour is never the only signal |

Mono is for figures, codes and clock times — where digits have to line up —
and for the overline headings the web already uses. Not for body text and not
for buttons.

An **empty section** is not a grey box: an icon, the sentence, and the ERP's
square mono button to the place, where there is one to go to.

**Looking at it without a device:** `flutter test test/preview/render_preview.dart
--update-goldens` in the app repo renders Home and My profile to PNGs under
`test/preview/`. It is deliberately not a `*_test.dart`, so a design change
never "fails the suite"; a real device is still the last word.

---

## 8. Running and testing locally (Windows + Chrome)

### One-time setup

1. Install the Flutter SDK (stable) and add it to `PATH`. `flutter doctor`
   should show **Chrome** and **Android toolchain** green. The Xcode row stays
   red on Windows — expected (see iOS below).
2. Android Studio for the Android SDK and an emulator (Pixel, API 34+).
3. `git clone` the `school_erp_mobile` repo, then `flutter pub get` and
   `dart run build_runner build -d`.

### Every day

Terminal 1 — the ERP (this repo):

```bash
composer dev          # server on 8001 + queue + logs + vite
```

Terminal 2 — the app:

```bash
flutter run -d chrome --web-port=5500 \
  --dart-define=API_BASE_URL=http://localhost:8001/api/v1
```

Then in Chrome press **F12 → device toolbar (Ctrl+Shift+M)** and pick a
360 × 800 phone, so the layout is the one a phone gets. `r` in the terminal
hot-reloads, `R` restarts.

Sign in with the seeded accounts (`admin@school.test` / `password`, and the
teacher account from the seeders) to see how the menu changes with abilities.

### CORS — why Chrome works

Chrome runs the app on `localhost:5500` and the API is on `localhost:8001`: two
origins, so the browser asks CORS. Laravel's built-in default (no
`config/cors.php` in this repo) already allows `api/*` from any origin with
`supports_credentials: false`, and the app sends a bearer token, not a cookie —
so it works without changes. **Do not publish `config/cors.php` and do not turn
on `supports_credentials`** to "fix" anything here: the native apps do not use
CORS at all, and cookies are the screens' business (ADR-003).

### What Chrome cannot tell you

| Thing | In Chrome | Check it on |
|---|---|---|
| Push notifications | Not wired on web (`kIsWeb` guard) | Android emulator with Play services, real iPhone |
| Secure token storage | Browser storage, not Keychain/Keystore | Device |
| Opening the report card PDF | Opens in a browser tab | Device |
| Camera / file picker (phase 2) | Browser picker | Device |
| Back button, notch, keyboard covering inputs | Not realistic | Device |
| Performance of the marks sheet with 45 students | Desktop CPU flatters it | A **mid-range Android** phone (M25-09) |

Rule: Chrome for the daily loop, **an Android device before every merge that
touches a screen**, and a real iPhone before every release.

### Automated tests

```bash
flutter test                               # unit + widget tests
flutter test integration_test -d chrome    # flows, against a running local server
```

- **Unit** — the error envelope parser (every `code` above), ability gating,
  the attendance "exceptions only" payload builder, the marks partial-success
  merge.
- **Widget** — each screen in its states: loading, data, empty,
  `domain_refusal`, no ability.
- **Integration** — sign in → mark a section → see the refusal on a Sunday;
  apply for leave → cancel it; sign out everywhere → next call lands on
  sign-in. Run against the local server with seeded data, never the live site.

On the server side, every endpoint the app uses is already covered by
`tests/Feature/Api/ApiStandardsTest.php` and `ApiEndpointsTest.php`. A new
endpoint the app needs is added there, and to `docs/api.md`, in the same PR.

---

## 9. iOS from a Windows machine

An iOS build needs macOS and Xcode; it cannot be produced on this PC. Two ways:

- **Cloud build** — Codemagic (or GitHub Actions on a macOS runner) builds the
  `.ipa` from the repo and pushes it to TestFlight. Needs an Apple Developer
  account (paid, yearly) for signing.
- **A Mac** — any Mac with Xcode, only for building and signing.

Day-to-day development still happens on Windows in Chrome and on Android;
iOS is checked on TestFlight builds.

---

## 10. Release

| | Android | iOS |
|---|---|---|
| Identifier | `in.schoolopedia.erp` (decide once, never change) | same bundle id |
| Store | Google Play Console (internal testing → production) | App Store Connect (TestFlight → review) |
| Signing | upload keystore, kept **outside** both repos | certificates via Codemagic / Xcode |
| Min version | Android 8.0 (API 26) | iOS 13 |
| Build | `flutter build appbundle --dart-define=API_BASE_URL=…` | `flutter build ipa --dart-define=API_BASE_URL=…` |

- Version = `pubspec.yaml` `version: x.y.z+build`; the build number goes up on
  every store upload.
- **`/api/v1` is frozen in shape** (docs/api.md §5). An old build on a
  parent's phone keeps calling v1 for months; the app ignores fields it does
  not know, and a breaking change is `/api/v2`, never an edit to v1.
- Privacy: the stores ask what data is collected. Students' personal data
  (M25 consent) must be declared honestly; Aadhaar and PAN never reach the app
  unmasked, and payroll never reaches it at all.

---

## 11. Server-side work the app is waiting on

Tracked in `TASKS.md`; listed here so the app's roadmap and the server's agree.

| Needed for | Task | State |
|---|---|---|
| Device list + revoke screen for admins | ADR-003 consequence, P1 | not built |
| Push token registration (`POST /devices` or similar) | M23-09 | ◐ notices done, push token open |
| OpenAPI spec for generating/validating the client | G-10 (Scramble) | not installed |
| Parent ↔ student linkage and parent/student tokens | M25-01 | ☐ |
| Fees: dues, receipts, pay | M08-16, M09 | ☐ |
| Results for parents | M12-09 | ◐ |
| Homework | M06-06 | ☐ |
| Transport route | M20-06 | ☐ |

---

## 12. Order of work

1. **Skeleton** — repo, flavors via `--dart-define`, dio client, error
   envelope, token store, router with auth redirect, theme from `/appearance`.
   Running in Chrome against local 8001.
2. **Sign in / me / sign out** — including "sign out everywhere" and the 401
   path back to sign-in.
3. **Attendance** — the teacher app's core (M05-13): calendar, roll,
   exceptions-only save, refusal state.
4. **Timetable (mine) + Home.**
5. **Notices & events.**
6. **Leave** — apply, balances, cancel; approve/reject for heads.
7. **Date sheet → marks entry → results + report card PDF.**
8. **Students and staff directory.**
9. **Android internal test track**, then **TestFlight**.
10. **Phase 2** (parent & student) once §11 lands on the server.
