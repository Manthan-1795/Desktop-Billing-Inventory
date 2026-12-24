@echo off
setlocal
cd /d "%~dp0"
echo Building updated Desktop Billing & Inventory Setup.exe...
call npm run dist:win
if errorlevel 1 (
  echo.
  echo Build failed! Check the errors above.
  pause
  exit /b 1
)
echo.
echo Build succeeded! Installer is in the "dist" folder.
pause
