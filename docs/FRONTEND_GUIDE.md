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
│   └── register.html
│
├── pages/                            ← Các trang chính (hầu hết yêu cầu đăng nhập)
│   ├── rooms.html                    ← Tìm kiếm & chọn nhiều phòng trống theo ngày/sức chứa
│   ├── room-detail.html              ← Chi tiết phòng/hạng phòng, gallery và phóng lớn ảnh
│   ├── booking.html                  ← Xác nhận thông tin & tạo booking
│   ├── booking-payment.html          ← Alias → cùng logic với invoice.html
│   ├── booking-detail.html           ← Alias → cùng logic với invoice.html
│   ├── my-bookings.html              ← Danh sách booking của tài khoản (GET /bookings)
│   ├── invoice.html                  ← Hóa đơn / bảng kê tạm tính & hướng dẫn cọc demo
│   ├── services.html                 ← Gọi dịch vụ nhiều món theo phòng đang ở
│   ├── food-menu.html                ← Alias → cùng logic với services.html
│   ├── food-cart.html                ← Alias → cùng logic với services.html
│   ├── service-history.html          ← Lịch sử đơn dịch vụ theo booking (kể cả sau checkout)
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
    ├── auth-navigation.browser.test.cjs
    ├── guest-reservations.test.cjs
    ├── guest-session.test.cjs
    ├── home-carousel.browser.test.cjs
    ├── room-gallery.browser.test.cjs
    ├── rooms-layout.browser.test.cjs
    ├── service-history.browser.test.cjs
    └── service-order-layout.browser.test.cjs
