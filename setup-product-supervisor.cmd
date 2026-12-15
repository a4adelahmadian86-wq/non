@echo off
setlocal
cd /d "%~dp0"

rem Prefer the exact supported interpreter; never fall back to an arbitrary Python version.
py -3.12 -c "import sys; assert sys.version_info[:2] == (3,12)" >nul 2>&1
if not errorlevel 1 goto run_py_launcher

set "PY312=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
if exist "%PY312%" goto run_python_exe

where winget >nul 2>&1
if not errorlevel 1 (
    echo Python 3.12 was not found. Installing the supported Python 3.12 runtime...
    winget install --id Python.Python.3.12 --exact --scope user --silent --accept-package-agreements --accept-source-agreements
    py -3.12 -c "import sys; assert sys.version_info[:2] == (3,12)" >nul 2>&1
    if not errorlevel 1 goto run_py_launcher
    if exist "%PY312%" goto run_python_exe
)

echo.
echo Python 3.12 is required. The installer page will open now.
start "" "https://www.python.org/downloads/windows/"
echo Install Python 3.12 (64-bit), then run this file again.
pause
endlocal
exit /b 1

:run_py_launcher
py -3.12 "scripts\setup_product_supervisor_windows.py"
goto finish

:run_python_exe
"%PY312%" "scripts\setup_product_supervisor_windows.py"

:finish
if errorlevel 1 (
    echo.
    echo Setup failed. Review the diagnostic message above.
    pause
)
endlocal
