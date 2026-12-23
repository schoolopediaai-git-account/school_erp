@echo off
rem School ERP - stop what start.bat started: the server on port 8001,
rem the queue worker and the local licence server (License Admin, port
rem 8002). Closes their windows by title, then frees both ports in case
rem a server was started some other way.

cd /d "%~dp0"

taskkill /FI "WINDOWTITLE eq School ERP - server*" /T /F >nul 2>&1
taskkill /FI "WINDOWTITLE eq School ERP - queue*" /T /F >nul 2>&1

rem Anything still listening on 8001 (php artisan serve started by hand).
for /f "tokens=5" %%p in ('netstat -ano ^| findstr /R /C:":8001 .*LISTENING"') do (
    taskkill /PID %%p /T /F >nul 2>&1
)

rem The licence server, also when its own start.bat started it.
taskkill /FI "WINDOWTITLE eq License Admin - server*" /T /F >nul 2>&1
for /f "tokens=5" %%p in ('netstat -ano ^| findstr /R /C:":8002 .*LISTENING"') do (
    taskkill /PID %%p /T /F >nul 2>&1
)

rem Let a queue worker started by hand finish its current job and stop.
php artisan queue:restart >nul 2>&1

echo School ERP and licence server stopped (ports 8001 and 8002 are free).
timeout /t 2 >nul
