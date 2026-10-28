@echo off
setlocal enabledelayedexpansion
title Windows Automation Hub
set PORT=49152

echo ========================================================
echo   Windows Automation Hub - Offline Desktop Launcher
echo ========================================================

:: 1. Clean up any existing process listening on port %PORT%
echo [*] Checking port %PORT%...
for /f "tokens=5" %%a in ('netstat -aon ^| findstr /R /C:":%PORT% "') do (
    if "%%a" neq "0" (
        echo [*] Stopping previous instance with PID %%a
        taskkill /f /pid %%a >nul 2>&1
    )
)

:: Brief wait to guarantee socket release
ping -n 2 127.0.0.1 >nul

:: 2. Resolve PHP executable path (Checks local portable bin\php\php.exe first, then Herd/system PATH)
set "PHP_EXE="
if exist "%~dp0bin\php\php.exe" set "PHP_EXE=%~dp0bin\php\php.exe"
if not defined PHP_EXE if exist "%USERPROFILE%\.config\herd\bin\php84\php.exe" set "PHP_EXE=%USERPROFILE%\.config\herd\bin\php84\php.exe"
if not defined PHP_EXE (
    for /f "delims=" %%i in ('where php.exe 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%i"
)
if not defined PHP_EXE (
    for /f "delims=" %%i in ('where php 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%i"
)
if not defined PHP_EXE set "PHP_EXE=php"

echo [*] Using PHP: %PHP_EXE%
echo [*] Starting local PHP server on http://127.0.0.1:%PORT%...
start "" /B "%PHP_EXE%" -S 127.0.0.1:%PORT% -t "%~dp0." "%~dp0index.php" >nul 2>&1

:: Wait for server initialization
ping -n 2 127.0.0.1 >nul

:: 3. Locate Edge executable and launch in native standalone App Mode
echo [*] Launching desktop UI...
set "EDGE_EXE="

if exist "%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe" (
    set "EDGE_EXE=%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
) else if exist "%ProgramFiles%\Microsoft\Edge\Application\msedge.exe" (
    set "EDGE_EXE=%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"
) else if exist "%LocalAppData%\Microsoft\Edge\Application\msedge.exe" (
    set "EDGE_EXE=%LocalAppData%\Microsoft\Edge\Application\msedge.exe"
)

if defined EDGE_EXE (
    start "" "%EDGE_EXE%" --app=http://127.0.0.1:%PORT%
) else (
    start msedge.exe --app=http://127.0.0.1:%PORT% 2>nul || start http://127.0.0.1:%PORT%
)

echo [*] Automation Hub active.
exit /b 0
