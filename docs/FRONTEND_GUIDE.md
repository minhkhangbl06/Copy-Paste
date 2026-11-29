# Frontend Guide — Guest Portal

> Tài liệu kỹ thuật dành cho thành viên nhóm, hội đồng chấm điểm và bất kỳ ai muốn
> hiểu hoặc chạy giao diện phía khách hàng (Guest) của hệ thống **Hotel Reservation &
> Guest Service Management Platform**.

---

## 1. Điều kiện chạy

| Yêu cầu | Chi tiết |
|---|---|
| **Backend** | PHP 8.2 + Laravel 12, chạy tại `http://127.0.0.1:8000` |
| **Chuẩn bị backend** | Composer và extension PHP cần cho Laravel, gồm `pdo_sqlite` nếu chạy demo SQLite |
| **CORS** | Backend phải cho phép origin của frontend (do nhóm backend cấu hình) |
| **Trình duyệt** | Bất kỳ trình duyệt hiện đại (Chrome, Firefox, Edge) |
| **Build tool** | Không cần — HTML/CSS/JS thuần, không dùng npm hay bundler |

---

## 2. Khởi động Guest Portal

Từ thư mục gốc repository, chuẩn bị backend local. Dùng `DB_CONNECTION=sqlite` trong `.env` cho hướng dẫn này:

```powershell
cd .\HotelReservation\backend
composer install
if (!(Test-Path .env)) {
    Copy-Item .env.example .env
    php artisan key:generate
}
if (!(Test-Path .\database\database.sqlite)) {
    New-Item -ItemType File .\database\database.sqlite
}
# Lần đầu chuẩn bị dữ liệu demo:
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

Với database demo đã seed, dùng `php artisan migrate` thay cho `migrate --seed` để cập nhật schema. Giữ backend chạy, rồi mở PowerShell thứ hai:

```powershell
# Từ thư mục gốc của repository
php -S 127.0.0.1:5500 -t .\HotelReservation\frontend
```

Mở trình duyệt tại:

```
http://127.0.0.1:5500/guest/
```

Tài khoản Guest seed để chạy thử local: `guest@hotel.example.test` / `Password@123`. Đăng nhập tại `http://127.0.0.1:5500/guest/auth/login.html`.

> **Lưu ý:** Frontend phải chạy qua HTTP server (PHP server như trên hoặc Live Server),
> không mở file trực tiếp bằng `file://` vì `fetch()` gọi component HTML sẽ bị chặn.

---

## 3. Cấu hình URL API

File: [`assets/js/guest-config.js`](../HotelReservation/frontend/guest/assets/js/guest-config.js)

```js
window.GUEST_API_BASE_URL = "http://127.0.0.1:8000/api";
```

Thay đổi giá trị này khi deploy backend lên host khác. Không cần sửa bất kỳ file nào khác.

Các endpoint ở mục 5–9 được viết tương đối so với URL này (đã có tiền tố `/api`). Khi đổi host, backend phải cho phép origin của frontend qua CORS; trang HTTPS cần gọi API HTTPS.

---

## 4. Cấu trúc thư mục

