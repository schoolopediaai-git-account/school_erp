<#
  Builds an empty School ERP database for one school whose data will come
  from an old Infix ERP dump (tools\infix-import\README.md):

    <Database>            the main database: every migration, roles, lookups,
                          the Tally chart of accounts, one school, no users
    <Database>_chat       staff chat tables
    <Database>_smartclass E-library tables
    <Database>_gallery    gallery tables

  Same steps as tools\new-school\make-new-school.ps1, but the databases are
  kept (not dumped and dropped). It refuses when <Database> already exists, so
  a dev database is never migrated over.

    powershell -ExecutionPolicy Bypass -File tools\infix-import\make-target-db.ps1 -Database sophia_db -SchoolName "Sophia Girls Sr. Sec. School"
#>
param(
    [Parameter(Mandatory = $true)][string]$Database,
    [Parameter(Mandatory = $true)][string]$SchoolName,
    [string]$MariaDbBin = 'D:\XAMPP_82\mysql\bin'
)

$ErrorActionPreference = 'Stop'

function Step($text) { Write-Host ''; Write-Host "==> $text" -ForegroundColor Cyan }
function Fail($text) { Write-Host ''; Write-Host "FAILED: $text" -ForegroundColor Red; exit 1 }
function Run($exe, [string[]]$arguments) {
    & $exe @arguments
    if ($LASTEXITCODE -ne 0) { Fail "$exe $($arguments -join ' ') (exit $LASTEXITCODE)" }
}

$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $repo

if (Test-Path (Join-Path $repo 'bootstrap\cache\config.php')) {
    Fail 'bootstrap\cache\config.php exists - run "php artisan config:clear" first.'
}
if ($Database -notmatch '^[a-z0-9_]+$') { Fail 'Database name: lowercase letters, digits and _ only.' }

$mariadb = Join-Path $MariaDbBin 'mariadb.exe'
$conn = @('--host=127.0.0.1', '--port=3306', '--user=root')

$dbs = @($Database, "${Database}_chat", "${Database}_smartclass", "${Database}_gallery")
foreach ($db in $dbs) {
    $found = (& $mariadb @conn -N -B -e "SHOW DATABASES LIKE '$db'" | Out-String).Trim()
    if ($found -ne '') { Fail "Database $db already exists - drop it yourself first if it is a throw-away one." }
}

Step "Creating $($dbs -join ', ')"
foreach ($db in $dbs) {
    Run $mariadb ($conn + @('-e', "CREATE DATABASE ``$db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))
}

$env:DB_DATABASE = $Database
$env:CHAT_DB_DATABASE = "${Database}_chat"
$env:SMARTCLASS_DB_DATABASE = "${Database}_smartclass"
$env:GALLERY_DB_DATABASE = "${Database}_gallery"

$seen = (& php artisan tinker --execute="echo DB::connection()->getDatabaseName(), '|', DB::connection('chat')->getDatabaseName(), '|', DB::connection('smartclass')->getDatabaseName(), '|', DB::connection('gallery')->getDatabaseName();" 2>$null | Out-String).Trim()
if ($seen -notmatch [regex]::Escape(($dbs -join '|'))) { Fail "artisan is connected to '$seen', not $($dbs -join '|') - stopping." }

Step 'Migrating (pass 1: up to the schools table)'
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

Step 'Migrating (pass 2: everything else)'
Run 'php' @('artisan', 'migrate', '--force')
Run 'php' @('artisan', 'accounts:install')

foreach ($t in @('cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs')) {
    & $mariadb @conn $Database -e "TRUNCATE TABLE ``$t``" 2>$null
}

Step "Done: $Database is ready for tools\infix-import"
