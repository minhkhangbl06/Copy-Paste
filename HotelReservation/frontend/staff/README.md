# Staff Portal

Chạy Laravel và frontend trên cùng laptop. Hướng dẫn dưới đây dùng PowerShell trên Windows và SQLite cho cơ sở dữ liệu demo. Cần PHP 8.2 trở lên, các extension Laravel yêu cầu (gồm `pdo_sqlite`) và Composer.

## Chạy backend

Từ thư mục gốc của repo trên laptop dùng để thuyết trình:

```powershell
cd .\HotelReservation\backend
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env; php artisan key:generate }
```

Với bản demo mới, giữ `DB_CONNECTION=sqlite` trong `.env`, rồi tạo cơ sở dữ liệu và nạp dữ liệu mẫu một lần:

```powershell
if (!(Test-Path .\database\database.sqlite)) {
    New-Item -ItemType File .\database\database.sqlite
}
php artisan migrate --seed
```

Với bản demo đã có dữ liệu, chạy `php artisan migrate` để cập nhật schema. Khởi động API và giữ cửa sổ này mở:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

## Chạy frontend và đăng nhập

Mở cửa sổ PowerShell thứ hai tại gốc repo:

```powershell
php -S 127.0.0.1:5500 -t .\HotelReservation\frontend
```

Mở [Staff Portal](http://127.0.0.1:5500/staff/login.html). Giữ chế độ **Kết nối API Backend** khi demo. Có thể mở [Guest Portal](http://127.0.0.1:5500/guest/) ở cửa sổ khác để thử luồng khách.

| Vai trò | Email | Mật khẩu seed |
|---|---|---|
| Admin | `admin@hotel.example.test` | `Password@123` |
| Lễ tân | `receptionist@hotel.example.test` | `Password@123` |
| Buồng phòng | `housekeeping@hotel.example.test` | `Password@123` |

Tài khoản trên dành cho cơ sở dữ liệu seed chạy local. Nếu đổi vai trò ngay trong Staff Portal, đăng xuất rồi đăng nhập bằng tài khoản tương ứng.

- **Dashboard / Quản lý đặt phòng** hiển thị công suất và cho phép tìm theo mã để xem các phòng trong đơn.
- **Check-in / Check-out** dùng để xác nhận thu cọc, nhận phòng, ghi dịch vụ theo phòng và chốt hóa đơn.
- **Dịch vụ phòng / Hóa đơn** hiển thị đơn dịch vụ và thông tin hóa đơn.
- **Housekeeping Board** hiển thị việc dọn riêng từng phòng và lịch sử cập nhật.
- **Reports** tổng hợp dữ liệu theo quyền tài khoản.

Xem [kịch bản demo 10 bước](../../../docs/DEMO_SCRIPT.md) để tập thử toàn bộ luồng trên laptop thuyết trình.
