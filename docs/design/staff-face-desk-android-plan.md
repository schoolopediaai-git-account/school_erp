# Face Desk for Android: separate APK (plan)

Status: **being built** (go-ahead 2026-12-16). Owner, 2026-12-16: "A separate Face Desk app."

This is the desktop Face Desk (`staff-face-desktop-plan.md`) on an Android phone or tablet kept
at the gate or the office. It is a **separate APK**, not a screen in the school mobile app.

## 1. Aim
- Do on a phone what the desktop Face Desk does today: two-blink attendance, faces registered
  with Face IDs, Today, and Settings.
- Use the **same server API and rules**, with no server change:
  - `/api/v1/face-desk/*` (contract `staff-face-desk-contract.md`, sections 1 to 7)
  - Face IDs, ACTIVE staff only, desk approval on Staff → Face attendance desks
- Match faces **as well as the desktop does**, because it uses the same models. The old phone
  kiosk was weak because it ran Human faceres in a browser. This app runs SFace natively.

## 2. What stays the same as the desktop

| | Desktop (Python) | Android (this plan) |
|---|---|---|
| Face finder | YuNet ONNX | same file |
| Face print | SFace ONNX, 128 numbers, `opencv-sface-1` | same file and model version, so its prints match the desktop's |
| Blink | MediaPipe Face Landmarker | MediaPipe Face Landmarker (Android task, same `.task` file) |
| Photo / screen check | MiniFASNetV2 ONNX | same file |
| API, Face ID, ACTIVE check, approval | `/api/v1/face-desk/*` | the same, unchanged |
| ERP address | locked, super admin to change | the same (contract section 6) |
| Data | live from the API, nothing cached | the same |

- **Faces from either app work everywhere.** A face registered on the desktop marks
  attendance on the phone, and the other way round.
- **Both kinds side by side.** A school can run desktops and phones together. Each one is a
  desk that is approved once.

## 3. Technology
- **Flutter (Android only).** The team already writes Flutter for the school mobile app.
- **Repo:** `E:\others\sbm\school_face_desk_mobile` (new, its own git). App name "Face Desk",
  package id `in.schoolopedia.facedesk`.
- **Face models:**
  - `opencv_dart` (Apache-2.0) runs YuNet `FaceDetectorYN` and SFace `FaceRecognizerSF`,
    including `alignCrop`, so the prints are made exactly as on the desktop.
  - If `opencv_dart` is too heavy, the fallback is `onnxruntime` (Flutter plugin) with the same
    ONNX files and our own alignment, checked against the desktop's prints.
- **Blink:** MediaPipe Face Landmarker through a small Kotlin platform channel (the Android
  `tasks-vision` library), or a maintained Flutter plugin if one is good enough when we build.
- **Anti-spoof:** MiniFASNetV2 through `onnxruntime`.
- **Camera:** the `camera` plugin, front camera by default, with a switch to the back camera.
  It reads frames at about 640×480.
- **Token:** `flutter_secure_storage` (Android Keystore). The ERP address and desk key go in
  settings with an HMAC, as on the desktop.
- **Minimum Android 8 (API 26)**, arm64-v8a only.
- **Size:** about 40 to 60 MB, because SFace alone is 37 MB.

## 4. Screens
They follow the desktop app's look, which is the web ERP's look: copper and amber tokens,
Noto Sans + Poppins, cards. On a phone the sidebar becomes a bottom bar.

1. **Sign in:** the ERP address (first run only, then locked), email and password. It needs
   "Face attendance: staff".
2. **Waiting for approval:** the device name, "Approve it on Staff → Face attendance desks". It
   checks every 5 seconds.
3. **Attendance** (the main screen):
   - full-screen camera with the face ring and the progress bar
   - "Blink twice", "Too dark", "Move closer", "Only one face"
   - "You are not registered" popup at once for a stranger
   - the result card: name, Face ID, In/Out time, the photo
4. **Register faces** (only with "Register staff faces"): pick an ACTIVE staff member, take the
   3 photos (straight + blink, left, right), tick consent, Save. Remove face asks first in the
   app's own box.
5. **Today:** In / Out / Not yet in, and the names. It refreshes every 30 seconds.
6. **Settings:** front or back camera, the locked ERP address with Change (super admin), sign
   out, the app version.

### Gate phone (kiosk) behaviour
- **The screen stays on** while Attendance is open (wakelock).
- **Kiosk lock:** a "Lock to this app" switch in Settings uses Android screen pinning, so
  staff cannot leave the app. Unlocking needs the phone's own PIN.
