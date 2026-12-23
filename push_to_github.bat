@echo off
setlocal EnableExtensions
rem ---------------------------------------------------------------------------
rem  Push this project to GitHub: schoolopediaai-git-account/school_erp, main.
rem
rem    push_to_github.bat                      asks for the commit message
rem    push_to_github.bat "Fee demand slip"    uses this message
rem
rem  Adds every change the .gitignore allows (never .env, storage/app/private,
rem  vendor, node_modules, livecheck, *.sql, *.zip), commits it, and pushes the
rem  current branch to main on GitHub. The first push asks for the GitHub
rem  login in a browser window (Git Credential Manager) - sign in as
rem  schoolopediaai-git-account.
rem ---------------------------------------------------------------------------

set "REMOTE_URL=https://github.com/schoolopediaai-git-account/school_erp.git"

cd /d "%~dp0"
where git >nul 2>&1 || (echo [x] git is not on PATH. & goto :fail)

rem The remote: origin must be the schoolopedia repository.
git remote get-url origin >nul 2>&1
if errorlevel 1 (
    git remote add origin "%REMOTE_URL%" || goto :fail
) else (
    git remote set-url origin "%REMOTE_URL%" || goto :fail
)

for /f "delims=" %%b in ('git branch --show-current') do set "BRANCH=%%b"
echo [..] Branch: %BRANCH%  -^>  origin/main

git add -A || goto :fail

rem Nothing new to commit: just push what is there.
git diff --cached --quiet
if not errorlevel 1 (
    echo [..] Nothing new to commit.
    goto :push
)

set "MSG=%~1"
if "%MSG%"=="" set /p "MSG=Commit message: "
if "%MSG%"=="" set "MSG=Update %DATE% %TIME:~0,5%"

git commit -m "%MSG%" || goto :fail

:push
git push -u origin HEAD:main || goto :fail

echo.
echo [ok] Pushed %BRANCH% to %REMOTE_URL% (main)
endlocal
pause
exit /b 0

:fail
echo.
echo [x] Stopped. Read the message above.
endlocal
pause
exit /b 1
