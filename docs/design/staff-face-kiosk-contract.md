# Staff face attendance kiosk - build contract

Shared names for every part of the build. Plan: `staff-face-kiosk-plan.md` (read it first; owner's answers in
section 10). Written 2026-12-15. A part that must change a name here changes this file in the same step and says
so in its report.

Parts: **S** = server (schema, models, abilities, menu, routes, services, controllers, daily tasks, live SQL,
API doc). **W** = office web pages (QR page, settings page, register badge, Face attendance log report).
**K** = the kiosk page on the phone (Blade + JS, face model, QR reader, counts / details, Register faces).

File ownership (never edit another part's files; ask in your report instead):
- S: `database/migrations/2026_12_15_2*`, `app/Models/StaffFace*.php`, `app/Models/StaffAttendance.php`,
  `app/Models/StaffLocationSetting.php`, `app/Services/StaffFace/*`, `app/Services/StaffLocation/*`,
  `app/Services/StaffLocationSettingService.php`, `app/Http/Requests/Attendance/StaffLocationSettingsRequest.php`,
  `app/Http/Controllers/FaceKioskController.php`, `app/Http/Controllers/FacePhotoController.php`,
  `app/Support/Access/*`, `app/Support/Navigation/Menu.php`, `app/Support/Schedule/DailyTasks.php`,
  `routes/web.php`, `docs/api.md`, `docs/design/staff-face-attendance-update.sql`,
  `tests/Feature/StaffFaceKioskTest.php`, existing location tests if a rule change needs it.
- W: `app/Livewire/Attendance/FaceAttendanceQr.php`, `resources/views/livewire/attendance/face-attendance-qr.blade.php`,
  `app/Livewire/Reports/StaffFaceReports.php`, `app/Services/StaffFaceReportService.php`,
  `resources/views/livewire/reports/staff-face-reports.blade.php`, `resources/views/pdf/staff-face-report.blade.php`,
  `app/Livewire/Settings/LocationAttendanceSettings.php`, `resources/views/livewire/settings/location-attendance-settings.blade.php`,
  `resources/views/livewire/attendance/partials/location-badges.blade.php`, `resources/js/face-qr.js` (office QR
  drawing), `tests/Feature/StaffFaceWebTest.php`.
- K: `resources/views/face-kiosk/*`, `resources/js/face-kiosk/*`, `public/face/*` (Human library + models, QR
  reader), `vite.config.js` (add entries), `package.json` / `package-lock.json` (W also needs one npm package:
  K adds **both** `@vladmandic/human` and `qrcode-generator`), `tests/Feature/FaceKioskPageTest.php`.

## 1. Abilities (S: `Abilities.php`, labels, grant migration; no role gets any by default)

| Ability | Label | Page |
|---|---|---|
| `attendance.staff.face` | Face attendance: staff | start a kiosk with the day's QR, take attendance (kiosk) |
| `attendance.face.enrol` | Register staff faces | the Register faces button on the kiosk; an action under `attendance.staff.face` (`ACTION_PAGE`) |
| `attendance.face.qr` | Face attendance QR | office page with the day's QR, today's phones, Stop |
| `reports.attendance.face-log` | Face attendance log | the report + photos |

Also fix the stale label of `attendance.location-settings` (it still says "the working window"): it now says
"choose By location / By face / Both, the location boxes, the face boxes and the school timings".

Menu (S, `Menu.php`):
- Staff group: **Face attendance** → route `face-kiosk` (ability `attendance.staff.face`), **Face attendance QR** →
  route `attendance.face-qr` (ability `attendance.face.qr`).
- Reports: **Staff face attendance log** → route `reports.attendance.face` (ability `reports.attendance.face-log`).
- Settings label "Attendance by location" → **Staff attendance settings** (same route).

## 2. Schema (S, migrations `2026_12_15_200000_*` .., resumable with hasTable / hasColumn)

1. `staff_location_settings` + `method` string(10) default `location` (`location` / `face` / `both`),
   `face_match_threshold` decimal(4,3) default 0.600, `face_match_margin` decimal(4,3) default 0.050,
   `face_live_check` bool 1, `face_repeat_minutes` uint 5, `face_out_gap_minutes` uint 30,
   `keep_face_photos_days` uint 90.
   `StaffLocationSetting`: constants `METHOD_LOCATION|FACE|BOTH`, `METHODS`; helpers
   `usesLocation(): bool` (is_enabled && method in location/both), `usesFace(): bool` (is_enabled && method in
   face/both), `locationMarksDays(): bool` (is_enabled && method === location).
   `is_enabled` stays the one school switch for automatic staff attendance.
2. `staff_face_qr_codes`, model `StaffFaceQrCode` (`BelongsToSchool`): `school_id`, `code_hash` string(64) unique,
   `valid_on` date, `expires_at` datetime, `created_by` FK users NULL, timestamps.
3. `staff_face_devices`, model `StaffFaceDevice` (`BelongsToSchool`): `school_id`, `user_id` FK users,
   `valid_on` date, `session_id` string(100), `linked_at` datetime, `last_scan_at` datetime NULL,
   `ip_address` string(45) NULL, `user_agent` string(255) NULL, `latitude`/`longitude` decimal(10,7) NULL,
   `distance_m` uint NULL, `stopped_at` datetime NULL, `stopped_by` FK users NULL, timestamps.
   Index (`school_id`,`valid_on`). `isActive(): bool` (valid_on today, not stopped).
4. `staff_face_link_attempts`, model `StaffFaceLinkAttempt` (`BelongsToSchool`): `school_id`, `user_id` FK NULL,
   `reason` string(200), `ip_address` string(45) NULL, `user_agent` string(255) NULL, `created_at` datetime.
5. `staff_face_templates`, model `StaffFaceTemplate` (`BelongsToSchool`): `school_id`, `staff_id` FK cascade,
   `embedding` blob (packed float32 little-endian, `pack('g*')`), `dims` smallint, `model_version` string(40),
   `photo_path` string(255) NULL, `enrolled_by` FK users NULL, `enrolled_at` datetime, timestamps.
   Accessor `vector(): array<float>`.
6. `staff_face_scans`, model `StaffFaceScan` (`BelongsToSchool`): `school_id`, `academic_session_id` NULL,
   `device_id` FK staff_face_devices NULL nullOnDelete, `user_id` FK users (taker), `staff_id` FK NULL,
   `staff_attendance_id` FK NULL nullOnDelete, `kind` string(3) NULL (`in`/`out`), `result` string(10)
   (`accepted`/`ignored`/`refused`), `reason` string(200) NULL, `score` decimal(5,4) NULL,
   `second_score` decimal(5,4) NULL, `live_check` bool, `photo_path` string(255) NULL,
   `latitude`/`longitude` decimal(10,7) NULL, `accuracy_m` decimal(7,1) NULL, `distance_m` uint NULL,
   `ip_address` string(45) NULL, `user_agent` string(255) NULL, `nonce` string(64) UNIQUE,
   `scanned_at` datetime, timestamps. Indexes (`school_id`,`scanned_at`), (`staff_id`,`scanned_at`).
7. `StaffAttendance::SOURCE_FACE = 'face'` added to `SOURCES`; `faceScans()` hasMany.
8. Photos on the private `local` disk: `face/scans/<Y-m-d>/<uuid>.jpg`, `face/templates/<staff_id>/<uuid>.jpg`.
9. Live: `docs/design/staff-face-attendance-update.sql` (same DDL, idempotent, + migrations rows).

## 3. Rules (S) - `App\Services\StaffFace\*`

- `FaceQrService::issue(int $userId): array{code: string, url: string, expires_at: Carbon}` - a new random code
  (40+ chars) valid 75 s (the page renews it every 60 s), only today. `find(string $code): ?StaffFaceQrCode`
  (unexpired, today, this school).
- `FaceKioskService`:
  - `link(User $u, string $code, ?float $lat, ?float $lng, ?float $acc, string $sessionId, ?string $ip, ?string $ua): StaffFaceDevice`
    - throws `App\Exceptions\DomainRefusal` with the plan's messages (no permission → also writes a
    `StaffFaceLinkAttempt`; expired QR; face attendance off; school point not set; too far; weak reading).
  - `device(User $u, string $sessionId): ?StaffFaceDevice` - today's active device of this login + session.
  - `stop(StaffFaceDevice $d, int $byUserId): void`; `exit` = stop by the same user.
  - `scan(User $u, StaffFaceDevice $d, array $data, ?string $ip, ?string $ua): array` (shape in 4.3). Checks on
    every scan: permission still there, device active, face on (`usesFace()`), location, live check (when
    `face_live_check`), nonce once (repeat nonce → the saved answer), closed day / leave (same rules as
    location), match, repeat window, in / out.
  - `today(): array` (shape in 4.4); `staffList(): array` (on-roll staff in staff order with `face_registered`).
  - `enrol(User $u, StaffFaceDevice $d, int $staffId, array $embeddings, ?string $photo, array $loc): array` -
    3..5 embeddings, duplicate-face check against other staff (threshold), replaces the staff's templates.
  - `removeFace(int $staffId): void`.
