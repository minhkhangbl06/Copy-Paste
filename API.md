# API Hệ thống Quản lý Khách sạn (Laravel 12)

Backend dùng **PHP 8.2+**, **Laravel 12**, **Laravel Sanctum** và cơ sở dữ liệu qua Laravel Migrations (mặc định SQLite cho phát triển/kiểm thử; có thể cấu hình MySQL/SQL Server qua `.env`).

> **Lưu ý về file SQL ở thư mục gốc:** `hotel_database_sqlserver.sql` là bản thiết kế tham khảo (ERD/SQL Server) độc lập; schema chạy thực tế của ứng dụng được quản lý qua `HotelReservation/backend/database/migrations/`.

## Cài đặt & Khởi chạy

Từ thư mục `HotelReservation/backend`:

1. Cài dependencies và cấu hình môi trường:

   ```powershell
   composer install
   copy .env.example .env
   php artisan key:generate
   ```

   *(Trên Windows có thể chạy `setup.bat` để thực hiện an toàn bằng `php artisan migrate --force` mà không xóa dữ liệu hiện có. Chỉ chạy `reset-demo.bat` khi muốn xóa toàn bộ database để nạp lại dữ liệu mẫu.)*

2. Chạy migration & dữ liệu mẫu (khi khởi tạo môi trường demo mới):

   ```powershell
   php artisan migrate --seed
   ```

3. Khởi động HTTP API:

   ```powershell
   php artisan serve
   ```

   Mặc định API chạy tại `http://127.0.0.1:8000/api`.

## Tài khoản mẫu (`DatabaseSeeder` / `RoleAndUserSeeder`)

Tất cả tài khoản mẫu dùng mật khẩu `Password@123` (trừ `admin@hotel.com` dùng `password`):

| Email | Vai trò (`role`) |
| --- | --- |
| `guest@hotel.example.test` | `guest` |
| `guest2@hotel.example.test` | `guest` |
| `receptionist@hotel.example.test` | `receptionist` |
| `billing@hotel.example.test` | `billing` |
| `housekeeping@hotel.example.test` | `housekeeping` |
| `service@hotel.example.test` | `service_staff` |
| `admin@hotel.example.test` | `admin` |

## Định dạng phản hồi chuẩn

- Thành công: `{ "status": "success", "message": "...", "data": ... }`
- Lỗi: `{ "status": "error", "message": "..." }` (kèm `errors` khi lỗi validate `422`).

## Danh sách Endpoint (`HotelReservation/backend/routes/api.php`)

### 1. Xác thực (`/api/auth`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `POST /api/auth/register` | Công khai (throttle 10/15 phút). JSON `name`, `email`, `password` (8–72 bytes), `phone` (tùy chọn). Không nhận `role`; luôn tạo `guest` trạng thái `ACTIVE`, trả `201`. |
| `POST /api/auth/login` | Công khai (`throttle:login`: 30 lần/15 phút theo IP và 10 lần/15 phút theo tài khoản). JSON `email`, `password`. Trả `200` với `access_token`, `token_type: "Bearer"`, `expires_in: 28800`, `user`. |
| `GET /api/auth/me` | `auth:sanctum`, `active`. Trả thông tin tài khoản hiện tại (`Cache-Control: no-store`). |
| `POST /api/auth/logout` | `auth:sanctum`, `active`. Thu hồi token hiện tại, trả `204`. |

### 2. Phòng & Trạng thái phòng (`/api/rooms`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/rooms` | Công khai. Danh sách phòng kèm `roomType` (lọc theo `room_type`, `status`). |
| `GET /api/rooms/available` | Công khai. Query `check_in_date`, `check_out_date`, `room_type` (tùy chọn). Trả phòng `is_active = true`, không `maintenance` và không trùng lịch giữ chỗ. |
| `GET /api/rooms/{id}` | Công khai. Chi tiết phòng. |
| `PATCH /api/rooms/{id}/status` | `housekeeping`, `admin`, `manager` (`auth:sanctum`, `active`). Đổi trạng thái phòng (`clean`/`available`, `dirty`/`cleaning`, `maintenance` chỉ cho `admin`). Chặn khi phòng `occupied` hoặc còn `housekeeping_tasks` đang mở. |

