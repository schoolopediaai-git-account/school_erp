# Staff face attendance on a kiosk phone (browser, no app) - plan

Status: **PLAN, not built** (written 2026-12-15, owner's answers added the same day). Replaces the app-based
plan in `staff-face-attendance-plan.md` (kept for its loophole list, section 6, which mostly still applies).
Build starts only when the owner says so.

## 1. The idea in short

1. **No app.** Staff face attendance runs in the **ERP's own web page**, opened in the browser of a phone. The
   phone's camera is used through the browser.
2. **The taker's phone becomes the kiosk for the day.** A staff member given the permission **Face attendance:
   staff** logs in to the ERP on their phone's browser **with their own login id** and scans the **day's QR
   code**. From then until midnight that phone is the attendance kiosk, under that user's id. **Every day** the
   QR is scanned again.
3. **Nobody else can do it.** A login without the permission that scans the QR gets "You do not have permission
   to take staff attendance." A phone not logged in is sent to the login page first, and then the same check
   runs.
4. **Every staff member stands in front of the kiosk.** The page finds the face, checks it is a live person,
   works out who it is and saves a check-in or check-out in the same `staff_attendances` row as today.
5. **Which user id saves it is checked on the server.** The user id comes only from the login on that phone,
   never from the page. The staff member comes **only from the face match on the server**, never from the phone.
6. **Faces are registered on the kiosk only**, by a taker who also has the permission to register faces.
7. **No cloud AI, nothing paid.** The face model runs inside the phone's browser, served from the ERP itself.
   Matching runs on our server in plain PHP.
8. **Location attendance stays.** On the settings page the school picks: **By location** (the staff app,
   built 2026-12-12), **By face** (this kiosk), or **Both**. With **Both, the face scan is final** (decided
   2026-12-15): a staff member who forgets the phone still has to scan the face, so the face decides the day
   (6.3 point 3).

## 2. What already exists (reuse, do not rebuild)

1. `staff_attendances` with `source`, `check_in`, `check_out`, `check_out_auto`, `marked_by`, unique per staff per
   day; `staff_attendance_changes` for manual edits.
2. School timings and day rules in `staff_location_settings` and `StaffDayStatus`: Present / Late / Half day from
   the first in, Half day if check-out before, grace, Mark Late.
3. Time badges `StaffLocationSetting::timeBadges()`: Early in, Early out, Late out (2026-12-15).
4. Auto check-out at school end (daily task, no cron), closed days and leave via
   `AttendanceService::markingRefusal()` and `LeaveService::onLeaveOn()`.
5. School point (latitude / longitude) on School details, distance by `SchoolGeo::distanceM()`.
6. Manual register always wins over anything automatic.
7. ERP web login and permissions (ticks per role and per person).

## 3. The day's QR and starting the kiosk (decided 2026-12-15)

### 3.1 Where the day's QR comes from

1. **Staff → Face attendance QR** (new page, permission `attendance.face.qr`), opened on the office computer.
   It shows **today's QR**, made fresh every day and changed every 60 seconds while the page is open, so a photo
   of it is useless a minute later.
2. The QR holds a link: `https://<school>/face-kiosk/start/<code>`. The code is random, saved only as a hash,
   works only for today and only for this school.
3. The QR is the proof that the phone is **at school, in front of the office screen**. The login on the phone
   is the proof of **who** is taking attendance.

### 3.2 Starting the kiosk on the taker's phone

1. The taker opens the ERP on their phone's browser and logs in with **their own login id** (the ERP login they
   already have).
2. They open **Face attendance** (or scan the QR with the phone camera, which opens the same link in the
   browser).
3. The server checks, in this order:
   1. Logged in? No: the login page, then back to this link.
   2. The login has **Face attendance: staff** (`attendance.staff.face`)? No: "You do not have permission to
      take staff attendance." Nothing is linked. The attempt is logged with the user and the phone.
   3. The QR code is today's, not expired, this school? No: "This QR has expired. Scan the QR on the office
      screen again."
   4. The phone's location is within the allowed distance of the school point (6.4)? No: "You are <N> m away
      from school."
4. All good: the phone is linked **for today** to that user (`staff_face_devices` row: user, date, browser,
   phone model, IP), and the kiosk page opens.
5. **At midnight the link ends.** The next day the kiosk page says "Scan today's QR to start" and the steps
   above run again.
6. **Same user, second phone:** allowed (for example two gates). Each phone is its own row, both under that
   user.
7. **Logging out** on the phone ends the kiosk at once.

### 3.3 Which user id, and why it is safe

1. Every scan runs under the phone's ERP login. The server refuses a scan when the login is gone, the
   permission was taken away (checked on every scan, not only at the QR), or the phone has no link for today.
2. What is saved for each accepted scan:
   - `staff_attendances.marked_by` = the taker's user id (from the login),
   - the scan log row: taker's user id, `device_id`, IP, browser, server time.
3. The page never sends a staff id or a user id. A changed page or a direct call cannot mark someone chosen
   by the caller: the staff member is found only from the face on the server.