```
HotelReservation/frontend/guest/
│
├── index.html                        ← Trang chủ (Home)
│
├── auth/                             ← Các trang xác thực (không yêu cầu đăng nhập)
│   ├── login.html
│   ├── register.html
│   ├── forgot-password.html
│   └── reset-password.html
│
├── pages/                            ← Các trang chính (hầu hết yêu cầu đăng nhập)
│   ├── rooms.html                    ← Tìm kiếm & chọn phòng trống
│   ├── room-detail.html              ← Alias → cùng logic với rooms.html
│   ├── booking.html                  ← Xác nhận thông tin & tạo booking
│   ├── booking-payment.html          ← Alias → cùng logic với invoice.html
│   ├── booking-detail.html           ← Alias → cùng logic với invoice.html
│   ├── my-bookings.html              ← Danh sách booking trong phiên
│   ├── invoice.html                  ← Hóa đơn / bảng kê tạm tính
│   ├── services.html                 ← Gọi dịch vụ theo phòng
│   ├── food-menu.html                ← Alias → cùng logic với services.html
│   ├── food-cart.html                ← Alias → cùng logic với services.html
│   ├── service-history.html          ← Lịch sử đơn dịch vụ
│   ├── profile.html                  ← Thông tin tài khoản
│   └── review.html                   ← Chưa có API hỗ trợ (hiển thị thông báo)
│
├── components/
│   ├── header.html                   ← Header chung (nav, account menu)
│   └── footer.html                   ← Footer chung
│
├── assets/
│   ├── js/                           ← Toàn bộ logic JavaScript (xem mục 5)
│   ├── css/                          ← Mỗi trang có file CSS riêng
│   ├── images/
│   └── icons/
│
└── tests/
    ├── guest-reservations.test.cjs
    └── guest-session.test.cjs
```

---

## 5. Vai trò các file JavaScript trong `assets/js/`

| File | Vai trò |
|---|---|
| `guest-config.js` | Khai báo `window.GUEST_API_BASE_URL` — URL gốc của API |
| `guest-api.js` | HTTP client dùng `fetch()`, helper format tiền (`money`), ngày (`date`), nhóm dòng hóa đơn theo phòng (`groupItems`), nhãn trạng thái booking/cọc |
| `guest-session.js` | Quản lý phiên đăng nhập: lưu Bearer token trong `sessionStorage`, hàm `start()` (login/register), `refresh()`, `logout()`, `clear()` |
| `guest-reservations.js` | Nghiệp vụ đặt phòng: `create()` gọi `POST /bookings`, `load()` đọc booking theo ID, `list()` lấy từ `bookingReceipts`, `invoice()` lấy hóa đơn/bảng kê, `order()` gọi dịch vụ |
| `guest-app.js` | Điều phối render theo `data-guest-page`: `roomsPage`, `bookingPage`, `bookingsPage`, `invoicePage`, `servicesPage`, `profilePage` |
| `guest-validation.js` | Validate form: email, số điện thoại, mật khẩu, tên |
| `home.js` | Xử lý form tìm phòng trên trang Home, chuyển hướng sang `rooms.html` kèm query params |
| `home-catalog.js` | Hiển thị danh mục loại phòng + giá cơ bản trên trang Home qua `GET /rooms` |
| `layout.js` | Tải header/footer (`fetch components/*.html`), menu tài khoản, responsive mobile menu |
| `auth.js` | Xử lý form đăng nhập / đăng ký, toggle hiện/ẩn mật khẩu |
| `search-validation.js` | Validate tiêu chí tìm phòng (ngày check-in, check-out, số khách) |
| `password-recovery.js` | Xử lý form quên/đặt lại mật khẩu (UI-only, chưa có API) |

---

## 6. Các màn hình và API tương ứng

### 6.1 Trang chủ (Home — `index.html`)

- Hiển thị form tìm phòng và danh mục loại phòng
- API: `GET /rooms` → lấy danh sách phòng, nhóm theo loại, hiển thị giá thấp nhất

### 6.2 Tìm & chọn phòng (`pages/rooms.html`)

- Tìm phòng trống: `GET /rooms/available?check_in_date=YYYY-MM-DD&check_out_date=YYYY-MM-DD`
- Hỗ trợ lọc theo loại phòng và sắp xếp theo giá
- Guest chọn nhiều phòng bằng checkbox → nhấn **Tiếp tục đặt phòng**
- Nếu chưa nhập ngày: hiển thị toàn bộ danh sách qua `GET /rooms`
- Home và màn hình tìm phòng không yêu cầu đăng nhập. Nếu chưa có phiên khi mở `booking.html`, Guest được chuyển sang login; `returnTo` giữ ngày và danh sách phòng đã chọn.
- Lọc loại phòng trên màn hình này được thực hiện ở frontend. Hiện `guests` từ Home chưa được dùng để lọc sức chứa; `roomType` từ Home chỉ được áp dụng khi mở danh mục chưa có ngày, chưa được áp dụng khi tự tìm bằng ngày trong URL.

