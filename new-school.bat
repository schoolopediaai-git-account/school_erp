@echo off
rem School ERP - build a ready-to-upload package for a NEW school:
rem the production project + a fresh database (no students, staff, fees or
rem marks) + the staff chat, smart class and gallery databases' empty tables
rem + env.template + SETUP.md,
rem in E:\others\sbm\deploy\school-erp-new-...
rem Needs the local MariaDB (D:\XAMPP_82) running. The dev database is not touched.

cd /d "%~dp0"

echo.
echo  New school package
echo  ------------------
set "SCHOOL="
set /p "SCHOOL=School name (e.g. ABC Public School): "
if "%SCHOOL%"=="" (
    echo School name is required.
    pause
    exit /b 1
)
rem No admin login here: uploading the licence file makes it, with the email
rem and password the License Admin shows on the client.
set "URL=https://your-school-domain.com"
set /p "URL=Site address, e.g. https://abcschool.in [can fill later in .env]: "

powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\new-school\make-new-school.ps1" -SchoolName "%SCHOOL%" -AppUrl "%URL%"

echo.
pause