4. **Staff → Face attendance QR** also lists today's linked phones (user, phone, linked time, last scan) with a
   **Stop** button for each, for a phone that is lost or left unattended.

## 4. The kiosk page (on the taker's phone)

1. Full screen, camera on, school name, the taker's name and the time at the top. No ERP menu on this screen;
   **Exit kiosk** goes back to the ERP.
2. For each person:
   1. The model finds **one face**, big enough and facing the camera. Two faces: "One person at a time".
   2. **Live person check**: a random challenge, **blink** or **turn your head left / right**, read from the face
      points. Plus the model's own "real face" score.
   3. The model turns the face into a number list (face print). The page sends the face print, a small photo
      (about 30 KB), the phone's location and a one-time id to the server.
   4. The server matches the face and answers with **name, photo, designation** and
      "Check-in 07:52 · Early in" or "Check-out 16:10 · Late out".
   5. A green card shows for 2 seconds, then the next scan starts.
   6. No match: a red card "Not recognised. Try again, or ask the office to mark the register."
3. **No internet: no scan.** The page says "No internet. Attendance cannot be taken." Nothing is kept on the
   phone to send later.
4. **Today's counts with names** (decided 2026-12-15): at the bottom "In 34 · Out 3 · Not yet in 12". Tapping a
   count opens a **details page** on the kiosk with the names for that count: photo, name, designation and the
   time (and the badge: Early in, Late out...). Back returns to the camera.

## 5. Registering faces (on the kiosk only, decided 2026-12-15)

1. On a started kiosk, a **Register faces** button shows only when the taker also has
   `attendance.face.enrol`.
2. Pick the staff member (department → designation → name order). Take 3 to 5 photos: front, a little left, a
   little right. The same live person check and location check run.
3. The server first checks the new face does not already match **another** staff member. If it does, it blocks
   the save and names who it matched.
4. "Face registered on <date> by <name>". **Redo** replaces the old face. **Remove** deletes it.
5. A one-line consent tick before saving.
6. Staff list (web) gets a read-only "Face registered" column; a staff member marked as left loses their face
   prints.

## 6. Server side

### 6.1 New tables

1. `staff_face_qr_codes`: `school_id`, `code_hash`, `valid_on` (date), `expires_at`, `created_by`.
2. `staff_face_devices` (one row per phone per day): `school_id`, `user_id`, `valid_on`, `session_id` (the login
   session), `linked_at`, `last_scan_at`, `ip_address`, `user_agent`, `stopped_at`, `stopped_by`.
3. `staff_face_link_attempts` (refused QR scans): `school_id`, `user_id`, `reason`, `ip_address`, `user_agent`,
   time.
4. `staff_face_templates`: `school_id`, `staff_id`, `embedding` (binary), `model_version`, `photo_path` (private
   storage), `enrolled_by`, `enrolled_at`.
5. `staff_face_scans` (every attempt, accepted or not): `school_id`, `academic_session_id`, `device_id`,
   `user_id` (taker), `staff_id` (null when not recognised), `kind` (in / out), `score`, `second_score`,
   `live_check`, `photo_path`, `latitude`, `longitude`, `accuracy_m`, `distance_m`, `ip_address`, `user_agent`,
   `nonce`, `result` (accepted / ignored / refused), `reason`, `staff_attendance_id`, times.
6. `staff_attendances.source` gets the value `face`.
7. `staff_location_settings` gets `method` (`location` / `face` / `both`), `face_match_threshold`,
   `face_match_margin`, `face_live_check` (on), `face_repeat_minutes` (default 5), `face_out_gap_minutes`
   (default 30), `keep_face_photos_days` (default 90).

### 6.2 Matching

1. The server compares the face print with every face print of on-roll staff (Human's own similarity on the
   raw prints; the cosine let any face match, 2026-12-15). 200 staff × 3 prints = 600 comparisons, well under
   a second in PHP.
2. Accepted only when the best score is at or above the threshold **and** beats the next-closest **different**
   staff member by the margin (look-alikes, siblings).

### 6.3 In and out

1. The **same day rules** as location: first in decides Present / Late / Half day; the last out is the check-out;
   Early in / Early out / Late out badges; auto check-out at school end; closed days and full-day leave refused
   with the reason on the card.
2. First scan of the day = **in**. A later scan at least `face_out_gap_minutes` after the in = **out** (the last
   one wins). A scan within `face_repeat_minutes` of the last one is "Already marked at 07:52" and changes
   nothing.
3. **Method = Both: the face is final** (decided 2026-12-15).
   - As soon as a day has an accepted face scan, the day is built **from face scans only**: check-in = first face
     in, check-out = last face out, status and badges from those times. Source = `face`.
   - Location events of that day are **only logged** (shown in the In / out list), they never change the day.
   - A location day made earlier the same morning (phone came in before the face scan) is **rebuilt from the face
     scans** the moment the first face scan is accepted.
   - **A day with no face scan stays unmarked** (decided 2026-12-15): location alone never marks the day in
     Both mode. Absent unless the office marks it. So Both means "face required, location kept as a record".
   - Why: a staff member who forgets the phone must still be marked, and the face proves the person was there;
     the phone only proves the phone was there.
