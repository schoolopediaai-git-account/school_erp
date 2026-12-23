# Smart class → Games: plan (draft, 2026-11-20)

Status: **plan only, nothing built.** Build starts only when the owner says "go".

## 1. What the owner wants
- Games are made on **claude.ai** (outside the ERP), like the sample "Algebra Balance Lab"
  (claude.ai/artifact/SQHEvoGm1SYXHtDKNAqZmP).
- The teacher **downloads the game as one `.html` file** from claude.ai and **uploads it in the ERP** on an upload panel.
- A game is linked **topic-wise**, with the same flow as the E-library: Class → Book → Chapter → Topic. General books
  work as before.
- Students and parents **play it in the mobile app**.

## 2. What the sample game is (studied)
| Point | Sample |
|---|---|
| File | One HTML file, about 30 KB. All CSS and JS are inline. |
| Outside links | three.js r128 from `cdnjs.cloudflare.com` (3D scale), Google Fonts (Baloo 2, Nunito) |
| Screens | Home → 1 · Learn (6 steps) → 2 · Game (8 levels, stars 3/2/1 by tries) → 3 · Quiz (10 questions, A–D, solution after each) → Result |
| Data | Questions are hard-coded in the JS (`STEPS`, `LEVELS`, `QUIZ`). |
| Sound | Made in code (WebAudio), no audio files. Mute button. |
| Storage / network | None: no fetch, no localStorage. The score lives only while the page is open. |
| Branding | Has the "SCHOOLOPEDIA · POCKET SCHOOL" header and a title "Class 5 Maths · Introduction to Algebra". |
| Mobile | Made for a phone: safe-area padding, touch drag, a bottom sheet. |

What this means for us:
- The ERP **does not need to understand** the game. It stores the HTML file and the app shows it in a WebView.
- The phone needs **internet for the CDN and the fonts** the first time. After that the WebView cache helps, but that is not
  guaranteed (see Q4).
- The score stays inside the game unless the game reports it to the app (see Q6).

## 3. Flow

### 3.1 ERP: upload panel (Smart class → Manage Games)
- The same screen layout as Manage E-library:
  - tabs **Class books / General books**;
  - choose Class → Book → Chapter → Topic;
  - the topic's games are listed under it.
- **Upload game** (drawer):
  - choose the `.html` file (max 10 at once, the same as PDFs);
  - **Name** is filled from the file's `<title>`, and the teacher can change it;
  - optional **cover picture**: if none is given, a coloured tile with the name is shown;
  - ticks **For students** / **For parents** (the same as E-library PDFs).
- **Preview** on the website: the game opens in a safe sandboxed frame inside a drawer, so the teacher can check it
  before saving.
- Change name / cover / link, **Remove** (soft delete, red button), the same as PDFs.
- Settings → **Games settings**: biggest game file (default 2 MB).

### 3.2 Checks on upload (reason shown in the centred popup)
- It must be a `.html` file that really is HTML, within the size limit.
- **Refused** if it has:
  - a password/login form;
  - links that open outside sites (`window.open`, `<a href="http…">`);
  - `fetch` / XHR / WebSocket to any site;
  - scripts from sites outside an allowed list (cdnjs, jsdelivr, unpkg, Google Fonts).
- A warning but allowed: no `<title>`.

### 3.3 Safety when it runs (the main risk)
A game is code written outside the ERP, so it is treated as untrusted:
- **Served from its own path** with a strict Content-Security-Policy: no connections, scripts only from the allowed CDNs,
  no forms, no top navigation.
- **App:** the game is downloaded with the token, then shown in a WebView **from the local file, with no token, cookies
  or ERP session inside it**. The game can never call the ERP API.
- **Web preview:** `<iframe sandbox="allow-scripts">` without `allow-same-origin`, so it cannot read the ERP's
  cookies.

### 3.4 Mobile app
- The Smart class home section: the **Games** tile becomes live (no clock) once at least one game is ready for that
  person.
- Games screen:
  - the same Class / Book / Chapter / Topic picker as the E-library;
  - a grid of game cards (cover + name);
  - a tap opens the game **full screen**, with a small ✕ (Close) on top;
  - portrait and landscape both work;
  - sound follows the game's own mute button.
- The topic page in the E-library also shows "Games for this topic" (link both ways, like `book_links`).
- A new package `webview_flutter` (official Flutter package). JavaScript is on; file and network access are limited as
  in §3.3.

### 3.5 claude.ai prompt (given on the upload drawer, like the flip book prompt)
The ERP shows a ready prompt to paste on claude.ai with the topic filled in. It asks for:
- one self-contained HTML file, phone first, English only;
- Learn → Game → Quiz;
- no outside links, no login, no storage;
- libraries only from cdnjs;
- (if Q6 = yes) call `SchoolGame.finish({score, max, stars})` at the end.

## 4. Data (smart class DB)
- `sc_games`:
  - links: `class_id`, `subject_id` (book), `chapter_id`, `topic_id` (nullable, the same rules as `sc_documents`);
  - `title`;
  - file: `file_path`, `file_size`, `sha256`, `original_name`;
  - `cover_path`;
  - `for_students`, `for_parents`;
  - `uploaded_by`, datetimes, `deleted_at`.
- `sc_game_plays` (only if Q6 = yes): `game_id`, `student_id`, `user_id`, `score`, `max_score`, `stars`, `played_at`.
- Main DB: `games_settings`, or new columns on `elibrary_settings` for `max_game_kb`.
- Live: update SQL only (two files), the same as the flip book.

