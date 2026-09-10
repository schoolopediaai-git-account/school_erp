<?php

return [
    /*
    | Student and staff documents are a minor's data. They live on a private
    | disk and are reached only through short-lived signed links (8.7).
    */
    'disk' => env('UPLOAD_DISK', 'local'),

    /*
    | Images are re-encoded to WebP until they are at least this much smaller
    | than the file that was uploaded.
    */
    'reduction' => 0.25,

    'max_size_kb' => [
        'photo' => 4096,
        'document' => 8192,
    ],

    /*
    | Accepted on the way in. The handler still sniffs the bytes - this list
    | only shortens the round trip for an obviously wrong file.
    */
    'accept' => [
        'photo' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif'],
        'document' => ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
    ],
];
