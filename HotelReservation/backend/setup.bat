@echo off
chcp 65001 > nul
echo ========================================================
echo HOTEL RESERVATION - TU DONG THIET LAP DU AN
echo ========================================================

cd /d "%~dp0"

set "ENV_CREATED=0"
echo.
echo [1/5] Kiem tra file cau hinh moi truong .env...
if not exist .env (
    copy .env.example .env > nul
    set "ENV_CREATED=1"
    echo  -^> Da tao .env thanh cong.
) else (
    echo  -^> File .env da ton tai, giu nguyen cau hinh hien tai.
)

echo.
echo [2/5] Cai dat thu vien dependencies (composer install)...
call composer install --no-interaction
if %ERRORLEVEL% NEQ 0 (
    echo [LOI] Chua cai Composer hoac lenh composer gap loi!
    pause
    exit /b %ERRORLEVEL%
)

echo.
echo [3/5] Kiem tra App Key cho Laravel...
if "%ENV_CREATED%"=="1" (
    call php artisan key:generate --force
) else (
    echo  -^> Giu nguyen APP_KEY hien co trong .env.
)

echo.
echo [4/5] Khoi tao co so du lieu SQLite (neu chua co)...
if not exist database\database.sqlite (
    type nul > database\database.sqlite
    echo  -^> Da tao file database\database.sqlite.
) else (
    echo  -^> Giu nguyen database hien tai.
)

echo.
echo [5/5] Chay Migration cap nhat schema (an toan, khong xoa du lieu)...
call php artisan migrate --force
if %ERRORLEVEL% NEQ 0 (
    echo [LOI] Migration that bai!
    pause
    exit /b %ERRORLEVEL%
)

echo.
echo ========================================================
echo THIET LAP HOAN TAT!
echo - De nap/dat lai du lieu demo (SE XOA DU LIEU HIEN CO), chay: reset-demo.bat
echo - De bat server, go: php artisan serve
echo - Kiem tra API: http://127.0.0.1:8000/api/services
echo ========================================================
echo.
pause