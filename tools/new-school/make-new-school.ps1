<#
  Builds a ready-to-upload School ERP package for a NEW school:

    E:\others\sbm\deploy\school-erp-new-<school>-<version>-<date>\
      school-erp\                     the production project (vendor, public/build, empty storage)
      database\school_erp_fresh.sql   a fresh database: no students, staff, fees or marks
      database\school_erp_fresh_chat.sql  the staff chat database's empty tables
      database\school_erp_fresh_smartclass.sql  the smart class database's empty tables
      database\school_erp_fresh_gallery.sql  the gallery database's empty tables
      env.template                    rename to .env on the server (has its own new APP_KEY)
      SETUP.md                        upload steps and the first login

  The fresh database holds only what does not depend on a school: roles and
  permissions, lookup lists, boards, districts, the Tally chart of accounts,
  default grade scales and document rules, and the screen wording. Plus one
  school row (the name you give) and its current April-March session.

  No login: the first administrator is made when the school uploads its
  licence file, with the login email and password the License Admin shows on
  the client (step 4). That only happens while the database has no users.

  It is built in a throw-away database on the local MariaDB (XAMPP_82), dumped,
  and the throw-away database is dropped. The dev database school_erp is never
  touched.

  Staff chat keeps its messages in a second database, <main database>_chat
  (docs/design/staff-chat-plan.md 4). The build makes a throw-away one beside
  the main one (CHAT_DB_DATABASE pointed at it, so the chat migrations never
  reach the dev chat database), dumps its empty tables and drops it too.
  Smart class (E-library) does the same with <main database>_smartclass
  (docs/design/smart-class-elibrary-plan.md 5, SMARTCLASS_DB_DATABASE),
  and Gallery with <main database>_gallery (docs/design/gallery-plan.md 2,
  GALLERY_DB_DATABASE).

  Run it through new-school.bat in the project root, or:
    powershell -ExecutionPolicy Bypass -File tools\new-school\make-new-school.ps1 -SchoolName "ABC Public School"
#>
param(
    [Parameter(Mandatory = $true)][string]$SchoolName,
    [string]$AppUrl = 'https://your-school-domain.com',
    [string]$DeployRoot = 'E:\others\sbm\deploy',
    [string]$MariaDbBin = 'D:\XAMPP_82\mysql\bin',
    [switch]$SkipBuild
)

$ErrorActionPreference = 'Stop'
$utf8 = New-Object System.Text.UTF8Encoding($false)

function Step($text) { Write-Host ''; Write-Host "==> $text" -ForegroundColor Cyan }
function Fail($text) { Write-Host ''; Write-Host "FAILED: $text" -ForegroundColor Red; exit 1 }
function Run($exe, [string[]]$arguments) {
    & $exe @arguments
    if ($LASTEXITCODE -ne 0) { Fail "$exe $($arguments -join ' ') (exit $LASTEXITCODE)" }
}

$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $repo

# ---------------------------------------------------------------- checks ----
Step 'Checking the machine'

if (Test-Path (Join-Path $repo 'bootstrap\cache\config.php')) {
    Fail 'bootstrap\cache\config.php exists - the config is cached, so DB_DATABASE could not be redirected and the dev database would be migrated. Run "php artisan config:clear" first.'
}
$mariadb = Join-Path $MariaDbBin 'mariadb.exe'
$dump = Join-Path $MariaDbBin 'mariadb-dump.exe'
if (-not (Test-Path $mariadb) -or -not (Test-Path $dump)) { Fail "mariadb.exe / mariadb-dump.exe not found in $MariaDbBin" }