4. A day marked by hand is never changed. The scan is only logged.
5. Server time is the time saved.
6. Two kiosks scanning the same person at once: a row lock per staff member per day, the same as location
   events, so there is never a double row.

### 6.4 Location check (decided 2026-12-15: on every scan)

1. The QR start, every scan and every face registration carry the phone's location from the browser. The
   server refuses when the phone is farther than the allowed distance from the school point (the same setting
   as location attendance), or the reading is weak (worse than 100 m).
2. The browser does not report fake-location apps, so this is weaker than in the app. The day's QR on the
   office screen is the stronger proof of being at school.

### 6.5 Web pages

1. **Staff → Face attendance QR**: today's changing QR, today's linked phones with Stop.
2. **Settings → Attendance by location** becomes **Staff attendance settings**: the method choice, the school
   timings (shared), the location boxes (shown for Location / Both), the face boxes (shown for Face / Both).
3. Staff register: a face badge beside face-made days, the same way as the location pin.
4. **Reports → Face attendance log**: date range, taker, result, refused QR attempts; the small photo opens in
   a drawer. Print view first, with Print / PDF / Excel.

### 6.6 Permissions (no role gets them by default)

1. `attendance.staff.face` ("Face attendance: staff"): start a kiosk with the day's QR and take attendance.
2. `attendance.face.enrol` ("Register staff faces"): the Register faces button on the kiosk.
3. `attendance.face.qr` ("Face attendance QR"): show the day's QR on the office screen and stop phones.
4. `reports.attendance.face-log`: the Face attendance log.

## 7. The face model (in the browser)

1. **Human** (open source, MIT, `@vladmandic/human`), files served from the ERP's own `public/face/` folder: face
   finder, face points (for blink and head turn), face print (`faceres`), real-face score (`antispoof`). About
   8 MB, loaded once and kept in the browser's cache.
2. Runs with WebGL on the phone's graphics chip. A mid-range Android phone from 2021 or later is enough.
3. `model_version` on every face print. A model change asks for re-registration instead of silently failing.
4. A QR reader inside the kiosk page (small open-source library, also served from the ERP), so the taker does
   not need a separate scanner app.

## 8. Things to know before building

1. **The camera in a browser needs HTTPS.** Live opens on `https://` (owner, 2026-12-15), so it works there. On
   `localhost` it works too. For testing on a real phone during development we need an HTTPS tunnel to `:8001`.
2. **Location in a browser also needs HTTPS** and the "Allow location" prompt once.
3. **Licence:** under the existing Attendance module.
4. **Live DB:** ship `staff-face-attendance-update.sql` (new tables, new columns, permissions). Never replace
   the DB.
5. **The mobile app needs no change.** With method = Face, the app's location config says "off", so it sends
   nothing.

## 9. Loopholes

1. **Photo or video held up to the kiosk:** random blink / head-turn challenge + the model's real-face score +
   the saved small photo. A good video on another phone can still pass sometimes; the photo in the log lets the
   office catch it.
2. **A user without the permission tries to start a kiosk:** refused with "You do not have permission", and the
   attempt is logged.
3. **A taker starts a kiosk from home:** the QR is on the office screen and changes every 60 seconds; the
   location check on the QR start and on every scan.
4. **A photo of the QR sent on WhatsApp:** it stops working within a minute, and the location check still
   refuses a phone away from school.
5. **Permission taken away during the day:** checked on every scan, so the kiosk stops at the next face.
6. **Taker's phone left unattended or lost:** Stop on the QR page, or the link ends at midnight anyway; logging
   out ends it at once.
7. **Look-alikes:** threshold + margin, and the name and photo card on the kiosk.
8. **Face registered under the wrong name:** separate enrol permission, kiosk only, duplicate-face block, log
   of who registered.
9. **Replay of an old request:** one-time id per scan, and the server's own time.
10. **Kiosk off or no taker that day:** in Both mode location is only a record, so the office marks the
    register by hand (manual always works).
11. **Privacy:** only face prints and small photos, in private storage, behind a permission; photos deleted
    after `keep_face_photos_days`; face prints deleted when a staff member leaves or the face is removed. The
    names on the kiosk's details page show only on a started kiosk, under a taker's login.

## 10. Owner's answers (2026-12-15)

1. Location check on every kiosk scan: **yes**.
2. Face register: **on the kiosk only**.
3. Kiosk shows **counts, and tapping a count opens a details page with the names**.
4. **Daily QR**: the kiosk phone is linked each day by scanning the QR, logged in with the taker's **own login
   id**; a login without the permission gets "You do not have permission".
5. Both mode: **face is final**; a day with no face scan stays unmarked (location alone never marks it).
6. Live opens on **https://**: yes.

### Still to confirm

1. The day's QR shows on an ERP page on the **office computer** (3.1), changing every 60 seconds, given by a
   separate tick `attendance.face.qr`. Is that where you want the QR, or somewhere else (for example printed and
   stuck at the gate, changing once a day)?