## 5. Abilities / licence
- The licence code `smart_games` and the abilities `games.view`, `games.child` already exist.
- New abilities:
  - `games.manage`: class books;
  - `games.general`: general books.
- The Games sidebar item loses "Coming soon" once games exist.

## 6. Questions for the owner
1. **Website play:** play only in the app (like the flip book), with the website as preview for the teacher only? Or
   can students and staff also play on the website?
2. **File type:** only one `.html` file? Or also a zip (HTML + pictures/sounds)? A zip lets a game carry its own
   pictures.
3. **Many games per topic** allowed? (Suggested: yes, any number.)
4. **Internet:** games need internet for three.js and the fonts (CDN).
   - (a) OK: the app needs internet to play.
   - (b) The ERP downloads those library files at upload time and puts them inside the game, so it works offline after
     the first download. This is more work.
5. **Header branding:** the sample has the "SCHOOLOPEDIA" header. Leave the game as claude.ai made it? Or does the
   prompt ask for the school's name/logo instead?
6. **Score:** should a student's score/stars come back to the ERP (a "Game report" for the teacher: who played, score)?
   Or is play only, with nothing saved?
7. **Quiz module:** the sample game already has its own Quiz tab. Does the separate Smart class **Quiz** module stay
   "Coming soon" for later (a different, ERP-made quiz)? Or is it dropped?
8. **Notification:** tell students/parents when a new game is added to their class (the same as E-library PDFs, after
   Save)?
9. **Who uploads:** the same people as Manage E-library (class books / general books permissions), or a separate
   permission?
10. ~~Size limit~~ **Answered (2026-11-20):** the admin sets it in Settings, not fixed in code. See §7.

## 7. Owner answers (2026-11-20)
These answers replace anything above that says otherwise.

- **Q1 (where it plays):** **app only.** On the website a game shows an **App only** badge. Only the people who may
  upload see a **Preview** (sandboxed frame).
- **Q2 (file type):** **zip only.** The teacher puts the claude.ai `.html` (and any pictures/sounds) in a zip.
  - Inside the zip: exactly **one `.html` file** (any name; it is the start page), plus, optionally:
    - pictures: `png jpg jpeg webp gif svg`;
    - sounds: `mp3 ogg wav m4a`;
    - `css js json`;
    - fonts: `woff woff2`.
  - Anything else (PDF, PHP, EXE, APK, a second HTML, a zip in the zip) **refuses the whole zip**, with the reason in
    the centred popup. The zip is checked in the browser first (fflate, as for flip books) and again on the server.
  - Max 10 zips at once.
  - The server stores the zip as it is. The app downloads it once, unzips it on the phone and opens the HTML from
    there.
- **Q3:** any number of games per topic.
- **Q4:** **internet is needed** to play (CDN libraries and fonts load online). No offline bundling.
- **Q5 (school name and logo):** they come **from the API**, not from the zip. The app gives them to the game:
  - `window.SchoolGame = { school: { name, logo }, student: { name } }` is set before the game starts, and `logo` is
    a picture the game can show directly;
  - the claude.ai prompt asks the game to show this name and logo in its header (and "Schoolopedia" if they are
    missing);
  - a game made without it still runs, with its own header.
- **Q6 (score):** **yes, a student-wise Game report.**
  - The prompt asks the game to call `SchoolGame.finish({ score, max, stars })` at the end (and
    `SchoolGame.start()` when play begins). The app sends it to the API: `POST /api/v1/games/{game}/plays`.
  - It is saved for a **student** only: a student login, or a parent playing as the chosen child. Staff plays are not
    saved.
  - Reports → **Game report**:
    - filters: Class, Section (two dropdowns), Game, dates;
    - one row per student: plays, best score, last score, stars, last played;
    - students who never played show as "Not played".
  - A game that never calls `finish` is listed with "No score from this game".
- **Q7:** the **Quiz** module stays **Coming soon**. It will be a separate quiz, made in the ERP later.
- **Q8:** **yes, notify** students/parents of that class when a game is saved. This works the same way as E-library
  PDFs (`notified_at`, once, after Save).
- **Q9 (who uploads):** **its own permissions in Settings → Roles.** Only a role that has them sees Manage Games and
  can upload:
  - `games.manage`: games on class books;
  - `games.general`: games on general books;
  - `games.report`: the Game report.
- **Q10 (size limit):** Settings → **Games settings** → box **Biggest game file** (in MB). The admin changes it any time,
  and every upload is checked against it (the server and the browser both check). The ERP default is 2 MB, the
  smallest is 1 MB and the biggest is the server's own upload limit. The screen shows that limit beside the box, so
  the admin cannot set more than the server takes. This works the same way as the E-library PDF size setting.
  The limit is for the **whole zip**.

## 7a. E-library and Games are separate modules (owner, 2026-11-20, after the build)
These answers replace anything in §9 that says otherwise.
- **One shared list, separate modules.** The Class → Book → Chapter → Topic list is made once, in Manage E-library, and
  Games uses the same list. Everything else is separate:
  - the Games screens, menu, permissions (`games.*`), licence (`smart_games`), notifications and report;
  - a person with only Games permissions (no `elibrary.*`) and a school with `smart_elibrary` off but `smart_games` on
    must still be able to manage and play games;
  - no Games code may need an E-library ability, and no E-library code may need a Games ability.
- **No games inside the E-library.**
  - Remove `game_count` from the E-library API (chapter and topic resources).
  - Remove the app's "Games for this topic / chapter" button on E-library pages.
  - Games open only from the Games tile and screens.
  - (Kept: Manage E-library still refuses to remove a chapter or topic that has games on it, because removing it would
    silently take those games away.)
