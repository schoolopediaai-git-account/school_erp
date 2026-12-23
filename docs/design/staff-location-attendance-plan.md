# Staff attendance by location (mobile app) - plan

Status: plan only, nothing built. Written 2026-12-12, owner's answers added the same day.
Replaces, for now, `staff-face-attendance-plan.md`, which is **on hold** (owner, 2026-12-12).

## 1. The idea in short

1. Each staff member's **own app** marks their attendance by itself. Nobody scans anyone, nobody presses a button.
2. When the phone comes **inside the school area** (the school's lat / lng + the allowed distance, default **50 m**),
   the staff member is marked **in**. The first in of the day is the **check-in**. The day's status (Present / Late /
   Half day) comes from it, by the school timings.
3. When the phone goes **outside the school area**, the staff member is marked **out**.
4. A staff member may go in and out many times in a day. The attendance is saved **once** per day. Every in and
   every out is kept in a separate **log**, with the phone model and IP address.
5. Day's `check_in` = first in. Day's `check_out` = last out.
6. The rules run **on our server**. The app only sends where it is and when.

## 2. Rules kept from the earlier plan

1. `schools.latitude`, `schools.longitude`, set on Settings → School details ("Use my current location",
   "Open in Google Maps").
2. **School timings**: start time, end time, grace minutes, Mark Late on / off, Half day after, Half day if
   check-out before. Checks on save: start < half day after < end.
3. Status at check-in:
   - in at or before start + grace: `P`
   - after that, before Half day after: `L` (or `P` if Mark Late is off)
   - at or after Half day after: `H`
4. Half day if the **last out** of the day is before "Half day if check-out before" (when set).
5. **Auto check-out** at School end time when the day ends with the phone still "in", marked `check_out_auto = 1`
   and shown as "auto".
6. Holidays, closed days, approved leave: no attendance is made (`markingRefusal()`). The event still goes in the
   log as `ignored`.
7. The manual register (web and app) stays. A manual mark always wins. A location event never overwrites a manual
   status, it only adds to the log.
8. Whose attendance it is comes **only from the login token**. The app never sends a staff or user id.
9. Time outside in the middle of the day **changes nothing** (owner, 2026-12-12). Later the school may, if it wants,
   write a reason against an out (optional, section 7.5 point 4).

## 3. Who it applies to (decided 2026-12-12)

1. **Every staff member who is logged in on the mobile app.** No permission tick, no role setting. Using the
   staff app is enough.
2. On install / first login the app **asks for location** (GPS on, and "Allow all the time"). It explains why
   in one screen first.
3. **School switch** on Settings → Attendance by location: on / off for the whole school. It cannot be switched on
   until the school's lat / lng is saved. Off means no app marks anything.
4. **My attendance** (`attendance.own`): the staff member sees their own month and each day's in / out list.
   Default: every staff role. Read only.
5. **In / out log report** (new ability `reports.attendance.location-log`): shows every event with phone model and
   IP. **Only users given this tick** see it. No role has it by default. Super admin always does.

## 4. How the phone knows it is in or out

**Changed 2026-12-12 after the first phone test (owner):** the setup screen (GPS, allow location, "Allow all the
time", battery saver help) was too much for staff. Now the staff member only turns GPS on and allows the normal
location prompt ("While using the app"). No setup screen, no "Allow all the time", no battery help. So the app
marks in / out **while it is open** (on open, on resume, on pull to refresh, and a check every few minutes while
open). With the app closed nothing is sent; a day still "in" gets the auto check-out at School end time. The
geofence below runs only on a phone where background location happens to be allowed already.

Earlier design (kept for reference):

1. The app registers the school area with the phone's own geofence system (Android Geofencing API, iOS region
   monitoring). The phone wakes the app on **enter** and **exit**, even when the app is closed. It uses very little
   battery.
2. On enter / exit the app takes one fresh GPS reading, then sends the event.
3. The staff member allows location **"Allow all the time"** once. Android 11+ needs this on the phone's settings
   page, so the app opens that page for them.
