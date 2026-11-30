# Frontend Guest — Guest Portal

Giao diện phía khách hàng của **Hotel Reservation & Guest Service Management Platform**.
Xây dựng bằng HTML/CSS/JavaScript thuần — không dùng framework hay build tool.

Tài liệu kỹ thuật đầy đủ: [`docs/FRONTEND_GUIDE.md`](../../../docs/FRONTEND_GUIDE.md)

---

## Chạy Guest Portal

Frontend không cần npm hay build. Chuẩn bị và chạy backend theo [Frontend Guide](../../../docs/FRONTEND_GUIDE.md#2-khởi-động-guest-portal), giữ API chạy tại `http://127.0.0.1:8000`. Tài khoản Guest seed: `guest@hotel.example.test` / `Password@123` (chỉ dùng local).

Mở PowerShell thứ hai tại **thư mục gốc repository**:

```powershell
php -S 127.0.0.1:5500 -t .\HotelReservation\frontend
```

Mở trình duyệt tại:

```
http://127.0.0.1:5500/guest/
```

> Phải chạy qua HTTP server — không mở file trực tiếp bằng `file://`.

---

## Cấu hình URL API

Chỉnh sửa tại [`assets/js/guest-config.js`](assets/js/guest-config.js):

```js
window.GUEST_API_BASE_URL = "http://127.0.0.1:8000/api";
```

Thay đổi giá trị này khi backend chạy ở host/port khác.

Các endpoint trong bảng dưới được nối với URL API này (đã bao gồm `/api`).

Home và tìm phòng mở được khi chưa đăng nhập. Bước xác nhận đặt phòng yêu cầu tài khoản Guest; đăng nhập xong sẽ quay lại lựa chọn phòng đang có.

---

## Các màn hình và API tương ứng

| Màn hình | File | API chính |
|---|---|---|
| Trang chủ | `index.html` | `GET /rooms` |
| Tìm phòng trống | `pages/rooms.html` | `GET /rooms/available` |
| Xác nhận đặt phòng | `pages/booking.html` | `POST /bookings` |
| Hóa đơn / bảng kê | `pages/invoice.html` | `GET /bookings/{id}/invoice/preview`, `GET /invoices/{id}` |
| Danh sách booking | `pages/my-bookings.html` | `GET /bookings/{id}` (nhiều lần) |
| Gọi dịch vụ | `pages/services.html` | `GET /services`, `POST /service-orders` |
| Lịch sử dịch vụ | `pages/service-history.html` | `GET /bookings/{id}/invoice/preview` |
| Thông tin tài khoản | `pages/profile.html` | `GET /auth/me` |
| Đánh giá | `pages/review.html` | ❌ Chưa có API |
| Đăng nhập | `auth/login.html` | `POST /auth/login` |
| Đăng ký | `auth/register.html` | `POST /auth/register` |

---

## Luồng đặt phòng (tóm tắt)

```
Tìm phòng (rooms.html)
  → Chọn ≥1 phòng → Xác nhận (booking.html)
  → POST /bookings → Nhận mã booking ngay lập tức
  → Xem bảng kê tạm tính (invoice.html)
  → [Nếu có yêu cầu cọc] Lễ tân xác nhận đã thu cọc qua Staff Portal
  → [Lễ tân] Check-in → booking: checked_in
  → Gọi dịch vụ (services.html) ← tùy chọn
  → [Lễ tân] Đóng hóa đơn → xem hóa đơn chính thức (invoice.html)
```

**Lưu ý quan trọng:** Mã booking được tạo ngay sau `POST /bookings` — không cần thu cọc trước. Lễ tân ghi nhận đã thu cọc qua `POST /staff/bookings/{id}/deposit`. Booking có yêu cầu cọc chỉ được check-in sau khi xác nhận; check-in còn kiểm tra trạng thái booking và phòng. Thao tác xác nhận này không chứng minh có thanh toán trực tuyến.

Xem [Activity Diagram (PDF, A3 dọc)](../../../docs/uml-activity-booking.pdf).

---

## Giới hạn hiện tại

| Chức năng | Trạng thái |
|---|---|
| **Lịch sử booking đầy đủ** (sau đăng xuất / thiết bị khác) | ❌ Chưa có — `My Bookings` chỉ lưu ID booking trong phiên trình duyệt hiện tại |
| **Phục hồi mật khẩu** | ❌ Chưa có API — form hiển thị nhưng chưa hoạt động |
| **Cập nhật hồ sơ** | ❌ Chưa có API |
| **Đánh giá lưu trú** | ❌ Chưa có API |
| **Lọc số khách / loại phòng từ Home** | Chưa lọc sức chứa theo `guests`; khi tìm bằng ngày từ Home cần chọn lại loại phòng tại màn hình tìm kiếm |
| **Trạng thái cọc** | Guest đọc `deposit_status` / `deposit_paid_amount`; Staff ghi `deposit_received_at`. Guest chưa chuyển đổi trường này nên có thể chưa hiển thị xác nhận dù Staff đã thu cọc |
| **Chi tiết hóa đơn theo phòng** | Đã có trên `main`; adapter đọc `invoice_items` hoặc `items` của hóa đơn, nhóm theo `booking_room_id` / `room_id` |

---

## Kiểm thử

```powershell
node --test HotelReservation/frontend/guest/tests/*.test.cjs
```

---

Xem thêm: [`docs/FRONTEND_GUIDE.md`](../../../docs/FRONTEND_GUIDE.md) — cấu trúc JavaScript, vai trò từng file, phân quyền backend, thứ tự tải script.
