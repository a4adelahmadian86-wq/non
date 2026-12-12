@echo off
setlocal
cd /d "%~dp0"
py -3.12 -c "import sys; assert sys.version_info[:2] == (3,12)" >nul 2>&1
if not errorlevel 1 (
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
