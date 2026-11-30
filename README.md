# Hotel Reservation & Guest Service Management Platform

**Môn học:** Công nghệ phần mềm — Đại học Tôn Đức Thắng (TDTU)  
**Đề tài 14:** Hospitality Industry — Hotel Reservation & Guest Service Management Platform  
**Công nghệ:** PHP 8.2+ / Laravel 12 (Backend API) + HTML/CSS/Vanilla JS (Guest & Staff Portals)

---

## Cấu trúc thư mục chính

```text
.
├── HotelReservation/
│   ├── backend/                    # Laravel 12 REST API (schema thực thi tại database/migrations/)
│   │   ├── app/Http/Controllers/Api/
│   │   ├── app/Services/           # BookingCreationService, BookingLifecycleService, InvoiceCalculationService, ...
│   │   ├── database/migrations/    # Schema chính thức của hệ thống (SQLite / MySQL)
│   │   ├── routes/api.php
│   │   ├── setup.bat               # Cài đặt & chạy migrate an toàn trên Windows (không xóa dữ liệu)
│   │   ├── reset-demo.bat          # Reset toàn bộ DB demo (có xác nhận trước khi xóa dữ liệu)
│   │   └── tests/                  # PHPUnit Unit & Feature tests
│   └── frontend/
│       ├── guest/                  # Giao diện Khách hàng (tích hợp trực tiếp Laravel API)
│       │   └── assets/js/guest-config.js
│       └── staff/                  # Giao diện Nhân viên & Quản trị (tích hợp trực tiếp Laravel API)
│           └── js/config.js
├── hotel_database_sqlserver.sql    # Tài liệu tham khảo thiết kế SQL Server (không dùng để chạy runtime)
├── API.md                          # Tài liệu endpoint & phân quyền API
├── PROJECT_CONTEXT.md              # Ngữ cảnh kiến trúc, quy ước và nhật ký dự án
└── README.md
```

> **Lưu ý về Schema:** Toàn bộ migration trong `HotelReservation/backend/database/migrations/` là **schema thực thi chính thức**. File `hotel_database_sqlserver.sql` ở thư mục gốc chỉ mang tính tham khảo thiết kế SQL Server (tên khóa/trạng thái có thể khác với migration Laravel).

---

## Hướng dẫn cài đặt & khởi chạy

### 1. Terminal 1 — Backend Laravel (chạy tại `HotelReservation/backend`)

```powershell
cd HotelReservation/backend
composer install
copy .env.example .env
php artisan key:generate
```

**Tạo file SQLite (nếu chưa có) và cập nhật schema an toàn (không xóa dữ liệu hiện có):**
- Cách nhanh trên Windows: chạy `.\setup.bat` trong `HotelReservation/backend`.
- Hoặc chạy thủ công:
  ```powershell
  if (-not (Test-Path database\database.sqlite)) { New-Item -ItemType File -Path database\database.sqlite | Out-Null }
  php artisan migrate
  ```

> **Cảnh báo khi reset dữ liệu demo:** Lệnh `php artisan migrate:fresh --seed` (hoặc `.\reset-demo.bat` có bước xác nhận) sẽ **xóa toàn bộ các bảng và dữ liệu hiện có** trong database trước khi tạo lại dữ liệu mẫu. Chỉ chạy khi bạn thực sự muốn làm sạch môi trường demo/kiểm thử.

Khởi động API server (mặc định tại `http://127.0.0.1:8000`):

```powershell
php artisan serve
```

### 2. Terminal 2 — Frontend Guest & Staff (mở terminal mới tại **thư mục gốc repository**)

```powershell
php -S 127.0.0.1:5500 -t HotelReservation/frontend
```

Sau đó mở trình duyệt:
- **Guest Portal:** `http://127.0.0.1:5500/guest/index.html`
- **Staff Portal:** `http://127.0.0.1:5500/staff/login.html`

Cả hai giao diện kết nối trực tiếp Laravel API (không dùng mock mode). Khi chạy backend trên máy/cổng khác, chỉ cần chỉnh 1 nơi:
- Guest: `HotelReservation/frontend/guest/assets/js/guest-config.js` (`window.GUEST_API_BASE_URL`)
- Staff: `HotelReservation/frontend/staff/js/config.js` (`window.STAFF_API_BASE_URL`)

---

## Kiểm thử tự động

- **Backend (PHPUnit) — chạy trong `HotelReservation/backend`:**
  ```powershell
  cd HotelReservation/backend
  php artisan test
  ```
- **Frontend (Node built-in test runner) — chạy tại thư mục gốc repository:**
  ```powershell
  node --test HotelReservation/frontend/guest/tests/*.test.cjs HotelReservation/frontend/staff/tests/*.test.cjs
  ```
