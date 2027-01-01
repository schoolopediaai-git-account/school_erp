<?php

use App\Support\License\LicenseModules;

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

    // Licence modules taken out of the ERP for now (owner, 2026-12-30: the
    // whole of Smart class - E-library, Games and Quiz). Off for every school whatever its licence says: no menu, page,
    // API, tick box, chatbot answer or line on Settings -> Licence. Their code,
    // tables and stored ticks stay, so taking a code out of this list brings
    // the module back. Read it through LicenseModules::withdrawn().
    'withdrawn_modules' => LicenseModules::WITHDRAWN,
];