- **Back on Attendance by itself:** after 60 seconds on any other screen with no touch, the
  app goes back to Attendance.
- **Back to Sign in** when the token is revoked (401), as on the desktop.

## 5. Desk identity on a phone
- **A random `desk_key`** (UUID) is made on the first run and kept in secure storage.
- **The device name** sent to the ERP is the phone model plus a short code, for example
  "Redmi Note 12 · 4F2A", so the office can tell desks apart on the desks page.
- **No server change for v1.** The device kind stays as the server decides. Telling phones from
  computers on the desks page is a later option: an `app_platform` field that the server ignores
  today.

## 6. Speed on a phone
- **Every frame:** YuNet (small).
- **Only once a face is steady:** MediaPipe blink.
- **Only once, on the best frame after the blinks:** SFace + anti-spoof.
- **Target:** under 2 seconds from the second blink to the card, on a mid-range phone
  (Snapdragon 6-series or similar).
- **On a slow phone:** blink frames drop to 10 a second, and the app warns once: "This phone is
  slow; attendance may take longer."

## 7. Signing and builds
- **A new release keystore** only for Face Desk, kept in `E:\others\sbm\keys\face_desk_mobile`.
  Never regenerated, the same rule as the school app's keystore.
- **APK name:** `face_desk-<version>-b<build>.apk`, without "arm64-v8a" in the name. It goes to
  `E:\others\sbm\deploy\face-desk-mobile\`.
- **Installed directly** (sideload) on the school's phone. Play Store is not part of this plan.

## 8. Tests
- **Unit:**
  - settings HMAC and tamper
  - API error mapping (401, 403 codes, 404 "ERP needs 1.45.0", 422, 423)
  - blink counter and pose limits, using the desktop's numbers
  - payload: 128 floats, photo under 200 000 characters, no staff id
- **Print parity:** the same test pictures as the desktop (`lena.jpg`, `messi5.jpg`).
  - Cosine between the phone's print and the desktop's print of the same picture ≥ 0.99.
  - This proves that a face registered on one app matches on the other.
- **Widget tests:** sign in → waiting → approved → Attendance, and the offline error card.
- **A fake ERP:** the desktop's `dev/fake_erp.py`, for flows without the live server.
- **On a real phone:** a real face, two blinks, a photo held up (refused), a stranger
  (refused), poor light, look-alike staff.

## 9. Steps and time

| Step | Days |
|---|---|
| Project, settings, API client, sign in, waiting, Today, settings screens | 1 |
| Camera + YuNet + SFace (`opencv_dart`), print parity with the desktop | 1 |
| MediaPipe blink (platform channel) + anti-spoof, Attendance screen | 1 |
| Register faces, kiosk behaviour, keystore, release APK | 0.5 |
| Tests on 2 real phones (one mid-range, one cheap) and tuning | 0.5–1 |
| **Total** | **about 4** |

## 10. Questions for the owner
1. **Look:** the desktop / web ERP look (sharp corners), or the school mobile app's rounded
   look? Suggested: the web ERP look, the same as desktop Face Desk.
2. **Default camera:** front, for staff to see themselves, or back, for a phone on a stand
   facing staff? Suggested: front, switchable in Settings.
3. **Kiosk lock** (screen pinning switch): wanted in v1? Suggested: yes.
4. **Phone or tablet:** which device will the school use? This only changes the layout
   sizes.

### Owner's answers (2026-12-16)
1. ~~The web ERP look~~. **Changed by the owner on 2026-12-16:** the layout and look of the current school mobile app (`school_mobile_app`). That means its theme (AppRadius, ErpColors, the Geist fonts), the bottom bar shell, the states and confirm sheets, and rounded cards with Pressable taps.
2. **Front camera** by default, switchable in Settings.
3. **The kiosk lock** is in v1.
4. **Phone and tablet alike:** the layout adapts to both. A tablet in landscape puts the camera
   and the result card side by side.

**APK:** arm64-v8a only, release-signed.

**App name: "Face Attendance"** (owner, 2026-12-16). This is the launcher label, the screens
and the APK file name `face_attendance-<ver>-b<n>.apk`. The package id, the repo, the keystore
folder and the `/face-desk` API keep the Face Desk name.

### Owner, 2026-12-16 (after 1.0.0)
- **No ERP address box in the app.** The address is set at build time in
  `config/server.json` (`API_BASE_URL`, `--dart-define-from-file`), the same as the school
  mobile app. The Change address / super admin flow is not in the Android app. Settings shows
  the address as information only.
- **The password box has an eye button** to show or hide what was typed.
