<?php

/*
|------------------------------------------------------------------------------
| Front controller for a subfolder install
|------------------------------------------------------------------------------
|
| WHERE THIS GOES
|   The project root, next to artisan and next to the root .htaccess. The real
|   one in public/index.php stays exactly where it is and is never reached.
|
| WHY IT EXISTS
|   The tidy arrangement is a document root pointed at public/. This host does
|   not give one for https://schoolopedia.ai.in/school-erp, so the whole project
|   sits in that folder and .htaccess sends every request here.
|
| WHY NOT JUST REWRITE INTO public/index.php
|   Laravel works out the URL the application lives at from the script that ran
|   it. Rewrite to public/index.php and Laravel decides the base is
|   /school-erp/public, so every route, redirect, asset and signed URL it prints
|   carries a /public it should not have. Running the front controller from the
|   folder the user actually asked for is what keeps those URLs right - it is
|   the whole reason this file is a copy rather than a rewrite target.
|
|   Nothing else changes: base_path() still comes from bootstrap/app.php, so
|   public_path() still resolves to <root>/public and the Vite manifest is read
|   from where it actually is.
|
| THE ONE DIFFERENCE FROM public/index.php
|   The three paths below lose their '/..' - this file is one level higher.
|
*/

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
