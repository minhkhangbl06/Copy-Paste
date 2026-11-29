# API - Hotel Reservation System

Hệ thống Backend được phát triển trên nền tảng **PHP 8.2+ và Laravel 12** (thư mục: `HotelReservation/backend`).
Cơ sở dữ liệu hỗ trợ **SQLite** (cho môi trường local development & kiểm thử CI) và **MySQL** (cho môi trường production).

---

## 1. Khởi động và Cấu hình môi trường

1. Di chuyển vào thư mục backend:
   ```bash
   cd HotelReservation/backend
   ```
2. Cài đặt các gói phụ thuộc qua Composer:
   ```bash
   composer install
   ```
3. Tạo file cấu hình môi trường `.env`:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
4. Chạy migration và nạp 30 phòng mẫu cùng tài khoản demo:
   ```bash
   php artisan migrate:fresh --seed
   ```
5. Khởi động API server:
   ```bash
   php artisan serve
   ```
   Server lắng nghe tại: `http://127.0.0.1:8000` (API base URL: `http://127.0.0.1:8000/api`).

---

## 2. Quy ước Response API

- **Thành công (200 / 201):**
  ```json
  {
    "status": "success",
    "message": "Thông báo ngắn gọn (nếu có)",
    "data": { ... }
  }
  ```
- **Thất bại (400 / 401 / 403 / 404 / 409 / 422):**
  ```json
  {
    "status": "error",
    "message": "Mô tả lỗi chi tiết"
  }
  ```

---

## 3. Danh mục Endpoints chi tiết theo Phân hệ

### A. Phân hệ Xác thực & Phân quyền (Auth & RBAC - Lâm Kim Khanh)
| Method | Endpoint | Quyền (Role) | Mô tả |
|---|---|---|---|
| `POST` | `/api/register` | Public | Đăng ký tài khoản khách (Guest). Body: `name`, `email`, `password`, `phone`. |
| `POST` | `/api/login` | Public | Đăng nhập. Trả về Bearer token và thông tin user cùng role. |
| `POST` | `/api/logout` | Authenticated | Thu hồi token, kết thúc phiên làm việc. |
| `GET` | `/api/user` | Authenticated | Lấy thông tin tài khoản đang đăng nhập. |

*Hệ thống áp dụng 4 vai trò chính thông qua Middleware `RequireRole`:*
- `ADMIN`: Toàn quyền hệ thống, xem báo cáo, quản lý nhân viên và cấu hình.
- `RECEPTIONIST`: Nghiệp vụ lễ tân, quản lý booking, check-in, check-out, thu ngân.
- `HOUSEKEEPING`: Xem danh sách phòng dọn (`housekeeping_tasks`), cập nhật trạng thái phòng.
- `GUEST`: Đặt phòng, gọi dịch vụ phòng, xem hóa đơn cá nhân, đánh giá.

---

### B. Phân hệ Đặt phòng & Phòng trống (Reservation Core - Trịnh Thị Tiểu Muội)
| Method | Endpoint | Quyền | Mô tả |
|---|---|---|---|
| `GET` | `/api/rooms` | Public / Staff | Lấy danh sách phòng. Lọc `?room_type=...&status=...`. |
| `GET` | `/api/rooms/{id}` | Public | Xem thông tin chi tiết một phòng. |
| `GET` | `/api/rooms/available` | Public | Tra cứu phòng trống theo ngày (`check_in_date`, `check_out_date`, `room_type`). |
| `GET` | `/api/bookings` | Staff / Guest | Danh sách đặt phòng (hỗ trợ search, filter status, check_in_date). |
| `POST` | `/api/bookings` | Authenticated / Guest | Đặt phòng (hỗ trợ đặt nhiều phòng, nhiều đêm, tính cọc, chống double-booking). |
| `GET` | `/api/bookings/{id}` | Staff / Guest sở hữu | Xem chi tiết đơn đặt phòng kèm danh sách phòng `booking_rooms`. |
| `PATCH`| `/api/bookings/{id}` | Staff | Sửa booking / đổi ngày hoặc đổi phòng có kiểm tra xung đột lịch. |
| `POST` | `/api/bookings/{id}/cancel` | Staff / Guest sở hữu | Hủy đặt phòng & tính hoàn cọc (>=48h: 100%, 24-48h: 50%, <24h: 0%). |
| `POST` | `/api/bookings/{id}/check-in` | Receptionist, Admin | Nhận phòng (Check-in), chuyển trạng thái phòng sang `occupied`. |
| `POST` | `/api/bookings/{id}/check-out` | Receptionist, Admin | Trả phòng (Check-out), đổi trạng thái phòng sang `dirty`, sinh task dọn phòng. |

