# Frontend Guest — tích hợp API

Phạm vi thay đổi chỉ nằm trong `HotelReservation/frontend/guest`. Không thay đổi
controller, route, model, migration hoặc kiểm thử của backend.

## Chạy

Frontend dùng HTML/CSS/JavaScript thuần, không cần npm/build. Từ thư mục gốc repo:

```powershell
python -m http.server 5500 --bind 127.0.0.1
```

Mở `http://127.0.0.1:5500/HotelReservation/frontend/guest/`.
Cấu hình URL API tại `assets/js/guest-config.js`; mặc định là
`http://127.0.0.1:8000/api`. Nhóm backend vận hành API và cấu hình CORS cho origin
frontend. Không có migration nào đi kèm phần Guest này.

## Endpoint thực tế đang dùng

| Thao tác | API |
| --- | --- |
| Đăng ký, đăng nhập | `POST /auth/register`, `POST /auth/login` |
| Xác minh phiên, đăng xuất | `GET /auth/me`, `POST /auth/logout` |
| Danh mục, tìm phòng trống | `GET /rooms`, `GET /rooms/available` |
| Đặt nhiều phòng | Một lần `POST /bookings` với `room_ids`, `check_in_date`, `check_out_date`, `guest_name`, `guest_phone` |
| Đọc lại booking | `GET /bookings/{id}` |
| Tìm hóa đơn đã phát hành của booking | `GET /invoices?search={booking_code}`, lọc đúng `booking_id` rồi đọc `GET /invoices/{id}` |
| Bảng kê chưa phát hành hóa đơn | `GET /bookings/{id}/invoice/preview` |
| Gọi dịch vụ | `POST /service-orders` |

Không còn endpoint tự đề xuất `/guest/*` hoặc dữ liệu mẫu dự phòng. Mật khẩu chỉ
gửi đến API, không lưu. Bearer token và thời hạn theo server nằm trong session của tab.

## Đặt nhiều phòng và xem lại

API hiện tại tạo một booking chứa danh sách `booking_rooms` (cùng nhiều đêm trong
`room_nights`) khi nhận nhiều `room_ids` trong cùng request. Frontend xử lý cả cấu
trúc một booking có `booking_rooms` lẫn mảng kết quả, giữ nguyên ID/mã booking do
server cấp; không tự tạo mã booking giả.

Trang đặt phòng kiểm tra lại phòng trống qua API. Giá trước khi gửi là tạm tính
theo giá cơ bản, chưa gồm phụ thu cuối tuần. Tổng tiền chính thức/cọc yêu cầu trên
hóa đơn được lấy từ booking và hóa đơn server trả về.

Danh sách **Booking của tôi** tải trực tiếp từ `GET /bookings` theo tài khoản Guest
đang đăng nhập (được backend giới hạn theo `user_id`), nên vẫn xem lại được đầy đủ
sau khi đăng xuất/đăng nhập lại hoặc trên thiết bị khác. `bookingReceipts` trong
`sessionStorage` chỉ dùng để gom nhóm điều hướng trong tab hiện tại, không lưu số
tiền hoặc trạng thái giả cục bộ.

## Dịch vụ và hóa đơn

Khách chọn lượt đặt rồi chọn phòng đang lưu trú. Request dịch vụ chứa `booking_id`
của phòng đó, `room_id` và `booking_room_id` nếu server có phân phòng. Phần `items`
chứa `service_id`, `quantity`; danh mục và giá lấy từ `GET /services`.

API danh sách đơn dịch vụ hiện dành cho nhân viên. Guest đọc các dịch vụ đang ghi
vào phòng từ `unpaid_service_orders` của bảng kê. Giao diện ghi rõ đây không phải
lịch sử đầy đủ của các đơn đã hủy/thanh toán riêng.

Hóa đơn đã phát hành đọc dòng `items` (bảng `invoice_items`); bảng kê tạm đọc
`invoice_items`. Frontend nhóm theo `booking_room_id` hoặc `room_id`, giữ khoản
chung riêng, không tự dựng dòng hóa đơn theo giá phòng hiện tại. Nếu một hóa đơn
không tải được thì không hiển thị tổng thiếu như thể đã tải đủ.

## Trạng thái dữ liệu backend

- Chi tiết hóa đơn theo phòng đọc từ `invoice_items` (hoá đơn chính thức và bảng kê tạm).
- Backend chỉ khấu trừ `deposit_amount` khi khoản cọc đã được nhân viên xác nhận thực nhận
  (`deposit_received_at`). Frontend hiển thị theo dữ liệu server trả về, không tự suy
  đoán đã thu cọc từ `deposit_amount` hay trạng thái `confirmed`.
- Phân quyền sở hữu booking/hóa đơn và lịch sử Guest theo tài khoản được backend thực
  hiện bằng Sanctum + `BookingPolicy` / `InvoicePolicy`.
- Đã gỡ giao diện phục hồi mật khẩu vì chưa có API hỗ trợ.
- Cập nhật hồ sơ và đánh giá chưa có API; frontend không báo thành công giả.
  Hồ sơ hiển thị dữ liệu từ `/auth/me`.

## Kiểm tra

```powershell
node --test HotelReservation/frontend/guest/tests/*.test.cjs
```

Kiểm tra adapter/phiên/nhóm dòng hóa đơn dùng fixture kiểm thử. Đã kiểm tra trình
duyệt với API chạy từ bản sao nguyên trạng nhánh `Khang`: đăng ký, chọn hai phòng,
tạo booking, gọi dịch vụ cho phòng 102, bảng kê và hóa đơn chính thức có chi tiết
đúng phòng. Database và bản sao API kiểm thử tách riêng trong `tests/.runtime/`
(được Git bỏ qua), không thay đổi mã nguồn hoặc database backend ứng dụng.