### 6.3 Xác nhận đặt phòng (`pages/booking.html`)

- Kiểm tra lại phòng còn trống qua `GET /rooms/available` trước khi hiển thị
- Guest điền họ tên, số điện thoại
- Hiển thị tạm tính theo giá cơ bản (chưa tính phụ thu cuối tuần)
- Tạo booking: `POST /bookings`

  ```json
  {
    "room_ids": [1, 2],
    "check_in_date": "2026-12-10",
    "check_out_date": "2026-12-12",
    "guest_name": "Nguyễn Văn A",
    "guest_phone": "0901234567"
  }
  ```

Thay ngày và ID phòng trong ví dụ bằng ngày hợp lệ cùng các ID lấy từ API tìm phòng trống khi chạy thử.

- Sau khi tạo thành công → chuyển thẳng đến `invoice.html`
- Nếu mất phản hồi hoặc API lỗi từ 500 trở lên, frontend báo chưa xác định booking đã được tạo hay chưa và khóa gửi lại. Nếu API đã thành công nhưng không lưu được receipt vào phiên, frontend cũng chặn đặt lại và yêu cầu liên hệ khách sạn.

### 6.4 Hóa đơn & bảng kê (`pages/invoice.html`)

Trang này xử lý cả hai trường hợp:

**a. Hóa đơn đã phát hành** (khi Staff đã tạo hóa đơn chính thức):
- Nếu booking đã có ID hóa đơn thì gọi thẳng `GET /invoices/{id}`; nếu chưa có thì gọi `GET /invoices?search={booking_code}`, lọc đúng `booking_id` để tìm ID.
- Đọc `invoice_items` hoặc `items` để hiển thị chi tiết từng phòng và lịch sử thanh toán

**b. Bảng kê tạm tính** (trước khi hóa đơn được phát hành):
- `GET /bookings/{id}/invoice/preview`
- Hiển thị `unpaid_service_orders` và tổng hợp các khoản (`charges`)

Các khoản hiển thị: tiền phòng, dịch vụ, phụ thu trả muộn, phụ thu khác, cọc khấu trừ, thuế, tổng sau khấu trừ.

### 6.5 Danh sách booking (`pages/my-bookings.html`)

- Đọc danh sách ID từ `bookingReceipts` (sessionStorage)
- Gọi `GET /bookings/{id}` cho từng ID
- Hỗ trợ lọc theo trạng thái, link đến hóa đơn và gọi dịch vụ

> ⚠️ **Giới hạn:** Chỉ hiển thị booking được tạo trong **phiên trình duyệt hiện tại**.
> Sau khi đóng tab hoặc đăng xuất, danh sách bị xóa. Đây không phải lịch sử đầy đủ
> trên thiết bị khác. Giải pháp toàn diện cần `GET /bookings` lọc theo `user_id`
> (đã có ở backend nhưng chưa được frontend dùng thay thế `bookingReceipts`).

### 6.6 Gọi dịch vụ (`pages/services.html`)

- Danh mục dịch vụ: `GET /services`
- Guest chọn booking → chọn phòng trong booking → chọn dịch vụ và số lượng
- Tạo đơn: `POST /service-orders`

  ```json
  {
    "booking_id": 5,
    "room_id": 2,
    "booking_room_id": 3,
    "items": [{ "service_id": 1, "quantity": 2 }],
    "charge_to_room": true,
    "notes": "Ghi chú"
  }
  ```

- Giao diện Guest chỉ cho gọi dịch vụ khi booking đang ở trạng thái `checked_in`; không coi kiểm tra ở frontend là thay thế cho kiểm tra backend.

### 6.7 Lịch sử dịch vụ (`pages/service-history.html`)