4. On many Indian phones (Xiaomi, Oppo, Vivo, Realme, Samsung) battery saving stops background apps. The app shows
   a one-time help screen: "Allow Autostart" and "No battery limit for School ERP".
5. **Fallback**: if "Allow all the time" is refused, the app still sends a reading every time it is opened or
   pulled to refresh. My attendance then shows a banner "Open the app when you arrive and when you leave".

## 5. Stopping false in / out near the edge

GPS jumps by 10-50 m, more inside buildings. With a 50 m area this matters a lot.

1. **Dwell time for out**: an out counts only after the phone has stayed outside for **5 minutes**
   (`out_after_minutes`). Coming back inside before that cancels it.
2. **Buffer for out**: out needs the phone beyond the allowed distance **plus 30 m** (`exit_buffer_m`). In needs
   only the allowed distance. So with 50 m: in at 50 m, out at 80 m.
3. **Weak readings ignored**: accuracy worse than 100 m is not used.
4. **Event time** is when the phone actually crossed (first reading inside, or first reading outside that then
   lasted 5 minutes), not when the server got it.
5. Allowed distance: default **50 m**, minimum 30 m, maximum 2,000 m (a big campus raises it).

## 6. Working hours window

1. Events count only from **2 hours before School start** to **3 hours after School end**
   (`window_before_minutes`, `window_after_minutes`).
2. Outside the window the app sends nothing, so a staff member who lives near the school is not checked in at
   night or on a Sunday morning.
3. Closed days: nothing is made (the event is logged as `ignored`).

## 7. Server side

### 7.1 New tables

1. `staff_location_events`, the log of every in and out:
   - `school_id`, `academic_session_id`, `staff_id`, `staff_attendance_id`, `user_id` (from the token)
   - `kind` (`in` / `out`), `event_time` (the crossing time), `received_at` (server time), `sent_late` (0 / 1)
   - `latitude`, `longitude`, `accuracy_m`, `distance_m`, `is_mock_location`
   - `device_model` (e.g. "Redmi Note 12"), `os_version`, `app_version`, `device_id`, `ip_address` (taken by the
     server from the request, never sent by the app)
   - `source` (`geofence` / `app_open`), `result` (`accepted` / `ignored` / `refused`), `reason`
   - `nonce` (unique), `note` + `noted_by` + `noted_at` (the optional reason the office writes later)
2. One settings row per school: on / off, allowed distance, exit buffer, out-after minutes, working window, the
   school timings, keep lat / lng for N days.
3. `staff_attendances` new columns: `source` (`manual` / `location` / `import` / `biometric`), `check_out_auto`.
4. `staff_attendance_changes`: history of every manual change (old, new, who, reason, when).

No device binding (decided 2026-12-12): attendance belongs to the **app login**, not to a phone. A staff member may
log in on a new phone and it just works. Every event still records which phone and IP it came from.

### 7.2 Rules when an event arrives

1. The staff member is the token's user. A login with no staff record: refused.
2. Refused, and logged: school switch off, school location not set, mock location, accuracy worse than 100 m.
   Logged as `ignored`: outside the working window, closed day, approved leave.
3. An **in**:
   - no attendance row that day: make one, `check_in` = event time, status from the timings, `source = location`
   - a row already there: nothing on it changes, only the log row is added
4. An **out**: the row's `check_out` = this event time, `check_out_auto = 0`. Then "Half day if check-out before"
   is applied.
5. An **in after an out** (came back): logged, and the day's `check_out` is cleared until the next out. So
   `check_out` is always the **last** out.
6. A manually marked day: only the log is added.
7. Each event runs in a DB transaction with a row lock on the staff day, so two events at the same moment never
   make two rows. The nonce stops the same event being saved twice (an offline event retried).
8. Events sent late are put in order of `event_time`, so an old in that arrives after a newer out still ends up in
   the right place.

### 7.3 No internet (decided 2026-12-12: kept on the phone, sent later)

1. With no internet the app keeps the event (kind, event time, location, phone details) in the phone's storage.
2. When the internet comes back the app sends all of them, oldest first. The server marks them `sent_late = 1`
   when they arrive more than 2 minutes after their event time.