# The connection details of the local server, read from .env.
$envLines = Get-Content (Join-Path $repo '.env')
function EnvValue($name, $default) {
    $line = $envLines | Where-Object { $_ -match "^$name=" } | Select-Object -First 1
    if (-not $line) { return $default }
    return ($line -replace "^$name=", '').Trim().Trim('"')
}
$dbHost = EnvValue 'DB_HOST' '127.0.0.1'
$dbPort = EnvValue 'DB_PORT' '3306'
$dbUser = EnvValue 'DB_USERNAME' 'root'
$dbPass = EnvValue 'DB_PASSWORD' ''
$devDb = EnvValue 'DB_DATABASE' 'school_erp'
$devChatDb = EnvValue 'CHAT_DB_DATABASE' ''
$devScDb = EnvValue 'SMARTCLASS_DB_DATABASE' ''
$devGalDb = EnvValue 'GALLERY_DB_DATABASE' ''

$conn = @("--host=$dbHost", "--port=$dbPort", "--user=$dbUser")
if ($dbPass -ne '') { $conn += "--password=$dbPass" }

& $mariadb @conn -e 'SELECT 1' *> $null
if ($LASTEXITCODE -ne 0) { Fail "Cannot reach MariaDB on ${dbHost}:${dbPort}. Start D:\XAMPP_82 mysqld first." }

$version = (Get-Content (Join-Path $repo 'VERSION') -Raw).Trim()
$date = Get-Date -Format 'yyyy-MM-dd'
$slug = ($SchoolName.ToLower() -replace '[^a-z0-9]+', '-').Trim('-')
if ($slug.Length -gt 40) { $slug = $slug.Substring(0, 40).Trim('-') }
if ($slug -eq '') { $slug = 'school' }

$out = Join-Path $DeployRoot "school-erp-new-$slug-$version-$date"
$n = 2
while (Test-Path $out) { $out = Join-Path $DeployRoot "school-erp-new-$slug-$version-$date-$n"; $n++ }

Write-Host "School      : $SchoolName"
Write-Host "Version     : $version"
Write-Host "Output      : $out"

# ------------------------------------------------------- fresh database ----
$scratch = 'school_erp_newschool_' + (Get-Date -Format 'yyyyMMddHHmmss')
$scratchChat = "${scratch}_chat"
if ($scratch -eq $devDb) { Fail 'scratch database name clashes with the dev database' }
if ($scratchChat -eq $devChatDb -or $scratchChat -eq $devDb) { Fail 'scratch chat database name clashes with a dev database' }
$scratchSc = "${scratch}_smartclass"
if ($scratchSc -eq $devScDb -or $scratchSc -eq $devDb -or $scratchSc -eq $devChatDb) { Fail 'scratch smart class database name clashes with a dev database' }
$scratchGal = "${scratch}_gallery"
if ($scratchGal -eq $devGalDb -or $scratchGal -eq $devDb -or $scratchGal -eq $devChatDb -or $scratchGal -eq $devScDb) { Fail 'scratch gallery database name clashes with a dev database' }

