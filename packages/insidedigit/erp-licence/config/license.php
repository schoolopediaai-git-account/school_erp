<?php

/*
| Wiring only, merged as config('license') for the package's own use.
|
| Nothing about the licence itself lives here, and nothing here reads the
| environment: the public key, the grace period, the timeouts, the storage
| directory, the calendar and the support contact are constants of
| Insidedigit\ErpLicence\License, and the licence server is only ever the
| one the uploaded licence file names (`server_url`). The licence is
| enforced everywhere - there is no switch.
*/

return [

    // The sign-in form's field a refused sign-in is reported on.
    'login_field' => 'email',

    // Public pages that belong to a module: with the module off they answer
    // 404, as if the school never had them. module code => route name patterns.
    'module_routes' => [
        'admissions' => ['admission.*'],
    ],

];
