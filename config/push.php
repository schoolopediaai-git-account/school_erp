<?php

/*
| Push notifications to the phone app, through Firebase Cloud Messaging
| (HTTP v1). The service-account key file itself is read by
| kreait/laravel-firebase from FIREBASE_CREDENTIALS (config/firebase.php in
| the package); it never lives in the repository.
|
| `enabled` false (the default) means the app behaves exactly as before:
| notifications are saved for the bell and the app's list, and nothing is
| sent to Firebase. A school without the phone app leaves it off.
|
| `project_id` must match the `project_id` inside the key file. When the two
| differ nothing is sent and a warning is logged - a key from another
| Firebase project would otherwise fail on every message.
*/

return [

    'enabled' => (bool) env('PUSH_ENABLED', false),

    'project_id' => env('FIREBASE_PROJECT_ID'),

    // The Android notification channel the app creates at start-up.
    'android_channel' => 'erp_default',

];
