<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        /*
         | The public disk, without needing `php artisan storage:link`.
         |
         | The default URL is APP_URL.'/storage', which only resolves once that
         | symlink exists in public/. On this school's shared hosting there is
         | no shell to create it - and the subfolder .htaccess denies /storage
         | outright anyway, so even a symlink that existed would 403.
         |
         | So the URL points at a route that streams the file instead
         | (files.public). It works with the symlink and without it, which means
         | a deploy cannot half-work depending on whether somebody remembered a
         | command. Absolute, from APP_URL, because a root-relative "/…" would
         | resolve against the domain root rather than the subfolder.
         |
         | Nothing writes to this disk today - student and staff files go to the
         | private one and are streamed after an auth check (8.7). This is here
         | so that the first thing that does write to it works on the server.
         */
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/public-files',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    /*
    | Still declared, so `php artisan storage:link` does the right thing on a
    | host that allows it. Nothing depends on the link existing - see the note
    | on the public disk above.
    */
    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
