# 🏨 Hotel Reservation System - Full Backend Module
**Môn học:** Công nghệ phần mềm - Đại học Tôn Đức Thắng (TDTU)  
**Đề tài 14:** Hospitality Industry - Hotel Management Platform  
**Công nghệ:** PHP 8.2+ / Laravel 12 / MySQL 8.0 / Docker  
**Thành viên phụ trách Backend Service & Billing:** Lê Minh Khang  

---

## 📑 Danh mục tài liệu kỹ thuật & UML Diagrams (`docs/`)
Hệ thống cung cấp đầy đủ tài liệu thiết kế kiến trúc chuẩn UML (PDF) phục vụ báo cáo:
- **[Class Diagram - Module Billing & Service](file:///c:/Users/khang/Desktop/Copy-Paste/docs/uml-class-diagram.pdf)** (`docs/uml-class-diagram.pdf`):
  Thể hiện kiến trúc 3 tầng **Controller &rarr; Service &rarr; Model**:
  - **Controller**: `InvoiceController`, `ServiceOrderController`.
  - **Service**: `InvoiceCalculationService`, `LateCheckoutService`.
  - **Model & Entities**: `Invoice`, `InvoiceItem`, `ServiceOrder`, `ServiceOrderItem`, `Service`, `Payment`, `Booking`, `Room`.
- **[Sequence Diagram - Luồng Checkout & Billing](file:///c:/Users/khang/Desktop/Copy-Paste/docs/uml-sequence-checkout.pdf)** (`docs/uml-sequence-checkout.pdf`):
  Mô hình hóa chi tiết luồng nghiệp vụ tương tác tuần tự 5 giai đoạn:
  1. **Guest Check-out**: Khách yêu cầu trả phòng & hệ thống tổng hợp bảng kê chi phí (`Invoice Preview`).
  2. **Phát hành hóa đơn**: Khởi tạo bản ghi hóa đơn chính thức và chi tiết từng đêm phòng/dịch vụ/phụ thu.
  3. **Thanh toán**: Tiếp nhận thanh toán (tiền mặt/thẻ/chuyển khoản) và cập nhật biên lai.
  4. **Đóng hóa đơn**: Kiểm tra điều kiện thu đủ tiền (BR Rule chặn đóng hóa đơn nếu chưa thanh toán đủ), hoàn tất check-out.
  5. **Housekeeping task**: Kích hoạt trạng thái phòng sang `dirty` để nhân viên buồng phòng dọn dẹp, sau đó chuyển `clean`/`available`.

---

## 🐳 Khởi chạy nhanh bằng Docker Compose (Khuyên dùng)

Hệ thống được đóng gói hoàn chỉnh bằng Docker Compose gồm 2 container kết nối mạng nội bộ:
- **`app` (PHP 8.2 + Laravel)**: Tự động kết nối cơ sở dữ liệu, chạy migration, nạp toàn bộ seed data mẫu và khởi chạy máy chủ API tại port `8000`.
- **`db` (MySQL 8.0)**: Cơ sở dữ liệu quan hệ với cơ chế Healthcheck, lưu trữ dữ liệu bền vững qua Docker Volume `mysql_data`.

### 1. Khởi động toàn bộ hệ thống:
```bash
docker compose up -d --build
```

### 2. Kiểm tra log khởi động:
```bash
docker compose logs -f app
```
Khi thấy dòng `Laravel Development Server started on http://0.0.0.0:8000`, hệ thống đã sẵn sàng phục vụ tại `http://localhost:8000`.

### 3. Thông số kết nối & Tài khoản kiểm thử:
- **API Base URL:** `http://localhost:8000/api`
- **Tài khoản Admin / Lễ tân:**
  - Email: `admin@hotel.com`
  - Mật khẩu: `password`
- **MySQL Database Container:**
  - Host: `localhost` (hoặc `db` từ trong container)
  - Port: `3306`
  - Database: `hotel_db`
  - Username: `hotel_user`
  - Password: `hotel_password`

### 4. Chạy kiểm thử tự động (Feature Tests) bên trong Docker:
```bash
docker compose exec app php artisan test
```

### 5. Dừng hệ thống:
```bash
docker compose down
# Hoặc dừng và xóa volume CSDL để reset từ đầu:
docker compose down -v
```

---

## Demo Guest Portal

- [Mở giao diện Guest trên Vercel](https://copy-paste-hotel-guest.vercel.app).
- Để trình diễn đăng nhập, tìm phòng và đặt phòng, chạy Guest và API Laravel trên cùng laptop theo [kịch bản demo](docs/DEMO_SCRIPT.md).
- Xem [hướng dẫn Staff Portal](HotelReservation/frontend/staff/README.md) để chuẩn bị tài khoản demo và chạy luồng lễ tân, thanh toán và buồng phòng.

## 🚀 Hướng dẫn khởi chạy thủ công cục bộ (Local Development)

Nếu bạn muốn chạy trực tiếp không qua Docker (sử dụng PHP và SQLite/MySQL cục bộ):

1. **Cài đặt thư viện:**
   ```bash
   cd HotelReservation/backend
   composer install
   ```

2. **Cấu hình môi trường:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. **Tạo Database và nạp dữ liệu mẫu:**
   ```bash
   touch database/database.sqlite
   php artisan migrate:fresh --seed
   ```

4. **Khởi động máy chủ backend:**
   ```bash
   php artisan serve
   ```
   Hệ thống sẽ chạy tại: `http://localhost:8000`.

5. **Chạy toàn bộ Feature Test tự động:**
   ```bash
   php artisan test
   ```
