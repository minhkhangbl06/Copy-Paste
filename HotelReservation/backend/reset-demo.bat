@echo off
chcp 65001 > nul
echo ========================================================
echo CANH BAO: RESET DU LIEU DEMO (XOA TOAN BO DATABASE)
echo ========================================================
echo Lenh nay chay "php artisan migrate:fresh --seed --force"
echo va se XOA SACH toan bo booking, hoa don, thanh toan hien co.
echo.
set /p "CONFIRM=Nhap YES de xac nhan xoa va nap lai du lieu demo: "
if /I not "%CONFIRM%"=="YES" (
    echo Da huy thao tac reset.
    exit /b 0
)

cd /d "%~dp0"
call php artisan migrate:fresh --seed --force
if %ERRORLEVEL% NEQ 0 (
    echo [LOI] Reset du lieu that bai!
    pause
    exit /b %ERRORLEVEL%
)

echo.
echo Da tao lai database va nap du lieu demo thanh cong.
pause