3. Limits on a late event: event time not in the future (server clock), not older than 7 days, and not before the
   phone's last known good server time. Otherwise refused with the reason.
4. A late event that changes a day already closed by auto check-out replaces the auto time with the real one.
5. The register and the log show a "sent late" badge on such times.

### 7.4 Daily task (no cron, `DailyTasks`)

1. At School end time + 30 minutes: every day still "in" gets `check_out` = School end time, `check_out_auto = 1`.
2. A later real out (or a late-sent one) replaces the auto time.
3. Lat / lng in the log older than N days (default 90) are cleared. The in / out times, phone model and IP stay.

### 7.5 Web screens

1. Settings → School details: Latitude, Longitude, "Use my current location", "Open in Google Maps".
2. Settings → Attendance by location: the school switch and every setting in 7.1 point 2.
3. Staff attendance register: a location icon on such days, "auto" and "sent late" badges, and a click shows the
   day's in / out list.
4. Optional reason (decided 2026-12-12): on the in / out list a user with the register's Edit may write a note
   against an out ("went to the bank for school work"). It changes nothing in the attendance, it only explains.
5. Reports (ability `reports.attendance.location-log`, print view first, then PDF / Excel):
   - **In / out log**: date range, staff, with phone model, IP, distance, "sent late", note
   - **Missing check-out**: auto check-outs by day or month
   - **Time outside school**: minutes out between first in and last out, per staff per day

### 7.6 API (`/api/v1`), and `docs/api.md` copied to the mobile repo

1. `GET  /attendance/location/config`: switch, school lat / lng, distance, exit buffer, out-after minutes, working
   window, server time.
2. `POST /attendance/location/events`: a list of 1-50 events (so the offline queue goes in one call). Each:
   `kind`, `event_time`, `latitude`, `longitude`, `accuracy_m`, `is_mock_location`, `device_model`, `os_version`,
   `app_version`, `device_id`, `source`, `nonce`. Replies with each event's result and the day's state
   ("In since 08:04, Late").
3. `GET  /attendance/own?month=`: the month, and for each day its in / out list.

### 7.7 Mobile app screens

1. **First run**: location explainer → GPS on → "Allow all the time" → battery / autostart help.
2. **My attendance**: month calendar, status per day, check-in / check-out, the day's in / out list, and a strip
   on top: "You are inside school since 08:04" or "You are outside school". "Waiting to send: 3" when events are
   queued offline.
3. No button to mark attendance.

### 7.8 Delivery

1. Live DB: `staff-location-attendance-update.sql` (incremental, never replace the DB).
2. Testing: geofencing in the background works only on a real phone (APK). The web build (`/mobile-web`) tests
   My attendance and the "app open" path only. The server rules are covered by PHP tests.
3. The APK is shared directly, not through the Play Store, so Google's background-location review does not apply
   now. It would if the app goes to the Play Store later.

## 8. Loopholes and how the plan covers them

### 8.1 The phone, not the person

1. **The phone is in school but the staff member is not** (left in the staff room, or given to a colleague).
   - Still open: location proves where the **phone** is, not the person. This is the biggest gap of this way. Face
     scan (on hold) would close it.
   - Partly covered: the In / out log and Time outside report show odd patterns. The office can fix a day by hand.
2. **One person logged in on two phones, or a colleague logged in with someone else's id on their phone.**
   Attendance is by login, not phone, so this is allowed.
   - Covered by: every event logs phone model, device id and IP. The In / out log flags a day where one login sent
     events from **two different phones**.
   - Still open: a staff member who gives their password to a colleague can be marked in by the colleague's phone.
     Passwords are personal and the log shows the phone.
3. **Phone switched off, or location turned off, inside the school.**
   - Covered by: auto check-out marks the day "auto", and the Missing check-out report shows it.
   - Still open: an early leave with the phone off is not caught.

### 8.2 Fake location

4. **Fake-GPS apps.**
   - Covered by: Android's mock-location flag is checked on the server, the event is refused and logged.
   - Still open: a rooted phone can hide the flag.
