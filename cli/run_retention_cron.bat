@echo off
REM CreatorTrust — Automated 15-Minute Retention Verification & Screenshot Capture Worker
REM Suitable for Windows Task Scheduler or XAMPP scheduled execution.

setlocal enabledelayedexpansion
set "PROJECT_ROOT=%~dp0.."
for %%I in ("%PROJECT_ROOT%") do set "PROJECT_ROOT=%%~fI"

if not exist "%PROJECT_ROOT%\logs" (
    mkdir "%PROJECT_ROOT%\logs"
)

set "PHP_BIN=php"
if exist "C:\xampp\php\php.exe" (
    set "PHP_BIN=C:\xampp\php\php.exe"
) else (
    where php >nul 2>&1
    if errorlevel 1 (
        echo [%DATE% %TIME%] [ERROR] PHP executable not found in C:\xampp\php\php.exe or PATH. >> "%PROJECT_ROOT%\logs\retention_worker.log"
        exit /b 1
    )
)

pushd "%PROJECT_ROOT%"
"%PHP_BIN%" "%PROJECT_ROOT%\cli\run_retention_worker.php" >> "%PROJECT_ROOT%\logs\retention_worker.log" 2>&1
set "EXIT_CODE=%ERRORLEVEL%"
popd
exit /b %EXIT_CODE%