```

---

## 5. Vai trò các file JavaScript trong `assets/js/`

| File | Vai trò |
|---|---|
| `guest-config.js` | Khai báo `window.GUEST_API_BASE_URL` — URL gốc của API |
| `guest-api.js` | HTTP client dùng `fetch()`, helper format tiền (`money`), ngày (`date`), nhóm dòng hóa đơn theo phòng (`groupItems`), nhãn trạng thái booking/cọc |
| `guest-session.js` | Quản lý phiên đăng nhập: lưu Bearer token trong `sessionStorage`, hàm `start()` (login/register), `refresh()`, `logout()`, `clear()` |
| `guest-reservations.js` | Nghiệp vụ đặt phòng: `create()` gọi `POST /bookings`, `load()` đọc booking theo ID, `list()` gọi `GET /bookings`, `invoice()` lấy hóa đơn/bảng kê, `orders()` đọc `GET /bookings/{id}/service-orders`, `order()` gọi dịch vụ |
| `guest-app.js` | Điều phối render theo `data-guest-page`: `rooms`, `room-detail`, `booking`, `my-bookings`, `invoice`/`booking-detail`/`booking-payment`, `services`/`food-menu`/`food-cart`, `service-history`, `profile`, `review` |
| `guest-validation.js` | Validate form: email, số điện thoại, mật khẩu, tên |
| `home.js` | Xử lý form tìm phòng trên trang Home, chuyển hướng sang `rooms.html` kèm query params |
| `home-catalog.js` | Hiển thị danh mục hạng phòng + giá cơ bản trên trang Home qua `GET /rooms` / `GET /room-types` và ảnh hero từ `GET /settings/hero-image` |
| `layout.js` | Tải header/footer (`fetch components/*.html`), menu tài khoản, responsive mobile menu |
| `auth.js` | Xử lý form đăng nhập / đăng ký, toggle hiện/ẩn mật khẩu |
| `search-validation.js` | Validate tiêu chí tìm phòng (ngày check-in, check-out, số khách) |

---

## 6. Các màn hình và API tương ứng

### 6.1 Trang chủ (Home — `index.html`)

- Hiển thị form tìm phòng và danh mục loại phòng
- API: `GET /rooms` → lấy danh sách phòng, nhóm theo loại, hiển thị giá thấp nhất

### 6.2 Tìm & chọn phòng (`pages/rooms.html`) và Chi tiết (`pages/room-detail.html`)

- Tìm phòng trống: `GET /rooms/available?check_in_date=YYYY-MM-DD&check_out_date=YYYY-MM-DD`
- Hỗ trợ lọc theo loại phòng, số khách (tổng sức chứa các phòng đã chọn phải đạt `guests`) và sắp xếp theo giá
- Guest chọn một hoặc nhiều phòng bằng checkbox → nhấn **Tiếp tục đặt phòng**
- Nếu chưa nhập ngày: hiển thị toàn bộ phòng đang hoạt động qua `GET /rooms`
- Home, danh sách phòng và chi tiết phòng (`pages/room-detail.html?roomTypeId=...` hoặc `?id=...`) không yêu cầu đăng nhập. `room-detail.html` hiển thị thông tin hạng phòng/phòng, bộ ảnh và hộp thoại phóng lớn ảnh. Nếu chưa có phiên khi mở `booking.html`, Guest được chuyển sang login; `returnTo` giữ ngày, số khách, loại phòng và danh sách phòng đã chọn.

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

- Gọi `GET /bookings` (lọc theo tài khoản Guest đang đăng nhập từ backend)
- Kiểm tra quyền sở hữu phía client trước khi render (`user_id` khớp tài khoản hiện tại hoặc `null`)
- Hỗ trợ lọc theo trạng thái, link đến hóa đơn, gọi dịch vụ và lịch sử dịch vụ
- Guest hủy booking bằng cách liên hệ lễ tân (chưa có nút tự hủy trên UI dù backend có policy cho `POST /bookings/{id}/cancel`)

### 6.6 Gọi dịch vụ (`pages/services.html`)

- Danh mục dịch vụ: `GET /services` (hiển thị dạng ô nhiều cột theo chiều rộng, cho phép chọn nhiều món cùng số lượng)
- Guest chọn booking đang lưu trú → chọn phòng trong booking → chọn dịch vụ, số lượng và ghi chú
- Tạo đơn: `POST /service-orders` (khóa nút gửi khi đang xử lý và giữ lựa chọn nếu API lỗi)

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

- Yêu cầu đăng nhập; đọc toàn bộ đơn thuộc booking qua `GET /bookings/{id}/service-orders`
- Hiển thị cả đơn chưa thanh toán, đã thanh toán, thanh toán riêng và đã hủy, kể cả sau khi booking đã `checked_out`
- Có lịch sử sau checkout không đồng nghĩa được đặt thêm đơn mới sau khi trả phòng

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

Sơ đồ tương ứng: xem Activity Diagram — Booking Flow trong [SRS (PDF)](SRS_NhomCopyPaste.pdf) và [Báo cáo cuối kỳ (PDF)](52400078_52400263_52400275_52400277_52400286_52400290.pdf).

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
| `GET /bookings`, `GET /bookings/{id}` | Yêu cầu `auth:sanctum`, `active`; `BookingPolicy` giới hạn Guest chỉ xem đơn thuộc tài khoản mình |
| `GET /bookings/{id}/invoice/preview` | Yêu cầu `auth:sanctum`, `active` và kiểm tra sở hữu booking của Guest |
| `GET /bookings/{id}/service-orders` | Yêu cầu `auth:sanctum`, `active`; Guest chỉ xem được đơn dịch vụ của booking mình sở hữu |
| `GET /invoices`, `GET /invoices/{id}` | Yêu cầu `auth:sanctum`, `active`; Guest chỉ xem hóa đơn thuộc booking của mình |
| `POST /bookings/{id}/cancel` | Yêu cầu `auth:sanctum`, `active` và `BookingPolicy::cancel` |
| Check-in / Check-out | Chỉ Receptionist / Admin / Manager |
| `POST /invoices/{id}/close` | Billing / Admin / Manager; luồng checkout qua `/staff/bookings/{id}/checkout` còn cho phép Receptionist |

Middleware `RequireRole` trả `401` nếu chưa xác thực và `403` nếu sai role. Các route `/bookings` và `/invoices` đều đi qua `auth:sanctum` và `active`. Frontend hạn chế hiển thị không thay thế kiểm tra tại backend.

---

## 10. Giới hạn hiện tại cần lưu ý

| Chức năng | Trạng thái |
|---|---|
| Cổng thanh toán trực tuyến (QR/VNPay/MoMo webhook) | ❌ Chưa tích hợp — Guest hiển thị hướng dẫn chuyển khoản demo, Staff xác nhận thu cọc thủ công (`deposit_received_at`) |
| Tự hủy booking phía Guest | ⚠️ API `POST /bookings/{id}/cancel` đã có, UI Guest hướng dẫn liên hệ lễ tân |
| Cập nhật hồ sơ (`profile.html`) | ❌ Chưa có API |
| Đánh giá lưu trú (`review.html`) | ❌ Chưa có API |
| Khôi phục mật khẩu | ➖ Ngoài phạm vi hiện tại (đã gỡ link/trang chưa có API) |
| Hiển thị xác nhận cọc phía Guest | ✅ Đã đồng bộ — đọc `deposit_paid_amount` kèm `deposit_received_at`, loại bỏ đơn `cancelled` khỏi khung hướng dẫn nộp cọc |
| Lọc sức chứa & giữ loại phòng từ Home | ✅ Đã hỗ trợ `guests` và `roomType` qua query string và kiểm tra tổng sức chứa nhiều phòng |
| Lịch sử booking & lịch sử dịch vụ | ✅ `my-bookings.html` gọi `GET /bookings`; `service-history.html` gọi `GET /bookings/{id}/service-orders` |
| Chi tiết hóa đơn theo từng phòng | ✅ Đã hỗ trợ — đọc `invoice_items` hoặc `items` từ hóa đơn và bảng kê preview |

---

## 11. Chạy kiểm thử

Từ gốc repository (cần cài dependency và Chromium một lần ở `HotelReservation/backend/tests/Api` nếu chạy cả browser tests):

```powershell
if (-not $env:TEMP) { $env:TEMP = [System.IO.Path]::GetTempPath() }
node --test HotelReservation/frontend/guest/tests/*.test.cjs
```

Kiểm thử bao gồm: unit test adapter phiên đăng nhập, xác thực đặt phòng/cọc/nhóm dòng hóa đơn và các browser test dùng Chromium với API mock (không thay thế kiểm thử nối backend thật).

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
