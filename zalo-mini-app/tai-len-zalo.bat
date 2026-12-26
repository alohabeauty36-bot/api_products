@echo off
chcp 65001 >nul
cd /d "%~dp0"
where node >nul 2>nul
if errorlevel 1 (
  echo Máy chưa có Node.js. Tải bản LTS ở https://nodejs.org, cài xong rồi mở lại file này.
  pause
  exit /b 1
)
node tai-len.mjs
pause
