<?php

/*
| School-ERP settings that are not a school's own data and are not a
| framework setting. One place, so a value the office may want changed later
| is changed here (or in .env) and nowhere else.
*/
return [
    // The password every automatic staff login starts with: when a member of
    // staff is added or imported, and on Staff -> Staff logins ("Make
    // logins", "Reset password"); and a parent's login on Parents -> Login
    // access. A login holding it must choose a new one
    // at its next sign-in (users.must_change_password), so it is only ever a
    // first key, never a lasting one. Read it through DefaultPassword.
    'default_staff_password' => env('ERP_DEFAULT_STAFF_PASSWORD', 'Password@123'),
];