---

### C. Phân hệ Dịch vụ phòng, Hóa đơn & Thu ngân (Services & Billing - Phùng Sơn Minh Khang)
| Method | Endpoint | Quyền | Mô tả |
|---|---|---|---|
| `GET` | `/api/services` | Public / Guest | Danh mục dịch vụ, ẩm thực tại phòng. |
| `GET` | `/api/services/{id}` | Public | Chi tiết dịch vụ. |
| `POST` | `/api/services` | Admin | Thêm mới dịch vụ vào danh mục. |
| `GET` | `/api/service-orders` | Staff / Guest | Danh sách đơn gọi dịch vụ phòng. |
| `POST` | `/api/service-orders` | Guest đã check-in | Đặt dịch vụ / gọi món ăn theo `booking_room_id`. |
| `PATCH`| `/api/service-orders/{id}/status` | Staff, Admin | Cập nhật tiến độ đơn (`pending`, `preparing`, `delivered`, `cancelled`). |
| `POST` | `/api/service-orders/{id}/pay` | Staff, Guest | Thanh toán riêng cho một đơn dịch vụ. |
| `GET` | `/api/bookings/{id}/invoice/preview` | Staff, Guest | Xem trước bảng kê tiền phòng, dịch vụ, phụ thu trễ giờ, tiền cọc. |
| `POST` | `/api/bookings/{id}/late-checkout` | Receptionist, Admin | Tính phụ thu trả phòng muộn tự động theo giờ quy định. |
| `POST` | `/api/bookings/{id}/invoice` | Receptionist, Admin | Phát hành hóa đơn chính thức cho booking. |
| `GET` | `/api/invoices` | Receptionist, Admin | Danh sách hóa đơn toàn khách sạn. |
| `GET` | `/api/invoices/{id}` | Staff, Guest sở hữu | Chi tiết hóa đơn kèm chi tiết các dòng `invoice_items`. |
| `POST` | `/api/invoices/{id}/pay` | Receptionist, Admin | Ghi nhận thanh toán hóa đơn. |
| `POST` | `/api/invoices/{id}/close` | Receptionist, Admin | Đóng hóa đơn (chặn đóng nếu chưa thu đủ 100% tổng tiền). |

---

### D. Phân hệ Buồng phòng (Housekeeping)
| Method | Endpoint | Quyền | Mô tả |
|---|---|---|---|
| `PATCH`| `/api/rooms/{id}/status` | Housekeeping, Staff | Cập nhật trạng thái buồng phòng (`available`, `dirty`, `clean`, `maintenance`). |
| `GET` | `/api/housekeeping/tasks` | Housekeeping, Admin | Danh sách việc dọn phòng phát sinh tự động sau khi trả phòng. |
| `PATCH`| `/api/housekeeping/tasks/{id}` | Housekeeping, Admin | Cập nhật tiến độ dọn dẹp phòng (`pending`, `in_progress`, `completed`). |

---

## 4. Kiểm thử tự động (Automated Testing)

Chạy toàn bộ 61 bài test tự động backend (đạt 506 assertions) bằng lệnh:
```bash
php vendor/phpunit/phpunit/phpunit
```
Chạy kiểm thử tích hợp Playwright:
```bash
npm --prefix tests/Api test
```


## Quan hệ triển khai

- `roles 1–N users`, `users 1–0..1 guests` và `users 1–N auth_sessions/notifications/audit_logs`.
- `guests 1–N bookings`. Mỗi review thuộc một booking và đúng khách của booking theo khóa ngoại ghép.
- `rooms 1–N housekeeping_tasks`. Sự kiện có thể trỏ tới task của chính phòng đó. Các khóa tới nhân viên ghi người được giao, người xác nhận hoặc người thực hiện.
- Một booking có nhiều phân phòng và đêm, đơn dịch vụ và khoản thu. Hóa đơn v2 dùng `booking_id` làm khóa chính. Giá được chốt theo đêm và số dư lấy từ các dòng thu, chi. ERD dùng UUID và một số cột tổng hợp riêng. Triển khai này dùng khóa số và giữ mô hình tổng hợp hiện có của v2.