5. **A changed app, or direct API calls** posting an "in" from home.
   - Covered by: login token, nonce, rate limit, and the IP in the log (a home IP or mobile data far away shows up).
   - Still open: whoever fully controls the phone can send any lat / lng. This makes it harder, not impossible.
6. **Wrong school location saved** (typed wrong, or set from a home).
   - Covered by: the map link, School details is an admin-only page, and every change is logged with who and when.

### 8.3 GPS and the phone OS

7. **GPS jumps near the boundary** (false in / out). A 50 m area makes this more likely.
   - Covered by: dwell time, exit buffer and the accuracy limit (section 5).
8. **Weak GPS inside a concrete building.** The in on arrival is missed or late.
   - Covered by: the phone's geofence also uses Wi-Fi and mobile towers. The in is taken from the first good
     reading.
   - Still open: with only 50 m, a staff member whose GPS shows them 60 m away inside the building may not get an
     in. Raise the distance if this happens often.
9. **Battery saver kills the app** (common on Xiaomi, Oppo, Vivo). No in or out is sent.
   - Covered by: the setup help screen, the "app open" fallback, and auto check-out.
   - Still open: we cannot force a phone maker's battery rules. Some days will need a manual fix.
10. **"Allow all the time" refused.**
    - Covered by: the "app open" fallback, with a banner. The register shows such staff.
11. **iPhones and very old Android phones.** iOS wakes the app less reliably. Very old phones may not support
    geofencing.
    - Covered by: the "app open" fallback.
12. **Large campus.** The far gate or the ground is outside 50 m.
    - Covered by: the allowed distance setting.
    - Possible later: more than one point (main building + sports ground).

### 8.4 Time and internet

13. **Phone clock changed** so an offline in shows an earlier time.
    - Covered by: online events use server time. Offline events carry "sent late", must fit the limits in 7.3
      point 3, and are visible in the log.
    - Still open: a staff member can switch the internet off, change the clock a little, and get an earlier in
      with a "sent late" badge. The badge is the check. The office should look at late-sent check-ins.
14. **Offline events never sent** (app uninstalled, phone reset, storage cleared).
    - Covered by: auto check-out and manual fix. The staff member sees "Waiting to send: N" on My attendance.
15. **Lives near the school** and gets checked in from home.
    - Covered by: the working window, closed days, and the small 50 m default.

### 8.5 Rules

16. **Many in / out in one day.**
    - Covered by: one attendance row, every crossing in the log, `check_in` = first in, `check_out` = last out.
17. **Long time out in the middle of the day.**
    - Decided: no effect on attendance. The Time outside report shows it, and the office may write a reason.
18. **Holiday or approved leave, but the staff member comes in.**
    - Covered by: no attendance is made. The event is logged as `ignored` with the reason.
19. **Manual mark and location on the same day.**
    - Covered by: manual wins. Location only adds to the log.
20. **Staff member left the school.**
    - Covered by: only on-roll staff are accepted. Their app login is switched off as today.

### 8.6 Privacy

21. **Tracking staff all day.**
    - Covered by: the app sends only in / out crossings inside the working window, never a running trail. Nothing
      is sent outside the window or on closed days. The first-run screen says exactly this.
22. **Location, phone and IP data seen by too many people.**
    - Covered by: the In / out log is behind its own tick, which no role has by default.
23. **Location data kept forever.**
    - Covered by: lat / lng cleared after N days (default 90). Times, phone model and IP stay.

## 9. Face-scan work

Deleted on 2026-12-12 (owner): the 6 migrations, the 4 models, the model edits, the face build contract, and the
TFLite model file in the mobile repo. They never ran on any DB. The face plan document stays, marked on hold.

## 10. Owner's answers (2026-12-12)

1. Who: no role or tick. Every staff member logged in on the app. The app asks for GPS on install / first login.
2. Works with the app closed (phone geofence): yes.
3. No internet: kept in the phone's storage, sent later.
4. Not tied to a phone: tied to the app login. Every event logs phone model and IP. The log report is only for
   users given its tick.
5. Default allowed distance 50 m.
6. Long time outside: no effect. The school may write a reason later (optional).
7. Face-scan files: deleted.

Build starts only when the owner says so.