- `FaceMatcher::best(array $embedding): ?array{staff_id: int, score: float, second_score: ?float}` - Human's
  own face similarity (match.similarity: distance of the raw prints, multiplier 25, scale 0.2..0.8, 0..1),
  on-roll staff only, best per staff; accepted when score >= threshold and score - second_score >= margin.
  Not the cosine (2026-12-15): faceres prints of different people have a high cosine, so any face matched.
- Day rules: first accepted face scan of the day = in; later scan >= `face_out_gap_minutes` after the in = out
  (last wins); within `face_repeat_minutes` of the last accepted scan, or before the out gap → ignored
  "Already marked at HH:MM". Day rebuilt from accepted face scans: check_in, check_out, `StaffDayStatus`,
  source `face`, `marked_by` = taker of the latest scan. Manual / import / biometric day → only logged.
  A location-made day is taken over by the face (rebuilt as face).
- Location events (`StaffLocationEventService`): method `face` → refused "Attendance by location is switched
  off for the school."; method `both` → accepted and logged, **never builds or changes a day** (reason "Face
  attendance decides the day; this is only logged."). App config `enabled` = `usesLocation()` && point.
- Auto check-out covers `face` days too. Daily task: delete face scan photos older than
  `keep_face_photos_days` (DailyTasks, no cron).