### 3. Đặt phòng & Vòng đời lưu trú (`/api/bookings` & `/api/staff/bookings`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/bookings` | `guest`, `receptionist`, `billing`, `admin`, `manager` (`auth:sanctum`, `active`). `guest` chỉ xem đơn có `user_id` của chính mình (`BookingPolicy`). |
| `POST /api/bookings` | `guest`, `receptionist`, `billing`, `admin`, `manager`. Dùng chung `BookingCreationService`: tạo booking một hoặc nhiều phòng (`room_ids`, `check_in_date`, `check_out_date`, `guest_name`, `guest_phone`, `guest_email`, `guests`, `notes`), kiểm tra `is_active`, tổng sức chứa (`max_guests`), chốt giá từng đêm vào `booking_rooms` + `room_nights`. |
| `GET /api/bookings/{id}` | Theo `BookingPolicy::view`. Chi tiết booking kèm phòng, dịch vụ, hóa đơn. |
| `PATCH /api/bookings/{id}` | Theo `BookingPolicy::update`. Sửa đơn chưa `checked_in`/`checked_out`/`cancelled`; chặn chuyển `check_in_date` về quá khứ (`422`), kiểm tra `is_active` (`409`) và sức chứa theo `guests` (hoặc `guests` đã lưu). |
| `POST /api/bookings/{id}/cancel` | Theo `BookingPolicy::cancel`. Chỉ hủy được đơn `pending` hoặc `confirmed`, tính hoàn cọc theo mốc 48h/24h (giờ `Asia/Ho_Chi_Minh`) và xóa `room_nights` giữ chỗ. |
| `POST /api/bookings/{id}/check-in` | `receptionist`, `admin`, `manager`. Yêu cầu đã xác nhận cọc (`deposit_received_at`) nếu có cọc và toàn bộ phòng đang `is_active = true` và `available`. |
| `POST /api/bookings/{id}/check-out` | `receptionist`, `admin`, `manager`. Dùng chung `BookingLifecycleService::finalizeCheckout()`: yêu cầu hóa đơn hợp lệ đã thanh toán đủ, không còn đơn dịch vụ `pending`/`confirmed`/`in_progress` hoặc đơn trả riêng chưa thanh toán; đóng hóa đơn, giải phóng `room_nights`, chuyển phòng sang `dirty` và tạo `housekeeping_tasks`. |
| `GET /api/staff/bookings`, `GET /api/staff/bookings/{id}`, `POST /api/staff/bookings` | `receptionist`, `admin`, `manager`. Quản lý đặt phòng quầy lễ tân; `POST` dùng chung `BookingCreationService` (lưu cả `booking_rooms` + `room_nights`). |
| `POST /api/staff/bookings/{id}/deposit` | `receptionist`, `admin`, `manager`. Xác nhận đã nhận tiền cọc (`deposit_received_at`). |
| `POST /api/staff/bookings/{id}/check-in` | `receptionist`, `admin`, `manager`. Dùng chung `BookingLifecycleService::checkIn`. |
| `GET /api/staff/bookings/{id}/checkout` | `receptionist`, `admin`, `manager`. Xem trước bảng kê checkout (kèm `blocking_service_orders`). |
| `POST /api/staff/bookings/{id}/checkout` | `receptionist`, `billing`, `admin`, `manager`. Tính lại hóa đơn, lưu `invoice_items`, thu phần còn lại và hoàn tất checkout trong cùng 1 transaction qua `BookingLifecycleService::finalizeCheckout()` (rollback toàn bộ nếu còn đơn dịch vụ cản checkout). |

