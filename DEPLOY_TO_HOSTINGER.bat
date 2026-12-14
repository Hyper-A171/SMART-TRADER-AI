@echo off
setlocal
cd /d "%~dp0"
echo ============================================================
echo   SMART TRADER AI - ONE-CLICK HOSTINGER AUTO-SYNC & DEPLOY
echo ============================================================
echo.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\deploy-hostinger.ps1" %*
set EXITCODE=%ERRORLEVEL%
echo.
if %EXITCODE% EQU 0 (
    echo [DONE] Deployment and live check finished successfully.
) else (
    echo [FAILED] Deployment stopped with exit code %EXITCODE%.
)
echo.
pause
exit /b %EXITCODE%
