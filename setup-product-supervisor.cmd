@echo off
setlocal
cd /d "%~dp0"
where py >nul 2>&1
if %errorlevel%==0 (
    py -3.12 "scripts\setup_product_supervisor_windows.py"
) else (
    python "scripts\setup_product_supervisor_windows.py"
)
if errorlevel 1 (
    echo.
    echo Setup failed. Review the diagnostic message above.
    pause
)
endlocal
