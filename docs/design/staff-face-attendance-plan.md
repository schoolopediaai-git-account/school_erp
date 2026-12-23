# Staff face attendance (mobile app) - plan

Status: **REPLACED** (2026-12-15) by `staff-face-kiosk-plan.md`: face attendance in the ERP's own web page on
a school kiosk phone linked by QR, no app. Section 6 (loopholes) is still read with it. Written 2026-12-12.

## 1. The idea in short

1. A staff member **never marks their own attendance**. On the mobile app they can only **see** it.
2. Only the staff given the new permission (for example the principal, the office head or a gate person) take
   attendance for **all staff**, using the camera of **their own phone**.
3. The taker points the camera at a staff member. The app finds the face, checks it is a live person, works out
   who it is and saves a check-in or check-out in the existing `staff_attendances` table.
4. No cloud AI. The face model runs on the phone. Matching runs on our own ERP server in plain PHP.

## 2. What already exists (reuse, do not rebuild)

1. `staff_attendances` table: `status`, `check_in`, `check_out`, `remark`, `marked_by`, unique per staff per day.
2. `AttendanceService::markStaffDay($staff, $date, $status, $remark, $userId, $checkIn, $checkOut)`.
3. `AttendanceService::markingRefusal()`: refuses holidays and closed days, so it stays the gate for face scans too.
4. Status codes in `AttendanceStatus`: `P`, `A`, `L` (Late), `H` (Half day), `LV`, `PL`, `OD`.
5. App permissions in `AppCatalogue`: `attendance.staff.mark` (staff register) and `reports.attendance.staff`
   (view only).
6. Mobile app: `google_mlkit_face_detection` is already in `pubspec.yaml` (used by the gate visitor face check).
   It **detects** a face. It does **not recognise** who it is, so recognition is the new part.

## 3. Who can do what (permissions)

1. **New app ability `attendance.staff.face`**, shown as "Face attendance: staff": open the camera screen and take
   attendance of all staff.
   - Action `enrol`: "Register staff faces", to add or redo a staff member's face.
   - **No role gets it by default.** Who takes staff attendance is decided only by ticking this permission on
     Permissions → App, for a role or for a person.
   - **Flexible, any number of takers.** It can go to several users at once (for example the principal, the admin
     and a gate person), so attendance goes faster from several phones at the same time. There is no limit on how
     many users or phones take attendance together.
2. **New app ability `attendance.own`**, shown as "My attendance": a staff member sees their own attendance,
   read only.
   - Default: every staff role.
   - No mark button, no edit, no POST route.
3. The existing `attendance.staff.mark` (manual staff register) stays as it is, so a manual way always remains.
4. Web: the same two ticks show on the Permissions page under the Attendance group (web/app tabs, same ticks).

## 4. Mobile app screens

### 4.1 My attendance (every staff member)

1. A month calendar with each day's status colour, plus check-in and check-out times.
2. Totals for the month: present, late, half day, leave, absent.
3. A session switch, which follows the top-bar session rule.
4. No camera, no buttons that change anything.

### 4.2 Face attendance (only the taker)

1. Opens the camera like a kiosk and keeps scanning, so one person after another can stand in front of it.
2. For each face:
   1. ML Kit finds a single face, big enough and facing the camera. If there are two faces it says
      "One person at a time".
   2. **Liveness check**: a random challenge (blink, or turn the head left or right).
   3. The on-device model (MobileFaceNet TFLite, about 5 MB) turns the face into a number list (embedding).
   4. The app sends the embedding, a small selfie, GPS and the device id to the server.
   5. The server finds the matching staff member and replies with the name, photo, designation and
      "Check-in 09:02" or "Check-out 16:10".
   6. A green card shows for 2 seconds, then the next scan starts.
   7. No match: a red card saying "Not recognised. Try again or use the manual register."
3. A small list of today's scans at the bottom, and a "Not yet in today" count.

### 4.3 Register faces (taker with the `enrol` action)

1. Pick the staff member from the directory (department → designation → name order).
2. Take 3 to 5 photos: front, a little left, a little right.
3. The server first checks the new face does not already match **another** staff member. If it does, it blocks
   the save.
4. Shows "Face registered on <date> by <name>". Redo replaces the old face. Remove deletes it.

## 5. Server side (ERP)

### 5.1 New tables

