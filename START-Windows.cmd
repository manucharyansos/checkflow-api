@echo off
setlocal
cd /d "%~dp0"
where php >nul 2>&1
if errorlevel 1 if exist C:\xampp\php\php.exe set "PATH=C:\xampp\php;%PATH%"
php -v || goto fail
if not exist public\index.html (echo Copy web dist contents into public first. & goto fail)
if not exist vendor\autoload.php (echo Run composer install first. & goto fail)
if not exist database\forms.json (echo Missing database\forms.json. & goto fail)
php prepare.php || goto fail
findstr /B /C:"APP_ENV=local" .env >nul || goto fail
findstr /B /C:"APP_KEY=base64:" .env >nul
if errorlevel 1 (
  echo Check MySQL settings in .env and save before continuing.
  start /wait notepad.exe .env
  php artisan key:generate || goto fail
)
php artisan migrate || goto fail
php artisan flow:import || goto fail
php artisan flow:day || goto fail
php artisan flow:setup || goto fail
echo Open http://127.0.0.1:8000
start "" http://127.0.0.1:8000
php -S 127.0.0.1:8000 -t public router.php
exit /b
:fail
echo Check PHP, database and project setup above.
pause
exit /b 1