### 4. Dịch vụ & Đơn dịch vụ (`/api/services`, `/api/service-orders`, `/api/staff/service-orders`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/services`, `GET /api/services/{id}` | Công khai. Danh mục và chi tiết dịch vụ. |
| `GET /api/staff/services` | `admin`, `manager` active. Danh sách quản trị cả dịch vụ ngừng phục vụ; lọc `search`, `category`, `is_available=0/1`; trả `categories` và `capabilities` cho từng dịch vụ. |
| `POST /api/services` | `admin`, `manager` active. Tạo dịch vụ mới. |
| `PATCH /api/services/{id}` | `admin`, `manager` active. Sửa từng trường; có bất kỳ dòng đơn dịch vụ nào thì khóa tên/đơn vị, kể cả đơn đã hủy/đã giao và lượt ở hoàn tất. Gửi nguyên tên/đơn vị hiện có vẫn sửa các trường khác được. |
| `DELETE /api/services/{id}` | `admin`, `manager` active. Chỉ xóa dịch vụ chưa có bất kỳ dòng đơn nào, active hoặc inactive; không xóa/null dữ liệu con. Bị dùng hoặc xung đột FK đã biết trả `409`, không tồn tại trả `404`. |
| `GET /api/service-orders` | `service_staff`, `receptionist`, `admin`, `manager`. Danh sách đơn dịch vụ. |
| `POST /api/service-orders` | `guest`, `receptionist`, `admin`, `manager`. Kiểm tra quyền sở hữu booking, trạng thái `checked_in`, phòng thuộc booking đang `occupied`, và dịch vụ `is_available = true` trong transaction. |
| `POST /api/staff/service-orders` | `receptionist`, `admin`, `manager`. Dùng chung luồng tạo đơn dịch vụ chặt như trên (yêu cầu chỉ định phòng). |
| `PATCH /api/service-orders/{id}/status` | `service_staff`, `receptionist`, `admin`, `manager`. Cập nhật trạng thái phục vụ. |
| `POST /api/service-orders/{id}/pay` | `billing`, `receptionist`, `admin`, `manager`. Thanh toán riêng một đơn dịch vụ. |

Danh mục dịch vụ không thay schema. `name` trim, bắt buộc, tối đa 255; `category` nullable tối đa 100; `price` không âm, tối đa 9999999999.99 và 2 chữ số thập phân; `unit` trim không rỗng tối đa 50 (bỏ qua khi tạo dùng mặc định “lần”); `description` nullable; `is_available` boolean. Không ép tên duy nhất. PATCH dùng chung validation tạo, chỉ kiểm tra trường gửi. Giá/nhóm/mô tả/tình trạng vẫn sửa khi đã có đơn; không sửa giá từng món, tổng đơn, hóa đơn, payment hoặc thuế cũ. Nhóm/mô tả là thông tin hiện tại, không phải lịch sử; muốn đổi tên/đơn vị sau sử dụng thì ngừng dịch vụ cũ và tạo mới.

GET công khai giữ `search`, `category`, mặc định chỉ available và `all=1` xem cả ngừng phục vụ; không trả capabilities hoặc quyền quản trị. Guest/Staff picker dùng GET mặc định. `all=1` không cấp quyền mutate. PATCH/DELETE lấy khóa Service trong transaction trước khi đọc lại quan hệ; tạo SO dùng cùng khóa Service trước kiểm tra available/lấy giá server/tạo item. Mất/ngừng dịch vụ khi tạo SO trả `422` thân thiện và rollback toàn bộ đơn nhiều món. Các đơn đã có vẫn xem/xử lý sau ngừng theo ràng buộc trạng thái/checkout/paid hiện có. Test SQLite kiểm tra lock intent và hai thứ tự tuần tự, không chứng minh row-lock concurrency MySQL/SQL Server.

### 5. Hóa đơn, Thanh toán & Buồng phòng (`/api/invoices`, `/api/bookings/{booking_id}/*`, `/api/staff/housekeeping/tasks`)

| Phương thức & đường dẫn | Quyền & mô tả |
| --- | --- |
| `GET /api/bookings/{booking_id}/invoice/preview` | `guest` (chủ booking), `receptionist`, `billing`, `admin`, `manager`. Bảng kê chi tiết từng đêm, dịch vụ, phụ thu trả muộn (theo tổng giá các phòng trong `booking_rooms`), chỉ khấu trừ cọc đã xác nhận nhận. |
| `POST /api/bookings/{booking_id}/late-checkout` | `billing`, `receptionist`, `admin`, `manager`. Tính phụ thu trả muộn theo múi giờ `Asia/Ho_Chi_Minh` (ân hạn đến 12:30; 30% đến 15:00; 50% đến 18:00; 100% sau 18:00). |
| `POST /api/bookings/{booking_id}/invoice` | `billing`, `receptionist`, `admin`, `manager`. Xuất hoặc tính lại hóa đơn còn mở (kể cả sau khi đã thu một phần); chặn `409` nếu hóa đơn đã đóng/đã hủy hoặc tổng mới thấp hơn số tiền đã thu. |
| `GET /api/invoices`, `GET /api/invoices/{id}` | `guest` (chỉ hóa đơn của mình), `billing`, `receptionist`, `admin`, `manager`. |
| `POST /api/invoices/{id}/pay` | `billing`, `receptionist`, `admin`, `manager`. Ghi nhận thanh toán (`cash`, `credit_card`, `bank_transfer`, `vnpay`, `momo`), hỗ trợ `transaction_code` duy nhất để chống ghi trùng khi gửi lại, chặn vượt số dư hoặc hóa đơn đã trả đủ. |
| `POST /api/invoices/{id}/close` | `billing`, `admin`, `manager`. Đóng hóa đơn đã thu đủ và hoàn tất checkout qua `BookingLifecycleService`. |
| `GET /api/staff/housekeeping/tasks`, `PATCH /api/staff/housekeeping/tasks/{id}` | `housekeeping`, `receptionist` (chỉ xem), `admin`, `manager`. Theo dõi và hoàn tất dọn phòng (`pending` → `in_progress` → `done`). |