1. `staff_face_templates`
   - `school_id`, `staff_id`, `embedding` (JSON or binary, 192 floats), `model_version`, `photo_path` (private
     storage), `enrolled_by`, `enrolled_at`, `is_active`.
   - Several rows per staff member (one per enrolment photo).
2. `staff_face_scans` (the log of every attempt, including failures)
   - `school_id`, `academic_session_id`, `staff_id` (null if not recognised), `taken_by` (user), `kind`
     (in / out / ignored), `score`, `second_best_score`, `liveness_passed`, `selfie_path`, `latitude`,
     `longitude`, `gps_accuracy_m`, `distance_m`, `is_mock_location`, `device_id`, `client_time`, `server_time`, `result`
     (accepted / rejected / duplicate / refused / out_of_area), `reason`.
3. `schools`: add `latitude` and `longitude` (decimal 10,7), set on **Settings → School details** (5.3b).
4. `staff_attendances`: add `source` (`manual` / `face` / `import` / `biometric`), `check_out_auto` (0/1),
   `check_in_by` and `check_out_by` (user ids). Manual edits keep working.

### 5.1a Saved under the user who did it (decided 2026-12-12)

1. Every add or update of staff attendance is saved under the **id of the user logged in on that app**.
2. The user id is taken **only from the login token** on the server (`$request->user()->id`). The app never sends a
   user id, and the server ignores one if it is sent.
3. What is saved, and where:
   - check-in by face scan: `check_in_by` = taker's user id, and `marked_by` = the same id
   - check-out by face scan: `check_out_by` = taker's user id, and `marked_by` = the same id
   - manual add or change on the register (web or app): `marked_by` = that user's id. Changing a status also writes a
     history row (old value, new value, user id, reason, time)
   - auto check-out (5.3 point 3): `check_out_by` = empty and `check_out_auto` = 1, shown as "System"
   - every scan attempt, accepted or not: `staff_face_scans.taken_by` = taker's user id, with `device_id`
   - face enrolment: `staff_face_templates.enrolled_by` = that user's id
4. So when user A checks a person in from phone 1 and user B checks them out from phone 2, the row shows both names
   separately. The second action does not overwrite who did the first.
5. Registers, the Face attendance log and My attendance show "In 09:02 by <name> · Out 14:35 by <name>".
6. New table `staff_attendance_changes` for the history in point 3: `staff_attendance_id`, `field`, `old_value`,
   `new_value`, `changed_by`, `reason`, `changed_at`.

### 5.2 Matching rules

1. The server compares the embedding with every active template of on-roll staff (cosine similarity). A school of
   200 staff is under 1,000 comparisons, which is fast in PHP.
2. Accept only when **both** hold:
   - the best score is at or above the setting `face_match_threshold`, and
   - the best score beats the next-closest **different** staff member by at least `face_match_margin`.
     This stops look-alikes.
3. The client **never sends a staff_id** for a scan. The server decides who it is.

### 5.3 Check-in / check-out rules

1. The first accepted scan of the day sets `check_in`, and the status comes from the school timings (5.4 point 5):
   - check-in at or before **School start time** + grace minutes: `P` (Present)
   - check-in after that but before **Half day after**: `L` (Late), or `P` if the Late switch is off
   - check-in at or after **Half day after**: `H` (Half day)
2. A later scan, at least `face_checkout_gap` minutes after check-in, sets `check_out` (the last one wins).
   - If **Half day if check-out before** is set and the check-out is earlier than that time, the day becomes `H`.
   - Check-out at or after **School end time** never changes the status.
   - A day already `H` from a late check-in stays `H`.
3. **Auto check-out (decided 2026-12-12).** If a staff member checked in but did not scan out, the system fills
   `check_out` with the **School end time** by itself. The status stays as it was (no half day for a missing scan).
   - The row is marked `check_out_auto = 1`, so registers and reports show "auto" beside that time.
   - It runs as a daily task (`DailyTasks`, after the first request past School end time + 30 minutes). There is no
     cron on live, so no cron job is used.
   - A real scan after the auto check-out (for example staff stayed late) replaces the auto time.

### 5.3a Several phones scanning at the same time