Step "Building the fresh database in throw-away databases $scratch, $scratchChat, $scratchSc and $scratchGal"
Run $mariadb ($conn + @('-e', "CREATE DATABASE ``$scratch`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))

# Process variables win over .env (its values never overwrite them), so these
# point both connections at the scratch databases on the same server.
$env:DB_DATABASE = $scratch
$env:CHAT_DB_DATABASE = $scratchChat
$env:CHAT_DB_HOST = $dbHost
$env:CHAT_DB_PORT = $dbPort
$env:CHAT_DB_USERNAME = $dbUser
$env:SMARTCLASS_DB_DATABASE = $scratchSc
$env:SMARTCLASS_DB_HOST = $dbHost
$env:SMARTCLASS_DB_PORT = $dbPort
$env:SMARTCLASS_DB_USERNAME = $dbUser
$env:GALLERY_DB_DATABASE = $scratchGal
$env:GALLERY_DB_HOST = $dbHost
$env:GALLERY_DB_PORT = $dbPort
$env:GALLERY_DB_USERNAME = $dbUser
try {
    Run $mariadb ($conn + @('-e', "CREATE DATABASE ``$scratchChat`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))
    Run $mariadb ($conn + @('-e', "CREATE DATABASE ``$scratchSc`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))
    Run $mariadb ($conn + @('-e', "CREATE DATABASE ``$scratchGal`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))

    # Make sure artisan really talks to the scratch databases before migrating.
    $seen = (& php artisan tinker --execute="echo DB::connection()->getDatabaseName(), '|', DB::connection('chat')->getDatabaseName(), '|', DB::connection('smartclass')->getDatabaseName(), '|', DB::connection('gallery')->getDatabaseName();" 2>$null | Out-String).Trim()
    if ($seen -notmatch ('(^|\s)' + [regex]::Escape("$scratch|$scratchChat|$scratchSc|$scratchGal") + '($|\s)')) { Fail "artisan is connected to '$seen', not $scratch|$scratchChat|$scratchSc|$scratchGal - stopping before anything is migrated." }

    # Pass 1: up to the schools table, so the school exists before the
    # migrations that lay defaults down for every school.
    $all = Get-ChildItem (Join-Path $repo 'database\migrations') -Filter '*.php' | Sort-Object Name
    $first = @()
    foreach ($m in $all) {
        $first += $m.FullName
        if ($m.Name -like '*_create_core_and_student_tables.php') { break }
    }
    $pathArgs = @('artisan', 'migrate', '--force', '--realpath')
    foreach ($p in $first) { $pathArgs += "--path=$p" }
    Run 'php' $pathArgs

    Run 'php' @('tools\new-school\seed-school.php', $SchoolName)

    # Pass 2: everything else. Migrating also runs content:scan (the screen wording).
    Run 'php' @('artisan', 'migrate', '--force')
    Run 'php' @('artisan', 'accounts:install')

    # Nothing from this machine's run belongs in the school's database.
    foreach ($t in @('cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'personal_access_tokens')) {
        & $mariadb @conn $scratch -e "TRUNCATE TABLE ``$t``" 2>$null
    }

    Step 'Checking the fresh database'
    # No users: the licence file makes the first administrator (super_admin) only on an empty install.
    $q = "SELECT (SELECT COUNT(*) FROM schools) s, (SELECT COUNT(*) FROM users) u, (SELECT COUNT(*) FROM students) st, (SELECT COUNT(*) FROM staff) sf, (SELECT COUNT(*) FROM roles) r, (SELECT COUNT(*) FROM lookups) l, (SELECT COUNT(*) FROM migrations) m, (SELECT COUNT(*) FROM roles WHERE code = 'super_admin') sa"
    $row = (& $mariadb @conn $scratch -N -B -e $q | Out-String).Trim() -split "\s+"
    Write-Host "schools=$($row[0]) users=$($row[1]) students=$($row[2]) staff=$($row[3]) roles=$($row[4]) lookups=$($row[5]) migrations=$($row[6]) super_admin=$($row[7])"
    if ($row[0] -ne '1' -or $row[1] -ne '0' -or $row[2] -ne '0' -or $row[3] -ne '0' -or [int]$row[4] -lt 1 -or [int]$row[5] -lt 1 -or $row[7] -ne '1') {
        Fail 'the fresh database does not look right (expected 1 school, 0 users, 0 students, 0 staff, the super_admin role).'
    }
    # The chat, smart class and gallery migrations (database\migrations\chat,
    # database\migrations\smartclass, database\migrations\gallery) are logged
    # in the main database's migrations table too: a plain `php artisan
    # migrate` runs them.
    $chatMigrations = @(Get-ChildItem (Join-Path $repo 'database\migrations\chat') -Filter '*.php')
    $scMigrations = @(Get-ChildItem (Join-Path $repo 'database\migrations\smartclass') -Filter '*.php')
    $galMigrations = @(Get-ChildItem (Join-Path $repo 'database\migrations\gallery') -Filter '*.php')
    $pending = $all.Count + $chatMigrations.Count + $scMigrations.Count + $galMigrations.Count - [int]$row[6]
    if ($pending -ne 0) { Fail "$pending migration(s) did not run." }

    # Every chat table is in the chat database, none in the main one.
    $q = "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratchChat' AND table_name LIKE 'chat\_%') c, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratch' AND table_name IN ('chat_conversations', 'chat_members', 'chat_messages', 'chat_files', 'chat_read_marks', 'chat_events', 'chat_hidden_messages', 'chat_delivery_marks')) m"
    $row = (& $mariadb @conn -N -B -e $q | Out-String).Trim() -split "\s+"
    Write-Host "chat tables: $scratchChat=$($row[0]) $scratch=$($row[1])"
    if ($row[0] -ne "$($chatMigrations.Count)" -or $row[1] -ne '0') { Fail "the chat database should hold $($chatMigrations.Count) chat_ tables and the main one none." }

    # Every smart class table (sc_...) is in the smart class database, none in the main one.
    # Since 1.26.0 (plan 3.3) the smart class migrations are more than its tables
    # (sc_subject_classes was made and dropped again), so the tables are named here.
    $scTables = @('sc_classes', 'sc_subjects', 'sc_chapters', 'sc_topics', 'sc_documents', 'sc_document_opens', 'sc_document_pages', 'sc_document_contents', 'sc_games', 'sc_game_plays')
    $scList = ($scTables | ForEach-Object { "'$_'" }) -join ', '
    $q = "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratchSc' AND table_name IN ($scList)) c, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratchSc' AND table_name LIKE 'sc\_%') a, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratch' AND table_name LIKE 'sc\_%') m"
    $row = (& $mariadb @conn -N -B -e $q | Out-String).Trim() -split "\s+"
    Write-Host "smart class tables: $scratchSc=$($row[0]) of $($scTables.Count) (all sc_: $($row[1])) $scratch=$($row[2])"
    if ($row[0] -ne "$($scTables.Count)" -or $row[1] -ne "$($scTables.Count)" -or $row[2] -ne '0') { Fail "the smart class database should hold exactly the $($scTables.Count) sc_ tables ($($scTables -join ', ')) and the main one none." }

    # Every gallery table is in the gallery database, none in the main one.
    $galTables = @('gallery_posts', 'gallery_media', 'gallery_saves')
    $galList = ($galTables | ForEach-Object { "'$_'" }) -join ', '
    $q = "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratchGal' AND table_name IN ($galList)) c, (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$scratch' AND table_name IN ($galList)) m"
    $row = (& $mariadb @conn -N -B -e $q | Out-String).Trim() -split "\s+"
    Write-Host "gallery tables: $scratchGal=$($row[0]) of $($galTables.Count) $scratch=$($row[1])"
    if ($row[0] -ne "$($galTables.Count)" -or $row[1] -ne '0') { Fail "the gallery database should hold the $($galTables.Count) gallery_ tables ($($galTables -join ', ')) and the main one none." }

    New-Item -ItemType Directory -Force (Join-Path $out 'database') | Out-Null
    $sqlFile = Join-Path $out 'database\school_erp_fresh.sql'
    # --skip-routines: mysql.proc is corrupt on XAMPP_82.
    Run $dump ($conn + @('--skip-routines', '--single-transaction', '--default-character-set=utf8mb4', "--result-file=$sqlFile", $scratch))
    $chatSqlFile = Join-Path $out 'database\school_erp_fresh_chat.sql'
    Run $dump ($conn + @('--skip-routines', '--single-transaction', '--default-character-set=utf8mb4', "--result-file=$chatSqlFile", $scratchChat))
    $scSqlFile = Join-Path $out 'database\school_erp_fresh_smartclass.sql'
    Run $dump ($conn + @('--skip-routines', '--single-transaction', '--default-character-set=utf8mb4', "--result-file=$scSqlFile", $scratchSc))
    $galSqlFile = Join-Path $out 'database\school_erp_fresh_gallery.sql'
    Run $dump ($conn + @('--skip-routines', '--single-transaction', '--default-character-set=utf8mb4', "--result-file=$galSqlFile", $scratchGal))
}
finally {
    Remove-Item Env:\DB_DATABASE, Env:\CHAT_DB_DATABASE, Env:\CHAT_DB_HOST, Env:\CHAT_DB_PORT, Env:\CHAT_DB_USERNAME -ErrorAction SilentlyContinue
    Remove-Item Env:\SMARTCLASS_DB_DATABASE, Env:\SMARTCLASS_DB_HOST, Env:\SMARTCLASS_DB_PORT, Env:\SMARTCLASS_DB_USERNAME -ErrorAction SilentlyContinue
    Remove-Item Env:\GALLERY_DB_DATABASE, Env:\GALLERY_DB_HOST, Env:\GALLERY_DB_PORT, Env:\GALLERY_DB_USERNAME -ErrorAction SilentlyContinue
    & $mariadb @conn -e "DROP DATABASE IF EXISTS ``$scratch``" 2>$null
    & $mariadb @conn -e "DROP DATABASE IF EXISTS ``$scratchChat``" 2>$null
    & $mariadb @conn -e "DROP DATABASE IF EXISTS ``$scratchSc``" 2>$null
    & $mariadb @conn -e "DROP DATABASE IF EXISTS ``$scratchGal``" 2>$null
}

# --------------------------------------------------------- the project ----
if (-not $SkipBuild) {
    Step 'Building styles and scripts (npm run build)'
    Run 'npm.cmd' @('run', 'build')
}
if (-not (Test-Path (Join-Path $repo 'public\build\manifest.json'))) { Fail 'public\build is missing - run npm run build.' }

Step 'Copying the project'
$app = Join-Path $out 'school-erp'
$xd = @('.git', 'node_modules', 'tests', 'vendor', 'storage', '.claude', 'design', 'presentation', 'docs', 'tools') |
    ForEach-Object { Join-Path $repo $_ }
$xd += Join-Path $repo 'bootstrap\cache'
$xf = @('.env', '.env.example', '.env.production', '.env.dusk.local', '.env.dusk.local.example', 'phpunit.xml', 'phpunit.dusk.xml',
        'start.bat', 'stop.bat', 'new-school.bat', 'package.json', 'package-lock.json', 'vite.config.js', '.editorconfig', '.gitattributes', '.gitignore',
        'HYPERFRAMES_INSTALL.md', 'LIBRARY_PLAN.md', 'LIBRARY_TASKS.md', 'MOBILE_APP.md', 'PROJECT.md', 'PROJECT_PLAN.md', 'README.md',
        'SETUP.md', 'TASKS.md', 'WEBSITE_PLAN.md') | ForEach-Object { Join-Path $repo $_ }
$xf += Join-Path $repo 'public\hot'
$xf += Join-Path $repo 'public\storage'

& robocopy $repo $app /E /NFL /NDL /NJH /NJS /NP /XD @xd /XF @xf | Out-Null
if ($LASTEXITCODE -ge 8) { Fail "robocopy failed (exit $LASTEXITCODE)" }

# The chatbot answers from docs/help, in English only - the Hinglish translations stay behind.
& robocopy (Join-Path $repo 'docs\help') (Join-Path $app 'docs\help') /E /XD hinglish /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { Fail "robocopy docs\help failed (exit $LASTEXITCODE)" }

# Empty storage and bootstrap/cache skeletons, with their .gitignore files.
foreach ($d in @('storage\app\private', 'storage\app\public', 'storage\framework\cache\data', 'storage\framework\sessions',
                 'storage\framework\testing', 'storage\framework\views', 'storage\logs', 'bootstrap\cache')) {
    New-Item -ItemType Directory -Force (Join-Path $app $d) | Out-Null
}
Get-ChildItem (Join-Path $repo 'storage') -Recurse -Force -Filter '.gitignore' | ForEach-Object {
    Copy-Item $_.FullName (Join-Path $app $_.FullName.Substring($repo.Length + 1)) -Force
}
[IO.File]::WriteAllText((Join-Path $app 'bootstrap\cache\.gitignore'), "*`n!.gitignore`n", $utf8)

Step 'Installing the production vendor (composer install --no-dev)'
Push-Location $app
try {
    Run 'composer.bat' @('install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-scripts', '--no-progress')

    # Fresh package manifest for the production package list.
    $env:APP_ENV = 'production'
    $env:APP_KEY = 'base64:' + [Convert]::ToBase64String((1..32 | ForEach-Object { [byte](Get-Random -Maximum 256) }))
    try { Run 'php' @('artisan', 'package:discover') }
    finally { Remove-Item Env:\APP_ENV, Env:\APP_KEY -ErrorAction SilentlyContinue }
}
finally { Pop-Location }

# The licence package is installed into vendor; its sources stay home.
Remove-Item (Join-Path $app 'packages') -Recurse -Force
Get-ChildItem (Join-Path $app 'storage\logs') -Filter '*.log' | Remove-Item -Force
Get-ChildItem (Join-Path $app 'storage\framework\views') -Filter '*.php' | Remove-Item -Force

if (-not (Test-Path (Join-Path $app 'vendor\insidedigit\erp-licence'))) { Fail 'vendor\insidedigit\erp-licence is missing.' }
if (Test-Path (Join-Path $app 'vendor\pestphp')) { Fail 'dev packages ended up in vendor.' }

# ------------------------------------------------------- env + setup ----
Step 'Writing env.template and SETUP.md'
$appKey = 'base64:' + [Convert]::ToBase64String((1..32 | ForEach-Object { [byte](Get-Random -Maximum 256) }))
$mailDomain = ([Uri]$AppUrl).Host -replace '^www\.', ''

$envTemplate = @"
# $SchoolName - School ERP $version
# Rename this file to .env on the server and fill in the DB_ lines.
# Keep a copy of APP_KEY somewhere safe: changing it logs everybody out and
# breaks every signed link.

APP_NAME="School ERP"
APP_ENV=production
APP_KEY=$appKey
APP_DEBUG=false
APP_URL=$AppUrl

APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US
APP_TIMEZONE=UTC
APP_MAINTENANCE_DRIVER=file

BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DAILY_DAYS=14
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=
DB_USERNAME=
DB_PASSWORD=""

# Staff chat's own database: the main database's name + _chat (e.g.
# abcschool_erp_chat). A CHAT_DB_ line left empty takes the DB_ value above,
# so fill only the ones that differ. One-database host: put DB_DATABASE's
# name here and import the chat SQL into the main database.
CHAT_DB_DATABASE=
CHAT_DB_HOST=
CHAT_DB_PORT=
CHAT_DB_USERNAME=
CHAT_DB_PASSWORD=

# Smart class (E-library)'s own database: the main database's name +
# _smartclass (e.g. abcschool_erp_smartclass). A SMARTCLASS_DB_ line left
# empty takes the DB_ value above. One-database host: put DB_DATABASE's name
# here and import the smart class SQL into the main database.
SMARTCLASS_DB_DATABASE=
SMARTCLASS_DB_HOST=
SMARTCLASS_DB_PORT=
SMARTCLASS_DB_USERNAME=
SMARTCLASS_DB_PASSWORD=

# Gallery's own database: the main database's name + _gallery (e.g.
# abcschool_erp_gallery). A GALLERY_DB_ line left empty takes the DB_ value
# above. One-database host: leave it empty and import the gallery SQL into
# the main database.
GALLERY_DB_DATABASE=
GALLERY_DB_HOST=
GALLERY_DB_PORT=
GALLERY_DB_USERNAME=
GALLERY_DB_PASSWORD=

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax

CACHE_STORE=database
QUEUE_CONNECTION=database
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local

MAIL_MAILER=log
MAIL_SCHEME=smtp
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="no-reply@$mailDomain"
MAIL_FROM_NAME="`${APP_NAME}"

VITE_APP_NAME="`${APP_NAME}"
"@
[IO.File]::WriteAllText((Join-Path $out 'env.template'), $envTemplate, $utf8)

$setup = @"
# $SchoolName - new School ERP install

Version **$version**, built $date.

## What is in this folder

| Path | What it is |
|---|---|
| ``school-erp/`` | The whole application, ready to upload (production vendor, built styles, empty storage) |
| ``database/school_erp_fresh.sql`` | A fresh database: roles, permissions, lists, boards, districts, chart of accounts, grade scales, screen wording. **No** students, staff, fees, marks or other school records |
| ``database/school_erp_fresh_chat.sql`` | Staff chat's database: its empty tables (messages, groups, files list) |
| ``database/school_erp_fresh_smartclass.sql`` | Smart class (E-library)'s database: its empty tables (E-library classes, subjects, chapters, topics, PDFs list) |
| ``database/school_erp_fresh_gallery.sql`` | Gallery's database: its empty tables (posts, photos and videos list, saves) |
| ``env.template`` | Rename to ``.env`` inside ``school-erp/`` on the server. It already has its own new ``APP_KEY`` |

## Steps

1. Create an empty MySQL/MariaDB database on the server (utf8mb4, ``utf8mb4_unicode_ci``).
2. Import ``database/school_erp_fresh.sql`` into it.
3. Create a second empty database for staff chat, named like the first plus ``_chat``, and give the same database
   user all rights on it. Import ``database/school_erp_fresh_chat.sql`` into it.
   (If the host allows only one database, import it into the first one instead.)
   Do the same for Smart class: a third empty database named like the first plus ``_smartclass``, same user, all
   rights; import ``database/school_erp_fresh_smartclass.sql`` into it (one-database host: into the first one).
   And for Gallery: a fourth empty database named like the first plus ``_gallery``, same user, all rights; import
   ``database/school_erp_fresh_gallery.sql`` into it (one-database host: into the first one).
4. Upload ``school-erp/`` to the site folder (for a subfolder install the root ``index.php`` and ``.htaccess`` are already there).
5. Copy ``env.template`` to ``school-erp/.env`` and fill in ``APP_URL`` (now ``$AppUrl``), the ``DB_`` lines and
   ``CHAT_DB_DATABASE`` (the chat database's name), ``SMARTCLASS_DB_DATABASE`` (the smart class database's name)
   and ``GALLERY_DB_DATABASE`` (the gallery database's name).
6. Make ``storage/`` and ``bootstrap/cache/`` writable by PHP (E-library PDFs go to ``storage/app/private/smartclass/``,
   Gallery photos to ``storage/app/public/gallery/``).
   For E-library uploads set PHP ``upload_max_filesize`` and ``post_max_size`` to at least ``20M`` in the host's PHP settings.
7. If the host has a shell: ``php artisan migrate --force`` (should say *Nothing to migrate*), then ``php artisan config:cache``, ``route:cache``, ``view:cache``.
8. Put **all four** databases in the school's backup.
9. Cron (optional): ``* * * * * cd /path/to/school-erp && php artisan schedule:run >> /dev/null 2>&1``

## Licence

This is a new domain, so it needs its own licence:

1. Create the client in the License Admin (https://license-erp.schoolopedia.ai.in) with the school's own email.
   The License Admin gives the Access ID and Access code.
2. Open the site, sign in on the licence page with them and copy the encrypted key.
3. Generate the licence file for that key in the License Admin and upload it on the licence page.

Until then every page shows the licence page.

Smart class (E-library) stays off until ``smart_class`` and ``smart_elibrary`` are ticked on the school's client in
the License Admin. Gallery stays off until ``gallery`` is ticked there.

## First login

The database has **no login**. Uploading the licence file creates the first one, the super admin. It uses the
**login email and password shown in the License Admin** for this client (step 4, "ERP login for the school").
"Email licence file & login" sends both to the school.

The login is created only while the database has no users, so upload the licence file before anything else.

Change the password after the first login, then fill in the school's details
(Settings -> School: name, board, address, logo), classes and sections, and the staff.

The current session is set to April-March of this year; change it under Academic sessions if needed.
"@
[IO.File]::WriteAllText((Join-Path $out 'SETUP.md'), $setup, $utf8)

Step 'Done'
Write-Host "Package : $out" -ForegroundColor Green
Write-Host "Login   : made by the licence file (License Admin -> client -> step 4)" -ForegroundColor Green