## Kiểm thử

```powershell
# PHPUnit (Unit + Feature)
cd HotelReservation/backend
php artisan test

# Guest frontend JS tests
cd HotelReservation/frontend/guest
node --test tests/*.test.cjs

# Playwright API tests
cd HotelReservation/backend
npm --prefix tests/Api test
```

## Tổng tiền thu từ lưu trú đã hoàn tất

`GET /api/staff/reports/completed-stay-receipts` là API chỉ đọc, yêu cầu `auth:sanctum`, tài khoản active và role `receptionist,billing,admin,manager`. Không cấp thêm quyền đọc chi tiết service-orders cho billing.

Phạm vi **toàn thời gian**, không lọc kỳ. Chỉ cộng booking `checked_out` có invoice `paid`, `closed_at` và đủ chứng từ khớp: cọc thực nhận `Booking::confirmedDepositAmount()` một lần + tổng Payment `success` của invoice + tổng Payment `success` của dịch vụ trả riêng (`charge_to_room=false`, `is_paid=true`, không cancelled). Các đợt thanh toán trước khi tất toán vẫn được cộng; không cộng thêm tổng invoice/SO, không dùng cọc yêu cầu và không suy đoán khoản thu từ cờ paid. Invoice tổng 0 không cần payment.

Response `{status:"success",data:{scope:"all_time",complete:true,checked_out_bookings_count:2,verified_bookings_count:2,reconciliation_bookings_count:0,verified_total:"331.00",breakdown:{deposit:"100.25",invoice_payments:"200.30",separate_service_payments:"30.45"}}}`. Tiền trả dạng chuỗi decimal 2 chữ số, cộng bằng đơn vị 0,01 phía server.

`reconciliation_bookings_count` đếm **booking unique**, gồm thiếu invoice/trạng thái paid/closed_at, payment invoice thiếu/lệch total, cọc lệch deposit_deducted hoặc thiếu thời điểm nhận, SO trả riêng thiếu/lệch payment, payment không dương, gắn đồng thời hai nguồn hoặc trùng transaction_code, payment SO charge-to-room/cancelled, SO trả riêng vẫn có trong items hóa đơn. Mỗi booking lỗi bị loại toàn bộ khỏi `verified_total` và breakdown; `checked_out_bookings_count = verified_bookings_count + reconciliation_bookings_count`. Khi có lỗi, `complete=false`: UI ghi rõ **Đã xác minh · Chưa đầy đủ**, hiển thị số lượt cần đối soát; không fallback sang tổng hóa đơn. Không trả dữ liệu khách/đơn chi tiết.

## Quản lý phòng Staff

`GET /api/staff/rooms`, `POST /api/staff/rooms`, `PATCH /api/staff/rooms/{id}`, `DELETE /api/staff/rooms/{id}` yêu cầu `auth:sanctum`, tài khoản active, role **admin hoặc manager** (`role:admin,manager`). Role khác nhận 403; thiếu xác thực nhận 401. PATCH `/api/rooms/{id}/status` vẫn là nghiệp vụ buồng phòng riêng.