- **Own settings page:** Settings → **Games settings** (route `settings.games`, ability `games.settings`, admin and
  principal by default). It has its own main-DB table `game_settings` (one row, `max_game_mb`, default 2) instead of
  a column on `elibrary_settings`. The Games card on E-library settings is removed.

## 8. Follow-ups (owner confirmed, 2026-11-20)
1. **Score history:** every play is saved as its own row (date and time, score, max, stars). The report shows best
   score and plays count per student. A student's row opens a drawer with **the full history** of that student's
   plays, newest first.
2. **New APK:** a new app build goes out with this update. An older app keeps showing Games as "Coming soon".
3. **Removed game:** its plays stay in the report, with the game named "(removed)".

**"go" given 2026-11-20.**

## 9. Build contract (2026-11-20): shared by every agent

Decisions made at build time (nothing here changes an owner answer):
- **Settings:** the size box sits on the existing **Settings → E-library settings** page, in a new **Games** card
  (column `elibrary_settings.max_game_mb`, default 2, min 1, max = the server's upload limit). There is no new
  settings page.
- **Who gets a score:** a play is saved only when the app sends a `student_id` the caller may act for (a parent's
  child, `ParentScope::allowsStudent`). Student logins are not linked to student rows, and staff plays are never saved.
- **Where games live:** games use the E-library tree (E-library classes → `sc_subjects` books → chapters → topics) and
  the same "who can play it" ticks: `for_staff`, `for_parents`, `for_students`.
- **Storage:** `smartclass/games/<id>/game.zip` (what the app downloads) plus `smartclass/games/<id>/files/...`
  (unpacked once at upload, for the web Preview only), on the private `local` disk.

### 9.1 Data (agent A)
Smart class DB (`smartclass` connection, `database/migrations/smartclass/2026_11_21_5000xx_*`):
- `sc_games`:
  - `id`, `subject_id` FK, `chapter_id` nullable FK, `topic_id` nullable FK. The target rules are the same as
    `sc_documents`: a class book needs a chapter, and the topic is optional ("whole chapter"); a general book may sit on
    the book, a chapter or a topic.
  - `title` 200, `cover_path` nullable;
  - file: `file_path`, `file_size`, `sha256` 64, `original_name`, `entry_path` (the HTML inside the zip),
    `file_count`;
  - `for_staff`, `for_parents`, `for_students` bool;
  - `sort_order`, `is_active` (default 1), `notified_at` nullable, `uploaded_by` nullable;
  - datetimes, `deleted_at` (soft delete, keeping keys like Document).
- `sc_game_plays`:
  - `id`, `game_id` FK (no cascade: plays stay after a soft delete);
  - `student_id` (main DB id, no FK across DBs), `user_id` (who played: the parent's login);
  - `score` decimal(8,2) nullable, `max_score` decimal(8,2) nullable, `stars` tinyint nullable;
  - `started_at` nullable, `finished_at`, `created_at`;
  - index (`student_id`, `game_id`), index (`game_id`, `finished_at`).

Main DB: `2026_11_21_600000_add_max_game_mb_to_elibrary_settings` (unsigned smallint, default 2).

Live: `docs/design/smart-class-games-update.sql` (smart class DB) and `docs/design/smart-class-games-main-update.sql`
(main DB). Both use the same style as the flip book SQL: guarded, safe to run twice, with migration rows.

### 9.2 Models and services (agent A)
- `App\Models\SmartClass\Game` (SoftDeletesKeepingKeys, factory `GameFactory`):
  - `subject()`, `chapter()`, `topic()`, `plays()`;
  - `scopeActive`.
- `App\Models\SmartClass\GamePlay` (factory).
- `App\Support\Access\GamesScope`, mirroring `ElibraryScope`:
  - `audience()`, `readAbility()` (`games.view` staff/student, `games.child` parent), `canReadAny()`;
  - `canManageClassBooks()` (`games.manage`), `canManageGeneral()` (`games.general`), `canManageGame()`;
  - `canRead(User, Game)`, `readableGames(Builder, User)`: tick + switched on (game, book, chapter, topic, class);
  - `tickColumn()`.
- `App\Services\SmartClass\GameZip`:
  - `check(string $zipPath, string $originalName): array{entry, files, bytes}`. Throws `DomainRefusal` (field
    `files`) with the plain reason.
  - Rules:
    - a real zip;
    - exactly one `.html`/`.htm`;
    - only the allowed extensions (§7 Q2);
    - no `..`, absolute paths or symlinks;
    - at most 500 entries, unpacked size at most 5 × the zip limit;
    - the HTML must not hold:
      - `<form` with a password input;
      - `fetch(`, `XMLHttpRequest`, `WebSocket`, `navigator.sendBeacon`;
      - `window.open`;
      - an `<a href="http...">`;
      - a `<script src>` / `<link href>` to a host outside the allow list: `cdnjs.cloudflare.com`, `cdn.jsdelivr.net`,
        `unpkg.com`, `fonts.googleapis.com`, `fonts.gstatic.com`.
  - **Harmful script check (owner, 2026-11-20).** Every text file in the zip is read, not only the HTML: `.html .htm
    .js .css .json .svg`. Any of these refuses the whole zip, and the popup names the file and the reason in plain
    words (for example "game.js tries to read the phone's saved logins (document.cookie)"):
    - reaching the outside: `fetch(`, `XMLHttpRequest`, `WebSocket`, `EventSource`, `navigator.sendBeacon`,
      `importScripts`, `serviceWorker`, `RTCPeerConnection`;
    - leaving the game: `window.open`, `top.location` / `parent.location` / `window.location =` / `location.href =` /
      `location.replace(` / `location.assign(`, `<meta http-equiv="refresh"`, `<base`, `javascript:` links;
    - hidden or run-from-text code: `eval(`, `new Function(`, `setTimeout("…")` / `setInterval("…")` with a string,
      `atob(` together with eval/Function/document.write, `String.fromCharCode` chains (more than 20 numbers), any
      unbroken base64/hex run longer than 2000 characters in a script, `document.write(` of a `<script`;
    - private data and device: `document.cookie`, `localStorage`, `sessionStorage`, `indexedDB`,
      `navigator.geolocation`, `getUserMedia` / `mediaDevices`, `navigator.clipboard`,
      `Notification.requestPermission`, `navigator.credentials`, `PaymentRequest`;
    - frames and plugins: `<iframe`, `<frame`, `<object`, `<embed`, `<applet`, `<portal`;
    - mining and heavy code: `WebAssembly`, `.wasm` files, and the words `coinhive`, `cryptonight`, `miner.start`;
    - forms: any `<form`, `<input type="password"`;
    - SVG: a `<script` or `on…=` event attribute inside an `.svg`;
    - outside files: `<script src>`, `<link href>`, CSS `@import` / `url(http…)` to a host outside the allow list;
      `<a href="http…">`.
  - The same list is in the browser check (agent B, `game-zip-check.js`), so the teacher sees the reason before
    uploading, and the server checks again (the browser can be bypassed). One list for both: the server's
    `GameZip::RULES` (pattern, plain reason) is exported to the page as JSON, and the JS reads it, so the two never
    differ.
  - Second wall: even if something slipped through, the game runs with no way out. On the web, the Preview has a
    sandboxed frame and a strict CSP (§9.3). In the app, the player adds the same CSP as a `<meta
    http-equiv="Content-Security-Policy">` at the top of `<head>` (agent D), with no ERP token or cookie in the
    WebView.
  - No antivirus engine runs on the live host (FTP only), so these rules are the check.
  - `title(string $zipPath, string $entry): ?string`: the HTML `<title>`.
- `App\Services\SmartClass\GameFiles`:
  - `maxBytes()` = min(setting, server limit), `maxLabel()`;
  - `store(UploadedFile $zip): array` (path, size, sha256, original_name, entry, file_count; unpacks `files/`);
  - `storeCover()` (the same rules as E-library covers);
  - `zipPath(Game)`, `filePath(Game, string $relative): ?string` (safe join, null if missing), `coverPath(Game)`.
- `App\Services\SmartClass\GameManager`:
  - `const MAX_PER_UPLOAD = 10`;
  - `upload(User $by, array $target, array $items, array $meta, ?UploadedFile $cover): Collection<Game>`. `$items` =
    `list<{file: UploadedFile, title: ?string}>`, `$meta` = `{for_staff, for_parents, for_students}`. A title left empty
    comes from `<title>`, else the file name. It notifies once (GameNotifier).
  - `updateGame(User, Game, array $data, ?UploadedFile $cover, bool $removeCover)` (title, target, ticks);
  - `replaceFile(User, Game, UploadedFile)`, `setActive()`, `moveGame()`;
  - `removeGame()`: soft delete, files kept so the report still names it.
  - The target is checked through `ElibraryManager::checkTarget` (or the same rules), and the manage rights through
    GamesScope.
- `App\Services\SmartClass\GameCatalogue` (reading):
  - `classes(User)` / `classBooks(User, classId)` / `generalBooks(User)`: only books with at least one playable game;
  - `chapters(User, Subject)`: with topics, each with `game_count`;
  - `games(User, subjectId, ?chapterId, ?topicId)`, `playableGame(User, id)` (404 otherwise);
  - `countFor(User): int` (for SmartClassModules);
  - `countForChapter(User, Chapter)`, `countForTopic(User, Topic)` (for the E-library API's `game_count`).
- `App\Services\SmartClass\GameNotifier::added(Collection $games)`: the same pattern as ElibraryNotifier. It uses
  notification `GameAdded` (database + push, the same channels as ElibraryPdfAdded), `notified_at`, and the audience
  through GamesScope (ticks), and is sent once.
- `App\Services\SmartClass\GamePlays::record(User $by, Game $game, ?int $studentId, array $result): ?GamePlay`.
  `$result` = `{score?, max?, stars?, started_at?}`, clamped: `stars` 0..5, `score` ≤ `max`, numbers ≥ 0. Staff →
  null (not saved). A parent with a student who is not their child → 403.
- `SmartClassModules::hasContent('games')` → `GameCatalogue::countFor($user) > 0`.
- `Abilities.php`: add `games.manage`, `games.general` and `games.report` (staff only), with plain descriptions in the
  same style as `elibrary.manage`. `Menu.php`: add **Manage Games** under Smart class (ability any of manage/general,
  route `smartclass.games.manage`), and **Game report** under Reports (`games.report`, route `reports.games`). Both
  routes are made by agents B and C, so guard the menu with `Route::has` if the menu would break without them.
- `ElibrarySettings` (Support): `maxGameMb()`, `maxGameBytes()`, and the save keeps `max_game_mb`. Constant
  `MIN_GAME_MB = 1`. The settings screen gets a Games card with the box.

#### Built additions / changes (agent A, 2026-11-20)
Built as above, with these differences and extras. B, C and D: read these before using the classes.
- **Storage folder is random, not the id:** `smartclass/games/<random 40>/game.zip` and `.../files/...`. The files are
  written before the row exists (a disk write cannot roll back). The folder is always `dirname($game->file_path)`
  (`GameFiles::folderOf($game)`). Never build the path from the id.
- **GameZip** (all public):
  - `check(string $zipPath, string $originalName): array{entry, files, bytes}`; `title(string $zipPath, string $entry)`;
    `maxBytes()`.
  - `browserRules(): array` - JSON-ready for `game-zip-check.js`: `max_bytes, max_entries (500), unpack_factor (5),
    max_ratio (100), ratio_floor (65536), html_extensions, allowed_extensions, text_extensions, dangerous_extensions,
    allowed_hosts, rules[], url_patterns[]`. Each rule is `{id, pattern, flags ('' or 'i'), scope, reason}`; build it
    with `new RegExp(rule.pattern, rule.flags)` (all 46 compile in Node). `scope`: `any` = every text file whole;
    `markup` = .html/.htm/.svg whole; `script` = .js files plus the inside of each `<script>…</script>` of
    .html/.htm/.svg; `svg` = .svg only. Each `url_patterns` entry captures the address in group 1; it is allowed when it
    is relative (a file in the zip), `data:` where `data: true`, or http(s) on `allowed_hosts`. The popup text is
    `“<file>” in “<zip>” cannot be uploaded: it <reason>. Ask claude.ai to make the game again without it.`
  - Constants: `RULES`, `URL_PATTERNS`, `ALLOWED_HOSTS`, `ALLOWED_EXTENSIONS`, `HTML_EXTENSIONS`, `TEXT_EXTENSIONS`,
    `DANGEROUS_EXTENSIONS`, `MAX_ENTRIES`, `UNPACK_FACTOR`, `MAX_RATIO`, `RATIO_FLOOR`.
  - Static helpers: `isSafePath()`, `isJunk()`, `nameProblem()`, `dangerousPart()`, `textProblem(file, text)`,
    `titleOf(html)`, `pcre(pattern, flags)`.
  - **Junk is skipped:** `__MACOSX/`, `.DS_Store`, `Thumbs.db`, `desktop.ini`, `._x` are never counted as a second HTML
    file and never unpacked. A dangerous extension inside junk (`__MACOSX/._x.php`) still refuses the zip. The JS must
    do the same, and the app should skip junk when it unzips.
  - **The ratio rule (100:1) applies from 64 KB up** (`RATIO_FLOOR`): a small text file can squeeze more than 100:1 and
    cannot be a bomb. One file at most the zip limit unzipped; all files at most 5 × the limit.
  - Hidden names (any path part starting with `.`) and any dot-part in `DANGEROUS_EXTENSIONS` (`x.php.png`) refuse
    the zip.
- **GameFiles** (all public): `maxBytes()`, `maxLabel()`, `check(UploadedFile)`, `title(UploadedFile, entry)`,
  `store(UploadedFile)`, `storeCover(UploadedFile, field = 'cover')`, `zipPath(Game): ?string`,
  `filePath(Game, string $relative): ?string` (rawurldecodes, refuses unsafe/hidden/dangerous/unknown kinds, realpath
  must stay inside `files/`), `coverPath(Game): ?string`, `forgetStored(string $filePath)`,
  `forgetCoverIfUnused(?string)`, `static folderOf(Game)`, **`static mimeFor(string $relative): ?string`** (the one
  MIME allow list, `GameFiles::MIMES`; null = do not serve; add `X-Content-Type-Options: nosniff`). Unpacking counts
  every byte again (a lying header cannot fill the disk).
- **GameManager**: `upload(User, array $target, array $items, array $meta, ?UploadedFile $cover = null)` (`$meta` may
  also carry `is_active`); `updateGame(User, Game, array $data, ?UploadedFile $cover = null, bool $removeCover = false)`
  (`$data` = title + ticks, plus `subject_id`/`chapter_id`/`topic_id` to move it; a moved game goes last in its new
  place); `replaceFile(User, Game, UploadedFile)` (keeps the name, deletes the old folder); `setActive(User, Game,
  bool)`; `moveGame(User, Game, int $step)`; `removeGame(User, Game)`; public `checkTarget(User, array)`,
  `assertManagesGame(User, Game)` (403), `checkReaders(array)`. Its own target check with GamesScope rights (not
  `ElibraryManager::checkTarget`, which checks E-library rights). A failed save takes the stored files off again.
- **GamesScope**: also `canManageAny(User)` (either right - for the Manage Games page's mount/route).
- **GameCatalogue**: also `hasGeneral(User): bool` (for `/games/home`'s `has_general`). Books carry `game_count`
  (all playable games of the book); general books also `book_game_count` (straight on the book). `chapters()` returns
  only chapters that hold a playable game, each with `game_count` (on the chapter itself, no topic), `games_total`
  (chapter + topics) and only its topics that hold one, each with `game_count`. `countForChapter()` counts the
  chapter level only (no topic), the same "exact level" as `games()`. `playableGame()` is for players only (a manager
  without the tick gets 404 - use the Preview).
- **GameNotifier**: also public `players(array $except = [])`. Notification `App\Notifications\GameAdded`: kind
  `games.added`, route `/smart-class/games`, title "New game", body "<place>: <name> (game)" or "3 new games in
  <place>"; the same data/extra keys as `ElibraryPdfAdded` (no `format`).
- **GamePlays**: `record()` also answers 404 when the caller may not play the game, and `null` for a parent who sent
  no `student_id`. A student login's play is not saved (null), as staff. Static `number()`, `stars()`, `startedAt()`
  are the clamps (score/max 0..999999.99, two places; stars 0..5; `started_at` dropped when not a date or in the
  future).
- **Abilities defaults:** admin and principal start with `games.manage`, `games.general`, `games.report`; every other
  role is ticked on Settings → Permissions. New main migration `2026_11_21_600100_grant_games_abilities` gives the same
  to an admin/principal role the school already edited (in `smart-class-games-main-update.sql` too).
- **Menu:** Manage Games is two entries (`games.manage`, and `games.general` with `unless games.manage`), like Manage
  E-library. Both menu entries use `'ready' => Route::has(...)`, so they show greyed "Soon" until B/C add the routes.
- **Manage E-library guard:** `ElibraryManager::removeChapter()` / `removeTopic()` now refuse while games sit on the
  chapter or topic ("This topic still has 1 game. Remove it on Manage Games first.").
- **After §7a (separate modules, agent A round 2):**
  - Settings are `App\Support\SmartClass\GameSettings` (`maxGameMb()`, `maxGameBytes()`, `highestAllowedMb()`,
    `serverUploadLimitBytes()`, `save()`, `MIN_GAME_MB = 1`) over model `GameSetting` / table `game_settings` (one
    row, no school_id), page `App\Livewire\Settings\GameSettings` at `settings.games` (`games.settings`, admin and
    principal by default, also in the grant migration and the main live SQL). `ElibrarySettings` no longer knows
    about games; migration `2026_11_21_600000_add_max_game_mb_to_elibrary_settings` was replaced by
    `2026_11_21_600000_create_game_settings_table`.
  - `GamesScope` works out the audience itself (ParentScope), not through `ElibraryScope`.
  - `GameCatalogue::readableClass(int)` and `book(int)` read the shared list for the Games API (no
    `ElibraryCatalogue`). `GameFiles::COVER_MAX_BYTES / COVER_EDGE / COVER_MIMES` are Games' own.
  - The E-library API has no `game_count` any more (`ElibraryGameCounts` deleted).

### 9.2a Keeping the ERP and its database safe (owner, 2026-11-20): every agent
A game zip comes from outside, so it must never touch the server, the ERP's logins or the database:
- **Nothing in a zip ever runs on the server.**
  - Only the allowed extensions are stored (§7 Q2). `.php .phtml .phar .htaccess .user.ini .cgi .pl .py .sh .exe .jar
    .apk` are refused, along with any name with a second dangerous extension (`x.php.png`) and hidden files
    (`.anything`).
  - Files go to the private `local` disk (`storage/app/private/...`), never under `public/`.
  - Stored names are made by the ERP (`smartclass/games/<id>/...`). The zip's own names are only used inside that
    folder, after a safe join that refuses `..`, absolute paths, drive letters (`C:`), backslashes, NUL bytes and
    symlinks.
  - Files are only ever **streamed** by a controller with a fixed MIME type from an allow list (by extension), with
    `X-Content-Type-Options: nosniff`. Never include/require/eval, and never exec/shell.
- **Zip bombs:** at most 500 entries, the unpacked total at most 5 × the zip limit, any one file at most the zip
  limit, and the compression ratio of a file at most 100:1. The sizes are checked from the headers before
  unpacking, and counted again while unpacking.
- **Database:**
  - Eloquent/query builder with bindings only, and no raw SQL built from input.
  - Every id from a request is cast to int and looked up through the scopes.
  - Titles and names are length-limited and shown with `{{ }}` (escaped), never `{!! !!}`. Nothing from inside a zip is
    written to the DB except the HTML `<title>` (cut to 200 characters, tags stripped) and the entry path.
- **Logins and the session:**
  - The game runs on the web only in the Preview, which is served with no session and no auth middleware, and with
    the response header `Content-Security-Policy: sandbox allow-scripts; ...`. Even when the preview URL is opened
    directly in a tab, the page has an opaque origin and cannot read ERP cookies or call ERP pages.
  - The session cookie stays HttpOnly.
  - The preview token is an HMAC (app key) of game id + user id + expiry, 30 minutes, and is compared with
    `hash_equals`.
  - In the app, the WebView never gets the token: the zip is downloaded by Dart, not by the page.
- **Who may change things:** upload, edit and remove need `games.manage` / `games.general` (+ CSRF on the web, the
  role re-checked on every action, the licence `smart_games`). The read API needs `games.view` / `games.child`.
- **Score API** (`POST /games/{game}/plays`):
  - the game must be playable by the caller;
  - `student_id` must be the parent's own child (`ParentScope`);
  - numbers are validated and clamped;
  - `throttle` (30 a minute per login);
  - nothing else in the body is stored.
  A game can only report a score. It can never read or change anything in the ERP.
- **Review:** when B and C are done, one independent security review of every new games file is run before the
  package is made.
- **Fixed after the review (agent A, 2026-11-20):**
  - Preview: a second `load` of the frame at the same address (the game moved itself to another page) sets it to
    `about:blank` and says "This game tried to open another page, so the preview was stopped." The preview CSP also has
    `child-src 'none'; worker-src 'none'`, the same as the app's.
  - GameZip rules added for the bypasses: bare `location =`, `location[...]`, hidden letters (`\u00xx`, `\u{xx}`,
    `\xNN` for plain letters), `import(`, `Worker(` / `SharedWorker(`, `.constructor(`, `Reflect.apply/construct/get`,
    bare `Function(`, names built from pieces (`window["ev" + "al"]`, `["a" + "b"]`, `createElement("scr" + ...)`),
    `createElement` of script / iframe / object / embed / link / meta / base / form, `innerHTML` / `outerHTML` /
    `insertAdjacentHTML` with `<script`, `<iframe` or an `onerror=` / `onload=` handler (other `on...=` handlers in
    game markup, like `onclick`, stay allowed: a game's own buttons use them), `RTCPeer` / `RTCData` / `webkitRTC`,
    `rel="dns-prefetch|prefetch|prerender"`, and `.src = "https://..."` / `setAttribute("src", "//...")` to a host
    off the allow list. Every pattern check fails closed: a pattern that gives up on a huge file refuses the zip
    ("This game could not be checked. Make the file smaller.").
  - Names: every part of a path is checked for a dangerous extension (`shell.php/a.png`), and Windows device names
    (`con`, `prn`, `aux`, `nul`, `com1`-`com9`, `lpt1`-`lpt9`) are refused as any part's base name.
  - Game report Excel: a text cell starting with `= + - @`, a tab or a line break gets an apostrophe in front.
  - Preview token: 10 minutes; refused once the login is blocked or kept to the phone app (`User::canUseWeb()`, the
    same check as `EnsureLoginAllowed`).
  - Scores: at most 100 plays of one game kept per student per day; more are not saved (the API answers 204).
- **Accepted residual risks (owner to know):**
  - The web Preview serves the game's own files from the ERP's own address (origin). The `sandbox allow-scripts`
    CSP header and the sandboxed frame give it an opaque origin, so it cannot read ERP cookies or call ERP pages, but
    a browser bug in sandboxing would matter more than it would on a separate host. Future: serve previews from a
    separate host name.
  - In the app, the game page loads from a local file, so its CSP must allow `script-src file:` (its own scripts).
    Anything the server check missed would run there, but with no token, cookie or ERP session, no network
    (`connect-src 'none'`) and no frames or workers.
  - The rules are pattern checks, not a full JavaScript parser: a determined attacker with upload rights could still
    find a way to hide code. Upload is limited to staff with `games.manage` / `games.general`.

### 9.3 Web (agent B)
- Livewire `App\Livewire\SmartClass\Games\Manage` at `/smart-class/games/manage` (`smartclass.games.manage`). It
  looks and works like Manage E-library:
  - tabs Class books / General books, then class → book → chapters/topics, with the games under each;
  - Upload game drawer (`<x-drawer>`): zip files (≤10), each with an editable name, a cover, the ticks;
  - Edit, Replace file, Active switch, Move up/down, Remove (red, confirm modal), **Preview**;
  - the claude.ai prompt box with Copy (resource `resources/games/game-prompt.md`, topic filled in).
- JS `resources/js/game-zip-check.js` (Alpine `gameZipCheck`, fflate 0.8.2 already used): the same rules as
  `GameZip::check` before the upload, and the reason in the centred modal.
- `/smart-class/games` (`smartclass.games`): ComingSoon until a game exists. Once games exist it is a plain page that
  says games play in the app, with a link to Manage for managers. No playing on the web.
- **Preview:** route `GET /smart-class/games/preview/{token}/{path?}` (`smartclass.games.preview`), with no session
  and no auth middleware.
  - `token` = `GamePreviewToken::make(Game, User)`: HMAC with the app key, game id, expiry 30 min. A wrong or old token
    is 404.
  - It serves files from `files/` with these headers:
    - `Content-Security-Policy: default-src 'self' 'unsafe-inline' data: blob:; script-src 'self' 'unsafe-inline'
      'unsafe-eval' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://unpkg.com; style-src 'self'
      'unsafe-inline' https://fonts.googleapis.com; font-src 'self' data: https://fonts.gstatic.com; connect-src
      'none'; form-action 'none'; frame-ancestors 'self'`;
    - `X-Content-Type-Options: nosniff`.
  - It is shown in `<iframe sandbox="allow-scripts">` inside a drawer. The HTML gets a small injected `SchoolGame`
    stub (school name and logo, `finish()` that only shows "Score: ..." in the drawer via postMessage).
- Help: `docs/help/smart-class.md`, a section "Games: upload a game zip".

#### Built additions / changes (agent B, 2026-11-20)
- **Routes:** `smartclass.games` → `App\Livewire\SmartClass\Games\GamesPage` (Coming soon view while
  SmartClassModules says so, then the app-only page with a list of up to 200 playable games and a Manage link);
  `smartclass.games.manage` → `App\Livewire\SmartClass\Games\Manage` (`EnsureAnyAbility:games.manage,games.general`);
  `smartclass.games.manage.cover` (`GameManageController::cover`, for managers, WebP); `smartclass.games.preview`
  (`GamePreviewController`, `withoutMiddleware('web')`).
- **Preview and the licence:** taking the web group off also takes the licence package's `EnforceLicense` off (it is in
  that group), so an inactive licence is refused by the package's own RouteMatched guard, and a switched-off
  `smart_games` by `GamePreviewToken::resolve()`, which re-checks `GamesScope::canManageGame` (the token's user must
  still manage the game; a removed game is 404).
- **Preview headers:** besides 9.3, the CSP also has `img-src`, `media-src`, `frame-src 'none'`, `object-src 'none'`,
  `base-uri 'none'`, and the site's own address next to every `'self'` (a sandboxed page has an opaque origin). The
  answers also carry `Access-Control-Allow-Origin: *` and `Cross-Origin-Resource-Policy: cross-origin`: from the opaque
  origin the game's own fonts and module scripts are cross-origin requests. They are the game's files only, behind the
  token, with no cookie.
- **Bare preview address** (`/preview/{token}`) redirects to `/preview/{token}/<entry_path>`, so the page's relative
  file names resolve. The stub posts `{type:'school-game', game, event:'start'|'finish', score, max, stars}` to the
  ERP's own origin; the Manage page accepts it only from its iframe (`event.source`).
- **Manage layout:** Class → Book are two dropdowns; one chapter open at a time (`?chapter=`), under it Whole chapter
  and each topic; a general book also has "On the book itself". Every place has its own **Upload game**.
- **Browser check:** `resources/js/game-zip-check.js` (`gameZipCheck`) mirrors `GameZip::check` rule for rule
  (checked in Node on 11 sample zips, same answer as the server). The one thing only the server sees is a symbolic
  link inside the zip (fflate does not read file attributes).

### 9.4 API and Game report (agent C)
Routes under `/api/v1/games`:
- middleware `EnsureLicensedModule:games.view`, `ability:games.view,games.child`;
- unknown or not-playable → 404.

| Method | Path | Reply |
|---|---|---|
| GET | `/games/home` | `{classes: [{id,name}], has_general: bool}` (only with playable games) |
| GET | `/games/books?class_id=` or `?general=1` | `[{id, name, icon_url, game_count}]` |
| GET | `/games/books/{subject}/chapters` | `[{id, name, game_count, topics: [{id, name, game_count}]}]` |
| GET | `/games?subject_id=&chapter_id=&topic_id=` | `[{id, title, cover_url, book, chapter, topic, updated_at}]` (the exact level asked) |
| GET | `/games/{game}` | `{id, title, cover_url, zip_url, sha256, file_size, entry_path, school: {name, logo_url}, labels: {...}}` |
| GET | `/games/{game}/zip` | the zip (`Cache-Control: private`) |
| GET | `/games/{game}/cover` | the cover picture |
| POST | `/games/{game}/plays` | body `{student_id?, score?, max?, stars?, started_at?}` → `201 {id}`; staff → `204` (not saved) |

- **What the app already expects (agent D, built 2026-11-20). The server must match:**
  1. Every list is wrapped: `{"data": [...]}`. A single object may be wrapped or bare.
  2. Chapter `game_count` = games on the whole chapter (no topic), the same set `GET /games?chapter_id=` with no
     topic returns. Topic `game_count` = that topic's games. Book `game_count` = the total of everything under the
     book; the app works out the book-level count as total minus the chapter and topic counts. The E-library
     resources use the same meaning.
  3. `sha256` = the hex SHA-256 of the exact bytes `/games/{id}/zip` sends.
  4. `school.logo_url` is on this server under `/api/v1` (for example the existing `/api/v1/sign-in/logo`), fetched
     with the bearer token.
  5. `POST /games/{id}/plays`:
     - body `{student_id, score, max, stars, started_at}`, with anything the game did not send left out;
     - `started_at` is local IST with no zone (`2026-11-20T10:05:09`);
     - `201` with a body = saved, `204` = not kept;
     - only parents post.
  6. `entry_path` is relative to the zip root.
  7. List items: `book`, `chapter` and `topic` are `{id, name}` (or null).
  8. `labels` on `/games/{id}` is optional: the app uses its own words.
- E-library chapter and topic resources gain `game_count` (playable games), so the app's topic page can show
  "Games for this topic".
- `docs/api.md` gets a Games section (copy it to `../school_mobile_app/docs/api.md`).
- **Game report:** Livewire `App\Livewire\Reports\GameReport` at `/reports/games` (`reports.games`,
  `can:games.report`).
  - Filters in one compact row: Class, Section (two dropdowns via ClassSectionOptions; changing the class empties
    the section), Game (any), From, To.
  - Rows: the students of that class/section (`<x-rte-badge>` beside the name), Plays, Best score, Last score, Stars
    (best), Last played. "Not played" when there are none.
  - A row opens a drawer with that student's full history, newest first: date and time (IST), game, score/max,
    stars. A removed game shows "(removed)".
  - Excel export as on the other reports.

### 9.5 Mobile app (agent D, repo `../school_mobile_app`)
- Packages `webview_flutter` and `archive`.
- `lib/features/games/`:
  - data: repository and models for §9.4;
  - screens: Games home (class / General picker, the same as the E-library), books → chapters/topics → games grid,
    and a game player.
- **Player:**
  - downloads the zip (cached by `sha256` in the app's support folder) and unzips it, refusing `..` paths;
  - adds a `<script>` at the top of `<head>` in the entry HTML that sets `window.SchoolGame = {school:{name, logo},
    student:{name}, start(){...}, finish(r){...}}`; `logo` is a data URI, and the calls go to the JavaScript channel
    `SchoolGameChannel`;
  - loads the file in the WebView with JavaScript on, and a navigation delegate that blocks any page except the
    local files;
  - full screen, a ✕ Close button, any orientation;
  - `finish` → `POST /games/{id}/plays` with the chosen child's `student_id` (parent), shown as a small "Score saved"
    toast; staff are not sent.
- The Smart class tile: Games opens the Games screen when its status is `ready`.
- The E-library topic or chapter page: when `game_count > 0`, a "Games for this topic" button opens that topic's games.
- Tests, a preview image, TASKS.md. The version goes up for the new APK.