- Hiển thị `unpaid_service_orders` từ `GET /bookings/{id}/invoice/preview`
- Lưu ý: không hiển thị đơn đã hủy hoặc đã thanh toán riêng (giới hạn API)

### 6.8 Thông tin tài khoản (`pages/profile.html`)

- Hiển thị họ tên, email, số điện thoại từ `GET /auth/me`
- Chưa hỗ trợ cập nhật hồ sơ (không có API)

### 6.9 Đánh giá (`pages/review.html`)

- Chưa có API hỗ trợ — hiển thị thông báo tương ứng

---

## 7. Luồng nghiệp vụ chính (Booking Flow)

```
[Home] Tìm phòng (nhập ngày, loại phòng)
    ↓
[rooms.html] GET /rooms/available → Danh sách phòng trống
    ↓ (chọn ≥1 phòng)
[booking.html] Xác nhận + điền thông tin liên hệ
    ↓
POST /bookings → Server tạo Booking (status: confirmed) + BookingRooms + RoomNights
    ↓ (trả về booking_code và booking_id ngay lập tức)
[invoice.html] Hiển thị bảng kê tạm tính (GET /bookings/{id}/invoice/preview)
    ↓ (nếu deposit_amount > 0; không yêu cầu cọc thì bỏ qua bước xác nhận)
[Staff Portal] Staff xác nhận đã thu cọc qua API (POST /staff/bookings/{id}/deposit)
    → Ghi deposit_received_at; đáp ứng điều kiện cọc cho check-in
    ↓
[Khi check-in] Staff thực hiện check-in → booking status: checked_in
    ↓
[services.html] Guest gọi dịch vụ theo phòng (tùy chọn)
    ↓
[Khi check-out] Staff đóng hóa đơn → GET /invoices/{id} có chi tiết đầy đủ
    ↓
[invoice.html] Hiển thị hóa đơn chính thức với invoice_items
```

> **Quan trọng:** Mã booking (`booking_code`) được **tạo ngay** khi `POST /bookings`
> thành công. Việc thu cọc diễn ra **sau đó** và do Staff xác nhận — không phải điều
> kiện để nhận mã booking.

Xác nhận cọc ghi nhận đã thu tiền, không chứng minh có xử lý thanh toán trực tuyến. Check-in còn yêu cầu trạng thái booking/phòng hợp lệ.

Sơ đồ tương ứng: [Activity Diagram — Booking Flow (PDF, A3 dọc)](uml-activity-booking.pdf).

---

## 8. Quản lý phiên đăng nhập

- Token lưu trong `sessionStorage` (không phải `localStorage`) → tự xóa khi đóng tab
- Token không được lưu vào dữ liệu giả cục bộ hay cookie
- Khi API trả HTTP 401 kèm token → xóa phiên; trang hiển thị lỗi và liên kết đăng nhập lại. Trang được bảo vệ chuyển sang login khi mở mà không có token hợp lệ.
- Chỉ tài khoản có role `guest` mới được đăng nhập vào Guest Portal
- Tài khoản Staff/Admin bị từ chối ngay sau khi login thành công ở backend

---

## 9. Các kiểm tra phân quyền hiện có

| Hành động | Kiểm tra tại backend |
|---|---|
| `GET /bookings/{id}` | Chặn Guest đã xác thực truy cập booking có `user_id` khác mình và khác `null` |
| `GET /bookings/{id}/invoice/preview` | Chặn Guest đã xác thực xem preview của booking có `user_id` khác mình và khác `null` |
| `GET /invoices` | Tự động lọc theo `user_id` khi role là guest |
| `GET /invoices/{id}` | Chặn Guest đã xác thực xem hóa đơn của booking có `user_id` khác mình và khác `null` |
| `POST /bookings/{id}/cancel` | Chặn Guest đã xác thực hủy booking có `user_id` khác mình và khác `null` |
| Check-in / Check-out | Chỉ Receptionist / Admin / Manager |
| `POST /invoices/{id}/close` | Billing / Admin / Manager; luồng checkout qua `/staff/bookings/{id}/checkout` còn cho phép Receptionist |

