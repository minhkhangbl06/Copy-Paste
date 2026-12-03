# Kịch bản demo hệ thống Hotel Reservation — Nhóm Copy-Paste

- **Video Demo (YouTube):** <https://youtu.be/AAl8QxCA4rU?si=tt0ZZgy8AMF5_PSn>

Chạy toàn bộ luồng nghiệp vụ trên laptop thuyết trình theo [hướng dẫn Staff Portal](../HotelReservation/frontend/staff/README.md). Mở [Guest](http://127.0.0.1:5500/guest/) và [Staff](http://127.0.0.1:5500/staff/login.html) trong hai cửa sổ trình duyệt. API chạy tại `http://127.0.0.1:8000`. Dùng tab **Network → Fetch/XHR** khi cần đối chiếu HTTP status và dữ liệu trả về.

## Chuẩn bị

- Dùng cơ sở dữ liệu demo đã seed. Chọn ngày nhận phòng là ngày demo và ngày trả phòng sau hai đêm. Chọn hai phòng còn trống trong cả khoảng này và đang ở trạng thái **Trống – sạch**. Chạy thử trước trên chính laptop thuyết trình.
- Dùng Guest `guest@hotel.example.test`, lễ tân `receptionist@hotel.example.test` và buồng phòng `housekeeping@hotel.example.test`. Mật khẩu seed là `Password@123`. Lễ tân có thể xử lý cả hàng đợi dịch vụ.
- Ghi lại mã booking và hai số phòng sau bước 2. Các endpoint có `{id}` dùng ID số do API trả về. Ghi lại ID đơn dịch vụ và công việc dọn khi đến bước tương ứng.
- Dùng dữ liệu thực tế trên màn hình để đối chiếu tiền phòng và cọc. Giá đêm có thể thay đổi theo phòng và ngày.

## 10 bước trình diễn

Các endpoint bên dưới có cùng địa chỉ gốc `http://127.0.0.1:8000`.

| Bước | Người thao tác và hành động | Endpoint | Kết quả cần thấy |
|---|---|---|---|
| 1 | **Guest** đăng nhập, tìm phòng cho hai đêm và chọn hai phòng còn khả dụng. | `POST /api/auth/login` · `GET /api/rooms/available?check_in_date=YYYY-MM-DD&check_out_date=YYYY-MM-DD` | HTTP 200. Danh sách trả về có hai phòng đã chọn. |
| 2 | **Guest** điền thông tin khách và xác nhận booking chứa cả hai phòng, rồi xem hướng dẫn cọc demo trên trang hóa đơn/chi tiết. | `POST /api/bookings` · `GET /api/bookings/{id}/invoice/preview` | HTTP 201. Có một mã booking, hai dòng phòng, tổng tiền phòng, khoản cọc yêu cầu và thông báo "Đã ghi nhận đặt phòng — chưa xác nhận nhận cọc" (chưa thanh toán trực tuyến). Lưu mã để tra cứu. |
| 3 | **Lễ tân** mở Dashboard, rồi vào **Quản lý đặt phòng** và tìm theo mã vừa tạo. | `GET /api/rooms` · `GET /api/staff/bookings` | HTTP 200. Booking ở trạng thái `confirmed` và cả hai số phòng hiển thị trong cùng một đơn. Có nút **Xác nhận đã thu cọc** trong chi tiết booking (nếu chưa thu). |
| 4 | **Lễ tân** xác nhận thu cọc (tại chi tiết booking hoặc trong hộp thoại **Check-in / Check-out**) rồi xác nhận nhận phòng. Sau đó Guest tải lại trang sẽ thấy trạng thái đã nhận đủ cọc. | `POST /api/staff/bookings/{id}/deposit` · `POST /api/staff/bookings/{id}/check-in` | HTTP 200. Có `deposit_received_at`, booking chuyển `checked_in`, cả hai phòng chuyển `occupied`. |
| 5 | **Guest** mở booking đang lưu trú, chọn phòng thứ hai và gọi **2 lon Coca Cola** theo danh mục seed. | `GET /api/services` · `POST /api/service-orders` | Tạo đơn trả HTTP 201. Đơn có `booking_room_id` của phòng thứ hai, trạng thái `pending` và tiền dịch vụ **50.000 ₫**. |
| 6 | **Lễ tân** vào **Dịch vụ phòng**, tiếp nhận, bắt đầu xử lý rồi đánh dấu đã phục vụ. Guest có thể xem lại ở **Lịch sử dịch vụ**. | `GET /api/service-orders` · `PATCH /api/service-orders/{id}/status` · `GET /api/bookings/{id}/service-orders` | Các lần cập nhật trả HTTP 200. Trạng thái lần lượt là `confirmed`, `in_progress` và `delivered`. Đơn vẫn gắn với phòng thứ hai và hiển thị trong lịch sử dịch vụ kể cả sau checkout. |
| 7 | **Lễ tân** mở bảng kê checkout, đối chiếu tiền phòng, dịch vụ, cọc, VAT và khoản còn phải thu. Chọn tiền mặt và xác nhận đúng số tiền trên bảng kê. | `GET /api/staff/bookings/{id}/checkout` · `POST /api/staff/bookings/{id}/checkout` | Bảng kê có tiền dịch vụ **50.000 ₫**. Xác nhận trả HTTP 200 và tạo một hóa đơn chung trạng thái `paid`, có `closed_at`. Booking chuyển `checked_out`. |
| 8 | **Buồng phòng** mở **Housekeeping Board** sau checkout và tìm hai số phòng. | `GET /api/rooms` · `GET /api/staff/housekeeping/tasks` | HTTP 200. Hai phòng ở trạng thái `dirty` và mỗi phòng có một task `pending` riêng. |
| 9 | **Buồng phòng** bắt đầu rồi hoàn tất dọn phòng thứ hai. Mở lịch sử của phòng đó. | `PATCH /api/staff/housekeeping/tasks/{id}` với `in_progress` rồi `done` | HTTP 200. Lịch sử có sự kiện bắt đầu và hoàn tất. Phòng thứ hai chuyển `available`, phòng thứ nhất vẫn chờ dọn. |
| 10 | **Guest** dùng phiên đã đăng nhập gọi thử endpoint danh sách booking của Staff. | `GET /api/staff/bookings` với Bearer token của Guest | HTTP 403 Forbidden. API từ chối đọc danh sách Staff. |

Ở bước 10, có thể gọi bằng công cụ thử API với token Guest đã nhận từ lần đăng nhập demo. Giữ token trong phiên thử, tránh chiếu nó trên màn hình.

Trong phiên bản hiện hành, thao tác **Hoàn tất** (`done`) của buồng phòng cập nhật trực tiếp trạng thái phòng sang `available` và ghi nhận sự kiện trong bảng `housekeeping_events`.