1. Two or more takers can scan at the same moment, even the **same staff member** on two phones.
2. Each scan is saved one after another on the server. The server never makes two attendance rows or a wrong
   check-in / check-out:
   - each scan runs inside a database transaction that locks that staff member's row for the day
     (`SELECT ... FOR UPDATE`), so a second scan waits a moment and then sees the first one,
   - the existing unique key `staff_id + date` is the final guard. If two inserts still clash, the second one is
     retried as an update,
   - the second scan of the same person within the duplicate window is logged as `duplicate`, and both phones show
     the same result ("Already checked in 09:02 by <taker>").
3. **Why not a cron job or a queue for this:** a cron job runs once a minute at best (and live has no cron). The
   taker would wait up to a minute for each face, and the next person in line could not be scanned. The database
   lock gives the same "one after another" order in under a second, and the result comes back on the spot.
4. Every scan keeps `taken_by` and `device_id`, so the log shows which phone and which user marked each person.
3. Scans within `face_duplicate_window` minutes of the previous one are logged as `duplicate` and change nothing.
4. Holiday, closed day or approved leave: `markingRefusal()` refuses and the reason is shown on the card.
5. Server time is the time saved. The device time is only logged.
6. A day already marked by hand stays as it is. A face scan only fills an empty `check_in` / `check_out`,
   never overwrites a manual status.

### 5.3b Location check: only inside the school (decided 2026-12-12)

1. **Always on.** A face scan is allowed only when the taker's phone is at the school. Otherwise it is refused.
2. **School location on School details** (Settings → School details, `SchoolProfile`):
   - two new boxes, **Latitude** and **Longitude**,
   - a **Use my current location** button that fills both from the browser while standing in the school,
   - a small map link ("Open in Google Maps") to check the point is right,
   - checks on save: latitude -90 to 90, longitude -180 to 180, up to 7 decimals.
3. **School location not set:** the Face attendance screen does not open. It says "School location is not set.
   Ask the admin to set it on School details." The manual register keeps working.
4. **How "match" works:** two GPS readings are never exactly equal, even standing still. So "match" means the
   phone is **within the Allowed distance** (5.4 point 4, default 150 m) of the school point. The server works out
   the distance (haversine) from the phone's lat / lng and the school's lat / lng.
5. **On every scan** the app sends the phone's lat / lng, GPS accuracy and the mock-location flag. The server
   refuses the scan when any of these is true:
   - location permission is off or GPS is off: "Turn on location to take attendance"
   - the distance is more than the Allowed distance: "You are <N> m away from school. Attendance is allowed only
     inside the school."
   - GPS accuracy is worse than 100 m (a weak reading): "Location is not clear. Step outside or wait a moment."
   - the phone reports a fake-GPS (mock location) app: "Fake location app found. Attendance not allowed."
6. The check is done **on the server**, not only in the app, so a changed app cannot skip it.
7. Every refused scan is still logged (`result = out_of_area`) with the distance, the taker and the phone, so the
   principal can see attempts from outside.
8. The same check runs on **face enrolment**, so faces are registered only at school.

### 5.3c No internet, no scan (decided 2026-12-12)

1. Face attendance needs internet. With no internet the camera screen shows "No internet. Attendance cannot be
   taken." and does not scan.
2. Nothing is saved on the phone to send later. No offline queue.
3. The manual register stays available for that day.

### 5.4 Settings (Settings → Attendance → Face attendance)

1. On / off switch (off by default).
2. Match threshold and margin, with safe defaults.
3. Liveness check on / off (on by default).
4. **Allowed distance from school** in metres (default 150, minimum 50). The location check is **always on** and
   cannot be switched off (5.3b). The school's own lat / lng is set on School details, not here.
5. **School timings for staff** (used by face scans, and shown on the manual register as a hint):
   1. **School start time**, for example 08:00.
   2. **School end time**, for example 14:30.
   3. **Grace minutes** after the start time that still count as Present, for example 10.
   4. **Mark Late** on / off. When off, everything before the half-day time is Present.
   5. **Half day after**, for example 10:00. A check-in at or after this time is a Half day.
   6. **Half day if check-out before**, optional, for example 12:00. Empty means an early check-out does not make
      it a half day.
   7. Checks on save: start < half day after < end, and half-day-if-check-out-before falls between start and end.
      Otherwise the save is refused with a clear message.
   8. One set of timings for the school in phase 1. Different timings per department or per weekday (Saturday
      half day) can come later if wanted.
6. Minimum gap for check-out, duplicate window.
7. Keep selfies for N days (default 90). A daily task deletes older ones (DailyTasks, no cron).