- GET mặc định trả cả inactive, dạng `{status:"success",data:[room,...]}`; query tùy chọn `search` (số phòng chứa chuỗi), `room_type_id`, `is_active=0|1`. Mỗi room có `room_type_detail.images` theo hạng và `capabilities` bên dưới.
- POST bắt buộc `room_number` (trim, 1–255 ký tự, unique cả inactive), `room_type_id` (hạng tồn tại), `floor` (integer 0–2147483647), `price_per_night` (decimal tối đa 2 chữ số lẻ, 0–9999999999.99). Server lấy `room_type` từ hạng, đặt `status=available`, `is_active=true`. Thành công 201, trả `data` là phòng mới.
- PATCH nhận một phần bốn trường trên và/hoặc `is_active` boolean. Trường khác, kể cả `status`, `room_type`, ảnh riêng, đều bị 422; POST cũng không cho ghi `is_active`. Thành công 200, trả `data` phòng mới nhất.
- 422 trả `message` và `errors` theo field. 409 trả `message` nêu số phòng và lý do bị chặn. Capabilities từ GET chỉ để hướng dẫn UI; PATCH và DELETE luôn khóa và kiểm tra lại ở backend.

```json
{
  "can_change_identity": false,
  "can_change_floor": true,
  "can_change_price": false,
  "can_deactivate": true,
  "can_reactivate": true,
  "can_delete": false,
  "reasons": {
    "identity": ["Phòng đã có đơn đặt phòng."],
    "floor": [],
    "price": ["Cần đối soát thông tin giá của đơn BK-example trước khi đổi giá phòng."],
    "deactivate": [],
    "delete": ["Phòng đã có đơn đặt phòng."]
  }
}
```

Đổi số/hạng khóa khi có bất kỳ lịch sử, kể cả cancelled/checked_out: `bookings.room_id`, `booking_rooms.room_id`, `room_nights.room_id` hoặc qua booking_room; `service_orders` trực tiếp, qua booking_room hoặc booking legacy; `invoice_items` trực tiếp/qua booking_room; `housekeeping_tasks` và `housekeeping_events` qua task. Phòng occupied hoặc còn booking chưa xử lý cũng khóa định danh. Không lọc lịch sử theo ngày/trạng thái sống.

Đổi tầng và deactivate chặn occupied hoặc booking pending/confirmed/checked_in gắn phòng qua legacy/allocation/đêm phòng, bất kể ngày quá hạn/tương lai. Deactivate còn chặn housekeeping pending/in_progress. Lịch sử closed/cancelled không cản deactivate. `is_active` độc lập `status`: kích hoạt lại giữ dirty/maintenance; không tự hủy/chuyển booking.

Giá riêng và `PATCH /api/room-types/{id}` với `sync_room_prices=true` dùng chung `RoomManagementRules::priceReasons`. Các calculator dùng snapshot booking_rooms/room_nights được phép đổi giá cho đặt mới. Chặn legacy thiếu booking_rooms; chặn snapshot thiếu giá/ngày; chặn khi calculator có thể fallback sang Room hiện tại (gồm tổng đêm bằng 0 hoặc tất cả allocation cancelled khi có legacy room_id). Vẫn chặn trường hợp chưa chứng minh an toàn dù invoice đã paid/closed; không backfill hoặc sửa calculator. Snapshot giá 0 không có fallback Room vẫn được phép. Giá cơ bản giữ quy tắc cuối tuần hiện có; không ghi lại booking/đêm/cọc/invoice/payment.

Sync hạng khóa hạng rồi tất cả phòng theo ID trong một transaction, kiểm tra mọi phòng có giá thay đổi trước lần ghi đầu tiên; một phòng bị chặn trả 409 và giữ nguyên cả name/base_price của hạng cùng mọi giá phòng. Tạo/đổi hạng phòng dùng cùng thứ tự hạng → Room; tạo booking vẫn khóa Room tăng dần, kiểm tra active/xung đột sau khóa. Không bulk update bỏ qua guard giá. `GET /api/rooms` vẫn trả inventory đầy đủ cho vận hành/lịch sử; Guest catalog và picker Staff mới lọc inactive, `/rooms/available` và backend tạo booking/check-in tiếp tục chặn inactive.

Giao diện `staff/rooms.html`: chọn hạng chỉ điền giá gợi ý khi tạo mới với ô giá đang trống; đổi hạng không ghi đè giá đã nhập hoặc giá phòng đang sửa. Nút **Dùng giá hạng** chủ động lấy lại base_price. Ảnh lấy chung từ hạng. Hướng dẫn nghiệm thu và giới hạn: `docs/agent-team/ROOM_MANAGEMENT_ACCEPTANCE.md`.


### Xóa phòng chưa sử dụng và lý do theo thao tác

