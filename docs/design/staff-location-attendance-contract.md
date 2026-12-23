# Staff attendance by location - build contract

Shared names for every part of the build. Plan: `staff-location-attendance-plan.md` (read it first; owner's answers
in section 10). Written 2026-12-12. A part that must change a name here changes this file in the same step and
says so in its report.

Parts: **S** = server schema + rules + API + daily tasks. **W** = web screens + reports. **M** = Flutter app
(`E:\others\sbm\school_mobile_app`).

## 1. Abilities (S adds them in `Abilities.php`, `AppCatalogue`, grant migration)

| Ability | Label | Default |
|---|---|---|
| `attendance.own` | My attendance (app) | every staff role (base staff set); grant migration for configured staff roles |
| `attendance.location-settings` | Attendance by location settings (web) | admin, principal |
| `reports.attendance.location-log` | In / out log, Missing check-out, Time outside (web) | **none** (super admin always) |

Location attendance itself needs **no ability**: any logged-in user with an on-roll staff record.
AppCatalogue staff app: a Home tile row for `attendance.own`.

## 2. Schema (S, migrations `2026_12_12_2x0000_*`, resumable with hasTable / hasColumn)

1. `schools` + `latitude` DECIMAL(10,7) NULL, `longitude` DECIMAL(10,7) NULL. `School` casts `decimal:7`.
2. `staff_location_settings`, model `App\Models\StaffLocationSetting::current()` (pattern `AppointmentSetting`,
   `BelongsToSchool`, `RecordsActivity`):
   `school_id` unique, `is_enabled` bool 0, `allowed_distance_m` uint 50, `exit_buffer_m` uint 30,
   `out_after_minutes` uint 5, `window_before_minutes` uint 120, `window_after_minutes` uint 180,
   `school_start_time` time '08:00', `school_end_time` time '14:30', `grace_minutes` uint 10, `mark_late` bool 1,
   `half_day_after` time '10:00', `half_day_if_checkout_before` time NULL, `keep_location_days` uint 90,
   `updated_by` FK users NULL, timestamps.
   - constants: `MIN_DISTANCE_M = 30`, `MAX_DISTANCE_M = 2000`, `MAX_ACCURACY_M = 100`, `LATE_AFTER_SECONDS = 120`,
     `MAX_LATE_DAYS = 7`, `MAX_EVENTS_PER_CALL = 50`.
   - `timingErrors(): list<string>` (start < half_day_after < end; checkout-before between start and end).
   - `windowFor(Carbon $date): array{0: Carbon, 1: Carbon}`.
3. `staff_location_events`, model `StaffLocationEvent` (`BelongsToSchool`):
   `school_id`, `academic_session_id` NULL, `staff_id` FK, `staff_attendance_id` NULL FK nullOnDelete,
   `user_id` FK users, `kind` string(3) `in`/`out`, `event_time` datetime, `received_at` datetime,
   `sent_late` bool, `latitude` / `longitude` decimal(10,7) NULL, `accuracy_m` decimal(7,1) NULL,
   `distance_m` uint NULL, `is_mock_location` bool, `device_model` string(100) NULL, `os_version` string(50) NULL,
   `app_version` string(30) NULL, `device_id` string(100) NULL, `ip_address` string(45) NULL,
   `source` string(10) `geofence`/`app_open`, `result` string(10) `accepted`/`ignored`/`refused`,
   `reason` string(200) NULL, `nonce` string(64) UNIQUE, `note` string(255) NULL, `noted_by` FK users NULL,
   `noted_at` datetime NULL, timestamps.
   Indexes: (`school_id`,`event_time`), (`staff_id`,`event_time`), (`staff_attendance_id`).
4. `staff_attendances` + `source` string(12) default `manual` (`manual`/`location`/`import`/`biometric`),
   `check_out_auto` bool 0, `check_in_sent_late` bool 0, `check_out_sent_late` bool 0.
   `StaffAttendance`: `SOURCE_*` constants, casts, `locationEvents()` hasMany, `changes()` hasMany.
5. `staff_attendance_changes`, model `StaffAttendanceChange`: `school_id`, `staff_attendance_id` FK cascade,
   `field` string(20), `old_value` string(40) NULL, `new_value` string(40) NULL, `changed_by` FK users NULL,
   `reason` string(200) NULL, `changed_at` datetime. No timestamps.
6. Live: `docs/design/staff-location-attendance-update.sql` (same DDL + grants, idempotent).

## 3. Rules (S) - `App\Services\StaffLocation\*`

- `SchoolGeo::distanceM(School $school, float $lat, float $lng): ?int` (haversine; null when the school has no point).
- `StaffDayStatus::forCheckIn(Carbon $in, StaffLocationSetting $s): string` (P / L / H) and
  `::afterCheckOut(string $status, ?Carbon $out, StaffLocationSetting $s): string`.
- `StaffLocationEventService::record(User $user, array $events, ?string $ip): array` - one result per event,
  each event in its own `DB::transaction` with `lockForUpdate()` on the staff day.
  **The day is rebuilt from its accepted events ordered by `event_time`** after each accepted event:
  `check_in` = first `in`; `check_out` = last `out` if the last accepted event is an `out`, else NULL
  (`check_out_auto` = 0); status from first in, then `afterCheckOut`; `source = location`;
  `check_in_sent_late` / `check_out_sent_late` from those events. A day whose `source = manual` is never rebuilt
  (log only). This makes late-sent events land in the right order.