### 5.5 API (`/api/v1`), then copy `docs/api.md` to the mobile repo

1. `GET  /attendance/own?month=` uses ability `attendance.own`. Staff id comes from the logged-in user only.
2. `POST /attendance/staff/face-scan` uses ability `attendance.staff.face`.
3. `GET  /attendance/staff/face-today` uses ability `attendance.staff.face`: today's scans + not-yet-in list.
4. `GET/POST/DELETE /staff/{staff}/face` uses ability `attendance.staff.face:enrol`.
5. Rate limit on the scan route. Each request carries a one-time nonce.

### 5.6 Web screens

1. Staff attendance register: a small icon per day showing the source (face / manual / import).
2. Staff list: a "Face registered" column (yes / no).
3. Reports → **Face attendance log**: date range, taker, result. Opens as a print view with Print / PDF / Excel.
   The selfie opens in a drawer.
4. Reports → **Missing check-out** for a day or a month.

### 5.7 Delivery

1. Live DB: ship `staff-face-attendance-update.sql` (new tables, `source` column, permissions). Never replace the DB.
2. Licence: falls under the existing Attendance module.
3. Testing: ML Kit and TFLite do not run in the web build (`/mobile-web`). The camera screen needs an APK on a
   real phone. The server side is covered by PHP tests.
4. Consent: a one-line consent note the taker ticks when registering a face.

## 6. Loopholes and how the plan covers them

### 6.1 Cheating with the face

1. **Photo or video of a staff member shown to the camera.**
   - Covered by: the random liveness challenge, and the selfie saved for checking later.
   - Still open: a good video replay on a phone screen can pass a simple blink check. True anti-spoofing needs
     depth or IR cameras that normal phones do not have.
2. **Twins, siblings, look-alikes matched as each other.**
   - Covered by: the threshold plus the margin over the second-best match, and a name + photo card so the taker
     sees who was marked.
3. **A mask, new beard, spectacles, bad light or a cheap camera.** The right person gets rejected.
   - Covered by: several templates per person, easy re-enrolment, and the manual register as a fallback.
