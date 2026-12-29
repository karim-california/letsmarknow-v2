@echo off
rem LetsMarkNow extension installer wrapper for Windows.
rem Runs install-windows.ps1 next to this file; downloads it from GitHub
rem first if this .bat was downloaded on its own.
setlocal
set "PS1=%~dp0install-windows.ps1"
if not exist "%PS1%" (
  echo Downloading install-windows.ps1 from GitHub...
  powershell -NoProfile -ExecutionPolicy Bypass -Command "Invoke-WebRequest -Uri 'https://raw.githubusercontent.com/karim-california/letsmarknow-v2/main/installer/install-windows.ps1' -OutFile '%PS1%' -UseBasicParsing"
  if errorlevel 1 (
    echo Download failed. If the repo is private, clone it and run installer\install-windows.ps1 instead.
    pause
    exit /b 1
  )
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%PS1%" %*
set "CODE=%ERRORLEVEL%"
echo.
pause
exit /b %CODE%