- `event_time` used: an `in` arriving within `LATE_AFTER_SECONDS` (120 s) of its `event_time` = server time;
  an `out` arriving within `out_after_minutes * 60 + LATE_AFTER_SECONDS` = the phone's `event_time` (its first
  reading beyond the buffer; never later than server time), `sent_late = 0`. Later than that, either kind: the
  phone's time with `sent_late = 1`, within the limits in plan 7.3 point 3. (Changed 2026-12-12 at the
  coordinator's request: a geofence out always arrives ~`out_after_minutes` after its crossing.)
- Refused (logged): switch off, no school point, no staff record / not on roll, mock location, accuracy > 100.
  Ignored (logged): outside the working window, closed day / holiday / approved leave (`markingRefusal()` + leave).
  An `in` needs distance <= allowed; an `out` needs distance > allowed + exit buffer, otherwise `ignored`
  ("still inside the school area").
- Clarified by S while building (2026-12-12): a login with **no staff record** gets `refused` but is not logged
  (`staff_id` is required); a staff member with status `ON_LEAVE` is `ignored`; an approved **half-day** leave does
  not stop the day - the event is accepted and the day is `H`; a late event earlier than the last on-time event
  from the same `device_id` is refused (the phone's clock was set back), so the app sends its queue oldest first,
  before any new reading; an `out` with no `in` yet that day waits in the log and makes no row until an `in` comes.
- Manual changes in `AttendanceService` (markStaffDay / saveStaff) write `staff_attendance_changes` and set
  `source = manual`. A register save that changes nothing on a day leaves its source and marks as they were (a
  location day stays a location day); the Excel import passes `source = import`.
- DailyTasks (`app/Support/Schedule/DailyTasks.php`):
  `attendance:location-auto-checkout` - time = school end + 30 min from the setting (computed in `all()`,
  fallback '18:00'); days still "in" get `check_out` = school end time, `check_out_auto = 1`.
  `attendance:location-prune` - '03:10'; clears lat / lng / accuracy / distance older than `keep_location_days`.

## 4. API `/api/v1` (S writes + documents in `docs/api.md`; M calls)

Inside the existing auth:sanctum + licence group. Style: same as other endpoints (`{data: ...}`, 422 validation).

1. `GET /attendance/location/config` - any staff user.
   `{data:{enabled, location_set, school_latitude, school_longitude, allowed_distance_m, exit_buffer_m,
   out_after_minutes, window_start, window_end, server_time, is_staff, closed_today, closed_reason}}`
   (`window_start` / `window_end` = today's window as "HH:MM"; times IST, ISO-8601 for server_time).
2. `POST /attendance/location/events` - any staff user, throttle 30/min. JSON body
   `{events:[{kind, event_time, latitude, longitude, accuracy_m, is_mock_location, device_model, os_version,
   app_version, device_id, source, nonce}]}` (1-50). Any staff / user id in the body is ignored; IP from the request.
   `{data:{results:[{nonce, result, reason}], today:{status, status_label, check_in, check_out, inside,
   message}}}` - `message` ready to show, e.g. "In since 08:04 · Late".
   A repeated nonce returns its earlier result (so the app can safely retry).
3. `GET /attendance/own?month=YYYY-MM` - ability `attendance.own`, staff from the token (`StaffSelfScope`).
   `{data:{month, staff:{id,name}, days:[{date, status, status_label, check_in, check_out, check_out_auto,
   check_in_sent_late, check_out_sent_late, source, closed, events:[{kind, time, sent_late}]}],
   totals:{P,L,H,LV,PL,OD,A}}}` - every day of the month (status null when unmarked); `closed` = why the school
   was shut that day, or null (added by S).

## 5. Web (W)

- Settings → School details (`App\Livewire\Settings\SchoolProfile`): Latitude, Longitude,
  "Use my current location" (browser geolocation), "Open in Google Maps".
- Settings → **Attendance by location** (`App\Livewire\Settings\LocationAttendanceSettings`, ability
  `attendance.location-settings`): the switch (cannot be on without the school point), **Allowed distance (range)**
  in metres (30-2000), exit buffer, out-after minutes, working window, timings, keep days; `timingErrors()` on save.
  Add the menu entry where other attendance settings live.
- Staff attendance register (`App\Livewire\Attendance\StaffAttendance`): location icon, "auto" and "sent late"
  badges, a drawer with the day's in / out list; a user with `attendance.staff.mark:edit` writes the optional note
  on an out (`note`, `noted_by`, `noted_at`).
- Reports (`reports.attendance.location-log`): In / out log (date range, staff; phone model, IP, distance,
  sent late, note; flag a day with 2+ device ids for one login), Missing check-out, Time outside school.
  Print view first (paper / orientation / Print / PDF / Excel), Excel bordered, school header centred.

## 6. Mobile (M)

- First run after a staff login: explainer → GPS on → "Allow all the time" → battery / autostart help. Parents never.
- Geofence on the school point (radius = allowed_distance_m) from `/attendance/location/config`, re-registered
  when the config changes; enter → `in`, exit (after `out_after_minutes` outside, beyond distance + buffer) → `out`.
  Background callback works with the app closed.
- Offline queue in phone storage; send oldest first, up to 50 per call; retry with the same nonce.
- Also send an `app_open` reading on app open / resume / pull to refresh.
- Only inside the working window; nothing on closed days.
- Home tile **My attendance** (`attendance.own`) per contract §4.3, with "You are inside school since 08:04" /
  "You are outside school" and "Waiting to send: N".
- Web build: geofence code stubbed; My attendance works.
