@echo off
setlocal enabledelayedexpansion

echo ========================================================
echo   Windows Automation Hub - Fast EXE Builder
echo ========================================================
echo.

set "ROOT=%~dp0"
set "BUILD_DIR=%ROOT%build"
set "PHP_ZIP=%BUILD_DIR%\php_runtime.zip"
set "CSC=%SystemRoot%\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
set "OUT_EXE=%ROOT%WindowsAutomationHub.exe"
set "ICON_ARG="

if exist "%ROOT%hub.ico" (
    set ICON_ARG=/win32icon:"%ROOT%hub.ico"
)

if not exist "%CSC%" (
    echo [!] Error: C# compiler csc.exe not found in %CSC%
    pause
    exit /b 1
)

if not exist "%BUILD_DIR%" mkdir "%BUILD_DIR%"

:: Close previous instance if running so the file is not locked
powershell -NoProfile -Command "Get-Process -Name WindowsAutomationHub -ErrorAction SilentlyContinue | ForEach-Object { Stop-Process -Id $_.Id -Force }" >nul 2>&1

:: 1. Verify / cache portable PHP runtime package
if not exist "%PHP_ZIP%" (
    echo [*] First time: Packaging portable PHP runtime into %PHP_ZIP%...
    if not exist "%ROOT%bin\php\php.exe" (
        echo [!] Error: bin\php\php.exe missing! Please ensure bin\php exists.
        pause
        exit /b 1
    )
    powershell -NoProfile -Command "Add-Type -AssemblyName System.IO.Compression.FileSystem; [System.IO.Compression.ZipFile]::CreateFromDirectory('%ROOT%bin', '%PHP_ZIP%', [System.IO.Compression.CompressionLevel]::Optimal, $false)"
    if not exist "%PHP_ZIP%" (
        echo [!] Error: Failed to create php_runtime.zip
        pause
        exit /b 1
    )
    echo [*] PHP runtime packaged successfully.
) else (
    echo [*] Using cached PHP runtime: %PHP_ZIP%
)

:: 2. Compile standalone .exe directly with updated index.html, index.php & launcher.cs
echo [*] Compiling single standalone executable...
"%CSC%" /nologo /target:winexe /optimize+ /platform:x64 %ICON_ARG% /r:System.Windows.Forms.dll /r:System.Drawing.dll /r:System.IO.Compression.dll /r:System.IO.Compression.FileSystem.dll /resource:"%PHP_ZIP%",php_runtime.zip /resource:"%ROOT%index.html",index.html /resource:"%ROOT%index.php",index.php /out:"%OUT_EXE%" "%ROOT%launcher.cs"

if %ERRORLEVEL% equ 0 (
    if not exist "%ROOT%dist" mkdir "%ROOT%dist"
    copy /y "%OUT_EXE%" "%ROOT%dist\WindowsAutomationHub.exe" >nul
    echo.
    echo ========================================================
    echo   BUILD SUCCESSFUL - Ready in seconds!
    echo   Output: %OUT_EXE%
    echo   Also copied to: dist\WindowsAutomationHub.exe
    echo   You can share this single .exe with anyone!
    echo ========================================================
) else (
    echo.
    echo [!] Build failed with error code %ERRORLEVEL%.
)

echo.
exit /b %ERRORLEVEL%
