# Guest Portal — Giao diện khách hàng

Giao diện khách của Hotel Reservation & Guest Service Management Platform, dùng HTML/CSS/JavaScript thuần và kết nối Laravel REST API. Không cần npm/build để mở các trang; npm/Chromium chỉ cần khi chạy kiểm thử.

## Khởi chạy

Chạy backend theo [README dự án](../../../README.md#chạy-dự-án-đã-cài-đặt), giữ API ở `http://127.0.0.1:8000/api`.

Mở terminal thứ hai tại **gốc repository**:

```powershell
php -S 127.0.0.1:5500 -t HotelReservation/frontend
```

Mở <http://127.0.0.1:5500/guest/index.html>. Có thể dùng VS Code Live Server thay PHP server; đường dẫn phụ thuộc server root, xem README dự án. Không mở HTML bằng `file://`.

Cấu hình backend tại [assets/js/guest-config.js](assets/js/guest-config.js):

```js
window.GUEST_API_BASE_URL = "http://127.0.0.1:8000/api";
```

Đổi cấu hình này khi host/cổng backend thay đổi, không cần đổi khi riêng frontend chuyển từ cổng 5500 sang 5501. Tài khoản Guest mẫu: `guest@hotel.example.test` / `Password@123`, chỉ có khi môi trường đã nạp dữ liệu mẫu.

## Cấu trúc chính

```text
guest/
├── assets/
│   ├── css/                       # CSS giao diện
│   ├── images/                    # Ảnh tĩnh
│   └── js/
│       ├── guest-config.js        # API base URL
│       ├── guest-api.js           # HTTP, định dạng và adapter dữ liệu
│       ├── guest-session.js       # Phiên Guest và xác minh tài khoản
│       ├── guest-reservations.js  # Chọn/đặt/đọc booking, hóa đơn và dịch vụ
│       ├── guest-app.js           # Xử lý các trang nghiệp vụ
│       ├── home.js                # Trang chủ và form tìm phòng
│       └── home-catalog.js        # Danh mục phòng trang chủ
├── auth/                          # Đăng nhập, đăng ký
├── components/                    # Thành phần HTML dùng chung
├── css/, js/                      # Tài nguyên bổ sung hiện có
├── pages/                         # Các trang phòng, booking, dịch vụ, hóa đơn
├── tests/                         # Node tests và browser tests
├── index.html
└── README.md
```

## Màn hình và API chính

Các đường dẫn API dưới đây được nối vào base URL đã gồm `/api`. Chi tiết quyền và payload xem [API.md](../../../API.md).

| Màn hình | File | API chính |
| --- | --- | --- |
| Trang chủ | `index.html` | `GET /rooms`, `GET /settings/hero-image` |
| Tìm/chọn phòng trống | `pages/rooms.html` | `GET /rooms`, `GET /rooms/available` |
| Chi tiết phòng và ảnh hạng | `pages/room-detail.html` | `GET /rooms/{id}` |
| Đặt nhiều phòng/nhiều đêm | `pages/booking.html` | Một request `POST /bookings` với `room_ids` và `guests` |
| Booking của tôi | `pages/my-bookings.html` | `GET /bookings`, được giới hạn theo tài khoản Guest |
| Chi tiết booking | `pages/booking-detail.html` | `GET /bookings/{id}` |
| Hóa đơn/bảng kê | `pages/invoice.html` | `GET /invoices?search=...`, `GET /invoices/{id}`, `GET /bookings/{id}/invoice/preview` |
| Dịch vụ/giỏ hàng | `pages/services.html`, `pages/food-menu.html`, `pages/food-cart.html` | `GET /services`, `POST /service-orders` |
| Lịch sử dịch vụ | `pages/service-history.html` | `GET /bookings/{id}/service-orders` |
| Hồ sơ | `pages/profile.html` | `GET /auth/me`; chưa có API cập nhật |
| Đánh giá | `pages/review.html` | Chưa có API lưu đánh giá |
| Đăng nhập/đăng ký | `auth/login.html`, `auth/register.html` | `POST /auth/login`, `POST /auth/register` |

Token/thời hạn phiên được giữ trong session của tab; mật khẩu không được lưu ở frontend. Backend xác minh token, trạng thái tài khoản và quyền sở hữu booking/hóa đơn; frontend không thay thế các kiểm tra đó.

## Luồng đặt phòng

1. Chọn ngày nhận/trả, số khách và hạng phòng từ trang chủ hoặc danh sách phòng.
2. Các tiêu chí `checkIn`, `checkOut`, `guests`, `roomType` được giữ khi đi qua chi tiết phòng rồi quay lại. Hạng hết chỗ không tự đổi sang tất cả.
3. Chọn một hoặc nhiều phòng. Danh sách có thể gồm phòng sức chứa nhỏ hơn số khách để chọn ghép; nút tiếp tục chỉ mở khi tổng sức chứa đủ.
4. Trang đặt phòng kiểm tra lại lịch trống. Guest đăng nhập rồi gửi một `POST /bookings` cho toàn bộ phòng; server kiểm tra sức chứa, lịch và giá, lưu một booking nhiều phòng/đêm trong transaction.
5. Xem booking và bảng kê tại trang hóa đơn. Có mã booking không đồng nghĩa đã nhận cọc.
6. Khi có yêu cầu cọc, Guest xem số tiền còn thiếu và hướng dẫn demo. Staff đối chiếu rồi xác nhận thu cọc trước check-in; chưa tích hợp chuyển tiền/webhook thật.
7. Khi đã check-in, Guest chọn đúng phòng thuộc booking để gọi dịch vụ; Staff xử lý đơn, thanh toán và checkout.

Giá trước khi đặt chỉ tạm tính theo giá cơ bản, chưa gồm phụ thu cuối tuần. Giá/cọc chính thức lấy từ server. Nếu mất response và chưa rõ booking đã được tạo hay chưa, không gửi lại ngay; xem Booking của tôi hoặc liên hệ khách sạn để kiểm tra.

**Booking của tôi lấy danh sách từ API**, nên không phụ thuộc danh sách ID trong phiên trình duyệt: đăng nhập lại hoặc dùng thiết bị khác vẫn xem được booking của tài khoản. `bookingReceipts` trong `sessionStorage` chỉ hỗ trợ gom nhóm điều hướng, không tạo số tiền/trạng thái giả.

## Cọc, dịch vụ và hóa đơn

- Cọc yêu cầu là `deposit_amount`; cọc thực nhận chỉ lấy `deposit_paid_amount` khi có `deposit_received_at`. Không suy đã nhận cọc từ trạng thái booking `confirmed`.
- Hướng dẫn nộp cọc chỉ hiện cho booking pending/confirmed còn thiếu cọc, không yêu cầu nộp thêm cho booking đã hủy. Thông tin chuyển khoản chỉ phục vụ demo, không chuyển tiền thật.
- Ảnh được quản lý theo hạng phòng tại Dashboard Staff; các phòng cùng hạng dùng chung bộ ảnh. Seed chưa tạo sẵn bộ ảnh hạng.
- Danh mục chọn món chỉ gồm dịch vụ đang cung cấp. Request đặt dịch vụ chứa `booking_id`, phòng (`room_id`/`booking_room_id`) và `items` gồm `service_id`, `quantity`; server chốt giá, không lấy giá do client tự gửi.
- `GET /service-orders` vẫn dành cho Staff. Guest dùng `GET /bookings/{id}/service-orders`, được kiểm tra quyền sở hữu, để xem cả đơn đã thanh toán, trả riêng và đã hủy. Lịch sử vẫn xem được sau checkout; gọi thêm món vẫn chỉ khi đang lưu trú. Lịch sử không phụ thuộc danh sách chưa thanh toán của bảng kê và không làm thay đổi hóa đơn.
- Chi tiết tiền phòng/dịch vụ đọc từ `items` hoặc `invoice_items`, nhóm theo `booking_room_id`/`room_id`; không dựng lại lịch sử bằng giá phòng hiện tại. Khi một hóa đơn tải lỗi, không trình bày tổng thiếu như đã tải đủ.
- Hóa đơn phân biệt tổng trước cọc, cọc khấu trừ, phải trả sau cọc, đã trả phần sau cọc, còn phải thu và tổng thu gồm cọc. Lịch sử payment hóa đơn chỉ là phần sau cọc, không phải khoản thu cọc mới.

## Giới hạn hiện tại

- Guest liên hệ lễ tân để hủy/thay đổi booking; chưa có nút tự hủy trên giao diện.
- Khôi phục mật khẩu đã gỡ khỏi giao diện do chưa có backend, không còn form recovery chờ hoạt động.
- Sửa hồ sơ/đánh giá chưa có API lưu; giao diện không báo thành công giả.
- Xem ảnh phóng lớn, tỷ lệ ảnh desktop và bố cục thẻ phòng còn trong danh sách cải thiện giao diện.

## Kiểm thử

Chạy từ **gốc repository**. Cài dependency/Chromium một lần vì có test mở browser với API mock:

```powershell
npm --prefix HotelReservation/backend/tests/Api ci
Push-Location HotelReservation/backend/tests/Api
npx playwright install chromium
Pop-Location
```

Sau đó:

```powershell
if (-not $env:TEMP) { $env:TEMP = [System.IO.Path]::GetTempPath() }
node --test HotelReservation/frontend/guest/tests/*.test.cjs
```

Các fixture/API mock kiểm tra giao diện và adapter, không chứng minh toàn bộ browser nối Laravel thật. Xem [hướng dẫn test chung](../../../README.md#kiểm-thử) để chạy backend và Playwright API trên DB tạm riêng. Không reset/seed database demo để chạy các test này.

## Tài liệu nhóm

Giữ các tài liệu đã có trên `main` để tra cứu thiết kế và trình diễn:

- [Frontend Guide](../../../docs/FRONTEND_GUIDE.md).
- [Đặc tả yêu cầu & Sơ đồ Activity đặt phòng (SRS)](../../../docs/SRS_NhomCopyPaste.pdf).
- [Kịch bản demo](../../../docs/DEMO_SCRIPT.md).

Một số mô tả trong các tài liệu này thuộc phiên bản cũ. Với HotelUpdate, lịch sử booking đã lấy từ API, tiêu chí tìm kiếm được giữ qua điều hướng, cọc đọc theo dữ liệu thực nhận và giao diện khôi phục mật khẩu đã được gỡ. README này và [API.md](../../../API.md) mô tả hành vi hiện tại; không dùng giới hạn cũ để thay thế mã đang chạy.