4. **A face registered under the wrong name** (A's face saved as B), by mistake or on purpose.
   - Covered by: enrolment is a separate `enrol` action, the duplicate-face check blocks the save, and the log
     shows who enrolled and when.

### 6.2 Cheating by the taker

5. **The taker marks a friend who is absent**, using the friend's photo or by marking by hand.
   - Covered by: every scan logs `taken_by`, every manual change keeps `marked_by` plus a reason, and the Face log
     report can be filtered by taker.
   - Still open: a taker who is also the approver can collude. Give the permission to more than one trusted person
     and let the principal read the log.
6. **The taker scans from home or from outside the school.**
   - Covered by: the always-on location check against the school's lat / lng (5.3b), done on the server, the GPS
     accuracy check, and the `is_mock_location` flag that Android reports for fake-GPS apps.
   - Still open: a rooted phone can hide fake GPS.
7. **The taker is absent, or their phone is dead.** Nobody can take attendance that day.
   - Covered by: give the permission to 2 or 3 people. The manual web register always works.
8. **Permission given to too many people**, for example every teacher, so anyone becomes a taker.
   - Covered by: no role has it by default. The Permissions page text says it lets them mark all staff.

### 6.3 Cheating with the app or the network

9. **A changed app, or a direct API call that posts any staff_id.**
   - Covered by: the server never takes a staff_id for a scan, matches the face itself, and checks the token
     ability and the rate limit.
10. **Replay of an old request** (the same selfie or embedding sent again).
    - Covered by: the one-time nonce, and an image hash plus an exact-embedding check that flags repeats.
11. **Phone clock changed to show an earlier check-in.**
    - Covered by: server time is always the saved time. Device time is only logged.
12. **Offline scans** (no internet at the gate).
    - Covered by: no internet means no scan (5.3c). Nothing is stored on the phone to send later, so there is no
      offline time to fake.
12a. **Wrong school location saved** (typed wrong, or set from someone's home on purpose), so scans work from
    outside or fail inside.
    - Covered by: the map link on School details, School details is an admin-only page, and every change of the
      lat / lng is logged with who and when.
12b. **A large campus or a weak GPS signal inside the building.** Staff at the far gate fall outside the distance.
    - Covered by: the Allowed distance setting (raise it for a big campus), and the GPS accuracy message.
    - Still open: deep inside a concrete building GPS can drift 50-100 m. Scan near a window or at the gate.
13. **A staff member reads someone else's attendance** by changing the id in the URL.
    - Covered by: `/attendance/own` takes no staff id. It always uses the logged-in user.

### 6.4 Gaps in the rules

14. **Check-in, then leaves school early.**
    - Covered by: the check-out scan, the "Half day if check-out before" setting and the Missing check-out report.
    - Still open: someone who leaves early and never scans out gets the auto check-out at School end time, so the
      early leave is not caught. The "auto" mark and the Missing check-out report show these days.
14a. **School timings changed in the middle of the month.**
    - Covered by: status is worked out once, at scan time, and saved. Changing the timings does not rewrite days
      already marked. The change is logged with who and when.
14b. **Taker scans a staff member late on purpose** (the person came on time but was scanned after the half-day
    time).
    - Covered by: the scan log shows the real scan time and the taker. A wrong half day can be fixed on the manual
      register with a reason.
14e. **A change saved under someone else's name** (a changed app sends another user's id, or a later edit hides who
    did the first one).
    - Covered by: the user id comes only from the login token (5.1a), check-in and check-out keep their own user ids,
      and every change writes a history row.
14c. **Two phones scan the same person at the same moment** (two check-ins, or a check-in read as a check-out).
    - Covered by: the row lock and unique key in 5.3a, and the duplicate window. Both phones get the same answer.
14d. **Auto check-out hides early leavers** (see 14).
    - Covered by: the "auto" badge, and Missing check-out report listing every auto day by staff and month.
15. **Double scans** (standing in front of the camera twice).
    - Covered by: the duplicate window.
16. **A scan on a holiday or on approved leave.**
    - Covered by: `markingRefusal()` and the leave check. The card shows the reason.
17. **A manual mark and a face scan on the same day.**
    - Covered by: manual wins. A face scan only fills empty times, and the source is shown.
18. **A biometric machine later (M05-07) disagrees with the face scan.**
    - Proposed: the earliest check-in and the latest check-out win, and the source is kept.
19. **A staff member who left can still be recognised.**
    - Covered by: only on-roll staff are matched. Their templates are deleted when they are marked as left.
20. **Session change.**
    - Covered by: scans save the top-bar session. My attendance follows the session switch.
21. **The model is updated in a new app version.** Old embeddings no longer match.
    - Covered by: `model_version` on every template. A mismatch asks for re-enrolment instead of failing silently.

### 6.5 Privacy and data

22. **A biometric data leak.**
    - Covered by: only embeddings and small photos are stored, in private storage (not `public/`), served through a
      permission-checked route, never in an API list.
23. **Selfies kept forever.**
    - Covered by: the "Keep selfies N days" setting and a daily delete.
24. **No consent, and staff who leave want their data removed.**
    - Covered by: the consent tick at enrolment, Remove face on the staff page, and automatic delete on leaving.

## 7. Questions for the owner (answer before building)

1. ~~Who gets "Face attendance: staff" by default?~~ Decided 2026-12-12: nobody by default, given only by the
   permission tick.
2. ~~Late / half day?~~ Decided 2026-12-12: school start time, end time and "Half day after" time in settings
   (5.4 point 5), and Late is wanted between start + grace and the half-day time (decided 2026-12-12).
3. ~~Check-out?~~ Decided 2026-12-12: check-out is scanned. If it is missed, it is filled with School end time
   automatically (5.3 point 3), with no half day.
3a. ~~Several takers?~~ Decided 2026-12-12: any number of users and phones at once, kept flexible. Same-moment
   scans are put one after another by a database lock, not a cron job (5.3a).
4. ~~Offline scans?~~ Decided 2026-12-12: no internet, no scan. No offline queue (5.3c).
5. ~~Location check?~~ Decided 2026-12-12: always on. School lat / lng is set on School details, and a scan is
   allowed only when the phone is within the Allowed distance of it (5.3b).
6. ~~TFLite model?~~ Decided 2026-12-12: yes, a TFLite face model in the app (on the phone, no cloud AI).
7. ~~Selfies?~~ Decided 2026-12-12: keep selfies 90 days by default (setting in 5.4). A daily task deletes older
   selfies only. The attendance rows, times and who marked them are never deleted.

All questions answered. Build starts only when the owner says so.
