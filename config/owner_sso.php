<?php

/*
| One-click sign-in from the Owner Portal (POST /sso/owner).
|
| The portal signs a short-lived token with this school's own Ed25519 secret
| key; the ERP checks it with the matching public key below - the base64 the
| portal shows for this school. Only the public key is ever here, so a copy of
| this .env cannot mint a sign-in.
|
| Empty, missing or not a valid 32-byte key means the feature is off: the
| address answers 404, as if it did not exist.
*/

return [

    'public_key' => env('OWNER_SSO_PUBLIC_KEY'),

];