Các kiểm tra sở hữu trên có ngoại lệ khi booking chưa gắn tài khoản (`user_id = null`). Middleware `RequireRole` cũng cho yêu cầu chưa xác thực đi tiếp nếu route cho phép role `guest`. Vì vậy bảng này mô tả mã hiện tại, chưa phải bảo đảm mọi endpoint Guest đều đã được bảo vệ đầy đủ. Frontend hạn chế booking theo phiên không thay thế kiểm tra tại backend.

---

## 10. Giới hạn hiện tại cần lưu ý

| Chức năng | Trạng thái |
|---|---|
| Lịch sử booking đầy đủ (mọi thiết bị / sau đăng xuất) | ❌ Chưa có — `bookingReceipts` chỉ tồn tại trong phiên |
| Phục hồi mật khẩu | ❌ Chưa có API — UI hiển thị nhưng không hoạt động |
| Cập nhật hồ sơ | ❌ Chưa có API |
| Đánh giá lưu trú | ❌ Chưa có API |
| Lọc sức chứa theo số khách | Home có nhập số khách nhưng màn hình tìm phòng chưa dùng `guests` để lọc sức chứa |
| Giữ loại phòng từ Home | `roomType` chưa được áp dụng khi màn hình tự tìm với ngày trong URL; có thể chọn lại loại phòng tại màn hình tìm kiếm |
| Hiển thị xác nhận cọc phía Guest | Guest đọc `deposit_status` / `deposit_paid_amount`, trong khi Staff ghi `deposit_received_at`. Guest chưa chuyển đổi trường này, nên có thể vẫn hiển thị "Chưa có xác nhận từ khách sạn" sau khi Staff xác nhận |
| Chi tiết hóa đơn theo từng phòng | Đã có trên `main`; adapter đọc `invoice_items` hoặc `items` của hóa đơn. Bảng kê preview cũng trả `invoice_items` |

---

## 11. Chạy kiểm thử

```powershell
node --test HotelReservation/frontend/guest/tests/*.test.cjs
```

Kiểm thử bao gồm: adapter phiên đăng nhập, xác thực nhóm booking, nhóm dòng hóa đơn theo phòng (fixture-based, không gọi API thật).

---

## 12. Thứ tự tải script trong mỗi trang

```html
<!-- Ví dụ theo pages/booking.html; defer giữ thứ tự chạy và chờ HTML được phân tích -->
<script src="../assets/js/guest-config.js" defer></script>
<script src="../assets/js/guest-validation.js" defer></script>
<script src="../assets/js/guest-api.js" defer></script>
<script src="../assets/js/guest-session.js" defer></script>
<script src="../assets/js/layout.js" defer></script>
<script src="../assets/js/search-validation.js" defer></script>
<script src="../assets/js/guest-reservations.js" defer></script>
<script src="../assets/js/guest-app.js" defer></script>
```

Các module dùng chung như `GuestAPI`, `GuestSession`, `GuestReservations`, `GuestValidation` và `RoomSearchValidation` được công bố qua `window.*`. Các script màn hình tự khởi tạo trong hàm bao; không phải file nào cũng export. Dự án không dùng ES module hay bundler.

## 13. Xuất lại Activity Diagram

Script nguồn: [`scratch/gen_activity_diagram.py`](scratch/gen_activity_diagram.py). Cần Python 3, thư viện `reportlab` và font Arial hoặc Segoe UI trong `C:/Windows/Fonts`.

```powershell
# Chỉ cần cài thư viện nếu máy chưa có:
python -m pip install reportlab
# Chạy từ thư mục gốc repository:
python docs/scratch/gen_activity_diagram.py
```

Kết quả ghi đè `docs/uml-activity-booking.pdf`, một trang A3 dọc. Sau khi sửa script, render hoặc mở PDF để kiểm tra toàn bộ chữ, mũi tên, nhánh quay lại và vùng chú thích trước khi nộp.