- Staff marked as left: their templates deleted (hook where staff status changes, or in `FaceMatcher` ignore
  + daily task delete - S decides, says which). **Decided (S): `FaceMatcher` matches only ACTIVE / ON_LEAVE,
  non-deleted staff at once, and the daily task `attendance:face-prune` (03:20) deletes the templates (and
  photos) of anybody else, with the old scan photos and QR codes.** Auto check-out for face days runs inside
  `StaffLocationEventService::autoCheckOut()` (the existing `attendance:location-auto-checkout` task).

## 4. Routes (S, `routes/web.php`; web middleware, session auth, CSRF; same licence module as staff attendance)

| Method | URL | Name | Who | Returns |
|---|---|---|---|---|
| GET | `/face-kiosk` | `face-kiosk` | auth | view `face-kiosk.index` |
| GET | `/face-kiosk/start/{code}` | `face-kiosk.start` | auth (login redirect back) | view `face-kiosk.index` with `pendingCode`, or view `face-kiosk.refused` |
| POST | `/face-kiosk/link` | `face-kiosk.link` | auth + `attendance.staff.face` | JSON 4.2 |
| POST | `/face-kiosk/scan` | `face-kiosk.scan` | auth + ability + device | JSON 4.3 |
| GET | `/face-kiosk/today` | `face-kiosk.today` | auth + ability + device | JSON 4.4 |
| GET | `/face-kiosk/staff` | `face-kiosk.staff` | + `attendance.face.enrol` | JSON `{data: [{id, name, designation, department, photo_url, face_registered, registered_on, face_photo_url}]}` (`registered_on` "dd/mm/yyyy" or null; `face_photo_url` = the registered face's photo or null) |
| POST | `/face-kiosk/enrol` | `face-kiosk.enrol` | + `attendance.face.enrol` | body `{staff_id, embeddings: number[3..5][1024], photo: "data:image/jpeg;base64,...", live_check, latitude, longitude, accuracy_m, consent: true}` → JSON `{ok, message}` / 422 `{ok:false, reason}` |
| DELETE | `/face-kiosk/enrol/{staff}` | `face-kiosk.enrol.remove` | + `attendance.face.enrol` | JSON `{ok, message}` |
| POST | `/face-kiosk/exit` | `face-kiosk.exit` | auth | JSON `{ok}` |
| GET | `/face-kiosk/photo/{staff}` | `face-kiosk.photo` | + ability + device | a staff photograph (the `photo_url` of every kiosk answer; added by S) |
| GET | `/attendance/face-qr` | `attendance.face-qr` | `can:attendance.face.qr` | Livewire `Attendance\FaceAttendanceQr` (W) |
| GET | `/reports/attendance/face` | `reports.attendance.face` | `can:reports.attendance.face-log` | Livewire `Reports\StaffFaceReports` (W) |
| GET | `/attendance/face-photo/{scan}` | `attendance.face-photo` | `can:reports.attendance.face-log` | the scan photo (private) |
| GET | `/attendance/face-template-photo/{template}` | `attendance.face-template-photo` | `attendance.face.enrol` or face-log | photo |

Every JSON refusal: HTTP 422 `{ok: false, reason: "<sentence to show>"}`; no permission 403 with the same
shape and reason "You do not have permission to take staff attendance."; no device today 409
`{ok:false, reason: "Scan today's QR to start.", relink: true}`.

### 4.1 `face-kiosk.index` view data (S passes, K renders)

`$school` = `['name' => string, 'logo_url' => ?string]`, `$taker` (User), `$device` (?StaffFaceDevice, null = not linked today),
`$pendingCode` (?string), `$canEnrol` (bool), `$kiosk` = `['live_check' => bool, 'model_version' => string,
'repeat_minutes' => int, 'urls' => [link, scan, today, staff, enrol, enrol_remove, exit, login]]`
(`enrol_remove` ends in `/0`: put the staff id in place of the 0), `$closedReason` (?string,
today closed). `face-kiosk.refused` gets `$reason` (string); it answers 403 (no permission) or 422 (expired QR).

### 4.2 POST link `{code, latitude, longitude, accuracy_m}` →
`{ok: true, device: {id, linked_at: "HH:MM", taker: "Name"}}`.

### 4.3 POST scan `{embedding: number[] (1024), photo: "data:image/jpeg;base64,...", live_check: bool, latitude, longitude, accuracy_m, nonce, model_version?}` →

(`nonce` 8-64 characters; `model_version` optional - when sent and not `FaceMatcher::MODEL_VERSION` the scan is
refused "This kiosk page is out of date. Reload the page."; the photo is kept only when it is a JPEG under 200 KB.)

```json
{ "ok": true, "result": "accepted", "reason": null, "kind": "in", "time": "07:52",
  "staff": { "id": 7, "name": "Anita Sharma", "designation": "PGT Maths", "photo_url": "..." },
  "status_label": "Present", "badges": { "early_in": true, "early_out": false, "late_out": false },
  "message": "Check-in 07:52 · Early in" }
```

`result` `ignored` (already marked, closed day, leave, manual day) and `refused` (no match, live check failed,
too far, weak reading, model version wrong) come with `reason` and, when known, `staff`. `ok` is true for every
answered scan (the card colour comes from `result`).

### 4.4 GET today →

```json
{ "counts": { "in": 34, "out": 3, "not_in": 12 },
  "lists": { "in": [ { "staff_id": 7, "name": "...", "designation": "...", "photo_url": "...",
                       "time": "07:52", "badges": { "early_in": true, "early_out": false, "late_out": false } } ],
             "out": [ ... ], "not_in": [ { "staff_id": 9, "name": "...", "designation": "...", "photo_url": "...", "time": null, "badges": null } ] } }
```

`in` = has a check-in today and no check-out; `out` = has a check-out; `not_in` = on-roll staff not on leave
with no check-in (closed day → all lists empty).

## 5. Face model (K) - Human `@vladmandic/human`

- Served from `public/face/` (library ESM + `models/`), loaded by the kiosk JS; no CDN.
- Embedding = `result.face[0].embedding` (faceres, 1024 floats). `model_version` = `"human-faceres-<version>"`,
  passed in `$kiosk['model_version']` by S (constant `FaceMatcher::MODEL_VERSION`, value agreed:
  `human-faceres-1`); a template with another version is ignored and the scan says "Faces must be registered
  again".
- Live check: a blink (owner, 2026-12-15: no head turns at attendance; left / right only for Register faces) + Human `real` (antispoof) and `live` scores
  >= 0.5 → `live_check: true`.
- Photo: the face crop as JPEG, longest side 320 px, quality 0.7.

## 6. Settings form (S rules, W screen)

`StaffLocationSettingsRequest` + `StaffLocationSettingService::FIELDS` gain `method` (in METHODS),
`face_match_threshold` (0.30-0.95), `face_match_margin` (0.00-0.30), `face_live_check` (bool),
`face_repeat_minutes` (1-60), `face_out_gap_minutes` (5-480), `keep_face_photos_days` (7-730). Labels:
"How staff attendance is taken", "Match strictness", "Gap to the next person", "Live person check", "Ignore a
repeat scan within (minutes)", "Check-out only after (minutes)", "Keep scan photos (days)".