`DELETE /api/staff/rooms/{id}` không cần body. Thành công 200: `{ "status": "success", "message": "Đã xóa phòng 101." }`; chỉ xóa đúng một Room. Không bắt buộc ngừng hoạt động trước: phòng active hoặc inactive đều được xóa nếu hoàn toàn chưa sử dụng và không occupied. Phòng không tồn tại trả 404; thiếu xác thực 401; tài khoản inactive hoặc role khác admin/manager trả 403. Không có xóa mềm lịch sử, không xóa/null quan hệ con, không thay đổi hạng/giá hạng/ảnh dùng chung.

Có bất kỳ lịch sử nào dưới đây đều trả 409, kể cả booking cancelled/checked_out, phân phòng cancelled/checked_out, đêm released, dịch vụ cancelled, buồng phòng done/cancelled:

- `bookings.room_id`; `booking_rooms.room_id`; `room_nights.room_id` hoặc `room_nights.booking_room_id → booking_rooms.room_id`.
- `service_orders.room_id`, qua booking_room hoặc booking; booking nhiều phòng cũng đã bị chặn bởi phân phòng/đêm. Dòng dịch vụ và payment dịch vụ bắt buộc đi qua đơn dịch vụ đã được bảo vệ.
- `invoice_items.room_id` hoặc qua booking_room. Hóa đơn gắn booking bắt buộc; payment hóa đơn đi qua invoice. Booking/phân phòng/đêm và các dòng hóa đơn đã được bảo vệ, vì vậy hóa đơn/thu tiền qua các quan hệ này cũng không thể bị mất.
- `housekeeping_tasks.room_id`; `housekeeping_events.task_id → housekeeping_tasks.room_id`.

DELETE mở transaction, khóa hạng rồi Room theo thứ tự quản trị hiện có, kiểm tra lại hạng và toàn bộ các nguồn lịch sử sau khóa. Nếu hạng vừa đổi, trả 409 yêu cầu tải lại. DELETE và BookingCreationService dùng cùng khóa Room; booking nhiều phòng khóa ID tăng dần. Booking hoàn tất trước thì DELETE bị chặn; DELETE hoàn tất trước thì booking kiểm tra thiếu phòng sau khóa và rollback toàn bộ. FK conflict/deadlock/lock timeout được rollback, trả 409 tự nhiên để tải lại; không dùng cascade/nullOnDelete sẵn có để dọn lịch sử. List cũ có `can_delete=true` không phải quyền bỏ qua guard.

Lý do `identity/floor/price/deactivate/delete` và lỗi PATCH/DELETE/sync dùng tiếng Việt theo thao tác, có số phòng/mã đơn khi cần. Ví dụ: “Phòng 101 — Ngừng hoạt động: Đơn BK-example chưa hoàn tất…” hoặc “Phòng 101 — Đổi giá theo hạng: Cần đối soát thông tin giá của đơn BK-example trước khi đổi giá phòng.” Không trả thuật ngữ bảng/cách tính nội bộ trong thông điệp nghiệp vụ. Lịch sử chỉ chặn định danh và xóa; không tự cản deactivate. Deactivate chặn phòng đang có khách, đơn chưa hoàn tất (pending/confirmed/checked_in, kể cả tương lai/quá ngày), hoặc việc buồng phòng chưa hoàn tất. Floor giữ guard cũ và không thêm việc buồng phòng. Price guard, phép tính và sync toàn bộ hoặc rollback giữ nguyên.

UI có nút Xóa theo capabilities, xác nhận đúng số phòng, Giữ lại/Escape không gửi DELETE, chỉ một request khi đang gửi; lỗi giữ nguyên danh sách và dialog. Tóm tắt ngắn gắn từng thao tác; Xem lý do mở năm nhóm Đổi số phòng/hạng, Sửa tầng, Đổi giá, Ngừng hoạt động, Xóa. Lý do sửa hiển thị cạnh field bị khóa; lý do deactivate/delete nằm cạnh thao tác trong dòng phòng.

Kiểm chứng trên máy: Laravel SQLite memory với revalidation, shared-lock intent và hai thứ tự booking/delete được mô phỏng; Chromium thật dùng HTTP assets/API mock chặn ghi demo. Chưa chạy đồng thời nhiều kết nối MySQL/SQL Server hoặc browser-to-Laravel E2E. Chi tiết lệnh, kết quả và hướng dẫn người dùng tạo phòng thử: `docs/agent-team/ROOM_MANAGEMENT_ACCEPTANCE.md`.
