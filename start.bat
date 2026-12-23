@echo off
rem School ERP - start the local server on http://127.0.0.1:8001
rem (8000 is deliberately not used) and the queue worker that reads
rem scanned admission forms. Each runs in its own titled window, which
rem stop.bat closes. Run stop.bat first if it is already running.
rem It also starts the local licence server (License Admin, port 8002)
rem from the folder next to this one; stop.bat closes that too.

cd /d "%~dp0"

rem Licence server first, even when the ERP is already running: the local
rem licence is blocked if the server does not answer for 72 hours.
if not exist "%~dp0..\license_admin\artisan" goto licence_done
netstat -ano | findstr /R /C:":8002 .*LISTENING" >nul
if %errorlevel%==0 goto licence_check
echo Starting the licence server on http://127.0.0.1:8002
start "License Admin - server" /D "%~dp0..\license_admin" /min cmd /k php artisan serve --host=127.0.0.1 --port=8002
:licence_check
rem A server that has just started can be slow to answer, so try 10 times.
echo Checking the licence...
set LICENCE_TRIES=0
:licence_try
call php artisan license:check >nul 2>&1
if not errorlevel 1 goto licence_ok
set /a LICENCE_TRIES+=1
if %LICENCE_TRIES% geq 10 goto licence_failed
ping -n 3 127.0.0.1 >nul
goto licence_try
:licence_failed
echo WARNING: licence check failed. Run "php artisan license:check" to see why.
goto licence_done
:licence_ok
echo Licence is active.
:licence_done

rem Already running? Say so rather than start a second copy.
netstat -ano | findstr /R /C:":8001 .*LISTENING" >nul
if %errorlevel%==0 (
    echo School ERP is already running on http://127.0.0.1:8001
    echo Run stop.bat first if you want to restart it.
    pause
    exit /b 0
)

rem Styles and scripts are pre-built; build them once if missing.
if not exist "public\build\manifest.json" (
    echo Building styles and scripts for the first time...
    call npm run build
)

start "School ERP - server" /min cmd /k php artisan serve --host=127.0.0.1 --port=8001
start "School ERP - queue" /min cmd /k php artisan queue:work --tries=3 --timeout=0

echo.
echo School ERP is starting on http://127.0.0.1:8001
echo Two minimised windows run the server and the queue. Use stop.bat to close them.
timeout /t 3 >nul
start "" http://127.0.0.1:8001
